<?php require __DIR__.'/_ui.php';
$s = $settings;
$vendorLabels = CoworkAccessService::VENDOR_LABELS;
$vendorBadge = ['unifi' => 'primary', 'zkteco' => 'success', 'relay' => 'warning', 'none' => 'secondary', 'other' => 'info'];
$syncLabels = ['synced' => 'Activo', 'pending' => 'En cola', 'error' => 'Error', 'disabled' => 'Sin acceso'];
$areaOptions = $areas;
$hasZk = (bool) array_filter($doors, static fn($d) => $d['vendor'] === 'zkteco');
?>
<div class="alert alert-light border d-flex gap-3 small"><i class="bi bi-diagram-3 fs-5 text-primary"></i><div>
  <strong>Diseño primero, conexión después.</strong> Cada área declara si tiene control de acceso y cada puerta su papel. Detrás de una puerta puede haber UniFi, ZKTeco o un relé; Property entrega a cada sistema la credencial que entiende:
  UniFi (usuario con horario y PIN, o QR de visitante), ZKTeco (número de credencial que Property convierte en QR) y relé (apertura desde Mi Espacio o el panel). El miembro nunca ve qué hay detrás.
</div></div>

<?php if ($warnings):?><div class="alert alert-warning"><strong><i class="bi bi-exclamation-triangle me-1"></i>Revise el diseño</strong><ul class="mb-0 mt-1 small"><?php foreach ($warnings as $w):?><li><?=e($w)?></li><?php endforeach;?></ul></div><?php endif;?>

<div class="card mb-3"><div class="card-header"><strong><i class="bi bi-grid-3x3-gap me-2"></i>1 · Áreas</strong><small class="d-block text-body-secondary">Si un área no tiene control de acceso, reservarla no genera credenciales (por ejemplo, una terraza o un salón abierto).</small></div>
  <div class="card-body p-0"><div class="table-responsive"><table class="table table-sm align-middle mb-0">
    <thead><tr><th>Área</th><th>Tipo</th><th>Reservable</th><th>Puertas</th><th>Control de acceso</th></tr></thead><tbody>
    <?php foreach ($areas as $a):?><tr>
      <td><strong><?=e($a['name'])?></strong><small class="d-block text-body-secondary"><?=e($a['code'])?></small></td>
      <td><?=e($a['area_type'] === 'office' ? 'Oficina' : ($a['area_type'] === 'reservable' ? 'Sala' : ucfirst((string)$a['area_type'])))?></td>
      <td><?=(int)$a['is_reservable'] ? '<i class="bi bi-check-lg text-success"></i>' : '—'?></td>
      <td><?=e($a['doors'])?></td>
      <td><form method="post" action="<?=url('cowork-area-access-save')?>" class="d-flex gap-1"><?=csrf_field()?><input type="hidden" name="area_id" value="<?=e($a['id'])?>">
        <select class="form-select form-select-sm" name="access_control" onchange="this.form.submit()"><option value="none" <?=$a['access_control']==='none'?'selected':''?>>Sin control de acceso</option><option value="controlled" <?=$a['access_control']==='controlled'?'selected':''?>>Con puerta controlada</option></select></form></td>
    </tr><?php endforeach;?>
    </tbody></table></div></div></div>

