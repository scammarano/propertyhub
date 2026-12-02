<?php require __DIR__.'/_ui.php';
$c = $client;
$currency = (string) ($settings['currency'] ?? 'USD');
$balanceDue = array_sum(array_map(static fn($i) => in_array($i['status'], ['issued','partially_paid'], true) ? (float)$i['total'] - (float)$i['paid_amount'] : 0, $invoices));
$activeContracts = array_values(array_filter($contracts, static fn($k) => $k['status'] === 'active'));
$canManage = can('cowork.manage');
$movementLabels = ['grant' => 'Abono', 'consume' => 'Uso en reserva', 'refund' => 'Devolución', 'adjust' => 'Ajuste', 'revoke' => 'Retiro'];
$sourceLabels = ['monthly_allowance' => 'Incluidas en la mensualidad', 'office_usage' => 'Ganadas por uso de oficina', 'manual' => 'Ajuste manual'];
?>
<div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
  <div>
    <a class="text-decoration-none" href="<?=url('cowork-clients')?>"><i class="bi bi-arrow-left"></i> Clientes</a>
    <h4 class="mt-2 mb-1"><i class="bi <?=$c['client_type']==='company'?'bi-building':'bi-person'?> me-2"></i><?=e($c['display_name'])?> <?=cw_badge((string)$c['status'], CoworkService::CLIENT_STATUS)?></h4>
    <div class="text-body-secondary"><code><?=e($c['client_code'])?></code> · <?=e(CoworkService::CLIENT_TYPES[$c['client_type']])?><?= $c['tax_id'] ? ' · '.e($c['tax_id']) : '' ?><?= $c['legal_name'] ? ' · '.e($c['legal_name']) : '' ?></div>
  </div>
  <div class="d-flex gap-2">
    <?php if ($canManage):?>
      <a class="btn btn-outline-primary" href="<?=url('cowork-contracts', ['client_id' => $c['id']])?>#new-contract"><i class="bi bi-file-earmark-plus me-1"></i>Nuevo contrato</a>
      <a class="btn btn-outline-primary" href="<?=url('cowork-bookings')?>"><i class="bi bi-calendar-plus me-1"></i>Reservar</a>
      <button class="btn btn-outline-secondary" data-bs-toggle="collapse" data-bs-target="#edit-client"><i class="bi bi-pencil"></i> Editar</button>
    <?php endif;?>
  </div>
</div>

<?php if ($canManage):?>
<div class="collapse mb-3" id="edit-client"><div class="card"><div class="card-body">
  <form method="post" action="<?=url('cowork-client-save')?>" class="row g-2"><?=csrf_field()?><input type="hidden" name="id" value="<?=e($c['id'])?>">
    <div class="col-md-3"><label class="form-label">Tipo</label><select class="form-select" name="client_type"><?php foreach (CoworkService::CLIENT_TYPES as $k => $v):?><option value="<?=e($k)?>" <?=$c['client_type']===$k?'selected':''?>><?=e($v)?></option><?php endforeach;?></select></div>
    <div class="col-md-5"><label class="form-label">Nombre</label><input class="form-control" name="display_name" value="<?=e($c['display_name'])?>" required></div>
    <div class="col-md-4"><label class="form-label">RIF / Cédula</label><input class="form-control" name="tax_id" value="<?=e($c['tax_id'] ?? '')?>"></div>
    <div class="col-md-6"><label class="form-label">Razón social</label><input class="form-control" name="legal_name" value="<?=e($c['legal_name'] ?? '')?>"></div>
    <div class="col-md-3"><label class="form-label">Correo</label><input class="form-control" type="email" name="email" value="<?=e($c['email'] ?? '')?>"></div>
    <div class="col-md-3"><label class="form-label">Teléfono</label><input class="form-control" name="phone" value="<?=e($c['phone'] ?? '')?>"></div>
    <div class="col-md-6"><label class="form-label">Correo de facturación</label><input class="form-control" type="email" name="billing_email" value="<?=e($c['billing_email'] ?? '')?>"></div>
    <div class="col-md-3"><label class="form-label">Estado</label><select class="form-select" name="status"><?php foreach (CoworkService::CLIENT_STATUS as $k => $v):?><option value="<?=e($k)?>" <?=$c['status']===$k?'selected':''?>><?=e($v)?></option><?php endforeach;?></select></div>
    <div class="col-12"><label class="form-label">Dirección fiscal</label><input class="form-control" name="address" value="<?=e($c['address'] ?? '')?>"></div>
    <div class="col-12"><label class="form-label">Notas</label><textarea class="form-control" name="notes" rows="2"><?=e($c['notes'] ?? '')?></textarea></div>
    <div class="col-12 d-flex justify-content-end"><button class="btn btn-primary">Guardar cambios</button></div>
  </form>
