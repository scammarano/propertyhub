<?php require __DIR__.'/_ui.php';
$canManage = can('cowork.manage');
$input = (array) ($quote['input'] ?? []);
$q = $quote['result'] ?? null;
$val = static fn(string $k, string $d = '') => e((string) ($input[$k] ?? $d));
$kind = (string) ($input['booking_kind'] ?? 'room');
$prev = date('Y-m-d', strtotime($day.($span === 'week' ? ' -7 days' : ' -1 day')));
$next = date('Y-m-d', strtotime($day.($span === 'week' ? ' +7 days' : ' +1 day')));
$byDate = [];
foreach ($bookings as $b) $byDate[substr((string) $b['starts_at'], 0, 10)][] = $b;
ksort($byDate);
?>
<div class="row g-3">
  <div class="col-xl-8">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
      <div class="btn-group">
        <a class="btn btn-outline-secondary" href="<?=url('cowork-bookings', ['date' => $prev, 'span' => $span])?>"><i class="bi bi-chevron-left"></i></a>
        <a class="btn btn-outline-secondary" href="<?=url('cowork-bookings', ['span' => $span])?>">Hoy</a>
        <a class="btn btn-outline-secondary" href="<?=url('cowork-bookings', ['date' => $next, 'span' => $span])?>"><i class="bi bi-chevron-right"></i></a>
      </div>
      <strong><?= $span === 'week' ? e(date('d/m', strtotime($day)).' – '.date('d/m/Y', strtotime($day.' +6 days'))) : e(ucfirst(CoworkService::fmtDay($day))) ?></strong>
      <form method="get" class="d-flex gap-2"><input type="hidden" name="route" value="cowork-bookings"><input class="form-control form-control-sm" type="date" name="date" value="<?=e($day)?>"><select class="form-select form-select-sm" name="span"><option value="day">Día</option><option value="week" <?=$span==='week'?'selected':''?>>Semana</option></select><button class="btn btn-sm btn-outline-primary">Ir</button></form>
    </div>

    <?php if ($span === 'day' && $spaces['rooms']):?>
    <div class="card mb-3"><div class="card-header"><strong><i class="bi bi-easel me-2"></i>Ocupación de salas</strong></div><div class="card-body">
      <?php foreach ($spaces['rooms'] as $room):
        $open = $room['opening_time'] ? (int) substr((string) $room['opening_time'], 0, 2) : 7;
        $close = $room['closing_time'] ? (int) ceil(((int) substr((string) $room['closing_time'], 0, 2) * 60 + (int) substr((string) $room['closing_time'], 3, 2)) / 60) : 21;
        $range = max(1, ($close - $open) * 60);?>
        <div class="d-flex align-items-center gap-2 mb-2"><div style="width:160px" class="small text-truncate fw-semibold"><?=e($room['name'])?></div>
          <div class="flex-grow-1 position-relative bg-body-secondary rounded" style="height:28px">
            <?php foreach ($bookings as $b): if ((int) $b['area_id'] !== (int) $room['id']) continue;
              $s = max(0, (int) ((strtotime((string) $b['starts_at']) - strtotime($day.' '.sprintf('%02d:00', $open))) / 60));
              $en = min($range, (int) ((strtotime((string) $b['ends_at']) - strtotime($day.' '.sprintf('%02d:00', $open))) / 60));
              if ($en <= 0 || $s >= $range) continue;?>
              <div class="position-absolute top-0 h-100 rounded text-white small px-1 text-truncate <?=$b['status']==='cancelled'?'bg-secondary':'bg-primary'?>" style="left:<?=round($s / $range * 100, 2)?>%;width:<?=round(($en - $s) / $range * 100, 2)?>%" title="<?=e($b['client_name'].' · '.date('H:i', strtotime((string)$b['starts_at'])).'–'.date('H:i', strtotime((string)$b['ends_at'])))?>"><?=e(date('H:i', strtotime((string)$b['starts_at'])).' '.$b['client_name'])?></div>
            <?php endforeach;?>
          </div><small class="text-body-secondary" style="width:80px"><?=sprintf('%02d–%02d h', $open, $close)?></small></div>
      <?php endforeach;?>
    </div></div>
    <?php endif;?>

    <div class="card"><div class="card-body p-0"><div class="table-responsive"><table class="table table-sm align-middle mb-0">
      <thead><tr><th>Horario</th><th>Espacio</th><th>Cliente</th><th class="text-end">Horas</th><th class="text-end">Cobro</th><th>Estado</th><th></th></tr></thead><tbody>
      <?php foreach ($byDate as $date => $rows):?>
        <?php if ($span === 'week'):?><tr class="table-light"><td colspan="7" class="fw-semibold"><?=e(ucfirst(CoworkService::fmtDay($date)))?></td></tr><?php endif;?>
        <?php foreach ($rows as $b):?>
        <tr class="<?=$b['status']==='cancelled'?'text-body-secondary text-decoration-line-through':''?>">
          <td><?=e(date('H:i', strtotime((string)$b['starts_at'])))?>–<?=e(date(substr((string)$b['starts_at'],0,10)===substr((string)$b['ends_at'],0,10)?'H:i':'d/m H:i', strtotime((string)$b['ends_at'])))?><small class="d-block text-body-secondary"><?=e($b['booking_code'])?></small></td>
          <td><i class="bi <?=$b['booking_kind']==='office'?'bi-door-closed':'bi-easel'?> me-1"></i><?=e($b['area_name'])?></td>
          <td><a href="<?=url('cowork-client', ['id' => $b['client_id']])?>"><?=e($b['client_name'])?></a><small class="d-block text-body-secondary"><?=e($b['person_name'] ?? '')?></small></td>
          <td class="text-end"><?=cw_hours($b['hours'])?><?php if ((float)$b['credit_hours']>0):?><small class="d-block text-info"><?=cw_hours($b['credit_hours'])?> incluidas</small><?php endif;?></td>
          <td class="text-end"><?=cw_money($b['amount'], (string)$b['currency'])?><?php if ($b['invoice_number']):?><small class="d-block text-body-secondary"><?=e($b['invoice_number'])?></small><?php endif;?></td>
          <td><?=cw_badge((string)$b['status'], CoworkService::BOOKING_STATUS)?><?php $as = (string)($b['access_status'] ?? 'none'); if ($as === 'synced'):?> <a href="<?=url('cowork-booking-qr', ['id' => $b['id']])?>" target="_blank" title="Ver QR"><i class="bi bi-qr-code text-success"></i></a><?php elseif ($as === 'pending'):?> <i class="bi bi-hourglass-split text-info" title="QR en preparación"></i><?php elseif (in_array($as, ['error','warning'], true)):?> <i class="bi bi-exclamation-triangle text-warning" title="<?=e($b['access_error'] ?? 'QR no disponible')?>"></i><?php endif;?><?php if (($b['source'] ?? '') === 'portal'):?> <span class="badge text-bg-light border" title="Reservada desde Mi Espacio"><i class="bi bi-phone"></i></span><?php endif;?></td>
          <td class="text-end text-nowrap"><?php if ($canManage && $b['status'] !== 'cancelled'):?>
            <?php if (in_array($as, ['error','warning','none'], true) && $b['status']==='confirmed' && strtotime((string)$b['ends_at']) > time()) echo cw_post_button('cowork-booking-qr-retry', ['booking_id' => $b['id']], '<i class="bi bi-qr-code"></i>', 'btn btn-sm btn-outline-primary');?>
            <?php if ($b['status']==='confirmed') echo cw_post_button('cowork-booking-status', ['booking_id' => $b['id'], 'status' => 'completed'], '<i class="bi bi-check2"></i>', 'btn btn-sm btn-outline-success').' '.cw_post_button('cowork-booking-status', ['booking_id' => $b['id'], 'status' => 'no_show'], '<i class="bi bi-person-x"></i>', 'btn btn-sm btn-outline-warning');?>
            <?php if (!$b['invoice_number']) echo cw_post_button('cowork-booking-cancel', ['booking_id' => $b['id']], '<i class="bi bi-x-lg"></i>', 'btn btn-sm btn-outline-danger', '¿Cancelar la reserva '.$b['booking_code'].'? Se devolverán las horas de sala usadas.');?>
          <?php endif;?></td>
        </tr>
        <?php endforeach;?>
      <?php endforeach;?>
      <?php if (!$bookings):?><tr><td colspan="7" class="text-center text-body-secondary py-4">Sin reservas en este período.</td></tr><?php endif;?>
      </tbody></table></div></div>
      <div class="card-footer small"><a href="<?=url('cowork-bookings', ['date' => $day, 'span' => $span, 'cancelled' => query_int('cancelled') === 1 ? 0 : 1])?>"><?= query_int('cancelled') === 1 ? 'Ocultar canceladas' : 'Mostrar canceladas' ?></a></div>
    </div>
  </div>

  <div class="col-xl-4">
    <?php if (is_array($q)):?>
    <div class="card border-primary mb-3"><div class="card-header bg-primary-subtle"><strong><i class="bi bi-calculator me-2"></i>Cálculo de la reserva</strong></div><div class="card-body">
      <dl class="row mb-2 small">
        <dt class="col-6">Espacio</dt><dd class="col-6"><?=e($q['area_name'])?></dd>
        <dt class="col-6">Horario</dt><dd class="col-6"><?=cw_dt($q['starts_at'])?> – <?=cw_dt($q['ends_at'], substr($q['starts_at'],0,10)===substr($q['ends_at'],0,10)?'H:i':'d/m H:i')?></dd>
        <dt class="col-6">Duración</dt><dd class="col-6"><?=cw_hours($q['hours'])?></dd>
        <?php if ($q['kind'] === 'room'):?>
          <dt class="col-6">Horas de sala disponibles</dt><dd class="col-6"><?=cw_hours($q['balance_before'])?></dd>
          <dt class="col-6">Se usan</dt><dd class="col-6 text-info"><?=cw_hours($q['credit_hours'])?></dd>
          <dt class="col-6">A cobrar</dt><dd class="col-6"><?=cw_hours($q['billable_hours'])?> × <?=cw_money($q['unit_price'], $q['currency'])?></dd>
        <?php else:?>
          <dt class="col-6">Cobro</dt><dd class="col-6"><?=e(rtrim(rtrim(number_format((float)$q['units'], 2, ',', ''), '0'), ','))?> × <?=cw_money($q['unit_price'], $q['currency'])?></dd>
          <dt class="col-6">Horas de sala que gana</dt><dd class="col-6 text-success">+<?=cw_hours($q['earned_hours'])?></dd>
        <?php endif;?>
      </dl>
      <div class="fs-5 fw-semibold mb-3">Total: <?=cw_money($q['amount'], $q['currency'])?></div>
      <?php if ($canManage):?><form method="post" action="<?=url('cowork-booking-create')?>"><?=csrf_field()?>
        <?php foreach (['booking_kind','client_id','area_id','contract_id','person_id','date','end_date','start_time','end_time','notes'] as $k):?><input type="hidden" name="<?=e($k)?>" value="<?=$val($k)?>"><?php endforeach;?>
        <input type="hidden" name="use_credits" value="<?=!empty($input['use_credits'])?'1':'0'?>">
        <button class="btn btn-primary w-100"><i class="bi bi-check-lg me-1"></i>Confirmar reserva</button>
      </form><?php endif;?>
    </div></div>
    <?php endif;?>

    <div class="card"><div class="card-header"><strong><i class="bi bi-calendar-plus me-2"></i>Nueva reserva</strong></div><div class="card-body">
      <?php if (!$clientOptions):?><div class="alert alert-warning mb-0">Primero cree un cliente.</div><?php else:?>
      <form method="post" action="<?=url('cowork-booking-quote')?>" class="row g-2" id="booking-form"><?=csrf_field()?>
        <div class="col-12"><div class="btn-group w-100" role="group">
          <input type="radio" class="btn-check" name="booking_kind" value="room" id="k-room" <?=$kind==='room'?'checked':''?>><label class="btn btn-outline-primary" for="k-room"><i class="bi bi-easel me-1"></i>Sala</label>
          <input type="radio" class="btn-check" name="booking_kind" value="office" id="k-office" <?=$kind==='office'?'checked':''?>><label class="btn btn-outline-primary" for="k-office"><i class="bi bi-door-closed me-1"></i>Oficina por hora/día</label>
        </div></div>
        <div class="col-12"><label class="form-label">Cliente</label><select class="form-select" name="client_id" id="b-client" required><?php foreach ($clientOptions as $c): if ($c['status']!=='active') continue;?><option value="<?=e($c['id'])?>" <?=(string)($input['client_id'] ?? '')===(string)$c['id']?'selected':''?>><?=e($c['display_name'])?></option><?php endforeach;?></select></div>
        <div class="col-12"><label class="form-label">Quién usa el espacio</label><select class="form-select" name="person_id" id="b-person"><option value="">— Sin especificar —</option><?php foreach ($memberOptions as $m):?><option value="<?=e($m['person_id'])?>" data-client="<?=e($m['client_id'])?>" <?=(string)($input['person_id'] ?? '')===(string)$m['person_id']?'selected':''?>><?=e($m['display_name'])?></option><?php endforeach;?></select></div>
        <div class="col-12"><label class="form-label">Espacio</label><select class="form-select" name="area_id" id="b-area" required>
          <optgroup label="Salas" data-kind="room"><?php foreach ($spaces['rooms'] as $r):?><option value="<?=e($r['id'])?>" data-kind="room" <?=(string)($input['area_id'] ?? '')===(string)$r['id']?'selected':''?>><?=e($r['name'])?><?= $r['capacity'] ? ' · '.e($r['capacity']).' pers.' : '' ?></option><?php endforeach;?></optgroup>
          <optgroup label="Oficinas" data-kind="office"><?php foreach ($spaces['offices'] as $o):?><option value="<?=e($o['id'])?>" data-kind="office" <?=(string)($input['area_id'] ?? '')===(string)$o['id']?'selected':''?> <?=$o['occupied_contract_id']?'disabled':''?>><?=e($o['name'])?><?=$o['occupied_contract_id']?' · alquilada':''?></option><?php endforeach;?></optgroup>
        </select></div>
        <div class="col-12 b-office"><label class="form-label">Contrato por hora/día</label><select class="form-select" name="contract_id" id="b-contract"><option value="">— Elija —</option><?php foreach ($contracts as $k):?><option value="<?=e($k['id'])?>" data-client="<?=e($k['client_id'])?>" <?=(string)($input['contract_id'] ?? '')===(string)$k['id']?'selected':''?>><?=e($k['contract_number'])?> · <?=e(CoworkService::RENTAL_MODES[$k['rental_mode']])?> · <?=e(CoworkService::fmtMoney($k['price'], (string)$k['currency']))?></option><?php endforeach;?></select></div>
        <div class="col-6"><label class="form-label">Fecha</label><input class="form-control" type="date" name="date" value="<?=$val('date', $day)?>" required></div>
        <div class="col-6 b-office"><label class="form-label">Hasta el</label><input class="form-control" type="date" name="end_date" value="<?=$val('end_date')?>"></div>
        <div class="col-6"><label class="form-label">Desde</label><input class="form-control" type="time" name="start_time" value="<?=$val('start_time', '09:00')?>" required></div>
        <div class="col-6"><label class="form-label">Hasta</label><input class="form-control" type="time" name="end_time" value="<?=$val('end_time', '10:00')?>" required></div>
        <div class="col-12 b-room"><div class="form-check"><input type="hidden" name="use_credits" value="0"><input class="form-check-input" type="checkbox" name="use_credits" value="1" id="b-credits" <?=($input === [] || !empty($input['use_credits']))?'checked':''?>><label class="form-check-label" for="b-credits">Usar horas de sala del cliente</label></div></div>
        <div class="col-12"><input class="form-control" name="notes" placeholder="Notas (opcional)" value="<?=$val('notes')?>"></div>
        <div class="col-12 d-grid"><button class="btn btn-outline-primary"><i class="bi bi-calculator me-1"></i>Calcular</button></div>
      </form>
      <?php endif;?>
    </div></div>
  </div>
</div>
<script>
(function(){
  var f=document.getElementById('booking-form');if(!f)return;
  var client=document.getElementById('b-client'),area=document.getElementById('b-area');
  function kind(){return (f.querySelector('input[name=booking_kind]:checked')||{}).value||'room';}
  function sync(){
    var k=kind(),c=client.value;
    f.querySelectorAll('.b-office').forEach(function(e){e.style.display=k==='office'?'':'none';});
    f.querySelectorAll('.b-room').forEach(function(e){e.style.display=k==='room'?'':'none';});
    area.querySelectorAll('optgroup').forEach(function(g){g.hidden=g.dataset.kind!==k;});
    var sel=area.options[area.selectedIndex];if(!sel||sel.dataset.kind!==k){var first=area.querySelector('option[data-kind="'+k+'"]:not([disabled])');if(first)area.value=first.value;}
    ['b-person','b-contract'].forEach(function(id){var s=document.getElementById(id);s.querySelectorAll('option[data-client]').forEach(function(o){o.hidden=o.dataset.client!==c;});var cur=s.options[s.selectedIndex];if(cur&&cur.dataset.client&&cur.dataset.client!==c)s.value='';});
  }
  f.addEventListener('change',sync);sync();
})();
</script>
