<?php
declare(strict_types=1);
$agents=$edgeAgents??[];$commands=$unifiCommands??[];$inventory=$unifiInventory??['counts'=>[],'doors'=>[],'devices'=>[],'readers'=>[]];$events=$unifiEvents??[];$invitations=$unifiInvitations??[];$suggestions=$unifiCameraSuggestions??[];$areas=$areaOptions??[];$locations=$structuralLocationOptions??[];
$doors=(array)($inventory['doors']??[]);$adopted=array_values(array_filter($doors,static fn($d)=>!empty($d['mapped_local_id'])));$pendingLinks=count(array_filter($suggestions,static fn($s)=>empty($s['linked'])));
$canManage=can('integrations.manage');$canOperate=can('access.operate');$canVisitors=can('visitors.manage');
$agentUnifi=static function(array $a): array{$m=json_decode((string)($a['metadata_json']??''),true);return is_array($m)?(array)($m['connectors']['unifi']??[]):[];};
$resultBadge=static fn(string $r): string=>match($r){'success'=>'success','denied'=>'danger','error'=>'danger',default=>'secondary'};
?>
<div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3"><div><h4 class="mb-1"><i class="bi bi-shield-check me-2"></i>UniFi · Integración operativa</h4><p class="text-body-secondary mb-0">Property es el modelo de negocio; el Edge habla localmente con UniFi Access y Protect. Los tokens nunca salen del Edge.</p></div><div class="d-flex flex-wrap gap-2">
<?php if($canManage):?><form method="post" action="<?=url('node-unifi-inventory-sync')?>"><?=csrf_field()?><button class="btn btn-primary"><i class="bi bi-cloud-download me-1"></i>Actualizar inventario</button></form><form method="post" action="<?=url('node-unifi-protect-import')?>"><?=csrf_field()?><button class="btn btn-outline-primary"><i class="bi bi-camera-video me-1"></i>Importar cámaras Protect</button></form><?php endif;?>
<a class="btn btn-outline-secondary" href="<?=url('unifi-lab')?>" title="Recargar"><i class="bi bi-arrow-clockwise"></i></a></div></div>

<div class="row g-2 mb-3"><?php foreach(['door'=>'Puertas','device'=>'Hubs / equipos','reader'=>'Lectores'] as $k=>$label):?><div class="col-6 col-md-2"><div class="card h-100"><div class="card-body py-2 px-3"><small class="text-body-secondary d-block lh-sm"><?=e($label)?></small><div class="fs-5 fw-semibold lh-sm mt-1"><?=(int)($inventory['counts'][$k]??0)?></div></div></div></div><?php endforeach;?>
<div class="col-6 col-md-2"><div class="card h-100"><div class="card-body py-2 px-3"><small class="text-body-secondary d-block lh-sm">Accesos adoptados</small><div class="fs-5 fw-semibold lh-sm mt-1"><?=count($adopted)?></div></div></div></div>
<div class="col-6 col-md-2"><div class="card h-100"><div class="card-body py-2 px-3"><small class="text-body-secondary d-block lh-sm">Eventos recientes</small><div class="fs-5 fw-semibold lh-sm mt-1"><?=count($events)?></div></div></div></div>
<div class="col-6 col-md-2"><div class="card h-100"><div class="card-body py-2 px-3"><small class="text-body-secondary d-block lh-sm">Invitaciones UniFi</small><div class="fs-5 fw-semibold lh-sm mt-1"><?=count($invitations)?></div></div></div></div></div>

<?php if(!$doors):?><div class="alert alert-info">Aún no hay inventario UniFi en el Node. Configure la consola en el Edge (<em>UniFi · Access / Protect</em>) y pulse <strong>Actualizar inventario</strong>.</div><?php endif;?>