</div></div></div>
<?php endif;?>

<div class="row g-3 mb-3">
  <?php foreach ([
    ['Contratos activos', count($activeContracts), 'bi bi-file-earmark-text', 'primary'],
    ['Horas de sala disponibles', CoworkService::fmtHours($roomHours), 'bi bi-hourglass-split', 'info'],
    ['Miembros', count(array_filter($members, static fn($m) => $m['status'] === 'active')), 'bi bi-people', 'secondary'],
    ['Saldo por cobrar', CoworkService::fmtMoney($balanceDue, $currency), 'bi bi-cash-coin', $balanceDue > 0 ? 'danger' : 'success'],
  ] as $card):?><div class="col-6 col-xl-3"><div class="metric-card h-100"><div class="metric-icon text-bg-<?=e($card[3])?>"><i class="<?=e($card[2])?>"></i></div><div><span><?=e($card[0])?></span><strong><?=e($card[1])?></strong></div></div></div><?php endforeach;?>
</div>

<div class="row g-3 mb-3">
  <div class="col-xl-6"><div class="card h-100"><div class="card-header d-flex justify-content-between align-items-center"><strong><i class="bi bi-people me-2"></i>Miembros</strong><?php if ($canManage):?><button class="btn btn-sm btn-outline-primary" data-bs-toggle="collapse" data-bs-target="#add-member"><i class="bi bi-person-plus"></i> Agregar</button><?php endif;?></div>
    <?php if ($canManage):?><div class="collapse" id="add-member"><div class="card-body border-bottom">
      <form method="post" action="<?=url('cowork-member-add')?>" class="row g-2"><?=csrf_field()?><input type="hidden" name="client_id" value="<?=e($c['id'])?>">
        <div class="col-12"><label class="form-label">Persona existente <small class="text-body-secondary">(o complete los datos para crearla)</small></label><select class="form-select" name="person_id"><option value="">— Nueva persona —</option><?php foreach ($personOptions as $p):?><option value="<?=e($p['id'])?>"><?=e($p['display_name'])?><?= $p['email'] ? ' · '.e($p['email']) : '' ?></option><?php endforeach;?></select></div>
        <div class="col-md-6"><input class="form-control" name="first_name" placeholder="Nombre"></div>
        <div class="col-md-6"><input class="form-control" name="last_name" placeholder="Apellido"></div>
        <div class="col-md-6"><input class="form-control" type="email" name="email" placeholder="Correo"></div>
        <div class="col-md-6"><input class="form-control" name="phone" placeholder="Teléfono"></div>
        <div class="col-md-6"><select class="form-select" name="member_role"><?php foreach (CoworkService::MEMBER_ROLES as $k => $v):?><option value="<?=e($k)?>" <?=$k==='member'?'selected':''?>><?=e($v)?></option><?php endforeach;?></select></div>
        <div class="col-md-6 d-flex align-items-center"><div class="form-check"><input class="form-check-input" type="checkbox" name="can_book_rooms" value="1" id="can-book" checked><label class="form-check-label" for="can-book">Puede reservar salas</label></div></div>
        <div class="col-12 d-flex justify-content-end"><button class="btn btn-primary btn-sm">Agregar miembro</button></div>
      </form>
    </div></div><?php endif;?>
    <div class="card-body p-0"><div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead><tr><th>Persona</th><th>Rol</th><th>Salas</th><th>Estado</th><th></th></tr></thead><tbody>
      <?php foreach ($members as $m):?><tr class="<?=$m['status']!=='active'?'text-body-secondary':''?>"><td><?=e($m['display_name'])?><small class="d-block text-body-secondary"><?=e($m['email'] ?? '')?></small></td><td><?=e(CoworkService::MEMBER_ROLES[$m['member_role']])?></td><td><?=(int)$m['can_book_rooms']?'<i class="bi bi-check-lg text-success"></i>':'—'?></td><td><?=cw_badge((string)$m['status'], ['active' => 'Activo', 'inactive' => 'Inactivo'])?></td>
        <td class="text-end"><?php if ($canManage) echo cw_post_button('cowork-member-status', ['member_id' => $m['id'], 'status' => $m['status']==='active'?'inactive':'active'], $m['status']==='active'?'Desactivar':'Activar');?></td></tr><?php endforeach;?>
      <?php if (!$members):?><tr><td colspan="5" class="text-body-secondary p-3">Sin miembros.</td></tr><?php endif;?>
    </tbody></table></div></div>
  </div></div>

  <div class="col-xl-6"><div class="card h-100"><div class="card-header"><strong><i class="bi bi-file-earmark-text me-2"></i>Contratos</strong></div><div class="card-body p-0"><div class="table-responsive"><table class="table table-sm align-middle mb-0">
    <thead><tr><th>Contrato</th><th>Espacio</th><th>Modo</th><th class="text-end">Precio</th><th>Vigencia</th><th>Estado</th></tr></thead><tbody>
    <?php foreach ($contracts as $k):?><tr><td><code><?=e($k['contract_number'])?></code><small class="d-block text-body-secondary"><?=e($k['plan_name'] ?? 'Sin tarifa')?></small></td><td><?=e(CoworkService::SPACE_KINDS[$k['space_kind']])?><small class="d-block"><?=e($k['area_name'] ?? '')?></small></td><td><?=e(CoworkService::RENTAL_MODES[$k['rental_mode']])?></td><td class="text-end"><?=cw_money($k['price'], (string)$k['currency'])?></td><td><small><?=cw_dt($k['starts_on'], 'd/m/Y')?> → <?= $k['ends_on'] ? cw_dt($k['ends_on'], 'd/m/Y') : 'indef.' ?></small></td><td><?=cw_badge((string)$k['status'], CoworkService::CONTRACT_STATUS)?></td></tr><?php endforeach;?>
    <?php if (!$contracts):?><tr><td colspan="6" class="text-body-secondary p-3">Sin contratos.</td></tr><?php endif;?>
    </tbody></table></div></div></div></div>
