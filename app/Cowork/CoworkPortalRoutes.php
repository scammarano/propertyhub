<?php
declare(strict_types=1);

/** Rutas del portal Mi Espacio (cuentas cowork_member). */
final class CoworkPortalRoutes
{
    public static function handle(string $route): void
    {
        require_auth();
        $user = current_user() ?? [];
        if (strtoupper((string) ($user['role'] ?? '')) !== 'MEMBER') {
            // El personal entra a la administración Cowork, no a Mi Espacio.
            redirect(InstallationMode::isNode() && NodeEdition::isCowork() ? 'cowork-home' : AuthManager::landingRoute());
        }
        $personId = (int) ($user['person_id'] ?? 0);
        $localUserId = is_int($user['id'] ?? null) ? (int) $user['id'] : null;
        if ($personId < 1 || !NodeEdition::isCowork()) {
            render('cowork-portal/unavailable', ['title' => 'Mi Espacio'], 'cowork-member');
            exit;
        }
        $pdo = Connection::pdo();
        $cowork = new CoworkService($pdo);
        $portal = new CoworkPortalService($pdo, $cowork);

        if (is_post()) {
            verify_csrf();
            try {
                self::post($route, $portal, $personId, $localUserId, $cowork);
            } catch (InvalidArgumentException | RuntimeException $e) {
                flash('danger', self::publicMessage($e->getMessage()));
                redirect(self::backRoute($route));
            }
            http_response_code(404);
            exit;
        }

        $memberships = $portal->memberships($personId);
        $messaging = new CoworkMessagingService($pdo);
        $base = ['memberships' => $memberships, 'settings' => $cowork->settings(), 'canBill' => (bool) array_filter($memberships, [CoworkPortalService::class, 'canSeeBilling']), 'unreadMessages' => $messaging->unreadCount($personId)];
        switch ($route) {
            case 'mi-espacio':
                render('cowork-portal/home', $base + ['title' => 'Mi Espacio', 'home' => $portal->home($personId)], 'cowork-member');
                exit;
            case 'mi-espacio-reservar':
                $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', query_string('date')) ? query_string('date') : date('Y-m-d');
                if ($date < date('Y-m-d')) $date = date('Y-m-d');
                $minutes = max(15, min(720, query_int('minutes') ?: 60));
                $people = max(0, query_int('people'));
                $from = preg_match('/^\d{2}:\d{2}$/', query_string('from')) ? query_string('from') : null;
                $quote = $_SESSION['mi_espacio_quote'] ?? null;
                unset($_SESSION['mi_espacio_quote']);
                render('cowork-portal/book', $base + [
                    'title' => 'Reservar sala', 'date' => $date, 'minutes' => $minutes, 'people' => $people, 'from' => $from,
                    'slots' => $cowork->findFreeSlots($date, $minutes, $people, 'room', $from),
                    'availability' => $cowork->availability($date, 'room', null, false),
                    'quote' => $quote, 'personId' => $personId,
                ], 'cowork-member');
                exit;
            case 'mi-espacio-reservas':
                $list = $portal->bookings($personId, false, 100);
                render('cowork-portal/bookings', $base + ['title' => 'Mis reservas', 'bookings' => $list, 'credentials' => $portal->bookingCredentials(array_column($list, 'id')), 'personId' => $personId], 'cowork-member');
                exit;
            case 'mi-espacio-calendario':
                $start = preg_match('/^\d{4}-\d{2}-\d{2}$/', query_string('date')) ? query_string('date') : date('Y-m-d');
                $start = date('Y-m-d', strtotime($start.' -'.((int) date('N', strtotime($start)) - 1).' days'));
                $days = [];
                for ($i = 0; $i < 7; $i++) {
                    $d = date('Y-m-d', strtotime($start.' +'.$i.' days'));
                    $days[$d] = $cowork->availability($d, 'room', null, false);
                }
                render('cowork-portal/calendar', $base + ['title' => 'Calendario de salas', 'weekStart' => $start, 'days' => $days, 'personId' => $personId], 'cowork-member');
                exit;
            case 'mi-espacio-mensajes':
                $inbox = $messaging->inbox($personId, 100);
                $messaging->markRead($personId);
                render('cowork-portal/messages', $base + ['title' => 'Mensajes', 'inbox' => $inbox, 'unreadMessages' => 0], 'cowork-member');
                exit;
            case 'mi-espacio-facturas':
                render('cowork-portal/invoices', $base + ['title' => 'Facturas', 'invoices' => $portal->invoices($personId)], 'cowork-member');
                exit;
            case 'mi-espacio-factura':
                try {
                    $invoice = $portal->invoice($personId, query_int('id'));
                } catch (RuntimeException $e) {
                    flash('danger', $e->getMessage());
                    redirect('mi-espacio-facturas');
                }
                render('cowork-portal/invoice', $base + ['title' => 'Factura '.$invoice['invoice_number'], 'invoice' => $invoice], 'cowork-member');
                exit;
            case 'mi-espacio-qr':
                $access = new CoworkAccessService($pdo);
                if (query_string('kind') === 'member') {
                    // QR permanente del miembro (número de credencial ZKTeco), generado por Property.
                    $mq = $access->memberQr($personId);
                    if (!$mq) { http_response_code(404); exit; }
                    header('Content-Type: image/png');
                    header('Cache-Control: private, no-store');
                    echo QrCode::png($mq['card_number'], 10);
                    exit;
                }
                $file = query_int('cred') > 0
                    ? $access->credentialFile(query_int('cred'), $personId)
                    : (query_string('kind') === 'pass'
                        ? $access->qrFile('pass', query_int('id'), $personId)
                        : (function () use ($portal, $personId) { try { return $portal->bookingQr($personId, query_int('id')); } catch (RuntimeException) { return null; } })());
                if (!$file) { http_response_code(404); exit; }
                header('Content-Type: '.$file['mime']);
                header('Cache-Control: private, no-store');
                header('X-Content-Type-Options: nosniff');
                readfile($file['path']);
                exit;
            case 'mi-espacio-estado':
                // Sondeo ligero para refrescar la tarjeta del QR mientras el Edge lo prepara.
                header('Content-Type: application/json');
                $home = $portal->home($personId);
                $pending = (int) (($home['day_pass']['access_status'] ?? '') === 'pending');
                foreach ($home['upcoming'] as $b) if ($b['access_status'] === 'pending') $pending++;
                echo json_encode(['pending' => $pending]);
                exit;
        }
        redirect('mi-espacio');
    }

