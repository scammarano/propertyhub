<?php require __DIR__.'/_ui.php';
$clients = $clients ?? [];
$currency = (string) ($settings['currency'] ?? 'USD');
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <form class="d-flex flex-wrap gap-2" method="get"><input type="hidden" name="route" value="cowork-clients">
    <input class="form-control form-control-sm" style="max-width:240px" name="search" value="<?=e(query_string('search'))?>" placeholder="Nombre, RIF, código o correo">
    <select class="form-select form-select-sm" style="max-width:150px" name="type"><option value="">Todos los tipos</option><?php foreach (CoworkService::CLIENT_TYPES as $k => $v):?><option value="<?=e($k)?>" <?=query_string('type')===$k?'selected':''?>><?=e($v)?></option><?php endforeach;?></select>
    <select class="form-select form-select-sm" style="max-width:150px" name="status"><option value="">Todos los estados</option><?php foreach (CoworkService::CLIENT_STATUS as $k => $v):?><option value="<?=e($k)?>" <?=query_string('status')===$k?'selected':''?>><?=e($v)?></option><?php endforeach;?></select>
    <button class="btn btn-sm btn-outline-primary"><i class="bi bi-search"></i> Filtrar</button>
  </form>
  <?php if (can('cowork.manage')):?><button class="btn btn-primary" data-bs-toggle="collapse" data-bs-target="#new-client"><i class="bi bi-plus-lg me-1"></i>Nuevo cliente</button><?php endif;?>
</div>

<?php if (can('cowork.manage')):?>
<div class="collapse mb-3" id="new-client"><div class="card"><div class="card-header"><strong>Nuevo cliente</strong><small class="d-block text-body-secondary">Una empresa con varios miembros, o una persona que alquila a su nombre. Los clientes no son residentes.</small></div><div class="card-body">
  <form method="post" action="<?=url('cowork-client-save')?>" class="row g-2"><?=csrf_field()?>
    <div class="col-md-3"><label class="form-label">Tipo</label><select class="form-select" name="client_type"><?php foreach (CoworkService::CLIENT_TYPES as $k => $v):?><option value="<?=e($k)?>"><?=e($v)?></option><?php endforeach;?></select></div>
    <div class="col-md-5"><label class="form-label">Nombre comercial o de la persona</label><input class="form-control" name="display_name" required></div>
    <div class="col-md-4"><label class="form-label">RIF / Cédula</label><input class="form-control" name="tax_id" placeholder="J-12345678-9"></div>
    <div class="col-md-6"><label class="form-label">Razón social <small class="text-body-secondary">(para la factura)</small></label><input class="form-control" name="legal_name"></div>
    <div class="col-md-3"><label class="form-label">Correo</label><input class="form-control" type="email" name="email"></div>
    <div class="col-md-3"><label class="form-label">Teléfono / WhatsApp</label><input class="form-control" name="phone"></div>
    <div class="col-md-6"><label class="form-label">Correo de facturación</label><input class="form-control" type="email" name="billing_email"></div>
    <div class="col-md-3"><label class="form-label">Estado</label><select class="form-select" name="status"><option value="active">Activo</option><option value="prospect">Prospecto</option></select></div>
    <div class="col-12"><label class="form-label">Dirección fiscal</label><input class="form-control" name="address"></div>
    <div class="col-12 d-flex justify-content-end"><button class="btn btn-primary"><i class="bi bi-check-lg me-1"></i>Crear cliente</button></div>
  </form>
</div></div></div>
<?php endif;?>

<div class="card"><div class="card-body p-0"><div class="table-responsive"><table class="table table-hover align-middle mb-0">
  <thead><tr><th>Cliente</th><th>Tipo</th><th>Contacto</th><th class="text-center">Miembros</th><th class="text-center">Contratos</th><th class="text-end">Horas de sala</th><th class="text-end">Saldo por cobrar</th><th>Estado</th></tr></thead>
  <tbody>
  <?php foreach ($clients as $c):?>
    <tr>
      <td><a class="fw-semibold text-decoration-none" href="<?=url('cowork-client', ['id' => $c['id']])?>"><?=e($c['display_name'])?></a><small class="d-block text-body-secondary"><?=e($c['client_code'])?><?= $c['tax_id'] ? ' · '.e($c['tax_id']) : '' ?></small></td>
      <td><i class="bi <?=$c['client_type']==='company'?'bi-building':'bi-person'?> me-1"></i><?=e(CoworkService::CLIENT_TYPES[$c['client_type']])?></td>
      <td><small><?=e($c['email'] ?? '')?><br><?=e($c['phone'] ?? '')?></small></td>
      <td class="text-center"><?=e($c['members'])?></td>
      <td class="text-center"><?=e($c['active_contracts'])?></td>
      <td class="text-end"><?=cw_hours($c['room_hours'])?></td>
      <td class="text-end <?=(float)$c['balance_due']>0?'text-danger fw-semibold':''?>"><?=cw_money($c['balance_due'], $currency)?></td>
      <td><?=cw_badge((string)$c['status'], CoworkService::CLIENT_STATUS)?></td>
    </tr>
  <?php endforeach;?>
  <?php if (!$clients):?><tr><td colspan="8" class="text-center text-body-secondary py-4">No hay clientes que coincidan.</td></tr><?php endif;?>
  </tbody>
</table></div></div></div>