</div>

<div class="row g-3 mb-3">
  <div class="col-xl-6"><div class="card h-100"><div class="card-header d-flex justify-content-between align-items-center"><strong><i class="bi bi-hourglass-split me-2"></i>Horas de sala · <?=cw_hours($roomHours)?> disponibles</strong><?php if ($canManage):?><button class="btn btn-sm btn-outline-primary" data-bs-toggle="collapse" data-bs-target="#adjust-hours">Ajustar</button><?php endif;?></div>
    <?php if ($canManage):?><div class="collapse" id="adjust-hours"><div class="card-body border-bottom">
      <form method="post" action="<?=url('cowork-room-hours-adjust')?>" class="row g-2 align-items-end"><?=csrf_field()?><input type="hidden" name="client_id" value="<?=e($c['id'])?>">
        <div class="col-md-3"><label class="form-label">Horas</label><input class="form-control" name="hours" placeholder="+2 o -1.5" required></div>
        <div class="col-md-4"><label class="form-label">Vence <small class="text-body-secondary">(si suma)</small></label><input class="form-control" type="date" name="expires_on"></div>
        <div class="col-md-5"><label class="form-label">Motivo</label><input class="form-control" name="notes" placeholder="Cortesía, corrección…"></div>
        <div class="col-12 d-flex justify-content-end"><button class="btn btn-sm btn-primary">Aplicar ajuste</button></div>
      </form>
    </div></div><?php endif;?>
    <div class="card-body p-0"><div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead><tr><th>Origen</th><th class="text-end">Horas</th><th class="text-end">Quedan</th><th>Vence</th></tr></thead><tbody>
      <?php foreach ($grants as $g): $expired = $g['expires_at'] && strtotime((string)$g['expires_at']) < time();?><tr class="<?=($expired || $g['status']!=='active')?'text-body-secondary':''?>"><td><?=e($sourceLabels[$g['source']] ?? $g['source'])?><small class="d-block"><?=e($g['contract_number'] ?? $g['booking_code'] ?? $g['notes'] ?? '')?></small></td><td class="text-end"><?=cw_hours($g['hours'])?></td><td class="text-end"><?=cw_hours($g['remaining_hours'])?></td><td><small><?= $g['status']!=='active' ? 'Retirada' : ($g['expires_at'] ? cw_dt($g['expires_at'], 'd/m/Y').($expired?' (vencida)':'') : 'No vence') ?></small></td></tr><?php endforeach;?>
      <?php if (!$grants):?><tr><td colspan="4" class="text-body-secondary p-3">Sin horas de sala. Se acreditan con la mensualidad o con el alquiler de oficina por horas o días.</td></tr><?php endif;?>
    </tbody></table></div></div>
    <?php if ($movements):?><details class="card-footer small"><summary>Movimientos</summary><table class="table table-sm mb-0 mt-2"><tbody><?php foreach ($movements as $mv):?><tr><td><?=cw_dt($mv['created_at'])?></td><td><?=e($movementLabels[$mv['movement_type']] ?? $mv['movement_type'])?></td><td class="text-end <?=(float)$mv['hours']<0?'text-danger':'text-success'?>"><?=(float)$mv['hours']>0?'+':''?><?=cw_hours($mv['hours'])?></td><td><?=e($mv['booking_code'] ?? $mv['notes'] ?? '')?></td></tr><?php endforeach;?></tbody></table></details><?php endif;?>
  </div></div>

  <div class="col-xl-6"><div class="card h-100"><div class="card-header"><strong><i class="bi bi-calendar-week me-2"></i>Reservas recientes y próximas</strong></div><div class="card-body p-0"><div class="table-responsive"><table class="table table-sm align-middle mb-0">
    <thead><tr><th>Fecha</th><th>Espacio</th><th class="text-end">Horas</th><th class="text-end">Monto</th><th>Estado</th></tr></thead><tbody>
    <?php foreach (array_reverse($bookings) as $b):?><tr><td><small><?=cw_dt($b['starts_at'])?>–<?=cw_dt($b['ends_at'], 'H:i')?></small><small class="d-block text-body-secondary"><?=e($b['booking_code'])?></small></td><td><?=e($b['area_name'])?><small class="d-block text-body-secondary"><?=e($b['person_name'] ?? '')?></small></td><td class="text-end"><?=cw_hours($b['hours'])?><?php if ((float)$b['credit_hours'] > 0):?><small class="d-block text-info"><?=cw_hours($b['credit_hours'])?> incluidas</small><?php endif;?></td><td class="text-end"><?=cw_money($b['amount'], (string)$b['currency'])?></td><td><?=cw_badge((string)$b['status'], CoworkService::BOOKING_STATUS)?></td></tr><?php endforeach;?>
    <?php if (!$bookings):?><tr><td colspan="5" class="text-body-secondary p-3">Sin reservas en los últimos 60 días.</td></tr><?php endif;?>
    </tbody></table></div></div></div></div>
