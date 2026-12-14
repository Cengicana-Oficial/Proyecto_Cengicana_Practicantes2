<?php
require_once("../../../config/auth.php");
require_login();

if (!can_access('gestionar_areas')) {
    http_response_code(403);
    exit('No autorizado.');
}

try {
    $conn = conexion::conectar();

    // Solo por POST con token CSRF (lo valida config/auth.php); un enlace no puede borrar.
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !isset($_POST['id'])) {
        http_response_code(405);
        die("Operación no permitida.");
    }

    $id = (int) $_POST['id'];

    $stmt = $conn->prepare("
        DELETE FROM areas_interes
        WHERE id_area = ?
    ");

    $stmt->execute([$id]);

    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'];
    $adminDir = dirname($_SERVER['SCRIPT_NAME']);
    if (basename($adminDir) === 'modulos') {
        $adminDir = dirname($adminDir);
    }
    header("Location: {$scheme}://{$host}{$adminDir}/dashboard_unificado.php?modulo=solicitudes&vista=areas");
    exit;

} catch (PDOException $e) {
    error_log('Visitas eliminar area: ' . $e->getMessage());
    http_response_code(500);
    die("No fue posible eliminar el área. Puede estar asignada a solicitudes.");
}
?>
