<?php
require_once("../../../config/conexion.php");
require_once("../../../config/auth.php"); visitas_exigir_permiso(["gestionar_areas", "gestionar_solicitudes"]);
// Solo por POST con token: un enlace o una redirección externa no pueden borrar áreas.
visitas_exigir_post_csrf();

$id = (int) ($_POST['id'] ?? 0);
if ($id <= 0) {
    http_response_code(400);
    exit('ID no recibido');
}

try {
    $conn = conexion::conectar();
    $stmt = $conn->prepare("
        DELETE FROM areas_interes
        WHERE id_area = ?
    ");
    $stmt->execute([$id]);
} catch (PDOException $e) {
    error_log('eliminar_area: ' . $e->getMessage());
    http_response_code(500);
    exit('No se pudo eliminar el área.');
}

$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$host = $_SERVER['HTTP_HOST'];
$adminDir = dirname($_SERVER['SCRIPT_NAME']);
if (basename($adminDir) === 'modulos') {
    $adminDir = dirname($adminDir);
}
header("Location: {$scheme}://{$host}{$adminDir}/superadmin.php?modulo=areas");
exit;
