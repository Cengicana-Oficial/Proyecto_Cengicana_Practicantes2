<?php
declare(strict_types=1);

// Entrega el adjunto (foto o documento) de una idea del buzon solo a usuarios con permiso para verlas.

session_start();

require __DIR__ . '/config/database.php';
require __DIR__ . '/includes/functions.php';

$user = current_user($menuPdo, $pdo);
if (!$user || !user_has_module_access($user, $menuPdo) || !can_view_ideas($user)) {
    http_response_code(403);
    exit('No tienes permiso para ver este archivo.');
}

$stmt = $pdo->prepare('SELECT id, foto_ruta, foto_mime, foto_nombre FROM ideas WHERE id = ?');
$stmt->execute([(int) ($_GET['id'] ?? 0)]);
$idea = $stmt->fetch();

$path = $idea && $idea['foto_ruta'] ? __DIR__ . '/' . $idea['foto_ruta'] : '';
$permitidos = array_column(BUZON_ADJUNTO_TIPOS, 0);
if ($path === '' || !in_array((string) $idea['foto_mime'], $permitidos, true) || !is_file($path)) {
    http_response_code(404);
    exit('Archivo no encontrado.');
}

$esImagen = isset(BUZON_FOTO_TIPOS[(string) $idea['foto_mime']]);
$nombre = trim((string) ($idea['foto_nombre'] ?? '')) ?: ('idea-' . (int) $idea['id'] . '.' . pathinfo($path, PATHINFO_EXTENSION));
$nombreAscii = preg_replace('/[^A-Za-z0-9._-]+/', '_', $nombre) ?: 'adjunto';
// Imagenes y PDF se abren en el navegador; Word y Excel se descargan.
$disposicion = $esImagen || $idea['foto_mime'] === 'application/pdf' ? 'inline' : 'attachment';

header('Content-Type: ' . $idea['foto_mime']);
header('Content-Length: ' . filesize($path));
header('Content-Disposition: ' . $disposicion . '; filename="' . $nombreAscii . '"; filename*=UTF-8\'\'' . rawurlencode($nombre));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=86400');
readfile($path);