    private static function post(string $route, CoworkPortalService $portal, int $personId, ?int $localUserId, CoworkService $cowork): void
    {
        switch ($route) {
            case 'mi-espacio-reservar-calcular':
                $input = self::input();
                $_SESSION['mi_espacio_quote'] = ['input' => $input, 'result' => $portal->quote($personId, $input)];
                redirect('mi-espacio-reservar', ['date' => $input['date']]);
            case 'mi-espacio-reservar-confirmar':
                $id = $portal->book($personId, self::input(), $localUserId);
                flash('success', 'Reserva confirmada.'.($cowork->notices ? ' '.self::publicMessage(implode(' ', $cowork->notices)) : ''));
                redirect('mi-espacio-reservas', ['highlight' => $id]);
            case 'mi-espacio-reserva-cancelar':
                $portal->cancel($personId, post_int('booking_id'), $localUserId);
                flash('success', 'Reserva cancelada. Las horas de sala usadas se devolvieron.');
                redirect('mi-espacio-reservas');
            case 'mi-espacio-abrir':
                $r = (new CoworkAccessService(Connection::pdo()))->openDoor($personId, post_int('access_point_id'), $localUserId);
                flash('success', 'Abriendo la puerta…');
                redirect('mi-espacio', ['open' => (string) ($r['correlation_uuid'] ?? '')]);
            case 'mi-espacio-pase':
                $pass = (new CoworkAccessService(Connection::pdo()))->dayPass($personId, $localUserId);
                flash('success', $pass['access_status'] === 'synced' ? 'Tu QR de hoy está listo.' : 'Estamos preparando tu QR de hoy; aparecerá en unos segundos.');
                redirect('mi-espacio');
        }
    }

    private static function input(): array
    {
        return [
            'client_id' => post_int('client_id'),
            'area_id' => post_int('area_id'),
            'date' => post_string('date'),
            'start_time' => post_string('start_time'),
            'end_time' => post_string('end_time'),
            'use_credits' => post_string('use_credits', '1') === '1',
            'notes' => post_string('notes'),
        ];
    }

    /** No expone datos de otros clientes en los mensajes de error. */
    private static function publicMessage(string $message): string
    {
        if (str_contains($message, 'ya está reservado')) return 'Ese horario ya está ocupado. Elige otro hueco libre.';
        if (str_contains($message, 'ya está alquilada')) return 'Ese espacio no está disponible.';
        if (str_starts_with($message, 'UniFi') || str_starts_with($message, 'QR de acceso')) return 'Tu QR se generará en breve; si no aparece, avisa a la administración.';
        return $message;
    }

    private static function backRoute(string $route): string
    {
        return match (true) {
            str_starts_with($route, 'mi-espacio-reservar') => 'mi-espacio-reservar',
            str_starts_with($route, 'mi-espacio-reserva') => 'mi-espacio-reservas',
            default => 'mi-espacio',
        };
    }
}
