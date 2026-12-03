<?php
$labels = CoworkService::BOOKING_STATUS;
$upcoming = array_values(array_filter($bookings, static fn($b) => $b['status'] === 'confirmed' && strtotime((string) $b['ends_at']) >= time()));
$past = array_values(array_filter($bookings, static fn($b) => !($b['status'] === 'confirmed' && strtotime((string) $b['ends_at']) >= time())));
$cancelMin = (int) ($settings['portal_cancel_minutes'] ?? 60);
$highlight = query_int('highlight');
$pending = (bool) array_filter($upcoming, static fn($b) => $b['access_status'] === 'pending');
?>
<div class="d-flex justify-content-between align-items-center mb-2"><h5 class="mb-0">Próximas</h5><a class="btn btn-sm cw-btn" href="<?=url('mi-espacio-reservar')?>"><i class="bi bi-plus-lg"></i> Reservar</a></div>
<?php if (!$upcoming):?><div class="cw-card text-secondary">No tienes reservas próximas.</div><?php endif;?>
<?php foreach ($upcoming as $b): $mine = (int) $b['person_id'] === (int) $personId;?>
<div class="cw-card <?=$highlight === (int) $b['id'] ? 'border border-success' : ''?>" id="b<?=e($b['id'])?>">
  <div class="d-flex justify-content-between"><div><strong><?=e($b['area_name'])?></strong><div class="small text-secondary"><?=e(ucfirst(CoworkService::fmtDay(substr((string) $b['starts_at'], 0, 10))))?> · <?=e(date('H:i', strtotime((string) $b['starts_at'])))?>–<?=e(date('H:i', strtotime((string) $b['ends_at'])))?></div><?php if (!$mine):?><div class="small text-secondary"><i class="bi bi-person"></i> <?=e($b['person_name'] ?? $b['client_name'])?></div><?php endif;?></div>
    <div class="text-end small"><span class="text-success"><?=e(CoworkService::fmtHours($b['credit_hours']))?> incluidas</span><?php if ((float) $b['amount'] > 0):?><div><?=e(CoworkService::fmtMoney($b['amount'], (string) $b['currency']))?></div><?php endif;?></div></div>
  <?php $creds = array_values(array_filter($credentials[(int) $b['id']] ?? [], static fn($c) => $c['qr_path'] && in_array($c['status'], ['synced', 'pending', 'warning'], true)));
  if ($creds && $b['access_status'] !== 'pending'):?>
    <div class="text-center mt-3">
      <?php foreach ($creds as $c):?><div class="mb-2"><img class="cw-qr" src="<?=url('mi-espacio-qr', ['cred' => $c['id']])?>" alt="QR de la reserva" loading="lazy"><?php if (count($creds) > 1):?><div class="small"><strong><?=e(implode(', ', array_column(json_decode((string) $c['doors_json'], true) ?: [], 'name')))?></strong></div><?php endif;?></div><?php endforeach;?>
      <div class="small text-secondary"><?= count($creds) > 1 ? 'Usa cada QR en las puertas indicadas. ' : '' ?>Válido desde <?=e((int) ($settings['access_margin_minutes'] ?? 15))?> min antes hasta <?=e((int) ($settings['access_margin_minutes'] ?? 15))?> min después.</div></div>
  <?php elseif ($b['access_status'] === 'pending'):?><div class="small text-secondary mt-2"><span class="spinner-border spinner-border-sm"></span> Preparando el QR de acceso…</div>
  <?php elseif (in_array($b['access_status'], ['error', 'warning'], true)):?><div class="small text-warning mt-2"><i class="bi bi-exclamation-triangle"></i> El QR no está disponible; la recepción te dará acceso.</div><?php endif;?>
  <?php if (strtotime((string) $b['starts_at']) - time() >= $cancelMin * 60):?>
    <form method="post" action="<?=url('mi-espacio-reserva-cancelar')?>" class="mt-3" onsubmit="return confirm('¿Cancelar esta reserva?');"><?=csrf_field()?><input type="hidden" name="booking_id" value="<?=e($b['id'])?>"><button class="btn btn-sm btn-outline-danger w-100">Cancelar reserva</button></form>
  <?php else:?><div class="small text-secondary mt-2">Ya no se puede cancelar desde la app (menos de <?=e($cancelMin)?> min).</div><?php endif;?>
</div>
<?php endforeach;?>

<h5 class="mt-4">Historial</h5>
<div class="cw-card"><ul class="cw-list">
  <?php foreach (array_slice($past, 0, 30) as $b):?><li><div class="cw-icon"><i class="bi bi-easel"></i></div><div class="flex-grow-1"><strong><?=e($b['area_name'])?></strong><div class="small text-secondary"><?=e(date('d/m/Y H:i', strtotime((string) $b['starts_at'])))?>–<?=e(date('H:i', strtotime((string) $b['ends_at'])))?></div></div><span class="badge text-bg-<?=$b['status'] === 'cancelled' ? 'secondary' : 'light'?>"><?=e($labels[$b['status']] ?? $b['status'])?></span></li><?php endforeach;?>
  <?php if (!$past):?><li class="text-secondary">Sin historial.</li><?php endif;?>
</ul></div>
<?php if ($pending):?><script>setTimeout(function(){location.reload();},6000);</script><?php endif;?>
