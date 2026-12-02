<?php require __DIR__.'/_ui.php';
$tabs = ['inbox' => ['Mi bandeja', 'bi-inbox'], 'outbox' => ['Enviados', 'bi-send'], 'templates' => ['Plantillas', 'bi-card-text'], 'staff' => ['Staff', 'bi-person-badge'], 'announce' => ['Anuncios', 'bi-megaphone'], 'inbound' => ['Entrantes', 'bi-chat-left-dots'], 'settings' => ['Configuración', 'bi-sliders']];
$events = CoworkMessagingService::EVENTS;
$statusLabels = ['queued' => 'En cola', 'sent' => 'Enviado', 'failed' => 'Falló', 'skipped' => 'Omitido', 'expired' => 'Vencido'];
$statusColors = ['queued' => 'info', 'sent' => 'success', 'failed' => 'danger', 'skipped' => 'secondary', 'expired' => 'secondary'];
$s = $settings;
?>
<div class="alert alert-light border d-flex gap-3 small"><i class="bi bi-diagram-3 fs-5 text-primary"></i><div>
  Cada <strong>evento</strong> del cowork (reserva, recordatorio, fin de tiempo, factura…) genera mensajes según sus <strong>plantillas</strong>, por <strong>audiencia</strong> (miembro, cliente, staff, comunidad) y <strong>canal</strong>.
  <em>Mi Espacio / panel</em> se entrega al instante; <em>correo</em> se envía si está configurado; <em>WhatsApp</em> queda listo para conectar el proveedor en la siguiente entrega.
  Los <strong>entrantes</strong> de miembros y staff se identifican por teléfono para el chatbot.
</div></div>
<ul class="nav nav-tabs mb-3">
  <?php foreach ($tabs as $k => [$label, $icon]):?><li class="nav-item"><a class="nav-link <?=$tab===$k?'active':''?>" href="<?=url('cowork-messages', ['tab' => $k])?>"><i class="bi <?=$icon?> me-1"></i><?=e($label)?></a></li><?php endforeach;?>
</ul>

<?php if ($tab === 'inbox'):?>
  <div class="card"><div class="card-body p-0"><ul class="list-group list-group-flush">
    <?php foreach ($staffInbox as $m):?><li class="list-group-item"><div class="d-flex justify-content-between"><strong><?=e($m['subject'] ?: ($events[$m['event_code']][0] ?? $m['event_code']))?></strong><small class="text-body-secondary"><?=cw_dt($m['created_at'], 'd/m H:i')?></small></div><div class="small"><?=nl2br(e($m['body']))?></div></li><?php endforeach;?>
    <?php if (!$staffInbox):?><li class="list-group-item text-body-secondary">Sin avisos. Para recibirlos aquí, vincule su usuario a un contacto en la pestaña <a href="<?=url('cowork-messages', ['tab' => 'staff'])?>">Staff</a>.</li><?php endif;?>
  </ul></div></div>

