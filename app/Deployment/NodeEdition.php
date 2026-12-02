<?php
declare(strict_types=1);

/**
 * Edición funcional del Property Node.
 *
 * Todas las ediciones comparten el mismo núcleo (estructura, personas, accesos,
 * Edge, conectores, actualizaciones). La edición sólo cambia la apariencia,
 * los textos del menú y los módulos adicionales visibles.
 *
 * - residential: edificios, conjuntos y urbanizaciones (comportamiento histórico).
 * - cowork: oficinas y espacios de trabajo en alquiler.
 *
 * El Central decide la edición al crear la instalación y la envía en el manifiesto;
 * el Node la guarda en bh_installations.node_edition.
 */
final class NodeEdition
{
    public const RESIDENTIAL = 'residential';
    public const COWORK = 'cowork';
    public const DEFAULT = self::RESIDENTIAL;

    private static ?string $cache = null;

    /** @return array<string,array<string,mixed>> */
    public static function catalog(): array
    {
        return [
            self::RESIDENTIAL => [
                'code' => self::RESIDENTIAL,
                'label' => 'Property Node · Residencial',
                'short_label' => 'Residencial',
                'description' => 'Edificios, conjuntos y urbanizaciones: residentes, visitantes, reservas de áreas comunes y Property App.',
                'brand_name' => 'Property Hub',
                'brand_mark' => 'PH',
                'console_label' => 'Consola de operaciones',
                'icon' => 'bi bi-buildings',
                'theme' => [],
            ],
            self::COWORK => [
                'code' => self::COWORK,
                'label' => 'Property Node · Cowork',
                'short_label' => 'Cowork',
                'description' => 'Oficinas y espacios de trabajo en alquiler: clientes, contratos, reservas de salas y accesos con QR.',
                'brand_name' => 'Property Cowork',
                'brand_mark' => 'CW',
                'console_label' => 'Consola Cowork',
                'icon' => 'bi bi-briefcase',
                'theme' => ['preset' => 'cowork', 'primary' => '#0f8a7e', 'sidebar' => '#10242b'],
            ],
        ];
    }

    public static function normalize(?string $code): string
    {
        $code = strtolower(trim((string) $code));
        $aliases = ['residencial' => self::RESIDENTIAL, 'residential' => self::RESIDENTIAL, 'cowork' => self::COWORK, 'coworking' => self::COWORK, 'oficinas' => self::COWORK];
        return $aliases[$code] ?? self::DEFAULT;
    }

    public static function isValid(?string $code): bool
    {
        return isset(self::catalog()[strtolower(trim((string) $code))]);
    }

    /** Edición vigente del Node local. Central y Edge siempre devuelven la edición por defecto. */
    public static function current(): string
    {
        if (self::$cache !== null) return self::$cache;
        $edition = self::DEFAULT;
        if (!InstallationMode::isCentral() && !InstallationMode::isEdge()) {
            try {
                $stmt = Connection::pdo()->prepare('SELECT node_edition FROM bh_installations WHERE public_uuid=? LIMIT 1');
                $stmt->execute([(string) config('deployment.installation_uuid')]);
                $value = $stmt->fetchColumn();
                if (is_string($value) && self::isValid($value)) $edition = $value;
            } catch (Throwable) {
                // Antes de aplicar la migración 0049 la columna no existe: se usa la edición residencial.
            }
        }
        return self::$cache = $edition;
    }

    public static function is(string $code): bool
    {
        return self::current() === $code;
    }

    public static function isCowork(): bool
    {
        return self::is(self::COWORK);
    }

    /** @return array<string,mixed> */
    public static function info(?string $code = null): array
    {
        $catalog = self::catalog();
        return $catalog[$code === null ? self::current() : self::normalize($code)] ?? $catalog[self::DEFAULT];
    }

    /** Aplica en el Node la edición recibida del Central. Devuelve true si cambió. */
    public static function apply(string $code, string $source = 'central_manifest'): bool
    {
        if (InstallationMode::isCentral() || InstallationMode::isEdge()) return false;
        if (!self::isValid($code)) return false;
        $pdo = Connection::pdo();
        $stmt = $pdo->prepare('SELECT id,node_edition FROM bh_installations WHERE public_uuid=? LIMIT 1');
        $stmt->execute([(string) config('deployment.installation_uuid')]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || (string) ($row['node_edition'] ?? '') === $code) return false;
        $pdo->prepare('UPDATE bh_installations SET node_edition=?,node_edition_source=?,node_edition_updated_at=NOW() WHERE id=?')
            ->execute([$code, substr($source, 0, 40), (int) $row['id']]);
        self::$cache = $code;
        return true;
    }

    /** Tema visual base de la edición, combinado con el tema por defecto del layout. */
    public static function theme(array $base): array
    {
        return array_merge($base, (array) (self::info()['theme'] ?? []));
    }

