<?php
// Utilidades de presentación compartidas por las vistas del módulo Cowork.
if (!function_exists('cw_badge')) {
    function cw_badge(string $status, array $labels): string
    {
        $colors = [
            'active' => 'success', 'confirmed' => 'primary', 'completed' => 'success', 'paid' => 'success', 'issued' => 'primary',
            'partially_paid' => 'warning', 'prospect' => 'info', 'draft' => 'secondary', 'suspended' => 'warning', 'no_show' => 'warning',
            'ended' => 'secondary', 'inactive' => 'secondary', 'cancelled' => 'danger', 'void' => 'danger', 'revoked' => 'danger', 'registered' => 'success',
        ];
        return '<span class="badge text-bg-'.e($colors[$status] ?? 'secondary').'">'.e($labels[$status] ?? $status).'</span>';
    }
    function cw_money(float|string|null $value, string $currency = 'USD'): string { return e(CoworkService::fmtMoney($value, $currency)); }
    function cw_hours(float|string|null $value): string { return e(CoworkService::fmtHours($value)); }
    function cw_dt(?string $value, string $format = 'd/m/Y H:i'): string { return $value ? e(date($format, strtotime($value))) : '—'; }
    function cw_post_button(string $route, array $fields, string $label, string $class = 'btn btn-sm btn-outline-secondary', string $confirm = ''): string
    {
        $html = '<form method="post" action="'.e(url($route)).'" class="d-inline"'.($confirm !== '' ? ' onsubmit="return confirm(\''.e(addslashes($confirm)).'\');"' : '').'>'.csrf_field();
        foreach ($fields as $k => $v) $html .= '<input type="hidden" name="'.e($k).'" value="'.e((string) $v).'">';
        return $html.'<button class="'.e($class).'">'.$label.'</button></form>';
    }
    function cw_days_label(string $days): string
    {
        $names = [1 => 'Lu', 2 => 'Ma', 3 => 'Mi', 4 => 'Ju', 5 => 'Vi', 6 => 'Sá', 7 => 'Do'];
        return implode(' ', array_map(static fn($d) => $names[(int) $d] ?? '', array_filter(explode(',', $days))));
    }
}
