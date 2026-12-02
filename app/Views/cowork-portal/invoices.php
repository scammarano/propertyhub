<?php $labels = CoworkService::INVOICE_STATUS;?>
<h5 class="mb-3">Facturas</h5>
<div class="cw-card"><ul class="cw-list">
  <?php foreach ($invoices as $i):?>
    <li><div class="cw-icon"><i class="bi bi-receipt"></i></div>
      <div class="flex-grow-1"><a class="fw-semibold text-decoration-none" href="<?=url('mi-espacio-factura', ['id' => $i['id']])?>"><?=e($i['invoice_number'])?></a><div class="small text-secondary"><?=e($i['client_name'])?> · vence <?=e(date('d/m/Y', strtotime((string) $i['due_date'])))?></div></div>
      <div class="text-end"><strong><?=e(CoworkService::fmtMoney($i['total'], (string) $i['currency']))?></strong><div><span class="badge text-bg-<?=$i['status'] === 'paid' ? 'success' : (!empty($i['overdue']) ? 'danger' : ($i['status'] === 'void' ? 'secondary' : 'warning'))?>"><?=!empty($i['overdue']) ? 'Vencida' : e($labels[$i['status']] ?? $i['status'])?></span></div></div></li>
  <?php endforeach;?>
  <?php if (!$invoices):?><li class="text-secondary">No hay facturas.</li><?php endif;?>
</ul></div>
