<?php
/**
 * Administración > Correo (SMTP): servidor de correo común a todos los módulos.
 * Solo superadmin. Lo que se guarda aquí (usuarios_menu.configuracion_smtp) lo usan
 * login, Solicitudes internas, Cengicursos, Comités, Laboratorio y Visitas
 * (ver login/config/smtp_central.php). Desactivado o incompleto, cada módulo vuelve a
 * sus MAIL_* del .env.
 */
session_start();

if (!isset($_SESSION['id_usuario'])) {
    header('Location: ../login.php');
    exit;
}
if ((int) ($_SESSION['es_superadmin'] ?? 0) !== 1) {
    http_response_code(403);
    die('Acceso restringido: solo el superadministrador configura el correo del sistema.');
}

require_once __DIR__ . '/../config/conexion.php';
require_once __DIR__ . '/../config/smtp_central.php';

use PHPMailer\PHPMailer\PHPMailer;

$conn = Conexion::conectar();
$h = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

if (empty($_SESSION['portal_smtp_csrf'])) {
    $_SESSION['portal_smtp_csrf'] = bin2hex(random_bytes(24));
}

$tablaExiste = true;
try {
    $fila = $conn->query('SELECT * FROM configuracion_smtp WHERE id = 1')->fetch(PDO::FETCH_ASSOC) ?: null;
} catch (Throwable $e) {
    $tablaExiste = false;
    $fila = null;
}

$errores = [];
$exito = '';
$prueba = null; // [ok(bool), mensaje]

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $tablaExiste) {
    if (!hash_equals($_SESSION['portal_smtp_csrf'], (string) ($_POST['csrf'] ?? ''))) {
        $errores[] = 'La sesión del formulario expiró. Vuelve a intentarlo.';
    } elseif (($_POST['accion'] ?? '') === 'guardar') {
        $datos = [
            'activo' => isset($_POST['activo']) ? 1 : 0,
            'host' => trim((string) ($_POST['host'] ?? '')),
            'puerto' => (int) ($_POST['puerto'] ?? 0),
            'cifrado' => (string) ($_POST['cifrado'] ?? 'tls'),
            'usuario' => trim((string) ($_POST['usuario'] ?? '')),
            'remitente_correo' => trim((string) ($_POST['remitente_correo'] ?? '')),
            'remitente_nombre' => trim((string) ($_POST['remitente_nombre'] ?? '')) ?: 'CENGICAÑA',
        ];
        $clave = (string) ($_POST['clave'] ?? '');

        if ($datos['host'] === '' || !preg_match('/^[A-Za-z0-9.-]+$/', $datos['host'])) {
            $errores[] = 'Escribe un servidor SMTP válido (por ejemplo mail.smtp2go.com).';
        }
        if ($datos['puerto'] < 1 || $datos['puerto'] > 65535) {
            $errores[] = 'El puerto debe estar entre 1 y 65535.';
        }
        if (!in_array($datos['cifrado'], ['tls', 'ssl', 'none'], true)) {
            $errores[] = 'Cifrado no válido.';
        }
        if ($datos['usuario'] === '') {
            $errores[] = 'Escribe el usuario SMTP.';
        }
        if (!filter_var($datos['remitente_correo'], FILTER_VALIDATE_EMAIL)) {
            $errores[] = 'El correo remitente no es válido.';
        }
        if ($clave === '' && empty($fila['clave_cifrada'])) {
            $errores[] = 'Escribe la contraseña SMTP.';
        }

        if (!$errores) {
            try {
                $claveCifrada = $clave !== '' ? cengi_smtp_cifrar($clave) : (string) $fila['clave_cifrada'];
                $conn->prepare(
                    'INSERT INTO configuracion_smtp (id, activo, host, puerto, cifrado, usuario, clave_cifrada, remitente_correo, remitente_nombre, actualizado_por)
                     VALUES (1, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                     ON DUPLICATE KEY UPDATE activo = VALUES(activo), host = VALUES(host), puerto = VALUES(puerto), cifrado = VALUES(cifrado),
                        usuario = VALUES(usuario), clave_cifrada = VALUES(clave_cifrada), remitente_correo = VALUES(remitente_correo),
                        remitente_nombre = VALUES(remitente_nombre), actualizado_por = VALUES(actualizado_por)'
                )->execute([
                    $datos['activo'], $datos['host'], $datos['puerto'], $datos['cifrado'], $datos['usuario'],
                    $claveCifrada, $datos['remitente_correo'], mb_substr($datos['remitente_nombre'], 0, 120, 'UTF-8'), (int) $_SESSION['id_usuario'],
                ]);
                $exito = $datos['activo']
                    ? 'Configuración guardada. Todos los módulos usarán este servidor de correo.'
                    : 'Configuración guardada pero desactivada: los módulos siguen usando su archivo .env.';
                $fila = $conn->query('SELECT * FROM configuracion_smtp WHERE id = 1')->fetch(PDO::FETCH_ASSOC) ?: null;
            } catch (Throwable $e) {
                $errores[] = $e instanceof RuntimeException ? $e->getMessage() : 'No se pudo guardar la configuración.';
                error_log('SMTP central: error al guardar: ' . $e->getMessage());
            }
        }
    } elseif (($_POST['accion'] ?? '') === 'probar') {
        $destino = trim((string) ($_POST['destino'] ?? ''));
        $config = $fila ? cengi_smtp_config_de_fila($fila) : null;

        if (!filter_var($destino, FILTER_VALIDATE_EMAIL)) {
            $prueba = [false, 'Escribe un correo de destino válido.'];
        } elseif ($config === null || !cengi_smtp_completa($config)) {
            $prueba = [false, 'Primero guarda una configuración completa.'];
        } else {
            $mail = new PHPMailer(true);
            try {
                $mail->isSMTP();
                $mail->Host = $config['host'];
                $mail->Port = $config['port'];
                $mail->SMTPAuth = true;
                $mail->Username = $config['username'];
                $mail->Password = $config['password'];
                $mail->SMTPSecure = cengi_smtp_secure($config['encryption'], $config['port']);
                $mail->SMTPAutoTLS = $config['encryption'] !== 'none';
                $mail->Timeout = 20;
                $mail->CharSet = 'UTF-8';
                $mail->setFrom($config['from_address'], $config['from_name']);
                $mail->addAddress($destino);
                $mail->isHTML(true);
                $mail->Subject = 'Prueba de correo - CENGICAÑA';
                $mail->Body = '<div style="font-family:Arial,sans-serif;color:#1a2e0a;"><h2 style="color:#73BC25;">CENGICAÑA</h2>'
                    . '<p>Este es un correo de prueba enviado desde <strong>Administración &gt; Correo (SMTP)</strong> del portal.</p>'
                    . '<p>Si lo recibiste, el servidor de correo de todos los módulos está funcionando.</p></div>';
                $mail->AltBody = 'Correo de prueba desde Administración > Correo (SMTP) del portal CENGICAÑA.';
                $mail->send();
                $prueba = [true, 'Correo de prueba enviado a ' . $destino . '. Revisa la bandeja de entrada (y la de spam).'];
            } catch (Throwable $e) {
                $prueba = [false, 'No se pudo enviar: ' . ($mail->ErrorInfo ?: $e->getMessage())];
            }
        }
    }
}

$config = $fila ? cengi_smtp_config_de_fila($fila) : null;
$completa = $config !== null && cengi_smtp_completa($config);
$enUso = $fila && (int) $fila['activo'] === 1 && $completa;
$claveIlegible = $fila && !empty($fila['clave_cifrada']) && $config['password'] === '';
$v = static fn($campo, $porDefecto = '') => $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['accion'] ?? '') === 'guardar' && $errores
    ? ($_POST[$campo] ?? $porDefecto)
    : ($fila[$campo] ?? $porDefecto);
