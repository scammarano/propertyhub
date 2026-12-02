<?php
$cfg=(array)($unifiConfig??[]);$result=$unifiResult??null;$worker=(array)($edgeCommandWorker??[]);$caps=(array)($cfg['capabilities']??[]);
$status=(string)($cfg['status']??'disabled');$badge=$status==='online'?'success':($status==='error'?'danger':'secondary');
?>
<div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3"><div><h4 class="mb-1"><i class="bi bi-shield-check me-2"></i>UniFi · Access / Protect</h4><p class="text-body-secondary mb-0">El Edge habla localmente con la consola UniFi. El API Token de Access y la API Key de Protect se guardan cifrados aquí y nunca viajan al Node ni a Central.</p></div><a class="btn btn-outline-secondary btn-sm" href="<?=url('edge-dashboard')?>"><i class="bi bi-arrow-left me-1"></i>Estado del Agent</a></div>

<div class="alert alert-primary"><strong>Cómo encaja:</strong> el Property Node decide qué puertas, visitantes y horarios existen; este Edge los ejecuta en UniFi Access (aperturas y QR de visitantes), lee la bitácora de aperturas cada ~20 s y la reenvía al Node. Las cámaras de UniFi Protect, incluidos los lectores con cámara, se importan al video local como cualquier otra fuente.</div>

<div class="card mb-3"><div class="card-header d-flex flex-wrap justify-content-between gap-2 align-items-center"><div><strong>Consola UniFi</strong><small class="d-block text-body-secondary">Access: Settings → General → Advanced → API Token. Protect: Settings → Control Plane → Integrations → API Key.</small></div><span class="badge text-bg-<?=$badge?>"><?=e($status)?></span></div><div class="card-body">
<form method="post" action="<?=url('edge-unifi-save')?>" class="row g-3"><?=csrf_field()?>
  <div class="col-12"><label class="form-check form-switch"><input class="form-check-input" type="checkbox" name="access_enabled" value="1" <?=!empty($cfg['access_enabled'])?'checked':''?>><span class="form-check-label fw-semibold">UniFi Access (puertas, QR, bitácora)</span></label></div>
  <div class="col-lg-6"><label class="form-label">URL de UniFi Access</label><input class="form-control" name="access_url" value="<?=e((string)($cfg['access_url']??''))?>" placeholder="https://192.168.1.1:12445"><small class="text-body-secondary">IP de la consola; si omite el puerto se usa 12445.</small></div>
  <div class="col-lg-6"><label class="form-label">API Token de Access</label><input class="form-control" type="password" name="access_token" autocomplete="new-password" placeholder="<?=!empty($cfg['has_access_token'])?e((string)$cfg['access_token_masked']).' · dejar vacío para conservar':'Pegue el token'?>"><small class="text-body-secondary">Permisos mínimos: ver/editar puertas, visitantes, credenciales y bitácora.</small></div>
  <div class="col-12"><hr class="my-1"><label class="form-check form-switch"><input class="form-check-input" type="checkbox" name="protect_enabled" value="1" <?=!empty($cfg['protect_enabled'])?'checked':''?>><span class="form-check-label fw-semibold">UniFi Protect (cámaras y lectores con cámara)</span></label></div>
  <div class="col-lg-6"><label class="form-label">URL de UniFi Protect</label><input class="form-control" name="protect_url" value="<?=e((string)($cfg['protect_url']??''))?>" placeholder="https://192.168.1.1/proxy/protect/integration"><small class="text-body-secondary">Si la deja vacía se deriva de la IP de Access.</small></div>
  <div class="col-lg-6"><label class="form-label">API Key de Protect</label><input class="form-control" type="password" name="protect_api_key" autocomplete="new-password" placeholder="<?=!empty($cfg['has_protect_key'])?e((string)$cfg['protect_key_masked']).' · dejar vacío para conservar':'Pegue la API Key'?>"></div>
  <div class="col-12"><label class="form-check"><input class="form-check-input" type="checkbox" name="verify_tls" value="1" <?=!empty($cfg['verify_tls'])?'checked':''?>><span class="form-check-label">Verificar certificado TLS (desactívelo si la consola usa su certificado autofirmado de fábrica)</span></label></div>
  <div class="col-12 d-flex flex-wrap gap-2"><button class="btn btn-primary"><i class="bi bi-save me-1"></i>Guardar</button></div>
</form>
</div></div>

