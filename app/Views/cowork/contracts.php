<?php require __DIR__.'/_ui.php';
$currency = (string) ($settings['currency'] ?? 'USD');
$canManage = can('cowork.manage');
$selectedClient = query_int('client_id');
$transitions = ['draft' => ['active' => 'Activar', 'cancelled' => 'Cancelar'], 'active' => ['suspended' => 'Suspender', 'ended' => 'Finalizar'], 'suspended' => ['active' => 'Reactivar', 'ended' => 'Finalizar'], 'ended' => [], 'cancelled' => []];
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <form class="d-flex flex-wrap gap-2" method="get"><input type="hidden" name="route" value="cowork-contracts">
    <select class="form-select form-select-sm" style="max-width:200px" name="client_id"><option value="">Todos los clientes</option><?php foreach ($clientOptions as $c):?><option value="<?=e($c['id'])?>" <?=$selectedClient===(int)$c['id']?'selected':''?>><?=e($c['display_name'])?></option><?php endforeach;?></select>
    <select class="form-select form-select-sm" style="max-width:150px" name="mode"><option value="">Todos los modos</option><?php foreach (CoworkService::RENTAL_MODES as $k => $v):?><option value="<?=e($k)?>" <?=query_string('mode')===$k?'selected':''?>><?=e($v)?></option><?php endforeach;?></select>
    <select class="form-select form-select-sm" style="max-width:150px" name="status"><option value="">Todos los estados</option><?php foreach (CoworkService::CONTRACT_STATUS as $k => $v):?><option value="<?=e($k)?>" <?=query_string('status')===$k?'selected':''?>><?=e($v)?></option><?php endforeach;?></select>
    <button class="btn btn-sm btn-outline-primary"><i class="bi bi-search"></i> Filtrar</button>
  </form>
  <?php if ($canManage):?><button class="btn btn-primary" data-bs-toggle="collapse" data-bs-target="#new-contract"><i class="bi bi-plus-lg me-1"></i>Nuevo contrato</button><?php endif;?>
</div>

<?php if ($canManage):?>
<div class="collapse mb-3 <?=$selectedClient>0?'show':''?>" id="new-contract"><div class="card"><div class="card-header"><strong>Nuevo contrato</strong><small class="d-block text-body-secondary">Elija una tarifa para precargar precio, horas de sala y horario; puede ajustar cualquier valor para este cliente.</small></div><div class="card-body">
  <?php if (!$clientOptions):?><div class="alert alert-warning mb-0">Primero cree un cliente en <a href="<?=url('cowork-clients')?>">Clientes</a>.</div><?php else:?>
  <form method="post" action="<?=url('cowork-contract-create')?>" class="row g-2"><?=csrf_field()?>
    <div class="col-md-4"><label class="form-label">Cliente</label><select class="form-select" name="client_id" required><?php foreach ($clientOptions as $c):?><option value="<?=e($c['id'])?>" <?=$selectedClient===(int)$c['id']?'selected':''?>><?=e($c['display_name'])?> · <?=e($c['client_code'])?></option><?php endforeach;?></select></div>
    <div class="col-md-4"><label class="form-label">Tarifa</label><select class="form-select" name="plan_id" id="contract-plan"><option value="">— Sin tarifa (valores manuales) —</option><?php foreach ($plans as $p):?><option value="<?=e($p['id'])?>" data-plan='<?=e(json_encode(['rental_mode'=>$p['rental_mode'],'space_kind'=>$p['space_kind'],'price'=>$p['price'],'currency'=>$p['currency'],'included_room_hours'=>$p['included_room_hours'],'room_hours_ratio'=>$p['room_hours_ratio']]))?>'><?=e($p['name'])?> · <?=e(CoworkService::fmtMoney($p['price'], (string)$p['currency']))?> <?=e(mb_strtolower(CoworkService::RENTAL_MODES[$p['rental_mode']]))?></option><?php endforeach;?></select></div>
    <div class="col-md-4"><label class="form-label">Oficina</label><select class="form-select" name="area_id"><option value="">— Sin oficina asignada (puesto flexible / virtual) —</option><?php foreach ($spaces['offices'] as $o):?><option value="<?=e($o['id'])?>"><?=e($o['name'])?><?= $o['capacity'] ? ' · '.e($o['capacity']).' pers.' : '' ?><?= $o['occupied_contract_id'] ? ' · ocupada' : '' ?></option><?php endforeach;?></select></div>
    <div class="col-md-3"><label class="form-label">Modo</label><select class="form-select" name="rental_mode" id="contract-mode"><?php foreach (CoworkService::RENTAL_MODES as $k => $v):?><option value="<?=e($k)?>"><?=e($v)?></option><?php endforeach;?></select></div>
    <div class="col-md-3"><label class="form-label">Tipo de espacio</label><select class="form-select" name="space_kind" id="contract-kind"><?php foreach (CoworkService::SPACE_KINDS as $k => $v):?><option value="<?=e($k)?>"><?=e($v)?></option><?php endforeach;?></select></div>
    <div class="col-md-3"><label class="form-label">Inicio</label><input class="form-control" type="date" name="starts_on" value="<?=e(date('Y-m-d'))?>" required></div>
    <div class="col-md-3"><label class="form-label">Fin <small class="text-body-secondary">(opcional)</small></label><input class="form-control" type="date" name="ends_on"></div>
    <div class="col-md-3"><label class="form-label">Precio <small class="text-body-secondary" id="price-hint">al mes</small></label><input class="form-control" name="price" id="contract-price" inputmode="decimal" placeholder="De la tarifa"></div>
    <div class="col-md-2"><label class="form-label">Moneda</label><input class="form-control text-uppercase" name="currency" id="contract-currency" maxlength="3" value="<?=e($currency)?>"></div>
    <div class="col-md-2"><label class="form-label">Depósito</label><input class="form-control" name="deposit" inputmode="decimal" value="0"></div>
    <div class="col-md-2 c-monthly"><label class="form-label">Horas de sala/mes</label><input class="form-control" name="included_room_hours" id="contract-included" inputmode="decimal" placeholder="De la tarifa"></div>
    <div class="col-md-2 c-usage"><label class="form-label">Horas sala por hora</label><input class="form-control" name="room_hours_ratio" id="contract-ratio" inputmode="decimal" placeholder="De la tarifa"></div>
    <div class="col-md-3"><label class="form-label">Estado inicial</label><select class="form-select" name="status"><option value="active">Activo</option><option value="draft">Borrador</option></select></div>
    <div class="col-12"><label class="form-label">Notas</label><input class="form-control" name="notes"></div>
    <div class="col-12 d-flex justify-content-end"><button class="btn btn-primary"><i class="bi bi-check-lg me-1"></i>Crear contrato</button></div>
  </form>
  <?php endif;?>
