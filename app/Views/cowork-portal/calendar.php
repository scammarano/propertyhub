<?php
$prev = date('Y-m-d', strtotime($weekStart.' -7 days'));
$next = date('Y-m-d', strtotime($weekStart.' +7 days'));
$ts = static fn(string $dt) => date('H:i', strtotime($dt));
?>
<div class="d-flex justify-content-between align-items-center mb-3">
  <a class="btn btn-outline-secondary btn-sm" href="<?=url('mi-espacio-calendario', ['date' => $prev])?>"><i class="bi bi-chevron-left"></i></a>
  <strong><?=e(date('d/m', strtotime($weekStart)))?> – <?=e(date('d/m/Y', strtotime($weekStart.' +6 days')))?></strong>
  <a class="btn btn-outline-secondary btn-sm" href="<?=url('mi-espacio-calendario', ['date' => $next])?>"><i class="bi bi-chevron-right"></i></a>
</div>
<?php foreach ($days as $day => $rows): $isPast = $day < date('Y-m-d');?>
<div class="cw-card <?=$day === date('Y-m-d') ? 'border border-success' : ''?>">
  <div class="d-flex justify-content-between align-items-center mb-2"><h2 class="mb-0"><?=e(ucfirst(CoworkService::fmtDay($day)))?></h2><?php if (!$isPast):?><a class="btn btn-sm btn-outline-success" href="<?=url('mi-espacio-reservar', ['date' => $day])?>">Reservar</a><?php endif;?></div>
  <?php foreach ($rows as $row): $open = strtotime($row['open']); $range = max(1, strtotime($row['close']) - $open); $mine = array_filter($row['busy'], static fn($b) => (int) ($b['person_id'] ?? 0) === (int) $personId);?>
    <div class="mb-2"><div class="d-flex justify-content-between small"><span><?=e($row['area']['name'])?></span><span class="text-secondary"><?php if (!$isPast) { $freeH = array_sum(array_map(static fn($f) => max(0, strtotime($f['end']) - max(strtotime($f['start']), time())) / 3600, $row['free'])); echo e(CoworkService::fmtHours($freeH).' libres'); }?></span></div>
      <div class="cw-timeline"><?php foreach ($row['busy'] as $b): $s = max(0, strtotime($b['start']) - $open); $w = max(0, strtotime($b['end']) - strtotime($b['start']));?><span class="<?=(int) ($b['person_id'] ?? 0) === (int) $personId ? 'mine' : ''?>" style="left:<?=round($s / $range * 100, 2)?>%;width:<?=round($w / $range * 100, 2)?>%" title="<?=e($ts($b['start']).'–'.$ts($b['end']))?>"></span><?php endforeach;?></div>
      <?php foreach ($mine as $b):?><div class="small text-success"><i class="bi bi-check2-circle"></i> Tu reserva <?=e($ts($b['start']))?>–<?=e($ts($b['end']))?></div><?php endforeach;?>
    </div>
  <?php endforeach;?>
  <?php if (!$rows):?><p class="text-secondary small mb-0">No hay salas reservables.</p><?php endif;?>
</div>
<?php endforeach;?>
