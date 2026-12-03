<?php
declare(strict_types=1);

/** Rutas del módulo Cowork (solo Property Node en edición Cowork). */
final class CoworkRoutes
{
    private const VIEWS = [
        'cowork-clients' => ['cowork/clients', 'cowork.view', 'Clientes'],
        'cowork-client' => ['cowork/client', 'cowork.view', 'Ficha del cliente'],
        'cowork-plans' => ['cowork/plans', 'cowork.view', 'Tarifas'],
        'cowork-contracts' => ['cowork/contracts', 'cowork.view', 'Contratos'],
        'cowork-bookings' => ['cowork/bookings', 'cowork.view', 'Reservas de oficinas y salas'],
        'cowork-billing' => ['cowork/billing', 'cowork.billing', 'Facturación'],
        'cowork-invoice' => ['cowork/invoice', 'cowork.billing', 'Factura'],
        'cowork-access' => ['cowork/access', 'cowork.manage', 'Acceso y Mi Espacio'],
        'cowork-calendar' => ['cowork/calendar', 'cowork.view', 'Calendario'],
        'cowork-messages' => ['cowork/messages', 'cowork.manage', 'Mensajería'],
        'cowork-stats' => ['cowork/stats', 'cowork.view', 'Estadísticas'],
    ];

    public static function handles(string $route): bool
    {
        return str_starts_with($route, 'cowork-') && $route !== 'cowork-home';
    }