<ul class="nav nav-pills gap-2 mb-3" role="tablist">
  <li class="nav-item" role="presentation"><button class="nav-link active" data-bs-toggle="tab" data-bs-target="#u-doors" type="button" role="tab"><i class="bi bi-door-open me-1"></i>Puertas <span class="badge text-bg-light border ms-1"><?=count($doors)?></span></button></li>
  <li class="nav-item" role="presentation"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#u-visitors" type="button" role="tab"><i class="bi bi-qr-code me-1"></i>Visitantes y QR <span class="badge text-bg-light border ms-1"><?=count($invitations)?></span></button></li>
  <li class="nav-item" role="presentation"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#u-events" type="button" role="tab"><i class="bi bi-journal-text me-1"></i>Bitácora</button></li>
  <li class="nav-item" role="presentation"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#u-cameras" type="button" role="tab"><i class="bi bi-camera-video me-1"></i>Cámaras ↔ puertas<?php if($pendingLinks):?> <span class="badge text-bg-warning ms-1"><?=$pendingLinks?></span><?php endif;?></button></li>
  <li class="nav-item" role="presentation"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#u-devices" type="button" role="tab"><i class="bi bi-hdd-network me-1"></i>Equipos</button></li>
  <li class="nav-item" role="presentation"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#u-diag" type="button" role="tab"><i class="bi bi-tools me-1"></i>Diagnóstico</button></li>
</ul>
<div class="tab-content">

<div class="tab-pane fade show active" id="u-doors" role="tabpanel">
<div class="d-flex flex-wrap justify-content-between gap-2 mb-2"><p class="text-body-secondary small mb-0">Adopte cada puerta UniFi como acceso Property y ubíquela en su oficina o sala. Marque como <strong>puerta de visitantes</strong> la recepción o puerta principal: se incluye en todos los QR de invitación, junto con la puerta de la unidad anfitriona.</p>
<?php if($canManage&&count($adopted)<count($doors)):?><form method="post" action="<?=url('node-unifi-adopt-all')?>"><?=csrf_field()?><button class="btn btn-sm btn-outline-primary"><i class="bi bi-check2-all me-1"></i>Adoptar todas (sin ubicar)</button></form><?php endif;?></div>
<div class="card"><div class="table-responsive"><table class="table table-hover align-middle mb-0"><thead><tr><th>Puerta UniFi</th><th>Acceso Property</th><th>Ubicación</th><th class="text-center">Visitantes</th><th class="text-end">Acciones</th></tr></thead><tbody>
<?php foreach($doors as $d):$mapped=!empty($d['mapped_local_id']);$modal='uadopt'.(int)$d['id'];?>
<tr>
  <td><strong><?=e((string)($d['name']??''))?></strong><small class="d-block text-body-secondary"><code><?=e((string)$d['external_id'])?></code><?php if(!empty($d['status'])):?> · <?=e((string)$d['status'])?><?php endif;?></small></td>
  <td><?php if($mapped):?><span class="badge text-bg-success">#<?=(int)$d['mapped_local_id']?></span> <?=e((string)($d['mapped_access_name']??''))?><?php else:?><span class="badge text-bg-light border">Sin adoptar</span><?php endif;?></td>
  <td class="small"><?=e(trim((string)($d['mapped_property_name']??'').((string)($d['mapped_area_name']??'')!==''?' · '.(string)$d['mapped_area_name']:'')))?:'<span class="text-body-secondary">—</span>'?></td>
  <td class="text-center"><?php if($mapped&&$canManage):?><form method="post" action="<?=url('node-unifi-visitor-default')?>" class="d-inline"><?=csrf_field()?><input type="hidden" name="access_point_id" value="<?=(int)$d['mapped_local_id']?>"><input type="hidden" name="enabled" value="<?=!empty($d['visitor_default'])?'':'1'?>"><button class="btn btn-sm <?=!empty($d['visitor_default'])?'btn-success':'btn-outline-secondary'?>" title="Incluir en todas las invitaciones"><i class="bi <?=!empty($d['visitor_default'])?'bi-check-circle-fill':'bi-circle'?>"></i></button></form><?php elseif(!empty($d['visitor_default'])):?><i class="bi bi-check-circle-fill text-success"></i><?php endif;?></td>
  <td class="text-end text-nowrap">
    <?php if($canManage):?><button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#<?=$modal?>"><i class="bi bi-geo-alt me-1"></i><?=$mapped?'Ubicar':'Adoptar'?></button><?php endif;?>
    <?php if($mapped&&$canOperate):?><form method="post" action="<?=url('node-unifi-open-access')?>" class="d-inline"><?=csrf_field()?><input type="hidden" name="access_point_id" value="<?=(int)$d['mapped_local_id']?>"><button class="btn btn-sm btn-outline-success" title="Apertura de prueba"><i class="bi bi-unlock"></i></button></form><?php endif;?>
  </td>
