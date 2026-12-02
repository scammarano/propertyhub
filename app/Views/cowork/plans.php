<?php require __DIR__.'/_ui.php';
$p = $editPlan ?? null;
$currency = (string) ($settings['currency'] ?? 'USD');
$days = explode(',', (string) ($p['access_days'] ?? '1,2,3,4,5'));
$canManage = can('cowork.manage');
?>
<div class="alert alert-light border d-flex gap-3"><i class="bi bi-info-circle fs-5 text-primary"></i><div>
  Una tarifa es la plantilla de un contrato. <strong>Mensual</strong>: precio fijo al mes e <em>horas de sala incluidas</em> que se acreditan cada mes y vencen a fin de mes.
  <strong>Por día / por hora</strong>: se cobra lo reservado y cada hora de oficina alquilada <em>gana</em> horas de sala según la proporción (0,25 = 15 min de sala por hora de oficina).
</div></div>

<div class="row g-3">
  <div class="col-xl-8"><div class="card"><div class="card-body p-0"><div class="table-responsive"><table class="table table-hover align-middle mb-0">
    <thead><tr><th>Tarifa</th><th>Espacio</th><th>Modo</th><th class="text-end">Precio</th><th>Horas de sala</th><th>Acceso</th><th class="text-center">Contratos</th><th></th></tr></thead><tbody>
    <?php foreach ($plans as $row):?>
      <tr class="<?=$row['status']!=='active'?'text-body-secondary':''?>">
        <td><strong><?=e($row['name'])?></strong><small class="d-block"><code><?=e($row['code'])?></code><?=$row['status']!=='active'?' · inactiva':''?></small></td>
        <td><?=e(CoworkService::SPACE_KINDS[$row['space_kind']])?></td>
        <td><?=e(CoworkService::RENTAL_MODES[$row['rental_mode']])?></td>
        <td class="text-end"><?=cw_money($row['price'], (string)$row['currency'])?></td>
        <td><small><?= $row['rental_mode']==='monthly' ? cw_hours($row['included_room_hours']).' al mes' : e(rtrim(rtrim(number_format((float)$row['room_hours_ratio'], 3, ',', ''), '0'), ',')).' h por hora · '.e($row['room_credit_days']).' días' ?></small></td>
        <td><small><?= $row['access_start'] ? e(substr((string)$row['access_start'], 0, 5).'–'.substr((string)$row['access_end'], 0, 5)) : '24 h' ?><br><?=e(cw_days_label((string)$row['access_days']))?></small></td>
        <td class="text-center"><?=e($row['active_contracts'])?></td>
        <td class="text-end"><?php if ($canManage):?><a class="btn btn-sm btn-outline-secondary" href="<?=url('cowork-plans', ['edit' => $row['id']])?>"><i class="bi bi-pencil"></i></a><?php endif;?></td>
      </tr>
    <?php endforeach;?>
    <?php if (!$plans):?><tr><td colspan="8" class="text-center text-body-secondary py-4">Aún no hay tarifas. Cree la primera a la derecha.</td></tr><?php endif;?>
    </tbody></table></div></div></div></div>

  <?php if ($canManage):?>
  <div class="col-xl-4"><div class="card"><div class="card-header"><strong><?= $p ? 'Editar '.e($p['name']) : 'Nueva tarifa' ?></strong></div><div class="card-body">
    <form method="post" action="<?=url('cowork-plan-save')?>" class="row g-2"><?=csrf_field()?><input type="hidden" name="id" value="<?=e($p['id'] ?? 0)?>">
      <?php if (!$p):?><div class="col-5"><label class="form-label">Código</label><input class="form-control text-uppercase" name="code" placeholder="Automático"></div><?php endif;?>
      <div class="<?=$p?'col-12':'col-7'?>"><label class="form-label">Nombre</label><input class="form-control" name="name" value="<?=e($p['name'] ?? '')?>" placeholder="Oficina 4 personas mensual" required></div>
      <div class="col-6"><label class="form-label">Espacio</label><select class="form-select" name="space_kind"><?php foreach (CoworkService::SPACE_KINDS as $k => $v):?><option value="<?=e($k)?>" <?=($p['space_kind'] ?? '')===$k?'selected':''?>><?=e($v)?></option><?php endforeach;?></select></div>
      <div class="col-6"><label class="form-label">Modo</label><select class="form-select" name="rental_mode" id="plan-mode"><?php foreach (CoworkService::RENTAL_MODES as $k => $v):?><option value="<?=e($k)?>" <?=($p['rental_mode'] ?? 'monthly')===$k?'selected':''?>><?=e($v)?></option><?php endforeach;?></select></div>
      <div class="col-7"><label class="form-label">Precio</label><input class="form-control" name="price" inputmode="decimal" value="<?=e($p['price'] ?? '')?>" required></div>
      <div class="col-5"><label class="form-label">Moneda</label><input class="form-control text-uppercase" name="currency" maxlength="3" value="<?=e($p['currency'] ?? $currency)?>"></div>
      <div class="col-12 plan-monthly"><label class="form-label">Horas de sala incluidas al mes</label><input class="form-control" name="included_room_hours" inputmode="decimal" value="<?=e($p['included_room_hours'] ?? '0')?>"></div>
      <div class="col-6 plan-usage"><label class="form-label">Horas de sala por hora de oficina</label><input class="form-control" name="room_hours_ratio" inputmode="decimal" value="<?=e($p['room_hours_ratio'] ?? '0')?>"></div>
      <div class="col-6 plan-usage"><label class="form-label">Vencen a los (días)</label><input class="form-control" type="number" min="1" max="365" name="room_credit_days" value="<?=e($p['room_credit_days'] ?? 30)?>"></div>
      <div class="col-6"><label class="form-label">Acceso desde</label><input class="form-control" type="time" name="access_start" value="<?=e(substr((string)($p['access_start'] ?? ''), 0, 5))?>"></div>
      <div class="col-6"><label class="form-label">hasta</label><input class="form-control" type="time" name="access_end" value="<?=e(substr((string)($p['access_end'] ?? ''), 0, 5))?>"></div>
      <div class="col-12"><label class="form-label d-block">Días de acceso</label><?php foreach ([1=>'Lu',2=>'Ma',3=>'Mi',4=>'Ju',5=>'Vi',6=>'Sá',7=>'Do'] as $d => $l):?><div class="form-check form-check-inline"><input class="form-check-input" type="checkbox" name="access_days[]" value="<?=$d?>" id="d<?=$d?>" <?=in_array((string)$d, $days, true)?'checked':''?>><label class="form-check-label" for="d<?=$d?>"><?=$l?></label></div><?php endforeach;?></div>
      <div class="col-12"><label class="form-label">Descripción</label><textarea class="form-control" name="description" rows="2"><?=e($p['description'] ?? '')?></textarea></div>
      <?php if ($p):?><div class="col-12"><select class="form-select" name="status"><option value="active" <?=$p['status']==='active'?'selected':''?>>Activa</option><option value="inactive" <?=$p['status']!=='active'?'selected':''?>>Inactiva (no se ofrece en contratos nuevos)</option></select></div><?php endif;?>
      <div class="col-12 d-flex justify-content-between"><?php if ($p):?><a class="btn btn-link" href="<?=url('cowork-plans')?>">Cancelar</a><?php else:?><span></span><?php endif;?><button class="btn btn-primary"><?= $p ? 'Guardar tarifa' : 'Crear tarifa' ?></button></div>
    </form>
  </div></div></div>
  <?php endif;?>
</div>
<script>
(function(){var m=document.getElementById('plan-mode');if(!m)return;function t(){var monthly=m.value==='monthly';document.querySelectorAll('.plan-monthly').forEach(function(e){e.style.display=monthly?'':'none';});document.querySelectorAll('.plan-usage').forEach(function(e){e.style.display=monthly?'none':'';});}m.addEventListener('change',t);t();})();
</script>
