<?php
$overview = $coworkOverview ?? ['offices'=>[],'rooms'=>[],'metrics'=>[],'recent_events'=>[]];
$m = array_merge(['offices'=>0,'rooms'=>0,'access_points'=>0,'openings_today'=>0,'denied_today'=>0,'invitations_today'=>0], (array)$overview['metrics']);
$resultBadge = ['success'=>'success','denied'=>'danger','error'=>'warning','unknown'=>'secondary'];
$resultLabel = ['success'=>'Permitido','denied'=>'Denegado','error'=>'Error','unknown'=>'Sin dato'];
$hours = static fn(array $a): string => (!empty($a['opening_time']) && !empty($a['closing_time'])) ? substr((string)$a['opening_time'],0,5).'–'.substr((string)$a['closing_time'],0,5) : 'Sin horario';
?>
<div class="alert alert-primary d-flex gap-3 align-items-start"><i class="bi bi-briefcase fs-4"></i><div><strong>Property Node · edición Cowork.</strong><div>Mismo núcleo de accesos e integraciones de Property Hub, con la apariencia y los módulos de un espacio de trabajo en alquiler. Las oficinas son áreas de tipo <em>Oficina</em> y las salas son áreas reservables.</div></div></div>

<div class="row g-3 mb-4"><?php foreach([
 ['Oficinas',$m['offices'],'bi bi-door-closed','primary','areas'],
 ['Salas reservables',$m['rooms'],'bi bi-easel','info','areas'],
 ['Accesos controlados',$m['access_points'],'bi bi-shield-lock','secondary','access'],
 ['Aperturas hoy',$m['openings_today'],'bi bi-door-open','success','access'],
 ['Intentos denegados hoy',$m['denied_today'],'bi bi-x-octagon','danger','access'],
 ['Invitaciones hoy',$m['invitations_today'],'bi bi-qr-code','warning','visitors'],
] as $card):?><div class="col-6 col-xl-2"><a class="text-decoration-none" href="<?=url($card[4])?>"><div class="metric-card h-100"><div class="metric-icon text-bg-<?=e($card[3])?>"><i class="<?=e($card[2])?>"></i></div><div><span><?=e($card[0])?></span><strong><?=e($card[1])?></strong></div></div></a></div><?php endforeach;?></div>

<div class="row g-3 mb-4">
  <div class="col-xl-6"><div class="card h-100"><div class="card-header d-flex justify-content-between align-items-center"><strong><i class="bi bi-door-closed me-2"></i>Oficinas</strong><a class="btn btn-sm btn-outline-primary" href="<?=url('areas')?>">Administrar</a></div><div class="card-body p-0">
    <?php if (!$overview['offices']):?><p class="text-body-secondary p-3 mb-0">Aún no hay oficinas. Cree áreas de tipo <strong>Oficina</strong> en <a href="<?=url('areas')?>">Oficinas, salas y áreas</a>.</p><?php else:?>
    <div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead><tr><th>Oficina</th><th>Ubicación</th><th>Capacidad</th><th>Horario</th><th>Estado</th></tr></thead><tbody>
    <?php foreach ($overview['offices'] as $a):?><tr><td><strong><?=e($a['name'])?></strong><small class="d-block text-body-secondary"><?=e($a['code'])?></small></td><td><?=e($a['property_name'] ?: '—')?></td><td><?=e($a['capacity'] ?? '—')?></td><td><?=e($hours($a))?></td><td><span class="badge text-bg-<?=$a['status']==='active'?'success':'secondary'?>"><?=e($a['status']==='active'?'Disponible':ucfirst((string)$a['status']))?></span></td></tr><?php endforeach;?>
    </tbody></table></div><?php endif;?>
  </div></div></div>
  <div class="col-xl-6"><div class="card h-100"><div class="card-header d-flex justify-content-between align-items-center"><strong><i class="bi bi-easel me-2"></i>Salas de reuniones y áreas reservables</strong><a class="btn btn-sm btn-outline-primary" href="<?=url('reservations')?>">Reservas</a></div><div class="card-body p-0">
    <?php if (!$overview['rooms']):?><p class="text-body-secondary p-3 mb-0">Aún no hay salas reservables. Marque un área como <strong>reservable</strong> para ofrecerla a los clientes.</p><?php else:?>
    <div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead><tr><th>Sala</th><th>Capacidad</th><th>Horario</th><th>Estado</th></tr></thead><tbody>
    <?php foreach ($overview['rooms'] as $a):?><tr><td><strong><?=e($a['name'])?></strong><small class="d-block text-body-secondary"><?=e($a['code'])?></small></td><td><?=e($a['capacity'] ?? '—')?></td><td><?=e($hours($a))?></td><td><span class="badge text-bg-<?=$a['status']==='active'?'success':'secondary'?>"><?=e($a['status']==='active'?'Disponible':ucfirst((string)$a['status']))?></span></td></tr><?php endforeach;?>
    </tbody></table></div><?php endif;?>
  </div></div></div>
</div>

<div class="row g-3">
  <div class="col-xl-7"><div class="card h-100"><div class="card-header"><strong><i class="bi bi-activity me-2"></i>Actividad reciente de accesos</strong></div><div class="card-body p-0">
    <?php if (!$overview['recent_events']):?><p class="text-body-secondary p-3 mb-0">Sin eventos de acceso todavía.</p><?php else:?>
    <div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead><tr><th>Fecha</th><th>Acceso</th><th>Persona</th><th>Resultado</th><th>Origen</th></tr></thead><tbody>
    <?php foreach ($overview['recent_events'] as $ev): $r=(string)$ev['result'];?><tr><td><?=e(date('d/m H:i', strtotime((string)$ev['event_time'])))?></td><td><?=e($ev['access_name'] ?: '—')?></td><td><?=e(trim((string)$ev['person_name']) ?: '—')?></td><td><span class="badge text-bg-<?=e($resultBadge[$r] ?? 'secondary')?>"><?=e($resultLabel[$r] ?? $r)?></span></td><td><small><?=e($ev['source_system'])?></small></td></tr><?php endforeach;?>
    </tbody></table></div><?php endif;?>
  </div></div></div>
  <div class="col-xl-5"><div class="card h-100"><div class="card-header"><strong><i class="bi bi-signpost-split me-2"></i>Módulos de la edición Cowork</strong></div><div class="card-body"><div class="architecture-list">
    <span><i class="bi bi-check-circle text-success"></i><b>Accesos, QR de visitantes y cámaras</b><small>UniFi Access / Protect, ZKTeco y Vimar sobre el mismo núcleo</small></span>
    <span><i class="bi bi-hourglass-split text-warning"></i><b>Clientes, contratos y tarifas</b><small>Empresas o personas, modos de alquiler múltiples — próxima versión</small></span>
    <span><i class="bi bi-hourglass-split text-warning"></i><b>Horas de sala incluidas</b><small>El alquiler de oficina acumula horas de uso de salas — próxima versión</small></span>
    <span><i class="bi bi-hourglass-split text-warning"></i><b>Facturación</b><small>Registro manual de cobros; luego botón de pago — próxima versión</small></span>
  </div></div></div></div>
</div>
