<?php
declare(strict_types=1);

/*
 * CengiSalas sobre MySQL (reemplaza Supabase). Base propia `cengi_salas` (DB_SALAS_NAME) con el
 * mismo usuario de aplicacion que el resto de modulos; la identidad, el rol del modulo y los
 * permisos salen de la sesion del portal y de usuarios_menu (cengisalas_module_access).
 * Las peticiones web no hacen DDL: el esquema lo aplica deploy/mysql/actualizar-bd.sh.
 */

date_default_timezone_set('America/Guatemala');

final class CsError extends RuntimeException
{
    public function __construct(string $message, public int $status = 400)
    {
        parent::__construct($message);
    }
}

function cs_fail(string $message, int $status = 400): never
{
    throw new CsError($message, $status);
}

function cs_env(string $key, string $default = ''): string
{
    static $env = null;
    if ($env === null) {
        $env = [];
        $ruta = dirname(__DIR__, 3) . '/login/.env';
        if (is_file($ruta)) {
            foreach (file($ruta, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $linea) {
                $linea = trim($linea);
                if ($linea === '' || $linea[0] === '#' || !str_contains($linea, '=')) {
                    continue;
                }
                [$k, $v] = explode('=', $linea, 2);
                $env[trim($k)] = trim($v, " \t\n\r\0\x0B\"'");
            }
        }
    }
    $valor = getenv($key);
    return $valor !== false && $valor !== '' ? (string) $valor : ($env[$key] ?? $default);
}

function cs_pdo(string $base): PDO
{
    $pdo = new PDO(
        sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', cs_env('DB_HOST', 'mysql'), cs_env('DB_PORT', '3306'), $base),
        cs_env('DB_USER'),
        cs_env('DB_PASS', cs_env('DB_PASSWORD')),
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STRINGIFY_FETCHES => false,
        ]
    );
    $pdo->exec("SET time_zone='-06:00'");
    return $pdo;
}

/** Base de CengiSalas. */
function cs_db(): PDO
{
    static $pdo = null;
    return $pdo ??= cs_pdo(cs_env('DB_SALAS_NAME', 'cengi_salas'));
}

/** Central de usuarios (usuarios_menu). */
function cs_menu_db(): PDO
{
    static $pdo = null;
    return $pdo ??= cs_pdo(cs_env('DB_NAME', 'usuarios_menu'));
}

function cs_uuid(): string
{
    $b = random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
    $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
}

function cs_is_uuid(mixed $v): bool
{
    return is_string($v) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $v) === 1;
}

/* ---------- Fechas: el navegador envia ISO 8601 con zona; MySQL guarda hora de Guatemala ---------- */

function cs_ts_in(mixed $valor, string $campo = 'fecha'): string
{
    if (!is_string($valor) || trim($valor) === '') {
        cs_fail("La $campo es inválida.");
    }
    try {
        $fecha = new DateTimeImmutable(trim($valor));
    } catch (Throwable) {
        cs_fail("La $campo es inválida.");
    }
    return $fecha->setTimezone(new DateTimeZone('America/Guatemala'))->format('Y-m-d H:i:s');
}

function cs_ts_out(?string $valor): ?string
{
    if ($valor === null) {
        return null;
    }
    $fecha = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', substr($valor, 0, 19), new DateTimeZone('America/Guatemala'));
    return $fecha ? $fecha->format('Y-m-d\TH:i:sP') : $valor;
}

function cs_date_in(mixed $valor): ?string
{
    if ($valor === null || $valor === '') {
        return null;
    }
    if (!is_string($valor) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $valor) || !checkdate((int) substr($valor, 5, 2), (int) substr($valor, 8, 2), (int) substr($valor, 0, 4))) {
        cs_fail('La fecha es inválida.');
    }
    return $valor;
}

function cs_now(): string
{
    return (new DateTimeImmutable('now', new DateTimeZone('America/Guatemala')))->format('Y-m-d H:i:s');
}

/**
 * Normaliza filas para el navegador con los mismos tipos que devolvia PostgREST:
 * fechas en ISO con zona, banderas como booleanos, montos como numeros, JSON decodificado.
 */
function cs_out(array $row): array
{
    static $bool = ['is_active', 'can_request_refreshments', 'allows_usage_cost', 'all_day', 'active', 'is_superadmin', 'found'];
    static $num = ['hourly_consumption_kwh', 'cost_one_hour', 'cost_four_to_eight_hours', 'cost_extra_hour_after_eight',
        'price_one_hour', 'price_four_to_eight_hours', 'price_extra_hour_after_eight', 'quoted_amount', 'occurrence_quoted_amount'];
    static $json = ['capacities', 'incidents', 'old_data', 'new_data'];
    foreach ($row as $k => $v) {
        if ($v === null) {
            continue;
        }
        if (in_array($k, $bool, true)) {
            $row[$k] = (bool) $v;
        } elseif (in_array($k, $num, true)) {
            $row[$k] = (float) $v;
        } elseif (in_array($k, $json, true) && is_string($v)) {
            $row[$k] = json_decode($v, true);
        } elseif (is_string($v) && (str_ends_with((string) $k, '_at') || $k === 'starts_at' || $k === 'ends_at')
            && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}/', $v)) {
            $row[$k] = cs_ts_out($v);
        }
    }
    return $row;
}

