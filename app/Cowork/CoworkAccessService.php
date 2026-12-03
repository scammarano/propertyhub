<?php
declare(strict_types=1);

/**
 * Motor de credenciales del Cowork, independiente de la marca.
 *
 * Diseño primero, conexión después:
 *  - El área (oficina, sala) declara si tiene control de acceso.
 *  - Cada puerta (acceso Property) declara su papel: entrada principal, acceso de visitantes,
 *    emite credenciales, apertura desde la app. Detrás puede haber UniFi, ZKTeco, un relé u otro.
 *  - Para una persona o una reserva, Property calcula qué puertas le corresponden, las agrupa por
 *    sistema y entrega a cada uno lo que necesita:
 *      UniFi  → usuario permanente con horario y PIN / visitante con QR.
 *      ZKTeco → persona con número de tarjeta (QR generado por Property) / visitante con ese número.
 *      Relé u otros → sin credencial: apertura desde Mi Espacio o desde el panel.
 */
final class CoworkAccessService
{
    public const QR_DIR = 'storage/uploads/cowork-qr';
    public const VENDOR_LABELS = ['unifi' => 'UniFi Access', 'zkteco' => 'ZKTeco', 'relay' => 'Relé', 'none' => 'Sin conexión', 'other' => 'Otro sistema'];
    private const DAYS = [1 => 'monday', 2 => 'tuesday', 3 => 'wednesday', 4 => 'thursday', 5 => 'friday', 6 => 'saturday', 7 => 'sunday'];

    private ?int $installationId = null;
    private ?UniFiAccessOperationalService $unifi = null;
    private ?ZkBioOperationalService $zk = null;
    private ?array $doorCache = null;
    private array $enabledCache = [];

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

    private function zk(): ZkBioOperationalService
    {
        return $this->zk ??= new ZkBioOperationalService($this->pdo);
    }

    public function vendorEnabled(string $vendor): bool
    {
        if (!InstallationMode::isNode()) return false;
        return $this->enabledCache[$vendor] ??= match ($vendor) {
            'unifi' => $this->unifi()->enabled(),
            'zkteco' => $this->zk()->enabled(),
            default => false,
        };
    }

    /** Hay al menos un sistema de acceso que emite credenciales. */
    public function enabled(): bool
    {
        return $this->vendorEnabled('unifi') || $this->vendorEnabled('zkteco');
    }

    private function settings(): array
    {
        return (new CoworkService($this->pdo))->settings() + ['access_margin_minutes' => 15, 'booking_qr_enabled' => 1, 'member_sync_enabled' => 1, 'member_pin_enabled' => 1, 'zk_host_pin' => null, 'zk_dept_code' => null, 'card_number_digits' => 8];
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

    // ------------------------------------------------------------------ diseño: áreas y puertas

    /**
     * Todas las puertas con su sistema y su papel.
     * @return list<array<string,mixed>>
     */
    public function doors(bool $refresh = false): array
    {
        if ($this->doorCache !== null && !$refresh) return $this->doorCache;
        $rows = $this->all("SELECT ap.id,ap.name,ap.area_id,ap.status,ap.capabilities_json,ap.is_main_entrance,ap.visitor_access,ap.issues_credentials,ap.app_open,ap.credential_config_json,a.name area_name,a.access_control,
                ep.path_type,ep.external_id path_external_id,cd.code connector_code
            FROM bh_access_points ap
            LEFT JOIN bh_areas a ON a.id=ap.area_id
            LEFT JOIN bh_access_execution_paths ep ON ep.id=(SELECT ep2.id FROM bh_access_execution_paths ep2 WHERE ep2.access_point_id=ap.id AND ep2.enabled=1 ORDER BY ep2.is_primary DESC,ep2.priority,ep2.id LIMIT 1)
            LEFT JOIN bh_connector_instances ci ON ci.id=ep.connector_instance_id
            LEFT JOIN bh_connector_definitions cd ON cd.id=ci.connector_definition_id
            WHERE ap.installation_id=? AND ap.status<>'disabled' ORDER BY ap.name", [$this->installationId()]);
        $unifiMap = [];
        if ($this->vendorEnabled('unifi')) {
            foreach ($this->all("SELECT local_entity_id,external_id FROM bh_external_mappings WHERE installation_id=? AND connector_instance_id=? AND local_entity_type='access_point' AND external_object_type='door'", [$this->installationId(), $this->unifi()->connectorId()]) as $m) $unifiMap[(int) $m['local_entity_id']] = (string) $m['external_id'];
        }
        $out = [];
        foreach ($rows as $r) {
            $code = $r['connector_code'] ? DesiredConnectorPolicy::canonical((string) $r['connector_code']) : '';
            if (isset($unifiMap[(int) $r['id']])) $code = 'unifi';
            $vendor = match (true) {
                $code === 'unifi' => 'unifi',
                $code === 'zkteco' => 'zkteco',
                in_array($code, ['generic_relay', 'sonoff', 'vimar'], true), in_array((string) $r['path_type'], ['parallel_relay', 'relay_to_controller_input', 'local_io'], true) => 'relay',
                $code !== '' => 'other',
                default => 'none',
            };
            $config = json_decode((string) ($r['credential_config_json'] ?? ''), true) ?: [];
            $out[] = [
                'access_point_id' => (int) $r['id'],
                'name' => (string) $r['name'],
                'area_id' => $r['area_id'] !== null ? (int) $r['area_id'] : null,
                'area_name' => $r['area_name'],
                'vendor' => $vendor,
                'external_id' => $vendor === 'unifi' ? ($unifiMap[(int) $r['id']] ?? (string) $r['path_external_id']) : (string) $r['path_external_id'],
                'main' => (bool) $r['is_main_entrance'],
                'visitor' => (bool) $r['visitor_access'],
                'issues_credentials' => (bool) $r['issues_credentials'],
                'app_open' => (bool) $r['app_open'],
                'config' => $config,
                'can_issue' => (bool) $r['issues_credentials'] && in_array($vendor, ['unifi', 'zkteco'], true) && $this->vendorEnabled($vendor),
                'can_remote_open' => in_array($vendor, ['unifi', 'zkteco'], true) && $this->vendorEnabled($vendor),
                'reads_qr' => in_array($vendor, ['unifi', 'zkteco'], true),
            ];
        }
        return $this->doorCache = $out;
    }

    public function saveDoorRoles(int $accessPointId, array $data): void
    {
        $row = $this->one('SELECT id,credential_config_json,capabilities_json FROM bh_access_points WHERE id=? AND installation_id=?', [$accessPointId, $this->installationId()]);
        if (!$row) throw new RuntimeException('La puerta no existe.');
        $config = json_decode((string) ($row['credential_config_json'] ?? ''), true) ?: [];
        if (array_key_exists('zk_access_level_ids', $data)) {
            $levels = array_values(array_unique(array_filter(array_map('trim', explode(',', (string) $data['zk_access_level_ids'])))));
            foreach ($levels as $l) if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $l)) throw new InvalidArgumentException('Nivel de acceso ZKTeco no válido: '.$l);
            $config['zk_access_level_ids'] = $levels;
        }
        $areaId = array_key_exists('area_id', $data) ? (int) $data['area_id'] : -1;
        $sets = 'is_main_entrance=?,visitor_access=?,issues_credentials=?,app_open=?,credential_config_json=?';
        $params = [!empty($data['is_main_entrance']) ? 1 : 0, !empty($data['visitor_access']) ? 1 : 0, !empty($data['issues_credentials']) ? 1 : 0, !empty($data['app_open']) ? 1 : 0, json_encode($config)];
        if ($areaId >= 0) {
            if ($areaId > 0 && !$this->one('SELECT id FROM bh_areas WHERE id=? AND installation_id=?', [$areaId, $this->installationId()])) throw new RuntimeException('El área no existe.');
            $sets .= ',area_id=?';
            $params[] = $areaId > 0 ? $areaId : null;
        }
        // Mantiene alineada la marca histórica de UniFi con el rol de visitantes.
        $caps = json_decode((string) ($row['capabilities_json'] ?? ''), true) ?: [];
        if (array_key_exists('unifi_visitor_default', $caps) || !empty($data['visitor_access'])) {
            $caps['unifi_visitor_default'] = !empty($data['visitor_access']);
            $sets .= ',capabilities_json=?';
            $params[] = json_encode($caps);
        }
        $params[] = $accessPointId;
        $this->exec("UPDATE bh_access_points SET {$sets} WHERE id=?", $params);
        if ($areaId > 0) $this->exec("UPDATE bh_areas SET access_control='controlled' WHERE id=?", [$areaId]);
        $this->doorCache = null;
    }

