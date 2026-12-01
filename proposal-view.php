<?php
declare(strict_types=1);
require __DIR__.'/platform-admin/src/public-bootstrap.php';

$token=(string)($_GET['token']??$_POST['token']??'');
if(!preg_match('/^[a-f0-9]{64}$/',$token)){http_response_code(404);exit('Proposal not found.');}
$db=public_db();
$st=$db->prepare('SELECT * FROM platform_proposals WHERE public_token=? LIMIT 1');
$st->bind_param('s',$token);$st->execute();$proposal=$st->get_result()->fetch_assoc();
if(!$proposal){http_response_code(404);exit('Proposal not found.');}
$message='';$error='';$stkMessage='';

function proposal_create_invoice(mysqli $db,array $p): int {
    $find=$db->prepare('SELECT id FROM platform_invoices WHERE proposal_id=? LIMIT 1');
    $pid=(int)$p['id'];$find->bind_param('i',$pid);$find->execute();
    $existing=$find->get_result()->fetch_assoc();
    if($existing)return (int)$existing['id'];

    $email=strtolower(trim((string)$p['recipient_email']));
    $customerId=0;
    $c=$db->prepare('SELECT id FROM platform_customers WHERE email=? LIMIT 1');
    $c->bind_param('s',$email);$c->execute();$customer=$c->get_result()->fetch_assoc();
    if($customer){
        $customerId=(int)$customer['id'];
        $u=$db->prepare("UPDATE platform_customers SET contact_name=?,phone=?,organisation_name=?,status=IF(status='closed','lead',status) WHERE id=?");
        $u->bind_param('sssi',$p['recipient_name'],$p['recipient_phone'],$p['recipient_organisation'],$customerId);$u->execute();
    }else{
        $status='lead';$ins=$db->prepare('INSERT INTO platform_customers(email,contact_name,phone,organisation_name,status) VALUES(?,?,?,?,?)');
        $ins->bind_param('sssss',$email,$p['recipient_name'],$p['recipient_phone'],$p['recipient_organisation'],$status);$ins->execute();$customerId=(int)$db->insert_id;
    }
    $company=json_decode((string)$p['company_details_json'],true)?:[];
    $customerSnapshot=['email'=>$email,'contact_name'=>$p['recipient_name'],'phone'=>$p['recipient_phone'],'organisation_name'=>$p['recipient_organisation']];
    $companyJson=json_encode($company,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
    $customerJson=json_encode($customerSnapshot,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
    $settings=$db->query('SELECT invoice_prefix FROM platform_invoice_settings WHERE id=1')->fetch_assoc();
    $prefix=preg_replace('/[^A-Z0-9-]/','',strtoupper((string)($settings['invoice_prefix']??'INV')));
    $invoiceDate=date('Y-m-d');$dueDate=date('Y-m-d',strtotime('+7 days'));$currency=strtoupper((string)$p['currency']);
    $subtotal=(float)$p['subtotal'];$discount=(float)$p['discount_amount'];$vatRate=(float)$p['vat_rate'];$vatAmount=(float)$p['vat_amount'];$total=(float)$p['total_amount'];$balance=$total;
    $status='issued';$notes='Generated from accepted proposal '.$p['proposal_number'].'. '.$p['terms'];
    $temporary='PENDING-'.bin2hex(random_bytes(8));
    $ins=$db->prepare("INSERT INTO platform_invoices(invoice_number,customer_id,proposal_id,invoice_date,due_date,currency,subtotal,discount_amount,vat_rate,vat_amount,total_amount,amount_paid,balance_due,status,notes,company_details_json,customer_details_json,created_by) VALUES(?,?,?,?,?,?,?,?,?,?,?,0,?,?,?,?,?,NULL)");
    $ins->bind_param('siisssddddddssss', $temporary,$customerId,$pid,$invoiceDate,$dueDate,$currency,$subtotal,$discount,$vatRate,$vatAmount,$total,$balance,$status,$notes,$companyJson,$customerJson);
    $ins->execute();
    $invoiceId=(int)$db->insert_id;
    $number=$prefix.'-'.date('Y',strtotime($invoiceDate)).'-'.str_pad((string)$invoiceId,6,'0',STR_PAD_LEFT);
    $up=$db->prepare('UPDATE platform_invoices SET invoice_number=? WHERE id=?');$up->bind_param('si',$number,$invoiceId);$up->execute();
    $items=$db->prepare('SELECT description,quantity,unit_price,line_total,sort_order FROM platform_proposal_items WHERE proposal_id=? ORDER BY sort_order,id');
    $items->bind_param('i',$pid);$items->execute();$result=$items->get_result();
    $line=$db->prepare('INSERT INTO platform_invoice_items(invoice_id,description,quantity,unit_price,line_total,sort_order) VALUES(?,?,?,?,?,?)');
    while($it=$result->fetch_assoc()){
        $description=$it['description'];$qty=(float)$it['quantity'];$price=(float)$it['unit_price'];$lineTotal=(float)$it['line_total'];$sort=(int)$it['sort_order'];
        $line->bind_param('isdddi',$invoiceId,$description,$qty,$price,$lineTotal,$sort);$line->execute();
    }
    $link=$db->prepare('UPDATE platform_proposals SET customer_id=? WHERE id=?');$link->bind_param('ii',$customerId,$pid);$link->execute();
    if(!empty($p['lead_id'])){$leadId=(int)$p['lead_id'];$lead=$db->prepare('UPDATE platform_leads SET customer_id=? WHERE id=?');$lead->bind_param('ii',$customerId,$leadId);$lead->execute();}
    return $invoiceId;
}

function daraja_access_token(): string {
    $key=(string)getenv('SMARTNOW_DARAJA_CONSUMER_KEY');
    $secret=(string)getenv('SMARTNOW_DARAJA_CONSUMER_SECRET');
    $env=strtolower((string)getenv('SMARTNOW_DARAJA_ENV'));
    if(!$key||!$secret||!in_array($env,['sandbox','production'],true))throw new RuntimeException('Daraja API credentials and environment are not configured in the private server configuration.');
    $base=$env==='production'?'https://api.safaricom.co.ke':'https://sandbox.safaricom.co.ke';
    $ch=curl_init($base.'/oauth/v1/generate?grant_type=client_credentials');
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_USERPWD=>$key.':'.$secret,CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_TIMEOUT=>20]);
    $response=curl_exec($ch);$status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);$err=curl_error($ch);curl_close($ch);
    if($response===false||$status<200||$status>=300)throw new RuntimeException('Daraja OAuth failed (HTTP '.$status.'): '.$err);
    $json=json_decode((string)$response,true);$token=(string)($json['access_token']??'');
    if($token==='')throw new RuntimeException('Daraja OAuth response did not contain an access token.');
    return $token;
}
function normalize_ke_phone(string $phone): string {
    $digits=preg_replace('/\D+/','',$phone);
    if(strpos($digits,'0')===0&&strlen($digits)===10)$digits='254'.substr($digits,1);
    if(strpos($digits,'7')===0&&strlen($digits)===9)$digits='254'.$digits;
    if(strpos($digits,'1')===0&&strlen($digits)===9)$digits='254'.$digits;
    if(!preg_match('/^254[17]\d{8}$/',$digits))throw new RuntimeException('Enter a valid Kenyan Safaricom phone number, for example 07XXXXXXXX.');
    return $digits;
}
function initiate_proposal_stk(mysqli $db,array $p,int $invoiceId,string $phone): string {
    $env=strtolower((string)getenv('SMARTNOW_DARAJA_ENV'));
    $base=$env==='production'?'https://api.safaricom.co.ke':'https://sandbox.safaricom.co.ke';
    $shortcode=(string)getenv('SMARTNOW_DARAJA_SHORTCODE');$passkey=(string)getenv('SMARTNOW_DARAJA_PASSKEY');
    $secret=(string)getenv('SMARTNOW_DARAJA_CALLBACK_SECRET');
    $transactionType=(string)(getenv('SMARTNOW_DARAJA_TRANSACTION_TYPE')?:'CustomerBuyGoodsOnline');
    if(!$shortcode||!$passkey||strlen($secret)<32)throw new RuntimeException('Daraja shortcode, passkey and callback secret must be configured in the private server configuration.');
    if(!in_array($transactionType,['CustomerBuyGoodsOnline','CustomerPayBillOnline'],true))throw new RuntimeException('Invalid Daraja transaction type.');
    if(!function_exists('curl_init'))throw new RuntimeException('The PHP cURL extension is required for M-Pesa STK Push.');
    $settings=$db->query('SELECT mpesa_till_number FROM platform_invoice_settings WHERE id=1')->fetch_assoc();
    if(!$settings||trim((string)$settings['mpesa_till_number'])===''||(string)$settings['mpesa_till_number']!==$shortcode)throw new RuntimeException('The Daraja shortcode must match the M-Pesa Till number configured under Billing → Invoice settings.');
    $amount=(float)$p['total_amount'];
    if(strtoupper((string)$p['currency'])!=='KES'||abs($amount-round($amount))>0.001)throw new RuntimeException('M-Pesa STK Push requires a KES quotation with a whole-shilling total.');
    $phone=normalize_ke_phone($phone);$amount=(int)round($amount);
    $pending=$db->prepare("SELECT id FROM platform_mpesa_stk_requests WHERE invoice_id=? AND status='pending' LIMIT 1");
    $pending->bind_param('i',$invoiceId);$pending->execute();
    if($pending->get_result()->fetch_assoc())throw new RuntimeException('An M-Pesa payment request is already pending for this quotation. Wait for Safaricom confirmation before trying again.');
    $reference=substr((string)$p['proposal_number'],0,40);$status='pending';$description='Submitting STK request to Safaricom.';
    $proposalId=(int)$p['id'];
    $ins=$db->prepare('INSERT INTO platform_mpesa_stk_requests(proposal_id,invoice_id,phone_number,amount,account_reference,status,response_description) VALUES(?,?,?,?,?,?,?)');
    $ins->bind_param('iisdsss',$proposalId,$invoiceId,$phone,$amount,$reference,$status,$description);$ins->execute();
    $requestId=(int)$db->insert_id;
    try {
        $token=daraja_access_token();$timestamp=date('YmdHis');$password=base64_encode($shortcode.$passkey.$timestamp);
        $callback='https://smarternowhosting.co.ke/mpesa-callback.php?key='.rawurlencode($secret);
        $body=['BusinessShortCode'=>$shortcode,'Password'=>$password,'Timestamp'=>$timestamp,'TransactionType'=>$transactionType,'Amount'=>$amount,'PartyA'=>$phone,'PartyB'=>$shortcode,'PhoneNumber'=>$phone,'CallBackURL'=>$callback,'AccountReference'=>$reference,'TransactionDesc'=>'Payment for '.$reference];
        $ch=curl_init($base.'/mpesa/stkpush/v1/processrequest');
        curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>json_encode($body),CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$token,'Content-Type: application/json'],CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_TIMEOUT=>30]);
        $response=curl_exec($ch);$http=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);$curlError=curl_error($ch);curl_close($ch);
        if($response===false||$http<200||$http>=300)throw new RuntimeException('Safaricom STK request failed (HTTP '.$http.'): '.$curlError);
        $json=json_decode((string)$response,true);
        if(!is_array($json)||!isset($json['ResponseCode'])||(string)$json['ResponseCode']!=='0'||empty($json['CheckoutRequestID']))throw new RuntimeException('Safaricom did not accept the STK request: '.substr((string)($json['ResponseDescription']??$response),0,300));
        $checkout=(string)$json['CheckoutRequestID'];$merchant=(string)($json['MerchantRequestID']??'');$responseCode=(string)$json['ResponseCode'];$description=substr((string)($json['CustomerMessage']??$json['ResponseDescription']??''),0,500);
        $u=$db->prepare('UPDATE platform_mpesa_stk_requests SET merchant_request_id=?,checkout_request_id=?,response_code=?,response_description=? WHERE id=?');
        $u->bind_param('ssssi',$merchant,$checkout,$responseCode,$description,$requestId);$u->execute();
        return $description?:'STK Push sent. Check your phone and enter your M-Pesa PIN to complete payment.';
    } catch(Throwable $e) {
        $failed='failed';$failure=substr($e->getMessage(),0,500);
        $u=$db->prepare('UPDATE platform_mpesa_stk_requests SET status=?,response_description=? WHERE id=?');
        $u->bind_param('ssi',$failed,$failure,$requestId);$u->execute();
        throw $e;
    }
}