</div></div></div>
<?php endif;?>

<div class="card"><div class="card-body p-0"><div class="table-responsive"><table class="table table-hover align-middle mb-0">
  <thead><tr><th>Contrato</th><th>Cliente</th><th>Espacio</th><th>Modo</th><th class="text-end">Precio</th><th>Horas de sala</th><th>Vigencia</th><th>Facturado hasta</th><th>Estado</th><th></th></tr></thead><tbody>
  <?php foreach ($contracts as $k):?>
    <tr>
      <td><code><?=e($k['contract_number'])?></code><small class="d-block text-body-secondary"><?=e($k['plan_name'] ?? 'Sin tarifa')?></small></td>
      <td><a href="<?=url('cowork-client', ['id' => $k['client_id']])?>"><?=e($k['client_name'])?></a></td>
      <td><?=e(CoworkService::SPACE_KINDS[$k['space_kind']])?><small class="d-block"><?=e($k['area_name'] ?? '')?></small></td>
      <td><?=e(CoworkService::RENTAL_MODES[$k['rental_mode']])?></td>
      <td class="text-end"><?=cw_money($k['price'], (string)$k['currency'])?></td>
      <td><small><?= $k['rental_mode']==='monthly' ? cw_hours($k['included_room_hours']).'/mes' : e(rtrim(rtrim(number_format((float)$k['room_hours_ratio'], 3, ',', ''), '0'), ',')).' h por hora' ?></small></td>
      <td><small><?=cw_dt($k['starts_on'], 'd/m/Y')?> → <?= $k['ends_on'] ? cw_dt($k['ends_on'], 'd/m/Y') : 'indef.' ?></small></td>
      <td><small><?= $k['rental_mode']==='monthly' ? ($k['billed_through'] ? cw_dt($k['billed_through'], 'd/m/Y') : 'Pendiente') : 'Por reserva' ?></small></td>
      <td><?=cw_badge((string)$k['status'], CoworkService::CONTRACT_STATUS)?></td>
      <td class="text-end text-nowrap"><?php if ($canManage) foreach ($transitions[$k['status']] ?? [] as $to => $label) echo cw_post_button('cowork-contract-status', ['contract_id' => $k['id'], 'status' => $to], e($label), 'btn btn-sm btn-outline-'.($to==='active'?'success':'secondary').' ms-1', in_array($to, ['ended','cancelled'], true) ? '¿'.$label.' el contrato '.$k['contract_number'].'?' : '');?></td>
    </tr>
  <?php endforeach;?>
  <?php if (!$contracts):?><tr><td colspan="10" class="text-center text-body-secondary py-4">No hay contratos.</td></tr><?php endif;?>
  </tbody></table></div></div></div>
<script>
(function(){
  var plan=document.getElementById('contract-plan'),mode=document.getElementById('contract-mode');if(!plan||!mode)return;
  function toggle(){var monthly=mode.value==='monthly';document.querySelectorAll('.c-monthly').forEach(function(e){e.style.display=monthly?'':'none';});document.querySelectorAll('.c-usage').forEach(function(e){e.style.display=monthly?'none':'';});document.getElementById('price-hint').textContent={monthly:'al mes',daily:'por día',hourly:'por hora'}[mode.value];}
  plan.addEventListener('change',function(){var o=plan.options[plan.selectedIndex];if(!o.dataset.plan)return;var p=JSON.parse(o.dataset.plan);mode.value=p.rental_mode;document.getElementById('contract-kind').value=p.space_kind;document.getElementById('contract-price').value=p.price;document.getElementById('contract-currency').value=p.currency;document.getElementById('contract-included').value=p.included_room_hours;document.getElementById('contract-ratio').value=p.room_hours_ratio;toggle();});
  mode.addEventListener('change',toggle);toggle();
})();
</script>