    public function areas(): array
    {
        return $this->all("SELECT a.id,a.code,a.name,a.area_type,a.is_reservable,a.access_control,a.status,(SELECT COUNT(*) FROM bh_access_points ap WHERE ap.area_id=a.id AND ap.status<>'disabled') doors FROM bh_areas a WHERE a.installation_id=? AND a.status='active' ORDER BY FIELD(a.area_type,'office') DESC,a.name", [$this->installationId()]);
    }

    public function saveAreaAccess(int $areaId, string $mode): void
    {
        $mode = $mode === 'controlled' ? 'controlled' : 'none';
        $this->exec('UPDATE bh_areas SET access_control=? WHERE id=? AND installation_id=?', [$mode, $areaId, $this->installationId()]);
    }

    /** Avisos de diseño: áreas controladas sin puerta, puertas sin conexión, etc. */
    public function designWarnings(): array
    {
        $w = [];
        foreach ($this->areas() as $a) {
            if ($a['access_control'] === 'controlled' && (int) $a['doors'] === 0) $w[] = $a['name'].' tiene control de acceso pero ninguna puerta asignada.';
            if ($a['access_control'] === 'none' && (int) $a['doors'] > 0) $w[] = $a['name'].' tiene puerta asignada pero está marcada sin control de acceso: sus reservas no generan credencial.';
        }
        $doors = $this->doors();
        if ($doors && !array_filter($doors, static fn($d) => $d['main'])) $w[] = 'Ninguna puerta está marcada como entrada principal.';
        foreach ($doors as $d) {
            if ($d['vendor'] === 'none') $w[] = 'La puerta '.$d['name'].' no está conectada a ningún sistema.';
            elseif ($d['vendor'] === 'relay') $w[] = 'La puerta '.$d['name'].' es de relé: no emite credenciales y la apertura desde la app requiere un ejecutor de relé.';
            elseif (in_array($d['vendor'], ['unifi', 'zkteco'], true) && !$this->vendorEnabled($d['vendor'])) $w[] = 'La puerta '.$d['name'].' usa '.self::VENDOR_LABELS[$d['vendor']].', que no está habilitado en el Node.';
            if ($d['vendor'] === 'zkteco' && empty($d['config']['zk_access_level_ids'])) $w[] = 'La puerta ZKTeco '.$d['name'].' no tiene nivel de acceso ZKBio asignado.';
        }
        if (array_filter($doors, static fn($d) => $d['vendor'] === 'zkteco')) {
            $s = $this->settings();
            if (trim((string) $s['zk_dept_code']) === '') $w[] = 'Falta el departamento ZKBio del Cowork (para dar de alta miembros en ZKTeco).';
            if (trim((string) $s['zk_host_pin']) === '') $w[] = 'Falta la persona anfitriona ZKBio (para visitantes y reservas en ZKTeco).';
        }
        return $w;
    }

    /**
     * Puertas que corresponden a un propósito.
     * - member: entradas principales + puertas de las áreas (oficinas) del contrato.
     * - visitor: accesos de visitantes + puertas de las áreas reservadas (si el área es controlada).
     */
    private function doorSet(array $areaIds, string $purpose): array
    {
        $areas = [];
        $ids = implode(',', array_unique(array_filter(array_map('intval', $areaIds))));
        if ($ids !== '') foreach ($this->all("SELECT id FROM bh_areas WHERE id IN ({$ids}) AND access_control='controlled'") as $a) $areas[(int) $a['id']] = true;
        $out = [];
        foreach ($this->doors() as $d) {
            $entrance = $purpose === 'member' ? $d['main'] : $d['visitor'];
            if ($entrance || ($d['area_id'] !== null && isset($areas[$d['area_id']]))) $out[$d['access_point_id']] = $d;
        }
        return array_values($out);
    }

