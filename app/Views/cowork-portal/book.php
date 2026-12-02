<?php
$bookable = array_values(array_filter($memberships, static fn($m) => (int) $m['can_book_rooms'] === 1));
$q = $quote['result'] ?? null;
$in = (array) ($quote['input'] ?? []);
$ts = static fn(string $dt) => date('H:i', strtotime($dt));
?>
<div class="cw-card">
  <h2><i class="bi bi-search me-1"></i>Buscar sala libre</h2>
  <form method="get" class="row g-2"><input type="hidden" name="route" value="mi-espacio-reservar">
    <div class="col-6"><label class="form-label small">Fecha</label><input class="form-control" type="date" name="date" value="<?=e($date)?>" min="<?=e(date('Y-m-d'))?>" max="<?=e(date('Y-m-d', strtotime('+'.(int) ($settings['portal_booking_days_ahead'] ?? 30).' days')))?>"></div>
    <div class="col-6"><label class="form-label small">Desde</label><input class="form-control" type="time" name="from" value="<?=e($from ?? '')?>"></div>
    <div class="col-6"><label class="form-label small">Duración</label><select class="form-select" name="minutes"><?php foreach ([30 => '30 min', 60 => '1 h', 90 => '1 h 30', 120 => '2 h', 180 => '3 h', 240 => '4 h'] as $m => $l):?><option value="<?=$m?>" <?=$minutes === $m ? 'selected' : ''?>><?=$l?></option><?php endforeach;?></select></div>
    <div class="col-6"><label class="form-label small">Personas</label><input class="form-control" type="number" min="0" name="people" value="<?=e($people ?: '')?>" placeholder="Opcional"></div>
    <div class="col-12 d-grid"><button class="btn cw-btn">Buscar</button></div>
  </form>
</div>

<?php if (is_array($q)):?>
<div class="cw-card border border-success">
  <h2><i class="bi bi-calculator me-1"></i>Confirma tu reserva</h2>
  <div class="d-flex justify-content-between"><span><?=e($q['area_name'])?></span><strong><?=e(ucfirst(CoworkService::fmtDay(substr($q['starts_at'], 0, 10))))?> <?=e($ts($q['starts_at']))?>–<?=e($ts($q['ends_at']))?></strong></div>
  <div class="d-flex justify-content-between small"><span>Duración</span><span><?=e(CoworkService::fmtHours($q['hours']))?></span></div>
  <div class="d-flex justify-content-between small"><span>Usa de tus horas incluidas</span><span class="text-success"><?=e(CoworkService::fmtHours($q['credit_hours']))?></span></div>
  <?php if ((float) $q['billable_hours'] > 0):?><div class="d-flex justify-content-between small"><span>Horas adicionales</span><span><?=e(CoworkService::fmtHours($q['billable_hours']))?> × <?=e(CoworkService::fmtMoney($q['unit_price'], $q['currency']))?></span></div><?php endif;?>
  <div class="d-flex justify-content-between fs-5 mt-2"><span>Total a facturar</span><strong><?=e(CoworkService::fmtMoney($q['amount'], $q['currency']))?></strong></div>
  <form method="post" action="<?=url('mi-espacio-reservar-confirmar')?>" class="mt-3"><?=csrf_field()?>
    <?php foreach (['client_id', 'area_id', 'date', 'start_time', 'end_time', 'notes'] as $k):?><input type="hidden" name="<?=e($k)?>" value="<?=e((string) ($in[$k] ?? ''))?>"><?php endforeach;?>
    <input type="hidden" name="use_credits" value="<?=!empty($in['use_credits']) ? '1' : '0'?>">
    <div class="d-flex gap-2"><a class="btn btn-outline-secondary flex-fill" href="<?=url('mi-espacio-reservar', ['date' => $date])?>">Cambiar</a><button class="btn cw-btn flex-fill"><i class="bi bi-check-lg"></i> Confirmar</button></div>
  </form>
</div>
<?php endif;?>