function cs_rows(array $rows): array
{
    return array_map('cs_out', $rows);
}

function cs_all(string $sql, array $params = []): array
{
    $st = cs_db()->prepare($sql);
    $st->execute($params);
    return $st->fetchAll();
}

function cs_one(string $sql, array $params = []): ?array
{
    $st = cs_db()->prepare($sql);
    $st->execute($params);
    $row = $st->fetch();
    return $row === false ? null : $row;
}

function cs_val(string $sql, array $params = []): mixed
{
    $st = cs_db()->prepare($sql);
    $st->execute($params);
    $v = $st->fetchColumn();
    return $v === false ? null : $v;
}

function cs_exec(string $sql, array $params = []): int
{
    $st = cs_db()->prepare($sql);
    $st->execute($params);
    return $st->rowCount();
}

function cs_text(mixed $v): ?string
{
    if ($v === null) {
        return null;
    }
    if (!is_scalar($v)) {
        cs_fail('Dato inválido.');
    }
    $t = trim((string) $v);
    return $t === '' ? null : $t;
}

function cs_int(mixed $v): ?int
{
    if ($v === null || $v === '') {
        return null;
    }
    if (is_int($v)) {
        return $v;
    }
    if (is_float($v) && floor($v) === $v) {
        return (int) $v;
    }
    if (is_string($v) && preg_match('/^-?\d+$/', trim($v))) {
        return (int) $v;
    }
    cs_fail('Número inválido.');
}

function cs_num(mixed $v): ?float
{
    if ($v === null || $v === '') {
        return null;
    }
    if (!is_numeric($v)) {
        cs_fail('Número inválido.');
    }
    return (float) $v;
}

function cs_bool(mixed $v): bool
{
    return $v === true || $v === 1 || $v === '1' || $v === 'true';
}

/* ---------- Identidad y permisos ---------- */

const CS_PERMISOS = ['ver_dashboard', 'gestionar_solicitudes', 'ver_solicitudes', 'gestionar_mantenimiento', 'gestionar_salones',
    'ver_reportes', 'gestionar_usuarios', 'gestionar_incidencias', 'administrar_instituciones', 'ver_solicitudes_pago'];

const CS_PERMISOS_ROL = [
    'admin' => CS_PERMISOS,
    'manager' => ['ver_dashboard', 'ver_reportes', 'ver_solicitudes', 'ver_solicitudes_pago'],
    'user' => ['ver_dashboard', 'ver_solicitudes'],
];

/**
 * Contexto del usuario de la peticion, o null si no hay sesion del portal con acceso a CengiSalas.
 * uid es el id del portal como texto (el navegador lo compara con requested_by).
 */
function cs_ctx(): ?array
{
    static $ctx = false;
    if ($ctx !== false) {
        return $ctx;
    }
    $ctx = null;
    $portalId = (int) ($_SESSION['id_usuario'] ?? 0);
    if ($portalId <= 0) {
        return null;
    }
    require_once dirname(__DIR__, 3) . '/login/config/cengisalas_access.php';
    $menu = cs_menu_db();
    $st = $menu->prepare('SELECT id,nombre,correo,es_superadmin FROM usuarios WHERE id=?');
    $st->execute([$portalId]);
    $u = $st->fetch();
    if (!$u) {
        return null;
    }
    $super = (int) $u['es_superadmin'] === 1;
    $rol = $super ? 'admin' : cengisalas_role($menu, $portalId, 'salas');
    if (!isset(CS_PERMISOS_ROL[$rol ?? ''])) {
        return null;
    }
    $permisos = CS_PERMISOS_ROL[$rol];
    if (!$super && $rol !== 'admin') {
        foreach (cengisalas_user_permission_overrides($menu, $portalId) as $codigo => $permitido) {
            $permisos = $permitido ? array_values(array_unique([...$permisos, $codigo])) : array_values(array_diff($permisos, [$codigo]));
        }
    }
    $perfil = cs_profile_sync($portalId, (string) $u['nombre'], (string) $u['correo']);
    $ctx = [
        'uid' => (string) $portalId,
        'portal_id' => $portalId,
        'name' => (string) $u['nombre'],
        'email' => strtolower((string) $u['correo']),
        'super' => $super,
        'salas_role' => $rol,
        'role' => $rol === 'admin' ? 'admin' : 'user',
        'perms' => $permisos,
        'organization_id' => $perfil['organization_id'] !== null ? (int) $perfil['organization_id'] : null,
        'department_id' => $perfil['department_id'] !== null ? (int) $perfil['department_id'] : null,
    ];
    return $ctx;
}