    private static function byVendor(array $doors): array
    {
        $g = [];
        foreach ($doors as $d) $g[$d['vendor']][] = $d;
        return $g;
    }

    private static function zkLevels(array $doors): array
    {
        $levels = [];
        foreach ($doors as $d) foreach ((array) ($d['config']['zk_access_level_ids'] ?? []) as $l) $levels[(string) $l] = true;
        return array_keys($levels);
    }

    /** Número de credencial único que asigna Property (los lectores QR/Wiegand lo leen como tarjeta). */
    private function newCardNumber(): string
    {
        $digits = max(6, min(10, (int) $this->settings()['card_number_digits']));
        $min = 10 ** ($digits - 1);
        $max = $digits >= 10 ? 4294967295 : 10 ** $digits - 1;
        if ($digits <= 8) $max = min($max, 16777215); // cabe en 24 bits (Wiegand 26 con código de sitio)
        for ($i = 0; $i < 50; $i++) {
            $n = (string) random_int($min, $max);
            $used = $this->one("SELECT 1 x FROM bh_cowork_credentials WHERE installation_id=? AND card_number=? UNION SELECT 1 FROM bh_cowork_access_identities WHERE installation_id=? AND card_number=? LIMIT 1", [$this->installationId(), $n, $this->installationId(), $n]);
            if (!$used) return $n;
        }
        throw new RuntimeException('No fue posible generar un número de credencial único.');
    }

