<?php require __DIR__.'/_ui.php';
$step = $view === 'month' ? '+1 month' : '+7 days';
$back = $view === 'month' ? '-1 month' : '-7 days';
$byDay = [];
foreach ($bookings as $b) {
    $d = substr((string) $b['starts_at'], 0, 10);
    $last = substr((string) $b['ends_at'], 0, 10);
    while ($d <= $last) { $byDay[$d][] = $b; $d = date('Y-m-d', strtotime($d.' +1 day')); }
}
$spaceList = array_merge($spaces['rooms'], $spaces['offices']);
$colors = ['#0f8a7e', '#3b6fd8', '#c26b1b', '#8a3fb8', '#c23b5a', '#2f7d32', '#6b5b95', '#1f8fa8'];
$colorOf = static function (int $areaId) use ($spaceList, $colors) { foreach ($spaceList as $i => $a) if ((int) $a['id'] === $areaId) return $colors[$i % count($colors)]; return '#6c757d'; };
$calTitle = $view === 'month' ? CoworkService::fmtMonth($date) : date('d/m', strtotime($from)).' – '.date('d/m/Y', strtotime($to));
?>
<style>
.cal-grid{display:grid;grid-template-columns:repeat(7,1fr);gap:6px}
.cal-head{font-size:.75rem;text-transform:uppercase;color:var(--bs-secondary-color);text-align:center}
.cal-day{background:var(--bs-body-bg);border:1px solid var(--bs-border-color);border-radius:10px;min-height:<?=$view==='month'?'110px':'340px'?>;padding:6px;font-size:.78rem;overflow:hidden}
.cal-day.other{opacity:.45}.cal-day.today{border-color:var(--bs-primary);box-shadow:0 0 0 1px var(--bs-primary)}
.cal-ev{display:block;border-radius:6px;color:#fff;padding:2px 5px;margin-top:3px;text-decoration:none;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
@media(max-width:900px){.cal-grid{grid-template-columns:1fr}.cal-head{display:none}.cal-day{min-height:auto}}
</style>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <div class="btn-group">
    <a class="btn btn-outline-secondary" href="<?=url('cowork-calendar', ['view' => $view, 'date' => date('Y-m-d', strtotime($date.' '.$back)), 'area_id' => $areaId ?: null])?>"><i class="bi bi-chevron-left"></i></a>
    <a class="btn btn-outline-secondary" href="<?=url('cowork-calendar', ['view' => $view, 'area_id' => $areaId ?: null])?>">Hoy</a>
    <a class="btn btn-outline-secondary" href="<?=url('cowork-calendar', ['view' => $view, 'date' => date('Y-m-d', strtotime($date.' '.$step)), 'area_id' => $areaId ?: null])?>"><i class="bi bi-chevron-right"></i></a>
  </div>
  <h5 class="mb-0"><?=e($calTitle)?></h5>
  <form method="get" class="d-flex gap-2"><input type="hidden" name="route" value="cowork-calendar"><input type="hidden" name="date" value="<?=e($date)?>">
    <select class="form-select form-select-sm" name="area_id" onchange="this.form.submit()"><option value="">Todos los espacios</option><?php foreach ($spaceList as $a):?><option value="<?=e($a['id'])?>" <?=$areaId===(int)$a['id']?'selected':''?>><?=e($a['name'])?></option><?php endforeach;?></select>
    <div class="btn-group btn-group-sm"><a class="btn btn-outline-primary <?=$view==='week'?'active':''?>" href="<?=url('cowork-calendar', ['view' => 'week', 'date' => $date, 'area_id' => $areaId ?: null])?>">Semana</a><a class="btn btn-outline-primary <?=$view==='month'?'active':''?>" href="<?=url('cowork-calendar', ['view' => 'month', 'date' => $date, 'area_id' => $areaId ?: null])?>">Mes</a></div>
  </form>
</div>
<div class="d-flex flex-wrap gap-2 mb-2 small"><?php foreach ($spaceList as $a): if ($areaId && $areaId !== (int)$a['id']) continue;?><span><i class="bi bi-square-fill" style="color:<?=e($colorOf((int)$a['id']))?>"></i> <?=e($a['name'])?></span><?php endforeach;?></div>
<div class="cal-grid">
  <?php foreach (['Lun','Mar','Mié','Jue','Vie','Sáb','Dom'] as $h):?><div class="cal-head"><?=$h?></div><?php endforeach;?>
  <?php for ($d = $from; $d <= $to; $d = date('Y-m-d', strtotime($d.' +1 day'))): $other = $view === 'month' && substr($d, 0, 7) !== substr($date, 0, 7); $events = $byDay[$d] ?? [];?>
    <div class="cal-day <?=$other?'other':''?> <?=$d===date('Y-m-d')?'today':''?>">
      <div class="d-flex justify-content-between"><a class="fw-semibold text-decoration-none" href="<?=url('cowork-bookings', ['date' => $d])?>"><?=e(date('j', strtotime($d)))?></a><?php if ($view==='week'):?><small class="text-body-secondary"><?=e(date('d/m', strtotime($d)))?></small><?php endif;?></div>
      <?php foreach (array_slice($events, 0, $view === 'month' ? 4 : 30) as $b):?>
        <a class="cal-ev" style="background:<?=e($colorOf((int)$b['area_id']))?>" href="<?=url('cowork-bookings', ['date' => $d])?>" title="<?=e($b['area_name'].' · '.$b['client_name'].' · '.date('H:i', strtotime((string)$b['starts_at'])).'–'.date('H:i', strtotime((string)$b['ends_at'])))?>"><?=e(date('H:i', strtotime((string)$b['starts_at'])))?> <?=e($view==='month' ? $b['area_name'] : $b['area_name'].' · '.$b['client_name'])?></a>
      <?php endforeach;?>
      <?php if ($view === 'month' && count($events) > 4):?><small class="text-body-secondary">+<?=count($events) - 4?> más</small><?php endif;?>
    </div>
  <?php endfor;?>
</div>
