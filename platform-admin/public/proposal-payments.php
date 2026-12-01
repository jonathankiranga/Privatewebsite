<?php
require dirname(__DIR__).'/src/bootstrap.php';
require dirname(__DIR__).'/src/layout.php';
require_roles(['owner','administrator']);
$id=(int)($_GET['id']??0);
if($id<1){http_response_code(400);exit('Invalid proposal.');}
$st=db()->prepare('SELECT p.id,p.proposal_number,p.title,p.status,p.total_amount,i.id AS invoice_id,i.invoice_number,i.status AS invoice_status,i.amount_paid,i.balance_due FROM platform_proposals p LEFT JOIN platform_invoices i ON i.proposal_id=p.id WHERE p.id=? LIMIT 1');
$st->bind_param('i',$id);$st->execute();$p=$st->get_result()->fetch_assoc();
if(!$p){http_response_code(404);exit('Proposal not found.');}
$q=db()->prepare('SELECT phone_number,amount,status,checkout_request_id,response_description,result_description,mpesa_receipt_number,created_at FROM platform_mpesa_stk_requests WHERE proposal_id=? ORDER BY id DESC');
$q->bind_param('i',$id);$q->execute();$rows=$q->get_result();
page_header('Quotation payment tracking');
?>
<h1 class="heading">Payment tracking · <?=e($p['proposal_number'])?></h1>
<p class="sub"><?=e($p['title'])?> · Proposal: <?=e($p['status'])?></p>
<div class="actions"><a class="btn secondary" href="proposal.php?id=<?=$id?>">Back to proposal</a><?php if($p['invoice_id']):?><a class="btn secondary" href="invoice.php?id=<?=(int)$p['invoice_id']?>">Open invoice</a><?php endif;?></div>
<div class="cards"><div class="card"><div class="label">Invoice status</div><div class="metric"><?=e($p['invoice_status']?:'Not created')?></div></div><div class="card"><div class="label">Paid</div><div class="metric">KES <?=number_format((float)$p['amount_paid'],2)?></div></div><div class="card"><div class="label">Balance</div><div class="metric">KES <?=number_format((float)$p['balance_due'],2)?></div></div></div>
<div class="panel"><h2>STK requests and callbacks</h2><div style="overflow-x:auto"><table><thead><tr><th>Date</th><th>Phone</th><th>Amount</th><th>Status</th><th>Checkout ID</th><th>M-Pesa receipt</th><th>Callback result</th></tr></thead><tbody><?php if($rows->num_rows):while($r=$rows->fetch_assoc()):?><tr><td><?=e($r['created_at'])?></td><td><?=e($r['phone_number'])?></td><td>KES <?=number_format((float)$r['amount'],2)?></td><td><?=e($r['status'])?></td><td><?=e($r['checkout_request_id']?:'—')?></td><td><?=e($r['mpesa_receipt_number']?:'—')?></td><td><?=e($r['result_description']?:$r['response_description']?:'Awaiting callback')?></td></tr><?php endwhile;else:?><tr><td colspan="7" class="empty">No STK requests recorded.</td></tr><?php endif;?></tbody></table></div><p class="label">A request remains pending until a callback is received. Only a verified successful callback updates the invoice and creates a receipt.</p></div>
<?php page_footer(); ?>