    private function storeQrBytes(string $name, string $bytes): array
    {
        $mime = str_starts_with($bytes, "\x89PNG") ? 'image/png' : (str_starts_with($bytes, "\xFF\xD8") ? 'image/jpeg' : '');
        if ($mime === '') throw new RuntimeException('Imagen QR no válida.');
        $dir = base_path(self::QR_DIR);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) throw new RuntimeException('No se pudo crear el directorio de QR Cowork.');
        $safe = preg_replace('/[^a-z0-9-]/', '', strtolower($name)) ?: bin2hex(random_bytes(8));
        $rel = self::QR_DIR.'/'.$safe.($mime === 'image/png' ? '.png' : '.jpg');
        if (file_put_contents(base_path($rel), $bytes) === false) throw new RuntimeException('No se pudo guardar el QR.');
        return ['path' => $rel, 'mime' => $mime];
    }

    private function storeVendorQr(string $name, array $qr): ?array
    {
        $bytes = base64_decode((string) ($qr['base64'] ?? ''), true);
        if ($bytes === false || strlen($bytes) < 32 || strlen($bytes) > 2 * 1024 * 1024) return null;
        try {
            return $this->storeQrBytes($name, $bytes);
        } catch (Throwable) {
            return null;
        }
    }

    private function deleteQrFile(?string $rel): void
    {
        $rel = (string) $rel;
        if ($rel !== '' && str_starts_with($rel, self::QR_DIR.'/') && !str_contains($rel, '..') && is_file(base_path($rel))) @unlink(base_path($rel));
    }

    // ------------------------------------------------------------------ miembros permanentes

    /** Contratos mensuales vigentes que dan acceso físico a la persona. */
    public function memberContracts(int $personId): array
    {
        return $this->all("SELECT k.*,c.display_name client_name,a.name area_name FROM bh_cowork_contracts k JOIN bh_cowork_clients c ON c.id=k.client_id JOIN bh_cowork_client_members m ON m.client_id=k.client_id AND m.person_id=? AND m.status='active' LEFT JOIN bh_areas a ON a.id=k.area_id
            WHERE k.installation_id=? AND c.status='active' AND k.status='active' AND k.rental_mode='monthly' AND k.space_kind<>'virtual_office' AND k.starts_on<=CURDATE() AND COALESCE(k.ends_on,'9999-12-31')>=CURDATE() ORDER BY k.starts_on",
            [$personId, $this->installationId()]);
    }

    /** Horario semanal combinando los contratos (une rangos que se solapan). */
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

    public function identity(int $personId, string $provider = 'unifi'): ?array
    {
        $row = $this->one('SELECT * FROM bh_cowork_access_identities WHERE installation_id=? AND person_id=? AND provider=?', [$this->installationId(), $personId, $provider]);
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

    private function upsertIdentity(int $personId, string $provider, array $fields = []): array
    {
        $this->exec('INSERT INTO bh_cowork_access_identities (installation_id,person_id,provider) VALUES (?,?,?) ON DUPLICATE KEY UPDATE id=id', [$this->installationId(), $personId, $provider]);
        if ($fields) {
            $sets = implode(',', array_map(static fn($k) => $k.'=?', array_keys($fields)));
            $this->exec("UPDATE bh_cowork_access_identities SET {$sets} WHERE installation_id=? AND person_id=? AND provider=?", array_merge(array_values($fields), [$this->installationId(), $personId, $provider]));
        }
        return $this->identity($personId, $provider) ?? [];
    }

    /**
     * Alinea cada sistema con lo que corresponde hoy a la persona.
     * @return array{status:string,message:string,vendors?:array}
     */
    public function syncPerson(int $personId, ?int $userId = null, bool $regeneratePin = false): array
    {
        if (!$this->enabled()) return ['status' => 'skipped', 'message' => 'No hay sistemas de acceso habilitados en este Node.'];
        $settings = $this->settings();
        if (empty($settings['member_sync_enabled'])) return ['status' => 'skipped', 'message' => 'El alta automática de miembros está desactivada.'];
        $person = $this->one('SELECT id,public_uuid,first_name,last_name,display_name,email FROM bh_people WHERE id=? AND installation_id=?', [$personId, $this->installationId()]);
        if (!$person) throw new RuntimeException('La persona no existe.');
        $contracts = $this->memberContracts($personId);
        $groups = $contracts ? self::byVendor(array_filter($this->doorSet(array_column($contracts, 'area_id'), 'member'), static fn($d) => $d['can_issue'])) : [];
        $results = [];
        foreach (['unifi', 'zkteco'] as $vendor) {
            if (!$this->vendorEnabled($vendor)) continue;
            $doors = $groups[$vendor] ?? [];
            try {
                $results[$vendor] = $doors
                    ? ($vendor === 'unifi' ? $this->syncUnifiMember($person, $contracts, $doors, $userId, $regeneratePin) : $this->syncZkMember($person, $contracts, $doors, $userId))
                    : $this->disableMember($personId, $vendor, $userId);
            } catch (Throwable $e) {
                $this->upsertIdentity($personId, $vendor, ['sync_status' => 'error', 'desired_state' => 'active', 'last_error' => mb_substr($e->getMessage(), 0, 250)]);
                $results[$vendor] = ['status' => 'error', 'message' => self::VENDOR_LABELS[$vendor].': '.$e->getMessage()];
            }
        }
        $messages = implode(' · ', array_filter(array_column($results, 'message')));
        if (!$contracts) return ['status' => 'none', 'message' => $messages ?: 'Sin contrato con acceso físico.', 'vendors' => $results];
        if (!$groups) return ['status' => 'error', 'message' => 'No hay puertas que emitan credenciales para este miembro: marque la entrada principal o asigne la puerta de su oficina.', 'vendors' => $results];
        $errors = array_filter($results, static fn($r) => $r['status'] === 'error');
        return ['status' => $errors ? 'error' : 'pending', 'message' => $messages, 'vendors' => $results];
    }

    private function syncUnifiMember(array $person, array $contracts, array $doors, ?int $userId, bool $regeneratePin): array
    {
        $settings = $this->settings();
        $personId = (int) $person['id'];
        $identity = $this->identity($personId, 'unifi') ?: $this->upsertIdentity($personId, 'unifi', ['desired_state' => 'active']);
        $pin = (string) ($identity['pin'] ?? '');
        if (!empty($settings['member_pin_enabled']) && ($pin === '' || $regeneratePin)) {
            $pin = $this->newPin();
            $this->exec('UPDATE bh_cowork_access_identities SET pin_encrypted=? WHERE id=?', [EdgeSecretStore::encrypt(['pin' => $pin]), (int) $identity['id']]);
        }
        $first = trim((string) $person['first_name']) ?: self::splitName((string) $person['display_name'])[0];
        $last = trim((string) $person['last_name']) ?: self::splitName((string) $person['display_name'])[1];
        $week = self::weekSchedule($contracts);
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
        return ['status' => 'pending', 'message' => 'UniFi: alta en cola ('.count($doors).' puertas)'];
    }

    private function syncZkMember(array $person, array $contracts, array $doors, ?int $userId): array
    {
        $settings = $this->settings();
        $personId = (int) $person['id'];
        $dept = trim((string) ($settings['zk_dept_code'] ?? ''));
        if ($dept === '') throw new RuntimeException('configure el departamento ZKBio del Cowork en Acceso y Mi Espacio.');
        $levels = self::zkLevels($doors);
        if (!$levels) throw new RuntimeException('las puertas ZKTeco no tienen nivel de acceso asignado.');
        $identity = $this->identity($personId, 'zkteco') ?: $this->upsertIdentity($personId, 'zkteco', ['desired_state' => 'active']);
        $card = (string) ($identity['card_number'] ?? '') ?: $this->newCardNumber();
        $pin = (string) ($identity['external_user_id'] ?? '') ?: 'CW'.$personId;
        $starts = min(array_column($contracts, 'starts_on'));
        $ends = array_filter(array_column($contracts, 'ends_on'));
        $openEnded = count($ends) < count($contracts);
        $body = ['pin' => $pin, 'deptCode' => $dept, 'name' => (string) ($person['first_name'] ?: $person['display_name']), 'lastName' => (string) ($person['last_name'] ?? ''), 'gender' => '', 'cardNo' => $card, 'personPhoto' => '', 'accLevelIds' => implode(',', $levels), 'accStartTime' => $starts.' 00:00:00', 'accEndTime' => $openEnded ? '' : max($ends).' 23:59:59'];
        $q = $this->zk()->queueCommand('zkbio.create_person', ['person' => $body, 'context' => ['cowork_identity_id' => (int) $identity['id']]], $userId);
        $this->exec("UPDATE bh_cowork_access_identities SET desired_state='active',sync_status='pending',command_uuid=?,last_error=NULL,external_user_id=?,card_number=?,doors_json=?,contracts_json=?,schedule_json=? WHERE id=?",
            [(string) $q['command_uuid'], $pin, $card, json_encode(array_map(static fn($d) => ['id' => $d['access_point_id'], 'name' => $d['name']], $doors), JSON_UNESCAPED_UNICODE), json_encode(array_column($contracts, 'contract_number')), json_encode(['zk_levels' => $levels]), (int) $identity['id']]);
        return ['status' => 'pending', 'message' => 'ZKTeco: alta en cola ('.count($doors).' puertas)'];
    }

    private function disableMember(int $personId, string $vendor, ?int $userId): array
    {
        $identity = $this->identity($personId, $vendor);
        if (!$identity || ($identity['desired_state'] === 'disabled' && $identity['sync_status'] === 'disabled')) return ['status' => 'none', 'message' => ''];
        if (trim((string) $identity['external_user_id']) === '' || empty($identity['synced_at'])) {
            $this->exec("UPDATE bh_cowork_access_identities SET desired_state='disabled',sync_status='disabled',command_uuid=NULL,last_error=NULL WHERE id=?", [(int) $identity['id']]);
            return ['status' => 'disabled', 'message' => self::VENDOR_LABELS[$vendor].': acceso retirado'];
        }
        if ($vendor === 'unifi') {
            $q = $this->unifi()->queueCommand('unifi.access.member.disable', ['external_user_id' => $identity['external_user_id'], 'external_policy_id' => $identity['external_policy_id'], 'external_schedule_id' => $identity['external_schedule_id'], 'context' => ['cowork_identity_id' => (int) $identity['id']]], $userId);
        } else {
            $settings = $this->settings();
            $person = $this->one('SELECT first_name,last_name,display_name FROM bh_people WHERE id=?', [$personId]) ?? [];
            // ZKBio no expone baja por API: se actualiza la persona sin niveles y con vigencia vencida.
            $body = ['pin' => (string) $identity['external_user_id'], 'deptCode' => (string) ($settings['zk_dept_code'] ?? ''), 'name' => (string) (($person['first_name'] ?? '') ?: ($person['display_name'] ?? 'Miembro')), 'lastName' => (string) ($person['last_name'] ?? ''), 'gender' => '', 'cardNo' => (string) $identity['card_number'], 'personPhoto' => '', 'accLevelIds' => '', 'accStartTime' => date('Y-m-d 00:00:00', strtotime('-1 day')), 'accEndTime' => date('Y-m-d H:i:s')];
            $q = $this->zk()->queueCommand('zkbio.create_person', ['person' => $body, 'context' => ['cowork_identity_id' => (int) $identity['id'], 'cowork_disable' => true]], $userId);
        }
        $this->exec("UPDATE bh_cowork_access_identities SET desired_state='disabled',sync_status='pending',command_uuid=?,last_error=NULL WHERE id=?", [(string) $q['command_uuid'], (int) $identity['id']]);
        return ['status' => 'pending', 'message' => self::VENDOR_LABELS[$vendor].': baja en cola'];
    }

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

    /** Identidades de los miembros de un cliente: [person_id][proveedor] => fila. */
    public function identitiesForClient(int $clientId): array
    {
        $rows = $this->all("SELECT i.* FROM bh_cowork_access_identities i JOIN bh_cowork_client_members m ON m.person_id=i.person_id AND m.client_id=? WHERE i.installation_id=?", [$clientId, $this->installationId()]);
        $out = [];
        foreach ($rows as $r) {
            $r['pin'] = (string) (EdgeSecretStore::decrypt($r['pin_encrypted'] ?? null)['pin'] ?? '');
            $out[(int) $r['person_id']][(string) $r['provider']] = $r;
        }
        return $out;
    }

    // ------------------------------------------------------------------ credenciales por reserva y pase del día

    public function credentials(string $ownerType, int $ownerId): array
    {
        return $this->all("SELECT * FROM bh_cowork_credentials WHERE installation_id=? AND owner_type=? AND owner_id=? ORDER BY FIELD(vendor,'unifi','zkteco'),id", [$this->installationId(), $ownerType, $ownerId]);
    }

    /** Estado agregado de las credenciales de una reserva o pase. */
    private function refreshAggregate(string $ownerType, int $ownerId): void
    {
        $creds = $this->credentials($ownerType, $ownerId);
        $status = 'none';
        $error = null;
        if ($creds) {
            $set = array_column($creds, 'status');
            $status = match (true) {
                in_array('pending', $set, true) => 'pending',
                in_array('error', $set, true) => 'error',
                in_array('warning', $set, true) => 'warning',
                !array_diff($set, ['revoked']) => 'revoked',
                default => 'synced',
            };
            $errors = array_filter(array_map(static fn($c) => $c['error'] && $c['status'] !== 'revoked' ? (self::VENDOR_LABELS[$c['vendor']] ?? $c['vendor']).': '.$c['error'] : null, $creds));
            $error = $errors ? mb_substr(implode(' · ', $errors), 0, 250) : null;
        }
        $table = $ownerType === 'day_pass' ? 'bh_cowork_day_passes' : 'bh_cowork_bookings';
        $this->exec("UPDATE {$table} SET access_status=?,access_error=? WHERE id=?", [$status, $error, $ownerId]);
    }

    private function upsertCredential(string $ownerType, int $ownerId, ?int $personId, string $vendor, array $fields): array
    {
        $existing = $this->one('SELECT * FROM bh_cowork_credentials WHERE installation_id=? AND owner_type=? AND owner_id=? AND vendor=?', [$this->installationId(), $ownerType, $ownerId, $vendor]);
        if (!$existing) {
            $this->exec('INSERT INTO bh_cowork_credentials (installation_id,public_uuid,owner_type,owner_id,person_id,vendor) VALUES (?,?,?,?,?,?)', [$this->installationId(), self::uuid(), $ownerType, $ownerId, $personId, $vendor]);
            $existing = $this->one('SELECT * FROM bh_cowork_credentials WHERE id=?', [(int) $this->pdo->lastInsertId()]);
        }
        if ($fields) {
            $sets = implode(',', array_map(static fn($k) => $k.'=?', array_keys($fields)));
            $this->exec("UPDATE bh_cowork_credentials SET {$sets} WHERE id=?", array_merge(array_values($fields), [(int) $existing['id']]));
        }
        return $this->one('SELECT * FROM bh_cowork_credentials WHERE id=?', [(int) $existing['id']]) ?? [];
    }

    /**
     * Emite las credenciales de una ventana de acceso (reserva o pase) en cada sistema involucrado.
     */
    private function issueWindow(array $o, ?int $userId): array
    {
        $msgs = [];
        foreach (self::byVendor($o['doors']) as $vendor => $doors) {
            $issuing = array_values(array_filter($doors, static fn($d) => $d['can_issue']));
            if (!$issuing) continue;
            $window = ['valid_from' => date('Y-m-d H:i:s', $o['start']), 'valid_until' => date('Y-m-d H:i:s', $o['end']), 'doors_json' => json_encode(array_map(static fn($d) => ['id' => $d['access_point_id'], 'name' => $d['name']], $issuing), JSON_UNESCAPED_UNICODE)];
            if ($vendor === 'unifi') {
                $cred = $this->upsertCredential($o['type'], $o['id'], $o['person_id'], 'unifi', $window + ['status' => 'pending', 'error' => null]);
                [$first, $last] = self::splitName($o['person_name']);
                $visitor = ['first_name' => $first, 'last_name' => $last, 'mobile_phone' => $o['phone'], 'email' => $o['email'], 'visitor_company' => $o['company'], 'remarks' => $o['remarks'], 'visit_reason' => 'Others', 'start_time' => $o['start'], 'end_time' => $o['end'], 'resources' => array_map(static fn($d) => ['id' => $d['external_id'], 'type' => 'door'], $issuing)];
                $q = $this->unifi()->queueCommand('unifi.access.visitor.provision', ['visitor' => $visitor, 'external_id' => (string) ($cred['external_id'] ?? ''), 'context' => ['cowork_credential_id' => (int) $cred['id']]], $userId);
                $this->exec('UPDATE bh_cowork_credentials SET command_uuid=? WHERE id=?', [(string) $q['command_uuid'], (int) $cred['id']]);
                $msgs[] = 'UniFi en preparación';
            } elseif ($vendor === 'zkteco') {
                $settings = $this->settings();
                $cred = $this->upsertCredential($o['type'], $o['id'], $o['person_id'], 'zkteco', $window + ['status' => 'pending', 'error' => null]);
                $card = (string) ($cred['card_number'] ?? '') ?: $this->newCardNumber();
                // QR generado por Property con el número de tarjeta: los lectores QR ZKTeco lo leen como una tarjeta.
                $stored = $this->storeQrBytes('zk-'.$cred['public_uuid'], QrCode::png($card, 10));
                $host = '';
                if ($o['person_id']) {
                    $zi = $this->identity((int) $o['person_id'], 'zkteco');
                    if ($zi && $zi['sync_status'] === 'synced' && $zi['desired_state'] === 'active') $host = (string) $zi['external_user_id'];
                }
                if ($host === '') $host = trim((string) ($settings['zk_host_pin'] ?? ''));
                if ($host === '') {
                    $this->exec("UPDATE bh_cowork_credentials SET card_number=?,qr_path=?,qr_mime=?,status='error',error=? WHERE id=?", [$card, $stored['path'], $stored['mime'], 'Configure la persona anfitriona ZKBio del Cowork.', (int) $cred['id']]);
                    $msgs[] = 'ZKTeco sin anfitrión configurado';
                    continue;
                }
                $body = ['persPersonPin' => $host, 'certType' => '8', 'certNum' => mb_substr((string) ($o['code'] ?? $card), 0, 30), 'visEmpName' => mb_substr($o['person_name'], 0, 50), 'visitEmpPhone' => $o['phone'], 'company' => mb_substr($o['company'], 0, 50), 'visitReason' => 'Property Cowork', 'visitorCount' => '1', 'startTime' => date('Y-m-d H:i:s', $o['start']), 'endTime' => date('Y-m-d H:i:s', $o['end']), 'cardNo' => $card, 'visLevels' => implode(',', self::zkLevels($issuing))];
                $q = $this->zk()->queueCommand('zkbio.create_visitor', ['visitor' => $body, 'context' => ['cowork_credential_id' => (int) $cred['id']]], $userId);
                $this->exec('UPDATE bh_cowork_credentials SET card_number=?,qr_path=?,qr_mime=?,command_uuid=? WHERE id=?', [$card, $stored['path'], $stored['mime'], (string) $q['command_uuid'], (int) $cred['id']]);
                $msgs[] = 'ZKTeco en preparación';
            }
        }
        $this->refreshAggregate($o['type'], $o['id']);
        return $msgs;
    }

    public function provisionBooking(int $bookingId, ?int $userId = null): string
    {
        $b = $this->one("SELECT b.*,a.name area_name,c.display_name client_name,p.display_name person_name,p.phone,p.email FROM bh_cowork_bookings b JOIN bh_areas a ON a.id=b.area_id JOIN bh_cowork_clients c ON c.id=b.client_id LEFT JOIN bh_people p ON p.id=b.person_id WHERE b.id=? AND b.installation_id=?", [$bookingId, $this->installationId()]);
        if (!$b) throw new RuntimeException('La reserva no existe.');
        if (!in_array($b['status'], ['confirmed', 'completed'], true)) return 'La reserva no está activa.';
        $settings = $this->settings();
        if (empty($settings['booking_qr_enabled'])) return 'El QR por reserva está desactivado.';
        $doors = $this->doorSet([(int) $b['area_id']], 'visitor');
        if (!array_filter($doors, static fn($d) => $d['can_issue'])) {
            $this->exec("UPDATE bh_cowork_bookings SET access_status='none',access_error=NULL WHERE id=?", [$bookingId]);
            return $doors ? 'Las puertas de esta reserva se abren desde la app; no requieren QR.' : $b['area_name'].' no tiene control de acceso: la reserva no lleva credencial.';
        }
        $margin = max(0, (int) $settings['access_margin_minutes']) * 60;
        $start = max(time() - 60, (strtotime((string) $b['starts_at']) ?: time()) - $margin);
        $end = (strtotime((string) $b['ends_at']) ?: time()) + $margin;
        if ($end <= time()) return 'La reserva ya terminó.';
        $msgs = $this->issueWindow(['type' => 'booking', 'id' => $bookingId, 'person_id' => $b['person_id'] ? (int) $b['person_id'] : null, 'person_name' => (string) ($b['person_name'] ?: $b['client_name']), 'phone' => (string) ($b['phone'] ?? ''), 'email' => (string) ($b['email'] ?? ''), 'company' => (string) $b['client_name'], 'remarks' => 'Property Cowork · '.$b['booking_code'].' · '.$b['area_name'], 'code' => $b['booking_code'], 'start' => $start, 'end' => $end, 'doors' => $doors], $userId);
        return $msgs ? 'Credenciales: '.implode(', ', $msgs).'.' : '';
    }

    public function revokeBooking(int $bookingId, ?int $userId = null): string
    {
        return $this->revokeOwner('booking', $bookingId, $userId);
    }

    private function revokeOwner(string $ownerType, int $ownerId, ?int $userId): string
    {
        $msgs = [];
        foreach ($this->credentials($ownerType, $ownerId) as $c) {
            if ($c['status'] === 'revoked') continue;
            $this->deleteQrFile($c['qr_path']);
            $note = null;
            if ($c['vendor'] === 'unifi' && trim((string) $c['external_id']) !== '' && $this->vendorEnabled('unifi')) {
                $this->unifi()->queueCommand('unifi.access.visitor.revoke', ['external_id' => (string) $c['external_id'], 'context' => ['cowork_credential_id' => (int) $c['id']]], $userId);
                $msgs[] = 'UniFi anulado';
            } elseif ($c['vendor'] === 'zkteco') {
                $note = 'ZKBio no permite anular visitantes por API; la credencial vence a su hora de fin.';
                $msgs[] = 'ZKTeco vence a su hora de fin';
            }
            $this->exec("UPDATE bh_cowork_credentials SET status='revoked',qr_path=NULL,error=? WHERE id=?", [$note, (int) $c['id']]);
        }
        $table = $ownerType === 'day_pass' ? 'bh_cowork_day_passes' : 'bh_cowork_bookings';
        $this->exec("UPDATE {$table} SET access_status=IF(access_status='none','none','revoked'),access_revoked_at=NOW() WHERE id=?", [$ownerId]);
        return $msgs ? implode(', ', $msgs).'.' : '';
    }

    /** Ventana de acceso de hoy para la persona según sus contratos mensuales. */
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

    /**
     * Pase del día: credenciales QR válidas hoy en el horario del contrato. Donde el miembro ya
     * tiene credencial permanente con QR (ZKTeco), se usa esa y no se crea otra.
     */
    public function dayPass(int $personId, ?int $userId = null): array
    {
        $existing = $this->one("SELECT * FROM bh_cowork_day_passes WHERE installation_id=? AND person_id=? AND pass_date=CURDATE()", [$this->installationId(), $personId]);
        if ($existing && in_array($existing['access_status'], ['pending', 'synced'], true)) return $existing;
        if (!$this->enabled()) throw new RuntimeException('El acceso con QR no está disponible en este momento.');
        $window = $this->todayWindow($personId);
        if (!$window) throw new RuntimeException('Hoy no tienes horario de acceso según tu contrato.');
        $k = $window['contract'];
        $zkSynced = ($this->identity($personId, 'zkteco')['sync_status'] ?? '') === 'synced';
        $doors = array_values(array_filter($this->doorSet(array_column($this->memberContracts($personId), 'area_id'), 'member'), static fn($d) => $d['can_issue'] && !($d['vendor'] === 'zkteco' && $zkSynced)));
        if (!$doors) {
            if ($zkSynced) throw new RuntimeException('Usa tu QR permanente: ya abre todas tus puertas.');
            throw new RuntimeException('No hay puertas que emitan QR para tu acceso. Contacta a la administración.');
        }
        $person = $this->one('SELECT display_name,phone,email FROM bh_people WHERE id=?', [$personId]);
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
        $this->issueWindow(['type' => 'day_pass', 'id' => $passId, 'person_id' => $personId, 'person_name' => (string) ($person['display_name'] ?? 'Miembro'), 'phone' => (string) ($person['phone'] ?? ''), 'email' => (string) ($person['email'] ?? ''), 'company' => (string) $k['client_name'], 'remarks' => 'Property Cowork · pase del día · '.$k['contract_number'], 'code' => 'PD'.$passId, 'start' => $start, 'end' => $end, 'doors' => $doors], $userId);
        return $this->one('SELECT * FROM bh_cowork_day_passes WHERE id=?', [$passId]) ?? [];
    }

    /** QR permanente del miembro en los sistemas que lo admiten (ZKTeco: número de tarjeta). */
    public function memberQr(int $personId): ?array
    {
        $i = $this->identity($personId, 'zkteco');
        if (!$i || $i['sync_status'] !== 'synced' || $i['desired_state'] !== 'active' || trim((string) $i['card_number']) === '') return null;
        return ['vendor' => 'zkteco', 'card_number' => (string) $i['card_number'], 'doors' => json_decode((string) $i['doors_json'], true) ?: []];
    }

    /** Archivo de una credencial, verificando el dueño (si se indica). */
    public function credentialFile(int $credentialId, ?int $personId = null): ?array
    {
        $c = $this->one("SELECT c.*,COALESCE(b.person_id,d.person_id) owner_person FROM bh_cowork_credentials c LEFT JOIN bh_cowork_bookings b ON c.owner_type='booking' AND b.id=c.owner_id LEFT JOIN bh_cowork_day_passes d ON c.owner_type='day_pass' AND d.id=c.owner_id WHERE c.id=? AND c.installation_id=?", [$credentialId, $this->installationId()]);
        if (!$c || $c['status'] === 'revoked') return null;
        if ($personId !== null && (int) $c['owner_person'] !== $personId) return null;
        $rel = trim((string) ($c['qr_path'] ?? ''));
        if ($rel === '' || !str_starts_with($rel, self::QR_DIR.'/') || str_contains($rel, '..')) return null;
        $path = base_path($rel);
        return is_file($path) ? ['path' => $path, 'mime' => (string) ($c['qr_mime'] ?: 'image/png')] : null;
    }

    /** Compatibilidad: primer QR disponible de una reserva o pase. */
    public function qrFile(string $kind, int $id, ?int $personId = null): ?array
    {
        foreach ($this->credentials($kind === 'pass' ? 'day_pass' : 'booking', $id) as $c) {
            if ($f = $this->credentialFile((int) $c['id'], $personId)) return $f;
        }
        return null;
    }

    // ------------------------------------------------------------------ apertura desde Mi Espacio

    /**
     * Puertas que la persona puede abrir ahora desde la app: las de su contrato dentro del horario
     * y las de sus reservas activas (con margen), si la puerta permite apertura desde la app.
     */
    public function openableDoors(int $personId): array
    {
        $out = [];
        $add = function (array $doors, string $reason) use (&$out): void {
            foreach ($doors as $d) {
                if (!$d['app_open']) continue;
                $out[$d['access_point_id']] ??= $d + ['reasons' => []];
                $out[$d['access_point_id']]['reasons'][$reason] = true;
            }
        };
        $w = $this->todayWindow($personId);
        if ($w && $w['start']->getTimestamp() <= time()) $add($this->doorSet(array_column($this->memberContracts($personId), 'area_id'), 'member'), 'Tu contrato');
        $margin = max(0, (int) $this->settings()['access_margin_minutes']);
        foreach ($this->all("SELECT b.area_id,a.name FROM bh_cowork_bookings b JOIN bh_areas a ON a.id=b.area_id WHERE b.installation_id=? AND b.person_id=? AND b.status='confirmed' AND b.starts_at<=DATE_ADD(NOW(),INTERVAL ? MINUTE) AND b.ends_at>=DATE_SUB(NOW(),INTERVAL ? MINUTE)", [$this->installationId(), $personId, $margin, $margin]) as $b) {
            $add($this->doorSet([(int) $b['area_id']], 'visitor'), 'Reserva '.$b['name']);
        }
        return array_values(array_map(static fn($d) => $d + ['reason' => implode(' · ', array_keys($d['reasons']))], $out));
    }

    public function openDoor(int $personId, int $accessPointId, ?int $localUserId): array
    {
        foreach ($this->openableDoors($personId) as $d) {
            if ($d['access_point_id'] !== $accessPointId) continue;
            if (!$d['can_remote_open']) throw new RuntimeException('Esta puerta todavía no puede abrirse desde la app.');
            return (new AccessOpenRouter($this->pdo))->requestRemoteOpen($accessPointId, $localUserId, $personId, null, 'property_app');
        }
        throw new RuntimeException('No tienes acceso a esa puerta en este momento.');
    }

    // ------------------------------------------------------------------ respuestas del Edge

    public function handleCommandCompletion(string $type, array $ctx, bool $ok, array $res, string $error, string $commandUuid): array
    {
        if (isset($res['qr']['base64'])) {
            $safe = $res;
            unset($safe['qr']['base64']);
            $this->exec('UPDATE bh_edge_commands SET result_json=? WHERE command_uuid=?', [json_encode($safe, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $commandUuid]);
        }
        $err = $error !== '' ? mb_substr($error, 0, 250) : 'Error del sistema de acceso';
        if (!empty($ctx['cowork_credential_id'])) {
            $c = $this->one('SELECT * FROM bh_cowork_credentials WHERE id=? AND installation_id=?', [(int) $ctx['cowork_credential_id'], $this->installationId()]);
            if (!$c) return ['ignored' => true];
            $ownerTable = $c['owner_type'] === 'day_pass' ? 'bh_cowork_day_passes' : 'bh_cowork_bookings';
            $owner = $this->one("SELECT * FROM {$ownerTable} WHERE id=?", [(int) $c['owner_id']]) ?? [];
            if (in_array($type, ['unifi.access.visitor.provision', 'zkbio.create_visitor'], true)) {
                if (!$ok) {
                    $this->exec("UPDATE bh_cowork_credentials SET status='error',error=? WHERE id=?", [$err, (int) $c['id']]);
                    $this->refreshAggregate($c['owner_type'], (int) $c['owner_id']);
                    return ['status' => 'error'];
                }
                if ($type === 'unifi.access.visitor.provision') {
                    $visitorId = (string) ($res['visitor_id'] ?? '');
                    if ($c['status'] === 'revoked' || ($owner['status'] ?? '') === 'cancelled') {
                        // Se canceló mientras el alta estaba en cola: dar de baja el visitante recién creado.
                        $this->exec('UPDATE bh_cowork_credentials SET external_id=? WHERE id=?', [$visitorId ?: null, (int) $c['id']]);
                        if ($visitorId !== '') $this->unifi()->queueCommand('unifi.access.visitor.revoke', ['external_id' => $visitorId, 'context' => ['cowork_credential_id' => (int) $c['id']]]);
                        return ['status' => 'revoked_after_cancel'];
                    }
                    $stored = is_array($res['qr'] ?? null) ? $this->storeVendorQr('un-'.$c['public_uuid'], (array) $res['qr']) : null;
                    $this->exec('UPDATE bh_cowork_credentials SET status=?,external_id=?,error=?,qr_path=COALESCE(?,qr_path),qr_mime=COALESCE(?,qr_mime) WHERE id=?', [$stored ? 'synced' : 'warning', $visitorId ?: null, $stored ? null : 'Visitante creado sin imagen QR.', $stored['path'] ?? null, $stored['mime'] ?? null, (int) $c['id']]);
                } else {
                    $data = $res['response']['data'] ?? $res['data'] ?? null;
                    $ext = is_array($data) ? trim((string) ($data['id'] ?? $data['pin'] ?? '')) : '';
                    if ($c['status'] !== 'revoked') $this->exec("UPDATE bh_cowork_credentials SET status='synced',external_id=?,error=NULL WHERE id=?", [$ext ?: null, (int) $c['id']]);
                }
                $this->refreshAggregate($c['owner_type'], (int) $c['owner_id']);
                if ($c['owner_type'] === 'booking' && class_exists('CoworkMessagingService')) {
                    $agg = $this->one('SELECT access_status,ends_at FROM bh_cowork_bookings WHERE id=?', [(int) $c['owner_id']]);
                    if ($agg && $agg['access_status'] === 'synced') {
                        try { (new CoworkMessagingService($this->pdo))->emit('booking.access_ready', ['booking_id' => (int) $c['owner_id'], 'dedupe' => 'booking.access_ready:'.$c['owner_id'], 'expires_at' => $agg['ends_at']]); } catch (Throwable $e) { ErrorReporter::report($e, ['operation' => 'cowork_access_ready_message']); }
                    }
                }
                return ['status' => 'ok'];
            }
            if ($type === 'unifi.access.visitor.revoke') {
                $this->exec('UPDATE bh_cowork_credentials SET error=? WHERE id=?', [$ok ? null : $err, (int) $c['id']]);
                return ['status' => $ok ? 'revoked' : 'error'];
            }
        }
        if (!empty($ctx['cowork_identity_id'])) {
            $id = (int) $ctx['cowork_identity_id'];
            $disable = $type === 'unifi.access.member.disable' || !empty($ctx['cowork_disable']);
            if ($disable) {
                $this->exec($ok ? "UPDATE bh_cowork_access_identities SET sync_status='disabled',external_policy_id=NULL,external_schedule_id=NULL,last_error=NULL,synced_at=NOW() WHERE id=? AND command_uuid=?" : "UPDATE bh_cowork_access_identities SET sync_status='error',last_error=? WHERE id=? AND command_uuid=?", $ok ? [$id, $commandUuid] : [$err, $id, $commandUuid]);
                return ['status' => $ok ? 'disabled' : 'error'];
            }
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
            if ($type === 'zkbio.create_person') {
                $this->exec($ok ? "UPDATE bh_cowork_access_identities SET sync_status='synced',last_error=NULL,synced_at=NOW() WHERE id=? AND command_uuid=?" : "UPDATE bh_cowork_access_identities SET sync_status='error',last_error=? WHERE id=? AND command_uuid=?", $ok ? [$id, $commandUuid] : [$err, $id, $commandUuid]);
                return ['status' => $ok ? 'synced' : 'error'];
            }
        }
        return [];
    }
}