    public static function handle(string $route): void
    {
        if (!self::handles($route)) return;
        require_auth();
        if (!InstallationMode::isNode()) redirect(InstallationMode::isCentral() ? 'repository-dashboard' : 'edge-dashboard');
        if (!NodeEdition::isCowork()) {
            flash('warning', 'El módulo Cowork está disponible en la edición Cowork del Property Node.');
            redirect('dashboard');
        }
        $service = new CoworkService(Connection::pdo());
        $userId = is_int(current_user()['id'] ?? null) ? (int) current_user()['id'] : null;
        if (is_post()) {
            verify_csrf();
            try {
                self::post($route, $service, $userId);
            } catch (InvalidArgumentException | RuntimeException $e) {
                flash('danger', $e->getMessage());
                self::back('cowork-home');
            }
            http_response_code(404);
            exit;
        }
        if ($route === 'cowork-booking-qr') {
            require_permission('cowork.view');
            $access = new CoworkAccessService(Connection::pdo());
            $file = query_int('cred') > 0 ? $access->credentialFile(query_int('cred')) : $access->qrFile(query_string('kind') === 'pass' ? 'pass' : 'booking', query_int('id'));
            if (!$file) { http_response_code(404); exit; }
            header('Content-Type: '.$file['mime']);
            header('Cache-Control: private, no-store');
            readfile($file['path']);
            exit;
        }
        if (!isset(self::VIEWS[$route])) return;
        [$view, $permission, $title] = self::VIEWS[$route];
        require_permission($permission);
        $payload = ['title' => $title, 'cowork' => $service, 'settings' => $service->settings()];
        switch ($route) {
            case 'cowork-clients':
                $payload['clients'] = $service->clients(['search' => query_string('search'), 'status' => query_string('status'), 'type' => query_string('type')]);
                break;
            case 'cowork-client':
                $client = $service->client(query_int('id'));
                $payload['client'] = $client;
                $payload['title'] = $client['display_name'];
                $payload['members'] = $service->members((int) $client['id']);
                $payload['contracts'] = $service->contracts(['client_id' => (int) $client['id']]);
                $payload['roomHours'] = $service->roomHoursBalance((int) $client['id']);
                $payload['grants'] = $service->creditGrants((int) $client['id']);
                $payload['movements'] = $service->creditMovements((int) $client['id']);
                $payload['bookings'] = $service->bookings(['client_id' => (int) $client['id'], 'from' => date('Y-m-d', strtotime('-60 days')), 'include_cancelled' => 1]);
                $payload['invoices'] = can('cowork.billing') ? $service->invoices(['client_id' => (int) $client['id']]) : [];
                $payload['personOptions'] = $service->personOptions();
                $payload['accounts'] = (new CoworkPortalService(Connection::pdo(), $service))->accounts(array_column($payload['members'], 'person_id'));
                $access = new CoworkAccessService(Connection::pdo());
                $payload['accessEnabled'] = $access->enabled();
                $payload['identities'] = $access->identitiesForClient((int) $client['id']);
                $payload['inviteLink'] = $_SESSION['cowork_invite_link'] ?? null;
                unset($_SESSION['cowork_invite_link']);
                break;
            case 'cowork-access':
                $access = new CoworkAccessService(Connection::pdo());
                $payload['accessEnabled'] = $access->enabled();
                $payload['doors'] = $access->doors();
                $payload['areas'] = $access->areas();
                $payload['warnings'] = $access->designWarnings();
                $payload['vendorsEnabled'] = ['unifi' => $access->vendorEnabled('unifi'), 'zkteco' => $access->vendorEnabled('zkteco')];
                $payload['spaces'] = $service->spaces();
                $payload['identities'] = Connection::pdo()->query('SELECT i.*,p.display_name,(SELECT GROUP_CONCAT(DISTINCT c.display_name SEPARATOR \', \') FROM bh_cowork_client_members m JOIN bh_cowork_clients c ON c.id=m.client_id WHERE m.person_id=i.person_id) clients FROM bh_cowork_access_identities i JOIN bh_people p ON p.id=i.person_id WHERE i.installation_id='.(int) $service->installationId().' ORDER BY i.sync_status,p.display_name')->fetchAll(PDO::FETCH_ASSOC);
                break;
            case 'cowork-messages':
                $msg = new CoworkMessagingService(Connection::pdo());
                $tab = in_array(query_string('tab'), ['inbox', 'outbox', 'templates', 'staff', 'announce', 'inbound', 'settings'], true) ? query_string('tab') : 'inbox';
                $payload += ['tab' => $tab, 'messaging' => $msg];
                $uid = is_int(current_user()['id'] ?? null) ? (int) current_user()['id'] : 0;
                $payload['staffInbox'] = $uid > 0 ? $msg->staffInbox($uid, 50) : [];
                if ($tab === 'inbox' && $uid > 0) $msg->staffMarkRead($uid);
                if ($tab === 'outbox') $payload['outbox'] = $msg->outbox(['channel' => query_string('channel'), 'audience' => query_string('audience'), 'status' => query_string('status'), 'event' => query_string('event')]);
                if ($tab === 'templates') $payload['templates'] = $msg->templates();
                if ($tab === 'staff') { $payload['staffContacts'] = $msg->staffContacts(); $payload['staffUsers'] = $msg->staffUserOptions(); }
                if ($tab === 'inbound') $payload['inbound'] = $msg->inbound();
                if ($tab === 'announce') $payload['announcements'] = Connection::pdo()->query('SELECT * FROM bh_cowork_announcements WHERE installation_id='.(int) $service->installationId().' ORDER BY id DESC LIMIT 30')->fetchAll(PDO::FETCH_ASSOC);
                break;
            case 'cowork-stats':
                $to = preg_match('/^\d{4}-\d{2}-\d{2}$/', query_string('to')) ? query_string('to') : date('Y-m-d');
                $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', query_string('from')) ? query_string('from') : date('Y-m-d', strtotime($to.' -29 days'));
                if ($from > $to) [$from, $to] = [$to, $from];
                if ((strtotime($to) - strtotime($from)) / 86400 > 366) $from = date('Y-m-d', strtotime($to.' -366 days'));
                $payload['stats'] = (new CoworkStatsService(Connection::pdo(), $service))->report($from, $to);
                break;
            case 'cowork-calendar':
                $calView = query_string('view') === 'month' ? 'month' : 'week';
                $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', query_string('date')) ? query_string('date') : date('Y-m-d');
                if ($calView === 'month') {
                    $from = date('Y-m-01', strtotime($date));
                    $from = date('Y-m-d', strtotime($from.' -'.((int) date('N', strtotime($from)) - 1).' days'));
                    $to = date('Y-m-d', strtotime(date('Y-m-t', strtotime($date)).' +'.(7 - (int) date('N', strtotime(date('Y-m-t', strtotime($date))))).' days'));
                } else {
                    $from = date('Y-m-d', strtotime($date.' -'.((int) date('N', strtotime($date)) - 1).' days'));
                    $to = date('Y-m-d', strtotime($from.' +6 days'));
                }
                $payload += ['view' => $calView, 'date' => $date, 'from' => $from, 'to' => $to, 'areaId' => query_int('area_id'), 'spaces' => $service->spaces()];
                $payload['bookings'] = $service->bookings(['from' => $from, 'to' => $to, 'area_id' => query_int('area_id') ?: null]);
                break;
            case 'cowork-plans':
                $payload['plans'] = $service->plans();
                $payload['editPlan'] = query_int('edit') > 0 ? $service->plan(query_int('edit')) : null;
                break;
            case 'cowork-contracts':
                $payload['contracts'] = $service->contracts(['status' => query_string('status'), 'mode' => query_string('mode'), 'client_id' => query_int('client_id')]);
                $payload['clientOptions'] = $service->clientOptions();
                $payload['plans'] = $service->plans(true);
                $payload['spaces'] = $service->spaces();
                break;
            case 'cowork-bookings':
                $day = preg_match('/^\d{4}-\d{2}-\d{2}$/', query_string('date')) ? query_string('date') : date('Y-m-d');
                $span = query_string('span') === 'week' ? 'week' : 'day';
                $to = $span === 'week' ? date('Y-m-d', strtotime($day.' +6 days')) : $day;
                $payload['day'] = $day;
                $payload['span'] = $span;
                $payload['bookings'] = $service->bookings(['from' => $day, 'to' => $to, 'include_cancelled' => query_int('cancelled') === 1 ? 1 : 0]);
                $payload['spaces'] = $service->spaces();
                $payload['clientOptions'] = $service->clientOptions();
                $payload['contracts'] = array_values(array_filter($service->contracts(['status' => 'active']), static fn(array $k): bool => $k['rental_mode'] !== 'monthly'));
                $payload['memberOptions'] = self::memberOptions($service);
                $payload['quote'] = $_SESSION['cowork_quote'] ?? null;
                unset($_SESSION['cowork_quote']);
                break;
            case 'cowork-billing':
                $payload['period'] = preg_match('/^\d{4}-\d{2}$/', query_string('period')) ? query_string('period') : date('Y-m');
                $payload['invoices'] = $service->invoices(['status' => query_string('status'), 'client_id' => query_int('client_id'), 'period' => query_string('period')]);
                $payload['clientOptions'] = $service->clientOptions();
                break;
            case 'cowork-invoice':
                $invoice = $service->invoice(query_int('id'));
                $payload['invoice'] = $invoice;
                $payload['title'] = 'Factura '.$invoice['invoice_number'];
                break;
        }
        render($view, $payload, 'admin');
        exit;
    }

