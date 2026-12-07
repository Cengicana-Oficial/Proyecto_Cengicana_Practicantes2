<?php
require_once __DIR__ . "/session_namespace.php";
require_once __DIR__ . "/conexion.php";
require_once __DIR__ . "/PermissionManager.php";

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

/*
 * CSRF del panel de Visitas (AUD-2026-004/M-8). Todo POST a /visitas/public/admin/ debe traer
 * el token de la sesion: campo "csrf" del formulario, cabecera X-CSRF-Token o "csrf" en el JSON.
 * Las paginas HTML del panel lo agregan solas a sus formularios POST y a sus fetch() del mismo
 * sitio (visits_csrf_inyectar), asi ninguna accion queda sin token.
 */
function visits_csrf_token(): string
{
    if (empty($_SESSION['visits_csrf'])) {
        $_SESSION['visits_csrf'] = bin2hex(random_bytes(24));
    }
    return (string) $_SESSION['visits_csrf'];
}

function visits_csrf_valido(): bool
{
    $esperado = (string) ($_SESSION['visits_csrf'] ?? '');
    if ($esperado === '') {
        return false;
    }
    $recibido = (string) ($_POST['csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if ($recibido === '' && str_contains(strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? '')), 'application/json')) {
        $json = json_decode((string) file_get_contents('php://input'), true);
        $recibido = is_array($json) ? (string) ($json['csrf'] ?? '') : '';
    }
    return $recibido !== '' && hash_equals($esperado, $recibido);
}

function visits_csrf_inyectar(string $html): string
{
    $cabeceras = strtolower(implode("\n", headers_list()));
    if ((str_contains($cabeceras, 'content-type:') && !str_contains($cabeceras, 'content-type: text/html'))
        || !str_contains($html, '</') || in_array(substr(ltrim($html), 0, 1), ['{', '['], true)) {
        return $html;
    }
    $token = htmlspecialchars(visits_csrf_token(), ENT_QUOTES, 'UTF-8');
    $html = preg_replace(
        '/(<form\b[^>]*\bmethod\s*=\s*["\']?post["\']?[^>]*>)/i',
        '$1<input type="hidden" name="csrf" value="' . $token . '">',
        $html
    ) ?? $html;
    $script = '<script>(function(){var t=' . json_encode(visits_csrf_token()) . ',f=window.fetch;'
        . 'window.fetch=function(i,o){o=o||{};var m=(o.method||(i&&i.method)||"GET").toUpperCase(),u=new URL(typeof i==="string"?i:i.url,location.href);'
        . 'if(m!=="GET"&&m!=="HEAD"&&u.origin===location.origin){var h=new Headers(o.headers||(i&&i.headers)||{});h.set("X-CSRF-Token",t);o.headers=h}return f.call(this,i,o)};'
        // Formularios creados por JavaScript (form.submit()) o agregados despues de cargar.
        . 'function a(fm){if(fm&&fm.tagName==="FORM"&&(fm.getAttribute("method")||"").toUpperCase()==="POST"&&!fm.querySelector("input[name=csrf]")){var x=document.createElement("input");x.type="hidden";x.name="csrf";x.value=t;fm.appendChild(x)}}'
        . 'var s=HTMLFormElement.prototype.submit;HTMLFormElement.prototype.submit=function(){a(this);return s.call(this)};'
        . 'document.addEventListener("submit",function(e){a(e.target)},true);})();</script>';
    return preg_match('/<head[^>]*>/i', $html)
        ? (preg_replace('/(<head[^>]*>)/i', '$1' . $script, $html, 1) ?? $html)
        : $script . $html;
}

if (str_contains((string) ($_SERVER['SCRIPT_NAME'] ?? ''), '/visitas/public/admin/')) {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && !visits_csrf_valido()) {
        http_response_code(403);
        $json = str_contains(strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? '') . ($_SERVER['CONTENT_TYPE'] ?? '')), 'json')
            || !empty($_SERVER['HTTP_X_CSRF_TOKEN']);
        if ($json || str_contains(strtolower((string) ($_SERVER['HTTP_SEC_FETCH_DEST'] ?? '')), 'empty')) {
            header('Content-Type: application/json; charset=utf-8');
            exit(json_encode(['success' => false, 'error' => 'La sesión del formulario venció. Actualiza la página.']));
        }
        exit('La sesión del formulario venció. Vuelve a la página anterior y actualízala.');
    }
    visits_csrf_token();
    ob_start('visits_csrf_inyectar');
}

function require_login()
{
    $lastActivity = (int) ($_SESSION['cengisalas_last_activity'] ?? 0);
    $expired = $lastActivity > 0 && (time() - $lastActivity) > 300;

    if (empty($_SESSION['cengisalas_authenticated']) || !isset($_SESSION['id_usuario']) || $expired) {
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        header("Location: /login/sso_visitas.php");
        exit;
    }

    $_SESSION['cengisalas_last_activity'] = time();
    PermissionManager::loadUserPermissions();
}

function can_access($permission)
{
    return PermissionManager::can($permission);
}

function can_access_any(array $permissions)
{
    foreach ($permissions as $permission) {
        if (can_access($permission)) {
            return true;
        }
    }

    return false;
}

function current_role_name()
{
    return strtolower(trim($_SESSION['rol'] ?? 'usuario'));
}
