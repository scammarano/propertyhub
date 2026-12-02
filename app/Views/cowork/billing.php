<?php require __DIR__.'/_ui.php';
$s = $settings;
$totals = ['draft' => 0, 'open' => 0.0, 'overdue' => 0.0, 'paid' => 0.0];
foreach ($invoices as $i) {
    if ($i['status'] === 'draft') $totals['draft']++;
    if (in_array($i['status'], ['issued', 'partially_paid'], true)) { $totals['open'] += (float)$i['total'] - (float)$i['paid_amount']; if (!empty($i['overdue'])) $totals['overdue'] += (float)$i['total'] - (float)$i['paid_amount']; }
    if ($i['status'] !== 'void') $totals['paid'] += (float)$i['paid_amount'];
}
$currency = (string) $s['currency'];
?>
<div class="row g-3 mb-3">
  <div class="col-xl-5"><div class="card h-100"><div class="card-header"><strong><i class="bi bi-magic me-2"></i>Preparar facturas del mes</strong></div><div class="card-body">
    <p class="small text-body-secondary">Crea un borrador por cliente con las mensualidades del período (prorrateadas si el contrato empieza o termina en el mes) y las reservas con cobro aún no facturadas. También acredita las horas de sala incluidas del mes. Revise los borradores y emítalos; los pagos se registran a mano.</p>
    <form method="post" action="<?=url('cowork-invoices-generate')?>" class="d-flex gap-2" onsubmit="return confirm('¿Preparar los borradores del período seleccionado?');"><?=csrf_field()?>
      <input class="form-control" type="month" name="period" value="<?=e($period)?>" required>
      <button class="btn btn-primary text-nowrap"><i class="bi bi-receipt me-1"></i>Preparar borradores</button>
    </form>
    <hr>
    <form method="post" action="<?=url('cowork-invoice-manual')?>" class="d-flex gap-2"><?=csrf_field()?>
      <select class="form-select" name="client_id" required><option value="">Factura manual para…</option><?php foreach ($clientOptions as $c):?><option value="<?=e($c['id'])?>"><?=e($c['display_name'])?></option><?php endforeach;?></select>
      <button class="btn btn-outline-primary text-nowrap">Crear</button>
    </form>
  </div></div></div>
  <div class="col-xl-7"><div class="row g-3">
    <?php foreach ([
      ['Borradores', (string)$totals['draft'], 'bi bi-pencil-square', 'secondary', ['status' => 'draft']],
      ['Por cobrar', CoworkService::fmtMoney($totals['open'], $currency), 'bi bi-hourglass', 'primary', ['status' => 'open']],
      ['Vencido', CoworkService::fmtMoney($totals['overdue'], $currency), 'bi bi-exclamation-triangle', 'danger', ['status' => 'open']],
      ['Cobrado (lista)', CoworkService::fmtMoney($totals['paid'], $currency), 'bi bi-cash-coin', 'success', ['status' => 'paid']],
    ] as $card):?><div class="col-6"><a class="text-decoration-none" href="<?=url('cowork-billing', $card[4])?>"><div class="metric-card h-100"><div class="metric-icon text-bg-<?=e($card[3])?>"><i class="<?=e($card[2])?>"></i></div><div><span><?=e($card[0])?></span><strong><?=e($card[1])?></strong></div></div></a></div><?php endforeach;?>
  </div></div>
</div>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
  <form class="d-flex flex-wrap gap-2" method="get"><input type="hidden" name="route" value="cowork-billing">
    <select class="form-select form-select-sm" style="max-width:200px" name="client_id"><option value="">Todos los clientes</option><?php foreach ($clientOptions as $c):?><option value="<?=e($c['id'])?>" <?=query_int('client_id')===(int)$c['id']?'selected':''?>><?=e($c['display_name'])?></option><?php endforeach;?></select>
    <select class="form-select form-select-sm" style="max-width:170px" name="status"><option value="">Todos los estados</option><option value="open" <?=query_string('status')==='open'?'selected':''?>>Pendientes de cobro</option><?php foreach (CoworkService::INVOICE_STATUS as $k => $v):?><option value="<?=e($k)?>" <?=query_string('status')===$k?'selected':''?>><?=e($v)?></option><?php endforeach;?></select>
    <input class="form-control form-control-sm" style="max-width:160px" type="month" name="period" value="<?=e(query_string('period'))?>">
    <button class="btn btn-sm btn-outline-primary"><i class="bi bi-search"></i> Filtrar</button>
  </form>
  <button class="btn btn-sm btn-outline-secondary" data-bs-toggle="collapse" data-bs-target="#billing-settings"><i class="bi bi-gear me-1"></i>Configuración</button>
