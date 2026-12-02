<?php $i = $invoice; $cur = (string) $i['currency']; $out = round((float) $i['total'] - (float) $i['paid_amount'], 2);?>
<a class="text-decoration-none" href="<?=url('mi-espacio-facturas')?>"><i class="bi bi-arrow-left"></i> Facturas</a>
<div class="cw-card mt-2">
  <div class="d-flex justify-content-between"><div><strong><?=e($i['invoice_number'])?></strong><div class="small text-secondary"><?=e($i['legal_name'] ?: $i['client_name'])?></div></div><span class="badge text-bg-<?=$i['status'] === 'paid' ? 'success' : 'warning'?> align-self-start"><?=e(CoworkService::INVOICE_STATUS[$i['status']] ?? $i['status'])?></span></div>
  <div class="small text-secondary mt-1">Emitida <?=e(date('d/m/Y', strtotime((string) $i['issue_date'])))?> · Vence <?=e(date('d/m/Y', strtotime((string) $i['due_date'])))?></div>
  <hr>
  <?php foreach ($i['lines'] as $l):?><div class="d-flex justify-content-between small mb-1 gap-2"><span><?=e($l['description'])?></span><span class="text-nowrap"><?=e(CoworkService::fmtMoney($l['amount'], $cur))?></span></div><?php endforeach;?>
  <hr>
  <div class="d-flex justify-content-between small"><span>Subtotal</span><span><?=e(CoworkService::fmtMoney($i['subtotal'], $cur))?></span></div>
  <?php if ((float) $i['tax_rate'] > 0):?><div class="d-flex justify-content-between small"><span><?=e($i['tax_label'])?></span><span><?=e(CoworkService::fmtMoney($i['tax_amount'], $cur))?></span></div><?php endif;?>
  <div class="d-flex justify-content-between fs-5"><span>Total</span><strong><?=e(CoworkService::fmtMoney($i['total'], $cur))?></strong></div>
  <?php if ((float) $i['paid_amount'] > 0):?><div class="d-flex justify-content-between small text-success"><span>Pagado</span><span><?=e(CoworkService::fmtMoney($i['paid_amount'], $cur))?></span></div><?php endif;?>
  <?php if (in_array($i['status'], ['issued', 'partially_paid'], true)):?><div class="d-flex justify-content-between fw-bold text-danger"><span>Saldo</span><span><?=e(CoworkService::fmtMoney($out, $cur))?></span></div>
    <div class="alert alert-info small mt-3 mb-0">Para pagar, envía tu comprobante a la administración indicando el número de factura.</div><?php endif;?>
</div>