</tr>
<?php endforeach;?>
<?php if(!$doors):?><tr><td colspan="5"><?=empty_state('Sin puertas UniFi','Actualice el inventario para traer las puertas desde UniFi Access.','bi bi-door-closed')?></td></tr><?php endif;?>
</tbody></table></div></div>
<?php if($canManage):foreach($doors as $d):$mapped=!empty($d['mapped_local_id']);$modal='uadopt'.(int)$d['id'];?>
<div class="modal fade" id="<?=$modal?>" tabindex="-1"><div class="modal-dialog"><form method="post" action="<?=url('node-unifi-adopt-door')?>" class="modal-content"><?=csrf_field()?><input type="hidden" name="external_object_id" value="<?=(int)$d['id']?>">
  <div class="modal-header"><h5 class="modal-title"><?=$mapped?'Ubicar':'Adoptar'?> · <?=e((string)$d['name'])?></h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body vstack gap-3">
    <div><label class="form-label">Ubicación estructural (oficina, piso, edificio)</label><select class="form-select" name="property_id"><option value="">Sin ubicar todavía</option><?php foreach($locations as $loc):?><option value="<?=e($loc['id'])?>" <?=(int)($d['mapped_property_id']??0)===(int)$loc['id']?'selected':''?>><?=e((string)$loc['label'])?> · <?=e(property_type_label((string)$loc['property_type']))?></option><?php endforeach;?></select><small class="text-body-secondary">Si la puerta es de una oficina, elija esa oficina: así sus invitaciones incluyen esta puerta.</small></div>
    <div><label class="form-label">Área / espacio (opcional)</label><select class="form-select" name="area_id"><option value="">—</option><?php foreach($areas as $a):?><option value="<?=e($a['id'])?>" <?=(int)($d['mapped_area_id']??0)===(int)$a['id']?'selected':''?>><?=e((string)$a['name'])?><?=!empty($a['property_name'])?' · '.e((string)$a['property_name']):''?></option><?php endforeach;?></select></div>
    <label class="form-check"><input class="form-check-input" type="checkbox" name="visitor_default" value="1" <?=!empty($d['visitor_default'])?'checked':''?>><span class="form-check-label">Puerta de visitantes (recepción / principal)</span></label>
  </div>
  <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button><button class="btn btn-primary">Guardar</button></div>
</form></div></div>
<?php endforeach;endif;?>
</div>

<div class="tab-pane fade" id="u-visitors" role="tabpanel">
<p class="text-body-secondary small">Cada invitación Property crea un visitante en UniFi Access con su horario y sus puertas, y genera el QR que el anfitrión comparte. El residente lo ve en <em>Visitantes</em> de la Property App.</p>
<div class="card"><div class="table-responsive"><table class="table table-hover align-middle mb-0"><thead><tr><th>Visitante</th><th>Anfitrión / unidad</th><th>Horario</th><th>UniFi</th><th>QR</th><th class="text-end">Acciones</th></tr></thead><tbody>
<?php foreach($invitations as $i):$sync=(string)($i['external_sync_status']??'');$b=match($sync){'synced'=>'success','pending'=>'warning','warning'=>'secondary','error'=>'danger',default=>'light'};?>
<tr><td><strong><?=e((string)$i['visitor_name'])?></strong><?php if(!empty($i['external_error'])):?><small class="d-block text-danger"><?=e((string)$i['external_error'])?></small><?php endif;?></td>
<td class="small"><?=e((string)($i['host_name']??''))?><span class="d-block text-body-secondary"><?=e((string)($i['property_name']??''))?></span></td>
<td class="small"><?=e(format_datetime_es((string)$i['starts_at']))?><span class="d-block text-body-secondary">hasta <?=e(format_datetime_es((string)$i['ends_at']))?></span></td>
<td><span class="badge text-bg-<?=$b?>"><?=e($sync?:'—')?></span><?php if(!empty($i['external_revoked_at'])):?> <span class="badge text-bg-dark">revocado</span><?php endif;?></td>
<td><?php if(!empty($i['external_credential_path'])):?><a href="<?=e(url('unifi-visitor-qr',['id'=>(int)$i['id']]))?>" target="_blank" rel="noopener"><img src="<?=e(url('unifi-visitor-qr',['id'=>(int)$i['id']]))?>" alt="QR" width="48" height="48" style="background:#fff;border-radius:4px"></a><?php else:?>—<?php endif;?></td>
<td class="text-end text-nowrap"><?php if($canVisitors):?><form method="post" action="<?=url('node-unifi-visitor-provision')?>" class="d-inline"><?=csrf_field()?><input type="hidden" name="invitation_id" value="<?=(int)$i['id']?>"><button class="btn btn-sm btn-outline-primary" title="Reenviar a UniFi"><i class="bi bi-arrow-repeat"></i></button></form><?php if(!empty($i['external_id'])&&empty($i['external_revoked_at'])):?> <form method="post" action="<?=url('node-unifi-visitor-revoke')?>" class="d-inline"><?=csrf_field()?><input type="hidden" name="invitation_id" value="<?=(int)$i['id']?>"><button class="btn btn-sm btn-outline-danger" title="Revocar acceso"><i class="bi bi-x-octagon"></i></button></form><?php endif;endif;?></td></tr>
<?php endforeach;?>
<?php if(!$invitations):?><tr><td colspan="6"><?=empty_state('Sin invitaciones UniFi','Las invitaciones creadas desde la Property App o el portal aparecerán aquí con su QR.','bi bi-qr-code')?></td></tr><?php endif;?>
</tbody></table></div></div>
</div>