<div class="card mb-3"><div class="card-header"><strong><i class="bi bi-door-open me-2"></i>2 · Puertas y su conexión</strong><small class="d-block text-body-secondary">La conexión (UniFi, ZKTeco, relé) se hace al adoptar la puerta en <a href="<?=url('access')?>">Accesos</a>. Aquí se define su papel.</small></div>
  <div class="card-body p-0"><div class="table-responsive"><table class="table table-sm align-middle mb-0">
    <thead><tr><th>Puerta</th><th>Sistema</th><th>Área</th><th class="text-center" title="Incluida para miembros con contrato">Principal</th><th class="text-center" title="Incluida en invitaciones y reservas">Visitantes</th><th class="text-center" title="Genera QR, PIN o usuario en su sistema">Emite credencial</th><th class="text-center">Abrir desde la app</th><?php if ($hasZk):?><th>Nivel ZKBio</th><?php endif;?><th></th></tr></thead><tbody>
    <?php foreach ($doors as $d): $fid = 'door'.$d['access_point_id'];?><tr>
      <td><strong><?=e($d['name'])?></strong></td>
      <td><span class="badge text-bg-<?=e($vendorBadge[$d['vendor']] ?? 'secondary')?>"><?=e($vendorLabels[$d['vendor']] ?? $d['vendor'])?></span><?php if (in_array($d['vendor'], ['unifi','zkteco'], true) && empty($vendorsEnabled[$d['vendor']])):?><small class="d-block text-danger">No habilitado</small><?php endif;?></td>
      <td><select class="form-select form-select-sm" name="area_id" form="<?=$fid?>"><option value="0">— Ninguna (solo entrada) —</option><?php foreach ($areaOptions as $a):?><option value="<?=e($a['id'])?>" <?=(int)$d['area_id']===(int)$a['id']?'selected':''?>><?=e($a['name'])?></option><?php endforeach;?></select></td>
      <?php foreach (['is_main_entrance' => 'main', 'visitor_access' => 'visitor', 'issues_credentials' => 'issues_credentials', 'app_open' => 'app_open'] as $field => $key):?>
        <td class="text-center"><input class="form-check-input" type="checkbox" name="<?=$field?>" value="1" form="<?=$fid?>" <?=$d[$key]?'checked':''?> <?=$field==='issues_credentials' && !in_array($d['vendor'], ['unifi','zkteco'], true) ? 'disabled title="Este sistema no emite credenciales"' : ''?>></td>
      <?php endforeach;?>
      <?php if ($hasZk):?><td><?php if ($d['vendor'] === 'zkteco'):?><input class="form-control form-control-sm" name="zk_access_level_ids" form="<?=$fid?>" value="<?=e(implode(',', (array)($d['config']['zk_access_level_ids'] ?? [])))?>" placeholder="IDs separados por coma"><?php endif;?></td><?php endif;?>
      <td><form method="post" action="<?=url('cowork-door-save')?>" id="<?=$fid?>"><?=csrf_field()?><input type="hidden" name="access_point_id" value="<?=e($d['access_point_id'])?>"><button class="btn btn-sm btn-outline-primary">Guardar</button></form></td>
    </tr><?php endforeach;?>
    <?php if (!$doors):?><tr><td colspan="9" class="text-center text-body-secondary py-4">Aún no hay puertas. Adopte las puertas desde UniFi, ZKTeco o cree accesos de relé en Accesos.</td></tr><?php endif;?>
    </tbody></table></div></div></div>

<div class="row g-3 mb-3">
  <div class="col-xl-6"><div class="card h-100"><div class="card-header"><strong><i class="bi bi-sliders me-2"></i>3 · Credenciales y Mi Espacio</strong></div><div class="card-body">
    <form method="post" action="<?=url('cowork-access-settings-save')?>" class="row g-2"><?=csrf_field()?>
      <div class="col-12"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" name="member_sync_enabled" value="1" id="ms" <?=!empty($s['member_sync_enabled'])?'checked':''?>><label class="form-check-label" for="ms">Alta automática de miembros con contrato mensual en cada sistema</label></div></div>
      <div class="col-12"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" name="member_pin_enabled" value="1" id="mp" <?=!empty($s['member_pin_enabled'])?'checked':''?>><label class="form-check-label" for="mp">PIN de 6 dígitos para miembros (UniFi)</label></div></div>
      <div class="col-12"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" name="booking_qr_enabled" value="1" id="bq" <?=!empty($s['booking_qr_enabled'])?'checked':''?>><label class="form-check-label" for="bq">Credencial por cada reserva (en las áreas con control de acceso)</label></div></div>
      <div class="col-6"><label class="form-label small">Margen de la credencial (min antes/después)</label><input class="form-control" type="number" min="0" max="120" name="access_margin_minutes" value="<?=e($s['access_margin_minutes'])?>"></div>
      <div class="col-6"><label class="form-label small">Cancelar desde Mi Espacio hasta (min antes)</label><input class="form-control" type="number" min="0" max="1440" name="portal_cancel_minutes" value="<?=e($s['portal_cancel_minutes'])?>"></div>
      <div class="col-6"><label class="form-label small">Reserva máxima en Mi Espacio (h)</label><input class="form-control" name="portal_max_booking_hours" inputmode="decimal" value="<?=e($s['portal_max_booking_hours'])?>"></div>
      <div class="col-6"><label class="form-label small">Reservar con hasta (días)</label><input class="form-control" type="number" min="1" max="365" name="portal_booking_days_ahead" value="<?=e($s['portal_booking_days_ahead'])?>"></div>
      <div class="col-12"><hr class="my-1"><strong class="small">ZKTeco (ZKBio)</strong></div>
      <div class="col-4"><label class="form-label small">Departamento del Cowork</label><input class="form-control" name="zk_dept_code" value="<?=e($s['zk_dept_code'] ?? '')?>" placeholder="COWORK"></div>
      <div class="col-4"><label class="form-label small">Persona anfitriona (PIN)</label><input class="form-control" name="zk_host_pin" value="<?=e($s['zk_host_pin'] ?? '')?>" placeholder="Recepción"></div>
      <div class="col-4"><label class="form-label small">Dígitos de credencial</label><input class="form-control" type="number" min="6" max="10" name="card_number_digits" value="<?=e($s['card_number_digits'] ?? 8)?>"></div>
      <div class="col-12"><small class="text-body-secondary">Property genera un número de credencial y lo entrega como QR. Los lectores QR de ZKTeco lo leen como una tarjeta (Wiegand). Con 8 dígitos o menos cabe en Wiegand 26/34.</small></div>
      <div class="col-12 d-flex justify-content-end"><button class="btn btn-primary btn-sm">Guardar</button></div>
    </form>
  </div></div></div>
  <div class="col-xl-6"><div class="card h-100"><div class="card-header"><strong><i class="bi bi-qr-code me-2"></i>¿Un solo QR para todas las puertas?</strong></div><div class="card-body small">
    <p>Si todas las puertas de una credencial son de un mismo sistema, el miembro o invitado recibe <strong>un solo QR</strong>.</p>
    <p>Cuando se combinan sistemas (por ejemplo, la entrada en ZKTeco y la sala en UniFi), Mi Espacio muestra <strong>un pase con un QR por sistema</strong>, cada uno rotulado con sus puertas, porque UniFi genera sus propios QR y su API no documenta aceptar códigos externos (pendiente de confirmar en la consola real).</p>
    <p class="mb-0">Las puertas de relé no usan QR: se abren desde Mi Espacio dentro del horario o la reserva.</p>
  </div></div></div>