<?php elseif ($tab === 'outbox'):?>
  <div class="d-flex flex-wrap justify-content-between gap-2 mb-2">
    <form class="d-flex flex-wrap gap-2" method="get"><input type="hidden" name="route" value="cowork-messages"><input type="hidden" name="tab" value="outbox">
      <select class="form-select form-select-sm" style="max-width:200px" name="event"><option value="">Todos los eventos</option><?php foreach ($events as $k => [$l]):?><option value="<?=e($k)?>" <?=query_string('event')===$k?'selected':''?>><?=e($l)?></option><?php endforeach;?></select>
      <select class="form-select form-select-sm" style="max-width:150px" name="audience"><option value="">Audiencia</option><?php foreach (CoworkMessagingService::AUDIENCES as $k => $l):?><option value="<?=e($k)?>" <?=query_string('audience')===$k?'selected':''?>><?=e($l)?></option><?php endforeach;?></select>
      <select class="form-select form-select-sm" style="max-width:170px" name="channel"><option value="">Canal</option><?php foreach (CoworkMessagingService::CHANNELS as $k => $l):?><option value="<?=e($k)?>" <?=query_string('channel')===$k?'selected':''?>><?=e($l)?></option><?php endforeach;?></select>
      <select class="form-select form-select-sm" style="max-width:130px" name="status"><option value="">Estado</option><?php foreach ($statusLabels as $k => $l):?><option value="<?=e($k)?>" <?=query_string('status')===$k?'selected':''?>><?=e($l)?></option><?php endforeach;?></select>
      <button class="btn btn-sm btn-outline-primary">Filtrar</button>
    </form>
    <?=cw_post_button('cowork-messages-run', [], '<i class="bi bi-play-circle me-1"></i>Ejecutar programador ahora', 'btn btn-sm btn-outline-secondary')?>
  </div>
  <div class="card"><div class="card-body p-0"><div class="table-responsive"><table class="table table-sm align-middle mb-0">
    <thead><tr><th>Fecha</th><th>Evento</th><th>Para</th><th>Canal</th><th>Mensaje</th><th>Estado</th></tr></thead><tbody>
    <?php foreach ($outbox as $m):?><tr>
      <td class="text-nowrap"><small><?=cw_dt($m['created_at'], 'd/m H:i')?></small></td>
      <td><small><?=e($events[$m['event_code']][0] ?? $m['event_code'])?></small></td>
      <td><small><?=e($m['recipient_name'] ?? '—')?><span class="d-block text-body-secondary"><?=e(CoworkMessagingService::AUDIENCES[$m['audience']])?><?= $m['client_name'] ? ' · '.e($m['client_name']) : '' ?></span></small></td>
      <td><small><?=e(CoworkMessagingService::CHANNELS[$m['channel']])?><span class="d-block text-body-secondary"><?=e($m['recipient_phone'] ?? $m['recipient_email'] ?? '')?></span></small></td>
      <td style="max-width:420px"><small><?= $m['subject'] ? '<strong>'.e($m['subject']).'</strong><br>' : '' ?><?=e(mb_strimwidth((string)$m['body'], 0, 180, '…'))?></small></td>
      <td><span class="badge text-bg-<?=e($statusColors[$m['status']] ?? 'secondary')?>"><?=e($statusLabels[$m['status']] ?? $m['status'])?></span><?php if ($m['read_at']):?> <i class="bi bi-check2-all text-success" title="Leído"></i><?php endif;?><?php if ($m['error']):?><small class="d-block text-body-secondary"><?=e($m['error'])?></small><?php endif;?></td>
    </tr><?php endforeach;?>
    <?php if (!$outbox):?><tr><td colspan="6" class="text-center text-body-secondary py-4">Sin mensajes.</td></tr><?php endif;?>
    </tbody></table></div></div></div>

<?php elseif ($tab === 'templates'):?>
  <p class="small text-body-secondary">Use variables entre llaves; cada evento muestra las disponibles. WhatsApp se podrá activar cuando el proveedor esté conectado.</p>
  <?php $grouped = []; foreach ($templates as $t) $grouped[$t['event_code']][] = $t;
  foreach ($grouped as $event => $list):?>
  <div class="card mb-3"><div class="card-header"><strong><?=e($events[$event][0] ?? $event)?></strong> <code class="small"><?=e($event)?></code><small class="d-block text-body-secondary">Variables: <?=e($events[$event][1] ?? '')?></small></div><div class="card-body"><div class="row g-3">
    <?php foreach ($list as $t): $wa = $t['channel'] === 'whatsapp' && empty($s['whatsapp_enabled']);?>
      <div class="col-xl-4"><form method="post" action="<?=url('cowork-template-save')?>" class="border rounded p-2 h-100"><?=csrf_field()?><input type="hidden" name="template_id" value="<?=e($t['id'])?>">
        <div class="d-flex justify-content-between align-items-center mb-1"><span class="small fw-semibold"><?=e(CoworkMessagingService::AUDIENCES[$t['audience']])?> · <?=e(CoworkMessagingService::CHANNELS[$t['channel']])?></span>
          <div class="form-check form-switch mb-0"><input class="form-check-input" type="checkbox" name="enabled" value="1" <?=(int)$t['enabled']?'checked':''?> <?=$wa?'disabled':''?> title="<?=$wa?'WhatsApp aún no está conectado':'Activa'?>"></div></div>
        <?php if ($t['channel'] !== 'whatsapp'):?><input class="form-control form-control-sm mb-1" name="subject" value="<?=e($t['subject'] ?? '')?>" placeholder="Asunto"><?php endif;?>
        <textarea class="form-control form-control-sm mb-1" name="body" rows="4"><?=e($t['body'])?></textarea>
        <button class="btn btn-sm btn-outline-primary w-100">Guardar</button>
      </form></div>
    <?php endforeach;?>
  </div></div></div>
  <?php endforeach;?>