/** Crea o actualiza el perfil de CengiSalas de una cuenta del portal. */
function cs_profile_sync(int $portalId, string $nombre, string $correo): array
{
    $perfil = cs_one('SELECT organization_id,department_id FROM profiles WHERE portal_user_id=?', [$portalId]);
    if ($perfil === null) {
        $codigo = str_ends_with(strtolower($correo), '@cengicana.org') ? 'CENGICANA' : 'EXTERNAL';
        $org = cs_val('SELECT id FROM organizations WHERE code=? AND is_active=1', [$codigo]);
        cs_exec('INSERT IGNORE INTO profiles(portal_user_id,full_name,email,organization_id) VALUES (?,?,?,?)',
            [$portalId, $nombre, strtolower($correo), $org]);
        return ['organization_id' => $org, 'department_id' => null];
    }
    cs_exec('UPDATE profiles SET full_name=?,email=? WHERE portal_user_id=? AND (full_name<>? OR NOT (email<=>?))',
        [$nombre, strtolower($correo), $portalId, $nombre, strtolower($correo)]);
    return $perfil;
}

function cs_can(string $permiso): bool
{
    $c = cs_ctx();
    return $c !== null && ($c['super'] || in_array($permiso, $c['perms'], true));
}

/** Equivale a private.is_admin(): superadmin o permiso de gestionar solicitudes. */
function cs_is_admin(): bool
{
    return cs_can('gestionar_solicitudes');
}

function cs_require_user(): array
{
    $c = cs_ctx();
    if ($c === null) {
        if ((int) ($_SESSION['id_usuario'] ?? 0) > 0) {
            cs_fail('Tu cuenta no tiene acceso a CengiSalas.', 403);
        }
        cs_fail('Debe iniciar sesión.', 401);
    }
    return $c;
}

function cs_require_admin(): array
{
    $c = cs_require_user();
    if (!cs_is_admin()) {
        cs_fail('Esta acción requiere rol de administrador.', 403);
    }
    return $c;
}

function cs_actor_name(): string
{
    return cs_ctx()['name'] ?? 'Sistema';
}

/* ---------- Escritura serializada ---------- */

/**
 * Ejecuta $fn en una transaccion con un candado global de reservas: sustituye la restriccion
 * de exclusion de Postgres (room_blocks_no_overlap) evitando dos reservas simultaneas.
 */
function cs_tx(callable $fn): mixed
{
    $db = cs_db();
    if ((int) $db->query("SELECT GET_LOCK('cengisalas_reservas', 10)")->fetchColumn() !== 1) {
        cs_fail('El sistema está ocupado. Intenta nuevamente en unos segundos.', 503);
    }
    try {
        $db->beginTransaction();
        $resultado = $fn();
        $db->commit();
        return $resultado;
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    } finally {
        $db->query("SELECT RELEASE_LOCK('cengisalas_reservas')");
    }
}

function cs_audit(string $action, string $entityType, string $entityId, ?array $new = null, ?array $old = null, ?string $role = null, bool $anonimo = false): void
{
    $c = $anonimo ? null : cs_ctx();
    cs_exec('INSERT INTO audit_log(actor_id,actor_role,action,entity_type,entity_id,old_data,new_data) VALUES (?,?,?,?,?,?,?)', [
        $c['uid'] ?? null,
        $role ?? ($c['role'] ?? 'user'),
        $action,
        $entityType,
        $entityId,
        $old === null ? null : json_encode($old, JSON_UNESCAPED_UNICODE),
        $new === null ? null : json_encode($new, JSON_UNESCAPED_UNICODE),
    ]);
}

function cs_event(string $type, string $entityType, string $entityId): void
{
    cs_exec('INSERT INTO board_events(event_type,entity_type,entity_id) VALUES (?,?,?)', [$type, $entityType, $entityId]);
}

/** Limite simple por IP para operaciones publicas. */
function cs_rate_limit(string $bucket, int $max, int $ventanaSegundos): void
{
    $ip = substr((string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'), 0, 45);
    $inicio = date('Y-m-d H:i:s', intdiv(time(), $ventanaSegundos) * $ventanaSegundos);
    cs_exec('INSERT INTO public_rate_limits(bucket,ip,window_start,hits) VALUES (?,?,?,1) ON DUPLICATE KEY UPDATE hits=hits+1', [$bucket, $ip, $inicio]);
    if ((int) cs_val('SELECT hits FROM public_rate_limits WHERE bucket=? AND ip=? AND window_start=?', [$bucket, $ip, $inicio]) > $max) {
        cs_fail('Demasiadas solicitudes. Intenta nuevamente más tarde.', 429);
    }
    if (random_int(1, 200) === 1) {
        cs_exec('DELETE FROM public_rate_limits WHERE window_start < (NOW() - INTERVAL 1 DAY)');
    }
}
