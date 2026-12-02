<?php require __DIR__.'/_ui.php';
$st = $stats;
$k = $st['kpis'];
$cur = $st['currency'];
$pct = static fn(float $v) => number_format($v * 100, 0, ',', '.').' %';
// Paleta validada (categórica y secuencial azul) del sistema de gráficos.
$seq = ['#cce3fd', '#9dc8f7', '#6aabf1', '#338ced', '#2370cd', '#1757ac', '#0e3d7e'];
$heatMax = 0.0;
foreach ($st['heat'] as $row) foreach (array_slice($row, 7, 15, true) as $v) $heatMax = max($heatMax, $v);
$heatColor = static function (float $v) use ($heatMax, $seq) { if ($v <= 0 || $heatMax <= 0) return 'var(--cs-empty)'; $i = (int) min(count($seq) - 1, floor($v / $heatMax * count($seq))); return $seq[$i]; };
$monthMax = max(1, ...array_map(static fn($m) => max($m['invoiced'], $m['collected']), array_values($st['months'])));
$monthNames = ['01' => 'Ene', '02' => 'Feb', '03' => 'Mar', '04' => 'Abr', '05' => 'May', '06' => 'Jun', '07' => 'Jul', '08' => 'Ago', '09' => 'Sep', '10' => 'Oct', '11' => 'Nov', '12' => 'Dic'];
$clientMax = max(1, ...array_map(static fn($c) => $c['hours'], $st['clients'] ?: [['hours' => 1]]));
$srcLabels = ['staff' => 'Staff', 'portal' => 'Mi Espacio', 'chatbot' => 'Chatbot', 'api' => 'API'];
$srcTotal = max(1, array_sum($st['sources']));
?>
<style>
:root{--cs-1:#257de0;--cs-2:#f47230;--cs-empty:#eef1f4;--cs-track:#eef1f4}
[data-bs-theme=dark]{--cs-1:#338ced;--cs-2:#e76624;--cs-empty:#2a2a2a;--cs-track:#2a2a2a}
.cs-bar{height:14px;background:var(--cs-track);border-radius:4px;overflow:hidden}.cs-bar>span{display:block;height:100%;background:var(--cs-1);border-radius:0 4px 4px 0}
.cs-heat{display:grid;grid-template-columns:42px repeat(15,1fr);gap:2px;font-size:.7rem}.cs-heat div{height:24px;border-radius:3px}.cs-heat .lbl{background:none;display:flex;align-items:center;color:var(--bs-secondary-color)}
.cs-cols{display:flex;align-items:flex-end;gap:10px;height:180px;border-bottom:1px solid var(--bs-border-color)}.cs-col{flex:1;display:flex;align-items:flex-end;justify-content:center;gap:2px;height:100%}
.cs-col span{width:40%;max-width:18px;border-radius:4px 4px 0 0;min-height:1px}
.cs-swatch{display:inline-block;width:10px;height:10px;border-radius:2px;margin-right:4px}
</style>
<form class="d-flex flex-wrap gap-2 align-items-end mb-3" method="get"><input type="hidden" name="route" value="cowork-stats">
  <div><label class="form-label small mb-0">Desde</label><input class="form-control form-control-sm" type="date" name="from" value="<?=e($st['from'])?>"></div>
  <div><label class="form-label small mb-0">Hasta</label><input class="form-control form-control-sm" type="date" name="to" value="<?=e($st['to'])?>"></div>
  <?php foreach ([7 => '7 días', 30 => '30 días', 90 => '90 días'] as $d => $l):?><a class="btn btn-sm btn-outline-secondary" href="<?=url('cowork-stats', ['from' => date('Y-m-d', strtotime('-'.($d - 1).' days')), 'to' => date('Y-m-d')])?>"><?=$l?></a><?php endforeach;?>
  <button class="btn btn-sm btn-primary">Aplicar</button>
</form>

<div class="row g-3 mb-3">
  <?php foreach ([
    ['Ocupación de salas', $pct($k['room_occupancy']), CoworkService::fmtHours($k['room_hours_booked']).' reservadas', 'bi bi-easel'],
    ['Oficinas alquiladas', $k['offices_occupied'].' / '.$k['offices_total'], CoworkService::fmtHours($k['office_hours_booked']).' por hora/día', 'bi bi-door-closed'],
    ['Reservas', (string) $k['bookings'], $pct($k['cancel_rate']).' canceladas · '.$k['no_show'].' no asistió', 'bi bi-calendar-check'],
    ['Ingreso mensual recurrente', CoworkService::fmtMoney($k['mrr'], $cur), 'contratos mensuales activos', 'bi bi-graph-up-arrow'],
    ['Por cobrar', CoworkService::fmtMoney($k['receivable'], $cur), CoworkService::fmtMoney($k['overdue'], $cur).' vencido', 'bi bi-hourglass'],
    ['Horas de sala', CoworkService::fmtHours($k['credits_used']).' usadas', 'de '.CoworkService::fmtHours($k['credits_granted']).' acreditadas', 'bi bi-hourglass-split'],
  ] as [$label, $value, $sub, $icon]):?>
  <div class="col-6 col-xl-2"><div class="card h-100"><div class="card-body"><div class="small text-body-secondary"><i class="<?=e($icon)?> me-1"></i><?=e($label)?></div><div class="fs-5 fw-semibold text-nowrap"><?=e($value)?></div><div class="small text-body-secondary"><?=e($sub)?></div></div></div></div>
  <?php endforeach;?>
</div>

<div class="row g-3 mb-3">
  <div class="col-xl-5"><div class="card h-100"><div class="card-header"><strong>Ocupación por sala</strong><small class="d-block text-body-secondary">Horas reservadas sobre horas de apertura del período</small></div><div class="card-body">
    <?php foreach ($st['rooms'] as $r):?><div class="mb-3" title="<?=e($r['name'].': '.CoworkService::fmtHours($r['booked']).' de '.CoworkService::fmtHours($r['open_hours']).' · '.$r['bookings'].' reservas')?>">
      <div class="d-flex justify-content-between small"><span><?=e($r['name'])?></span><span class="fw-semibold"><?=e($pct($r['rate']))?> <span class="text-body-secondary fw-normal">· <?=e(CoworkService::fmtHours($r['booked']))?></span></span></div>
      <div class="cs-bar"><span style="width:<?=round($r['rate'] * 100, 1)?>%"></span></div></div><?php endforeach;?>
    <?php if (!$st['rooms']):?><p class="text-body-secondary mb-0">No hay salas reservables.</p><?php endif;?>
  </div></div></div>
  <div class="col-xl-7"><div class="card h-100"><div class="card-header"><strong>Horas pico de las salas</strong><small class="d-block text-body-secondary">Horas reservadas por día de la semana y hora (07–21 h)</small></div><div class="card-body">
    <div class="cs-heat"><div class="lbl"></div><?php for ($h = 7; $h < 22; $h++):?><div class="lbl justify-content-center"><?=$h?></div><?php endfor;?>
      <?php foreach ([1 => 'Lun', 2 => 'Mar', 3 => 'Mié', 4 => 'Jue', 5 => 'Vie', 6 => 'Sáb', 7 => 'Dom'] as $d => $dl):?><div class="lbl"><?=$dl?></div><?php for ($h = 7; $h < 22; $h++): $v = (float) $st['heat'][$d][$h];?><div style="background:<?=e($heatColor($v))?>" title="<?=e($dl.' '.$h.':00 · '.CoworkService::fmtHours($v))?>"></div><?php endfor;?><?php endforeach;?>
    </div>
    <div class="d-flex align-items-center gap-1 small text-body-secondary mt-2">Menos <?php foreach ($seq as $c):?><span class="cs-swatch" style="background:<?=e($c)?>"></span><?php endforeach;?> Más (máx. <?=e(CoworkService::fmtHours($heatMax))?>)</div>
  </div></div></div>
</div>

<div class="row g-3">
  <div class="col-xl-7"><div class="card h-100"><div class="card-header d-flex justify-content-between"><div><strong>Facturado y cobrado · 12 meses</strong></div><div class="small"><span class="cs-swatch" style="background:var(--cs-1)"></span>Facturado <span class="cs-swatch ms-2" style="background:var(--cs-2)"></span>Cobrado</div></div><div class="card-body">
    <div class="cs-cols"><?php foreach ($st['months'] as $ym => $m):?><div class="cs-col" title="<?=e($monthNames[substr($ym, 5)].' '.substr($ym, 0, 4).' · facturado '.CoworkService::fmtMoney($m['invoiced'], $cur).' · cobrado '.CoworkService::fmtMoney($m['collected'], $cur))?>"><span style="height:<?=round($m['invoiced'] / $monthMax * 100, 1)?>%;background:var(--cs-1)"></span><span style="height:<?=round($m['collected'] / $monthMax * 100, 1)?>%;background:var(--cs-2)"></span></div><?php endforeach;?></div>
    <div class="d-flex gap-2 small text-body-secondary mt-1"><?php foreach (array_keys($st['months']) as $ym):?><div class="flex-fill text-center"><?=e($monthNames[substr($ym, 5)])?></div><?php endforeach;?></div>
    <details class="mt-2 small"><summary>Ver tabla</summary><table class="table table-sm mb-0 mt-2"><thead><tr><th>Mes</th><th class="text-end">Facturado</th><th class="text-end">Cobrado</th></tr></thead><tbody><?php foreach ($st['months'] as $ym => $m):?><tr><td><?=e($monthNames[substr($ym, 5)].' '.substr($ym, 0, 4))?></td><td class="text-end"><?=cw_money($m['invoiced'], $cur)?></td><td class="text-end"><?=cw_money($m['collected'], $cur)?></td></tr><?php endforeach;?></tbody></table></details>
  </div></div></div>
  <div class="col-xl-5">
    <div class="card mb-3"><div class="card-header"><strong>Clientes con más uso</strong><small class="d-block text-body-secondary">Horas reservadas en el período</small></div><div class="card-body">
      <?php foreach ($st['clients'] as $c):?><div class="mb-2" title="<?=e($c['name'].' · '.$c['bookings'].' reservas · '.CoworkService::fmtMoney($c['amount'], $cur))?>"><div class="d-flex justify-content-between small"><span><?=e($c['name'])?></span><span class="fw-semibold"><?=e(CoworkService::fmtHours($c['hours']))?></span></div><div class="cs-bar"><span style="width:<?=round($c['hours'] / $clientMax * 100, 1)?>%"></span></div></div><?php endforeach;?>
      <?php if (!$st['clients']):?><p class="text-body-secondary mb-0">Sin reservas en el período.</p><?php endif;?>
    </div></div>
    <div class="card"><div class="card-header"><strong>¿Desde dónde reservan?</strong></div><div class="card-body">
      <?php foreach ($st['sources'] as $src => $n): if ($src === 'api' && !$n) continue;?><div class="mb-2"><div class="d-flex justify-content-between small"><span><?=e($srcLabels[$src] ?? $src)?></span><span class="fw-semibold"><?=e($n)?></span></div><div class="cs-bar"><span style="width:<?=round($n / $srcTotal * 100, 1)?>%"></span></div></div><?php endforeach;?>
    </div></div>
  </div>
</div>
