<?php
declare(strict_types=1);

/*
 * API de CengiSalas (MySQL). La usa modules/salas/js/datos.js, que ofrece al resto del JS la
 * misma interfaz que tenia el cliente de Supabase (rpc, from, auth, channel).
 *
 * POST JSON {op, ...}:
 *   rpc    {name, args}  funciones de negocio (_lib/rpc.php)
 *   table  {name}        lecturas de catalogos y solicitudes (_lib/tablas.php)
 *   me                   usuario de la sesion del portal
 *   events {after}       avisos de cambio para refrescar pantallas (sustituye Realtime)
 */

require_once dirname(__DIR__, 2) . '/login/config/session.php';
cengi_session_start();
require_once __DIR__ . '/_lib/base.php';
require_once __DIR__ . '/_lib/reservas.php';
require_once __DIR__ . '/_lib/rpc.php';
require_once __DIR__ . '/_lib/tablas.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');

function cs_respond(int $status, array $body): never
{
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    cs_respond(405, ['error' => ['message' => 'Método no permitido.']]);
}
// Solo JSON del mismo sitio: un formulario de otro dominio no puede enviar application/json
// sin una consulta previa CORS (que este endpoint no autoriza).
if (!str_starts_with(strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? '')), 'application/json')
    || in_array($_SERVER['HTTP_SEC_FETCH_SITE'] ?? 'same-origin', ['cross-site'], true)) {
    cs_respond(403, ['error' => ['message' => 'Solicitud no permitida.']]);
}
$cuerpo = file_get_contents('php://input', false, null, 0, 1_000_000);
try {
    $req = json_decode((string) $cuerpo, true, 32, JSON_THROW_ON_ERROR);
} catch (Throwable) {
    cs_respond(400, ['error' => ['message' => 'Solicitud inválida.']]);
}
if (!is_array($req)) {
    cs_respond(400, ['error' => ['message' => 'Solicitud inválida.']]);
}

try {
    // La identidad se resuelve una vez y se libera la sesion para no bloquear otras pestañas.
    cs_ctx();
    session_write_close();

    $op = (string) ($req['op'] ?? '');
    $data = match ($op) {
        'rpc' => cs_rpc((string) ($req['name'] ?? ''), is_array($req['args'] ?? null) ? $req['args'] : []),
        'table' => cs_table((string) ($req['name'] ?? ''), []),
        'me' => cs_me(),
        'events' => cs_events($req['after'] ?? null),
        default => cs_fail('Operación no disponible.', 404),
    };
    cs_respond(200, ['data' => $data]);
} catch (CsError $e) {
    cs_respond($e->status, ['error' => ['message' => $e->getMessage()]]);
} catch (Throwable $e) {
    error_log('CengiSalas API: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    cs_respond(500, ['error' => ['message' => 'No fue posible completar la operación. Intenta nuevamente.']]);
}

function cs_me(): ?array
{
    $c = cs_ctx();
    return $c === null ? null : ['id' => $c['uid'], 'email' => $c['email'], 'role' => $c['salas_role'], 'superadmin' => $c['super']];
}

/** Eventos posteriores a un id; sin id devuelve el ultimo para usarlo como punto de partida. */
function cs_events(mixed $despues): array
{
    if ($despues === null || $despues === '') {
        return ['last' => (int) (cs_val('SELECT MAX(id) FROM board_events') ?? 0), 'events' => []];
    }
    $despues = (int) cs_int($despues);
    $filas = cs_all('SELECT id,event_type,entity_type,entity_id,created_at FROM board_events WHERE id>? ORDER BY id LIMIT 200', [$despues]);
    if (cs_ctx() === null) {
        // El tablero publico solo necesita saber que algo cambio.
        $filas = array_map(fn($f) => ['id' => $f['id'], 'event_type' => $f['event_type'], 'entity_type' => '', 'entity_id' => '', 'created_at' => $f['created_at']], $filas);
    }
    return ['last' => $filas ? (int) end($filas)['id'] : $despues, 'events' => cs_rows($filas)];
}
