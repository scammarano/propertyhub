<?php
declare(strict_types=1);

/**
 * Mi Espacio: portal de los miembros de clientes Cowork.
 * Cuentas locales de tipo cowork_member, reservas propias de salas, QR de acceso,
 * PIN, horas de sala y facturas (para titulares, administradores y facturación).
 */
final class CoworkPortalService
{
    public function __construct(private readonly PDO $pdo, private readonly CoworkService $cowork)
    {
    }

    private function one(string $sql, array $params = []): ?array
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    private function all(string $sql, array $params = []): array
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function iid(): int
    {
        return $this->cowork->installationId();
    }

    // ------------------------------------------------------------------ cuentas

    /** Estado de la cuenta Mi Espacio por persona (para la ficha del cliente). */
    public function accounts(array $personIds): array
    {
        $personIds = array_values(array_filter(array_map('intval', $personIds)));
        if (!$personIds) return [];
        $rows = $this->all('SELECT u.person_id,u.id,u.user_type,u.status,u.last_login_at,(SELECT MAX(ai.created_at) FROM bh_account_invitations ai WHERE ai.local_user_id=u.id) invited_at FROM bh_local_users u WHERE u.installation_id=? AND u.person_id IN ('.implode(',', $personIds).')', [$this->iid()]);
        $out = [];
        foreach ($rows as $r) $out[(int) $r['person_id']] = $r;
        return $out;
    }