</div>

<div class="collapse mb-3" id="billing-settings"><div class="card"><div class="card-body">
  <form method="post" action="<?=url('cowork-settings-save')?>" class="row g-2 align-items-end"><?=csrf_field()?>
    <div class="col-md-2"><label class="form-label">Moneda</label><input class="form-control text-uppercase" name="currency" maxlength="3" value="<?=e($s['currency'])?>"></div>
    <div class="col-md-2"><label class="form-label">Impuesto</label><input class="form-control" name="tax_label" value="<?=e($s['tax_label'])?>"></div>
    <div class="col-md-2"><label class="form-label">% impuesto</label><input class="form-control" name="tax_rate" inputmode="decimal" value="<?=e(rtrim(rtrim((string)$s['tax_rate'], '0'), '.'))?>"></div>
    <div class="col-md-2"><label class="form-label">Prefijo</label><input class="form-control text-uppercase" name="invoice_prefix" value="<?=e($s['invoice_prefix'])?>"></div>
    <div class="col-md-2"><label class="form-label">Días para pagar</label><input class="form-control" type="number" min="0" max="120" name="invoice_due_days" value="<?=e($s['invoice_due_days'])?>"></div>
    <div class="col-md-2"><label class="form-label">Tarifa sala/hora</label><input class="form-control" name="room_hourly_rate" inputmode="decimal" value="<?=e($s['room_hourly_rate'])?>" title="Se usa cuando la sala no tiene tarifa propia"></div>
    <div class="col-12 d-flex justify-content-between align-items-center"><small class="text-body-secondary">La tarifa por hora de cada sala se toma de su ficha en Áreas (tarifa base); si está en 0, se usa la de aquí.</small><button class="btn btn-primary btn-sm">Guardar</button></div>
  </form>
</div></div></div>

<div class="card"><div class="card-body p-0"><div class="table-responsive"><table class="table table-hover align-middle mb-0">
  <thead><tr><th>Número</th><th>Cliente</th><th>Período</th><th>Emisión</th><th>Vence</th><th class="text-end">Total</th><th class="text-end">Saldo</th><th>Estado</th></tr></thead><tbody>
  <?php foreach ($invoices as $i):?>
    <tr>
      <td><a class="fw-semibold" href="<?=url('cowork-invoice', ['id' => $i['id']])?>"><?=e($i['invoice_number'])?></a></td>
      <td><a href="<?=url('cowork-client', ['id' => $i['client_id']])?>"><?=e($i['client_name'])?></a></td>
      <td><?= $i['period_start'] ? e(substr((string)$i['period_start'], 0, 7)) : '—' ?></td>
      <td><?=cw_dt($i['issue_date'], 'd/m/Y')?></td>
      <td class="<?=!empty($i['overdue'])?'text-danger fw-semibold':''?>"><?=cw_dt($i['due_date'], 'd/m/Y')?></td>
      <td class="text-end"><?=cw_money($i['total'], (string)$i['currency'])?></td>
      <td class="text-end"><?= in_array($i['status'], ['issued','partially_paid'], true) ? cw_money((float)$i['total'] - (float)$i['paid_amount'], (string)$i['currency']) : '—' ?></td>
      <td><?=cw_badge((string)$i['status'], CoworkService::INVOICE_STATUS)?><?= !empty($i['overdue']) ? ' <span class="badge text-bg-danger">Vencida</span>' : '' ?></td>
    </tr>
  <?php endforeach;?>
  <?php if (!$invoices):?><tr><td colspan="8" class="text-center text-body-secondary py-4">No hay facturas con estos filtros.</td></tr><?php endif;?>
  </tbody></table></div></div></div>
