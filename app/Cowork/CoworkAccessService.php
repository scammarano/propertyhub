<?php
declare(strict_types=1);

/**
 * Acceso físico del módulo Cowork a través de UniFi Access (vía Property Edge Agent).
 *
 * - Miembros con contrato mensual activo: usuario UniFi permanente con política (puertas
 *   principales + puerta de su oficina), horario del contrato y PIN opcional.
 * - Reservas: QR de visitante UniFi válido durante la reserva (con margen) para las puertas
 *   principales y la puerta de la sala u oficina reservada.
 * - Pase del día: QR de visitante para un miembro con contrato, válido hoy en su horario.
 *
 * Puertas principales = accesos marcados como "puerta de visitantes" en UniFi.
 * Puerta de un espacio = acceso UniFi cuya área es esa oficina o sala.
 */
final class CoworkAccessService
{
    public const QR_DIR = 'storage/uploads/cowork-qr';
    private const DAYS = [1 => 'monday', 2 => 'tuesday', 3 => 'wednesday', 4 => 'thursday', 5 => 'friday', 6 => 'saturday', 7 => 'sunday'];

    private ?int $installationId = null;
    private ?UniFiAccessOperationalService $unifi = null;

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

    private function unifi(): UniFiAccessOperationalService
    {
        return $this->unifi ??= new UniFiAccessOperationalService($this->pdo);
    }

    public function enabled(): bool
    {
        return InstallationMode::isNode() && $this->unifi()->enabled();
    }

