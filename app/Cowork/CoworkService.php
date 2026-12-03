<?php
declare(strict_types=1);

/**
 * Módulo Cowork de la edición Cowork del Property Node.
 *
 * - Clientes: empresa o persona, con miembros (personas del Node). No son residentes.
 * - Tarifas y contratos: alquiler mensual, por día o por hora; oficina privada, puesto fijo,
 *   puesto flexible u oficina virtual.
 * - Horas de sala: bolsas con vencimiento. Se ganan con la mensualidad (horas incluidas)
 *   o con las horas de oficina alquiladas (proporción del contrato). Las reservas de sala
 *   consumen primero las bolsas que vencen antes; el excedente se cobra.
 * - Facturación manual: borradores por período, líneas extra, emisión, anulación y pagos registrados.
 */
final class CoworkService
{
    public const RENTAL_MODES = ['monthly' => 'Mensual', 'daily' => 'Por día', 'hourly' => 'Por hora'];
    public const SPACE_KINDS = ['private_office' => 'Oficina privada', 'dedicated_desk' => 'Puesto fijo', 'hot_desk' => 'Puesto flexible', 'virtual_office' => 'Oficina virtual'];
    public const CLIENT_TYPES = ['company' => 'Empresa', 'individual' => 'Persona'];
    public const CLIENT_STATUS = ['prospect' => 'Prospecto', 'active' => 'Activo', 'suspended' => 'Suspendido', 'inactive' => 'Inactivo'];
    public const MEMBER_ROLES = ['owner' => 'Titular', 'admin' => 'Administrador', 'member' => 'Miembro', 'billing' => 'Facturación'];
    public const CONTRACT_STATUS = ['draft' => 'Borrador', 'active' => 'Activo', 'suspended' => 'Suspendido', 'ended' => 'Finalizado', 'cancelled' => 'Cancelado'];
    public const BOOKING_STATUS = ['confirmed' => 'Confirmada', 'completed' => 'Completada', 'cancelled' => 'Cancelada', 'no_show' => 'No asistió'];
    public const INVOICE_STATUS = ['draft' => 'Borrador', 'issued' => 'Emitida', 'partially_paid' => 'Pago parcial', 'paid' => 'Pagada', 'void' => 'Anulada'];
    public const PAYMENT_METHODS = ['transfer' => 'Transferencia', 'pago_movil' => 'Pago móvil', 'zelle' => 'Zelle', 'cash' => 'Efectivo', 'card' => 'Tarjeta', 'other' => 'Otro'];

    private ?int $installationId = null;

    /** Avisos no bloqueantes (p. ej. acceso UniFi) para mostrar al usuario. */
    public array $notices = [];

    public function __construct(private readonly PDO $pdo)
    {
    }

    /** Ejecuta una acción secundaria (acceso, mensajería) sin bloquear la operación principal. */
    private function sideEffect(string $label, callable $fn): void
    {
        try {
            $msg = $fn();
            if (is_string($msg) && $msg !== '') $this->notices[] = $msg;
        } catch (Throwable $e) {
            $this->notices[] = $label.': '.$e->getMessage();
            if (class_exists('ErrorReporter')) ErrorReporter::report($e, ['operation' => 'cowork_side_effect', 'label' => $label]);
            // En la web, el aviso llega al usuario sin bloquear la operación principal.
            if (PHP_SAPI !== 'cli' && function_exists('flash') && session_status() === PHP_SESSION_ACTIVE) flash('warning', $label.': '.$e->getMessage());
        }
    }

    /** Emite un evento de mensajería sin bloquear la operación. */
    private function notify(string $event, array $ctx): void
    {
        if (!class_exists('CoworkMessagingService')) return;
        $this->sideEffect('Mensajería', function () use ($event, $ctx) {
            (new CoworkMessagingService($this->pdo))->emit($event, $ctx);
            return '';
        });
    }

    private function access(): CoworkAccessService
    {
        return new CoworkAccessService($this->pdo);
    }

    private function accessSyncPeople(array $personIds): void
    {
        foreach (array_unique(array_filter(array_map('intval', $personIds))) as $pid) {
            $this->sideEffect('UniFi', function () use ($pid) {
                $r = $this->access()->syncPerson($pid);
                return in_array($r['status'], ['error'], true) ? $r['message'] : '';
            });
        }
    }

    private function clientPersonIds(int $clientId): array
    {
        return array_column($this->all('SELECT person_id FROM bh_cowork_client_members WHERE client_id=? AND installation_id=?', [$clientId, $this->installationId()]), 'person_id');
    }

    public function installationId(): int
    {
        if ($this->installationId !== null) return $this->installationId;
        $stmt = $this->pdo->prepare('SELECT id FROM bh_installations WHERE public_uuid=? LIMIT 1');
        $stmt->execute([(string) config('deployment.installation_uuid')]);
        $id = (int) $stmt->fetchColumn();
        if ($id < 1) throw new RuntimeException('No se encontró la instalación local.');
        return $this->installationId = $id;
    }

    // ------------------------------------------------------------------ utilidades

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

