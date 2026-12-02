<?php require __DIR__.'/_ui.php';
$i = $invoice;
$cur = (string) $i['currency'];
$isDraft = $i['status'] === 'draft';
$open = in_array($i['status'], ['issued', 'partially_paid'], true);
$outstanding = round((float)$i['total'] - (float)$i['paid_amount'], 2);
$edition = NodeEdition::info();
?>
<style>@media print{.app-header,.app-sidebar,.app-footer,.no-print,.app-content-header{display:none!important}.app-main{margin:0!important}.card{border:0!important;box-shadow:none!important}}</style>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3 no-print">
  <a class="text-decoration-none" href="<?=url('cowork-billing')?>"><i class="bi bi-arrow-left"></i> Facturación</a>
  <div class="d-flex gap-2">
    <button class="btn btn-outline-secondary" onclick="window.print()"><i class="bi bi-printer me-1"></i>Imprimir / PDF</button>
    <?php if ($isDraft) echo cw_post_button('cowork-invoice-issue', ['invoice_id' => $i['id']], '<i class="bi bi-send me-1"></i>Emitir', 'btn btn-primary', '¿Emitir la factura '.$i['invoice_number'].'? Después ya no podrá modificar sus líneas.');?>
    <?php if ($i['status'] !== 'void' && (float)$i['paid_amount'] <= 0) echo cw_post_button('cowork-invoice-void', ['invoice_id' => $i['id']], $isDraft ? '<i class="bi bi-trash me-1"></i>Descartar borrador' : '<i class="bi bi-x-octagon me-1"></i>Anular', 'btn btn-outline-danger', $isDraft ? '¿Descartar este borrador? Lo facturado vuelve a quedar pendiente.' : '¿Anular la factura '.$i['invoice_number'].'? Lo facturado vuelve a quedar pendiente.');?>
  </div>
</div>

