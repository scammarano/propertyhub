<?php
declare(strict_types=1);

/**
 * Mensajería del Cowork.
 *
 * Evento -> plantillas (por audiencia y canal) -> mensajes.
 *  - Audiencias: member (quien reserva), client (titular/administración/facturación del cliente),
 *    staff (personal del cowork) y community (todos los miembros activos).
 *  - Canales: in_app (bandeja de Mi Espacio y del personal; se entrega al instante), email y
 *    whatsapp (en cola; WhatsApp queda listo para conectar un proveedor).
 * Los mensajes entrantes de miembros y staff se registran e identifican para el futuro chatbot.
 */
final class CoworkMessagingService
{
    public const AUDIENCES = ['member' => 'Miembro', 'client' => 'Cliente', 'staff' => 'Staff', 'community' => 'Comunidad'];
    public const CHANNELS = ['in_app' => 'Mi Espacio / panel', 'whatsapp' => 'WhatsApp', 'email' => 'Correo'];

    /** Catálogo de eventos: etiqueta y variables disponibles. */
    public const EVENTS = [
        'booking.confirmed' => ['Reserva confirmada', '{nombre} {cliente} {espacio} {fecha} {inicio} {fin} {codigo} {horas} {horas_incluidas} {monto} {enlace}'],
        'booking.access_ready' => ['QR de la reserva listo', '{nombre} {espacio} {fecha} {inicio} {fin} {enlace}'],
        'booking.reminder' => ['Reserva próxima', '{nombre} {espacio} {fecha} {inicio} {fin} {minutos} {enlace}'],
        'booking.ending_soon' => ['Su tiempo está por terminar', '{nombre} {espacio} {fin} {minutos}'],
        'booking.ended' => ['Se acabó su tiempo', '{nombre} {espacio} {fin} {saldo_horas}'],
        'booking.cancelled' => ['Reserva cancelada', '{nombre} {cliente} {espacio} {fecha} {inicio} {fin} {codigo}'],
        'room_hours.low' => ['Pocas horas de sala', '{nombre} {cliente} {saldo_horas}'],
        'invoice.issued' => ['Factura emitida', '{nombre} {cliente} {factura} {monto} {vence} {enlace}'],
        'invoice.overdue' => ['Factura vencida', '{nombre} {cliente} {factura} {saldo} {vence}'],
        'payment.registered' => ['Pago registrado', '{nombre} {cliente} {factura} {monto_pago} {saldo}'],
        'contract.ending' => ['Contrato por vencer', '{nombre} {cliente} {contrato} {fin_contrato}'],
        'staff.daily_summary' => ['Resumen diario del staff', '{nombre} {fecha} {resumen}'],
        'community.announcement' => ['Anuncio a la comunidad', '{nombre} {titulo} {mensaje}'],
    ];

    /** Plantillas iniciales [evento][audiencia] => [asunto, texto]. Se crean en in_app (activas), whatsapp y email (inactivas salvo facturación por correo). */
    private const DEFAULTS = [
        'booking.confirmed' => ['member' => ['Reserva confirmada', 'Hola {nombre}, tu reserva de {espacio} quedó confirmada para el {fecha} de {inicio} a {fin} ({codigo}). Horas incluidas usadas: {horas_incluidas}. Total a facturar: {monto}.'], 'staff' => ['Nueva reserva', '{cliente} reservó {espacio} el {fecha} de {inicio} a {fin} ({codigo}).']],
        'booking.access_ready' => ['member' => ['Tu QR está listo', '{nombre}, tu QR de acceso para {espacio} ({fecha}, {inicio}–{fin}) ya está disponible en Mi Espacio: {enlace}']],
        'booking.reminder' => ['member' => ['Tu reserva empieza pronto', 'Hola {nombre}, te recordamos tu reserva de {espacio} hoy a las {inicio} (en {minutos} min). Tu QR está en Mi Espacio: {enlace}']],
        'booking.ending_soon' => ['member' => ['Tu tiempo está por terminar', '{nombre}, tu reserva de {espacio} termina a las {fin} (en {minutos} min). Si necesitas más tiempo, consulta disponibilidad en Mi Espacio.']],
        'booking.ended' => ['member' => ['Tu reserva terminó', '{nombre}, tu reserva de {espacio} terminó a las {fin}. Te quedan {saldo_horas} de sala. ¡Gracias!']],
        'booking.cancelled' => ['member' => ['Reserva cancelada', 'Hola {nombre}, la reserva {codigo} de {espacio} del {fecha} ({inicio}–{fin}) fue cancelada.'], 'staff' => ['Reserva cancelada', '{cliente} canceló {espacio} del {fecha} ({inicio}–{fin}) · {codigo}.']],
        'room_hours.low' => ['client' => ['Te quedan pocas horas de sala', 'Hola {nombre}, a {cliente} le quedan {saldo_horas} de sala este período. Las horas adicionales se facturan aparte.']],
        'invoice.issued' => ['client' => ['Factura {factura}', 'Hola {nombre}, emitimos la factura {factura} de {cliente} por {monto}, con vencimiento el {vence}. Puedes verla en Mi Espacio: {enlace}']],
        'invoice.overdue' => ['client' => ['Factura vencida {factura}', 'Hola {nombre}, la factura {factura} de {cliente} venció el {vence} y tiene un saldo de {saldo}. Si ya pagaste, envíanos el comprobante.'], 'staff' => ['Factura vencida', '{cliente} · {factura} venció el {vence} · saldo {saldo}.']],
        'payment.registered' => ['client' => ['Pago recibido', 'Hola {nombre}, registramos tu pago de {monto_pago} a la factura {factura}. Saldo pendiente: {saldo}. ¡Gracias!']],
        'contract.ending' => ['client' => ['Tu contrato vence pronto', 'Hola {nombre}, el contrato {contrato} de {cliente} vence el {fin_contrato}. Escríbenos para renovarlo.'], 'staff' => ['Contrato por vencer', '{cliente} · {contrato} vence el {fin_contrato}.']],
        'staff.daily_summary' => ['staff' => ['Resumen del {fecha}', 'Buenos días {nombre}. {resumen}']],
        'community.announcement' => ['community' => ['{titulo}', '{mensaje}']],
    ];