    private function exec(string $sql, array $params = []): int
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->rowCount();
    }

    private function transaction(callable $fn): mixed
    {
        $own = !$this->pdo->inTransaction();
        if ($own) $this->pdo->beginTransaction();
        try {
            $result = $fn();
            if ($own) $this->pdo->commit();
            return $result;
        } catch (Throwable $e) {
            if ($own && $this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }

    private static function money(mixed $value): float
    {
        return round((float) str_replace(',', '.', (string) $value), 2);
    }

    private static function hours(mixed $value): float
    {
        return round((float) str_replace(',', '.', (string) $value), 2);
    }

    private static function date(?string $value, bool $required = true, string $label = 'fecha'): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            if ($required) throw new InvalidArgumentException('Indique la '.$label.'.');
            return null;
        }
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if (!$d || $d->format('Y-m-d') !== $value) throw new InvalidArgumentException('La '.$label.' no es válida.');
        return $value;
    }

    private static function dateTime(string $value, string $label): DateTimeImmutable
    {
        $value = str_replace('T', ' ', trim($value));
        foreach (['Y-m-d H:i:s', 'Y-m-d H:i'] as $format) {
            $d = DateTimeImmutable::createFromFormat('!'.$format, $value);
            if ($d && $d->format($format) === $value) return $d;
        }
        throw new InvalidArgumentException('La '.$label.' no es válida.');
    }

    private static function time(?string $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') return null;
        if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $value)) throw new InvalidArgumentException('Hora no válida: '.$value);
        return strlen($value) === 5 ? $value.':00' : $value;
    }

    private static function days(mixed $value): string
    {
        $days = array_values(array_unique(array_filter(array_map('intval', is_array($value) ? $value : explode(',', (string) $value)), static fn(int $d): bool => $d >= 1 && $d <= 7)));
        sort($days);
        return $days === [] ? '1,2,3,4,5' : implode(',', $days);
    }

    private static function enum(string $value, array $allowed, string $label): string
    {
        if (!array_key_exists($value, $allowed)) throw new InvalidArgumentException($label.' no válido.');
        return $value;
    }

    private static function currency(string $value): string
    {
        $value = strtoupper(trim($value));
        if (!preg_match('/^[A-Z]{3}$/', $value)) throw new InvalidArgumentException('Moneda no válida.');
        return $value;
    }

    private function nextCode(string $table, string $column, string $prefix, int $pad = 4): string
    {
        $stmt = $this->pdo->prepare("SELECT {$column} FROM {$table} WHERE installation_id=? AND {$column} LIKE ? ORDER BY LENGTH({$column}) DESC, {$column} DESC LIMIT 1");
        $stmt->execute([$this->installationId(), $prefix.'%']);
        $last = (string) $stmt->fetchColumn();
        $n = $last !== '' ? ((int) substr($last, strlen($prefix))) + 1 : 1;
        return $prefix.str_pad((string) $n, $pad, '0', STR_PAD_LEFT);
    }

    // ------------------------------------------------------------------ configuración

    public function settings(): array
    {
        $row = $this->one('SELECT * FROM bh_cowork_settings WHERE installation_id=?', [$this->installationId()]);
        return ($row ?? ['installation_id' => $this->installationId(), 'currency' => 'USD', 'tax_label' => 'IVA', 'tax_rate' => '0.000', 'invoice_prefix' => 'CW', 'invoice_due_days' => 5, 'room_hourly_rate' => '0.00'])
            + ['access_margin_minutes' => 15, 'booking_qr_enabled' => 1, 'member_sync_enabled' => 1, 'member_pin_enabled' => 1, 'portal_cancel_minutes' => 60, 'portal_max_booking_hours' => '4.00', 'portal_booking_days_ahead' => 30, 'zk_host_pin' => null, 'zk_dept_code' => null, 'card_number_digits' => 8];
    }

    public function saveAccessSettings(array $data): array
    {
        $this->exec('INSERT IGNORE INTO bh_cowork_settings (installation_id) VALUES (?)', [$this->installationId()]);
        $zkHost = trim((string) ($data['zk_host_pin'] ?? ''));
        $zkDept = trim((string) ($data['zk_dept_code'] ?? ''));
        foreach ([$zkHost, $zkDept] as $v) if ($v !== '' && !preg_match('/^[A-Za-z0-9_-]{1,30}$/', $v)) throw new InvalidArgumentException('Código ZKBio no válido: '.$v);
        $this->exec('UPDATE bh_cowork_settings SET zk_host_pin=?,zk_dept_code=?,card_number_digits=? WHERE installation_id=?', [$zkHost !== '' ? $zkHost : null, $zkDept !== '' ? $zkDept : null, max(6, min(10, (int) ($data['card_number_digits'] ?? 8))), $this->installationId()]);
        $this->exec('UPDATE bh_cowork_settings SET access_margin_minutes=?,booking_qr_enabled=?,member_sync_enabled=?,member_pin_enabled=?,portal_cancel_minutes=?,portal_max_booking_hours=?,portal_booking_days_ahead=? WHERE installation_id=?', [
            max(0, min(120, (int) ($data['access_margin_minutes'] ?? 15))),
            !empty($data['booking_qr_enabled']) ? 1 : 0,
            !empty($data['member_sync_enabled']) ? 1 : 0,
            !empty($data['member_pin_enabled']) ? 1 : 0,
            max(0, min(1440, (int) ($data['portal_cancel_minutes'] ?? 60))),
            max(0, min(24, round((float) str_replace(',', '.', (string) ($data['portal_max_booking_hours'] ?? 4)), 2))),
            max(1, min(365, (int) ($data['portal_booking_days_ahead'] ?? 30))),
            $this->installationId(),
        ]);
        return $this->settings();
    }

    public function saveSettings(array $data): array
    {
        $prefix = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) ($data['invoice_prefix'] ?? 'CW')) ?: 'CW');
        $tax = (float) str_replace(',', '.', (string) ($data['tax_rate'] ?? 0));
        if ($tax < 0 || $tax > 100) throw new InvalidArgumentException('El impuesto debe estar entre 0 y 100 %.');
        $values = [
            self::currency((string) ($data['currency'] ?? 'USD')),
            mb_substr(trim((string) ($data['tax_label'] ?? 'IVA')) ?: 'IVA', 0, 30),
            $tax,
            substr($prefix, 0, 12),
            max(0, min(120, (int) ($data['invoice_due_days'] ?? 5))),
            max(0, self::money($data['room_hourly_rate'] ?? 0)),
        ];
        $this->exec('INSERT INTO bh_cowork_settings (installation_id,currency,tax_label,tax_rate,invoice_prefix,invoice_due_days,room_hourly_rate) VALUES (?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE currency=VALUES(currency),tax_label=VALUES(tax_label),tax_rate=VALUES(tax_rate),invoice_prefix=VALUES(invoice_prefix),invoice_due_days=VALUES(invoice_due_days),room_hourly_rate=VALUES(room_hourly_rate)', array_merge([$this->installationId()], $values));
        return $this->settings();
    }

    // ------------------------------------------------------------------ espacios

    /** Oficinas (área tipo office) y salas (áreas reservables que no son oficinas). */
    public function spaces(): array
    {
        $rows = $this->all("SELECT a.id,a.code,a.name,a.area_type,a.is_reservable,a.capacity,a.opening_time,a.closing_time,a.base_rate,a.status,
            (SELECT c.id FROM bh_cowork_contracts c WHERE c.area_id=a.id AND c.status='active' AND c.rental_mode='monthly' AND c.starts_on<=CURDATE() AND (c.ends_on IS NULL OR c.ends_on>=CURDATE()) LIMIT 1) occupied_contract_id
            FROM bh_areas a WHERE a.installation_id=? AND a.status='active' ORDER BY a.name", [$this->installationId()]);
        $offices = array_values(array_filter($rows, static fn(array $a): bool => $a['area_type'] === 'office'));
        $rooms = array_values(array_filter($rows, static fn(array $a): bool => $a['area_type'] !== 'office' && (int) $a['is_reservable'] === 1));
        return ['offices' => $offices, 'rooms' => $rooms];
    }

    private function area(int $id): array
    {
        $row = $this->one('SELECT * FROM bh_areas WHERE id=? AND installation_id=?', [$id, $this->installationId()]);
        if (!$row) throw new RuntimeException('El espacio no existe.');
        return $row;
    }

    // ------------------------------------------------------------------ clientes

    public function clients(array $filters = []): array
    {
        $where = ['c.installation_id=?'];
        $params = [$this->installationId()];
        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $where[] = '(c.display_name LIKE ? OR c.legal_name LIKE ? OR c.tax_id LIKE ? OR c.client_code LIKE ? OR c.email LIKE ?)';
            array_push($params, ...array_fill(0, 5, '%'.$search.'%'));
        }
        if (!empty($filters['status']) && isset(self::CLIENT_STATUS[$filters['status']])) { $where[] = 'c.status=?'; $params[] = $filters['status']; }
        if (!empty($filters['type']) && isset(self::CLIENT_TYPES[$filters['type']])) { $where[] = 'c.client_type=?'; $params[] = $filters['type']; }
        return $this->all('SELECT c.*,
            (SELECT COUNT(*) FROM bh_cowork_client_members m WHERE m.client_id=c.id AND m.status=\'active\') members,
            (SELECT COUNT(*) FROM bh_cowork_contracts k WHERE k.client_id=c.id AND k.status=\'active\') active_contracts,
            (SELECT COALESCE(SUM(i.total-i.paid_amount),0) FROM bh_cowork_invoices i WHERE i.client_id=c.id AND i.status IN (\'issued\',\'partially_paid\')) balance_due,
            (SELECT COALESCE(SUM(g.remaining_hours),0) FROM bh_cowork_credit_grants g WHERE g.client_id=c.id AND g.status=\'active\' AND (g.expires_at IS NULL OR g.expires_at>NOW())) room_hours
            FROM bh_cowork_clients c WHERE '.implode(' AND ', $where).' ORDER BY c.display_name', $params);
    }

    public function clientOptions(): array
    {
        return $this->all("SELECT id,client_code,display_name,client_type,status FROM bh_cowork_clients WHERE installation_id=? AND status IN ('active','prospect') ORDER BY display_name", [$this->installationId()]);
    }

    public function client(int $id): array
    {
        $row = $this->one('SELECT c.*,TRIM(CONCAT(COALESCE(p.first_name,\'\'),\' \',COALESCE(p.last_name,\'\'))) person_name FROM bh_cowork_clients c LEFT JOIN bh_people p ON p.id=c.person_id WHERE c.id=? AND c.installation_id=?', [$id, $this->installationId()]);
        if (!$row) throw new RuntimeException('El cliente no existe.');
        return $row;
    }

    public function saveClient(array $data, ?int $id = null, ?int $userId = null): int
    {
        $type = self::enum((string) ($data['client_type'] ?? 'company'), self::CLIENT_TYPES, 'Tipo de cliente');
        $name = trim((string) ($data['display_name'] ?? ''));
        if ($name === '') throw new InvalidArgumentException('Indique el nombre del cliente.');
        $email = trim((string) ($data['email'] ?? ''));
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('El correo no es válido.');
        $billing = trim((string) ($data['billing_email'] ?? ''));
        if ($billing !== '' && !filter_var($billing, FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('El correo de facturación no es válido.');
        $status = self::enum((string) ($data['status'] ?? 'active'), self::CLIENT_STATUS, 'Estado');
        $fields = [
            'client_type' => $type,
            'display_name' => mb_substr($name, 0, 190),
            'legal_name' => ($v = trim((string) ($data['legal_name'] ?? ''))) !== '' ? mb_substr($v, 0, 190) : null,
            'tax_id' => ($v = strtoupper(trim((string) ($data['tax_id'] ?? '')))) !== '' ? mb_substr($v, 0, 40) : null,
            'email' => $email !== '' ? $email : null,
            'billing_email' => $billing !== '' ? $billing : null,
            'phone' => ($v = trim((string) ($data['phone'] ?? ''))) !== '' ? mb_substr($v, 0, 50) : null,
            'address' => ($v = trim((string) ($data['address'] ?? ''))) !== '' ? mb_substr($v, 0, 255) : null,
            'status' => $status,
            'notes' => ($v = trim((string) ($data['notes'] ?? ''))) !== '' ? $v : null,
        ];
        $this->pendingSyncClient = null;
        $savedId = (int) $this->transaction(function () use ($fields, $id, $userId, $type) {
            if ($id !== null) {
                $current = $this->client($id);
                $sets = implode(',', array_map(static fn(string $k): string => $k.'=?', array_keys($fields)));
                $this->exec("UPDATE bh_cowork_clients SET {$sets} WHERE id=? AND installation_id=?", array_merge(array_values($fields), [$id, $this->installationId()]));
                if ($type === 'individual' && empty($current['person_id'])) $this->linkIndividualPerson($id, $fields, $userId);
                if ($current['status'] !== $fields['status']) $this->pendingSyncClient = $id;
                return $id;
            }
            $code = $this->nextCode('bh_cowork_clients', 'client_code', 'CL-');
            $cols = array_merge(['installation_id', 'client_code', 'created_by'], array_keys($fields));
            $this->exec('INSERT INTO bh_cowork_clients ('.implode(',', $cols).') VALUES ('.implode(',', array_fill(0, count($cols), '?')).')', array_merge([$this->installationId(), $code, $userId], array_values($fields)));
            $newId = (int) $this->pdo->lastInsertId();
            if ($type === 'individual') $this->linkIndividualPerson($newId, $fields, $userId);
            return $newId;
        });
        if ($this->pendingSyncClient !== null) $this->accessSyncPeople($this->clientPersonIds($this->pendingSyncClient));
        return $savedId;
    }

    private ?int $pendingSyncClient = null;

    /** Un cliente persona es también su propio miembro titular. */
    private function linkIndividualPerson(int $clientId, array $fields, ?int $userId): void
    {
        $parts = preg_split('/\s+/', trim((string) $fields['display_name']), 2) ?: [''];
        $personId = $this->createPerson($parts[0], $parts[1] ?? '', (string) ($fields['email'] ?? ''), (string) ($fields['phone'] ?? ''));
        $this->exec('UPDATE bh_cowork_clients SET person_id=? WHERE id=?', [$personId, $clientId]);
        $this->exec("INSERT IGNORE INTO bh_cowork_client_members (installation_id,client_id,person_id,member_role) VALUES (?,?,?,'owner')", [$this->installationId(), $clientId, $personId]);
    }

    private function createPerson(string $first, string $last, string $email, string $phone): int
    {
        $first = trim($first);
        $last = trim($last);
        if ($first === '') throw new InvalidArgumentException('Indique el nombre de la persona.');
        $email = trim($email);
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('El correo de la persona no es válido.');
        if ($email !== '') {
            $existing = $this->one('SELECT id FROM bh_people WHERE installation_id=? AND LOWER(email)=LOWER(?) LIMIT 1', [$this->installationId(), $email]);
            if ($existing) return (int) $existing['id'];
        }
        $this->exec("INSERT INTO bh_people (installation_id,public_uuid,person_kind,first_name,last_name,display_name,email,phone,status) VALUES (?,UUID(),'natural',?,?,?,?,?,'active')",
            [$this->installationId(), mb_substr($first, 0, 100), $last !== '' ? mb_substr($last, 0, 100) : null, mb_substr(trim($first.' '.$last), 0, 210), $email !== '' ? $email : null, trim($phone) !== '' ? mb_substr(trim($phone), 0, 50) : null]);
        return (int) $this->pdo->lastInsertId();
    }

    public function members(int $clientId): array
    {
        return $this->all('SELECT m.*,p.display_name,p.email,p.phone,p.document_number FROM bh_cowork_client_members m JOIN bh_people p ON p.id=m.person_id WHERE m.client_id=? AND m.installation_id=? ORDER BY m.status,FIELD(m.member_role,\'owner\',\'admin\',\'billing\',\'member\'),p.display_name', [$clientId, $this->installationId()]);
    }

    public function addMember(int $clientId, array $data): int
    {
        $this->client($clientId);
        $role = self::enum((string) ($data['member_role'] ?? 'member'), self::MEMBER_ROLES, 'Rol');
        $canBook = !empty($data['can_book_rooms']) ? 1 : 0;
        $personId = (int) $this->transaction(function () use ($clientId, $data, $role, $canBook) {
            $personId = (int) ($data['person_id'] ?? 0);
            if ($personId > 0) {
                if (!$this->one('SELECT id FROM bh_people WHERE id=? AND installation_id=?', [$personId, $this->installationId()])) throw new RuntimeException('La persona no existe.');
            } else {
                $personId = $this->createPerson((string) ($data['first_name'] ?? ''), (string) ($data['last_name'] ?? ''), (string) ($data['email'] ?? ''), (string) ($data['phone'] ?? ''));
            }
            $this->exec("INSERT INTO bh_cowork_client_members (installation_id,client_id,person_id,member_role,can_book_rooms,status) VALUES (?,?,?,?,?,'active') ON DUPLICATE KEY UPDATE member_role=VALUES(member_role),can_book_rooms=VALUES(can_book_rooms),status='active'",
                [$this->installationId(), $clientId, $personId, $role, $canBook]);
            return $personId;
        });
        $this->accessSyncPeople([$personId]);
        return $personId;
    }

    public function setMemberStatus(int $memberId, string $status): int
    {
        $status = $status === 'active' ? 'active' : 'inactive';
        $row = $this->one('SELECT client_id,person_id FROM bh_cowork_client_members WHERE id=? AND installation_id=?', [$memberId, $this->installationId()]);
        if (!$row) throw new RuntimeException('El miembro no existe.');
        $this->exec('UPDATE bh_cowork_client_members SET status=? WHERE id=?', [$status, $memberId]);
        $this->accessSyncPeople([(int) $row['person_id']]);
        return (int) $row['client_id'];
    }

    public function personOptions(): array
    {
        return $this->all("SELECT id,display_name,email FROM bh_people WHERE installation_id=? AND status='active' ORDER BY display_name LIMIT 1000", [$this->installationId()]);
    }

    // ------------------------------------------------------------------ tarifas

    public function plans(bool $onlyActive = false): array
    {
        return $this->all('SELECT p.*,(SELECT COUNT(*) FROM bh_cowork_contracts c WHERE c.plan_id=p.id AND c.status=\'active\') active_contracts FROM bh_cowork_plans p WHERE p.installation_id=?'.($onlyActive ? " AND p.status='active'" : '').' ORDER BY p.status,p.rental_mode,p.name', [$this->installationId()]);
    }

    public function plan(int $id): array
    {
        $row = $this->one('SELECT * FROM bh_cowork_plans WHERE id=? AND installation_id=?', [$id, $this->installationId()]);
        if (!$row) throw new RuntimeException('La tarifa no existe.');
        return $row;
    }

    public function savePlan(array $data, ?int $id = null): int
    {
        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '') throw new InvalidArgumentException('Indique el nombre de la tarifa.');
        $mode = self::enum((string) ($data['rental_mode'] ?? 'monthly'), self::RENTAL_MODES, 'Modo de alquiler');
        $price = self::money($data['price'] ?? 0);
        if ($price < 0) throw new InvalidArgumentException('El precio no puede ser negativo.');
        $included = max(0, self::hours($data['included_room_hours'] ?? 0));
        $ratio = max(0, round((float) str_replace(',', '.', (string) ($data['room_hours_ratio'] ?? 0)), 3));
        if ($ratio > 10) throw new InvalidArgumentException('La proporción de horas de sala no puede ser mayor a 10.');
        $fields = [
            'name' => mb_substr($name, 0, 160),
            'space_kind' => self::enum((string) ($data['space_kind'] ?? 'private_office'), self::SPACE_KINDS, 'Tipo de espacio'),
            'rental_mode' => $mode,
            'price' => $price,
            'currency' => self::currency((string) ($data['currency'] ?? $this->settings()['currency'])),
            'included_room_hours' => $mode === 'monthly' ? $included : 0,
            'room_hours_ratio' => $mode === 'monthly' ? 0 : $ratio,
            'room_credit_days' => max(1, min(365, (int) ($data['room_credit_days'] ?? 30))),
            'access_start' => self::time($data['access_start'] ?? null),
            'access_end' => self::time($data['access_end'] ?? null),
            'access_days' => self::days($data['access_days'] ?? '1,2,3,4,5'),
            'description' => ($v = trim((string) ($data['description'] ?? ''))) !== '' ? $v : null,
            'status' => ($data['status'] ?? 'active') === 'inactive' ? 'inactive' : 'active',
        ];
        if ($id !== null) {
            $this->plan($id);
            $sets = implode(',', array_map(static fn(string $k): string => $k.'=?', array_keys($fields)));
            $this->exec("UPDATE bh_cowork_plans SET {$sets} WHERE id=? AND installation_id=?", array_merge(array_values($fields), [$id, $this->installationId()]));
            return $id;
        }
        $code = strtoupper(preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($data['code'] ?? '')));
        if ($code === '') $code = $this->nextCode('bh_cowork_plans', 'code', 'TAR-', 3);
        if ($this->one('SELECT id FROM bh_cowork_plans WHERE installation_id=? AND code=?', [$this->installationId(), $code])) throw new RuntimeException('Ya existe una tarifa con ese código.');
        $cols = array_merge(['installation_id', 'code'], array_keys($fields));
        $this->exec('INSERT INTO bh_cowork_plans ('.implode(',', $cols).') VALUES ('.implode(',', array_fill(0, count($cols), '?')).')', array_merge([$this->installationId(), mb_substr($code, 0, 40)], array_values($fields)));
        return (int) $this->pdo->lastInsertId();
    }

    // ------------------------------------------------------------------ contratos

    public function contracts(array $filters = []): array
    {
        $where = ['k.installation_id=?'];
        $params = [$this->installationId()];
        if (!empty($filters['client_id'])) { $where[] = 'k.client_id=?'; $params[] = (int) $filters['client_id']; }
        if (!empty($filters['status']) && isset(self::CONTRACT_STATUS[$filters['status']])) { $where[] = 'k.status=?'; $params[] = $filters['status']; }
        if (!empty($filters['mode']) && isset(self::RENTAL_MODES[$filters['mode']])) { $where[] = 'k.rental_mode=?'; $params[] = $filters['mode']; }
        return $this->all('SELECT k.*,c.display_name client_name,c.client_code,p.name plan_name,a.name area_name,a.code area_code FROM bh_cowork_contracts k JOIN bh_cowork_clients c ON c.id=k.client_id LEFT JOIN bh_cowork_plans p ON p.id=k.plan_id LEFT JOIN bh_areas a ON a.id=k.area_id WHERE '.implode(' AND ', $where).' ORDER BY FIELD(k.status,\'active\',\'draft\',\'suspended\',\'ended\',\'cancelled\'),k.starts_on DESC', $params);
    }

    public function contract(int $id): array
    {
        $row = $this->one('SELECT k.*,c.display_name client_name,a.name area_name FROM bh_cowork_contracts k JOIN bh_cowork_clients c ON c.id=k.client_id LEFT JOIN bh_areas a ON a.id=k.area_id WHERE k.id=? AND k.installation_id=?', [$id, $this->installationId()]);
        if (!$row) throw new RuntimeException('El contrato no existe.');
        return $row;
    }

    public function createContract(array $data, ?int $userId = null): int
    {
        $client = $this->client((int) ($data['client_id'] ?? 0));
        if (in_array($client['status'], ['suspended', 'inactive'], true)) throw new RuntimeException('El cliente está '.mb_strtolower(self::CLIENT_STATUS[$client['status']]).'.');
        $plan = !empty($data['plan_id']) ? $this->plan((int) $data['plan_id']) : null;
        $pick = static fn(string $key, mixed $fallback) => (isset($data[$key]) && $data[$key] !== '') ? $data[$key] : ($plan[$key] ?? $fallback);
        $mode = self::enum((string) $pick('rental_mode', 'monthly'), self::RENTAL_MODES, 'Modo de alquiler');
        $kind = self::enum((string) $pick('space_kind', 'private_office'), self::SPACE_KINDS, 'Tipo de espacio');
        $start = self::date((string) ($data['starts_on'] ?? ''), true, 'fecha de inicio');
        $end = self::date((string) ($data['ends_on'] ?? ''), false, 'fecha de fin');
        if ($end !== null && $end < $start) throw new InvalidArgumentException('La fecha de fin es anterior al inicio.');
        $areaId = (int) ($data['area_id'] ?? 0);
        if ($areaId > 0) {
            $area = $this->area($areaId);
            if ($area['area_type'] !== 'office') throw new InvalidArgumentException('El contrato debe asignarse a un área de tipo Oficina.');
        } elseif ($kind === 'private_office' && $mode === 'monthly') {
            throw new InvalidArgumentException('Una oficina privada mensual necesita una oficina asignada.');
        }
        $price = self::money($pick('price', 0));
        if ($price < 0) throw new InvalidArgumentException('El precio no puede ser negativo.');
        $status = ($data['status'] ?? 'active') === 'draft' ? 'draft' : 'active';
        $fields = [
            'client_id' => (int) $client['id'],
            'plan_id' => $plan ? (int) $plan['id'] : null,
            'area_id' => $areaId > 0 ? $areaId : null,
            'space_kind' => $kind,
            'rental_mode' => $mode,
            'starts_on' => $start,
            'ends_on' => $end,
            'price' => $price,
            'currency' => self::currency((string) $pick('currency', $this->settings()['currency'])),
            'deposit' => max(0, self::money($data['deposit'] ?? 0)),
            'billing_day' => max(1, min(28, (int) ($data['billing_day'] ?? 1))),
            'included_room_hours' => $mode === 'monthly' ? max(0, self::hours($pick('included_room_hours', 0))) : 0,
            'room_hours_ratio' => $mode === 'monthly' ? 0 : max(0, min(10, round((float) str_replace(',', '.', (string) $pick('room_hours_ratio', 0)), 3))),
            'room_credit_days' => max(1, min(365, (int) $pick('room_credit_days', 30))),
            'access_start' => self::time((string) $pick('access_start', '')),
            'access_end' => self::time((string) $pick('access_end', '')),
            'access_days' => self::days($pick('access_days', '1,2,3,4,5')),
            'status' => $status,
            'notes' => ($v = trim((string) ($data['notes'] ?? ''))) !== '' ? $v : null,
        ];
        $contractId = (int) $this->transaction(function () use ($fields, $userId, $mode, $areaId, $start, $end, $status) {
            if ($areaId > 0 && $mode === 'monthly' && $status === 'active') $this->assertOfficeFree($areaId, $start, $end, null);
            $number = $this->nextCode('bh_cowork_contracts', 'contract_number', 'CT-'.substr($start, 0, 4).'-');
            $cols = array_merge(['installation_id', 'contract_number', 'created_by'], array_keys($fields));
            $this->exec('INSERT INTO bh_cowork_contracts ('.implode(',', $cols).') VALUES ('.implode(',', array_fill(0, count($cols), '?')).')', array_merge([$this->installationId(), $number, $userId], array_values($fields)));
            $id = (int) $this->pdo->lastInsertId();
            if ($status === 'active' && $mode === 'monthly') $this->grantMonthlyAllowance($id, date('Y-m'), $userId);
            if ($status === 'active') $this->exec("UPDATE bh_cowork_clients SET status='active' WHERE id=? AND status='prospect'", [$fields['client_id']]);
            return $id;
        });
        if ($mode === 'monthly') $this->accessSyncPeople($this->clientPersonIds((int) $fields['client_id']));
        return $contractId;
    }

    /** Una oficina no puede tener dos contratos mensuales activos que se solapen. */
    private function assertOfficeFree(int $areaId, string $start, ?string $end, ?int $exceptContractId): void
    {
        $row = $this->one("SELECT k.contract_number,c.display_name FROM bh_cowork_contracts k JOIN bh_cowork_clients c ON c.id=k.client_id WHERE k.installation_id=? AND k.area_id=? AND k.rental_mode='monthly' AND k.status='active' AND k.id<>? AND k.starts_on<=COALESCE(?, '9999-12-31') AND COALESCE(k.ends_on,'9999-12-31')>=? LIMIT 1",
            [$this->installationId(), $areaId, (int) $exceptContractId, $end, $start]);
        if ($row) throw new RuntimeException('La oficina ya está alquilada en esas fechas ('.$row['contract_number'].' · '.$row['display_name'].').');
    }

    public function setContractStatus(int $id, string $status, ?int $userId = null): void
    {
        $status = self::enum($status, self::CONTRACT_STATUS, 'Estado');
        $contract = $this->contract($id);
        $this->transaction(function () use ($contract, $status, $id, $userId) {
            if ($status === 'active' && $contract['status'] !== 'active' && $contract['area_id'] && $contract['rental_mode'] === 'monthly') {
                $this->assertOfficeFree((int) $contract['area_id'], (string) $contract['starts_on'], $contract['ends_on'], $id);
            }
            $extra = '';
            $params = [$status];
            if (in_array($status, ['ended', 'cancelled'], true) && (empty($contract['ends_on']) || $contract['ends_on'] > date('Y-m-d'))) { $extra = ',ends_on=?'; $params[] = date('Y-m-d'); }
            $params[] = $id;
            $this->exec("UPDATE bh_cowork_contracts SET status=?{$extra} WHERE id=?", $params);
            if ($status === 'active' && $contract['rental_mode'] === 'monthly') $this->grantMonthlyAllowance($id, date('Y-m'), $userId);
        });
        if ($contract['rental_mode'] === 'monthly') $this->accessSyncPeople($this->clientPersonIds((int) $contract['client_id']));
    }

    // ------------------------------------------------------------------ horas de sala

    public function roomHoursBalance(int $clientId, ?string $at = null): float
    {
        $stmt = $this->pdo->prepare("SELECT COALESCE(SUM(remaining_hours),0) FROM bh_cowork_credit_grants WHERE installation_id=? AND client_id=? AND status='active' AND remaining_hours>0 AND (expires_at IS NULL OR expires_at>=?)");
        $stmt->execute([$this->installationId(), $clientId, $at ?? date('Y-m-d H:i:s')]);
        return round((float) $stmt->fetchColumn(), 2);
    }

    public function creditGrants(int $clientId): array
    {
        return $this->all('SELECT g.*,k.contract_number,b.booking_code FROM bh_cowork_credit_grants g LEFT JOIN bh_cowork_contracts k ON k.id=g.contract_id LEFT JOIN bh_cowork_bookings b ON b.id=g.booking_id WHERE g.installation_id=? AND g.client_id=? ORDER BY g.created_at DESC LIMIT 100', [$this->installationId(), $clientId]);
    }

    public function creditMovements(int $clientId): array
    {
        return $this->all('SELECT m.*,b.booking_code FROM bh_cowork_credit_movements m LEFT JOIN bh_cowork_bookings b ON b.id=m.booking_id WHERE m.installation_id=? AND m.client_id=? ORDER BY m.id DESC LIMIT 100', [$this->installationId(), $clientId]);
    }

    private function addGrant(int $clientId, ?int $contractId, string $source, float $hours, ?string $expiresAt, ?string $periodKey, ?int $bookingId, ?string $notes, ?int $userId): ?int
    {
        if ($hours <= 0) return null;
        $stmt = $this->pdo->prepare('INSERT IGNORE INTO bh_cowork_credit_grants (installation_id,client_id,contract_id,source,period_key,booking_id,hours,remaining_hours,expires_at,notes,created_by) VALUES (?,?,?,?,?,?,?,?,?,?,?)');
        $stmt->execute([$this->installationId(), $clientId, $contractId, $source, $periodKey, $bookingId, $hours, $hours, $expiresAt, $notes, $userId]);
        if ($stmt->rowCount() < 1) return null;
        $grantId = (int) $this->pdo->lastInsertId();
        $this->exec("INSERT INTO bh_cowork_credit_movements (installation_id,client_id,grant_id,booking_id,movement_type,hours,notes,created_by) VALUES (?,?,?,?,'grant',?,?,?)", [$this->installationId(), $clientId, $grantId, $bookingId, $hours, $notes, $userId]);
        return $grantId;
    }

    /** Horas incluidas de la mensualidad para un período (YYYY-MM). Idempotente. */
    public function grantMonthlyAllowance(int $contractId, string $periodKey, ?int $userId = null): ?int
    {
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $periodKey)) throw new InvalidArgumentException('Período no válido.');
        $c = $this->contract($contractId);
        if ($c['status'] !== 'active' || $c['rental_mode'] !== 'monthly' || (float) $c['included_room_hours'] <= 0) return null;
        $periodStart = $periodKey.'-01';
        $periodEnd = date('Y-m-t', strtotime($periodStart));
        if ($c['starts_on'] > $periodEnd || (!empty($c['ends_on']) && $c['ends_on'] < $periodStart)) return null;
        return $this->addGrant((int) $c['client_id'], $contractId, 'monthly_allowance', (float) $c['included_room_hours'], $periodEnd.' 23:59:59', $periodKey, null, 'Horas incluidas '.$periodKey.' · '.$c['contract_number'], $userId);
    }

    public function grantMonthlyAllowances(string $periodKey, ?int $userId = null): int
    {
        $count = 0;
        foreach ($this->all("SELECT id FROM bh_cowork_contracts WHERE installation_id=? AND status='active' AND rental_mode='monthly' AND included_room_hours>0", [$this->installationId()]) as $row) {
            if ($this->grantMonthlyAllowance((int) $row['id'], $periodKey, $userId) !== null) $count++;
        }
        return $count;
    }

    /** Ajuste manual: positivo crea una bolsa; negativo descuenta de las bolsas vigentes. */
    public function adjustRoomHours(int $clientId, float $hours, ?string $expiresOn, string $notes, ?int $userId = null): void
    {
        $this->client($clientId);
        $hours = round($hours, 2);
        if ($hours == 0.0) throw new InvalidArgumentException('Indique las horas a ajustar.');
        $notes = trim($notes) !== '' ? mb_substr(trim($notes), 0, 255) : 'Ajuste manual';
        $this->transaction(function () use ($clientId, $hours, $expiresOn, $notes, $userId) {
            if ($hours > 0) {
                $expires = self::date($expiresOn, false, 'fecha de vencimiento');
                $this->addGrant($clientId, null, 'manual', $hours, $expires !== null ? $expires.' 23:59:59' : null, null, null, $notes, $userId);
                return;
            }
            $needed = -$hours;
            if ($this->roomHoursBalance($clientId) + 0.001 < $needed) throw new RuntimeException('El cliente no tiene suficientes horas de sala vigentes.');
            foreach ($this->allocate($clientId, $needed, date('Y-m-d H:i:s')) as $grantId => $taken) {
                $this->exec("INSERT INTO bh_cowork_credit_movements (installation_id,client_id,grant_id,movement_type,hours,notes,created_by) VALUES (?,?,?,'adjust',?,?,?)", [$this->installationId(), $clientId, $grantId, -$taken, $notes, $userId]);
            }
        });
    }

    /**
     * Descuenta horas de las bolsas vigentes a la fecha indicada, primero las que vencen antes.
     * @return array<int,float> grant_id => horas tomadas
     */
    private function allocate(int $clientId, float $hours, string $at): array
    {
        $grants = $this->all("SELECT id,remaining_hours FROM bh_cowork_credit_grants WHERE installation_id=? AND client_id=? AND status='active' AND remaining_hours>0 AND (expires_at IS NULL OR expires_at>=?) ORDER BY expires_at IS NULL, expires_at, id FOR UPDATE", [$this->installationId(), $clientId, $at]);
        $taken = [];
        $left = round($hours, 2);
        foreach ($grants as $g) {
            if ($left <= 0) break;
            $take = round(min($left, (float) $g['remaining_hours']), 2);
            if ($take <= 0) continue;
            $this->exec('UPDATE bh_cowork_credit_grants SET remaining_hours=remaining_hours-? WHERE id=?', [$take, (int) $g['id']]);
            $taken[(int) $g['id']] = $take;
            $left = round($left - $take, 2);
        }
        return $taken;
    }

    // ------------------------------------------------------------------ reservas

    public function bookings(array $filters = []): array
    {
        $where = ['b.installation_id=?'];
        $params = [$this->installationId()];
        if (!empty($filters['from'])) { $where[] = 'b.ends_at>=?'; $params[] = $filters['from'].' 00:00:00'; }
        if (!empty($filters['to'])) { $where[] = 'b.starts_at<=?'; $params[] = $filters['to'].' 23:59:59'; }
        if (!empty($filters['client_id'])) { $where[] = 'b.client_id=?'; $params[] = (int) $filters['client_id']; }
        if (!empty($filters['area_id'])) { $where[] = 'b.area_id=?'; $params[] = (int) $filters['area_id']; }
        if (!empty($filters['kind']) && in_array($filters['kind'], ['office', 'room'], true)) { $where[] = 'b.booking_kind=?'; $params[] = $filters['kind']; }
        if (empty($filters['include_cancelled'])) $where[] = "b.status<>'cancelled'";
        return $this->all('SELECT b.*,c.display_name client_name,a.name area_name,p.display_name person_name,k.contract_number,k.rental_mode,i.invoice_number FROM bh_cowork_bookings b JOIN bh_cowork_clients c ON c.id=b.client_id JOIN bh_areas a ON a.id=b.area_id LEFT JOIN bh_people p ON p.id=b.person_id LEFT JOIN bh_cowork_contracts k ON k.id=b.contract_id LEFT JOIN bh_cowork_invoices i ON i.id=b.invoice_id WHERE '.implode(' AND ', $where).' ORDER BY b.starts_at LIMIT 500', $params);
    }

    public function booking(int $id): array
    {
        $row = $this->one('SELECT b.*,k.rental_mode,k.room_hours_ratio,k.room_credit_days FROM bh_cowork_bookings b LEFT JOIN bh_cowork_contracts k ON k.id=b.contract_id WHERE b.id=? AND b.installation_id=?', [$id, $this->installationId()]);
        if (!$row) throw new RuntimeException('La reserva no existe.');
        return $row;
    }

    /** Cotiza sin guardar: horas, horas de sala a usar, horas cobrables y monto. */
    public function quoteBooking(array $data): array
    {
        return $this->prepareBooking($data, false);
    }

    public function createBooking(array $data, ?int $userId = null, string $source = 'staff'): int
    {
        $source = in_array($source, ['staff', 'portal', 'chatbot', 'api'], true) ? $source : 'staff';
        $bookingId = (int) $this->transaction(function () use ($data, $userId, $source) {
            $q = $this->prepareBooking($data, true);
            $code = 'BK-'.date('ymd').'-'.strtoupper(bin2hex(random_bytes(3)));
            $this->exec('INSERT INTO bh_cowork_bookings (installation_id,booking_code,public_uuid,booking_kind,client_id,contract_id,area_id,person_id,starts_at,ends_at,hours,credit_hours,billable_hours,unit_price,amount,currency,status,source,notes,created_by) VALUES (?,?,UUID(),?,?,?,?,?,?,?,?,?,?,?,?,?,\'confirmed\',?,?,?)',
                [$this->installationId(), $code, $q['kind'], $q['client_id'], $q['contract_id'], $q['area_id'], $q['person_id'], $q['starts_at'], $q['ends_at'], $q['hours'], $q['credit_hours'], $q['billable_hours'], $q['unit_price'], $q['amount'], $q['currency'], $source, $q['notes'], $userId]);
            $bookingId = (int) $this->pdo->lastInsertId();
            if ($q['credit_hours'] > 0) {
                $allocation = $this->allocate($q['client_id'], $q['credit_hours'], $q['starts_at']);
                if (round(array_sum($allocation), 2) + 0.001 < $q['credit_hours']) throw new RuntimeException('Las horas de sala cambiaron mientras se reservaba. Intente de nuevo.');
                foreach ($allocation as $grantId => $taken) {
                    $this->exec("INSERT INTO bh_cowork_credit_movements (installation_id,client_id,grant_id,booking_id,movement_type,hours,notes,created_by) VALUES (?,?,?,?,'consume',?,?,?)", [$this->installationId(), $q['client_id'], $grantId, $bookingId, -$taken, 'Reserva '.$code, $userId]);
                }
                $this->exec('UPDATE bh_cowork_bookings SET allocation_json=? WHERE id=?', [json_encode($allocation), $bookingId]);
            }
            if ($q['earned_hours'] > 0) {
                $this->addGrant($q['client_id'], $q['contract_id'], 'office_usage', $q['earned_hours'], date('Y-m-d 23:59:59', strtotime($q['ends_at'].' +'.$q['credit_days'].' days')), null, $bookingId, 'Horas ganadas por '.$code, $userId);
            }
            return $bookingId;
        });
        $this->sideEffect('QR de acceso', fn() => $this->access()->provisionBooking($bookingId, $userId));
        $this->notify('booking.confirmed', ['booking_id' => $bookingId, 'dedupe' => 'booking.confirmed:'.$bookingId]);
        $b = $this->one('SELECT client_id,credit_hours,booking_kind FROM bh_cowork_bookings WHERE id=?', [$bookingId]);
        if ($b && $b['booking_kind'] === 'room' && (float) $b['credit_hours'] > 0) {
            $balance = $this->roomHoursBalance((int) $b['client_id']);
            if ($balance <= (float) ($this->settings()['low_hours_threshold'] ?? 2)) $this->notify('room_hours.low', ['client_id' => (int) $b['client_id'], 'dedupe' => 'room_hours.low:'.$b['client_id'].':'.date('Y-m-d')]);
        }
        return $bookingId;
    }

    private function prepareBooking(array $data, bool $lock): array
    {
        $kind = ($data['booking_kind'] ?? 'room') === 'office' ? 'office' : 'room';
        $client = $this->client((int) ($data['client_id'] ?? 0));
        if ($client['status'] !== 'active') throw new RuntimeException('El cliente no está activo.');
        $area = $this->area((int) ($data['area_id'] ?? 0));
        if ($area['status'] !== 'active') throw new RuntimeException('El espacio no está disponible.');
        $start = self::dateTime((string) ($data['starts_at'] ?? ''), 'fecha y hora de inicio');
        $end = self::dateTime((string) ($data['ends_at'] ?? ''), 'fecha y hora de fin');
        if ($end <= $start) throw new InvalidArgumentException('La hora de fin debe ser posterior al inicio.');
        $minutes = (int) (($end->getTimestamp() - $start->getTimestamp()) / 60);
        if ($minutes < 15) throw new InvalidArgumentException('La reserva mínima es de 15 minutos.');
        if ($minutes > 31 * 24 * 60) throw new InvalidArgumentException('La reserva no puede superar 31 días.');
        $hours = round($minutes / 60, 2);
        $personId = (int) ($data['person_id'] ?? 0);
        if ($personId > 0 && !$this->one("SELECT id FROM bh_cowork_client_members WHERE client_id=? AND person_id=? AND status='active'", [(int) $client['id'], $personId])) {
            throw new RuntimeException('La persona no es miembro activo del cliente.');
        }
        $startsAt = $start->format('Y-m-d H:i:s');
        $endsAt = $end->format('Y-m-d H:i:s');

        // Horario del espacio (solo reservas dentro del mismo día).
        if ($kind === 'room' && $start->format('Y-m-d') === $end->format('Y-m-d') && !empty($area['opening_time']) && !empty($area['closing_time'])) {
            if ($start->format('H:i:s') < $area['opening_time'] || $end->format('H:i:s') > $area['closing_time']) {
                throw new RuntimeException('Fuera del horario de '.$area['name'].' ('.substr((string) $area['opening_time'], 0, 5).'–'.substr((string) $area['closing_time'], 0, 5).').');
            }
        }

        // Solapamiento con otras reservas del mismo espacio.
        $conflict = $this->one("SELECT b.booking_code,c.display_name FROM bh_cowork_bookings b JOIN bh_cowork_clients c ON c.id=b.client_id WHERE b.installation_id=? AND b.area_id=? AND b.status IN ('confirmed','completed') AND b.starts_at<? AND b.ends_at>? LIMIT 1".($lock ? ' FOR UPDATE' : ''),
            [$this->installationId(), (int) $area['id'], $endsAt, $startsAt]);
        if ($conflict) throw new RuntimeException('El espacio ya está reservado en ese horario ('.$conflict['booking_code'].' · '.$conflict['display_name'].').');

        $settings = $this->settings();
        $contract = null;
        $earned = 0.0;
        $creditDays = 30;
        if ($kind === 'office') {
            if ($area['area_type'] !== 'office') throw new InvalidArgumentException('Elija un área de tipo Oficina.');
            $contract = $this->contract((int) ($data['contract_id'] ?? 0));
            if ((int) $contract['client_id'] !== (int) $client['id']) throw new RuntimeException('El contrato no pertenece al cliente.');
            if ($contract['status'] !== 'active') throw new RuntimeException('El contrato no está activo.');
            if (!in_array($contract['rental_mode'], ['hourly', 'daily'], true)) throw new RuntimeException('Las reservas de oficina son para contratos por hora o por día.');
            if ($contract['area_id'] && (int) $contract['area_id'] !== (int) $area['id']) throw new RuntimeException('El contrato está asignado a otra oficina.');
            if ($start->format('Y-m-d') < $contract['starts_on'] || (!empty($contract['ends_on']) && $end->format('Y-m-d') > $contract['ends_on'])) throw new RuntimeException('La reserva queda fuera de la vigencia del contrato.');
            $monthly = $this->one("SELECT contract_number FROM bh_cowork_contracts WHERE installation_id=? AND area_id=? AND rental_mode='monthly' AND status='active' AND starts_on<=? AND COALESCE(ends_on,'9999-12-31')>=? LIMIT 1", [$this->installationId(), (int) $area['id'], $end->format('Y-m-d'), $start->format('Y-m-d')]);
            if ($monthly) throw new RuntimeException('La oficina está alquilada mensualmente ('.$monthly['contract_number'].').');
            $unit = (float) $contract['price'];
            $units = $contract['rental_mode'] === 'daily' ? self::calendarDays($start, $end) : $hours;
            $credit = 0.0;
            $billable = $hours;
            $amount = round($units * $unit, 2);
            $earned = round($hours * (float) $contract['room_hours_ratio'], 2);
            $creditDays = (int) $contract['room_credit_days'];
            $currency = (string) $contract['currency'];
        } else {
            if ((int) $area['is_reservable'] !== 1 || $area['area_type'] === 'office') throw new InvalidArgumentException('Elija una sala reservable.');
            $unit = (float) $area['base_rate'] > 0 ? (float) $area['base_rate'] : (float) $settings['room_hourly_rate'];
            $useCredits = !array_key_exists('use_credits', $data) || !empty($data['use_credits']);
            $available = $useCredits ? $this->roomHoursBalance((int) $client['id'], $startsAt) : 0.0;
            $credit = round(min($hours, $available), 2);
            $billable = round($hours - $credit, 2);
            $amount = round($billable * $unit, 2);
            $units = $billable;
            $currency = (string) $settings['currency'];
            if (!empty($data['contract_id'])) {
                $contract = $this->contract((int) $data['contract_id']);
                if ((int) $contract['client_id'] !== (int) $client['id']) throw new RuntimeException('El contrato no pertenece al cliente.');
            }
        }
        return [
            'kind' => $kind,
            'client_id' => (int) $client['id'],
            'contract_id' => $contract ? (int) $contract['id'] : null,
            'area_id' => (int) $area['id'],
            'area_name' => (string) $area['name'],
            'person_id' => $personId > 0 ? $personId : null,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'hours' => $hours,
            'credit_hours' => $credit,
            'billable_hours' => $billable,
            'units' => $units,
            'unit_price' => round($unit, 2),
            'amount' => $amount,
            'currency' => $currency,
            'earned_hours' => $earned,
            'credit_days' => $creditDays,
            'balance_before' => $kind === 'room' ? $this->roomHoursBalance((int) $client['id'], $startsAt) : null,
            'notes' => ($v = trim((string) ($data['notes'] ?? ''))) !== '' ? mb_substr($v, 0, 255) : null,
        ];
    }

    private static function calendarDays(DateTimeImmutable $start, DateTimeImmutable $end): int
    {
        $lastDay = $end->modify('-1 second')->format('Y-m-d');
        return max(1, (int) (new DateTimeImmutable($start->format('Y-m-d')))->diff(new DateTimeImmutable($lastDay))->days + 1);
    }

    public function cancelBooking(int $id, ?int $userId = null): void
    {
        $this->transaction(function () use ($id, $userId) {
            $b = $this->one('SELECT * FROM bh_cowork_bookings WHERE id=? AND installation_id=? FOR UPDATE', [$id, $this->installationId()]);
            if (!$b) throw new RuntimeException('La reserva no existe.');
            if ($b['status'] === 'cancelled') return;
            if (!empty($b['invoice_id'])) {
                $inv = $this->one('SELECT status,invoice_number FROM bh_cowork_invoices WHERE id=?', [(int) $b['invoice_id']]);
                if ($inv && $inv['status'] !== 'void') throw new RuntimeException('La reserva ya está en la factura '.$inv['invoice_number'].'. Anule la factura primero.');
            }
            // Devuelve las horas de sala consumidas a sus bolsas.
            foreach ((array) json_decode((string) ($b['allocation_json'] ?? ''), true) as $grantId => $taken) {
                $taken = round((float) $taken, 2);
                if ($taken <= 0) continue;
                $this->exec('UPDATE bh_cowork_credit_grants SET remaining_hours=LEAST(hours,remaining_hours+?) WHERE id=?', [$taken, (int) $grantId]);
                $this->exec("INSERT INTO bh_cowork_credit_movements (installation_id,client_id,grant_id,booking_id,movement_type,hours,notes,created_by) VALUES (?,?,?,?,'refund',?,?,?)", [$this->installationId(), (int) $b['client_id'], (int) $grantId, $id, $taken, 'Cancelación '.$b['booking_code'], $userId]);
            }
            // Retira las horas que esa reserva de oficina había generado (solo lo que no se ha usado).
            $earned = $this->one("SELECT id,remaining_hours FROM bh_cowork_credit_grants WHERE booking_id=? AND status='active' FOR UPDATE", [$id]);
            if ($earned) {
                $this->exec("UPDATE bh_cowork_credit_grants SET status='revoked',remaining_hours=0 WHERE id=?", [(int) $earned['id']]);
                if ((float) $earned['remaining_hours'] > 0) {
                    $this->exec("INSERT INTO bh_cowork_credit_movements (installation_id,client_id,grant_id,booking_id,movement_type,hours,notes,created_by) VALUES (?,?,?,?,'revoke',?,?,?)", [$this->installationId(), (int) $b['client_id'], (int) $earned['id'], $id, -(float) $earned['remaining_hours'], 'Cancelación '.$b['booking_code'], $userId]);
                }
            }
            $this->exec("UPDATE bh_cowork_bookings SET status='cancelled',cancelled_at=NOW(),invoice_id=NULL WHERE id=?", [$id]);
        });
        $this->sideEffect('QR de acceso', fn() => $this->access()->revokeBooking($id, $userId));
        $this->notify('booking.cancelled', ['booking_id' => $id, 'dedupe' => 'booking.cancelled:'.$id]);
    }

    public function setBookingStatus(int $id, string $status): void
    {
        if (!in_array($status, ['completed', 'no_show', 'confirmed'], true)) throw new InvalidArgumentException('Estado no válido.');
        $b = $this->booking($id);
        if ($b['status'] === 'cancelled') throw new RuntimeException('La reserva está cancelada.');
        $this->exec('UPDATE bh_cowork_bookings SET status=? WHERE id=?', [$status, $id]);
    }

    // ------------------------------------------------------------------ disponibilidad

    /**
     * Ocupación de un día por espacio: horario, bloques ocupados y huecos libres.
     * Sirve al calendario, a Mi Espacio y (más adelante) al chatbot.
     * @return list<array<string,mixed>>
     */
    public function availability(string $date, string $kind = 'room', ?int $areaId = null, bool $withClients = true): array
    {
        $date = self::date($date, true, 'fecha');
        $spaces = $this->spaces();
        $list = $kind === 'office' ? $spaces['offices'] : ($kind === 'all' ? array_merge($spaces['rooms'], $spaces['offices']) : $spaces['rooms']);
        if ($areaId) $list = array_values(array_filter($list, static fn($a) => (int) $a['id'] === $areaId));
        if (!$list) return [];
        $ids = array_map(static fn($a) => (int) $a['id'], $list);
        $rows = $this->all('SELECT b.area_id,b.starts_at,b.ends_at,b.booking_code,b.person_id,b.client_id,c.display_name client_name FROM bh_cowork_bookings b JOIN bh_cowork_clients c ON c.id=b.client_id WHERE b.installation_id=? AND b.status IN (\'confirmed\',\'completed\') AND b.starts_at<? AND b.ends_at>? AND b.area_id IN ('.implode(',', $ids).') ORDER BY b.starts_at',
            [$this->installationId(), $date.' 23:59:59', $date.' 00:00:00']);
        $monthly = [];
        foreach ($this->all("SELECT area_id,contract_number FROM bh_cowork_contracts WHERE installation_id=? AND status='active' AND rental_mode='monthly' AND area_id IS NOT NULL AND starts_on<=? AND COALESCE(ends_on,'9999-12-31')>=?", [$this->installationId(), $date, $date]) as $m) $monthly[(int) $m['area_id']] = $m['contract_number'];
        $out = [];
        foreach ($list as $a) {
            $open = $date.' '.($a['opening_time'] ?: '07:00:00');
            $close = $date.' '.($a['closing_time'] ?: '21:00:00');
            $busy = [];
            if (isset($monthly[(int) $a['id']])) {
                $busy[] = ['start' => $open, 'end' => $close, 'label' => 'Alquiler mensual '.$monthly[(int) $a['id']]];
            }
            foreach ($rows as $r) {
                if ((int) $r['area_id'] !== (int) $a['id']) continue;
                $busy[] = ['start' => max($open, (string) $r['starts_at']), 'end' => min($close, (string) $r['ends_at']), 'label' => $withClients ? $r['client_name'] : 'Ocupado', 'booking_code' => $withClients ? $r['booking_code'] : null, 'person_id' => (int) $r['person_id'], 'client_id' => (int) $r['client_id']];
            }
            usort($busy, static fn($x, $y) => strcmp($x['start'], $y['start']));
            $free = [];
            $cursor = $open;
            foreach ($busy as $b) {
                if ($b['start'] > $cursor) $free[] = ['start' => $cursor, 'end' => $b['start']];
                if ($b['end'] > $cursor) $cursor = $b['end'];
            }
            if ($cursor < $close) $free[] = ['start' => $cursor, 'end' => $close];
            $out[] = ['area' => $a, 'open' => $open, 'close' => $close, 'busy' => $busy, 'free' => $free];
        }
        return $out;
    }

    /**
     * Espacios con un hueco libre de al menos $minutes en la fecha (opcionalmente desde una hora y para N personas).
     * @return list<array{area_id:int,area_name:string,capacity:?int,start:string,end:string,rate:float}>
     */
    public function findFreeSlots(string $date, int $minutes, int $people = 0, string $kind = 'room', ?string $fromTime = null): array
    {
        $minutes = max(15, min(12 * 60, $minutes));
        $settings = $this->settings();
        $now = date('Y-m-d H:i:s');
        $from = $fromTime !== null && preg_match('/^\d{2}:\d{2}$/', $fromTime) ? $date.' '.$fromTime.':00' : null;
        $out = [];
        foreach ($this->availability($date, $kind, null, false) as $row) {
            $a = $row['area'];
            if ($people > 0 && (int) ($a['capacity'] ?? 0) > 0 && (int) $a['capacity'] < $people) continue;
            foreach ($row['free'] as $f) {
                $start = max($f['start'], $now, $from ?? '0000');
                // Redondea al siguiente cuarto de hora.
                $ts = strtotime($start);
                $ts = (int) (ceil($ts / 900) * 900);
                $start = date('Y-m-d H:i:s', $ts);
                if (strtotime($f['end']) - $ts >= $minutes * 60) {
                    $out[] = ['area_id' => (int) $a['id'], 'area_name' => (string) $a['name'], 'capacity' => $a['capacity'] !== null ? (int) $a['capacity'] : null, 'start' => $start, 'end' => (string) $f['end'], 'rate' => (float) $a['base_rate'] > 0 ? (float) $a['base_rate'] : (float) $settings['room_hourly_rate']];
                }
            }
        }
        usort($out, static fn($x, $y) => strcmp($x['start'], $y['start']) ?: strcmp($x['area_name'], $y['area_name']));
        return $out;
    }

    // ------------------------------------------------------------------ facturación

    public function invoices(array $filters = []): array
    {
        $where = ['i.installation_id=?'];
        $params = [$this->installationId()];
        if (!empty($filters['client_id'])) { $where[] = 'i.client_id=?'; $params[] = (int) $filters['client_id']; }
        if (!empty($filters['status'])) {
            if ($filters['status'] === 'open') $where[] = "i.status IN ('issued','partially_paid')";
            elseif (isset(self::INVOICE_STATUS[$filters['status']])) { $where[] = 'i.status=?'; $params[] = $filters['status']; }
        }
        if (!empty($filters['period'])) { $where[] = 'i.period_start=?'; $params[] = $filters['period'].'-01'; }
        return $this->all('SELECT i.*,c.display_name client_name,c.client_code,(i.status IN (\'issued\',\'partially_paid\') AND i.due_date<CURDATE()) overdue FROM bh_cowork_invoices i JOIN bh_cowork_clients c ON c.id=i.client_id WHERE '.implode(' AND ', $where).' ORDER BY i.issue_date DESC,i.id DESC LIMIT 500', $params);
    }

    public function invoice(int $id): array
    {
        $row = $this->one('SELECT i.*,c.display_name client_name,c.legal_name,c.tax_id,c.address,c.billing_email,c.email,c.client_code FROM bh_cowork_invoices i JOIN bh_cowork_clients c ON c.id=i.client_id WHERE i.id=? AND i.installation_id=?', [$id, $this->installationId()]);
        if (!$row) throw new RuntimeException('La factura no existe.');
        $row['lines'] = $this->all('SELECT * FROM bh_cowork_invoice_lines WHERE invoice_id=? ORDER BY id', [$id]);
        $row['payments'] = $this->all('SELECT * FROM bh_cowork_payments WHERE invoice_id=? ORDER BY paid_at,id', [$id]);
        return $row;
    }

    private function nextInvoiceNumber(): string
    {
        $s = $this->settings();
        return $this->nextCode('bh_cowork_invoices', 'invoice_number', $s['invoice_prefix'].'-'.date('Y').'-', 5);
    }

    private function createInvoice(int $clientId, ?string $periodStart, ?string $periodEnd, string $currency, ?int $userId, ?string $notes = null): int
    {
        $s = $this->settings();
        $issue = date('Y-m-d');
        $due = date('Y-m-d', strtotime($issue.' +'.(int) $s['invoice_due_days'].' days'));
        $this->exec("INSERT INTO bh_cowork_invoices (installation_id,invoice_number,client_id,period_start,period_end,issue_date,due_date,currency,tax_label,tax_rate,status,notes,created_by) VALUES (?,?,?,?,?,?,?,?,?,?,'draft',?,?)",
            [$this->installationId(), $this->nextInvoiceNumber(), $clientId, $periodStart, $periodEnd, $issue, $due, $currency, $s['tax_label'], $s['tax_rate'], $notes, $userId]);
        return (int) $this->pdo->lastInsertId();
    }

    private function addLine(int $invoiceId, string $type, string $description, float $quantity, float $unit, ?int $contractId = null, ?int $bookingId = null): void
    {
        $this->exec('INSERT INTO bh_cowork_invoice_lines (invoice_id,line_type,description,quantity,unit_price,amount,contract_id,booking_id) VALUES (?,?,?,?,?,?,?,?)',
            [$invoiceId, $type, mb_substr($description, 0, 255), round($quantity, 2), round($unit, 2), round($quantity * $unit, 2), $contractId, $bookingId]);
    }

    public function recalculateInvoice(int $invoiceId): void
    {
        $inv = $this->one('SELECT tax_rate FROM bh_cowork_invoices WHERE id=?', [$invoiceId]);
        if (!$inv) return;
        $subtotal = round((float) $this->one('SELECT COALESCE(SUM(amount),0) s FROM bh_cowork_invoice_lines WHERE invoice_id=?', [$invoiceId])['s'], 2);
        $tax = round(max(0, $subtotal) * (float) $inv['tax_rate'] / 100, 2);
        $paid = round((float) $this->one("SELECT COALESCE(SUM(amount),0) s FROM bh_cowork_payments WHERE invoice_id=? AND status='registered'", [$invoiceId])['s'], 2);
        $this->exec("UPDATE bh_cowork_invoices SET subtotal=?,tax_amount=?,total=?,paid_amount=?,
            status=CASE WHEN status IN ('draft','void') THEN status WHEN ?>=?-0.004 AND ?>0 THEN 'paid' WHEN ?>0 THEN 'partially_paid' ELSE 'issued' END WHERE id=?",
            [$subtotal, $tax, $subtotal + $tax, $paid, $paid, $subtotal + $tax, $subtotal + $tax, $paid, $invoiceId]);
    }

    /**
     * Prepara borradores del período (YYYY-MM): mensualidades (prorrateadas si el contrato
     * empieza o termina dentro del mes) y reservas con monto aún no facturadas hasta el fin del período.
     */
    public function generateInvoices(string $periodKey, ?int $userId = null): array
    {
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $periodKey)) throw new InvalidArgumentException('Período no válido.');
        $periodStart = $periodKey.'-01';
        $periodEnd = date('Y-m-t', strtotime($periodStart));
        $daysInMonth = (int) date('t', strtotime($periodStart));
        return $this->transaction(function () use ($periodKey, $periodStart, $periodEnd, $daysInMonth, $userId) {
            $this->grantMonthlyAllowances($periodKey, $userId);
            $contracts = $this->all("SELECT k.*,a.name area_name FROM bh_cowork_contracts k LEFT JOIN bh_areas a ON a.id=k.area_id WHERE k.installation_id=? AND k.status='active' AND k.rental_mode='monthly' AND k.price>0 AND k.starts_on<=? AND COALESCE(k.ends_on,'9999-12-31')>=? AND (k.billed_through IS NULL OR k.billed_through<?) FOR UPDATE",
                [$this->installationId(), $periodEnd, $periodStart, $periodEnd]);
            $bookings = $this->all("SELECT b.*,a.name area_name,k.rental_mode FROM bh_cowork_bookings b JOIN bh_areas a ON a.id=b.area_id LEFT JOIN bh_cowork_contracts k ON k.id=b.contract_id WHERE b.installation_id=? AND b.status IN ('confirmed','completed','no_show') AND b.amount>0 AND b.invoice_id IS NULL AND b.starts_at<=? FOR UPDATE",
                [$this->installationId(), $periodEnd.' 23:59:59']);
            $byClient = [];
            foreach ($contracts as $k) $byClient[(int) $k['client_id']]['contracts'][] = $k;
            foreach ($bookings as $b) $byClient[(int) $b['client_id']]['bookings'][] = $b;
            $created = [];
            $currency = $this->settings()['currency'];
            foreach ($byClient as $clientId => $items) {
                $invoiceCurrency = (string) ($items['contracts'][0]['currency'] ?? $items['bookings'][0]['currency'] ?? $currency);
                $invoiceId = $this->createInvoice($clientId, $periodStart, $periodEnd, $invoiceCurrency, $userId);
                foreach ($items['contracts'] ?? [] as $k) {
                    $from = max($periodStart, (string) $k['starts_on'], !empty($k['billed_through']) ? date('Y-m-d', strtotime($k['billed_through'].' +1 day')) : '0000-00-00');
                    $to = min($periodEnd, (string) ($k['ends_on'] ?: $periodEnd));
                    if ($from > $to) continue;
                    $days = (int) (new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->days + 1;
                    $label = self::SPACE_KINDS[$k['space_kind']].($k['area_name'] ? ' '.$k['area_name'] : '').' · '.$k['contract_number'];
                    if ($days >= $daysInMonth) {
                        $this->addLine($invoiceId, 'contract', 'Mensualidad '.$periodKey.' · '.$label, 1, (float) $k['price'], (int) $k['id']);
                    } else {
                        $this->addLine($invoiceId, 'contract', 'Mensualidad '.$periodKey.' ('.$days.' de '.$daysInMonth.' días, '.date('d/m', strtotime($from)).'–'.date('d/m', strtotime($to)).' de '.self::fmtMoney((float) $k['price'], (string) $k['currency']).') · '.$label, 1, round((float) $k['price'] * $days / $daysInMonth, 2), (int) $k['id']);
                    }
                    $this->exec('UPDATE bh_cowork_contracts SET billed_through=? WHERE id=?', [$to, (int) $k['id']]);
                }
                foreach ($items['bookings'] ?? [] as $b) {
                    $when = date('d/m H:i', strtotime((string) $b['starts_at'])).'–'.date(substr((string) $b['starts_at'], 0, 10) === substr((string) $b['ends_at'], 0, 10) ? 'H:i' : 'd/m H:i', strtotime((string) $b['ends_at']));
                    if ($b['booking_kind'] === 'office' && $b['rental_mode'] === 'daily') {
                        $qty = $b['unit_price'] > 0 ? round((float) $b['amount'] / (float) $b['unit_price'], 2) : 1;
                        $this->addLine($invoiceId, 'booking', 'Oficina '.$b['area_name'].' por día · '.$when.' · '.$b['booking_code'], $qty, (float) $b['unit_price'], $b['contract_id'] ? (int) $b['contract_id'] : null, (int) $b['id']);
                    } elseif ($b['booking_kind'] === 'office') {
                        $this->addLine($invoiceId, 'booking', 'Oficina '.$b['area_name'].' por hora · '.$when.' · '.$b['booking_code'], (float) $b['billable_hours'], (float) $b['unit_price'], $b['contract_id'] ? (int) $b['contract_id'] : null, (int) $b['id']);
                    } else {
                        $detail = (float) $b['credit_hours'] > 0 ? ' ('.rtrim(rtrim(number_format((float) $b['credit_hours'], 2, '.', ''), '0'), '.').' h cubiertas con horas incluidas)' : '';
                        $this->addLine($invoiceId, 'booking', 'Sala '.$b['area_name'].' · '.$when.$detail.' · '.$b['booking_code'], (float) $b['billable_hours'], (float) $b['unit_price'], $b['contract_id'] ? (int) $b['contract_id'] : null, (int) $b['id']);
                    }
                    $this->exec('UPDATE bh_cowork_bookings SET invoice_id=? WHERE id=?', [$invoiceId, (int) $b['id']]);
                }
                $this->recalculateInvoice($invoiceId);
                $created[] = $invoiceId;
            }
            return $created;
        });
    }

    public function createManualInvoice(int $clientId, ?int $userId = null, ?string $notes = null): int
    {
        $client = $this->client($clientId);
        return $this->createInvoice((int) $client['id'], null, null, (string) $this->settings()['currency'], $userId, $notes);
    }

    private function draftInvoice(int $invoiceId): array
    {
        $inv = $this->one('SELECT * FROM bh_cowork_invoices WHERE id=? AND installation_id=? FOR UPDATE', [$invoiceId, $this->installationId()]);
        if (!$inv) throw new RuntimeException('La factura no existe.');
        if ($inv['status'] !== 'draft') throw new RuntimeException('Solo se puede modificar una factura en borrador.');
        return $inv;
    }

    public function addExtraLine(int $invoiceId, string $description, float $quantity, float $unit, bool $discount = false): void
    {
        $description = trim($description);
        if ($description === '') throw new InvalidArgumentException('Indique la descripción.');
        if ($quantity <= 0) throw new InvalidArgumentException('La cantidad debe ser mayor a cero.');
        if ($unit < 0) throw new InvalidArgumentException('Use la opción Descuento para restar.');
        $this->transaction(function () use ($invoiceId, $description, $quantity, $unit, $discount) {
            $this->draftInvoice($invoiceId);
            $this->addLine($invoiceId, $discount ? 'discount' : 'extra', $description, $quantity, $discount ? -$unit : $unit);
            $this->recalculateInvoice($invoiceId);
        });
    }

    public function removeLine(int $lineId): int
    {
        return (int) $this->transaction(function () use ($lineId) {
            $line = $this->one('SELECT l.* FROM bh_cowork_invoice_lines l JOIN bh_cowork_invoices i ON i.id=l.invoice_id WHERE l.id=? AND i.installation_id=?', [$lineId, $this->installationId()]);
            if (!$line) throw new RuntimeException('La línea no existe.');
            $this->draftInvoice((int) $line['invoice_id']);
            if ($line['booking_id']) $this->exec('UPDATE bh_cowork_bookings SET invoice_id=NULL WHERE id=? AND invoice_id=?', [(int) $line['booking_id'], (int) $line['invoice_id']]);
            if ($line['line_type'] === 'contract' && $line['contract_id']) $this->rewindContract((int) $line['contract_id'], (int) $line['invoice_id']);
            $this->exec('DELETE FROM bh_cowork_invoice_lines WHERE id=?', [$lineId]);
            $this->recalculateInvoice((int) $line['invoice_id']);
            return (int) $line['invoice_id'];
        });
    }

    /** Si la factura llevaba la mensualidad, el contrato vuelve a quedar pendiente desde el inicio de ese período. */
    private function rewindContract(int $contractId, int $invoiceId): void
    {
        $inv = $this->one('SELECT period_start FROM bh_cowork_invoices WHERE id=?', [$invoiceId]);
        if (!$inv || empty($inv['period_start'])) return;
        $this->exec('UPDATE bh_cowork_contracts SET billed_through=IF(billed_through>=?,DATE_SUB(?,INTERVAL 1 DAY),billed_through) WHERE id=?', [$inv['period_start'], $inv['period_start'], $contractId]);
    }

    public function issueInvoice(int $invoiceId): void
    {
        $this->transaction(function () use ($invoiceId) {
            $inv = $this->draftInvoice($invoiceId);
            $this->recalculateInvoice($invoiceId);
            $inv = $this->one('SELECT total FROM bh_cowork_invoices WHERE id=?', [$invoiceId]);
            if ((float) $inv['total'] <= 0) throw new RuntimeException('La factura no tiene monto a cobrar.');
            $s = $this->settings();
            $this->exec("UPDATE bh_cowork_invoices SET status='issued',issued_at=NOW(),issue_date=CURDATE(),due_date=DATE_ADD(CURDATE(),INTERVAL ? DAY) WHERE id=?", [(int) $s['invoice_due_days'], $invoiceId]);
        });
        $this->notify('invoice.issued', ['invoice_id' => $invoiceId, 'dedupe' => 'invoice.issued:'.$invoiceId]);
    }

    public function voidInvoice(int $invoiceId): void
    {
        $this->transaction(function () use ($invoiceId) {
            $inv = $this->one('SELECT * FROM bh_cowork_invoices WHERE id=? AND installation_id=? FOR UPDATE', [$invoiceId, $this->installationId()]);
            if (!$inv) throw new RuntimeException('La factura no existe.');
            if ($inv['status'] === 'void') return;
            if ((float) $inv['paid_amount'] > 0) throw new RuntimeException('La factura tiene pagos registrados. Anule los pagos primero.');
            foreach ($this->all("SELECT DISTINCT contract_id FROM bh_cowork_invoice_lines WHERE invoice_id=? AND line_type='contract' AND contract_id IS NOT NULL", [$invoiceId]) as $row) {
                $this->rewindContract((int) $row['contract_id'], $invoiceId);
            }
            $this->exec('UPDATE bh_cowork_bookings SET invoice_id=NULL WHERE invoice_id=?', [$invoiceId]);
            if ($inv['status'] === 'draft') {
                $this->exec('DELETE FROM bh_cowork_invoices WHERE id=?', [$invoiceId]);
                return;
            }
            $this->exec("UPDATE bh_cowork_invoices SET status='void',voided_at=NOW() WHERE id=?", [$invoiceId]);
        });
    }

    public function registerPayment(int $invoiceId, array $data, ?int $userId = null): void
    {
        $amount = self::money($data['amount'] ?? 0);
        if ($amount <= 0) throw new InvalidArgumentException('El monto debe ser mayor a cero.');
        $method = self::enum((string) ($data['method'] ?? 'transfer'), self::PAYMENT_METHODS, 'Método de pago');
        $paidAt = self::date((string) ($data['paid_at'] ?? date('Y-m-d')), true, 'fecha de pago');
        $this->transaction(function () use ($invoiceId, $amount, $method, $paidAt, $data, $userId) {
            $inv = $this->one('SELECT * FROM bh_cowork_invoices WHERE id=? AND installation_id=? FOR UPDATE', [$invoiceId, $this->installationId()]);
            if (!$inv) throw new RuntimeException('La factura no existe.');
            if (!in_array($inv['status'], ['issued', 'partially_paid'], true)) throw new RuntimeException('Solo se registran pagos en facturas emitidas pendientes.');
            $outstanding = round((float) $inv['total'] - (float) $inv['paid_amount'], 2);
            if ($amount > $outstanding + 0.004) throw new RuntimeException('El monto supera el saldo pendiente ('.number_format($outstanding, 2, ',', '.').').');
            $this->exec("INSERT INTO bh_cowork_payments (installation_id,invoice_id,client_id,amount,currency,method,reference,paid_at,notes,created_by) VALUES (?,?,?,?,?,?,?,?,?,?)",
                [$this->installationId(), $invoiceId, (int) $inv['client_id'], $amount, $inv['currency'], $method, ($v = trim((string) ($data['reference'] ?? ''))) !== '' ? mb_substr($v, 0, 120) : null, $paidAt, ($v = trim((string) ($data['notes'] ?? ''))) !== '' ? mb_substr($v, 0, 255) : null, $userId]);
            $this->recalculateInvoice($invoiceId);
            return (int) $this->pdo->lastInsertId();
        });
        $this->notify('payment.registered', ['invoice_id' => $invoiceId, 'vars' => ['monto_pago' => self::fmtMoney($amount, (string) ($this->one('SELECT currency FROM bh_cowork_invoices WHERE id=?', [$invoiceId])['currency'] ?? 'USD'))], 'dedupe' => 'payment:'.$invoiceId.':'.microtime(true)]);
    }

    public function voidPayment(int $paymentId): int
    {
        return (int) $this->transaction(function () use ($paymentId) {
            $p = $this->one("SELECT p.* FROM bh_cowork_payments p WHERE p.id=? AND p.installation_id=? AND p.status='registered' FOR UPDATE", [$paymentId, $this->installationId()]);
            if (!$p) throw new RuntimeException('El pago no existe o ya fue anulado.');
            $this->exec("UPDATE bh_cowork_payments SET status='void' WHERE id=?", [$paymentId]);
            $this->recalculateInvoice((int) $p['invoice_id']);
            return (int) $p['invoice_id'];
        });
    }

    // ------------------------------------------------------------------ resumen

    public function overview(): array
    {
        $id = $this->installationId();
        $v = fn(string $sql, array $p = []) => $this->one($sql, array_merge([$id], $p));
        $spaces = $this->spaces();
        $occupied = count(array_filter($spaces['offices'], static fn(array $o): bool => !empty($o['occupied_contract_id'])));
        $currency = $this->settings()['currency'];
        return [
            'currency' => $currency,
            'clients_active' => (int) $v("SELECT COUNT(*) n FROM bh_cowork_clients WHERE installation_id=? AND status='active'")['n'],
            'contracts_active' => (int) $v("SELECT COUNT(*) n FROM bh_cowork_contracts WHERE installation_id=? AND status='active'")['n'],
            'mrr' => (float) $v("SELECT COALESCE(SUM(price),0) n FROM bh_cowork_contracts WHERE installation_id=? AND status='active' AND rental_mode='monthly' AND currency=? AND starts_on<=CURDATE() AND COALESCE(ends_on,'9999-12-31')>=CURDATE()", [$currency])['n'],
            'offices_total' => count($spaces['offices']),
            'offices_occupied' => $occupied,
            'bookings_today' => (int) $v("SELECT COUNT(*) n FROM bh_cowork_bookings WHERE installation_id=? AND status IN ('confirmed','completed') AND starts_at<DATE_ADD(CURDATE(),INTERVAL 1 DAY) AND ends_at>CURDATE()")['n'],
            'open_invoices' => (int) $v("SELECT COUNT(*) n FROM bh_cowork_invoices WHERE installation_id=? AND status IN ('issued','partially_paid')")['n'],
            'receivable' => (float) $v("SELECT COALESCE(SUM(total-paid_amount),0) n FROM bh_cowork_invoices WHERE installation_id=? AND status IN ('issued','partially_paid')")['n'],
            'overdue' => (float) $v("SELECT COALESCE(SUM(total-paid_amount),0) n FROM bh_cowork_invoices WHERE installation_id=? AND status IN ('issued','partially_paid') AND due_date<CURDATE()")['n'],
            'drafts' => (int) $v("SELECT COUNT(*) n FROM bh_cowork_invoices WHERE installation_id=? AND status='draft'")['n'],
            'upcoming' => $this->all("SELECT b.booking_code,b.booking_kind,b.starts_at,b.ends_at,b.credit_hours,b.billable_hours,c.display_name client_name,a.name area_name FROM bh_cowork_bookings b JOIN bh_cowork_clients c ON c.id=b.client_id JOIN bh_areas a ON a.id=b.area_id WHERE b.installation_id=? AND b.status='confirmed' AND b.ends_at>=NOW() ORDER BY b.starts_at LIMIT 8", [$id]),
        ];
    }

    public static function fmtMoney(float|string|null $value, string $currency = 'USD'): string
    {
        return $currency.' '.number_format((float) $value, 2, ',', '.');
    }

    /** "miércoles 2 de diciembre" (con año si no es el actual). */
    public static function fmtDay(string $date): string
    {
        $ts = strtotime($date);
        if ($ts === false) return $date;
        $days = [1 => 'lunes', 2 => 'martes', 3 => 'miércoles', 4 => 'jueves', 5 => 'viernes', 6 => 'sábado', 7 => 'domingo'];
        $months = [1 => 'enero', 2 => 'febrero', 3 => 'marzo', 4 => 'abril', 5 => 'mayo', 6 => 'junio', 7 => 'julio', 8 => 'agosto', 9 => 'septiembre', 10 => 'octubre', 11 => 'noviembre', 12 => 'diciembre'];
        return $days[(int) date('N', $ts)].' '.date('j', $ts).' de '.$months[(int) date('n', $ts)].(date('Y', $ts) !== date('Y') ? ' de '.date('Y', $ts) : '');
    }

    public static function fmtMonth(string $date): string
    {
        $months = [1 => 'Enero', 2 => 'Febrero', 3 => 'Marzo', 4 => 'Abril', 5 => 'Mayo', 6 => 'Junio', 7 => 'Julio', 8 => 'Agosto', 9 => 'Septiembre', 10 => 'Octubre', 11 => 'Noviembre', 12 => 'Diciembre'];
        $ts = strtotime($date) ?: time();
        return $months[(int) date('n', $ts)].' '.date('Y', $ts);
    }

    public static function fmtHours(float|string|null $value): string
    {
        $v = round((float) $value, 2);
        return rtrim(rtrim(number_format($v, 2, ',', '.'), '0'), ',').' h';
    }
}