<?php if (!$bookable):?>
  <div class="cw-card text-secondary">Tu cuenta no tiene permiso para reservar salas. Pídeselo al titular de tu empresa.</div>
<?php else:?>
<div class="cw-card">
  <h2>Huecos libres · <?=e(ucfirst(CoworkService::fmtDay($date)))?></h2>
  <?php if (!$slots):?><p class="text-secondary mb-0">No hay salas libres con esa duración. Prueba otra fecha u horario.</p><?php endif;?>
  <?php foreach (array_slice($slots, 0, 30) as $i => $s): $startT = $ts($s['start']); $endT = date('H:i', strtotime($s['start']) + $minutes * 60);?>
    <div class="cw-slot">
      <div><strong><?=e($s['area_name'])?></strong><div class="small text-secondary">Libre <?=e($startT)?>–<?=e($ts($s['end']))?><?= $s['capacity'] ? ' · '.e($s['capacity']).' pers.' : '' ?></div></div>
      <button class="btn btn-sm cw-btn" type="button" data-bs-toggle="collapse" data-bs-target="#slot<?=$i?>"><?=e($startT)?></button>
    </div>
    <div class="collapse" id="slot<?=$i?>"><form method="post" action="<?=url('mi-espacio-reservar-calcular')?>" class="cw-card row g-2 mx-0"><?=csrf_field()?>
      <input type="hidden" name="area_id" value="<?=e($s['area_id'])?>"><input type="hidden" name="date" value="<?=e($date)?>">
      <?php if (count($bookable) > 1):?><div class="col-12"><select class="form-select" name="client_id"><?php foreach ($bookable as $m):?><option value="<?=e($m['client_id'])?>"><?=e($m['client_name'])?></option><?php endforeach;?></select></div><?php else:?><input type="hidden" name="client_id" value="<?=e($bookable[0]['client_id'])?>"><?php endif;?>
      <div class="col-6"><label class="form-label small">Desde</label><input class="form-control" type="time" step="900" name="start_time" value="<?=e($startT)?>" required></div>
      <div class="col-6"><label class="form-label small">Hasta</label><input class="form-control" type="time" step="900" name="end_time" value="<?=e($endT)?>" required></div>
      <div class="col-12"><div class="form-check"><input type="hidden" name="use_credits" value="0"><input class="form-check-input" type="checkbox" name="use_credits" value="1" id="uc<?=$i?>" checked><label class="form-check-label small" for="uc<?=$i?>">Usar mis horas de sala incluidas</label></div></div>
      <div class="col-12"><input class="form-control" name="notes" placeholder="Motivo (opcional)"></div>
      <div class="col-12 d-grid"><button class="btn cw-btn">Calcular</button></div>
    </form></div>
  <?php endforeach;?>
</div>
<?php endif;?>

<div class="cw-card">
  <h2>Ocupación del día</h2>
  <?php foreach ($availability as $row): $open = strtotime($row['open']); $close = strtotime($row['close']); $range = max(1, $close - $open);?>
    <div class="mb-2"><div class="d-flex justify-content-between small"><strong><?=e($row['area']['name'])?></strong><span class="text-secondary"><?=e($ts($row['open']))?>–<?=e($ts($row['close']))?></span></div>
      <div class="cw-timeline"><?php foreach ($row['busy'] as $b): $s = max(0, strtotime($b['start']) - $open); $w = max(0, strtotime($b['end']) - strtotime($b['start']));?><span class="<?=(int) ($b['person_id'] ?? 0) === (int) $personId ? 'mine' : ''?>" style="left:<?=round($s / $range * 100, 2)?>%;width:<?=round($w / $range * 100, 2)?>%"></span><?php endforeach;?></div></div>
  <?php endforeach;?>
  <div class="small text-secondary mt-2"><span class="badge" style="background:#c9d3d3">&nbsp;</span> Ocupado <span class="badge ms-2" style="background:var(--cw)">&nbsp;</span> Tus reservas</div>
</div>
