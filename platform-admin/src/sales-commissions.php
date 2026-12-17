<?php
declare(strict_types=1);

/**
 * Accrue a sales commission only for an actual recorded receipt from an
 * introduced school whose partnership and contract are both active.
 * Call inside the same transaction that inserts the invoice payment.
 */
function accrue_school_commission(mysqli $db, int $paymentId): void
{
    $sql = "SELECT p.id AS payment_id,p.amount, r.id AS referral_id,
                   c.id AS contract_id,c.commission_type,c.commission_amount,
                   c.commission_percent,c.event_frequency
            FROM platform_invoice_payments p
            INNER JOIN platform_invoices i ON i.id=p.invoice_id
            INNER JOIN platform_school_referrals r ON r.customer_id=i.customer_id
            INNER JOIN platform_sales_contracts c ON c.referral_id=r.id
            WHERE p.id=? AND i.is_subscription_payment=1 AND r.partnership_status='partner'
              AND c.contract_status='active'
              AND c.effective_date<=p.payment_date
            LIMIT 1";
    $st=$db->prepare($sql);
    $st->bind_param('i',$paymentId);
    $st->execute();
    $row=$st->get_result()->fetch_assoc();
    if (!$row || (float)$row['amount'] <= 0) return;

    $contractId=(int)$row['contract_id'];
    $type=(string)$row['commission_type'];
    if ($type==='one_time' || ($type==='event_percent' && $row['event_frequency']==='one_time')) {
        $prior=$db->prepare("SELECT id FROM platform_sales_commissions WHERE contract_id=? AND status<>'reversed' LIMIT 1");
        $prior->bind_param('i',$contractId);
        $prior->execute();
        if ($prior->get_result()->fetch_assoc()) return;
    }

    $base=round((float)$row['amount'],2);
    if ($type==='one_time') {
        $commission=round((float)$row['commission_amount'],2);
    } else {
        $commission=round($base*((float)$row['commission_percent']/100),2);
    }
    if ($commission<=0) return;

    $referralId=(int)$row['referral_id'];
    $ins=$db->prepare("INSERT IGNORE INTO platform_sales_commissions
        (contract_id,referral_id,invoice_payment_id,commission_base,commission_amount,status)
        VALUES(?,?,?,?,?,'accrued')");
    $ins->bind_param('iiidd',$contractId,$referralId,$paymentId,$base,$commission);
    $ins->execute();
}