    private const EMAIL_ON = ['invoice.issued', 'invoice.overdue', 'payment.registered'];

    private ?int $installationId = null;

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function installationId(): int
    {
        if ($this->installationId !== null) return $this->installationId;
        $stmt = $this->pdo->prepare('SELECT id FROM bh_installations WHERE public_uuid=? LIMIT 1');
        $stmt->execute([(string) config('deployment.installation_uuid')]);
        return $this->installationId = (int) $stmt->fetchColumn();
    }

    private function one(string $sql, array $p = []): ?array
    {
        $s = $this->pdo->prepare($sql);
        $s->execute($p);
        $r = $s->fetch(PDO::FETCH_ASSOC);
        return is_array($r) ? $r : null;
    }

    private function all(string $sql, array $p = []): array
    {
        $s = $this->pdo->prepare($sql);
        $s->execute($p);
        return $s->fetchAll(PDO::FETCH_ASSOC);
    }

    private function exec(string $sql, array $p = []): int
    {
        $s = $this->pdo->prepare($sql);
        $s->execute($p);
        return $s->rowCount();
    }

    private function cowork(): CoworkService
    {
        return new CoworkService($this->pdo);
    }

    private function settings(): array
    {
        return $this->cowork()->settings() + ['reminder_minutes' => 30, 'ending_minutes' => 10, 'low_hours_threshold' => 2, 'staff_summary_hour' => 7, 'auto_complete_bookings' => 1, 'whatsapp_enabled' => 0];
    }

    // ------------------------------------------------------------------ plantillas

    public function ensureTemplates(): void
    {
        $iid = $this->installationId();
        $stmt = $this->pdo->prepare('INSERT IGNORE INTO bh_cowork_message_templates (installation_id,event_code,audience,channel,enabled,subject,body) VALUES (?,?,?,?,?,?,?)');
        foreach (self::DEFAULTS as $event => $audiences) {
            foreach ($audiences as $audience => [$subject, $body]) {
                $stmt->execute([$iid, $event, $audience, 'in_app', 1, $subject, $body]);
                $stmt->execute([$iid, $event, $audience, 'whatsapp', 0, null, $body]);
                $stmt->execute([$iid, $event, $audience, 'email', in_array($event, self::EMAIL_ON, true) ? 1 : 0, $subject, $body]);
            }
        }
    }

    public function templates(): array
    {
        $this->ensureTemplates();
        return $this->all("SELECT * FROM bh_cowork_message_templates WHERE installation_id=? ORDER BY FIELD(event_code,'".implode("','", array_keys(self::EVENTS))."'),FIELD(audience,'member','client','staff','community'),FIELD(channel,'in_app','whatsapp','email')", [$this->installationId()]);
    }

    public function saveTemplate(int $id, array $data): void
    {
        $body = trim((string) ($data['body'] ?? ''));
        if ($body === '') throw new InvalidArgumentException('El texto del mensaje no puede quedar vacío.');
        $n = $this->exec('UPDATE bh_cowork_message_templates SET enabled=?,subject=?,body=? WHERE id=? AND installation_id=?', [!empty($data['enabled']) ? 1 : 0, ($v = trim((string) ($data['subject'] ?? ''))) !== '' ? mb_substr($v, 0, 190) : null, mb_substr($body, 0, 2000), $id, $this->installationId()]);
        if ($n < 0) throw new RuntimeException('La plantilla no existe.');
    }

    public static function render(string $text, array $vars): string
    {
        $map = [];
        foreach ($vars as $k => $v) if (is_scalar($v) || $v === null) $map['{'.$k.'}'] = (string) $v;
        return trim(strtr($text, $map));
    }

    // ------------------------------------------------------------------ staff

    public function staffContacts(bool $onlyActive = false): array
    {
        return $this->all('SELECT s.*,u.email user_email FROM bh_cowork_staff_contacts s LEFT JOIN bh_local_users u ON u.id=s.local_user_id WHERE s.installation_id=?'.($onlyActive ? " AND s.status='active'" : '').' ORDER BY s.status,s.name', [$this->installationId()]);
    }

