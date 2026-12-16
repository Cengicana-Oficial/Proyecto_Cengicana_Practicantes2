<?php
/**
 * Guard de acceso para el CRUD de Roles (login/roles/*.php).
 *
 * La gestión de roles permite editar los permisos de cualquier rol del
 * sistema (incluyendo, indirectamente, escalar privilegios), por lo que
 * se mantiene restringida a superadmin únicamente, igual que la condición
 * original que cada página repetía antes de este archivo:
 *   empty($_SESSION['es_superadmin']) || (int) $_SESSION['es_superadmin'] !== 1
 *
 * Debe incluirse después de session_start() y antes de cualquier acción
 * sobre la base de datos.
 */

if (empty($_SESSION['es_superadmin']) || (int) $_SESSION['es_superadmin'] !== 1) {
    die("Acceso restringido");
}

/** Token CSRF de los formularios de Crear rol y Editar rol (uno por sesión). */
function roles_csrf_token()
{
    if (empty($_SESSION['roles_form_csrf'])) {
        $_SESSION['roles_form_csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['roles_form_csrf'];
}

/** True si el POST trae el token de roles_csrf_token(). */
function roles_csrf_valido()
{
    return is_string($_POST['csrf'] ?? null) && !empty($_SESSION['roles_form_csrf'])
        && hash_equals($_SESSION['roles_form_csrf'], $_POST['csrf']);
}