    /**
     * Ajusta el menú del Node a la edición: oculta módulos que no aplican,
     * cambia etiquetas y agrega los grupos propios de la edición.
     *
     * Un grupo, sección o ítem también puede declarar 'editions' => ['cowork', ...].
     */
    public static function filterNavigation(array $groups, ?string $edition = null): array
    {
        $edition = $edition === null ? self::current() : self::normalize($edition);
        $rules = self::navigationRules($edition);
        $hidden = array_flip($rules['hide']);
        $labels = $rules['labels'];
        $allowed = static function (array $node) use ($edition, $hidden): bool {
            if (isset($node['code']) && isset($hidden[(string) $node['code']])) return false;
            if (isset($node['editions']) && !in_array($edition, (array) $node['editions'], true)) return false;
            return true;
        };
        $relabel = static function (array $node) use ($labels): array {
            $code = (string) ($node['code'] ?? '');
            if ($code !== '' && isset($labels[$code])) $node['label'] = $labels[$code];
            return $node;
        };
        $result = [];
        foreach ($groups as $group) {
            if (!is_array($group) || !$allowed($group)) continue;
            if (isset($group['items'])) $group['items'] = array_values(array_map($relabel, array_filter((array) $group['items'], static fn($i) => is_array($i) && $allowed($i))));
            if (isset($group['sections'])) {
                $sections = [];
                foreach ((array) $group['sections'] as $section) {
                    if (!is_array($section) || !$allowed($section)) continue;
                    $section['items'] = array_values(array_map($relabel, array_filter((array) ($section['items'] ?? []), static fn($i) => is_array($i) && $allowed($i))));
                    $sections[] = $relabel($section);
                }
                $group['sections'] = $sections;
            }
            $result[] = $relabel($group);
        }
        if ($rules['prepend'] !== []) {
            $home = array_shift($result);
            $result = array_merge($home !== null ? [$home] : [], $rules['prepend'], $result);
        }
        return $result;
    }

    /** @return array{hide:list<string>,labels:array<string,string>,prepend:list<array<string,mixed>>} */
    public static function navigationRules(string $edition): array
    {
        if ($edition !== self::COWORK) return ['hide' => [], 'labels' => [], 'prepend' => []];
        return [
            // Módulos pensados para residencias que no aplican a un cowork.
            'hide' => [
                'property-management.vertical',
                'community-services.resident-app',
                'technology.intercom',
                'technology.lorawan',
            ],
            'labels' => [
                'home.dashboard' => 'Dashboard técnico',
                'property-management' => 'Gestión del cowork',
                'property-management.profile' => 'Perfil del cowork',
                'property-management.areas' => 'Oficinas, salas y áreas',
                'property-management.community' => 'Personas y acceso',
                'property-management.people' => 'Miembros y personal',
                'community-services' => 'Servicios del cowork',
                'community-services.reservations.calendar' => 'Reservas de áreas comunes',
            ],
            'prepend' => [[
                'code' => 'cowork',
                'label' => 'Cowork',
                'icon' => 'bi bi-briefcase',
                'items' => [
                    ['code' => 'cowork.home', 'route' => 'cowork-home', 'icon' => 'bi bi-briefcase-fill', 'label' => 'Panel Cowork', 'permission' => 'dashboard.view'],
                    ['code' => 'cowork.bookings', 'route' => 'cowork-bookings', 'icon' => 'bi bi-calendar-week', 'label' => 'Reservas', 'permission' => 'cowork.view'],
                    ['code' => 'cowork.calendar', 'route' => 'cowork-calendar', 'icon' => 'bi bi-calendar3', 'label' => 'Calendario', 'permission' => 'cowork.view'],
                    ['code' => 'cowork.clients', 'route' => 'cowork-clients', 'icon' => 'bi bi-person-vcard', 'label' => 'Clientes', 'permission' => 'cowork.view'],
                    ['code' => 'cowork.contracts', 'route' => 'cowork-contracts', 'icon' => 'bi bi-file-earmark-text', 'label' => 'Contratos', 'permission' => 'cowork.view'],
                    ['code' => 'cowork.billing', 'route' => 'cowork-billing', 'icon' => 'bi bi-receipt', 'label' => 'Facturación', 'permission' => 'cowork.billing'],
                    ['code' => 'cowork.plans', 'route' => 'cowork-plans', 'icon' => 'bi bi-tags', 'label' => 'Tarifas', 'permission' => 'cowork.view'],
                    ['code' => 'cowork.messages', 'route' => 'cowork-messages', 'icon' => 'bi bi-chat-dots', 'label' => 'Mensajería', 'permission' => 'cowork.manage'],
                    ['code' => 'cowork.stats', 'route' => 'cowork-stats', 'icon' => 'bi bi-graph-up', 'label' => 'Estadísticas', 'permission' => 'cowork.view'],
                    ['code' => 'cowork.access', 'route' => 'cowork-access', 'icon' => 'bi bi-shield-lock', 'label' => 'Acceso y Mi Espacio', 'permission' => 'cowork.manage'],
                ],
            ]],
        ];
    }
}
