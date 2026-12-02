<?php $icons = ['booking' => 'bi-calendar2-check', 'invoice' => 'bi-receipt', 'payment' => 'bi-cash-coin', 'room_hours' => 'bi-hourglass-split', 'community' => 'bi-megaphone', 'contract' => 'bi-file-earmark-text'];?>
<h5 class="mb-3">Mensajes</h5>
<div class="cw-card"><ul class="cw-list">
  <?php foreach ($inbox as $m): $prefix = explode('.', (string) $m['event_code'])[0];?>
    <li class="align-items-start"><div class="cw-icon"><i class="bi <?=e($icons[$prefix] ?? 'bi-bell')?>"></i></div>
      <div class="flex-grow-1"><div class="d-flex justify-content-between gap-2"><strong><?=e($m['subject'] ?: 'Aviso')?></strong><small class="text-secondary text-nowrap"><?=e(date('d/m H:i', strtotime((string) $m['created_at'])))?></small></div>
        <div class="small"><?=nl2br(e($m['body']))?></div><?php if (!$m['read_at']):?><span class="badge text-bg-success mt-1">Nuevo</span><?php endif;?></div></li>
  <?php endforeach;?>
  <?php if (!$inbox):?><li class="text-secondary">No tienes mensajes.</li><?php endif;?>
</ul></div>