<div class="tab-pane fade" id="u-events" role="tabpanel">
<div class="d-flex flex-wrap justify-content-between gap-2 mb-2"><p class="text-body-secondary small mb-0">El Edge lee la bitácora de aperturas de UniFi Access cada ~20 s y la envía aquí. Las aperturas remotas de Property Hub se correlacionan con su orden.</p><?php if($canManage):?><form method="post" action="<?=url('node-unifi-events-pull')?>"><?=csrf_field()?><button class="btn btn-sm btn-outline-secondary"><i class="bi bi-journal-arrow-down me-1"></i>Leer ahora</button></form><?php endif;?></div>
<div class="card"><div class="table-responsive"><table class="table table-sm table-hover align-middle mb-0"><thead><tr><th>Fecha</th><th>Acceso</th><th>Quién</th><th>Credencial</th><th>Resultado</th><th>Correlación</th></tr></thead><tbody>
<?php foreach($events as $ev):?><tr><td class="small text-nowrap"><?=e(format_datetime_es((string)$ev['event_time']))?></td><td><?=e((string)($ev['access_name']??'—'))?></td><td class="small"><?=e((string)($ev['external_person_ref']??''))?><?php if(!empty($ev['property_name'])):?><span class="d-block text-body-secondary"><?=e((string)$ev['property_name'])?></span><?php endif;?></td><td class="small"><?=e((string)($ev['credential_type']??''))?></td><td><span class="badge text-bg-<?=$resultBadge((string)$ev['result'])?>"><?=e((string)$ev['result'])?></span></td><td class="small text-body-secondary"><?=e((string)$ev['correlation_status'])?></td></tr><?php endforeach;?>
<?php if(!$events):?><tr><td colspan="6"><?=empty_state('Sin eventos todavía','Cuando alguien abra una puerta UniFi, el evento aparecerá aquí en menos de un minuto.','bi bi-journal')?></td></tr><?php endif;?>
</tbody></table></div></div>
</div>

<div class="tab-pane fade" id="u-cameras" role="tabpanel">
<div class="d-flex flex-wrap justify-content-between gap-2 mb-2"><p class="text-body-secondary small mb-0">Las cámaras de UniFi Protect (incluidos los G3 Reader Pro, que tienen cámara) se enlazan con la puerta del mismo nombre. Así el visor en vivo ofrece el botón de apertura de esa puerta.</p><?php if($canManage&&$pendingLinks):?><form method="post" action="<?=url('node-unifi-link-cameras')?>"><?=csrf_field()?><button class="btn btn-sm btn-primary"><i class="bi bi-link-45deg me-1"></i>Enlazar <?=$pendingLinks?> sugerencia(s)</button></form><?php endif;?></div>
<div class="card"><div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead><tr><th>Cámara</th><th>Modelo</th><th>Puerta</th><th>Estado</th></tr></thead><tbody>
<?php foreach($suggestions as $sg):?><tr><td><?=e((string)$sg['camera_name'])?></td><td class="small text-body-secondary"><?=e((string)$sg['camera_model'])?></td><td><?=e((string)$sg['access_name'])?></td><td><?=!empty($sg['linked'])?'<span class="badge text-bg-success">Enlazada</span>':'<span class="badge text-bg-warning">Sugerida</span>'?></td></tr><?php endforeach;?>
<?php if(!$suggestions):?><tr><td colspan="4"><?=empty_state('Sin sugerencias','Importe las cámaras de Protect y adopte las puertas; las coincidencias por nombre aparecerán aquí.','bi bi-camera-video')?></td></tr><?php endif;?>
</tbody></table></div></div>
</div>