$activoMarcado = $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['accion'] ?? '') === 'guardar' && $errores
    ? isset($_POST['activo'])
    : ($fila === null || (int) $fila['activo'] === 1);
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Correo (SMTP) | CENGICAÑA</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800;900&display=swap" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:wght,FILL@100..700,0..1&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="../assets/ingenios.css?v=<?= @filemtime(__DIR__ . '/../assets/ingenios.css') ?: '1' ?>">
    <link rel="stylesheet" href="../assets/menu-cengitech.css?v=<?= @filemtime(__DIR__ . '/../assets/menu-cengitech.css') ?: '1' ?>">
    <link rel="stylesheet" href="../assets/admin-cengitech.css?v=<?= @filemtime(__DIR__ . '/../assets/admin-cengitech.css') ?: '1' ?>">
    <style>
        .smtp-layout { display: grid; grid-template-columns: minmax(0, 1fr) 320px; gap: 22px; align-items: start; }
        .smtp-layout .form-card { max-width: none; }
        .smtp-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 0 16px; }
        .smtp-grid .is-wide { grid-column: 1 / -1; }
        .smtp-status { display: flex; gap: 12px; align-items: flex-start; padding: 16px; border-radius: 16px; border: 1px solid var(--border); background: #fff; margin-bottom: 18px; }
        .smtp-status strong { display: block; font-size: 14px; color: var(--primary-deep); }
        .smtp-status span.txt { font-size: 12.5px; color: var(--muted); line-height: 1.5; }
        .smtp-status .material-symbols-outlined { font-size: 26px; }
        .smtp-status.is-ok { border-color: #bfe0a0; background: #f3f9ec; }
        .smtp-status.is-ok .material-symbols-outlined { color: #4f8f1a; }
        .smtp-status.is-off .material-symbols-outlined { color: #b7791f; }
        .smtp-check { display: flex; gap: 10px; align-items: flex-start; padding: 14px; border: 1px solid var(--border); border-radius: 14px; margin-bottom: 18px; cursor: pointer; }
        .smtp-check input { margin-top: 3px; width: 18px; height: 18px; accent-color: #73BC25; }
        .smtp-check strong { display: block; font-size: 13.5px; }
        .smtp-check span { font-size: 12px; color: var(--muted); }
        .smtp-side .form-card { padding: 22px; }
        .smtp-side h2 { margin: 0 0 6px; font-size: 16px; color: var(--primary-deep); }
        .smtp-side ul { margin: 8px 0 0; padding-left: 18px; font-size: 13px; line-height: 1.8; color: var(--text); }
        .alert-ok { margin-bottom: 20px; padding: 14px 16px; display: flex; gap: 10px; border: 1px solid #bfe0a0; border-radius: 14px; background: #f3f9ec; color: #3f7414; font-size: 13px; font-weight: 600; line-height: 1.5; }
        @media (max-width: 900px) { .smtp-layout, .smtp-grid { grid-template-columns: 1fr; } }
    </style>
</head>
<body class="cx-admin">
<?php require_once __DIR__ . '/../config/admin_layout.php'; cengi_admin_header('correo'); ?>
<div class="ingenios-shell">
    <a href="../Menu.php" class="btn-back">
        <span class="material-symbols-outlined">arrow_back</span>
        Volver al panel
    </a>

    <div class="ingenios-topbar">
        <div class="page-heading">
            <span class="eyebrow">Administración</span>
            <h1>Correo (SMTP)</h1>
            <p>Servidor de correo único para las notificaciones de todos los módulos.</p>
        </div>
    </div>

    <?php if (!$tablaExiste): ?>
        <div class="alert-banner">
            <span class="material-symbols-outlined">error</span>
            <span>Falta la tabla <code>configuracion_smtp</code> en usuarios_menu. Ejecuta <code>php deploy/mysql/migrar-esquema.php login</code> con el usuario de migraciones.</span>
        </div>
    <?php endif; ?>
    <?php foreach ($errores as $error): ?>
        <div class="alert-banner"><span class="material-symbols-outlined">error</span><span><?= $h($error) ?></span></div>
    <?php endforeach; ?>
    <?php if ($exito !== ''): ?>
        <div class="alert-ok"><span class="material-symbols-outlined">check_circle</span><span><?= $h($exito) ?></span></div>
    <?php endif; ?>
    <?php if ($prueba !== null): ?>
        <div class="<?= $prueba[0] ? 'alert-ok' : 'alert-banner' ?>">
            <span class="material-symbols-outlined"><?= $prueba[0] ? 'mark_email_read' : 'error' ?></span><span><?= $h($prueba[1]) ?></span>
        </div>
    <?php endif; ?>
    <?php if ($claveIlegible): ?>
        <div class="alert-banner"><span class="material-symbols-outlined">key_off</span><span>La contraseña guardada no se puede descifrar (cambió SIGEC_SSO_SECRET). Escríbela de nuevo y guarda.</span></div>
    <?php endif; ?>

    <?php if ($enUso): ?>
        <div class="smtp-status is-ok">
            <span class="material-symbols-outlined">verified</span>
            <div><strong>En uso por todos los módulos</strong><span class="txt">Los correos salen por <?= $h($config['host']) ?>:<?= (int) $config['port'] ?> como <?= $h($config['from_address']) ?>.</span></div>
        </div>
    <?php else: ?>
        <div class="smtp-status is-off">
            <span class="material-symbols-outlined">warning</span>
            <div><strong><?= $fila ? ($completa ? 'Configuración desactivada' : 'Configuración incompleta') : 'Sin configuración central' ?></strong>
                <span class="txt">Cada módulo usa las variables MAIL_* de su archivo .env. Completa y activa este formulario para usar un solo servidor en todo el sistema.</span></div>
        </div>
    <?php endif; ?>

    <div class="smtp-layout">
        <form method="POST" class="form-card" autocomplete="off">
            <input type="hidden" name="csrf" value="<?= $h($_SESSION['portal_smtp_csrf']) ?>">
            <input type="hidden" name="accion" value="guardar">
            <h1>Servidor de correo</h1>
            <p class="form-sub">Datos de la cuenta SMTP (por ejemplo SMTP2GO). El remitente debe estar verificado en el proveedor.</p>

            <label class="smtp-check">
                <input type="checkbox" name="activo" value="1" <?= $activoMarcado ? 'checked' : '' ?>>
                <div><strong>Usar esta configuración en todos los módulos</strong><span>Si la desactivas, cada módulo vuelve a su archivo .env.</span></div>
            </label>

            <div class="smtp-grid">
                <div class="form-field is-wide">
                    <label for="host">Servidor SMTP</label>
                    <input id="host" name="host" value="<?= $h($v('host', 'mail.smtp2go.com')) ?>" required>
                </div>
                <div class="form-field">
                    <label for="puerto">Puerto</label>
                    <input id="puerto" name="puerto" type="number" min="1" max="65535" value="<?= $h($v('puerto', '587')) ?>" required>
                    <p class="form-help">SMTP2GO: 587 con STARTTLS o 465 con SSL. El 2525 suele estar bloqueado en la red.</p>
                </div>
                <div class="form-field">
                    <label for="cifrado">Cifrado</label>
                    <?php $cifrado = (string) $v('cifrado', 'tls'); ?>
                    <select id="cifrado" name="cifrado">
                        <option value="tls" <?= $cifrado === 'tls' ? 'selected' : '' ?>>STARTTLS (recomendado)</option>
                        <option value="ssl" <?= $cifrado === 'ssl' ? 'selected' : '' ?>>SSL/TLS (puerto 465)</option>
                        <option value="none" <?= $cifrado === 'none' ? 'selected' : '' ?>>Sin cifrado</option>
                    </select>
                </div>
                <div class="form-field">
                    <label for="usuario">Usuario SMTP</label>
                    <input id="usuario" name="usuario" value="<?= $h($v('usuario')) ?>" autocomplete="off" required>
                </div>
                <div class="form-field">
                    <label for="clave">Contraseña SMTP</label>
                    <input id="clave" name="clave" type="password" autocomplete="new-password"
                           placeholder="<?= !empty($fila['clave_cifrada']) ? '•••••••• (guardada, déjala vacía para conservarla)' : '' ?>">
                    <p class="form-help">Se guarda cifrada.</p>
                </div>
                <div class="form-field">
                    <label for="remitente_correo">Correo remitente</label>
                    <input id="remitente_correo" name="remitente_correo" type="email" value="<?= $h($v('remitente_correo')) ?>" placeholder="notificaciones@cengicana.org" required>
                </div>
                <div class="form-field">
                    <label for="remitente_nombre">Nombre remitente</label>
                    <input id="remitente_nombre" name="remitente_nombre" value="<?= $h($v('remitente_nombre', 'CENGICAÑA')) ?>" maxlength="120">
                </div>
            </div>

            <div class="form-actions">
                <button type="submit" class="btn-primary" <?= $tablaExiste ? '' : 'disabled' ?>>
                    <span class="material-symbols-outlined">save</span>
                    Guardar configuración
                </button>
                <a href="../Menu.php" class="btn-secondary">Cancelar</a>
            </div>
            <?php if (!empty($fila['actualizado_en'])): ?>
                <p class="form-help" style="margin-top:14px;">Última actualización: <?= $h(date('d/m/Y H:i', strtotime((string) $fila['actualizado_en']))) ?></p>
            <?php endif; ?>
        </form>

        <aside class="smtp-side">
            <form method="POST" class="form-card" style="margin-bottom:18px;">
                <input type="hidden" name="csrf" value="<?= $h($_SESSION['portal_smtp_csrf']) ?>">
                <input type="hidden" name="accion" value="probar">
                <h2>Enviar correo de prueba</h2>
                <p class="form-help" style="margin-bottom:14px;">Usa la configuración guardada (aunque esté desactivada).</p>
                <div class="form-field">
                    <label for="destino">Enviar a</label>
                    <input id="destino" name="destino" type="email" value="<?= $h($_POST['destino'] ?? ($_SESSION['correo'] ?? '')) ?>" required>
                </div>
                <button type="submit" class="btn-primary" <?= $completa ? '' : 'disabled' ?>>
                    <span class="material-symbols-outlined">send</span>
                    Enviar prueba
                </button>
            </form>

            <div class="form-card">
                <h2>Módulos que la usan</h2>
                <ul>
                    <li>Portal (recuperar contraseña)</li>
                    <li>Solicitudes internas y Buzón de ideas</li>
                    <li>Cengicursos</li>
                    <li>Comités</li>
                    <li>Laboratorio</li>
                    <li>Visitas</li>
                </ul>
                <p class="form-help" style="margin-top:10px;">Los cambios se aplican en menos de un minuto, también en los procesos en segundo plano.</p>
            </div>
        </aside>
    </div>
</div>
<?php cengi_admin_footer(); ?>
</body>
</html>
