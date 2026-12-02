<?php
$user = current_user() ?? [];
$flashes = pull_flashes();
$currentRoute = route_name();
$edition = NodeEdition::info();
$primary = (string) ($edition['theme']['primary'] ?? '#0f8a7e');
$canBill = !empty($canBill);
$unreadMessages = (int) ($unreadMessages ?? 0);
$nav = [
    ['mi-espacio', 'bi-house-door', 'Inicio'],
    ['mi-espacio-reservar', 'bi-plus-circle', 'Reservar'],
    ['mi-espacio-calendario', 'bi-calendar3', 'Calendario'],
    ['mi-espacio-reservas', 'bi-calendar2-check', 'Reservas'],
];
?><!doctype html>
<html lang="es" data-bs-theme="light">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="theme-color" content="<?=e($primary)?>">
<title><?=e($title ?? 'Mi Espacio')?> · <?=e(config('app.instance_name'))?></title>
<link rel="stylesheet" href="<?=asset('assets/vendor/2cam-ui/assets/adminlte/adminlte.min.css')?>">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
<style>
:root{--cw:<?=e($primary)?>;--cw-dark:#10242b}
body{background:#f3f6f6;padding-bottom:84px;font-size:15px}
.cw-header{background:var(--cw-dark);color:#fff;padding:14px 16px calc(14px + env(safe-area-inset-top)) ;display:flex;align-items:center;gap:12px;position:sticky;top:0;z-index:20}
.cw-header .brand{display:flex;flex-direction:column;line-height:1.15}.cw-header .brand small{opacity:.7;font-size:.75rem}
.cw-header .avatar{margin-left:auto;width:36px;height:36px;border-radius:50%;background:var(--cw);display:grid;place-items:center;font-weight:700}
.cw-main{max-width:760px;margin:0 auto;padding:16px}
.cw-card{background:#fff;border-radius:16px;box-shadow:0 1px 3px rgba(16,36,43,.08);padding:16px;margin-bottom:14px}
.cw-card h2{font-size:1rem;font-weight:700;margin:0 0 10px}
.cw-hero{background:linear-gradient(135deg,var(--cw),#0b5f57);color:#fff;border-radius:18px;padding:18px;margin-bottom:14px}
.cw-hero h1{font-size:1.35rem;margin:2px 0 6px;font-weight:700}
.cw-kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(130px,1fr));gap:10px;margin-top:12px}
.cw-kpi{background:rgba(255,255,255,.14);border-radius:12px;padding:10px}.cw-kpi strong{display:block;font-size:1.15rem}
.cw-btn{background:var(--cw);border-color:var(--cw);color:#fff}.cw-btn:hover{background:#0b6f66;color:#fff}
.cw-list{list-style:none;margin:0;padding:0}.cw-list li{display:flex;gap:12px;align-items:center;padding:10px 0;border-bottom:1px solid #eef1f1}.cw-list li:last-child{border-bottom:0}
.cw-icon{width:40px;height:40px;border-radius:12px;background:#e6f4f2;color:var(--cw);display:grid;place-items:center;font-size:1.15rem;flex:0 0 40px}
.cw-qr{width:min(260px,70vw);aspect-ratio:1;border-radius:14px;border:1px solid #e2e8e8;background:#fff;object-fit:contain;padding:8px}
.cw-pin{font-family:ui-monospace,monospace;font-size:1.6rem;letter-spacing:.35em;font-weight:700}
.cw-slot{display:flex;justify-content:space-between;align-items:center;gap:10px;padding:10px 12px;border:1px solid #e2e8e8;border-radius:12px;margin-bottom:8px;background:#fff}
.cw-timeline{position:relative;height:26px;background:#e7efee;border-radius:8px;overflow:hidden}.cw-timeline span{position:absolute;top:0;height:100%;background:#c9d3d3}.cw-timeline span.mine{background:var(--cw)}
.cw-bottom{position:fixed;bottom:0;left:0;right:0;background:#fff;border-top:1px solid #e2e8e8;display:flex;justify-content:space-around;padding:6px 4px calc(6px + env(safe-area-inset-bottom));z-index:30}
.cw-bottom a,.cw-bottom button{flex:1;text-align:center;color:#5f6f72;text-decoration:none;font-size:.72rem;display:flex;flex-direction:column;align-items:center;gap:2px;background:none;border:0}
.cw-bottom a.active{color:var(--cw);font-weight:600}.cw-bottom i{font-size:1.3rem}
.cw-alert{border-radius:12px;padding:10px 14px;margin-bottom:12px}
</style>
</head>
<body>
<header class="cw-header">
  <i class="bi bi-briefcase fs-4"></i>
  <div class="brand"><strong>Mi Espacio</strong><small><?=e(config('app.instance_name'))?></small></div>
  <div class="avatar" title="<?=e($user['name'] ?? '')?>"><?=e(mb_strtoupper(mb_substr((string) ($user['name'] ?? 'M'), 0, 1)))?></div>
</header>
<main class="cw-main">
  <?php foreach ($flashes as $flash): $t = $flash['type'] === 'danger' ? 'danger' : ($flash['type'] === 'success' ? 'success' : 'info');?><div class="alert alert-<?=e($t)?> cw-alert"><?=e($flash['message'])?></div><?php endforeach;?>
  <?=$content?>
</main>
<nav class="cw-bottom" aria-label="Navegación">
  <?php foreach ($nav as [$r, $icon, $label]):?><a href="<?=url($r)?>" class="<?=$currentRoute === $r ? 'active' : ''?>"><i class="bi <?=e($icon)?>"></i><span><?=e($label)?></span></a><?php endforeach;?>
  <button type="button" data-bs-toggle="offcanvas" data-bs-target="#cwMore"><i class="bi bi-three-dots"></i><span>Más</span></button>
</nav>
<div class="offcanvas offcanvas-bottom" tabindex="-1" id="cwMore" style="height:auto">
  <div class="offcanvas-header"><strong><?=e($user['name'] ?? '')?></strong><button class="btn-close" data-bs-dismiss="offcanvas"></button></div>
  <div class="offcanvas-body pt-0"><div class="list-group list-group-flush">
    <?php if (class_exists('CoworkMessagingService')):?><a class="list-group-item list-group-item-action" href="<?=url('mi-espacio-mensajes')?>"><i class="bi bi-chat-dots me-2"></i>Mensajes<?php if ($unreadMessages):?> <span class="badge text-bg-danger"><?=e($unreadMessages)?></span><?php endif;?></a><?php endif;?>
    <?php if ($canBill):?><a class="list-group-item list-group-item-action" href="<?=url('mi-espacio-facturas')?>"><i class="bi bi-receipt me-2"></i>Facturas</a><?php endif;?>
    <a class="list-group-item list-group-item-action text-danger" href="<?=url('logout')?>"><i class="bi bi-box-arrow-right me-2"></i>Cerrar sesión</a>
  </div></div>
</div>
<script src="<?=asset('assets/vendor/bootstrap/bootstrap.bundle.min.js')?>"></script>
</body></html>