<div class="tab-pane fade" id="u-devices" role="tabpanel">
<div class="card"><div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead><tr><th>Tipo</th><th>Nombre</th><th>Modelo</th><th>Estado</th><th>ID UniFi</th></tr></thead><tbody>
<?php foreach(['devices'=>'Hub / equipo','readers'=>'Lector'] as $k=>$label):foreach((array)($inventory[$k]??[]) as $dev):$p=(array)($dev['payload']??[]);?><tr><td><?=e($label)?></td><td><?=e((string)($dev['name']??''))?></td><td class="small"><?=e((string)($p['model']??$p['type']??$dev['external_code']??''))?></td><td><span class="badge text-bg-<?=($dev['status']??'')==='online'?'success':(($dev['status']??'')==='offline'?'danger':'secondary')?>"><?=e((string)($dev['status']??'—'))?></span></td><td><code class="small"><?=e((string)$dev['external_id'])?></code></td></tr><?php endforeach;endforeach;?>
<?php if(empty($inventory['devices'])&&empty($inventory['readers'])):?><tr><td colspan="5"><?=empty_state('Sin equipos','Actualice el inventario.','bi bi-hdd-network')?></td></tr><?php endif;?>
</tbody></table></div></div>
</div>

<div class="tab-pane fade" id="u-diag" role="tabpanel">
<div class="card mb-3"><div class="card-header"><strong>Edge Agents</strong></div><div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead><tr><th>Agent</th><th>Estado</th><th>UniFi</th><th>Último contacto</th></tr></thead><tbody>
<?php foreach($agents as $a):$u=$agentUnifi($a);?><tr><td><strong><?=e((string)($a['agent_name']??$a['agent_code']))?></strong><small class="d-block text-body-secondary"><?=e((string)$a['agent_code'])?></small></td><td><span class="badge text-bg-<?=($a['status']??'')==='active'?'success':'secondary'?>"><?=e((string)($a['status']??''))?></span></td><td class="small"><?php if($u):?><?=e((string)($u['status']??''))?> · Access <?=!empty($u['access_enabled'])?'sí':'no'?> · Protect <?=!empty($u['protect_enabled'])?'sí':'no'?><?php if(!empty($u['last_error'])):?><span class="d-block text-danger"><?=e((string)$u['last_error'])?></span><?php endif;?><?php else:?><span class="text-body-secondary">sin reporte</span><?php endif;?></td><td class="small"><?=e((string)($a['last_seen_at']??'—'))?></td></tr><?php endforeach;?>
<?php if(!$agents):?><tr><td colspan="4"><?=empty_state('Sin Edge Agents','Enrole un Property Edge Agent en la red del edificio.','bi bi-router')?></td></tr><?php endif;?>
</tbody></table></div></div>
<div class="card"><div class="card-header"><strong>Comandos UniFi recientes</strong></div><div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead><tr><th>Fecha</th><th>Comando</th><th>Agent</th><th>Estado</th><th>Error</th></tr></thead><tbody>
<?php foreach($commands as $c):?><tr><td class="small text-nowrap"><?=e((string)$c['queued_at'])?></td><td><code class="small"><?=e((string)$c['command_type'])?></code></td><td class="small"><?=e((string)$c['agent_code'])?></td><td><span class="badge text-bg-<?=match((string)$c['status']){'completed'=>'success','failed'=>'danger','claimed'=>'info',default=>'secondary'}?>"><?=e((string)$c['status'])?></span></td><td class="small text-danger"><?=e((string)($c['error_message']??''))?></td></tr><?php endforeach;?>
<?php if(!$commands):?><tr><td colspan="5" class="text-body-secondary small">Sin comandos todavía.</td></tr><?php endif;?>
</tbody></table></div></div>
</div>

</div>
