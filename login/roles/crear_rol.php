<?php
session_start();
require_once("../config/conexion.php");
require_once("../config/permisos_roles.php");
require_once __DIR__ . "/_guard.php";
require_once __DIR__ . "/_modulos_rol.php";

$conn = Conexion::conectar();
asegurar_tablas_permisos($conn);

$permisos = obtener_permisos($conn);
$gruposPermisos = agrupar_permisos($permisos);
$modulos = rol_mod_listar_modulos($conn);
$modulosRol = rol_mod_leer_post($_POST, $modulos);
$error = "";

if ($_POST) {
    $nombre = trim($_POST['nombre'] ?? '');
    $permisosSeleccionados = $_POST['permisos'] ?? [];

    if (!roles_csrf_valido()) {
        $error = "La sesión del formulario expiró. Vuelve a intentarlo.";
    } elseif ($nombre === "") {
        $error = "El nombre no puede estar vacio";
    } else {
        $check = $conn->prepare("SELECT id FROM roles WHERE nombre_rol = ?");
        $check->execute([$nombre]);

        if ($check->rowCount() > 0) {
            $error = "Este rol ya existe";
        } else {
            $stmt = $conn->prepare("INSERT INTO roles (nombre_rol) VALUES (?)");
            $stmt->execute([$nombre]);

            $rolId = $conn->lastInsertId();
            guardar_permisos_rol($conn, $rolId, $permisosSeleccionados);
            rol_mod_guardar($conn, $rolId, $modulosRol);

            header("Location: roles.php");
            exit;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Crear rol | CENGICAÑA</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800;900&display=swap" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:wght,FILL@100..700,0..1&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="../assets/ingenios.css?v=<?= @filemtime(__DIR__ . '/../assets/ingenios.css') ?: '1' ?>">
    <link rel="stylesheet" href="../assets/menu-cengitech.css?v=<?= @filemtime(__DIR__ . '/../assets/menu-cengitech.css') ?: '1' ?>">
    <link rel="stylesheet" href="../assets/admin-cengitech.css?v=<?= @filemtime(__DIR__ . '/../assets/admin-cengitech.css') ?: '1' ?>">
</head>
<body class="cx-admin">
<?php require_once __DIR__ . '/../config/admin_layout.php'; cengi_admin_header('roles'); ?>
<div class="ingenios-shell">
    <a href="roles.php" class="btn-back">
        <span class="material-symbols-outlined">arrow_back</span>
        Volver a roles
    </a>

    <?php if ($error): ?>
        <div class="alert-banner">
            <span class="material-symbols-outlined">error</span>
            <span><?= htmlspecialchars($error) ?></span>
        </div>
    <?php endif; ?>

    <form method="POST" class="form-card form-card-wide">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars(roles_csrf_token()) ?>">
        <h1>Crear rol</h1>
        <p class="form-sub">Define el nombre y marca las acciones permitidas para este rol.</p>

        <div class="form-field">
            <label for="nombre">Nombre del rol</label>
            <input id="nombre" name="nombre" placeholder="Ej: Analista, Supervisor"
                   value="<?= htmlspecialchars($_POST['nombre'] ?? '') ?>" required autofocus>
        </div>

        <?php rol_mod_render($modulos, $modulosRol); ?>

        <div class="permisos-toolbar">
            <h3>Permisos del rol</h3>
            <div class="permisos-toolbar-actions">
                <button type="button" class="btn-light" onclick="marcarPermisos(true)" title="Marca los permisos que se ven con el filtro actual">Marcar visibles</button>
                <button type="button" class="btn-light" onclick="marcarPermisos(false)" title="Desmarca los permisos que se ven con el filtro actual">Limpiar visibles</button>
            </div>
        </div>

        <?php if (empty($permisos)): ?>
            <div class="empty-permissions">
                No hay permisos en la base de datos. Ejecuta primero el script de permisos en MySQL Workbench.
            </div>
        <?php endif; ?>

        <?php
        // Conserva lo marcado si el formulario vuelve con error.
        $permisosRol = array_map('strval', (array) ($_POST['permisos'] ?? []));
        require __DIR__ . '/_permisos_form.php';
        ?>

        <div class="form-actions">
            <button type="submit" class="btn-primary">
                <span class="material-symbols-outlined">check</span>
                Crear rol
            </button>
            <a href="roles.php" class="btn-secondary">Cancelar</a>
        </div>
    </form>
</div>

<script>
function marcarPermisos(checked) {
    setTimeout(() => document.dispatchEvent(new Event("permisos:cambio")));
    document.querySelectorAll('input[name="permisos[]"]').forEach(input => {
        // Solo lo visible: con el filtro por módulo no se tocan permisos ocultos de otros módulos.
        if (input.type === "checkbox" && input.offsetParent !== null) input.checked = checked;
    });
}
</script>
<?php cengi_admin_footer(); ?>
</body>
</html>
