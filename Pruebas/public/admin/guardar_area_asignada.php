<?php
require_once("../../config/conexion.php");
require_once("../../config/auth.php"); visitas_exigir_permiso(["gestionar_solicitudes"]);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header("Location: dashboard_unificado.php?modulo=solicitudes");
    exit;
}

$conn = conexion::conectar();

$id_solicitud = $_POST['id_solicitud'];
$id_area = $_POST['id_area_asignada'];

$sql = "
    INSERT INTO solicitud_areas (
        id_solicitud,
        id_area,
        id_area_asignada
    )
    VALUES (?, ?, ?)
";

$stmt = $conn->prepare($sql);
$stmt->execute([
    $id_solicitud,
    $id_area,
    $id_area
]);

// Verificar si viene del superadmin
$from_unified = isset($_POST['from_unified']) && $_POST['from_unified'] == '1';
$from_superadmin = isset($_POST['from_superadmin']) && $_POST['from_superadmin'] == '1';

header("Location: " . (($from_unified || $from_superadmin) ? "dashboard_unificado.php?modulo=solicitudes" : "dashboard.php"));
exit;
?>
