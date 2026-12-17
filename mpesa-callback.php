<?php
declare(strict_types=1);

/*
 * Safaricom Daraja STK Push callback.
 * The callback secret is a private server-side value, not a browser token.
 */
require __DIR__ . '/platform-admin/src/public-bootstrap.php';
require_once __DIR__ . '/platform-admin/src/sales-commissions.php';

header('Content-Type: application/json; charset=utf-8');
$expected = (string)getenv('SMARTNOW_DARAJA_CALLBACK_SECRET');
$provided = (string)($_GET['key'] ?? '');
if (strlen($expected) < 32 || !$provided || !hash_equals($expected, $provided)) {
    http_response_code(403);
    echo json_encode(['ResultCode'=>1,'ResultDesc'=>'Forbidden']);
    exit;
}

$raw = file_get_contents('php://input');
$payload = json_decode((string)$raw, true);
$stk = $payload['Body']['stkCallback'] ?? null;
if (!is_array($stk) || empty($stk['CheckoutRequestID'])) {
    http_response_code(400);
    echo json_encode(['ResultCode'=>1,'ResultDesc'=>'Invalid callback payload']);
    exit;
}

$checkoutId = (string)$stk['CheckoutRequestID'];
$resultCode = isset($stk['ResultCode']) ? (string)$stk['ResultCode'] : 'unknown';
$resultDescription = substr((string)($stk['ResultDesc'] ?? ''), 0, 500);
$metadata = [];
foreach (($stk['CallbackMetadata']['Item'] ?? []) as $item) {
    if (isset($item['Name'])) $metadata[(string)$item['Name']] = $item['Value'] ?? null;
}
$receipt = isset($metadata['MpesaReceiptNumber']) ? strtoupper(trim((string)$metadata['MpesaReceiptNumber'])) : '';
$amount = isset($metadata['Amount']) ? (float)$metadata['Amount'] : 0.0;
$phone = isset($metadata['PhoneNumber']) ? (string)$metadata['PhoneNumber'] : '';
$transactionDate = isset($metadata['TransactionDate']) ? (string)$metadata['TransactionDate'] : '';
$transactionDateSql = null;
if (preg_match('/^\d{14}$/', $transactionDate)) {
    $dt = DateTime::createFromFormat('YmdHis', $transactionDate);
    if ($dt) $transactionDateSql = $dt->format('Y-m-d H:i:s');
}