    public function saveStaffContact(array $data, ?int $id = null): int
    {
        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '') throw new InvalidArgumentException('Indique el nombre.');
        $email = trim((string) ($data['email'] ?? ''));
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('Correo no válido.');
        $events = array_values(array_intersect(array_keys(self::EVENTS), (array) ($data['events'] ?? [])));
        $localUser = (int) ($data['local_user_id'] ?? 0);
        $fields = [mb_substr($name, 0, 160), ($v = trim((string) ($data['role_label'] ?? ''))) !== '' ? mb_substr($v, 0, 80) : null, ($v = self::normalizePhone((string) ($data['phone'] ?? ''))) !== '' ? $v : null, $email !== '' ? $email : null, $localUser > 0 ? $localUser : null, $events ? json_encode($events) : null, !empty($data['can_use_chatbot']) ? 1 : 0, ($data['status'] ?? 'active') === 'inactive' ? 'inactive' : 'active'];
        if ($id) {
            $this->exec('UPDATE bh_cowork_staff_contacts SET name=?,role_label=?,phone=?,email=?,local_user_id=?,events_json=?,can_use_chatbot=?,status=? WHERE id=? AND installation_id=?', array_merge($fields, [$id, $this->installationId()]));
            return $id;
        }
        $this->exec('INSERT INTO bh_cowork_staff_contacts (name,role_label,phone,email,local_user_id,events_json,can_use_chatbot,status,installation_id) VALUES (?,?,?,?,?,?,?,?,?)', array_merge($fields, [$this->installationId()]));
        return (int) $this->pdo->lastInsertId();
    }

    public function staffUserOptions(): array
    {
        return $this->all("SELECT u.id,COALESCE(p.display_name,u.email) name,u.email,u.user_type FROM bh_local_users u LEFT JOIN bh_people p ON p.id=u.person_id WHERE u.installation_id=? AND u.user_type IN ('superadmin','admin','operator','security') AND u.status='active' ORDER BY name", [$this->installationId()]);
    }

    public static function normalizePhone(string $phone): string
    {
        $digits = preg_replace('/\D/', '', $phone) ?? '';
        if ($digits === '') return '';
        // Venezuela por defecto: 0414xxxxxxx -> 58414xxxxxxx
        if (str_starts_with($digits, '0') && strlen($digits) === 11) $digits = '58'.substr($digits, 1);
        return '+'.$digits;
    }

    // ------------------------------------------------------------------ emisión

    /**
     * Emite un evento. $ctx admite booking_id, invoice_id, client_id, person_id, contract_id,
     * vars (variables extra), dedupe (clave base para no repetir) y expires_at.
     * @return int mensajes creados
     */
    public function emit(string $event, array $ctx = []): int
    {
        if (!isset(self::EVENTS[$event])) throw new InvalidArgumentException('Evento desconocido: '.$event);
        $this->ensureTemplates();
        $templates = $this->all('SELECT * FROM bh_cowork_message_templates WHERE installation_id=? AND event_code=? AND enabled=1', [$this->installationId(), $event]);
        if (!$templates) return 0;
        $settings = $this->settings();
        $vars = $this->contextVars($ctx) + (array) ($ctx['vars'] ?? []);
        $created = 0;
        foreach ($templates as $t) {
            if ($t['channel'] === 'whatsapp' && empty($settings['whatsapp_enabled'])) continue;
            foreach ($this->recipients($t['audience'], $event, $ctx) as $r) {
                if ($t['channel'] === 'in_app' && empty($r['person_id']) && empty($r['staff_local_user'])) continue;
                if ($t['channel'] === 'whatsapp' && empty($r['phone'])) continue;
                if ($t['channel'] === 'email' && empty($r['email'])) continue;
                $v = $vars + ['nombre' => self::firstName((string) ($r['name'] ?? ''))];
                $key = isset($ctx['dedupe']) ? mb_substr($ctx['dedupe'].':'.$t['audience'].':'.$t['channel'].':'.($r['person_id'] ?? 's'.($r['staff_id'] ?? 0)).':'.($r['email'] ?? ''), 0, 190) : null;
                $inApp = $t['channel'] === 'in_app';
                try {
                    $this->exec('INSERT INTO bh_cowork_messages (installation_id,event_code,audience,channel,recipient_person_id,recipient_staff_id,recipient_name,recipient_phone,recipient_email,client_id,booking_id,invoice_id,announcement_id,subject,body,status,sent_at,expires_at,dedupe_key) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)', [
                        $this->installationId(), $event, $t['audience'], $t['channel'], $r['person_id'] ?? null, $r['staff_id'] ?? null, mb_substr((string) ($r['name'] ?? ''), 0, 190) ?: null, $r['phone'] ?? null, $r['email'] ?? null,
                        $ctx['client_id'] ?? ($vars['_client_id'] ?? null), $ctx['booking_id'] ?? null, $ctx['invoice_id'] ?? null, $ctx['announcement_id'] ?? null,
                        $t['subject'] !== null ? mb_substr(self::render((string) $t['subject'], $v), 0, 190) : null, self::render((string) $t['body'], $v),
                        $inApp ? 'sent' : 'queued', $inApp ? date('Y-m-d H:i:s') : null, $ctx['expires_at'] ?? null, $key,
                    ]);
                    $created++;
                } catch (PDOException $e) {
                    if ((string) $e->getCode() !== '23000') throw $e; // duplicado (ya enviado)
                }
            }
        }
        return $created;
    }

    private static function firstName(string $name): string
    {
        return explode(' ', trim($name))[0] ?: $name;
    }

    private function contextVars(array $ctx): array
    {
        $vars = ['cowork' => (string) config('app.instance_name'), 'enlace' => class_exists('ResidentSecurityService') ? ResidentSecurityService::absoluteUrl('mi-espacio') : '', 'fecha' => CoworkService::fmtDay(date('Y-m-d'))];
        $cur = (string) $this->settings()['currency'];
        if (!empty($ctx['booking_id'])) {
            $b = $this->one('SELECT b.*,a.name area_name,c.display_name client_name FROM bh_cowork_bookings b JOIN bh_areas a ON a.id=b.area_id JOIN bh_cowork_clients c ON c.id=b.client_id WHERE b.id=? AND b.installation_id=?', [(int) $ctx['booking_id'], $this->installationId()]);
            if ($b) {
                $vars += ['cliente' => $b['client_name'], 'espacio' => $b['area_name'], 'codigo' => $b['booking_code'], 'inicio' => date('H:i', strtotime((string) $b['starts_at'])), 'fin' => date('H:i', strtotime((string) $b['ends_at'])), 'horas' => CoworkService::fmtHours($b['hours']), 'horas_incluidas' => CoworkService::fmtHours($b['credit_hours']), 'monto' => CoworkService::fmtMoney($b['amount'], (string) $b['currency']), 'saldo_horas' => CoworkService::fmtHours($this->cowork()->roomHoursBalance((int) $b['client_id'])), '_client_id' => (int) $b['client_id'], '_person_id' => $b['person_id'] ? (int) $b['person_id'] : null];
                $vars['fecha'] = CoworkService::fmtDay(substr((string) $b['starts_at'], 0, 10));
            }
        }
        if (!empty($ctx['invoice_id'])) {
            $i = $this->one('SELECT i.*,c.display_name client_name FROM bh_cowork_invoices i JOIN bh_cowork_clients c ON c.id=i.client_id WHERE i.id=? AND i.installation_id=?', [(int) $ctx['invoice_id'], $this->installationId()]);
            if ($i) $vars += ['cliente' => $i['client_name'], 'factura' => $i['invoice_number'], 'monto' => CoworkService::fmtMoney($i['total'], (string) $i['currency']), 'saldo' => CoworkService::fmtMoney((float) $i['total'] - (float) $i['paid_amount'], (string) $i['currency']), 'vence' => date('d/m/Y', strtotime((string) $i['due_date'])), '_client_id' => (int) $i['client_id']];
        }
        if (!empty($ctx['contract_id'])) {
            $k = $this->one('SELECT k.*,c.display_name client_name FROM bh_cowork_contracts k JOIN bh_cowork_clients c ON c.id=k.client_id WHERE k.id=?', [(int) $ctx['contract_id']]);
            if ($k) $vars += ['cliente' => $k['client_name'], 'contrato' => $k['contract_number'], 'fin_contrato' => $k['ends_on'] ? date('d/m/Y', strtotime((string) $k['ends_on'])) : '', '_client_id' => (int) $k['client_id']];
        }
        if (!empty($ctx['client_id']) && !isset($vars['cliente'])) {
            $c = $this->one('SELECT display_name FROM bh_cowork_clients WHERE id=?', [(int) $ctx['client_id']]);
            if ($c) $vars['cliente'] = $c['display_name'];
        }
        if (!empty($ctx['client_id']) && !isset($vars['saldo_horas'])) $vars['saldo_horas'] = CoworkService::fmtHours($this->cowork()->roomHoursBalance((int) $ctx['client_id']));
        unset($cur);
        return $vars;
    }

    /** @return list<array{person_id?:?int,staff_id?:?int,staff_local_user?:?int,name:string,phone:?string,email:?string}> */
    private function recipients(string $audience, string $event, array $ctx): array
    {
        $iid = $this->installationId();
        $clientId = (int) ($ctx['client_id'] ?? 0);
        if (!$clientId && !empty($ctx['booking_id'])) $clientId = (int) ($this->one('SELECT client_id FROM bh_cowork_bookings WHERE id=?', [(int) $ctx['booking_id']])['client_id'] ?? 0);
        if (!$clientId && !empty($ctx['invoice_id'])) $clientId = (int) ($this->one('SELECT client_id FROM bh_cowork_invoices WHERE id=?', [(int) $ctx['invoice_id']])['client_id'] ?? 0);
        if (!$clientId && !empty($ctx['contract_id'])) $clientId = (int) ($this->one('SELECT client_id FROM bh_cowork_contracts WHERE id=?', [(int) $ctx['contract_id']])['client_id'] ?? 0);
        $person = static fn(array $p) => ['person_id' => (int) $p['id'], 'name' => (string) $p['display_name'], 'phone' => CoworkMessagingService::normalizePhone((string) ($p['phone'] ?? '')) ?: null, 'email' => filter_var((string) ($p['email'] ?? ''), FILTER_VALIDATE_EMAIL) ? (string) $p['email'] : null];
        switch ($audience) {
            case 'member':
                $pid = (int) ($ctx['person_id'] ?? 0);
                if (!$pid && !empty($ctx['booking_id'])) $pid = (int) ($this->one('SELECT person_id FROM bh_cowork_bookings WHERE id=?', [(int) $ctx['booking_id']])['person_id'] ?? 0);
                if ($pid) {
                    $p = $this->one('SELECT id,display_name,phone,email FROM bh_people WHERE id=? AND installation_id=?', [$pid, $iid]);
                    return $p ? [$person($p)] : [];
                }
                return $clientId ? $this->recipients('client', $event, ['client_id' => $clientId]) : [];
            case 'client':
                if (!$clientId) return [];
                $roles = str_starts_with($event, 'invoice.') || str_starts_with($event, 'payment.') ? "'owner','billing'" : "'owner','admin'";
                $rows = $this->all("SELECT p.id,p.display_name,p.phone,p.email FROM bh_cowork_client_members m JOIN bh_people p ON p.id=m.person_id WHERE m.client_id=? AND m.status='active' AND m.member_role IN ({$roles}) ORDER BY FIELD(m.member_role,'owner','billing','admin')", [$clientId]);
                $out = array_map($person, $rows);
                $c = $this->one('SELECT display_name,billing_email,email,phone FROM bh_cowork_clients WHERE id=?', [$clientId]);
                $billing = (string) ($c['billing_email'] ?? '');
                if ($c && $billing !== '' && !in_array($billing, array_column($out, 'email'), true) && (str_starts_with($event, 'invoice.') || str_starts_with($event, 'payment.'))) $out[] = ['person_id' => null, 'name' => (string) $c['display_name'], 'phone' => null, 'email' => $billing];
                return $out;
            case 'staff':
                $out = [];
                foreach ($this->staffContacts(true) as $s) {
                    $events = json_decode((string) ($s['events_json'] ?? ''), true);
                    if (is_array($events) && $events !== [] && !in_array($event, $events, true)) continue;
                    $out[] = ['person_id' => null, 'staff_id' => (int) $s['id'], 'staff_local_user' => $s['local_user_id'] ? (int) $s['local_user_id'] : null, 'name' => (string) $s['name'], 'phone' => $s['phone'] ?: null, 'email' => $s['email'] ?: null];
                }
                return $out;
            case 'community':
                return array_map($person, $this->all("SELECT DISTINCT p.id,p.display_name,p.phone,p.email FROM bh_cowork_client_members m JOIN bh_cowork_clients c ON c.id=m.client_id JOIN bh_people p ON p.id=m.person_id WHERE m.installation_id=? AND m.status='active' AND c.status='active'", [$iid]));
        }
        return [];
    }

    public function announce(string $title, string $body, array $channels, ?int $userId = null): int
    {
        $title = trim($title);
        $body = trim($body);
        if ($title === '' || $body === '') throw new InvalidArgumentException('Escriba el título y el mensaje.');
        $channels = array_values(array_intersect(array_keys(self::CHANNELS), $channels)) ?: ['in_app'];
        $this->exec('INSERT INTO bh_cowork_announcements (installation_id,title,body,channels,created_by) VALUES (?,?,?,?,?)', [$this->installationId(), mb_substr($title, 0, 190), $body, implode(',', $channels), $userId]);
        $id = (int) $this->pdo->lastInsertId();
        // Los canales elegidos para este anuncio se aplican sobre la plantilla de comunidad.
        $this->ensureTemplates();
        $saved = $this->all("SELECT id,channel,enabled FROM bh_cowork_message_templates WHERE installation_id=? AND event_code='community.announcement'", [$this->installationId()]);
        foreach ($saved as $t) $this->exec('UPDATE bh_cowork_message_templates SET enabled=? WHERE id=?', [in_array($t['channel'], $channels, true) ? 1 : 0, (int) $t['id']]);
        try {
            $n = $this->emit('community.announcement', ['announcement_id' => $id, 'vars' => ['titulo' => $title, 'mensaje' => $body], 'dedupe' => 'announcement:'.$id]);
        } finally {
            foreach ($saved as $t) $this->exec('UPDATE bh_cowork_message_templates SET enabled=? WHERE id=?', [(int) $t['enabled'], (int) $t['id']]);
        }
        $this->exec('UPDATE bh_cowork_announcements SET recipients=? WHERE id=?', [$n, $id]);
        return $n;
    }

    // ------------------------------------------------------------------ bandejas

    public function inbox(int $personId, int $limit = 50): array
    {
        return $this->all("SELECT id,event_code,subject,body,created_at,read_at FROM bh_cowork_messages WHERE installation_id=? AND recipient_person_id=? AND channel='in_app' ORDER BY id DESC LIMIT ".max(1, min(200, $limit)), [$this->installationId(), $personId]);
    }

    public function unreadCount(int $personId): int
    {
        return (int) ($this->one("SELECT COUNT(*) n FROM bh_cowork_messages WHERE installation_id=? AND recipient_person_id=? AND channel='in_app' AND read_at IS NULL", [$this->installationId(), $personId])['n'] ?? 0);
    }

    public function markRead(int $personId, ?int $messageId = null): void
    {
        $this->exec("UPDATE bh_cowork_messages SET read_at=NOW() WHERE installation_id=? AND recipient_person_id=? AND channel='in_app' AND read_at IS NULL".($messageId ? ' AND id=?' : ''), array_merge([$this->installationId(), $personId], $messageId ? [$messageId] : []));
    }

    /** Bandeja in-app del personal (por cuenta local vinculada a un contacto de staff). */
    public function staffInbox(int $localUserId, int $limit = 30): array
    {
        return $this->all("SELECT m.id,m.event_code,m.subject,m.body,m.created_at,m.read_at FROM bh_cowork_messages m JOIN bh_cowork_staff_contacts s ON s.id=m.recipient_staff_id WHERE m.installation_id=? AND s.local_user_id=? AND m.channel='in_app' ORDER BY m.id DESC LIMIT ".max(1, min(200, $limit)), [$this->installationId(), $localUserId]);
    }

    public function staffUnread(int $localUserId): int
    {
        return (int) ($this->one("SELECT COUNT(*) n FROM bh_cowork_messages m JOIN bh_cowork_staff_contacts s ON s.id=m.recipient_staff_id WHERE m.installation_id=? AND s.local_user_id=? AND m.channel='in_app' AND m.read_at IS NULL", [$this->installationId(), $localUserId])['n'] ?? 0);
    }

    public function staffMarkRead(int $localUserId): void
    {
        $this->exec("UPDATE bh_cowork_messages m JOIN bh_cowork_staff_contacts s ON s.id=m.recipient_staff_id SET m.read_at=NOW() WHERE m.installation_id=? AND s.local_user_id=? AND m.channel='in_app' AND m.read_at IS NULL", [$this->installationId(), $localUserId]);
    }

    public function outbox(array $f = []): array
    {
        $where = ['m.installation_id=?'];
        $p = [$this->installationId()];
        foreach (['channel' => self::CHANNELS, 'audience' => self::AUDIENCES] as $k => $allowed) if (!empty($f[$k]) && isset($allowed[$f[$k]])) { $where[] = "m.{$k}=?"; $p[] = $f[$k]; }
        if (!empty($f['status'])) { $where[] = 'm.status=?'; $p[] = (string) $f['status']; }
        if (!empty($f['event'])) { $where[] = 'm.event_code=?'; $p[] = (string) $f['event']; }
        return $this->all('SELECT m.*,c.display_name client_name FROM bh_cowork_messages m LEFT JOIN bh_cowork_clients c ON c.id=m.client_id WHERE '.implode(' AND ', $where).' ORDER BY m.id DESC LIMIT 300', $p);
    }

    // ------------------------------------------------------------------ entrantes (chatbot)

    /** Identifica a quién pertenece un teléfono: miembro activo o staff. */
    public function identifySender(string $phone): array
    {
        $norm = self::normalizePhone($phone);
        $tail = substr(preg_replace('/\D/', '', $norm) ?? '', -10);
        if ($tail === '' || strlen($tail) < 7) return ['kind' => 'unknown'];
        foreach ($this->staffContacts(true) as $s) if ($s['phone'] && str_ends_with(preg_replace('/\D/', '', (string) $s['phone']) ?? '', $tail)) return ['kind' => 'staff', 'staff_contact_id' => (int) $s['id'], 'name' => $s['name'], 'can_use_chatbot' => (bool) $s['can_use_chatbot']];
        foreach ($this->all("SELECT DISTINCT p.id,p.display_name,p.phone FROM bh_cowork_client_members m JOIN bh_cowork_clients c ON c.id=m.client_id JOIN bh_people p ON p.id=m.person_id WHERE m.installation_id=? AND m.status='active' AND c.status='active' AND p.phone IS NOT NULL", [$this->installationId()]) as $p) {
            if (str_ends_with(preg_replace('/\D/', '', (string) $p['phone']) ?? '', $tail)) return ['kind' => 'member', 'person_id' => (int) $p['id'], 'name' => $p['display_name']];
        }
        return ['kind' => 'unknown'];
    }

    /** Registra un mensaje entrante (webhook de WhatsApp o pruebas). Idempotente por ID del proveedor. */
    public function receiveInbound(string $channel, string $phone, ?string $name, string $body, ?string $providerId = null, array $payload = []): int
    {
        $who = $this->identifySender($phone);
        try {
            $this->exec('INSERT INTO bh_cowork_inbound_messages (installation_id,channel,sender_phone,sender_name,sender_kind,person_id,staff_contact_id,body,provider_message_id,payload_json) VALUES (?,?,?,?,?,?,?,?,?,?)', [
                $this->installationId(), in_array($channel, ['whatsapp', 'in_app', 'web'], true) ? $channel : 'whatsapp', self::normalizePhone($phone) ?: null, $name !== null ? mb_substr($name, 0, 190) : null,
                $who['kind'], $who['person_id'] ?? null, $who['staff_contact_id'] ?? null, mb_substr($body, 0, 4000), $providerId, $payload ? json_encode($payload, JSON_UNESCAPED_UNICODE) : null,
            ]);
        } catch (PDOException $e) {
            if ((string) $e->getCode() === '23000') return (int) ($this->one('SELECT id FROM bh_cowork_inbound_messages WHERE installation_id=? AND provider_message_id=?', [$this->installationId(), $providerId])['id'] ?? 0);
            throw $e;
        }
        return (int) $this->pdo->lastInsertId();
    }

    public function inbound(int $limit = 100): array
    {
        return $this->all('SELECT i.*,p.display_name person_name,s.name staff_name FROM bh_cowork_inbound_messages i LEFT JOIN bh_people p ON p.id=i.person_id LEFT JOIN bh_cowork_staff_contacts s ON s.id=i.staff_contact_id WHERE i.installation_id=? ORDER BY i.id DESC LIMIT '.max(1, min(500, $limit)), [$this->installationId()]);
    }

    // ------------------------------------------------------------------ envío y programador

    /** Envía los mensajes en cola (correo; WhatsApp cuando haya proveedor). */
    public function dispatch(int $limit = 50): array
    {
        $out = ['sent' => 0, 'failed' => 0, 'expired' => 0, 'skipped' => 0];
        $this->exec("UPDATE bh_cowork_messages SET status='expired' WHERE installation_id=? AND status='queued' AND expires_at IS NOT NULL AND expires_at<NOW()", [$this->installationId()]);
        $queue = $this->all("SELECT * FROM bh_cowork_messages WHERE installation_id=? AND status='queued' AND scheduled_at<=NOW() AND attempts<5 ORDER BY id LIMIT ".max(1, min(500, $limit)), [$this->installationId()]);
        $mailer = class_exists('ResidentSecurityService') ? new ResidentSecurityService() : null;
        $whatsapp = CoworkWhatsAppGateway::fromSettings($this->settings());
        foreach ($queue as $m) {
            try {
                if ($m['channel'] === 'email') {
                    $html = '<p>'.nl2br(htmlspecialchars((string) $m['body'], ENT_QUOTES, 'UTF-8')).'</p><p style="color:#777;font-size:12px">'.htmlspecialchars((string) config('app.instance_name'), ENT_QUOTES, 'UTF-8').'</p>';
                    if (!$mailer || !$mailer->sendMail((string) $m['recipient_email'], (string) ($m['subject'] ?: config('app.instance_name')), $html)) {
                        $this->exec("UPDATE bh_cowork_messages SET status='skipped',error='Correo saliente no configurado.' WHERE id=?", [(int) $m['id']]);
                        $out['skipped']++;
                        continue;
                    }
                    $this->exec("UPDATE bh_cowork_messages SET status='sent',sent_at=NOW(),attempts=attempts+1,error=NULL WHERE id=?", [(int) $m['id']]);
                    $out['sent']++;
                } elseif ($m['channel'] === 'whatsapp') {
                    if (!$whatsapp) {
                        $this->exec("UPDATE bh_cowork_messages SET status='skipped',error='Proveedor de WhatsApp no configurado.' WHERE id=?", [(int) $m['id']]);
                        $out['skipped']++;
                        continue;
                    }
                    $pid = $whatsapp->send((string) $m['recipient_phone'], (string) $m['body']);
                    $this->exec("UPDATE bh_cowork_messages SET status='sent',sent_at=NOW(),attempts=attempts+1,provider_message_id=?,error=NULL WHERE id=?", [$pid, (int) $m['id']]);
                    $out['sent']++;
                }
            } catch (Throwable $e) {
                $this->exec("UPDATE bh_cowork_messages SET attempts=attempts+1,status=IF(attempts+1>=5,'failed','queued'),error=? WHERE id=?", [mb_substr($e->getMessage(), 0, 250), (int) $m['id']]);
                $out['failed']++;
            }
        }
        return $out;
    }

    /** Recordatorios por tiempo y tareas diarias. Pensado para ejecutarse cada 5 minutos. */
    public function runScheduler(?DateTimeImmutable $now = null): array
    {
        $now ??= new DateTimeImmutable();
        $nowS = $now->format('Y-m-d H:i:s');
        $s = $this->settings();
        $iid = $this->installationId();
        $r = ['reminders' => 0, 'ending' => 0, 'ended' => 0, 'completed' => 0, 'daily' => 0];
        $lead = max(5, (int) $s['reminder_minutes']);
        foreach ($this->all("SELECT id,ends_at FROM bh_cowork_bookings WHERE installation_id=? AND status='confirmed' AND starts_at>? AND starts_at<=DATE_ADD(?,INTERVAL ? MINUTE)", [$iid, $nowS, $nowS, $lead]) as $b) {
            $r['reminders'] += $this->emit('booking.reminder', ['booking_id' => (int) $b['id'], 'vars' => ['minutos' => $lead], 'dedupe' => 'booking.reminder:'.$b['id'], 'expires_at' => $b['ends_at']]);
        }
        $end = max(5, (int) $s['ending_minutes']);
        foreach ($this->all("SELECT id,ends_at FROM bh_cowork_bookings WHERE installation_id=? AND status='confirmed' AND starts_at<=? AND ends_at>? AND ends_at<=DATE_ADD(?,INTERVAL ? MINUTE)", [$iid, $nowS, $nowS, $nowS, $end]) as $b) {
            $r['ending'] += $this->emit('booking.ending_soon', ['booking_id' => (int) $b['id'], 'vars' => ['minutos' => $end], 'dedupe' => 'booking.ending:'.$b['id'], 'expires_at' => $b['ends_at']]);
        }
        foreach ($this->all("SELECT id FROM bh_cowork_bookings WHERE installation_id=? AND status IN ('confirmed','completed') AND ends_at<=? AND ends_at>DATE_SUB(?,INTERVAL 30 MINUTE)", [$iid, $nowS, $nowS]) as $b) {
            $r['ended'] += $this->emit('booking.ended', ['booking_id' => (int) $b['id'], 'dedupe' => 'booking.ended:'.$b['id'], 'expires_at' => $now->modify('+2 hours')->format('Y-m-d H:i:s')]);
        }
        if (!empty($s['auto_complete_bookings'])) $r['completed'] = $this->exec("UPDATE bh_cowork_bookings SET status='completed' WHERE installation_id=? AND status='confirmed' AND ends_at<DATE_SUB(?,INTERVAL 1 HOUR)", [$iid, $nowS]);

        // Tareas diarias (una vez al día, a partir de la hora del resumen del staff).
        if ((int) $now->format('G') >= (int) $s['staff_summary_hour']) {
            $day = $now->format('Y-m-d');
            foreach ($this->all("SELECT id FROM bh_cowork_invoices WHERE installation_id=? AND status IN ('issued','partially_paid') AND due_date<?", [$iid, $day]) as $i) {
                // Un aviso por semana mientras siga vencida.
                $r['daily'] += $this->emit('invoice.overdue', ['invoice_id' => (int) $i['id'], 'dedupe' => 'invoice.overdue:'.$i['id'].':'.$now->format('o-W')]);
            }
            foreach ($this->all("SELECT id FROM bh_cowork_contracts WHERE installation_id=? AND status='active' AND ends_on=DATE_ADD(?,INTERVAL 7 DAY)", [$iid, $day]) as $k) {
                $r['daily'] += $this->emit('contract.ending', ['contract_id' => (int) $k['id'], 'dedupe' => 'contract.ending:'.$k['id']]);
            }
            $r['daily'] += $this->emit('staff.daily_summary', ['vars' => ['resumen' => $this->dailySummary($day), 'fecha' => CoworkService::fmtDay($day)], 'dedupe' => 'staff.summary:'.$day]);
        }
        $r['dispatch'] = $this->dispatch();
        return $r;
    }

    public function dailySummary(string $day): string
    {
        $iid = $this->installationId();
        $bookings = (int) ($this->one("SELECT COUNT(*) n FROM bh_cowork_bookings WHERE installation_id=? AND status IN ('confirmed','completed') AND DATE(starts_at)=?", [$iid, $day])['n'] ?? 0);
        $first = $this->one("SELECT b.starts_at,a.name FROM bh_cowork_bookings b JOIN bh_areas a ON a.id=b.area_id WHERE b.installation_id=? AND b.status='confirmed' AND DATE(b.starts_at)=? ORDER BY b.starts_at LIMIT 1", [$iid, $day]);
        $overdue = $this->one("SELECT COUNT(*) n,COALESCE(SUM(total-paid_amount),0) s FROM bh_cowork_invoices WHERE installation_id=? AND status IN ('issued','partially_paid') AND due_date<?", [$iid, $day]);
        $drafts = (int) ($this->one("SELECT COUNT(*) n FROM bh_cowork_invoices WHERE installation_id=? AND status='draft'", [$iid])['n'] ?? 0);
        $ending = (int) ($this->one("SELECT COUNT(*) n FROM bh_cowork_contracts WHERE installation_id=? AND status='active' AND ends_on BETWEEN ? AND DATE_ADD(?,INTERVAL 15 DAY)", [$iid, $day, $day])['n'] ?? 0);
        $parts = ['Hoy hay '.$bookings.' reserva(s)'.($first ? ', la primera a las '.date('H:i', strtotime((string) $first['starts_at'])).' en '.$first['name'] : '').'.'];
        if ((int) $overdue['n'] > 0) $parts[] = (int) $overdue['n'].' factura(s) vencida(s) por '.CoworkService::fmtMoney($overdue['s'], (string) $this->settings()['currency']).'.';
        if ($drafts > 0) $parts[] = $drafts.' factura(s) en borrador por emitir.';
        if ($ending > 0) $parts[] = $ending.' contrato(s) vencen en los próximos 15 días.';
        return implode(' ', $parts);
    }

    public function saveSettings(array $d): void
    {
        $this->exec('INSERT IGNORE INTO bh_cowork_settings (installation_id) VALUES (?)', [$this->installationId()]);
        $this->exec('UPDATE bh_cowork_settings SET reminder_minutes=?,ending_minutes=?,low_hours_threshold=?,staff_summary_hour=?,auto_complete_bookings=? WHERE installation_id=?', [
            max(5, min(1440, (int) ($d['reminder_minutes'] ?? 30))), max(5, min(240, (int) ($d['ending_minutes'] ?? 10))), max(0, min(100, round((float) str_replace(',', '.', (string) ($d['low_hours_threshold'] ?? 2)), 2))), max(0, min(23, (int) ($d['staff_summary_hour'] ?? 7))), !empty($d['auto_complete_bookings']) ? 1 : 0, $this->installationId(),
        ]);
    }
}

/**
 * Puerta de salida de WhatsApp. En esta versión no hay proveedor conectado: la siguiente
 * entrega implementará Evolution API (u otro) devolviendo una instancia desde fromSettings().
 */
final class CoworkWhatsAppGateway
{
    public static function fromSettings(array $settings): ?self
    {
        return null;
    }

    public function send(string $phone, string $text): string
    {
        throw new RuntimeException('Proveedor de WhatsApp no configurado.');
    }
}