<div class="card mb-3"><div class="card-header"><strong>Acciones</strong></div><div class="card-body d-flex flex-wrap gap-2">
  <form method="post" action="<?=url('edge-unifi-test')?>"><?=csrf_field()?><button class="btn btn-outline-primary" <?=empty($cfg['id'])?'disabled':''?>><i class="bi bi-activity me-1"></i>Probar conexión</button></form>
  <form method="post" action="<?=url('edge-unifi-inventory')?>"><?=csrf_field()?><button class="btn btn-outline-primary" <?=empty($cfg['access_enabled'])||empty($cfg['has_access_token'])?'disabled':''?>><i class="bi bi-list-ul me-1"></i>Leer puertas y equipos</button></form>
  <form method="post" action="<?=url('edge-unifi-protect-import')?>"><?=csrf_field()?><button class="btn btn-outline-primary" <?=empty($cfg['protect_enabled'])||empty($cfg['has_protect_key'])?'disabled':''?>><i class="bi bi-camera-video me-1"></i>Importar cámaras Protect</button></form>
  <form method="post" action="<?=url('edge-unifi-events-poll')?>"><?=csrf_field()?><button class="btn btn-outline-secondary" <?=empty($cfg['access_enabled'])||empty($cfg['has_access_token'])?'disabled':''?>><i class="bi bi-journal-arrow-up me-1"></i>Enviar bitácora al Node ahora</button></form>
</div><div class="card-footer small text-body-secondary">
  Worker de comandos: <strong><?=!empty($worker['running'])?'activo':'detenido'?></strong><?php if(empty($worker['running'])):?> — sin el worker, las aperturas y QR solo se procesan con el heartbeat. <form method="post" action="<?=url('edge-command-worker-start')?>" class="d-inline"><?=csrf_field()?><input type="hidden" name="return_route" value="edge-unifi-lab"><button class="btn btn-link btn-sm p-0 align-baseline">Iniciar worker</button></form> o instálelo con <code>tools\install-edge-command-worker.bat</code>.<?php endif;?>
  · Última bitácora enviada: <?=e((string)($caps['events_polled_at']??'nunca'))?> · Cámaras Protect importadas: <?=(int)($caps['protect_cameras']??0)?>
</div></div>

<?php if(is_array($result)):$kind=(string)($result['kind']??'');?>
<div class="card mb-3 border-<?=!empty($result['ok'])?'success':'danger'?>"><div class="card-header"><strong>Resultado</strong> <span class="badge text-bg-<?=!empty($result['ok'])?'success':'danger'?> ms-1"><?=!empty($result['ok'])?'OK':'Error'?></span></div><div class="card-body">
<?php if(!empty($result['message'])):?><p class="mb-2"><?=e((string)$result['message'])?></p><?php endif;?>
<?php if($kind==='test'):foreach(['access'=>'UniFi Access','protect'=>'UniFi Protect'] as $k=>$label):$r=$result[$k]??null;if(!is_array($r))continue;?>
  <h6 class="mt-2"><?=e($label)?> <span class="badge text-bg-<?=!empty($r['ok'])?'success':'danger'?>"><?=!empty($r['ok'])?'OK':'Error'?></span></h6>
  <?php if(!empty($r['ok'])&&$k==='access'):?><p class="small mb-1"><?=(int)$r['doors']?> puertas · <?=(int)$r['hubs']?> hubs · <?=(int)$r['readers']?> lectores · <?=(int)$r['latency_ms']?> ms</p><div class="small text-body-secondary"><?=e(implode(' · ',array_map(static fn($d)=>(string)$d['name'],(array)($r['door_sample']??[]))))?></div><?php endif;?>
  <?php if(!empty($r['ok'])&&$k==='protect'):?><p class="small mb-1"><?=(int)$r['cameras']?> cámaras (<?=(int)$r['access_reader_cameras']?> lectores con cámara)<?=!empty($r['version'])?' · Protect '.e((string)$r['version']):''?></p><?php endif;?>
  <?php if(empty($r['ok'])):?><p class="small text-danger mb-1"><?=e((string)($r['message']??''))?></p><?php endif;?>
<?php endforeach;endif;?>
<?php if($kind==='inventory'&&!empty($result['inventory'])):?>
  <div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead><tr><th>Tipo</th><th>Nombre</th><th>Modelo</th><th>ID UniFi</th></tr></thead><tbody>
  <?php foreach(['door'=>'Puerta','device'=>'Hub / equipo','reader'=>'Lector'] as $t=>$label):foreach((array)($result['inventory'][$t]??[]) as $row):?><tr><td><?=e($label)?></td><td><?=e((string)($row['name']??''))?></td><td><?=e((string)($row['model']??$row['type']??''))?></td><td><code class="small"><?=e((string)($row['id']??''))?></code></td></tr><?php endforeach;endforeach;?>
  </tbody></table></div>
<?php endif;?>
<?php if($kind==='protect'):?><p class="small mb-1"><?=(int)($result['cameras']??0)?> cámaras · <?=(int)($result['created']??0)?> nuevas · <?=(int)($result['updated']??0)?> actualizadas · <?=(int)($result['archived']??0)?> archivadas · <?=(int)($result['readers']??0)?> lectores con cámara.</p><?php foreach((array)($result['warnings']??[]) as $w):?><div class="small text-warning-emphasis"><?=e((string)$w)?></div><?php endforeach;endif;?>
<?php if($kind==='events'):?><p class="small mb-0"><?=(int)($result['events']??0)?> evento(s) entre <?=e(date('Y-m-d H:i:s',(int)($result['since']??time())))?> y <?=e(date('Y-m-d H:i:s',(int)($result['until']??time())))?>.</p><?php endif;?>
</div></div>
<?php endif;?>