<?php elseif ($tab === 'staff'):?>
  <div class="row g-3">
    <div class="col-xl-8"><div class="card"><div class="card-body p-0"><div class="table-responsive"><table class="table table-sm align-middle mb-0">
      <thead><tr><th>Nombre</th><th>Contacto</th><th>Usuario del panel</th><th>Avisos</th><th>Chatbot</th><th>Estado</th></tr></thead><tbody>
      <?php foreach ($staffContacts as $c): $ev = json_decode((string)$c['events_json'], true) ?: [];?><tr><td><?=e($c['name'])?><small class="d-block text-body-secondary"><?=e($c['role_label'] ?? '')?></small></td><td><small><?=e($c['phone'] ?? '')?><br><?=e($c['email'] ?? '')?></small></td><td><small><?=e($c['user_email'] ?? '—')?></small></td><td><small><?= $ev ? e(implode(', ', array_map(static fn($k) => $events[$k][0] ?? $k, $ev))) : 'Todos' ?></small></td><td><?=(int)$c['can_use_chatbot']?'<i class="bi bi-check-lg text-success"></i>':'—'?></td><td><?=cw_badge((string)$c['status'], ['active' => 'Activo', 'inactive' => 'Inactivo'])?></td></tr><?php endforeach;?>
      <?php if (!$staffContacts):?><tr><td colspan="6" class="text-center text-body-secondary py-4">Agregue a recepción y administración para recibir avisos y usar el chatbot.</td></tr><?php endif;?>
      </tbody></table></div></div></div></div>
    <div class="col-xl-4"><div class="card"><div class="card-header"><strong>Nuevo contacto de staff</strong></div><div class="card-body">
      <form method="post" action="<?=url('cowork-staff-save')?>" class="row g-2"><?=csrf_field()?>
        <div class="col-7"><input class="form-control" name="name" placeholder="Nombre" required></div>
        <div class="col-5"><input class="form-control" name="role_label" placeholder="Recepción"></div>
        <div class="col-6"><input class="form-control" name="phone" placeholder="WhatsApp 0414…"></div>
        <div class="col-6"><input class="form-control" type="email" name="email" placeholder="Correo"></div>
        <div class="col-12"><select class="form-select" name="local_user_id"><option value="">— Sin usuario del panel —</option><?php foreach ($staffUsers as $u):?><option value="<?=e($u['id'])?>"><?=e($u['name'])?> · <?=e($u['user_type'])?></option><?php endforeach;?></select><small class="text-body-secondary">Con usuario, los avisos llegan también a su bandeja del panel.</small></div>
        <div class="col-12"><label class="form-label small mb-1">Avisos (vacío = todos los de staff)</label><select class="form-select" name="events[]" multiple size="5"><?php foreach ($events as $k => [$l]):?><option value="<?=e($k)?>"><?=e($l)?></option><?php endforeach;?></select></div>
        <div class="col-12"><div class="form-check"><input class="form-check-input" type="checkbox" name="can_use_chatbot" value="1" id="cb" checked><label class="form-check-label" for="cb">Puede consultar al chatbot (ocupación, reservas, espacios libres)</label></div></div>
        <div class="col-12 d-grid"><button class="btn btn-primary">Agregar</button></div>
      </form>
    </div></div></div>
  </div>

<?php elseif ($tab === 'announce'):?>
  <div class="row g-3">
    <div class="col-xl-5"><div class="card"><div class="card-header"><strong>Nuevo anuncio a la comunidad</strong><small class="d-block text-body-secondary">Llega a todos los miembros activos.</small></div><div class="card-body">
      <form method="post" action="<?=url('cowork-announce')?>" class="row g-2" onsubmit="return confirm('¿Enviar el anuncio a todos los miembros activos?');"><?=csrf_field()?>
        <div class="col-12"><input class="form-control" name="title" placeholder="Título" required></div>
        <div class="col-12"><textarea class="form-control" name="body" rows="5" placeholder="Mensaje" required></textarea></div>
        <div class="col-12"><?php foreach (CoworkMessagingService::CHANNELS as $k => $l): $off = $k === 'whatsapp' && empty($s['whatsapp_enabled']);?><div class="form-check form-check-inline"><input class="form-check-input" type="checkbox" name="channels[]" value="<?=e($k)?>" id="ch<?=e($k)?>" <?=$k==='in_app'?'checked':''?> <?=$off?'disabled':''?>><label class="form-check-label" for="ch<?=e($k)?>"><?=e($l)?></label></div><?php endforeach;?></div>
        <div class="col-12 d-grid"><button class="btn btn-primary"><i class="bi bi-megaphone me-1"></i>Enviar anuncio</button></div>
      </form>
    </div></div></div>
    <div class="col-xl-7"><div class="card"><div class="card-body p-0"><ul class="list-group list-group-flush">
      <?php foreach ($announcements as $a):?><li class="list-group-item"><div class="d-flex justify-content-between"><strong><?=e($a['title'])?></strong><small class="text-body-secondary"><?=cw_dt($a['created_at'], 'd/m/Y H:i')?> · <?=e($a['recipients'])?> destinatarios</small></div><div class="small"><?=nl2br(e($a['body']))?></div></li><?php endforeach;?>
      <?php if (!$announcements):?><li class="list-group-item text-body-secondary">Sin anuncios.</li><?php endif;?>
    </ul></div></div></div>
  </div>

