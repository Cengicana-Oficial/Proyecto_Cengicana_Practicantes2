<?php
declare(strict_types=1);
require_once __DIR__ . '/config/session.php';
cengi_session_start();
require_once __DIR__ . '/config/conexion.php';
require_once __DIR__ . '/config/visitas_access.php';
header('Cache-Control: no-store, private');
if (empty($_SESSION['id_usuario'])) {
    header('Location: login.php');
    exit;
}
try {
    $db = Conexion::conectar();
    $user = visitas_actor($db, (int) $_SESSION['id_usuario']);
    if (!$user) {
        http_response_code(403);
        exit('No tienes acceso asignado a Visitas.');
    }
    session_write_close();
    // Visitas valida la identidad del portal en cada peticion (visitas/config/session_namespace.php).
    $profileId = (string) $user['id'];
    session_name('CENGISALAS_VISIT');
    session_id($_COOKIE['CENGISALAS_VISIT'] ?? '');
    cengi_session_start();
    session_regenerate_id(true);
    $_SESSION = [
        'portal_user_id' => (int) $user['id'],
        'cengisalas_authenticated' => true,
        'cengisalas_user_id' => $profileId,
        'cengisalas_last_activity' => time(),
        'id_usuario' => $profileId,
        'rol' => $user['role_code'],
        'visitas_role' => $user['role_code'],
        'es_superadmin' => (int) $user['es_superadmin'],
        'module_permissions_loaded' => true,
        'user_permissions' => visitas_permissions($user['role_code']),
        'nombre' => $user['nombre'], 'correo' => $user['correo'], 'email' => $user['correo'],
        'usuario' => ['id_usuario' => $profileId, 'nombre' => $user['nombre'], 'correo' => $user['correo'], 'rol' => $user['role_code']],
    ];
    $target = $user['role_code'] === 'gestor_pagos' ? 'dashboard_pago.php' : 'dashboard_unificado.php?modulo=solicitudes';
    header('Location: ../visitas/public/admin/' . $target, true, 303);
} catch (Throwable $error) {
    error_log('Ingreso Visitas: ' . $error->getMessage());
    http_response_code(503);
    echo 'No fue posible abrir Visitas. <a href="Menu.php">Volver al menú</a>';
}
