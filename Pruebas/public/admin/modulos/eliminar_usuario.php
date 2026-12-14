<?php
session_start();
require_once("../../../config/conexion.php");
require_once("../../../config/auth.php"); visitas_exigir_permiso(["gestionar_usuarios"]);
// Solo por POST con token: un enlace o una redirección externa no pueden desactivar usuarios.
visitas_exigir_post_csrf();

$id_usuario = (int) ($_POST['id'] ?? 0);
if (!$id_usuario) {
    header("Location: ../superadmin.php?modulo=usuarios");
    exit;
}

$conn = conexion::conectar();

/* desactivar usuario (no eliminar físicamente) */
$stmt = $conn->prepare("
    UPDATE usuarios
    SET estado = 0
    WHERE id_usuario = ?
");
$stmt->execute([$id_usuario]);

header("Location: ../superadmin.php?modulo=usuarios");
exit;