<?php elseif ($tab === 'inbound'):?>
  <div class="row g-3">
    <div class="col-xl-8"><div class="card"><div class="card-body p-0"><div class="table-responsive"><table class="table table-sm align-middle mb-0">
      <thead><tr><th>Recibido</th><th>De</th><th>Tipo</th><th>Mensaje</th><th>Estado</th></tr></thead><tbody>
      <?php foreach ($inbound as $m):?><tr><td><small><?=cw_dt($m['received_at'], 'd/m H:i')?></small></td><td><small><?=e($m['person_name'] ?? $m['staff_name'] ?? $m['sender_name'] ?? '')?><span class="d-block text-body-secondary"><?=e($m['sender_phone'] ?? '')?></span></small></td><td><?=cw_badge((string)$m['sender_kind'], ['member' => 'Miembro', 'staff' => 'Staff', 'unknown' => 'Desconocido'])?></td><td><small><?=e(mb_strimwidth((string)$m['body'], 0, 200, '…'))?></small></td><td><small><?=e(['new' => 'Nuevo', 'handled' => 'Atendido', 'ignored' => 'Ignorado'][$m['status']] ?? $m['status'])?></small></td></tr><?php endforeach;?>
      <?php if (!$inbound):?><tr><td colspan="5" class="text-center text-body-secondary py-4">Aún no hay mensajes entrantes. Llegarán por WhatsApp cuando se conecte el proveedor.</td></tr><?php endif;?>
      </tbody></table></div></div></div></div>
    <div class="col-xl-4"><div class="card"><div class="card-header"><strong>Probar identificación</strong><small class="d-block text-body-secondary">Simula un mensaje entrante para ver si el teléfono corresponde a un miembro o al staff.</small></div><div class="card-body">
      <form method="post" action="<?=url('cowork-inbound-test')?>" class="row g-2"><?=csrf_field()?>
        <div class="col-12"><input class="form-control" name="phone" placeholder="0414 1234567" required></div>
        <div class="col-12"><input class="form-control" name="name" placeholder="Nombre (opcional)"></div>
        <div class="col-12"><textarea class="form-control" name="body" rows="2" placeholder="¿Hay una sala libre mañana a las 10?">¿Hay una sala libre mañana a las 10?</textarea></div>
        <div class="col-12 d-grid"><button class="btn btn-outline-primary">Registrar mensaje de prueba</button></div>
      </form>
    </div></div></div>
  </div>

<?php else:?>
  <div class="card" style="max-width:720px"><div class="card-body">
    <form method="post" action="<?=url('cowork-messaging-settings-save')?>" class="row g-2"><?=csrf_field()?>
      <div class="col-md-6"><label class="form-label">Recordatorio antes de la reserva (min)</label><input class="form-control" type="number" min="5" max="1440" name="reminder_minutes" value="<?=e($s['reminder_minutes'] ?? 30)?>"></div>
      <div class="col-md-6"><label class="form-label">Aviso antes de terminar (min)</label><input class="form-control" type="number" min="5" max="240" name="ending_minutes" value="<?=e($s['ending_minutes'] ?? 10)?>"></div>
      <div class="col-md-6"><label class="form-label">Avisar con pocas horas de sala (h o menos)</label><input class="form-control" name="low_hours_threshold" inputmode="decimal" value="<?=e($s['low_hours_threshold'] ?? 2)?>"></div>
      <div class="col-md-6"><label class="form-label">Hora del resumen diario del staff</label><input class="form-control" type="number" min="0" max="23" name="staff_summary_hour" value="<?=e($s['staff_summary_hour'] ?? 7)?>"></div>
      <div class="col-12"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" name="auto_complete_bookings" value="1" id="ac" <?=!empty($s['auto_complete_bookings'])?'checked':''?>><label class="form-check-label" for="ac">Marcar como completadas las reservas una hora después de terminar</label></div></div>
      <div class="col-12"><div class="alert alert-secondary small mb-0"><i class="bi bi-whatsapp me-1"></i>WhatsApp: <strong><?=!empty($s['whatsapp_enabled'])?'activo':'pendiente de conectar'?></strong>. El programador (<code>tools/cowork-scheduler.php</code>, cada 5 min) genera los recordatorios y envía la cola.</div></div>
      <div class="col-12 d-flex justify-content-end"><button class="btn btn-primary">Guardar</button></div>
    </form>
  </div></div>
<?php endif;?>