    private function settings(): array
    {
        return (new CoworkService($this->pdo))->settings() + ['access_margin_minutes' => 15, 'booking_qr_enabled' => 1, 'member_sync_enabled' => 1, 'member_pin_enabled' => 1];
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

    private function exec(string $sql, array $params = []): void
    {
        $this->pdo->prepare($sql)->execute($params);
    }

    private static function uuid(): string
    {
        $d = random_bytes(16);
        $d[6] = chr((ord($d[6]) & 0x0f) | 0x40);
        $d[8] = chr((ord($d[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($d), 4));
    }

    private static function splitName(string $name): array
    {
        $parts = preg_split('/\s+/u', trim($name)) ?: [];
        $first = (string) array_shift($parts);
        return [$first !== '' ? $first : 'Miembro', trim(implode(' ', $parts))];
    }

    // ------------------------------------------------------------------ puertas

    /** @return list<array{access_point_id:int,name:string,area_id:?int,external_id:string,main:bool}> */
    public function doors(): array
    {
        if (!$this->enabled()) return [];
        $rows = $this->all("SELECT ap.id,ap.name,ap.area_id,ap.capabilities_json,m.external_id FROM bh_access_points ap JOIN bh_external_mappings m ON m.local_entity_type='access_point' AND m.local_entity_id=ap.id AND m.connector_instance_id=? AND m.external_object_type='door' WHERE ap.installation_id=? AND ap.status<>'disabled' ORDER BY ap.name",
            [$this->unifi()->connectorId(), $this->installationId()]);
        return array_map(static function (array $r): array {
            $caps = json_decode((string) ($r['capabilities_json'] ?? ''), true);
            return ['access_point_id' => (int) $r['id'], 'name' => (string) $r['name'], 'area_id' => $r['area_id'] !== null ? (int) $r['area_id'] : null, 'external_id' => (string) $r['external_id'], 'main' => is_array($caps) && !empty($caps['unifi_visitor_default'])];
        }, $rows);
    }

    /** Puertas principales más las de los espacios indicados (sin duplicados). */
    private function doorSet(array $areaIds): array
    {
        $areaIds = array_flip(array_filter(array_map('intval', $areaIds)));
        $out = [];
        foreach ($this->doors() as $d) {
            if ($d['main'] || ($d['area_id'] !== null && isset($areaIds[$d['area_id']]))) $out[$d['external_id']] = $d;
        }
        return array_values($out);
    }

    // ------------------------------------------------------------------ miembros permanentes

    /** Contratos mensuales vigentes que dan acceso físico a la persona. */
    public function memberContracts(int $personId): array
    {
        return $this->all("SELECT k.*,c.display_name client_name,a.name area_name FROM bh_cowork_contracts k JOIN bh_cowork_clients c ON c.id=k.client_id JOIN bh_cowork_client_members m ON m.client_id=k.client_id AND m.person_id=? AND m.status='active' LEFT JOIN bh_areas a ON a.id=k.area_id
            WHERE k.installation_id=? AND c.status='active' AND k.status='active' AND k.rental_mode='monthly' AND k.space_kind<>'virtual_office' AND k.starts_on<=CURDATE() AND COALESCE(k.ends_on,'9999-12-31')>=CURDATE() ORDER BY k.starts_on",
            [$personId, $this->installationId()]);
    }

    /** Horario semanal UniFi combinando los contratos (une rangos que se solapan). */
    public static function weekSchedule(array $contracts): array
    {
        $ranges = array_fill_keys(array_values(self::DAYS), []);
        foreach ($contracts as $k) {
            $start = !empty($k['access_start']) ? substr((string) $k['access_start'], 0, 8) : '00:00:00';
            $end = !empty($k['access_end']) ? substr((string) $k['access_end'], 0, 8) : '23:59:59';
            if (strlen($start) === 5) $start .= ':00';
            if (strlen($end) === 5) $end .= ':00';
            if ($end <= $start) continue;
            foreach (array_filter(explode(',', (string) ($k['access_days'] ?? '1,2,3,4,5'))) as $d) {
                $key = self::DAYS[(int) $d] ?? null;
                if ($key) $ranges[$key][] = ['start_time' => $start, 'end_time' => $end];
            }
        }
        foreach ($ranges as $day => $list) {
            usort($list, static fn($a, $b) => strcmp($a['start_time'], $b['start_time']));
            $merged = [];
            foreach ($list as $r) {
                $last = count($merged) - 1;
                if ($last >= 0 && $r['start_time'] <= $merged[$last]['end_time']) {
                    if ($r['end_time'] > $merged[$last]['end_time']) $merged[$last]['end_time'] = $r['end_time'];
                } else {
                    $merged[] = $r;
                }
            }
            $ranges[$day] = $merged;
        }
        return ['sunday' => $ranges['sunday'], 'monday' => $ranges['monday'], 'tuesday' => $ranges['tuesday'], 'wednesday' => $ranges['wednesday'], 'thursday' => $ranges['thursday'], 'friday' => $ranges['friday'], 'saturday' => $ranges['saturday']];
    }

    public function identity(int $personId): ?array
    {
        $row = $this->one("SELECT * FROM bh_cowork_access_identities WHERE installation_id=? AND person_id=? AND provider='unifi'", [$this->installationId(), $personId]);
        if (!$row) return null;
        $row['pin'] = (string) (EdgeSecretStore::decrypt($row['pin_encrypted'] ?? null)['pin'] ?? '');
        return $row;
    }

    private function newPin(): string
    {
        $used = [];
        foreach ($this->all("SELECT pin_encrypted FROM bh_cowork_access_identities WHERE installation_id=? AND pin_encrypted IS NOT NULL", [$this->installationId()]) as $r) {
            $used[(string) (EdgeSecretStore::decrypt($r['pin_encrypted'])['pin'] ?? '')] = true;
        }
        for ($i = 0; $i < 50; $i++) {
            $pin = (string) random_int(100000, 999999);
            if (!isset($used[$pin]) && !preg_match('/^(\d)\1+$/', $pin) && !str_contains('0123456789', $pin) && !str_contains('9876543210', $pin)) return $pin;
        }
        throw new RuntimeException('No fue posible generar un PIN único.');
    }

    /**
     * Alinea UniFi con lo que corresponde hoy a la persona: alta/actualización si tiene
     * contrato mensual vigente con acceso; baja si ya no lo tiene.
     * @return array{status:string,message:string}
     */
    public function syncPerson(int $personId, ?int $userId = null, bool $regeneratePin = false): array
    {
        if (!$this->enabled()) return ['status' => 'skipped', 'message' => 'UniFi no está habilitado en este Node.'];
        $settings = $this->settings();
        if (empty($settings['member_sync_enabled'])) return ['status' => 'skipped', 'message' => 'El alta automática de miembros en UniFi está desactivada.'];
        $person = $this->one('SELECT id,public_uuid,first_name,last_name,display_name,email FROM bh_people WHERE id=? AND installation_id=?', [$personId, $this->installationId()]);
        if (!$person) throw new RuntimeException('La persona no existe.');
        $contracts = $this->memberContracts($personId);
        $identity = $this->identity($personId);

        if ($contracts === []) {
            if (!$identity || $identity['desired_state'] === 'disabled' && $identity['sync_status'] === 'disabled') return ['status' => 'none', 'message' => 'Sin contrato con acceso físico.'];
            if (trim((string) $identity['external_user_id']) === '') {
                $this->exec("UPDATE bh_cowork_access_identities SET desired_state='disabled',sync_status='disabled',command_uuid=NULL WHERE id=?", [(int) $identity['id']]);
                return ['status' => 'disabled', 'message' => 'Acceso retirado.'];
            }
            $q = $this->unifi()->queueCommand('unifi.access.member.disable', ['external_user_id' => $identity['external_user_id'], 'external_policy_id' => $identity['external_policy_id'], 'external_schedule_id' => $identity['external_schedule_id'], 'context' => ['cowork_identity_id' => (int) $identity['id']]], $userId);
            $this->exec("UPDATE bh_cowork_access_identities SET desired_state='disabled',sync_status='pending',command_uuid=?,last_error=NULL WHERE id=?", [(string) $q['command_uuid'], (int) $identity['id']]);
            return ['status' => 'pending', 'message' => 'Baja de UniFi en cola.'];
        }

        $doors = $this->doorSet(array_column($contracts, 'area_id'));
        if ($doors === []) {
            $msg = 'No hay puertas UniFi para este miembro: marque la entrada principal como "puerta de visitantes" o asigne la puerta a la oficina.';
            $this->upsertIdentity($personId, ['sync_status' => 'error', 'last_error' => $msg, 'desired_state' => 'active']);
            return ['status' => 'error', 'message' => $msg];
        }
        $week = self::weekSchedule($contracts);
        if (!$identity) $identity = $this->upsertIdentity($personId, ['desired_state' => 'active']);
        $pin = (string) ($identity['pin'] ?? '');
        if (!empty($settings['member_pin_enabled']) && ($pin === '' || $regeneratePin)) {
            $pin = $this->newPin();
            $this->exec('UPDATE bh_cowork_access_identities SET pin_encrypted=? WHERE id=?', [EdgeSecretStore::encrypt(['pin' => $pin]), (int) $identity['id']]);
        }
        $first = trim((string) $person['first_name']) ?: self::splitName((string) $person['display_name'])[0];
        $last = trim((string) $person['last_name']) ?: self::splitName((string) $person['display_name'])[1];
        $q = $this->unifi()->queueCommand('unifi.access.member.sync', [
            'user' => ['first_name' => $first, 'last_name' => $last, 'email' => (string) ($person['email'] ?? ''), 'employee_number' => 'PH-'.$personId],
            'label' => 'Property Cowork · '.trim($first.' '.$last),
            'person_uuid' => (string) $person['public_uuid'],
            'external_user_id' => (string) ($identity['external_user_id'] ?? ''),
            'external_policy_id' => (string) ($identity['external_policy_id'] ?? ''),
            'external_schedule_id' => (string) ($identity['external_schedule_id'] ?? ''),
            'resources' => array_map(static fn($d) => ['type' => 'door', 'id' => $d['external_id']], $doors),
            'week_schedule' => $week,
            'pin_code' => !empty($settings['member_pin_enabled']) ? $pin : '',
            'context' => ['cowork_identity_id' => (int) $identity['id'], 'person_id' => $personId],
        ], $userId);
        $this->exec("UPDATE bh_cowork_access_identities SET desired_state='active',sync_status='pending',command_uuid=?,last_error=NULL,doors_json=?,schedule_json=?,contracts_json=? WHERE id=?",
            [(string) $q['command_uuid'], json_encode(array_map(static fn($d) => ['id' => $d['access_point_id'], 'name' => $d['name']], $doors), JSON_UNESCAPED_UNICODE), json_encode($week), json_encode(array_column($contracts, 'contract_number')), (int) $identity['id']]);
        return ['status' => 'pending', 'message' => 'Alta/actualización en UniFi en cola ('.count($doors).' puertas).'];
    }

    private function upsertIdentity(int $personId, array $fields): array
    {
        $this->exec("INSERT INTO bh_cowork_access_identities (installation_id,person_id,provider) VALUES (?,?,'unifi') ON DUPLICATE KEY UPDATE id=id", [$this->installationId(), $personId]);
        if ($fields) {
            $sets = implode(',', array_map(static fn($k) => $k.'=?', array_keys($fields)));
            $this->exec("UPDATE bh_cowork_access_identities SET {$sets} WHERE installation_id=? AND person_id=? AND provider='unifi'", array_merge(array_values($fields), [$this->installationId(), $personId]));
        }
        return $this->identity($personId) ?? [];
    }

    /** Sincroniza a todas las personas de un cliente (miembros activos e inactivos). */
    public function syncClient(int $clientId, ?int $userId = null): array
    {
        $results = [];
        foreach ($this->all('SELECT DISTINCT person_id FROM bh_cowork_client_members WHERE installation_id=? AND client_id=?', [$this->installationId(), $clientId]) as $r) {
            try {
                $results[(int) $r['person_id']] = $this->syncPerson((int) $r['person_id'], $userId);
            } catch (Throwable $e) {
                $results[(int) $r['person_id']] = ['status' => 'error', 'message' => $e->getMessage()];
            }
        }
        return $results;
    }

    /** Revisión diaria: altas de contratos que empiezan hoy y bajas de contratos vencidos. */
    public function syncAll(?int $userId = null): array
    {
        $persons = $this->all("SELECT DISTINCT person_id FROM bh_cowork_client_members WHERE installation_id=? UNION SELECT person_id FROM bh_cowork_access_identities WHERE installation_id=?", [$this->installationId(), $this->installationId()]);
        $summary = ['pending' => 0, 'error' => 0, 'none' => 0, 'skipped' => 0, 'disabled' => 0];
        foreach ($persons as $r) {
            try {
                $status = $this->syncPerson((int) $r['person_id'], $userId)['status'];
            } catch (Throwable $e) {
                $status = 'error';
            }
            $summary[$status] = ($summary[$status] ?? 0) + 1;
        }
        return $summary;
    }

    public function identitiesForClient(int $clientId): array
    {
        $rows = $this->all("SELECT i.* FROM bh_cowork_access_identities i JOIN bh_cowork_client_members m ON m.person_id=i.person_id AND m.client_id=? WHERE i.installation_id=?", [$clientId, $this->installationId()]);
        $out = [];
        foreach ($rows as $r) {
            $r['pin'] = (string) (EdgeSecretStore::decrypt($r['pin_encrypted'] ?? null)['pin'] ?? '');
            $out[(int) $r['person_id']] = $r;
        }
        return $out;
    }

    // ------------------------------------------------------------------ QR de reservas y pases del día

    /** Encola el QR de una reserva. Devuelve un mensaje de estado (no lanza si UniFi no está disponible). */
    public function provisionBooking(int $bookingId, ?int $userId = null): string
    {
        $b = $this->one("SELECT b.*,a.name area_name,c.display_name client_name,p.display_name person_name,p.first_name,p.last_name,p.phone,p.email FROM bh_cowork_bookings b JOIN bh_areas a ON a.id=b.area_id JOIN bh_cowork_clients c ON c.id=b.client_id LEFT JOIN bh_people p ON p.id=b.person_id WHERE b.id=? AND b.installation_id=?", [$bookingId, $this->installationId()]);
        if (!$b) throw new RuntimeException('La reserva no existe.');
        if (!in_array($b['status'], ['confirmed', 'completed'], true)) return 'La reserva no está activa.';
        if (!$this->enabled()) return 'UniFi no está habilitado: la reserva no tiene QR.';
        $settings = $this->settings();
        if (empty($settings['booking_qr_enabled'])) return 'El QR por reserva está desactivado.';
        $doors = $this->doorSet([(int) $b['area_id']]);
        if ($doors === []) {
            $msg = 'Sin puertas UniFi para '.$b['area_name'].': marque la entrada como "puerta de visitantes" o asigne la puerta al espacio.';
            $this->exec("UPDATE bh_cowork_bookings SET access_status='warning',access_error=? WHERE id=?", [$msg, $bookingId]);
            return $msg;
        }
        $margin = max(0, (int) $settings['access_margin_minutes']) * 60;
        $start = max(time() - 60, (strtotime((string) $b['starts_at']) ?: time()) - $margin);
        $end = (strtotime((string) $b['ends_at']) ?: time()) + $margin;
        if ($end <= time()) return 'La reserva ya terminó.';
        $holder = trim((string) ($b['person_name'] ?? '')) !== '' ? (string) $b['person_name'] : (string) $b['client_name'];
        [$first, $last] = self::splitName($holder);
        $visitor = ['first_name' => $first, 'last_name' => $last, 'mobile_phone' => (string) ($b['phone'] ?? ''), 'email' => (string) ($b['email'] ?? ''), 'visitor_company' => (string) $b['client_name'], 'remarks' => 'Property Cowork · '.$b['booking_code'].' · '.$b['area_name'], 'visit_reason' => 'Others', 'start_time' => $start, 'end_time' => $end, 'resources' => array_map(static fn($d) => ['id' => $d['external_id'], 'type' => 'door'], $doors)];
        $q = $this->unifi()->queueCommand('unifi.access.visitor.provision', ['visitor' => $visitor, 'external_id' => (string) ($b['access_external_id'] ?? ''), 'context' => ['cowork_booking_id' => $bookingId, 'doors' => array_column($doors, 'access_point_id')]], $userId);
        $this->exec("UPDATE bh_cowork_bookings SET access_status='pending',access_command_uuid=?,access_error=NULL,access_revoked_at=NULL WHERE id=?", [(string) $q['command_uuid'], $bookingId]);
        return 'QR en preparación ('.count($doors).' puertas).';
    }

    public function revokeBooking(int $bookingId, ?int $userId = null): string
    {
        $b = $this->one('SELECT id,access_status,access_external_id,access_qr_path FROM bh_cowork_bookings WHERE id=? AND installation_id=?', [$bookingId, $this->installationId()]);
        if (!$b || $b['access_status'] === 'none') return '';
        $this->deleteQrFile((string) ($b['access_qr_path'] ?? ''));
        if (trim((string) $b['access_external_id']) === '' || !$this->enabled()) {
            // Si el alta sigue en cola, la respuesta del Edge disparará la baja (ver handleCommandCompletion).
            $this->exec("UPDATE bh_cowork_bookings SET access_status='revoked',access_qr_path=NULL,access_revoked_at=NOW() WHERE id=?", [$bookingId]);
            return 'QR anulado.';
        }
        $this->unifi()->queueCommand('unifi.access.visitor.revoke', ['external_id' => (string) $b['access_external_id'], 'context' => ['cowork_booking_id' => $bookingId]], $userId);
        $this->exec("UPDATE bh_cowork_bookings SET access_status='revoked',access_qr_path=NULL,access_revoked_at=NOW() WHERE id=?", [$bookingId]);
        return 'QR anulado en UniFi.';
    }

    /** Ventana de acceso de hoy para la persona según sus contratos mensuales (o null si hoy no le corresponde). */
    public function todayWindow(int $personId, ?DateTimeImmutable $now = null): ?array
    {
        $now ??= new DateTimeImmutable();
        $dow = (int) $now->format('N');
        $best = null;
        foreach ($this->memberContracts($personId) as $k) {
            if (!in_array((string) $dow, explode(',', (string) $k['access_days']), true)) continue;
            $start = new DateTimeImmutable($now->format('Y-m-d').' '.(!empty($k['access_start']) ? $k['access_start'] : '00:00:00'));
            $end = new DateTimeImmutable($now->format('Y-m-d').' '.(!empty($k['access_end']) ? $k['access_end'] : '23:59:59'));
            if ($end <= $now) continue;
            if ($best === null || $end > $best['end']) $best = ['start' => $start, 'end' => $end, 'contract' => $k];
        }
        return $best;
    }

    /** Pase QR del día para un miembro con contrato. Reutiliza el de hoy si ya existe. */
    public function dayPass(int $personId, ?int $userId = null): array
    {
        $existing = $this->one("SELECT * FROM bh_cowork_day_passes WHERE installation_id=? AND person_id=? AND pass_date=CURDATE()", [$this->installationId(), $personId]);
        if ($existing && in_array($existing['access_status'], ['pending', 'synced'], true)) return $existing;
        if (!$this->enabled()) throw new RuntimeException('El acceso con QR no está disponible en este momento.');
        $window = $this->todayWindow($personId);
        if (!$window) throw new RuntimeException('Hoy no tienes horario de acceso según tu contrato.');
        $k = $window['contract'];
        $doors = $this->doorSet([(int) ($k['area_id'] ?? 0)]);
        if ($doors === []) throw new RuntimeException('No hay puertas configuradas para tu acceso. Contacta a la administración.');
        $person = $this->one('SELECT display_name,phone,email FROM bh_people WHERE id=?', [$personId]);
        [$first, $last] = self::splitName((string) ($person['display_name'] ?? 'Miembro'));
        $margin = max(0, (int) $this->settings()['access_margin_minutes']) * 60;
        $start = max(time() - 60, $window['start']->getTimestamp() - $margin);
        $end = $window['end']->getTimestamp() + $margin;
        if ($existing) {
            $passId = (int) $existing['id'];
            $this->exec("UPDATE bh_cowork_day_passes SET client_id=?,contract_id=?,starts_at=?,ends_at=?,access_status='pending',access_error=NULL WHERE id=?", [(int) $k['client_id'], (int) $k['id'], date('Y-m-d H:i:s', $start), date('Y-m-d H:i:s', $end), $passId]);
        } else {
            $this->exec("INSERT INTO bh_cowork_day_passes (installation_id,public_uuid,person_id,client_id,contract_id,pass_date,starts_at,ends_at,access_status) VALUES (?,?,?,?,?,CURDATE(),?,?,'pending')", [$this->installationId(), self::uuid(), $personId, (int) $k['client_id'], (int) $k['id'], date('Y-m-d H:i:s', $start), date('Y-m-d H:i:s', $end)]);
            $passId = (int) $this->pdo->lastInsertId();
        }
        $visitor = ['first_name' => $first, 'last_name' => $last, 'mobile_phone' => (string) ($person['phone'] ?? ''), 'email' => (string) ($person['email'] ?? ''), 'visitor_company' => (string) $k['client_name'], 'remarks' => 'Property Cowork · pase del día · '.$k['contract_number'], 'visit_reason' => 'Others', 'start_time' => $start, 'end_time' => $end, 'resources' => array_map(static fn($d) => ['id' => $d['external_id'], 'type' => 'door'], $doors)];
        $q = $this->unifi()->queueCommand('unifi.access.visitor.provision', ['visitor' => $visitor, 'external_id' => (string) ($existing['access_external_id'] ?? ''), 'context' => ['cowork_day_pass_id' => $passId]], $userId);
        $this->exec('UPDATE bh_cowork_day_passes SET access_command_uuid=? WHERE id=?', [(string) $q['command_uuid'], $passId]);
        return $this->one('SELECT * FROM bh_cowork_day_passes WHERE id=?', [$passId]) ?? [];
    }

    /** Archivo QR de una reserva o pase, verificando que pertenezca a la persona (si se indica). */
    public function qrFile(string $kind, int $id, ?int $personId = null): ?array
    {
        $table = $kind === 'pass' ? 'bh_cowork_day_passes' : 'bh_cowork_bookings';
        $row = $this->one("SELECT person_id,access_qr_path,access_qr_mime,access_status FROM {$table} WHERE id=? AND installation_id=?", [$id, $this->installationId()]);
        if (!$row || $row['access_status'] === 'revoked') return null;
        if ($personId !== null && (int) $row['person_id'] !== $personId) return null;
        $rel = trim((string) ($row['access_qr_path'] ?? ''));
        if ($rel === '' || !str_starts_with($rel, self::QR_DIR.'/') || str_contains($rel, '..')) return null;
        $path = base_path($rel);
        return is_file($path) ? ['path' => $path, 'mime' => (string) ($row['access_qr_mime'] ?: 'image/png')] : null;
    }

    private function storeQr(string $uuid, array $qr): ?array
    {
        $bytes = base64_decode((string) ($qr['base64'] ?? ''), true);
        if ($bytes === false || strlen($bytes) < 32 || strlen($bytes) > 2 * 1024 * 1024) return null;
        $mime = str_starts_with($bytes, "\x89PNG") ? 'image/png' : (str_starts_with($bytes, "\xFF\xD8") ? 'image/jpeg' : '');
        if ($mime === '') return null;
        $dir = base_path(self::QR_DIR);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) throw new RuntimeException('No se pudo crear el directorio de QR Cowork.');
        $safe = preg_replace('/[^a-z0-9-]/', '', strtolower($uuid)) ?: bin2hex(random_bytes(8));
        $rel = self::QR_DIR.'/'.$safe.($mime === 'image/png' ? '.png' : '.jpg');
        if (file_put_contents(base_path($rel), $bytes) === false) throw new RuntimeException('No se pudo guardar el QR.');
        return ['path' => $rel, 'mime' => $mime];
    }

    private function deleteQrFile(string $rel): void
    {
        if ($rel !== '' && str_starts_with($rel, self::QR_DIR.'/') && !str_contains($rel, '..') && is_file(base_path($rel))) @unlink(base_path($rel));
    }

    // ------------------------------------------------------------------ respuestas del Edge

    public function handleCommandCompletion(string $type, array $ctx, bool $ok, array $res, string $error, string $commandUuid): array
    {
        // El QR en base64 no se conserva en la cola de comandos.
        if (isset($res['qr']['base64'])) {
            $safe = $res;
            unset($safe['qr']['base64']);
            $this->exec('UPDATE bh_edge_commands SET result_json=? WHERE command_uuid=?', [json_encode($safe, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $commandUuid]);
        }
        $err = $error !== '' ? mb_substr($error, 0, 250) : 'Error UniFi';
        if (!empty($ctx['cowork_booking_id']) || !empty($ctx['cowork_day_pass_id'])) {
            $isPass = !empty($ctx['cowork_day_pass_id']);
            $table = $isPass ? 'bh_cowork_day_passes' : 'bh_cowork_bookings';
            $id = (int) ($isPass ? $ctx['cowork_day_pass_id'] : $ctx['cowork_booking_id']);
            $row = $this->one("SELECT * FROM {$table} WHERE id=? AND installation_id=?", [$id, $this->installationId()]);
            if (!$row) return ['ignored' => true];
            if ($type === 'unifi.access.visitor.provision') {
                if (!$ok) {
                    $this->exec("UPDATE {$table} SET access_status='error',access_error=? WHERE id=?", [$err, $id]);
                    return ['status' => 'error'];
                }
                $visitorId = (string) ($res['visitor_id'] ?? '');
                $cancelled = !$isPass && ($row['status'] === 'cancelled' || $row['access_status'] === 'revoked');
                if ($cancelled) {
                    // Se canceló mientras el alta estaba en cola: dar de baja el visitante recién creado.
                    $this->exec("UPDATE {$table} SET access_external_id=?,access_status='revoked' WHERE id=?", [$visitorId, $id]);
                    if ($visitorId !== '') $this->unifi()->queueCommand('unifi.access.visitor.revoke', ['external_id' => $visitorId, 'context' => [$isPass ? 'cowork_day_pass_id' : 'cowork_booking_id' => $id]]);
                    return ['status' => 'revoked_after_cancel'];
                }
                $uuid = (string) ($row['public_uuid'] ?? '') ?: self::uuid();
                $stored = is_array($res['qr'] ?? null) ? $this->storeQr(($isPass ? 'pass-' : 'bk-').$uuid, (array) $res['qr']) : null;
                $this->exec("UPDATE {$table} SET access_status=?,access_external_id=?,access_error=?,access_qr_path=COALESCE(?,access_qr_path),access_qr_mime=COALESCE(?,access_qr_mime),access_revoked_at=NULL WHERE id=?",
                    [$stored ? 'synced' : 'warning', $visitorId ?: null, $stored ? null : 'Visitante creado sin imagen QR.', $stored['path'] ?? null, $stored['mime'] ?? null, $id]);
                if ($stored && !$isPass && class_exists('CoworkMessagingService')) {
                    try { (new CoworkMessagingService($this->pdo))->emit('booking.access_ready', ['booking_id' => $id, 'dedupe' => 'booking.access_ready:'.$id, 'expires_at' => $row['ends_at']]); } catch (Throwable $e) { ErrorReporter::report($e, ['operation' => 'cowork_access_ready_message']); }
                }
                return ['status' => $stored ? 'synced' : 'warning'];
            }
            if ($type === 'unifi.access.visitor.revoke') {
                $this->exec("UPDATE {$table} SET access_status=?,access_error=?,access_revoked_at=COALESCE(access_revoked_at,NOW()) WHERE id=?", [$ok ? 'revoked' : 'error', $ok ? null : $err, $id]);
                return ['status' => $ok ? 'revoked' : 'error'];
            }
        }
        if (!empty($ctx['cowork_identity_id'])) {
            $id = (int) $ctx['cowork_identity_id'];
            if ($type === 'unifi.access.member.sync') {
                if ($ok) {
                    $warn = implode(' · ', (array) ($res['warnings'] ?? []));
                    $this->exec("UPDATE bh_cowork_access_identities SET sync_status='synced',external_user_id=?,external_policy_id=?,external_schedule_id=?,last_error=?,synced_at=NOW() WHERE id=? AND command_uuid=?",
                        [(string) ($res['user_id'] ?? '') ?: null, (string) ($res['policy_id'] ?? '') ?: null, (string) ($res['schedule_id'] ?? '') ?: null, $warn !== '' ? mb_substr($warn, 0, 250) : null, $id, $commandUuid]);
                } else {
                    $this->exec("UPDATE bh_cowork_access_identities SET sync_status='error',last_error=? WHERE id=? AND command_uuid=?", [$err, $id, $commandUuid]);
                }
                return ['status' => $ok ? 'synced' : 'error'];
            }
            if ($type === 'unifi.access.member.disable') {
                $this->exec($ok ? "UPDATE bh_cowork_access_identities SET sync_status='disabled',external_policy_id=NULL,external_schedule_id=NULL,last_error=NULL,synced_at=NOW() WHERE id=? AND command_uuid=?" : "UPDATE bh_cowork_access_identities SET sync_status='error',last_error=? WHERE id=? AND command_uuid=?", $ok ? [$id, $commandUuid] : [$err, $id, $commandUuid]);
                return ['status' => $ok ? 'disabled' : 'error'];
            }
        }
        return [];
    }
}