    /**
     * Crea o reactiva la cuenta Mi Espacio de un miembro y genera el enlace de activación (48 h).
     * Lo envía por correo si el correo saliente está configurado; el enlace también se devuelve
     * para compartirlo por WhatsApp.
     * @return array{link:string,emailed:bool,email:string,name:string}
     */
    public function inviteMember(int $personId, ?int $createdBy = null): array
    {
        $member = $this->one("SELECT m.id FROM bh_cowork_client_members m JOIN bh_cowork_clients c ON c.id=m.client_id WHERE m.installation_id=? AND m.person_id=? AND m.status='active' AND c.status IN ('active','prospect') LIMIT 1", [$this->iid(), $personId]);
        if (!$member) throw new RuntimeException('La persona no es miembro activo de ningún cliente.');
        $p = $this->one('SELECT id,display_name,email FROM bh_people WHERE id=? AND installation_id=?', [$personId, $this->iid()]);
        if (!$p) throw new RuntimeException('La persona no existe.');
        $email = strtolower(trim((string) $p['email']));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) throw new RuntimeException('El miembro necesita un correo válido para entrar a Mi Espacio.');
        $user = $this->one('SELECT id,user_type,status FROM bh_local_users WHERE installation_id=? AND (person_id=? OR LOWER(email)=?) ORDER BY person_id=? DESC LIMIT 1', [$this->iid(), $personId, $email, $personId]);
        if ($user && !in_array($user['user_type'], ['cowork_member'], true)) throw new RuntimeException('Esta persona ya tiene una cuenta de tipo '.$user['user_type'].' en el Node.');
        if ($user && in_array($user['status'], ['blocked', 'revoked'], true)) throw new RuntimeException('La cuenta está bloqueada. Desbloquéela antes de invitar.');
        if (!$user) {
            $this->pdo->prepare("INSERT INTO bh_local_users (installation_id,person_id,email,username,password_hash,user_type,status) VALUES (?,?,?,NULL,NULL,'cowork_member','pending')")->execute([$this->iid(), $personId, $email]);
            $userId = (int) $this->pdo->lastInsertId();
        } else {
            $userId = (int) $user['id'];
            $this->pdo->prepare('UPDATE bh_local_users SET email=?,person_id=? WHERE id=?')->execute([$email, $personId, $userId]);
        }
        $this->pdo->prepare("UPDATE bh_account_invitations SET status='revoked' WHERE installation_id=? AND person_id=? AND status IN ('pending','sent')")->execute([$this->iid(), $personId]);
        $raw = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $this->pdo->prepare("INSERT INTO bh_account_invitations (installation_id,person_id,local_user_id,email,token_hash,expires_at,status,sent_at,created_by_local_user_id) VALUES (?,?,?,?,?,DATE_ADD(NOW(),INTERVAL 48 HOUR),'sent',NOW(),?)")
            ->execute([$this->iid(), $personId, $userId, $email, hash('sha256', $raw), $createdBy]);
        $link = ResidentSecurityService::absoluteUrl('accept-invitation', ['token' => $raw]);
        $brand = NodeEdition::info()['brand_name'];
        $emailed = false;
        try {
            $html = '<h2>Bienvenido a '.htmlspecialchars((string) config('app.instance_name'), ENT_QUOTES, 'UTF-8').'</h2><p>Hola '.htmlspecialchars((string) $p['display_name'], ENT_QUOTES, 'UTF-8').'.</p><p>Ya puedes usar <strong>Mi Espacio</strong> para reservar salas, ver tu QR de acceso y tus horas disponibles. Crea tu contraseña aquí:</p><p><a href="'.htmlspecialchars($link, ENT_QUOTES, 'UTF-8').'">Activar mi cuenta</a></p><p>El enlace vence en 48 horas y solo puede usarse una vez.</p>';
            $emailed = (new ResidentSecurityService())->sendMail($email, 'Tu acceso a Mi Espacio · '.$brand, $html);
        } catch (Throwable $e) {
            $emailed = false;
        }
        return ['link' => $link, 'emailed' => $emailed, 'email' => $email, 'name' => (string) $p['display_name']];
    }

    public function setAccountStatus(int $personId, bool $active): void
    {
        $this->pdo->prepare("UPDATE bh_local_users SET status=IF(?,IF(password_hash IS NULL,'pending','active'),'blocked') WHERE installation_id=? AND person_id=? AND user_type='cowork_member'")->execute([$active ? 1 : 0, $this->iid(), $personId]);
    }

    // ------------------------------------------------------------------ contexto del miembro

    /** Clientes de los que la persona es miembro activo. */
    public function memberships(int $personId): array
    {
        return $this->all("SELECT m.client_id,m.member_role,m.can_book_rooms,c.display_name client_name,c.client_type,c.status client_status FROM bh_cowork_client_members m JOIN bh_cowork_clients c ON c.id=m.client_id WHERE m.installation_id=? AND m.person_id=? AND m.status='active' AND c.status='active' ORDER BY c.display_name", [$this->iid(), $personId]);
    }

    public function membership(int $personId, int $clientId): array
    {
        foreach ($this->memberships($personId) as $m) if ((int) $m['client_id'] === $clientId) return $m;
        throw new RuntimeException('No eres miembro activo de ese cliente.');
    }

    public static function canSeeBilling(array $membership): bool
    {
        return in_array($membership['member_role'], ['owner', 'admin', 'billing'], true);
    }

    public function home(int $personId): array
    {
        $memberships = $this->memberships($personId);
        $access = new CoworkAccessService($this->pdo);
        $clients = [];
        foreach ($memberships as $m) {
            $cid = (int) $m['client_id'];
            $clients[] = $m + [
                'room_hours' => $this->cowork->roomHoursBalance($cid),
                'contracts' => array_values(array_filter($this->cowork->contracts(['client_id' => $cid, 'status' => 'active']), static fn($k) => true)),
                'balance_due' => self::canSeeBilling($m) ? (float) ($this->one("SELECT COALESCE(SUM(total-paid_amount),0) n FROM bh_cowork_invoices WHERE installation_id=? AND client_id=? AND status IN ('issued','partially_paid')", [$this->iid(), $cid])['n'] ?? 0) : null,
            ];
        }
        $identity = $access->enabled() ? $access->identity($personId) : null;
        $window = $access->enabled() ? $access->todayWindow($personId) : null;
        $pass = $this->one("SELECT * FROM bh_cowork_day_passes WHERE installation_id=? AND person_id=? AND pass_date=CURDATE()", [$this->iid(), $personId]);
        return [
            'clients' => $clients,
            'upcoming' => $this->bookings($personId, true),
            'identity' => $identity,
            'today_window' => $window ? ['start' => $window['start']->format('H:i'), 'end' => $window['end']->format('H:i'), 'contract' => $window['contract']['contract_number']] : null,
            'day_pass' => $pass,
            'day_pass_credentials' => $pass ? $access->credentials('day_pass', (int) $pass['id']) : [],
            'member_qr' => $access->enabled() ? $access->memberQr($personId) : null,
            'openable' => $access->openableDoors($personId),
            'access_enabled' => $access->enabled(),
        ];
    }

    /** Reservas del miembro: las propias y, para titulares/administradores, las de su cliente. */
    public function bookings(int $personId, bool $upcomingOnly = false, int $limit = 50): array
    {
        $adminClients = array_map(static fn($m) => (int) $m['client_id'], array_filter($this->memberships($personId), static fn($m) => in_array($m['member_role'], ['owner', 'admin'], true)));
        $where = '(b.person_id=?'.($adminClients ? ' OR b.client_id IN ('.implode(',', $adminClients).')' : '').')';
        $sql = 'SELECT b.id,b.booking_code,b.booking_kind,b.client_id,b.person_id,b.starts_at,b.ends_at,b.hours,b.credit_hours,b.billable_hours,b.amount,b.currency,b.status,b.access_status,b.access_error,b.source,a.name area_name,c.display_name client_name,p.display_name person_name FROM bh_cowork_bookings b JOIN bh_areas a ON a.id=b.area_id JOIN bh_cowork_clients c ON c.id=b.client_id LEFT JOIN bh_people p ON p.id=b.person_id WHERE b.installation_id=? AND '.$where;
        $sql .= $upcomingOnly ? " AND b.status='confirmed' AND b.ends_at>=NOW() ORDER BY b.starts_at" : ' ORDER BY b.starts_at DESC';
        return $this->all($sql.' LIMIT '.max(1, min(200, $limit)), [$this->iid(), $personId]);
    }

    private function ownBooking(int $personId, int $bookingId): array
    {
        foreach ($this->bookings($personId, false, 200) as $b) if ((int) $b['id'] === $bookingId) return $b;
        throw new RuntimeException('La reserva no existe o no te pertenece.');
    }

    public function quote(int $personId, array $input): array
    {
        return $this->cowork->quoteBooking($this->bookingData($personId, $input));
    }

    public function book(int $personId, array $input, ?int $localUserId): int
    {
        return $this->cowork->createBooking($this->bookingData($personId, $input), $localUserId, 'portal');
    }

    private function bookingData(int $personId, array $input): array
    {
        $clientId = (int) ($input['client_id'] ?? 0);
        $m = $this->membership($personId, $clientId);
        if (!(int) $m['can_book_rooms']) throw new RuntimeException('Tu cuenta no tiene permiso para reservar salas. Consulta con el titular.');
        $settings = $this->cowork->settings();
        $date = (string) ($input['date'] ?? '');
        $start = $date.' '.(string) ($input['start_time'] ?? '');
        $end = $date.' '.(string) ($input['end_time'] ?? '');
        $startTs = strtotime($start);
        $endTs = strtotime($end);
        if (!$startTs || !$endTs) throw new InvalidArgumentException('Indica fecha y horario.');
        if ($startTs < time() - 300) throw new RuntimeException('No se puede reservar en el pasado.');
        $maxDays = (int) ($settings['portal_booking_days_ahead'] ?? 30);
        if ($startTs > strtotime('+'.$maxDays.' days')) throw new RuntimeException('Solo puedes reservar con hasta '.$maxDays.' días de anticipación.');
        $maxHours = (float) ($settings['portal_max_booking_hours'] ?? 4);
        if ($maxHours > 0 && ($endTs - $startTs) / 3600 > $maxHours + 0.001) throw new RuntimeException('La reserva máxima desde Mi Espacio es de '.CoworkService::fmtHours($maxHours).'.');
        return [
            'booking_kind' => 'room',
            'client_id' => $clientId,
            'area_id' => (int) ($input['area_id'] ?? 0),
            'person_id' => $personId,
            'starts_at' => date('Y-m-d H:i', $startTs),
            'ends_at' => date('Y-m-d H:i', $endTs),
            'use_credits' => !array_key_exists('use_credits', $input) || !empty($input['use_credits']),
            'notes' => mb_substr(trim((string) ($input['notes'] ?? '')), 0, 200),
        ];
    }

    public function cancel(int $personId, int $bookingId, ?int $localUserId): void
    {
        $b = $this->ownBooking($personId, $bookingId);
        if ($b['status'] !== 'confirmed') throw new RuntimeException('La reserva ya no está activa.');
        $minutes = (int) ($this->cowork->settings()['portal_cancel_minutes'] ?? 60);
        if (strtotime((string) $b['starts_at']) - time() < $minutes * 60) throw new RuntimeException('Solo puedes cancelar hasta '.$minutes.' minutos antes del inicio. Contacta a la administración.');
        $this->cowork->cancelBooking($bookingId, $localUserId);
    }

    public function bookingQr(int $personId, int $bookingId): ?array
    {
        $this->ownBooking($personId, $bookingId);
        return (new CoworkAccessService($this->pdo))->qrFile('booking', $bookingId);
    }

    /** Credenciales por sistema de las reservas del miembro: [booking_id] => list. */
    public function bookingCredentials(array $bookingIds): array
    {
        $ids = array_values(array_filter(array_map('intval', $bookingIds)));
        if (!$ids) return [];
        $out = [];
        foreach ($this->all("SELECT * FROM bh_cowork_credentials WHERE installation_id=? AND owner_type='booking' AND owner_id IN (".implode(',', $ids).") AND status<>'revoked' ORDER BY FIELD(vendor,'unifi','zkteco')", [$this->iid()]) as $c) $out[(int) $c['owner_id']][] = $c;
        return $out;
    }

    public function invoices(int $personId): array
    {
        $clients = array_map(static fn($m) => (int) $m['client_id'], array_filter($this->memberships($personId), [self::class, 'canSeeBilling']));
        if (!$clients) return [];
        return $this->all("SELECT i.id,i.invoice_number,i.client_id,i.period_start,i.issue_date,i.due_date,i.total,i.paid_amount,i.currency,i.status,c.display_name client_name,(i.status IN ('issued','partially_paid') AND i.due_date<CURDATE()) overdue FROM bh_cowork_invoices i JOIN bh_cowork_clients c ON c.id=i.client_id WHERE i.installation_id=? AND i.status<>'draft' AND i.client_id IN (".implode(',', $clients).') ORDER BY i.issue_date DESC LIMIT 100', [$this->iid()]);
    }

    public function invoice(int $personId, int $invoiceId): array
    {
        foreach ($this->invoices($personId) as $i) if ((int) $i['id'] === $invoiceId) return $this->cowork->invoice($invoiceId);
        throw new RuntimeException('La factura no existe o no tienes acceso.');
    }
}
