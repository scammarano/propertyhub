<?php require __DIR__.'/_ui.php';
$s = $settings;
$areaNames = [];
foreach (array_merge($spaces['offices'], $spaces['rooms']) as $a) $areaNames[(int) $a['id']] = $a['name'];
$mainDoors = array_values(array_filter($doors, static fn($d) => $d['main']));
$spacesWithDoor = [];
foreach ($doors as $d) if ($d['area_id']) $spacesWithDoor[$d['area_id']][] = $d['name'];
$syncLabels = ['synced' => 'Activo', 'pending' => 'En cola', 'error' => 'Error', 'disabled' => 'Sin acceso'];
?>
<?php if (!$accessEnabled):?>
<div class="alert alert-warning d-flex gap-3"><i class="bi bi-plug fs-4"></i><div><strong>UniFi no está habilitado en este Node.</strong> Mi Espacio y las reservas funcionan, pero sin QR ni altas automáticas. Habilite el conector UniFi en Sistemas conectados, configure el Edge Agent y adopte las puertas en <a href="<?=url('unifi-lab')?>">UniFi</a>.</div></div>
<?php endif;?>

<div class="row g-3 mb-3">
  <div class="col-xl-7"><div class="card h-100"><div class="card-header"><strong><i class="bi bi-door-open me-2"></i>Puertas usadas por el Cowork</strong></div><div class="card-body">
    <p class="small text-body-secondary">Cada credencial (miembro, reserva o pase del día) abre las <strong>puertas principales</strong> más la puerta del espacio correspondiente. Marque las principales como <em>puerta de visitantes</em> y asigne cada puerta de oficina o sala a su área en <a href="<?=url('access')?>">Accesos</a>.</p>
    <div class="mb-2"><strong>Principales:</strong> <?php if ($mainDoors):?><?php foreach ($mainDoors as $d):?><span class="badge text-bg-primary me-1"><?=e($d['name'])?></span><?php endforeach;?><?php else:?><span class="text-danger">ninguna marcada</span><?php endif;?></div>
    <div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead><tr><th>Espacio</th><th>Tipo</th><th>Puerta UniFi</th></tr></thead><tbody>
      <?php foreach ($spaces['offices'] as $a):?><tr><td><?=e($a['name'])?></td><td>Oficina</td><td><?= isset($spacesWithDoor[(int)$a['id']]) ? e(implode(', ', $spacesWithDoor[(int)$a['id']])) : '<span class="text-body-secondary">Solo puertas principales</span>' ?></td></tr><?php endforeach;?>
      <?php foreach ($spaces['rooms'] as $a):?><tr><td><?=e($a['name'])?></td><td>Sala</td><td><?= isset($spacesWithDoor[(int)$a['id']]) ? e(implode(', ', $spacesWithDoor[(int)$a['id']])) : '<span class="text-body-secondary">Solo puertas principales</span>' ?></td></tr><?php endforeach;?>
    </tbody></table></div>
  </div></div></div>
  <div class="col-xl-5"><div class="card h-100"><div class="card-header"><strong><i class="bi bi-sliders me-2"></i>Configuración</strong></div><div class="card-body">
    <form method="post" action="<?=url('cowork-access-settings-save')?>" class="row g-2"><?=csrf_field()?>
      <div class="col-12"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" name="member_sync_enabled" value="1" id="ms" <?=!empty($s['member_sync_enabled'])?'checked':''?>><label class="form-check-label" for="ms">Alta automática en UniFi de miembros con contrato mensual</label></div></div>
      <div class="col-12"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" name="member_pin_enabled" value="1" id="mp" <?=!empty($s['member_pin_enabled'])?'checked':''?>><label class="form-check-label" for="mp">Asignar PIN de 6 dígitos a cada miembro</label></div></div>
      <div class="col-12"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" name="booking_qr_enabled" value="1" id="bq" <?=!empty($s['booking_qr_enabled'])?'checked':''?>><label class="form-check-label" for="bq">QR de acceso por cada reserva</label></div></div>
      <div class="col-6"><label class="form-label small">Margen del QR (min antes/después)</label><input class="form-control" type="number" min="0" max="120" name="access_margin_minutes" value="<?=e($s['access_margin_minutes'])?>"></div>
      <div class="col-6"><label class="form-label small">Cancelar desde Mi Espacio hasta (min antes)</label><input class="form-control" type="number" min="0" max="1440" name="portal_cancel_minutes" value="<?=e($s['portal_cancel_minutes'])?>"></div>
      <div class="col-6"><label class="form-label small">Reserva máxima en Mi Espacio (h)</label><input class="form-control" name="portal_max_booking_hours" inputmode="decimal" value="<?=e($s['portal_max_booking_hours'])?>"></div>
      <div class="col-6"><label class="form-label small">Reservar con hasta (días)</label><input class="form-control" type="number" min="1" max="365" name="portal_booking_days_ahead" value="<?=e($s['portal_booking_days_ahead'])?>"></div>
      <div class="col-12 d-flex justify-content-end"><button class="btn btn-primary btn-sm">Guardar</button></div>
    </form>
  </div></div></div>
