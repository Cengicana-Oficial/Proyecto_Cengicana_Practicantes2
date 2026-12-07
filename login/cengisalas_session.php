<?php
declare(strict_types=1);

require_once __DIR__ . '/config/session.php';
cengi_session_start();
require_once __DIR__ . '/config/conexion.php';
require_once __DIR__ . '/config/cengisalas_access.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');

function cengisalas_session_error(int $status, string $message): never
{
    http_response_code($status);
    echo json_encode(['error' => $message], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    cengisalas_session_error(405, 'Método no permitido.');
}

$portalUserId = (int) ($_SESSION['id_usuario'] ?? 0);
if ($portalUserId <= 0) {
    cengisalas_session_error(401, 'Inicia sesión en el portal de Módulos.');
}

try {
    $db = Conexion::conectar();
    $stmt = $db->prepare('SELECT id,nombre,correo,es_superadmin FROM usuarios WHERE id=?');
    $stmt->execute([$portalUserId]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$user) {
        cengisalas_session_error(401, 'La cuenta del portal ya no existe.');
    }
    $superadmin = (int) $user['es_superadmin'] === 1;
    $access = cengisalas_user_access($db, $portalUserId, $superadmin);
    if (!isset($access['salas'])) {
        cengisalas_session_error(403, 'Tu cuenta no tiene acceso a CengiSalas.');
    }

    // La identidad y el permiso proceden del portal; los datos de CengiSalas los sirve
    // cengisalas/api/ con esta misma sesion (sin tokens en el navegador).
    echo json_encode([
        'allowed' => true,
        'portal_user_id' => $portalUserId,
        'role' => $access['salas'],
        'superadmin' => $superadmin,
        'user_id' => (string) $portalUserId,
    ], JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    error_log('CengiSalas portal session: ' . $error->getMessage());
    cengisalas_session_error(503, 'No fue posible iniciar CengiSalas con la sesión del portal.');
}