<div class="row g-3">
  <div class="col-xl-8"><div class="card"><div class="card-body p-4">
    <div class="d-flex justify-content-between flex-wrap gap-3 mb-4">
      <div><div class="fs-4 fw-bold"><?=e(config('app.instance_name'))?></div><div class="text-body-secondary small"><?=e($edition['brand_name'])?></div></div>
      <div class="text-end"><div class="fs-5 fw-semibold"><?= $isDraft ? 'Borrador' : 'Factura' ?> <?=e($i['invoice_number'])?></div><?=cw_badge((string)$i['status'], CoworkService::INVOICE_STATUS)?>
        <div class="small mt-1">Emisión: <?=cw_dt($i['issue_date'], 'd/m/Y')?> · Vence: <?=cw_dt($i['due_date'], 'd/m/Y')?></div>
        <?php if ($i['period_start']):?><div class="small">Período: <?=cw_dt($i['period_start'], 'd/m/Y')?> – <?=cw_dt($i['period_end'], 'd/m/Y')?></div><?php endif;?></div>
    </div>
    <div class="mb-4"><div class="text-body-secondary small">Facturar a</div><div class="fw-semibold"><?=e($i['legal_name'] ?: $i['client_name'])?></div><div class="small"><?=e($i['tax_id'] ?? '')?><?= $i['address'] ? '<br>'.e($i['address']) : '' ?><?= ($i['billing_email'] ?: $i['email']) ? '<br>'.e($i['billing_email'] ?: $i['email']) : '' ?></div></div>
    <table class="table align-middle">
      <thead><tr><th>Descripción</th><th class="text-end">Cant.</th><th class="text-end">Precio</th><th class="text-end">Importe</th><?php if ($isDraft):?><th class="no-print"></th><?php endif;?></tr></thead><tbody>
      <?php foreach ($i['lines'] as $l):?><tr><td><?=e($l['description'])?></td><td class="text-end"><?=e(rtrim(rtrim(number_format((float)$l['quantity'], 4, ',', '.'), '0'), ','))?></td><td class="text-end"><?=cw_money($l['unit_price'], $cur)?></td><td class="text-end"><?=cw_money($l['amount'], $cur)?></td><?php if ($isDraft):?><td class="text-end no-print"><?=cw_post_button('cowork-invoice-line-remove', ['line_id' => $l['id']], '<i class="bi bi-x"></i>', 'btn btn-sm btn-link text-danger')?></td><?php endif;?></tr><?php endforeach;?>
      <?php if (!$i['lines']):?><tr><td colspan="5" class="text-body-secondary">Sin líneas.</td></tr><?php endif;?>
      </tbody>
      <tfoot>
        <tr><th colspan="3" class="text-end">Subtotal</th><th class="text-end"><?=cw_money($i['subtotal'], $cur)?></th><?php if ($isDraft):?><th class="no-print"></th><?php endif;?></tr>
        <?php if ((float)$i['tax_rate'] > 0):?><tr><th colspan="3" class="text-end"><?=e($i['tax_label'])?> <?=e(rtrim(rtrim((string)$i['tax_rate'], '0'), '.'))?> %</th><th class="text-end"><?=cw_money($i['tax_amount'], $cur)?></th><?php if ($isDraft):?><th class="no-print"></th><?php endif;?></tr><?php endif;?>
        <tr class="fs-5"><th colspan="3" class="text-end">Total</th><th class="text-end"><?=cw_money($i['total'], $cur)?></th><?php if ($isDraft):?><th class="no-print"></th><?php endif;?></tr>
        <?php if ((float)$i['paid_amount'] > 0):?><tr><th colspan="3" class="text-end">Pagado</th><th class="text-end text-success"><?=cw_money($i['paid_amount'], $cur)?></th></tr><tr><th colspan="3" class="text-end">Saldo</th><th class="text-end"><?=cw_money($outstanding, $cur)?></th></tr><?php endif;?>
      </tfoot>
    </table>
    <?php if ($i['notes']):?><p class="small text-body-secondary mb-0"><?=nl2br(e($i['notes']))?></p><?php endif;?>
  </div></div></div>

  <div class="col-xl-4 no-print">
    <?php if ($isDraft):?>
    <div class="card mb-3"><div class="card-header"><strong>Agregar línea</strong></div><div class="card-body">
      <form method="post" action="<?=url('cowork-invoice-line-add')?>" class="row g-2"><?=csrf_field()?><input type="hidden" name="invoice_id" value="<?=e($i['id'])?>">
        <div class="col-12"><select class="form-select" name="line_type"><option value="extra">Cargo adicional</option><option value="discount">Descuento</option></select></div>
        <div class="col-12"><input class="form-control" name="description" placeholder="Impresiones, estacionamiento, descuento…" required></div>
        <div class="col-5"><input class="form-control" name="quantity" value="1" inputmode="decimal"></div>
        <div class="col-7"><input class="form-control" name="unit_price" placeholder="Precio unitario" inputmode="decimal" required></div>
        <div class="col-12 d-grid"><button class="btn btn-outline-primary btn-sm">Agregar</button></div>
      </form>
    </div></div>
    <?php endif;?>

    <div class="card"><div class="card-header"><strong><i class="bi bi-cash-coin me-2"></i>Pagos</strong></div>
      <?php if ($open):?><div class="card-body border-bottom">
        <form method="post" action="<?=url('cowork-payment-register')?>" class="row g-2"><?=csrf_field()?><input type="hidden" name="invoice_id" value="<?=e($i['id'])?>">
          <div class="col-7"><label class="form-label small">Monto</label><input class="form-control" name="amount" inputmode="decimal" value="<?=e(number_format($outstanding, 2, '.', ''))?>" required></div>
          <div class="col-5"><label class="form-label small">Fecha</label><input class="form-control" type="date" name="paid_at" value="<?=e(date('Y-m-d'))?>" required></div>
          <div class="col-6"><select class="form-select" name="method"><?php foreach (CoworkService::PAYMENT_METHODS as $k => $v):?><option value="<?=e($k)?>"><?=e($v)?></option><?php endforeach;?></select></div>
          <div class="col-6"><input class="form-control" name="reference" placeholder="Referencia"></div>
          <div class="col-12"><input class="form-control" name="notes" placeholder="Notas"></div>
          <div class="col-12 d-grid"><button class="btn btn-success btn-sm"><i class="bi bi-check-lg me-1"></i>Registrar pago</button></div>
        </form>
      </div><?php elseif ($isDraft):?><div class="card-body small text-body-secondary">Emita la factura para registrar pagos.</div><?php endif;?>
      <ul class="list-group list-group-flush">
        <?php foreach ($i['payments'] as $p):?><li class="list-group-item d-flex justify-content-between align-items-center <?=$p['status']==='void'?'text-body-secondary text-decoration-line-through':''?>"><div><strong><?=cw_money($p['amount'], (string)$p['currency'])?></strong> · <?=e(CoworkService::PAYMENT_METHODS[$p['method']] ?? $p['method'])?><small class="d-block"><?=cw_dt($p['paid_at'], 'd/m/Y')?><?= $p['reference'] ? ' · Ref. '.e($p['reference']) : '' ?></small></div><?php if ($p['status']==='registered') echo cw_post_button('cowork-payment-void', ['payment_id' => $p['id']], 'Anular', 'btn btn-sm btn-link text-danger', '¿Anular este pago?');?></li><?php endforeach;?>
        <?php if (!$i['payments']):?><li class="list-group-item small text-body-secondary">Sin pagos registrados.</li><?php endif;?>
      </ul>
    </div>
  </div>
</div>
