<?php
declare(strict_types=1);

/** Estadísticas del Cowork: ocupación, horarios pico, ingresos, horas de sala y clientes. */
final class CoworkStatsService
{
    public function __construct(private readonly PDO $pdo, private readonly CoworkService $cowork)
    {
    }

    private function all(string $sql, array $p = []): array
    {
        $s = $this->pdo->prepare($sql);
        $s->execute($p);
        return $s->fetchAll(PDO::FETCH_ASSOC);
    }

    private function one(string $sql, array $p = []): array
    {
        $s = $this->pdo->prepare($sql);
        $s->execute($p);
        return $s->fetch(PDO::FETCH_ASSOC) ?: [];
    }

    /** Horas reales de solapamiento entre [a1,a2) y [b1,b2). */
    private static function overlapHours(int $a1, int $a2, int $b1, int $b2): float
    {
        return max(0, min($a2, $b2) - max($a1, $b1)) / 3600;
    }

    public function report(string $from, string $to): array
    {
        $iid = $this->cowork->installationId();
        $fromTs = strtotime($from.' 00:00:00');
        $toTs = strtotime($to.' 23:59:59') + 1;
        $days = max(1, (int) round(($toTs - $fromTs) / 86400));
        $currency = (string) $this->cowork->settings()['currency'];
        $spaces = $this->cowork->spaces();
        $bookings = $this->all("SELECT b.area_id,b.client_id,b.booking_kind,b.starts_at,b.ends_at,b.hours,b.credit_hours,b.billable_hours,b.amount,b.status,b.source,c.display_name client_name FROM bh_cowork_bookings b JOIN bh_cowork_clients c ON c.id=b.client_id WHERE b.installation_id=? AND b.starts_at<? AND b.ends_at>?",
            [$iid, date('Y-m-d H:i:s', $toTs), date('Y-m-d H:i:s', $fromTs)]);
        $active = array_values(array_filter($bookings, static fn($b) => in_array($b['status'], ['confirmed', 'completed', 'no_show'], true)));

        // Ocupación de salas: horas reservadas / horas abiertas en el rango.
        $rooms = [];
        foreach ($spaces['rooms'] as $r) {
            $open = $r['opening_time'] ? strtotime('1970-01-01 '.$r['opening_time'].' UTC') : 7 * 3600;
            $close = $r['closing_time'] ? strtotime('1970-01-01 '.$r['closing_time'].' UTC') : 21 * 3600;
            $rooms[(int) $r['id']] = ['name' => $r['name'], 'open_hours' => max(1, ($close - $open) / 3600) * $days, 'booked' => 0.0, 'bookings' => 0];
        }
        $heat = array_fill(1, 7, array_fill(0, 24, 0.0));
        $bySource = ['staff' => 0, 'portal' => 0, 'chatbot' => 0, 'api' => 0];
        $byClient = [];
        foreach ($active as $b) {
            $s = max($fromTs, strtotime((string) $b['starts_at']));
            $e = min($toTs, strtotime((string) $b['ends_at']));
            $h = max(0, ($e - $s) / 3600);
            $bySource[$b['source'] ?? 'staff'] = ($bySource[$b['source'] ?? 'staff'] ?? 0) + 1;
            $byClient[(int) $b['client_id']] ??= ['name' => $b['client_name'], 'hours' => 0.0, 'bookings' => 0, 'amount' => 0.0];
            $byClient[(int) $b['client_id']]['hours'] += $h;
            $byClient[(int) $b['client_id']]['bookings']++;
            $byClient[(int) $b['client_id']]['amount'] += (float) $b['amount'];
            if ($b['booking_kind'] === 'room' && isset($rooms[(int) $b['area_id']])) {
                $rooms[(int) $b['area_id']]['booked'] += $h;
                $rooms[(int) $b['area_id']]['bookings']++;
                // Mapa de calor por día de la semana y hora (horas reservadas).
                for ($t = (int) (floor($s / 3600) * 3600); $t < $e; $t += 3600) {
                    $heat[(int) date('N', $t)][(int) date('G', $t)] += self::overlapHours($s, $e, $t, $t + 3600);
                }
            }
        }
        foreach ($rooms as &$r) $r['rate'] = min(1, $r['booked'] / $r['open_hours']);
        unset($r);
        uasort($byClient, static fn($a, $b) => $b['hours'] <=> $a['hours']);

        $offices = count($spaces['offices']);
        $occupied = count(array_filter($spaces['offices'], static fn($o) => !empty($o['occupied_contract_id'])));
        $officeHourly = array_sum(array_map(static fn($b) => $b['booking_kind'] === 'office' ? (float) $b['hours'] : 0, $active));

        $cancelled = count(array_filter($bookings, static fn($b) => $b['status'] === 'cancelled'));
        $noShow = count(array_filter($bookings, static fn($b) => $b['status'] === 'no_show'));

        // Horas de sala: acreditadas vs usadas en el rango.
        $mov = $this->all("SELECT movement_type,SUM(hours) h FROM bh_cowork_credit_movements WHERE installation_id=? AND created_at>=? AND created_at<? GROUP BY movement_type", [$iid, date('Y-m-d H:i:s', $fromTs), date('Y-m-d H:i:s', $toTs)]);
        $m = array_column($mov, 'h', 'movement_type');
        $granted = (float) ($m['grant'] ?? 0);
        $used = -((float) ($m['consume'] ?? 0)) - (float) ($m['refund'] ?? 0);

        // Ingresos de los últimos 12 meses: facturado (emisión) y cobrado (pagos).
        $months = [];
        for ($i = 11; $i >= 0; $i--) $months[date('Y-m', strtotime(date('Y-m-01').' -'.$i.' months'))] = ['invoiced' => 0.0, 'collected' => 0.0];
        $since = array_key_first($months).'-01';
        foreach ($this->all("SELECT DATE_FORMAT(issue_date,'%Y-%m') ym,SUM(total) t FROM bh_cowork_invoices WHERE installation_id=? AND status IN ('issued','partially_paid','paid') AND issue_date>=? AND currency=? GROUP BY ym", [$iid, $since, $currency]) as $row) if (isset($months[$row['ym']])) $months[$row['ym']]['invoiced'] = (float) $row['t'];
        foreach ($this->all("SELECT DATE_FORMAT(paid_at,'%Y-%m') ym,SUM(amount) t FROM bh_cowork_payments WHERE installation_id=? AND status='registered' AND paid_at>=? AND currency=? GROUP BY ym", [$iid, $since, $currency]) as $row) if (isset($months[$row['ym']])) $months[$row['ym']]['collected'] = (float) $row['t'];

        $mrr = (float) ($this->one("SELECT COALESCE(SUM(price),0) n FROM bh_cowork_contracts WHERE installation_id=? AND status='active' AND rental_mode='monthly' AND currency=? AND starts_on<=CURDATE() AND COALESCE(ends_on,'9999-12-31')>=CURDATE()", [$iid, $currency])['n'] ?? 0);
        $receivable = $this->one("SELECT COALESCE(SUM(total-paid_amount),0) open_amount,COALESCE(SUM(IF(due_date<CURDATE(),total-paid_amount,0)),0) overdue FROM bh_cowork_invoices WHERE installation_id=? AND status IN ('issued','partially_paid') AND currency=?", [$iid, $currency]);
        $totalRoomOpen = array_sum(array_column($rooms, 'open_hours'));
        $totalRoomBooked = array_sum(array_column($rooms, 'booked'));

        return [
            'from' => $from, 'to' => $to, 'days' => $days, 'currency' => $currency,
            'kpis' => [
                'room_occupancy' => $totalRoomOpen > 0 ? $totalRoomBooked / $totalRoomOpen : 0,
                'room_hours_booked' => $totalRoomBooked,
                'offices_occupied' => $occupied, 'offices_total' => $offices,
                'office_hours_booked' => $officeHourly,
                'bookings' => count($active), 'cancelled' => $cancelled, 'no_show' => $noShow,
                'cancel_rate' => ($cancelled + count($active)) > 0 ? $cancelled / ($cancelled + count($active)) : 0,
                'mrr' => $mrr, 'receivable' => (float) ($receivable['open_amount'] ?? 0), 'overdue' => (float) ($receivable['overdue'] ?? 0),
                'credits_granted' => $granted, 'credits_used' => max(0, $used),
            ],
            'rooms' => array_values($rooms),
            'heat' => $heat,
            'sources' => $bySource,
            'clients' => array_slice(array_values($byClient), 0, 10),
            'months' => $months,
        ];
    }
}