    private static function memberOptions(CoworkService $service): array
    {
        $rows = Connection::pdo()->prepare("SELECT m.client_id,m.person_id,p.display_name FROM bh_cowork_client_members m JOIN bh_people p ON p.id=m.person_id JOIN bh_cowork_clients c ON c.id=m.client_id WHERE m.installation_id=? AND m.status='active' AND m.can_book_rooms=1 AND c.status='active' ORDER BY p.display_name");
        $rows->execute([$service->installationId()]);
        return $rows->fetchAll(PDO::FETCH_ASSOC);
    }

    private static function back(string $fallback, array $params = []): never
    {
        $referer = (string) ($_SERVER['HTTP_REFERER'] ?? '');
        $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
        if ($referer !== '' && $host !== '' && parse_url($referer, PHP_URL_HOST).(parse_url($referer, PHP_URL_PORT) ? ':'.parse_url($referer, PHP_URL_PORT) : '') === $host) {
            header('Location: '.$referer, true, 303);
            exit;
        }
        redirect($fallback, $params);
    }

    private static function post(string $route, CoworkService $s, ?int $userId): void
    {
        $manage = static fn() => require_permission('cowork.manage');
        $billing = static fn() => require_permission('cowork.billing');
        switch ($route) {
            case 'cowork-client-save':
                $manage();
                $id = post_int('id');
                $clientId = $s->saveClient($_POST, $id > 0 ? $id : null, $userId);
                flash('success', $id > 0 ? 'Cliente actualizado.' : 'Cliente creado.');
                redirect('cowork-client', ['id' => $clientId]);
            case 'cowork-member-add':
                $manage();
                $clientId = post_int('client_id');
                $s->addMember($clientId, $_POST);
                flash('success', 'Miembro agregado.');
                redirect('cowork-client', ['id' => $clientId]);
            case 'cowork-member-status':
                $manage();
                $clientId = $s->setMemberStatus(post_int('member_id'), post_string('status'));
                if (post_string('status') !== 'active') (new CoworkPortalService(Connection::pdo(), $s))->setAccountStatus(post_int('person_id'), false);
                flash('success', 'Miembro actualizado.');
                redirect('cowork-client', ['id' => $clientId]);
            case 'cowork-member-invite':
                $manage();
                $r = (new CoworkPortalService(Connection::pdo(), $s))->inviteMember(post_int('person_id'), $userId);
                $_SESSION['cowork_invite_link'] = $r + ['person_id' => post_int('person_id')];
                flash('success', $r['emailed'] ? 'Invitación a Mi Espacio enviada a '.$r['email'].'.' : 'Enlace de activación creado para '.$r['name'].'. El correo saliente no está configurado: compártelo por WhatsApp.');
                redirect('cowork-client', ['id' => post_int('client_id')]);
            case 'cowork-member-account':
                $manage();
                (new CoworkPortalService(Connection::pdo(), $s))->setAccountStatus(post_int('person_id'), post_string('status') === 'active');
                flash('success', post_string('status') === 'active' ? 'Cuenta Mi Espacio reactivada.' : 'Cuenta Mi Espacio bloqueada.');
                self::back('cowork-clients');
            case 'cowork-access-sync-person':
                $manage();
                $r = (new CoworkAccessService(Connection::pdo()))->syncPerson(post_int('person_id'), $userId, post_string('regenerate_pin') === '1');
                flash($r['status'] === 'error' ? 'danger' : 'success', $r['message']);
                self::back('cowork-access');
            case 'cowork-access-sync-all':
                $manage();
                $sum = (new CoworkAccessService(Connection::pdo()))->syncAll($userId);
                flash('success', 'Revisión de accesos: '.$sum['pending'].' en cola, '.$sum['none'].' sin contrato con acceso, '.$sum['error'].' con error.');
                redirect('cowork-access');
            case 'cowork-door-save':
                $manage();
                (new CoworkAccessService(Connection::pdo()))->saveDoorRoles(post_int('access_point_id'), $_POST);
                flash('success', 'Puerta actualizada.');
                redirect('cowork-access');
            case 'cowork-area-access-save':
                $manage();
                (new CoworkAccessService(Connection::pdo()))->saveAreaAccess(post_int('area_id'), post_string('access_control'));
                flash('success', 'Control de acceso del área actualizado.');
                redirect('cowork-access');
            case 'cowork-access-settings-save':
                $manage();
                $s->saveAccessSettings($_POST);
                flash('success', 'Configuración de acceso y Mi Espacio guardada.');
                redirect('cowork-access');
            case 'cowork-template-save':
                $manage();
                (new CoworkMessagingService(Connection::pdo()))->saveTemplate(post_int('template_id'), $_POST);
                flash('success', 'Plantilla guardada.');
                redirect('cowork-messages', ['tab' => 'templates']);
            case 'cowork-staff-save':
                $manage();
                $id = post_int('id');
                (new CoworkMessagingService(Connection::pdo()))->saveStaffContact($_POST, $id > 0 ? $id : null);
                flash('success', 'Contacto de staff guardado.');
                redirect('cowork-messages', ['tab' => 'staff']);
            case 'cowork-announce':
                $manage();
                $n = (new CoworkMessagingService(Connection::pdo()))->announce(post_string('title'), post_string('body'), (array) ($_POST['channels'] ?? ['in_app']), $userId);
                flash('success', 'Anuncio enviado a '.$n.' destinatario(s).');
                redirect('cowork-messages', ['tab' => 'announce']);
            case 'cowork-messaging-settings-save':
                $manage();
                (new CoworkMessagingService(Connection::pdo()))->saveSettings($_POST);
                flash('success', 'Configuración de mensajería guardada.');
                redirect('cowork-messages', ['tab' => 'settings']);
            case 'cowork-messages-run':
                $manage();
                $r = (new CoworkMessagingService(Connection::pdo()))->runScheduler();
                flash('success', 'Programador ejecutado: '.$r['reminders'].' recordatorios, '.$r['ending'].' avisos de fin, '.$r['ended'].' de reserva terminada, '.$r['dispatch']['sent'].' enviados.');
                redirect('cowork-messages', ['tab' => 'outbox']);
            case 'cowork-inbound-test':
                $manage();
                $msg = new CoworkMessagingService(Connection::pdo());
                $id = $msg->receiveInbound('web', post_string('phone'), post_string('name') ?: null, post_string('body'), 'test-'.bin2hex(random_bytes(6)));
                $who = $msg->identifySender(post_string('phone'));
                flash('info', 'Mensaje de prueba #'.$id.' registrado. Remitente identificado como: '.['member' => 'miembro', 'staff' => 'staff', 'unknown' => 'desconocido'][$who['kind']].(isset($who['name']) ? ' ('.$who['name'].')' : '').'.');
                redirect('cowork-messages', ['tab' => 'inbound']);
            case 'cowork-booking-qr-retry':
                $manage();
                flash('info', (new CoworkAccessService(Connection::pdo()))->provisionBooking(post_int('booking_id'), $userId));
                self::back('cowork-bookings');
            case 'cowork-room-hours-adjust':
                $manage();
                $clientId = post_int('client_id');
                $s->adjustRoomHours($clientId, (float) str_replace(',', '.', post_string('hours')), post_string('expires_on'), post_string('notes'), $userId);
                flash('success', 'Horas de sala ajustadas.');
                redirect('cowork-client', ['id' => $clientId]);
            case 'cowork-plan-save':
                $manage();
                $id = post_int('id');
                $s->savePlan($_POST + ['access_days' => $_POST['access_days'] ?? []], $id > 0 ? $id : null);
                flash('success', $id > 0 ? 'Tarifa actualizada.' : 'Tarifa creada.');
                redirect('cowork-plans');
            case 'cowork-contract-create':
                $manage();
                $id = $s->createContract($_POST, $userId);
                $c = $s->contract($id);
                flash('success', 'Contrato '.$c['contract_number'].' creado.');
                redirect('cowork-client', ['id' => (int) $c['client_id']]);
            case 'cowork-contract-status':
                $manage();
                $s->setContractStatus(post_int('contract_id'), post_string('status'), $userId);
                flash('success', 'Contrato actualizado.');
                self::back('cowork-contracts');
            case 'cowork-booking-quote':
                require_permission('cowork.view');
                $data = self::bookingInput();
                $_SESSION['cowork_quote'] = ['input' => $data, 'result' => $s->quoteBooking($data)];
                redirect('cowork-bookings', ['date' => substr($data['starts_at'], 0, 10)]);
            case 'cowork-booking-create':
                $manage();
                $data = self::bookingInput();
                $id = $s->createBooking($data, $userId);
                $b = $s->booking($id);
                flash('success', 'Reserva '.$b['booking_code'].' confirmada.');
                redirect('cowork-bookings', ['date' => substr((string) $b['starts_at'], 0, 10)]);
            case 'cowork-booking-cancel':
                $manage();
                $s->cancelBooking(post_int('booking_id'), $userId);
                flash('success', 'Reserva cancelada; las horas de sala usadas se devolvieron.');
                self::back('cowork-bookings');
            case 'cowork-booking-status':
                $manage();
                $s->setBookingStatus(post_int('booking_id'), post_string('status'));
                flash('success', 'Reserva actualizada.');
                self::back('cowork-bookings');
            case 'cowork-settings-save':
                $billing();
                $s->saveSettings($_POST);
                flash('success', 'Configuración de facturación guardada.');
                redirect('cowork-billing');
            case 'cowork-invoices-generate':
                $billing();
                $period = post_string('period');
                $created = $s->generateInvoices($period, $userId);
                flash($created ? 'success' : 'info', $created ? count($created).' borrador(es) preparados para '.$period.'. Revíselos y emítalos.' : 'No hay nada pendiente por facturar en '.$period.'.');
                redirect('cowork-billing', ['status' => 'draft']);
            case 'cowork-invoice-manual':
                $billing();
                $id = $s->createManualInvoice(post_int('client_id'), $userId, post_string('notes'));
                flash('success', 'Borrador creado. Agregue las líneas.');
                redirect('cowork-invoice', ['id' => $id]);
            case 'cowork-invoice-line-add':
                $billing();
                $id = post_int('invoice_id');
                $s->addExtraLine($id, post_string('description'), (float) str_replace(',', '.', post_string('quantity', '1')), (float) str_replace(',', '.', post_string('unit_price')), post_string('line_type') === 'discount');
                redirect('cowork-invoice', ['id' => $id]);
            case 'cowork-invoice-line-remove':
                $billing();
                $id = $s->removeLine(post_int('line_id'));
                redirect('cowork-invoice', ['id' => $id]);
            case 'cowork-invoice-issue':
                $billing();
                $id = post_int('invoice_id');
                $s->issueInvoice($id);
                flash('success', 'Factura emitida.');
                redirect('cowork-invoice', ['id' => $id]);
            case 'cowork-invoice-void':
                $billing();
                $id = post_int('invoice_id');
                $wasDraft = $s->invoice($id)['status'] === 'draft';
                $s->voidInvoice($id);
                flash('success', $wasDraft ? 'Borrador eliminado; lo facturado vuelve a quedar pendiente.' : 'Factura anulada; lo facturado vuelve a quedar pendiente.');
                $wasDraft ? redirect('cowork-billing') : redirect('cowork-invoice', ['id' => $id]);
            case 'cowork-payment-register':
                $billing();
                $id = post_int('invoice_id');
                $s->registerPayment($id, $_POST, $userId);
                flash('success', 'Pago registrado.');
                redirect('cowork-invoice', ['id' => $id]);
            case 'cowork-payment-void':
                $billing();
                $id = $s->voidPayment(post_int('payment_id'));
                flash('success', 'Pago anulado.');
                redirect('cowork-invoice', ['id' => $id]);
        }
    }

    private static function bookingInput(): array
    {
        return [
            'booking_kind' => post_string('booking_kind', 'room'),
            'client_id' => post_int('client_id'),
            'area_id' => post_int('area_id'),
            'contract_id' => post_int('contract_id'),
            'person_id' => post_int('person_id'),
            'starts_at' => post_string('date').' '.post_string('start_time'),
            'ends_at' => (post_string('end_date') !== '' ? post_string('end_date') : post_string('date')).' '.post_string('end_time'),
            'use_credits' => post_string('use_credits', '1') === '1',
            'notes' => post_string('notes'),
            'date' => post_string('date'),
            'end_date' => post_string('end_date'),
            'start_time' => post_string('start_time'),
            'end_time' => post_string('end_time'),
        ];
    }
}
