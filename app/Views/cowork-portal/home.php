<?php
$user = current_user() ?? [];
$h = $home;
$first = explode(' ', (string) ($user['name'] ?? ''))[0];
$id = $h['identity'];
$pass = $h['day_pass'];
$pending = ($pass['access_status'] ?? '') === 'pending';
foreach ($h['upcoming'] as $b) if ($b['access_status'] === 'pending') $pending = true;
$totalHours = array_sum(array_map(static fn($c) => (float) $c['room_hours'], $h['clients']));
?>
<section class="cw-hero">
  <small>Hola, <?=e($first)?></small>
  <h1><?=e(config('app.instance_name'))?></h1>
  <div><?=e(implode(' · ', array_map(static fn($c) => $c['client_name'], $h['clients'])) ?: 'Sin cliente activo')?></div>
  <div class="cw-kpis">
    <div class="cw-kpi"><small>Horas de sala</small><strong><?=e(CoworkService::fmtHours($totalHours))?></strong></div>
    <div class="cw-kpi"><small>Próximas reservas</small><strong><?=e(count($h['upcoming']))?></strong></div>
    <div class="cw-kpi"><small>Acceso hoy</small><strong><?= $h['today_window'] ? e($h['today_window']['start'].'–'.$h['today_window']['end']) : '—' ?></strong></div>
  </div>
</section>

<?php if (!$h['clients']):?>
  <div class="cw-card text-center"><i class="bi bi-hourglass fs-1 text-secondary"></i><p class="mb-0">Tu membresía no está activa. Contacta a la administración.</p></div>
<?php endif;?>

<?php $vendorLabels = CoworkAccessService::VENDOR_LABELS; $passCreds = array_values(array_filter($h['day_pass_credentials'], static fn($c) => $c['status'] !== 'revoked'));
$doorNames = static fn(array $c) => implode(', ', array_column(json_decode((string) $c['doors_json'], true) ?: [], 'name'));?>
<?php if ($h['openable']):?>
<div class="cw-card">
  <h2><i class="bi bi-door-open me-1"></i>Abrir puerta</h2>
  <?php foreach ($h['openable'] as $d):?>
    <form method="post" action="<?=url('mi-espacio-abrir')?>" class="cw-slot"><?=csrf_field()?><input type="hidden" name="access_point_id" value="<?=e($d['access_point_id'])?>">
      <div><strong><?=e($d['name'])?></strong><div class="small text-secondary"><?=e($d['reason'])?></div></div>
      <?php if ($d['can_remote_open']):?><button class="btn cw-btn"><i class="bi bi-unlock"></i> Abrir</button><?php else:?><span class="small text-secondary">No disponible</span><?php endif;?>
    </form>
  <?php endforeach;?>
</div>
<?php endif;?>

<?php if ($h['access_enabled'] && ($h['today_window'] || $h['member_qr'])):?>
<div class="cw-card text-center">
  <h2><i class="bi bi-qr-code me-1"></i>Tu acceso</h2>
  <?php if ($h['member_qr']):?>
    <img class="cw-qr" src="<?=url('mi-espacio-qr', ['kind' => 'member'])?>" alt="QR permanente">
    <p class="small text-secondary mt-2">QR permanente · <?=e(implode(', ', array_column($h['member_qr']['doors'], 'name')))?></p>
  <?php endif;?>
  <?php if ($h['today_window']):?>
    <?php foreach ($passCreds as $c): if (!$c['qr_path'] || $c['status'] === 'error') continue;?>
      <div class="mt-2"><img class="cw-qr" src="<?=url('mi-espacio-qr', ['cred' => $c['id']])?>" alt="QR de hoy"><p class="small text-secondary mt-1 mb-0">Hoy · <?=e($doorNames($c))?><?= count($passCreds) > 1 ? ' · '.e($vendorLabels[$c['vendor']] ?? $c['vendor']) : '' ?></p></div>
    <?php endforeach;?>
    <?php if ($pass && $pass['access_status'] === 'pending'):?>
      <div class="spinner-border text-success my-3"></div><p class="small text-secondary mb-0">Preparando tu QR…</p>
    <?php elseif (!$passCreds || in_array($pass['access_status'] ?? '', ['error', 'revoked'], true)):?>
      <?php if ($pass && $pass['access_status'] === 'error'):?><div class="alert alert-warning small">No se pudo generar el QR. Inténtalo de nuevo o avisa a la administración.</div><?php endif;?>
      <?php if (!$h['member_qr']):?><p class="text-secondary small">Genera un QR válido solo por hoy, dentro del horario de tu contrato (<?=e($h['today_window']['start'].'–'.$h['today_window']['end'])?>).</p><?php endif;?>
      <form method="post" action="<?=url('mi-espacio-pase')?>"><?=csrf_field()?><button class="btn <?=$h['member_qr'] ? 'btn-outline-secondary' : 'cw-btn btn-lg'?> w-100"><i class="bi bi-qr-code me-1"></i>Obtener QR de hoy</button></form>
    <?php endif;?>
  <?php endif;?>
  <?php if ($id && $id['pin'] !== '' && $id['sync_status'] === 'synced'):?>
    <hr><div class="small text-secondary">También puedes entrar con tu PIN en el teclado del lector</div>
    <div class="cw-pin" id="cw-pin" data-pin="<?=e($id['pin'])?>">••••••</div>
    <button class="btn btn-sm btn-outline-secondary" type="button" onclick="var p=document.getElementById('cw-pin');p.textContent=p.textContent.indexOf('•')>-1?p.dataset.pin:'••••••';"><i class="bi bi-eye"></i> Mostrar / ocultar</button>
  <?php endif;?>