</div>

<div class="card"><div class="card-header d-flex justify-content-between align-items-center"><div><strong><i class="bi bi-people me-2"></i>Miembros en los sistemas de acceso</strong><small class="d-block text-body-secondary">Se ajusta solo al crear, suspender o finalizar contratos y al activar o desactivar miembros.</small></div>
  <?php if ($accessEnabled) echo cw_post_button('cowork-access-sync-all', [], '<i class="bi bi-arrow-repeat me-1"></i>Revisar todos', 'btn btn-sm btn-outline-primary');?></div>
  <div class="card-body p-0"><div class="table-responsive"><table class="table table-sm align-middle mb-0">
    <thead><tr><th>Persona</th><th>Cliente</th><th>Sistema</th><th>Estado</th><th>Puertas</th><th>Credencial</th><th>Actualizado</th><th></th></tr></thead><tbody>
    <?php foreach ($identities as $i): $doorsList = json_decode((string)$i['doors_json'], true) ?: [];?>
      <tr><td><?=e($i['display_name'])?></td><td><small><?=e($i['clients'] ?? '')?></small></td>
        <td><span class="badge text-bg-<?=e($vendorBadge[$i['provider']] ?? 'secondary')?>"><?=e($vendorLabels[$i['provider']] ?? $i['provider'])?></span></td>
        <td><?=cw_badge((string)$i['sync_status'], $syncLabels)?><?php if ($i['last_error']):?><small class="d-block text-danger"><?=e(mb_strimwidth((string)$i['last_error'], 0, 80, '…'))?></small><?php endif;?></td>
        <td><small><?=e(implode(', ', array_column($doorsList, 'name')))?></small></td>
        <td><small><?= $i['provider'] === 'zkteco' ? 'Credencial '.e($i['card_number'] ?? '—') : ($i['pin_encrypted'] ? 'PIN asignado' : 'Usuario') ?></small></td>
        <td><small><?=cw_dt($i['synced_at'] ?? $i['updated_at'], 'd/m H:i')?></small></td>
        <td class="text-end text-nowrap"><?php if ($accessEnabled):?><?=cw_post_button('cowork-access-sync-person', ['person_id' => $i['person_id']], '<i class="bi bi-arrow-repeat"></i>')?><?php if ($i['provider'] === 'unifi'):?> <?=cw_post_button('cowork-access-sync-person', ['person_id' => $i['person_id'], 'regenerate_pin' => 1], '<i class="bi bi-key"></i>', 'btn btn-sm btn-outline-warning', '¿Generar un PIN nuevo? El anterior deja de funcionar.')?><?php endif;?><?php endif;?></td></tr>
    <?php endforeach;?>
    <?php if (!$identities):?><tr><td colspan="8" class="text-center text-body-secondary py-4">Aún no hay miembros dados de alta. Se crean al activar un contrato mensual.</td></tr><?php endif;?>
    </tbody></table></div></div></div>