</div>

<div class="card"><div class="card-header d-flex justify-content-between align-items-center"><div><strong><i class="bi bi-people me-2"></i>Miembros en UniFi</strong><small class="d-block text-body-secondary">Usuario permanente con el horario del contrato. Se ajusta solo al crear, suspender o finalizar contratos y al activar o desactivar miembros.</small></div>
  <?php if ($accessEnabled) echo cw_post_button('cowork-access-sync-all', [], '<i class="bi bi-arrow-repeat me-1"></i>Revisar todos', 'btn btn-sm btn-outline-primary');?></div>
  <div class="card-body p-0"><div class="table-responsive"><table class="table table-sm align-middle mb-0">
    <thead><tr><th>Persona</th><th>Cliente</th><th>Estado</th><th>Puertas</th><th>Horario</th><th>Usuario UniFi</th><th>Actualizado</th><th></th></tr></thead><tbody>
    <?php foreach ($identities as $i): $doorsList = json_decode((string)$i['doors_json'], true) ?: []; $week = json_decode((string)$i['schedule_json'], true) ?: [];
      $sched = []; foreach (['monday'=>'Lu','tuesday'=>'Ma','wednesday'=>'Mi','thursday'=>'Ju','friday'=>'Vi','saturday'=>'Sá','sunday'=>'Do'] as $k => $l) foreach ((array)($week[$k] ?? []) as $r) $sched[$l.' '.substr($r['start_time'],0,5).'–'.substr($r['end_time'],0,5)] = true;?>
      <tr><td><?=e($i['display_name'])?></td><td><small><?=e($i['clients'] ?? '')?></small></td>
        <td><?=cw_badge((string)$i['sync_status'], $syncLabels)?><?php if ($i['last_error']):?><small class="d-block text-danger"><?=e(mb_strimwidth((string)$i['last_error'], 0, 80, '…'))?></small><?php endif;?></td>
        <td><small><?=e(implode(', ', array_column($doorsList, 'name')))?></small></td>
        <td><small><?=e(implode(' · ', array_slice(array_keys($sched), 0, 7)))?></small></td>
        <td><small><code><?=e($i['external_user_id'] ? substr((string)$i['external_user_id'], 0, 8).'…' : '—')?></code></small></td>
        <td><small><?=cw_dt($i['synced_at'] ?? $i['updated_at'], 'd/m H:i')?></small></td>
        <td class="text-end text-nowrap"><?php if ($accessEnabled):?><?=cw_post_button('cowork-access-sync-person', ['person_id' => $i['person_id']], '<i class="bi bi-arrow-repeat"></i>')?> <?=cw_post_button('cowork-access-sync-person', ['person_id' => $i['person_id'], 'regenerate_pin' => 1], '<i class="bi bi-key"></i>', 'btn btn-sm btn-outline-warning', '¿Generar un PIN nuevo? El anterior deja de funcionar.')?><?php endif;?></td></tr>
    <?php endforeach;?>
    <?php if (!$identities):?><tr><td colspan="8" class="text-center text-body-secondary py-4">Aún no hay miembros dados de alta. Se crean al activar un contrato mensual con acceso.</td></tr><?php endif;?>
    </tbody></table></div></div></div>