</div>
<?php endif;?>

<div class="cw-card">
  <div class="d-flex justify-content-between align-items-center mb-2"><h2 class="mb-0">Próximas reservas</h2><a class="btn btn-sm cw-btn" href="<?=url('mi-espacio-reservar')?>"><i class="bi bi-plus-lg"></i> Reservar</a></div>
  <?php if (!$h['upcoming']):?><p class="text-secondary mb-0">No tienes reservas próximas.</p><?php else:?>
  <ul class="cw-list">
    <?php foreach (array_slice($h['upcoming'], 0, 5) as $b):?>
      <li><div class="cw-icon"><i class="bi bi-easel"></i></div>
        <div class="flex-grow-1"><strong><?=e($b['area_name'])?></strong><div class="small text-secondary"><?=e(ucfirst(CoworkService::fmtDay(substr((string) $b['starts_at'], 0, 10))))?> · <?=e(date('H:i', strtotime((string) $b['starts_at'])))?>–<?=e(date('H:i', strtotime((string) $b['ends_at'])))?></div></div>
        <?php if ($b['access_status'] === 'synced'):?><a class="btn btn-sm btn-outline-success" href="<?=url('mi-espacio-reservas')?>#b<?=e($b['id'])?>"><i class="bi bi-qr-code"></i></a><?php elseif ($b['access_status'] === 'pending'):?><span class="spinner-border spinner-border-sm text-success"></span><?php endif;?>
      </li>
    <?php endforeach;?>
  </ul><?php endif;?>
</div>

<?php foreach ($h['clients'] as $c):?>
<div class="cw-card">
  <h2><?=e($c['client_name'])?> <small class="text-secondary fw-normal">· <?=e(CoworkService::MEMBER_ROLES[$c['member_role']] ?? $c['member_role'])?></small></h2>
  <div class="d-flex justify-content-between"><span>Horas de sala disponibles</span><strong><?=e(CoworkService::fmtHours($c['room_hours']))?></strong></div>
  <?php if ($c['balance_due'] !== null):?><div class="d-flex justify-content-between"><span>Saldo por pagar</span><a href="<?=url('mi-espacio-facturas')?>" class="fw-bold <?=$c['balance_due'] > 0 ? 'text-danger' : 'text-success'?>"><?=e(CoworkService::fmtMoney($c['balance_due'], (string) ($settings['currency'] ?? 'USD')))?></a></div><?php endif;?>
  <?php foreach ($c['contracts'] as $k):?><div class="small text-secondary mt-2"><i class="bi bi-file-earmark-text"></i> <?=e(CoworkService::SPACE_KINDS[$k['space_kind']])?><?= $k['area_name'] ? ' · '.e($k['area_name']) : '' ?> · <?=e(CoworkService::RENTAL_MODES[$k['rental_mode']])?><?= $k['access_start'] ? ' · '.e(substr((string) $k['access_start'], 0, 5).'–'.substr((string) $k['access_end'], 0, 5)) : '' ?></div><?php endforeach;?>
</div>
<?php endforeach;?>
<?php if ($pending):?><script>setTimeout(function(){fetch('<?=url('mi-espacio-estado')?>',{credentials:'same-origin'}).then(r=>r.json()).then(()=>location.reload()).catch(()=>location.reload());},6000);</script><?php endif;?>