try {
    $db = public_db();
    $db->begin_transaction();
    $find = $db->prepare('SELECT * FROM platform_mpesa_stk_requests WHERE checkout_request_id=? LIMIT 1 FOR UPDATE');
    $find->bind_param('s', $checkoutId);
    $find->execute();
    $request = $find->get_result()->fetch_assoc();
    if (!$request) {
        $db->rollback();
        http_response_code(200);
        echo json_encode(['ResultCode'=>0,'ResultDesc'=>'Callback acknowledged']);
        exit;
    }

    if (in_array($request['status'], ['success','failed','review'], true)) {
        $db->commit();
        echo json_encode(['ResultCode'=>0,'ResultDesc'=>'Duplicate callback acknowledged']);
        exit;
    }

    if ($resultCode === '0') {
        $invoiceStmt = $db->prepare('SELECT id,total_amount,amount_paid,balance_due,status FROM platform_invoices WHERE id=? FOR UPDATE');
        $invoiceId = (int)$request['invoice_id'];
        $invoiceStmt->bind_param('i', $invoiceId);
        $invoiceStmt->execute();
        $invoice = $invoiceStmt->get_result()->fetch_assoc();

        $requestMatches = $invoice
            && $invoice['status'] !== 'void'
            && $receipt !== ''
            && abs($amount - (float)$request['amount']) < 0.005
            && ($phone === '' || $phone === $request['phone_number']);
        $balanceMatches = $invoice && abs($amount - (float)$invoice['balance_due']) < 0.005;
        $duplicateReceipt = false;
        if ($receipt !== '') {
            $duplicate = $db->prepare('SELECT id FROM platform_invoice_payments WHERE reference=? LIMIT 1');
            $duplicate->bind_param('s', $receipt);
            $duplicate->execute();
            $duplicateReceipt = (bool)$duplicate->get_result()->fetch_assoc();
        }

        if (!$requestMatches || !$balanceMatches || $duplicateReceipt) {
            $review = 'review';
            $payloadJson = json_encode($payload, JSON_UNESCAPED_SLASHES);
            $reviewReason = !$requestMatches
                ? 'Safaricom reported success, but the receipt, phone or requested amount did not match. Manual reconciliation is required.'
                : ($duplicateReceipt
                    ? 'Safaricom reported a receipt number already recorded against another payment. Manual reconciliation is required.'
                    : 'Safaricom reported success, but the invoice balance changed before callback processing. Manual reconciliation is required.');
            $u = $db->prepare('UPDATE platform_mpesa_stk_requests SET status=?,result_code=?,result_description=?,mpesa_receipt_number=?,transaction_date=?,callback_payload=? WHERE id=?');
            $requestId = (int)$request['id'];
            $u->bind_param('ssssssi', $review, $resultCode, $reviewReason, $receipt, $transactionDateSql, $payloadJson, $requestId);
            $u->execute();
            $db->commit();
            echo json_encode(['ResultCode'=>0,'ResultDesc'=>'Successful callback recorded for manual reconciliation']);
            exit;
        }

        $payDate = $transactionDateSql ? substr($transactionDateSql, 0, 10) : date('Y-m-d');
        $method = 'mpesa';
        $notes = 'Safaricom Daraja STK Push payment; callback verified.';
        $reference = $receipt;
        $payment = $db->prepare('INSERT INTO platform_invoice_payments(invoice_id,payment_date,amount,method,reference,notes,recorded_by) VALUES(?,?,?,?,?,?,NULL)');
        $payment->bind_param('isdsss', $invoiceId, $payDate, $amount, $method, $reference, $notes);
        $payment->execute();
        $paymentId = (int)$db->insert_id;
        accrue_school_commission($db, $paymentId);
        $receiptNumber = 'RCT-' . date('Y', strtotime($payDate)) . '-' . str_pad((string)$paymentId, 8, '0', STR_PAD_LEFT);
        $ru = $db->prepare('UPDATE platform_invoice_payments SET receipt_number=? WHERE id=?');
        $ru->bind_param('si', $receiptNumber, $paymentId);
        $ru->execute();

        $paid = round((float)$invoice['amount_paid'] + $amount, 2);
        $balance = max(0, round((float)$invoice['total_amount'] - $paid, 2));
        $invoiceStatus = $balance <= 0.001 ? 'paid' : 'part_paid';
        $iu = $db->prepare('UPDATE platform_invoices SET amount_paid=?,balance_due=?,status=? WHERE id=?');
        $iu->bind_param('ddsi', $paid, $balance, $invoiceStatus, $invoiceId);
        $iu->execute();

        $success = 'success';
        $payloadJson = json_encode($payload, JSON_UNESCAPED_SLASHES);
        $u = $db->prepare('UPDATE platform_mpesa_stk_requests SET status=?,result_code=?,result_description=?,mpesa_receipt_number=?,transaction_date=?,callback_payload=? WHERE id=?');
        $requestId = (int)$request['id'];
        $u->bind_param('ssssssi', $success, $resultCode, $resultDescription, $receipt, $transactionDateSql, $payloadJson, $requestId);
        $u->execute();
        $leadLookup=$db->prepare('SELECT lead_id,proposal_number FROM platform_proposals WHERE id=? LIMIT 1');
        $proposalId=(int)$request['proposal_id'];$leadLookup->bind_param('i',$proposalId);$leadLookup->execute();$leadInfo=$leadLookup->get_result()->fetch_assoc();
        if($leadInfo&&!empty($leadInfo['lead_id'])){$leadId=(int)$leadInfo['lead_id'];$activitySubject='M-Pesa payment confirmed';$activityDetails='Safaricom confirmed KES '.number_format($amount,2).' for invoice '.$invoiceId.' (proposal '.$leadInfo['proposal_number'].'). M-Pesa receipt: '.$receipt.'.';$activity=$db->prepare("INSERT INTO platform_lead_activities(lead_id,activity_type,subject,details) VALUES(?,'note',?,?)");$activity->bind_param('iss',$leadId,$activitySubject,$activityDetails);$activity->execute();}
        $db->commit();
        echo json_encode(['ResultCode'=>0,'ResultDesc'=>'Payment callback processed']);
        exit;
    }

    $failed = 'failed';
    $payloadJson = json_encode($payload, JSON_UNESCAPED_SLASHES);
    $u = $db->prepare('UPDATE platform_mpesa_stk_requests SET status=?,result_code=?,result_description=?,callback_payload=? WHERE id=?');
    $requestId = (int)$request['id'];
    $u->bind_param('ssssi', $failed, $resultCode, $resultDescription, $payloadJson, $requestId);
    $u->execute();
    $db->commit();
    echo json_encode(['ResultCode'=>0,'ResultDesc'=>'Failed payment callback recorded']);
} catch (Throwable $e) {
    if (isset($db) && $db instanceof mysqli) $db->rollback();
    error_log('Daraja STK callback processing failed: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ResultCode'=>1,'ResultDesc'=>'Callback processing failed']);
}