if($_SERVER['REQUEST_METHOD']==='POST'){
    $action=(string)($_POST['action']??'');
    if($action==='decision'){
        $decision=(string)($_POST['decision']??'');
        if(!in_array($decision,['accepted','rejected'],true))$error='Choose accept or decline.';
        elseif($proposal['status']!=='sent')$error='This proposal is not currently awaiting a response.';
        elseif($proposal['valid_until']&&$proposal['valid_until']<date('Y-m-d'))$error='This proposal has expired and can no longer be accepted online.';
        else{
            $db->begin_transaction();
            try{
                $newStatus=$decision;$u=$db->prepare("UPDATE platform_proposals SET status=?,accepted_at=IF(?='accepted',NOW(),accepted_at) WHERE id=? AND status='sent'");
                $proposalId=(int)$proposal['id'];$u->bind_param('ssi',$newStatus,$newStatus,$proposalId);$u->execute();
                if($u->affected_rows!==1)throw new RuntimeException('Proposal response was already recorded.');
                if($decision==='accepted'){
                    if(strtoupper((string)$proposal['currency'])!=='KES')throw new RuntimeException('This online payment workflow currently accepts KES quotations only. Contact SmarterNow to arrange another payment method.');
                    $invoiceId=proposal_create_invoice($db,$proposal);
                    $message='Thank you. Your acceptance has been recorded. Your invoice is ready; you can initiate M-Pesa payment below.';
                }else{$invoiceId=0;$message='Your decision has been recorded. Thank you for considering SmarterNow Data Venture.';}
                if(!empty($proposal['lead_id'])){$leadId=(int)$proposal['lead_id'];$leadStatus=$decision==='accepted'?'won':'lost';$lu=$db->prepare('UPDATE platform_leads SET status=? WHERE id=?');$lu->bind_param('si',$leadStatus,$leadId);$lu->execute();$detail='Recipient '.$proposal['recipient_email'].' '.$decision.' proposal '.$proposal['proposal_number'].'.';$a=$db->prepare("INSERT INTO platform_lead_activities(lead_id,activity_type,subject,details) VALUES(?,'status_change',?,?)");$subject='Proposal '.$decision;$a->bind_param('iss',$leadId,$subject,$detail);$a->execute();}
                $db->commit();$proposal['status']=$decision;
            }catch(Throwable $e){$db->rollback();error_log('Proposal response failed: '.$e->getMessage());$error=$e instanceof RuntimeException?$e->getMessage():'We could not record your response. Please contact SmarterNow directly.';}
        }
    }elseif($action==='stk'){
        if($proposal['status']!=='accepted')$error='Accept the proposal before making payment.';
        else{
            try{
                $invoice=$db->prepare('SELECT * FROM platform_invoices WHERE proposal_id=? LIMIT 1');$proposalId=(int)$proposal['id'];$invoice->bind_param('i',$proposalId);$invoice->execute();$inv=$invoice->get_result()->fetch_assoc();
                if(!$inv)throw new RuntimeException('The invoice for this proposal could not be found.');
                if($inv['status']==='paid'||(float)$inv['balance_due']<=0){$stkMessage='Payment has already been confirmed. Your invoice and receipt are available below.';}
                else{$stkMessage=initiate_proposal_stk($db,$proposal,(int)$inv['id'],(string)($_POST['phone']??$proposal['recipient_phone']));}
            }catch(Throwable $e){error_log('Proposal STK initiation failed: '.$e->getMessage());$error=$e->getMessage();}
        }
    }
}
$proposalId=(int)$proposal['id'];
$st=$db->prepare('SELECT * FROM platform_proposal_items WHERE proposal_id=? ORDER BY sort_order,id');$st->bind_param('i',$proposalId);$st->execute();$items=$st->get_result();
$invoiceStmt=$db->prepare('SELECT * FROM platform_invoices WHERE proposal_id=? LIMIT 1');$invoiceStmt->bind_param('i',$proposalId);$invoiceStmt->execute();$invoice=$invoiceStmt->get_result()->fetch_assoc();
$attempts=null;
if($invoice){$attempts=$db->prepare('SELECT status,response_description,result_description,mpesa_receipt_number,created_at FROM platform_mpesa_stk_requests WHERE invoice_id=? ORDER BY id DESC LIMIT 5');$invoiceId=(int)$invoice['id'];$attempts->bind_param('i',$invoiceId);$attempts->execute();$attempts=$attempts->get_result();}
$paid=($invoice&&$invoice['status']==='paid'&&(float)$invoice['balance_due']<=0.001);
$company=json_decode((string)$proposal['company_details_json'],true)?:[];
?><!doctype html><html lang="en-KE"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title><?=public_e($proposal['proposal_number'])?> · SmarterNow Quotation</title>
<style>*{box-sizing:border-box}body{margin:0;background:#f4f7fb;color:#172033;font:15px/1.65 Inter,system-ui,sans-serif}.wrap{max-width:900px;margin:4vh auto;padding:16px}.paper,.response{background:#fff;border:1px solid #e2e8f0;border-radius:14px;padding:28px;margin-bottom:18px}.head{display:flex;justify-content:space-between;gap:20px;flex-wrap:wrap}h1{font-size:28px}table{width:100%;border-collapse:collapse}td,th{text-align:left;padding:12px;border-bottom:1px solid #e5eaf0}.total{text-align:right;font-size:22px;font-weight:800}.btn{display:inline-block;padding:12px 20px;border:0;border-radius:8px;background:#2457d6;color:#fff;font-weight:800;cursor:pointer;text-decoration:none}.btn.secondary{background:#e8eef8;color:#1c3559}.notice{padding:12px;background:#ecfdf5;border:1px solid #a7f3d0;border-radius:8px;margin:12px 0}.error{background:#fff1f2;border-color:#fecdd3;color:#9f1239}.actions{display:flex;gap:12px;flex-wrap:wrap}.field{padding:11px;border:1px solid #cbd5e1;border-radius:8px;width:min(100%,320px)}.muted{color:#64748b;font-size:13px}</style></head><body><main class="wrap">
<div class="paper"><div class="head"><div><h2><?=public_e($company['trading_name']?:($company['legal_name']??'SmarterNow Data Venture'))?></h2><p><?=public_e($company['address']??'')?> <?=public_e($company['city']??'')?> <?=public_e($company['country']??'Kenya')?><br><?=public_e($company['phone']??'')?> · <?=public_e($company['email']??'')?><br>KRA PIN: <?=public_e($company['kra_pin']??'')?> · Reg: <?=public_e($company['company_registration_no']??'')?></p></div><div><strong>ONLINE QUOTATION</strong><h1><?=public_e($proposal['proposal_number'])?></h1><p>Issued <?=public_e(date('d M Y',strtotime($proposal['created_at'])))?><br>Valid until <?=public_e($proposal['valid_until']?:'As agreed')?></p></div></div><hr><h1><?=public_e($proposal['title'])?></h1><p><strong>Prepared for:</strong><br><?=public_e($proposal['recipient_name'])?><br><?=public_e($proposal['recipient_organisation'])?><br><?=public_e($proposal['recipient_email'])?></p><?php if($proposal['introduction']):?><h2>Introduction</h2><p><?=nl2br(public_e($proposal['introduction']))?></p><?php endif;?><?php if($proposal['scope_of_work']):?><h2>Scope of work</h2><p><?=nl2br(public_e($proposal['scope_of_work']))?></p><?php endif;?><h2>Quotation items</h2><table><thead><tr><th>Description</th><th>Qty</th><th>Unit price</th><th>Amount</th></tr></thead><tbody><?php while($it=$items->fetch_assoc()):?><tr><td><?=public_e($it['description'])?></td><td><?=number_format((float)$it['quantity'],2)?></td><td><?=public_e($proposal['currency'])?> <?=number_format((float)$it['unit_price'],2)?></td><td><?=public_e($proposal['currency'])?> <?=number_format((float)$it['line_total'],2)?></td></tr><?php endwhile;?></tbody></table><p style="text-align:right">Subtotal: <?=public_e($proposal['currency'])?> <?=number_format((float)$proposal['subtotal'],2)?><br>Discount: <?=public_e($proposal['currency'])?> <?=number_format((float)$proposal['discount_amount'],2)?><br>VAT (<?=number_format((float)$proposal['vat_rate'],2)?>%): <?=public_e($proposal['currency'])?> <?=number_format((float)$proposal['vat_amount'],2)?></p><p class="total">Total: <?=public_e($proposal['currency'])?> <?=number_format((float)$proposal['total_amount'],2)?></p><?php if($proposal['assumptions']):?><h2>Assumptions and exclusions</h2><p><?=nl2br(public_e($proposal['assumptions']))?></p><?php endif;?><?php if($proposal['terms']):?><h2>Commercial terms</h2><p><?=nl2br(public_e($proposal['terms']))?></p><?php endif;?></div>
<section class="response"><?php if($message):?><div class="notice"><?=public_e($message)?></div><?php endif;?><?php if($error):?><div class="notice error"><?=public_e($error)?></div><?php endif;?><?php if($stkMessage):?><div class="notice"><?=public_e($stkMessage)?></div><?php endif;?>
<h2>Quotation status: <?=public_e(ucfirst($proposal['status']))?></h2>
<?php if($proposal['status']==='sent'&&(!$proposal['valid_until']||$proposal['valid_until']>=date('Y-m-d'))):?><p>Review the quotation and select your decision.</p><form method="post" class="actions"><input type="hidden" name="token" value="<?=public_e($token)?>"><input type="hidden" name="action" value="decision"><button class="btn" name="decision" value="accepted" onclick="return confirm('Accept this quotation?')">Accept quotation</button><button class="btn secondary" name="decision" value="rejected" onclick="return confirm('Decline this quotation?')">Decline quotation</button></form>
<?php elseif($proposal['status']==='rejected'):?><p>This quotation has been declined.</p><?php elseif($proposal['status']==='expired'):?><p>This quotation has expired.</p><?php elseif($proposal['status']==='accepted'&&$invoice):?>
<p>Accepted. Invoice <strong><?=public_e($invoice['invoice_number'])?></strong> total: <strong>KES <?=number_format((float)$invoice['total_amount'],2)?></strong>.</p>
<?php if($paid):?><div class="notice">Payment verified. Your invoice and payment receipt are now available.</div><div class="actions"><a class="btn" href="customer-invoice.php?token=<?=rawurlencode($token)?>">Download invoice / Save PDF</a><a class="btn secondary" href="customer-receipt.php?token=<?=rawurlencode($token)?>">Download receipt / Save PDF</a></div>
<?php else:?><p>Outstanding amount: <strong>KES <?=number_format((float)$invoice['balance_due'],2)?></strong></p><form method="post"><input type="hidden" name="token" value="<?=public_e($token)?>"><input type="hidden" name="action" value="stk"><label for="phone">Safaricom M-Pesa phone number</label><br><input class="field" id="phone" name="phone" value="<?=public_e($proposal['recipient_phone'])?>" placeholder="07XXXXXXXX" required><button class="btn" type="submit" style="margin-top:10px">Pay by M-Pesa STK Push</button></form><p class="muted">A payment is confirmed only after Safaricom sends a successful callback. Do not close the page until the prompt is completed. Refresh this page to see an updated payment status.</p><?php endif;?>
<?php elseif($proposal['status']==='accepted'):?><p>Your acceptance has been recorded. The invoice is being prepared. Refresh this page shortly.</p><?php else:?><p>This quotation is not currently awaiting a response. Please contact SmarterNow Data Venture.</p><?php endif;?>
<?php if($attempts&&$attempts->num_rows):?><h3>Recent M-Pesa requests</h3><table><thead><tr><th>Requested</th><th>Status</th><th>Details</th></tr></thead><tbody><?php while($a=$attempts->fetch_assoc()):?><tr><td><?=public_e($a['created_at'])?></td><td><?=public_e(ucfirst($a['status']))?></td><td><?=public_e($a['result_description']?:$a['response_description']?:$a['mpesa_receipt_number']?:'Awaiting Safaricom callback')?></td></tr><?php endwhile;?></tbody></table><?php endif;?></section>
<p style="text-align:center;color:#64748b">SmarterNow Data Venture · <a href="https://smarternowhosting.co.ke/">smarternowhosting.co.ke</a></p></main></body></html>