</div>

<?php if (can('cowork.billing')):?>
<div class="card"><div class="card-header d-flex justify-content-between align-items-center"><strong><i class="bi bi-receipt me-2"></i>Facturas</strong><?=cw_post_button('cowork-invoice-manual', ['client_id' => $c['id']], '<i class="bi bi-plus-lg"></i> Factura manual', 'btn btn-sm btn-outline-primary')?></div><div class="card-body p-0"><div class="table-responsive"><table class="table table-sm align-middle mb-0">
  <thead><tr><th>Número</th><th>Período</th><th>Emisión</th><th>Vence</th><th class="text-end">Total</th><th class="text-end">Pagado</th><th>Estado</th></tr></thead><tbody>
  <?php foreach ($invoices as $i):?><tr><td><a href="<?=url('cowork-invoice', ['id' => $i['id']])?>"><?=e($i['invoice_number'])?></a></td><td><?= $i['period_start'] ? e(substr((string)$i['period_start'], 0, 7)) : '—' ?></td><td><?=cw_dt($i['issue_date'], 'd/m/Y')?></td><td class="<?=!empty($i['overdue'])?'text-danger fw-semibold':''?>"><?=cw_dt($i['due_date'], 'd/m/Y')?></td><td class="text-end"><?=cw_money($i['total'], (string)$i['currency'])?></td><td class="text-end"><?=cw_money($i['paid_amount'], (string)$i['currency'])?></td><td><?=cw_badge((string)$i['status'], CoworkService::INVOICE_STATUS)?></td></tr><?php endforeach;?>
  <?php if (!$invoices):?><tr><td colspan="7" class="text-body-secondary p-3">Sin facturas.</td></tr><?php endif;?>
  </tbody></table></div></div></div>
<?php endif;?>
