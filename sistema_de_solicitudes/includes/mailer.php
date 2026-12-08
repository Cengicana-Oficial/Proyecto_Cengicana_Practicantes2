<?php
declare(strict_types=1);

/*
 * Avisos por correo de Solicitudes internas
 * -----------------------------------------
 * Complementan la campana del sistema para quien no esta dentro de la plataforma:
 *  - solicitud nueva: a los jefes que gestionan el programa destino (si no hay
 *    ninguno, a los superadmin del modulo, para que nadie la pierda), con copia
 *    opcional a Direccion y a correos adicionales;
 *  - cambio de estado/seguimiento: al solicitante, en los estados elegidos.
 * Nunca se avisa al usuario que hizo la accion.
 *
 * Que se envia se edita en la vista "Correos" (tabla `configuracion_correo`); cada
 * envio queda en `correo_registro`. Usa el servidor SMTP del portal (Administracion >
 * Correo (SMTP), login/config/smtp_central.php) o, si no esta activo, los MAIL_* de
 * login/.env, ambos via app_env_value(), y el PHPMailer instalado en login/vendor.
 * SOLICITUDES_CORREO_ACTIVO=0 en el .env apaga todo sin importar la pantalla.
 * Un fallo de correo nunca interrumpe la solicitud.
 */

use PHPMailer\PHPMailer\PHPMailer;

const MAIL_STATUSES = ['recibido', 'proceso', 'completado', 'rechazado'];

const MAIL_SETTINGS_DEFAULTS = [
    'activo' => '1',
    'nueva_destino' => '1',
    'nueva_direccion' => '0',
    'correos_copia' => '',
    'avance_estados' => 'recibido,proceso,completado,rechazado',
];

/** Vista "Correos": superadmin y administradores de usuarios del modulo. */
function can_manage_mail_settings(array $user): bool
{
    return is_superadmin($user) || can_manage_users($user);
}

function mail_env_enabled(): bool
{
    return !in_array(strtolower(app_env_value('SOLICITUDES_CORREO_ACTIVO', '1')), ['0', 'false', 'no', 'off'], true);
}

/** Remitente configurado, o '' si falta algun dato SMTP o sigue con valores de ejemplo (change-me). */
function mail_smtp_sender(): string
{
    $user = app_env_value('MAIL_USERNAME');
    $password = app_env_value('MAIL_PASSWORD');
    $from = app_env_value('MAIL_FROM_ADDRESS');

    if ($user === '' || $password === '' || $user === 'change-me' || $password === 'change-me' || !filter_var($from, FILTER_VALIDATE_EMAIL)) {
        return '';
    }

    return $from;
}

function mail_settings(PDO $pdo, bool $reload = false): array
{
    static $settings = null;

    if ($settings === null || $reload) {
        $settings = MAIL_SETTINGS_DEFAULTS;
        foreach ($pdo->query('SELECT clave, valor FROM configuracion_correo')->fetchAll(PDO::FETCH_KEY_PAIR) as $key => $value) {
            if (array_key_exists($key, $settings)) {
                $settings[$key] = (string) $value;
            }
        }
    }

    return $settings;
}

function save_mail_settings(PDO $pdo, array $values): void
{
    $stmt = $pdo->prepare(
        'INSERT INTO configuracion_correo (clave, valor) VALUES (?, ?)
         ON DUPLICATE KEY UPDATE valor = VALUES(valor)'
    );
    foreach (array_intersect_key($values, MAIL_SETTINGS_DEFAULTS) as $key => $value) {
        $stmt->execute([$key, (string) $value]);
    }
    mail_settings($pdo, true);
}

/** Separa y valida una lista de correos escrita a mano (comas, punto y coma o saltos de linea). */
function parse_mail_list(string $value, array &$invalid = []): array
{
    $emails = [];
    foreach (preg_split('/[\s,;]+/', $value, -1, PREG_SPLIT_NO_EMPTY) as $email) {
        if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $emails[strtolower($email)] = $email;
        } else {
            $invalid[] = $email;
        }
    }

    return array_values($emails);
}

function mail_enabled(PDO $pdo): bool
{
    return mail_env_enabled() && mail_settings($pdo)['activo'] === '1';
}

/** Enlace absoluto al detalle de una solicitud (SOLICITUDES_URL permite fijar la base publica). */
function mail_request_link(int $requestId): string
{
    $base = rtrim(app_env_value('SOLICITUDES_URL'), '/');
    if ($base === '') {
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
        $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/sistema_de_solicitudes/index.php')), '/');
        $base = "{$scheme}://{$host}{$dir}";
    }

    return "{$base}/index.php?view=detalle&id={$requestId}";
}

/** Enlace absoluto a una vista del modulo (index.php?view=...). */
function mail_view_link(string $view): string
{
    return str_replace('view=detalle&id=0', 'view=' . rawurlencode($view), mail_request_link(0));
}

/**
 * Envia un correo y lo deja en `correo_registro`. Devuelve '' si salio bien o el
 * motivo del fallo.
 */
function send_request_mail(PDO $pdo, string $type, string $code, string $to, string $name, string $subject, string $html): string
{
    $error = '';
    $autoload = __DIR__ . '/../../login/vendor/autoload.php';

    if (!is_file($autoload)) {
        $error = 'Falta login/vendor (PHPMailer).';
    } elseif (($from = mail_smtp_sender()) === '') {
        $error = 'Configuracion SMTP incompleta: configurala en el portal (Administracion > Correo (SMTP)).';
    } else {
        require_once $autoload;
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $mail = new PHPMailer(true);
            try {
                $mail->isSMTP();
                $mail->Host = app_env_value('MAIL_HOST', 'mail.smtp2go.com');
                $mail->Port = (int) app_env_value('MAIL_PORT', '2525');
                $mail->SMTPAuth = true;
                $mail->Username = app_env_value('MAIL_USERNAME');
                $mail->Password = app_env_value('MAIL_PASSWORD');
                $cifrado = strtolower(app_env_value('MAIL_ENCRYPTION', 'tls'));
                $mail->SMTPSecure = $cifrado === 'ssl' ? PHPMailer::ENCRYPTION_SMTPS : ($cifrado === 'none' ? '' : PHPMailer::ENCRYPTION_STARTTLS);
                $mail->SMTPAutoTLS = $cifrado !== 'none';
                $mail->CharSet = 'UTF-8';
                $mail->setFrom($from, app_env_value('MAIL_FROM_NAME', 'CENGICANA'));
                $mail->addAddress($to, $name);
                $mail->isHTML(true);
                $mail->Subject = $subject;
                $mail->Body = $html;
                $mail->AltBody = trim(html_entity_decode(strip_tags(str_replace(['<br>', '</p>', '</tr>'], "\n", $html)), ENT_QUOTES, 'UTF-8'));
                $mail->send();
                $error = '';
                break;
            } catch (Throwable $exception) {
                $error = $mail->ErrorInfo ?: $exception->getMessage();
                if ($attempt < 3) {
                    usleep(300000);
                }
            }
        }
    }

    if ($error !== '') {
        error_log("Solicitudes internas: no se pudo enviar el correo a {$to}: {$error}");
    }

    try {
        $pdo->prepare(
            'INSERT INTO correo_registro (tipo, solicitud_codigo, destinatario, asunto, estado, error) VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([
            $type,
            $code !== '' ? $code : null,
            mb_substr($to, 0, 190, 'UTF-8'),
            mb_substr($subject, 0, 255, 'UTF-8'),
            $error === '' ? 'enviado' : 'fallido',
            $error !== '' ? mb_substr($error, 0, 255, 'UTF-8') : null,
        ]);
    } catch (Throwable $exception) {
        error_log('Solicitudes internas: no se pudo registrar el correo: ' . $exception->getMessage());
    }

    return $error;
}

/*
 * Plantilla de los correos
 * ------------------------
 * Una sola plantilla para todos los avisos: tablas y estilos en linea (Outlook,
 * Gmail y celular), sin imagenes externas (no se bloquean), texto de vista previa
 * oculto, encabezado con la marca, titulo, chips (tipo, prioridad, plazo), datos,
 * nota destacada, boton, "que sigue" y el motivo por el que se recibe el aviso.
 */
const MAIL_TONES = [
    'green' => ['#eef8df', '#2d5a0a'],
    'amber' => ['#fff4d6', '#6b4e00'],
    'red' => ['#ffe9dc', '#9a3a00'],
    'blue' => ['#e6f0fa', '#1d4f7a'],
    'gray' => ['#eef0ee', '#4a5548'],
];

const MAIL_TIPOS = ['compra' => 'Compra', 'ti' => 'Soporte TI', 'apoyo' => 'Apoyo entre áreas'];

/** Chip de prioridad para los correos: [texto, tono]. */
function mail_priority_chip(string $prioridad): array
{
    return match ($prioridad) {
        'alta' => ['Prioridad alta', 'red'],
        'baja' => ['Prioridad baja', 'gray'],
        default => ['Prioridad media', 'amber'],
    };
}

/** Chip de plazo ("Vence en 3 días", "Vencida") o null si no hay fecha. */
function mail_due_chip(?string $fecha): ?array
{
    if (!$fecha) {
        return null;
    }
    $dias = (int) floor((strtotime($fecha . ' 00:00:00') - strtotime(date('Y-m-d') . ' 00:00:00')) / 86400);
    $texto = date('d/m/Y', strtotime($fecha));

    return match (true) {
        $dias < 0 => ['Vencida (' . $texto . ')', 'red'],
        $dias === 0 => ['Vence hoy', 'red'],
        $dias <= 3 => ['Vence en ' . $dias . ' día' . ($dias === 1 ? '' : 's') . ' (' . $texto . ')', 'amber'],
        default => ['Para el ' . $texto, 'gray'],
    };
}

/**
 * Correo completo. Claves de $o (todas opcionales salvo title):
 *  brand, eyebrow, tone, title, preheader, name, intro, chips [[texto, tono]],
 *  steps [etiquetas] + step (indice actual) + step_tone, rows [etiqueta => valor],
 *  quote (texto citado) + quote_label, note + note_label, cta [url, texto],
 *  next (que sigue), reason (por que lo recibe).
 */
function mail_render(array $o): string
{
    $font = "font-family:'Segoe UI',Roboto,Helvetica,Arial,sans-serif;";
    $tone = MAIL_TONES[$o['tone'] ?? 'green'] ?? MAIL_TONES['green'];
    $brand = e($o['brand'] ?? 'Solicitudes internas');
    $chip = static function (string $text, string $chipTone): string {
        [$bg, $fg] = MAIL_TONES[$chipTone] ?? MAIL_TONES['gray'];
        return '<span style="display:inline-block;margin:0 6px 6px 0;padding:4px 10px;border-radius:999px;background:' . $bg . ';color:' . $fg
            . ';font-size:12px;font-weight:700;line-height:16px;">' . e($text) . '</span>';
    };

    $html = '<!DOCTYPE html><html lang="es"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<meta name="color-scheme" content="light"><title>' . e((string) ($o['title'] ?? '')) . '</title></head>'
        . '<body style="margin:0;padding:0;background:#f2f4ef;">';
    if (!empty($o['preheader'])) {
        $html .= '<div style="display:none;max-height:0;overflow:hidden;opacity:0;color:transparent;">' . e((string) $o['preheader'])
            . str_repeat('&#847;&zwnj;&nbsp;', 30) . '</div>';
    }
    $html .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#f2f4ef;"><tr><td align="center" style="padding:24px 12px;">'
        . '<table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0" style="width:100%;max-width:600px;' . $font . '">'
        // Encabezado con la marca
        . '<tr><td style="background:#0b3d18;border-radius:14px 14px 0 0;padding:18px 28px;">'
        . '<span style="' . $font . 'font-size:19px;font-weight:800;color:#ffffff;letter-spacing:-.2px;">Cengi<span style="color:#bcf32e;">Colabora</span></span>'
        . '<span style="' . $font . 'font-size:12px;color:#a9c99a;padding-left:10px;">' . $brand . '</span>'
        . '</td></tr>'
        . '<tr><td style="height:4px;line-height:4px;font-size:0;background:#73bc25;">&nbsp;</td></tr>'
        // Cuerpo
        . '<tr><td style="background:#ffffff;padding:28px 28px 8px;">';

    if (!empty($o['eyebrow'])) {
        $html .= '<div style="display:inline-block;padding:4px 10px;border-radius:6px;background:' . $tone[0] . ';color:' . $tone[1]
            . ';font-size:11px;font-weight:800;letter-spacing:.06em;text-transform:uppercase;">' . e((string) $o['eyebrow']) . '</div>';
    }
    $html .= '<h1 style="margin:12px 0 6px;font-size:22px;line-height:28px;font-weight:800;color:#13301c;">' . e((string) ($o['title'] ?? '')) . '</h1>';
    if (!empty($o['chips'])) {
        $html .= '<div style="margin:10px 0 4px;">';
        foreach ($o['chips'] as $c) {
            if ($c) {
                $html .= $chip((string) $c[0], (string) $c[1]);
            }
        }
        $html .= '</div>';
    }
    if (!empty($o['name'])) {
        $html .= '<p style="margin:16px 0 4px;font-size:15px;line-height:22px;color:#1f2a1c;">Hola ' . e((string) $o['name']) . ',</p>';
    }
    if (!empty($o['intro'])) {
        $html .= '<p style="margin:4px 0 16px;font-size:15px;line-height:22px;color:#3a4736;">' . e((string) $o['intro']) . '</p>';
    }

    // Progreso de estados (Recibido > En proceso > Completado)
    if (!empty($o['steps'])) {
        $actual = (int) ($o['step'] ?? 0);
        $stepTone = MAIL_TONES[$o['step_tone'] ?? 'green'] ?? MAIL_TONES['green'];
        $html .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:6px 0 18px;"><tr>';
        foreach (array_values($o['steps']) as $i => $etiqueta) {
            $hecho = $i < $actual;
            $esActual = $i === $actual;
            $barra = $hecho || $esActual ? ($esActual ? $stepTone[1] : '#73bc25') : '#dfe5da';
            $color = $esActual ? $stepTone[1] : ($hecho ? '#2d5a0a' : '#8a9586');
            $html .= '<td style="padding:0 3px;vertical-align:top;">'
                . '<div style="height:6px;line-height:6px;font-size:0;border-radius:3px;background:' . $barra . ';">&nbsp;</div>'
                . '<div style="padding-top:6px;font-size:12px;font-weight:' . ($esActual ? '800' : '600') . ';color:' . $color . ';">'
                . ($hecho ? '&#10003; ' : '') . e((string) $etiqueta) . '</div></td>';
        }
        $html .= '</tr></table>';
    }

    // Nota destacada (observacion, indicacion, motivo)
    if (!empty($o['note'])) {
        $html .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 16px;"><tr>'
            . '<td style="background:' . $tone[0] . ';border-left:4px solid ' . $tone[1] . ';border-radius:8px;padding:12px 16px;">'
            . (!empty($o['note_label']) ? '<div style="font-size:11px;font-weight:800;letter-spacing:.05em;text-transform:uppercase;color:' . $tone[1] . ';padding-bottom:4px;">' . e((string) $o['note_label']) . '</div>' : '')
            . '<div style="font-size:14px;line-height:21px;color:#1f2a1c;">' . nl2br(e((string) $o['note'])) . '</div></td></tr></table>';
    }

    // Datos
    $rows = array_filter($o['rows'] ?? [], static fn($v): bool => $v !== '' && $v !== null);
    if ($rows) {
        $html .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 16px;border:1px solid #e3e9de;border-radius:10px;border-collapse:separate;">';
        $n = 0;
        foreach ($rows as $label => $value) {
            $borde = $n++ > 0 ? 'border-top:1px solid #edf1ea;' : '';
            $html .= '<tr><td width="34%" style="' . $borde . 'padding:10px 14px;font-size:13px;color:#6b7a66;vertical-align:top;">' . e((string) $label) . '</td>'
                . '<td style="' . $borde . 'padding:10px 14px;font-size:14px;font-weight:600;color:#1f2a1c;vertical-align:top;">' . nl2br(e((string) $value)) . '</td></tr>';
        }
        $html .= '</table>';
    }

    // Texto citado (descripcion de la solicitud)
    if (!empty($o['quote'])) {
        $html .= (!empty($o['quote_label']) ? '<div style="font-size:12px;font-weight:700;color:#6b7a66;padding-bottom:6px;">' . e((string) $o['quote_label']) . '</div>' : '')
            . '<div style="margin:0 0 18px;padding:12px 16px;background:#f7f9f5;border-radius:8px;font-size:14px;line-height:21px;color:#3a4736;">'
            . nl2br(e((string) $o['quote'])) . '</div>';
    }

    // Boton (a prueba de Outlook: celda con fondo)
    if (!empty($o['cta'])) {
        [$url, $label] = $o['cta'];
        $html .= '<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:6px 0 20px;"><tr>'
            . '<td align="center" bgcolor="#5e9b1d" style="border-radius:10px;">'
            . '<a href="' . e((string) $url) . '" target="_blank" style="display:inline-block;padding:13px 26px;font-size:15px;font-weight:800;color:#ffffff;text-decoration:none;border-radius:10px;' . $font . '">'
            . e((string) $label) . ' &rarr;</a></td></tr></table>';
    }

    if (!empty($o['next'])) {
        $html .= '<p style="margin:0 0 20px;font-size:13px;line-height:20px;color:#3a4736;"><strong style="color:#13301c;">¿Qué sigue?</strong> ' . e((string) $o['next']) . '</p>';
    }

    $html .= '</td></tr>'
        // Pie
        . '<tr><td style="background:#f8faf6;border-top:1px solid #e8ede4;border-radius:0 0 14px 14px;padding:16px 28px;font-size:12px;line-height:18px;color:#7a8676;">'
        . (!empty($o['reason']) ? e((string) $o['reason']) . '<br>' : '')
        . 'Aviso automático de CENGICAÑA; no respondas a este correo.'
        . '</td></tr>'
        . '</table></td></tr></table></body></html>';

    return $html;
}

/** Compatibilidad: avisos simples con la plantilla nueva. $rows: [etiqueta => valor]. */
function mail_layout(string $name, string $intro, array $rows, string $link, string $note = '', string $button = 'Ver solicitud'): string
{
    return mail_render([
        'title' => $intro,
        'name' => $name,
        'rows' => $rows,
        'note' => $note,
        'cta' => [$link, $button],
    ]);
}

/** [asunto, html] del aviso de solicitud nueva. */
function mail_new_request(array $request, string $recipientName): array
{
    $alta = ($request['prioridad'] ?? '') === 'alta';
    $tipo = MAIL_TIPOS[$request['tipo']] ?? ucfirst((string) $request['tipo']);

    return [
        ($alta ? '[Prioridad alta] ' : '') . "Nueva solicitud {$request['codigo']}: {$request['titulo']}",
        mail_render([
            'eyebrow' => 'Nueva solicitud · ' . $request['codigo'],
            'tone' => $alta ? 'red' : 'green',
            'title' => (string) $request['titulo'],
            'preheader' => "{$request['solicitante_nombre']} ({$request['programa_origen']}) necesita: " . mb_strimwidth((string) $request['descripcion'], 0, 90, '…', 'UTF-8'),
            'chips' => [[$tipo, 'blue'], mail_priority_chip((string) $request['prioridad']), mail_due_chip($request['fecha_requerida'] ?? null)],
            'name' => $recipientName,
            'intro' => "{$request['solicitante_nombre']} registró una solicitud para {$request['programa_destino']}. Está esperando que alguien la tome.",
            'rows' => [
                'Solicitante' => trim((string) $request['solicitante_nombre'] . ' · ' . $request['programa_origen']),
                'Para' => $request['programa_destino'],
                'Proveedor sugerido' => $request['proveedor_sugerido'] ?? '',
                'Monto estimado' => isset($request['monto_estimado']) && $request['monto_estimado'] !== null && $request['monto_estimado'] !== '' ? 'Q ' . number_format((float) $request['monto_estimado'], 2) : '',
            ],
            'quote_label' => 'Lo que se necesita',
            'quote' => mb_strimwidth((string) $request['descripcion'], 0, 700, '…', 'UTF-8'),
            'cta' => [mail_request_link((int) $request['id']), 'Abrir y dar seguimiento'],
            'next' => 'Ábrela, cámbiala a "En proceso" y, si hace falta, delégala a alguien de tu equipo. El solicitante recibe un aviso con cada avance.',
            'reason' => "Recibes este aviso porque gestionas las solicitudes que llegan a {$request['programa_destino']}.",
        ]),
    ];
}

/** [asunto, html] del aviso de avance al solicitante. */
function mail_request_progress(array $request, string $actorName, string $status, string $observation): array
{
    $label = estado_label($status);
    $rechazada = $status === 'rechazado';
    $pasos = ['Recibido', 'En proceso', $rechazada ? 'Rechazado' : 'Completado'];
    $paso = ['recibido' => 0, 'proceso' => 1, 'completado' => 2, 'rechazado' => 2][$status] ?? 0;
    $tono = match ($status) { 'completado' => 'green', 'rechazado' => 'red', 'proceso' => 'amber', default => 'blue' };
    $titulos = [
        'recibido' => 'Tu solicitud fue recibida',
        'proceso' => 'Tu solicitud está en proceso',
        'completado' => 'Tu solicitud fue completada',
        'rechazado' => 'Tu solicitud fue rechazada',
    ];
    $siguientes = [
        'recibido' => "{$request['programa_destino']} ya la tiene. Te avisaremos cuando empiecen a trabajarla.",
        'proceso' => 'El área responsable está trabajando en ella. Si te piden información, respóndela desde la solicitud.',
        'completado' => 'Revisa el resultado y los documentos adjuntos. Si algo no quedó bien, crea una nueva solicitud haciendo referencia a esta.',
        'rechazado' => 'Lee el motivo. Si puedes corregirlo, crea una nueva solicitud con la información que hacía falta.',
    ];

    return [
        "{$request['codigo']}: {$label} · {$request['titulo']}",
        mail_render([
            'eyebrow' => 'Avance · ' . $request['codigo'],
            'tone' => $tono,
            'title' => $titulos[$status] ?? "Tu solicitud cambió a {$label}",
            'preheader' => $observation !== '' ? "{$actorName}: " . mb_strimwidth($observation, 0, 100, '…', 'UTF-8') : "{$request['titulo']} — {$label}",
            'name' => (string) $request['solicitante_nombre'],
            'intro' => "{$actorName} ({$request['programa_destino']}) registró un avance en \"{$request['titulo']}\".",
            'steps' => $pasos,
            'step' => $paso,
            'step_tone' => $tono,
            'note_label' => $rechazada ? 'Motivo' : 'Comentario del seguimiento',
            'note' => $observation,
            'rows' => [
                'Solicitud' => $request['codigo'] . ' · ' . $request['titulo'],
                'Atiende' => $request['programa_destino'],
                'Fecha requerida' => !empty($request['fecha_requerida']) ? date('d/m/Y', strtotime((string) $request['fecha_requerida'])) : '',
            ],
            'cta' => [mail_request_link((int) $request['id']), 'Ver la solicitud'],
            'next' => $siguientes[$status] ?? '',
            'reason' => 'Recibes este aviso porque tú creaste esta solicitud.',
        ]),
    ];
}

/** Solicitud con sus programas y su solicitante. */
function mail_fetch_request(PDO $pdo, string $menuDbName, int $requestId): ?array
{
    $stmt = $pdo->prepare(
        "SELECT s.*, po.nombre AS programa_origen, pd.nombre AS programa_destino,
                u.nombre AS solicitante_nombre, u.correo AS solicitante_correo
         FROM solicitudes s
         INNER JOIN programas po ON po.id = s.programa_origen_id
         LEFT JOIN programas pd ON pd.id = s.programa_destino_id
         LEFT JOIN {$menuDbName}.usuarios u ON u.id = s.solicitante_id
         WHERE s.id = ?"
    );
    $stmt->execute([$requestId]);

    return $stmt->fetch() ?: null;
}

/** Solicitud ficticia para la vista previa y las pruebas: nunca datos reales, el correo de prueba va a cualquier direccion. */
function mail_sample_request(): array
{
    return [
        'id' => 0,
        'codigo' => 'SOL-0000-000',
        'titulo' => 'Solicitud de ejemplo: compra de reactivos',
        'tipo' => 'compra',
        'prioridad' => 'alta',
        'programa_origen' => 'Programa origen',
        'programa_destino' => 'Programa destino',
        'fecha_requerida' => date('Y-m-d', strtotime('+3 days')),
        'descripcion' => "Texto de ejemplo: se necesitan 4 frascos de reactivo para los análisis de la próxima semana.\nSe adjunta la cotización del proveedor.",
        'proveedor_sugerido' => 'Proveedor de ejemplo',
        'monto_estimado' => 1250.00,
        'solicitante_nombre' => 'Persona solicitante',
        'solicitante_correo' => '',
    ];
}

/** [asunto, html] del aviso de asignacion (responsable o apoyo) a una persona del equipo. */
function mail_assignment(array $request, string $assigneeName, string $actorName, string $rol, string $nota): array
{
    $responsable = $rol === 'responsable';

    return [
        ($responsable ? 'Te toca dar seguimiento: ' : 'Te sumaron como apoyo: ') . "{$request['codigo']} · {$request['titulo']}",
        mail_render([
            'eyebrow' => ($responsable ? 'Eres responsable' : 'Eres apoyo') . ' · ' . $request['codigo'],
            'tone' => $responsable ? 'green' : 'blue',
            'title' => (string) $request['titulo'],
            'preheader' => "{$actorName} te asignó esta solicitud" . ($nota !== '' ? ': ' . mb_strimwidth($nota, 0, 90, '…', 'UTF-8') : '.'),
            'chips' => [[MAIL_TIPOS[$request['tipo']] ?? ucfirst((string) $request['tipo']), 'blue'], mail_priority_chip((string) $request['prioridad']), mail_due_chip($request['fecha_requerida'] ?? null)],
            'name' => $assigneeName,
            'intro' => "{$actorName} te asignó esta solicitud " . ($responsable ? 'para que le des seguimiento hasta cerrarla.' : 'para que apoyes a quien le da seguimiento.'),
            'note_label' => 'Indicación de tu jefe',
            'note' => $nota,
            'rows' => [
                'Tu rol' => $responsable ? 'Responsable: actualizas el estado, la fecha y los documentos' : 'Apoyo: aportas comentarios y documentos',
                'Solicitante' => trim((string) $request['solicitante_nombre'] . ' · ' . $request['programa_origen']),
            ],
            'quote_label' => 'Lo que se necesita',
            'quote' => mb_strimwidth((string) ($request['descripcion'] ?? ''), 0, 500, '…', 'UTF-8'),
            'cta' => [mail_request_link((int) $request['id']), $responsable ? 'Dar seguimiento' : 'Ver y aportar'],
            'next' => $responsable
                ? 'Cámbiala a "En proceso" cuando empieces y registra cada avance: el solicitante recibe un aviso con cada uno.'
                : 'Deja tus comentarios o documentos en la solicitud; el responsable los verá en el historial.',
            'reason' => 'Recibes este aviso porque te asignaron esta solicitud en ' . ($request['programa_destino'] ?? 'tu programa') . '.',
        ]),
    ];
}

/** [asunto, html] del aviso de tarea asignada. */
function mail_task(array $request, string $assigneeName, string $actorName, string $titulo, ?string $fechaLimite): array
{
    return [
        "Nueva tarea: {$titulo} ({$request['codigo']})",
        mail_render([
            'eyebrow' => 'Tarea asignada · ' . $request['codigo'],
            'tone' => 'amber',
            'title' => $titulo,
            'preheader' => "{$actorName} te asignó una tarea" . ($fechaLimite ? ' para el ' . date('d/m/Y', strtotime($fechaLimite)) : '') . '.',
            'chips' => [$fechaLimite ? mail_due_chip($fechaLimite) : ['Sin fecha límite', 'gray']],
            'name' => $assigneeName,
            'intro' => "{$actorName} te asignó una tarea dentro de la solicitud \"{$request['titulo']}\".",
            'rows' => [
                'Solicitud' => $request['codigo'] . ' · ' . $request['titulo'],
                'Solicitante' => trim((string) $request['solicitante_nombre'] . ' · ' . $request['programa_origen']),
            ],
            'cta' => [mail_request_link((int) $request['id']) . '#tareas', 'Ver la tarea'],
            'next' => 'Cuando la termines, márcala como hecha en la lista de tareas de la solicitud.',
            'reason' => 'Recibes este aviso porque te asignaron una tarea en ' . ($request['programa_destino'] ?? 'tu programa') . '.',
        ]),
    ];
}

/** [asunto, html] al administrador: un jefe pide el alta de una persona. */
function mail_alta_solicitada(array $alta, string $adminName, string $jefeName): array
{
    return [
        "Alta de personal pendiente: {$alta['nombre']} ({$alta['programa']})",
        mail_render([
            'eyebrow' => 'Alta de personal',
            'tone' => 'blue',
            'title' => 'Crear la cuenta de ' . $alta['nombre'],
            'preheader' => "{$jefeName} pide la cuenta de {$alta['nombre']} para {$alta['programa']}.",
            'name' => $adminName,
            'intro' => "{$jefeName} necesita sumar a esta persona a su equipo, pero todavía no tiene cuenta en la plataforma.",
            'rows' => [
                'Nombre' => $alta['nombre'],
                'Correo' => $alta['correo'],
                'Cargo' => $alta['cargo'] ?? '',
                'Programa' => $alta['programa'] ?? '',
            ],
            'note_label' => 'Nota del jefe',
            'note' => (string) ($alta['nota'] ?? ''),
            'cta' => [mail_view_link('usuarios'), 'Ver altas pendientes'],
            'next' => 'Pulsa "Crear cuenta" en Usuarios: el formulario abre con el nombre y el correo. Al crearla, la persona queda sola en el programa como colaborador y el jefe recibe un aviso.',
            'reason' => 'Recibes este aviso porque administras los usuarios de Solicitudes internas.',
        ]),
    ];
}

/** [asunto, html] al jefe: su alta quedo lista o fue descartada. */
function mail_alta_resuelta(array $alta, string $jefeName, string $estado, string $actorName = '', string $motivo = ''): array
{
    $lista = $estado === 'completada';

    return [
        ($lista ? 'Alta lista: ' : 'Alta descartada: ') . $alta['nombre'],
        mail_render([
            'eyebrow' => 'Alta de personal',
            'tone' => $lista ? 'green' : 'red',
            'title' => $lista ? $alta['nombre'] . ' ya está en tu equipo' : 'No se creó la cuenta de ' . $alta['nombre'],
            'name' => $jefeName,
            'intro' => $lista
                ? 'Se creó su cuenta y quedó en tu programa como colaborador.'
                : ($actorName !== '' ? "{$actorName} descartó el alta que pediste." : 'Se descartó el alta que pediste.'),
            'rows' => ['Nombre' => $alta['nombre'], 'Correo' => $alta['correo']],
            'note_label' => 'Motivo',
            'note' => $lista ? '' : $motivo,
            'cta' => [mail_view_link('equipo'), 'Ver mi equipo'],
            'next' => $lista
                ? 'Ya puedes delegarle solicitudes y asignarle tareas.'
                : 'Si fue un error en los datos, vuelve a pedir el alta desde Mi equipo con la información correcta.',
            'reason' => 'Recibes este aviso porque pediste esta alta desde Mi equipo.',
        ]),
    ];
}

/** Destinatarios de una solicitud nueva segun la configuracion: [correo_minusculas => nombre]. */
function new_request_recipients(PDO $pdo, PDO $menuPdo, array $actor, array $request): array
{
    $settings = mail_settings($pdo);
    $users = array_filter(
        fetch_module_users($menuPdo, $pdo, $actor),
        static fn(array $u): bool => (int) $u['id'] !== (int) $actor['id'] && filter_var((string) $u['correo'], FILTER_VALIDATE_EMAIL)
    );
    $chosen = [];

    if ($settings['nueva_destino'] === '1') {
        $chosen = array_filter($users, static fn(array $u): bool => !is_superadmin($u) && can_manage_request($u, $request));
        if (!$chosen) {
            $chosen = array_filter($users, 'is_superadmin');
        }
    }
    if ($settings['nueva_direccion'] === '1') {
        $chosen = array_merge($chosen, array_filter($users, static fn(array $u): bool => in_array(module_role($u), ['director', 'superadmin'], true)));
    }

    $recipients = [];
    foreach ($chosen as $u) {
        $recipients[strtolower((string) $u['correo'])] = (string) $u['nombre'];
    }
    foreach (parse_mail_list($settings['correos_copia']) as $email) {
        $recipients[strtolower($email)] ??= $email;
    }
    unset($recipients[strtolower((string) ($actor['correo'] ?? ''))]);

    return $recipients;
}

function notify_new_request(PDO $pdo, PDO $menuPdo, string $menuDbName, array $actor, int $requestId): void
{
    try {
        if (!mail_enabled($pdo) || !($request = mail_fetch_request($pdo, $menuDbName, $requestId))) {
            return;
        }
        foreach (new_request_recipients($pdo, $menuPdo, $actor, $request) as $email => $name) {
            [$subject, $html] = mail_new_request($request, $name);
            send_request_mail($pdo, 'nueva', (string) $request['codigo'], $email, $name, $subject, $html);
        }
    } catch (Throwable $exception) {
        error_log('Solicitudes internas: aviso de solicitud nueva fallido: ' . $exception->getMessage());
    }
}

function notify_request_progress(PDO $pdo, string $menuDbName, array $actor, int $requestId, string $status, string $observation): void
{
    try {
        if (!mail_enabled($pdo) || !in_array($status, explode(',', mail_settings($pdo)['avance_estados']), true)) {
            return;
        }
        $request = mail_fetch_request($pdo, $menuDbName, $requestId);
        if (!$request || (int) $request['solicitante_id'] === (int) $actor['id'] || !filter_var((string) $request['solicitante_correo'], FILTER_VALIDATE_EMAIL)) {
            return;
        }
        [$subject, $html] = mail_request_progress($request, (string) $actor['nombre'], $status, $observation);
        send_request_mail($pdo, 'avance', (string) $request['codigo'], (string) $request['solicitante_correo'], (string) $request['solicitante_nombre'], $subject, $html);
    } catch (Throwable $exception) {
        error_log('Solicitudes internas: aviso de avance fallido: ' . $exception->getMessage());
    }
}

/** Avisa a la persona que el jefe del programa le asigno una solicitud (responsable o apoyo). */
function notify_request_assignment(PDO $pdo, string $menuDbName, array $actor, int $requestId, array $assignee, string $rol, string $nota): void
{
    try {
        if (!mail_enabled($pdo) || !filter_var((string) ($assignee['correo'] ?? ''), FILTER_VALIDATE_EMAIL)) {
            return;
        }
        $request = mail_fetch_request($pdo, $menuDbName, $requestId);
        if (!$request) {
            return;
        }
        [$subject, $html] = mail_assignment($request, (string) $assignee['nombre'], (string) $actor['nombre'], $rol, $nota);
        send_request_mail($pdo, 'asignacion', (string) $request['codigo'], (string) $assignee['correo'], (string) $assignee['nombre'], $subject, $html);
    } catch (Throwable $exception) {
        error_log('Solicitudes internas: aviso de asignacion fallido: ' . $exception->getMessage());
    }
}

/** Avisa a la persona que le asignaron una tarea de seguimiento en una solicitud. */
function notify_task_assignment(PDO $pdo, string $menuDbName, array $actor, int $requestId, array $assignee, string $titulo, ?string $fechaLimite): void
{
    try {
        if (!mail_enabled($pdo) || !filter_var((string) ($assignee['correo'] ?? ''), FILTER_VALIDATE_EMAIL)) {
            return;
        }
        $request = mail_fetch_request($pdo, $menuDbName, $requestId);
        if (!$request) {
            return;
        }
        [$subject, $html] = mail_task($request, (string) $assignee['nombre'], (string) $actor['nombre'], $titulo, $fechaLimite);
        send_request_mail($pdo, 'tarea', (string) $request['codigo'], (string) $assignee['correo'], (string) $assignee['nombre'], $subject, $html);
    } catch (Throwable $exception) {
        error_log('Solicitudes internas: aviso de tarea fallido: ' . $exception->getMessage());
    }
}

/*
 * Avisos del Buzon de ideas a quien envio la idea
 * -----------------------------------------------
 * Quien envia una idea no tiene cuenta en la plataforma: solo se le avisa si dejo
 * su correo y no la envio como anonima. Eventos: recibida (desde buzon.php),
 * en_analisis, aprobada, rechazada y archivada. El motivo escrito al decidir se
 * incluye en el correo. Respeta el interruptor general de la vista "Correos".
 */
const IDEA_AVISOS = [
    'recibida' => [
        'Recibimos tu idea #%d',
        'Gracias por compartir tu idea. Ya llegó al equipo responsable del Buzón de ideas; te avisaremos por este medio cada vez que avance.',
    ],
    'en_analisis' => [
        'Tu idea #%d está en análisis',
        'Tu idea está siendo analizada: se revisan los recursos que necesita, su costo, los requisitos que debe cumplir y sus riesgos y oportunidades.',
    ],
    'aprobada' => [
        'Tu idea #%d fue aprobada',
        '¡Buenas noticias! Tu idea fue aprobada para su implementación. Gracias por contribuir a mejorar CENGICAÑA.',
    ],
    'rechazada' => [
        'Resultado de tu idea #%d',
        'Tu idea fue analizada con cuidado y, en esta ocasión, no será implementada. Te compartimos el motivo y te animamos a seguir enviando propuestas.',
    ],
    'archivada' => [
        'Tu idea #%d fue archivada',
        'Tu idea quedó archivada por el momento. Gracias por tomarte el tiempo de compartirla.',
    ],
];

/** [asunto, html] del aviso a quien envio una idea al buzon. */
function mail_idea(array $idea, string $evento, string $motivo = ''): array
{
    [$asunto, $intro] = IDEA_AVISOS[$evento] ?? IDEA_AVISOS['recibida'];
    $ideaId = (int) ($idea['id'] ?? 0);
    $name = trim((string) ($idea['nombre'] ?? '')) ?: 'colaborador(a)';
    // El acuse de recibo no repite texto libre de quien envia (el buzon es publico).
    $filas = ['Idea' => '#' . $ideaId];
    $propuesta = '';
    $etiquetaTexto = 'Tu propuesta';
    if ($evento !== 'recibida') {
        $propuesta = (string) ($idea['propuesta'] ?? '');
        if (trim($propuesta) === '') {
            $propuesta = (string) ($idea['situacion'] ?? '');
            $etiquetaTexto = 'Lo que reportaste';
        }
        if (mb_strlen($propuesta, 'UTF-8') > 300) {
            $propuesta = mb_substr($propuesta, 0, 300, 'UTF-8') . '…';
        }
        $filas['Área'] = ($idea['area'] ?? '') . (!empty($idea['area_otra']) ? ': ' . $idea['area_otra'] : '');
    }
    $pasos = ['Recibida', 'En análisis', 'Resultado'];
    $paso = match ($evento) { 'recibida' => 0, 'en_analisis' => 1, default => 2 };
    $tono = match ($evento) { 'aprobada' => 'green', 'rechazada' => 'red', 'archivada' => 'gray', 'en_analisis' => 'amber', default => 'blue' };
    $etiquetaEstado = (defined('BUZON_ESTADOS') ? (BUZON_ESTADOS[$evento] ?? null) : null) ?? ($evento === 'recibida' ? 'Recibida' : $evento);
    $subject = sprintf($asunto, $ideaId);

    return [$subject, mail_render([
        'brand' => 'Buzón de ideas',
        'eyebrow' => 'Idea #' . $ideaId . ' · ' . $etiquetaEstado,
        'tone' => $tono,
        'title' => $subject,
        'preheader' => $intro,
        'name' => $name,
        'intro' => $intro,
        'steps' => $pasos,
        'step' => $paso,
        'step_tone' => $tono,
        'note' => $motivo,
        'note_label' => 'Comentario del equipo',
        'rows' => $filas,
        'quote' => $propuesta,
        'quote_label' => $propuesta !== '' ? $etiquetaTexto : '',
        'next' => match ($evento) {
            'recibida' => 'El equipo la revisará; recibirás un correo cuando pase a análisis y cuando tenga un resultado.',
            'en_analisis' => 'Al terminar el análisis te avisaremos si se aprueba para implementarse.',
            default => '¿Tienes otra idea? El buzón siempre está abierto.',
        },
        'reason' => 'Recibes este aviso porque enviaste una idea al Buzón de ideas con este correo.',
    ])];
}

/**
 * Avisa a quien envio la idea. Devuelve el texto para el historial de la idea
 * ('' si no aplica: idea anonima o sin correo).
 */
function notify_idea_submitter(PDO $pdo, array $idea, string $evento, string $motivo = ''): string
{
    $to = idea_correo_remitente($idea);
    if ($to === '' || !isset(IDEA_AVISOS[$evento])) {
        return '';
    }
    if (!mail_enabled($pdo)) {
        return 'No se envio aviso a ' . $to . ': los correos estan apagados (vista Correos).';
    }

    try {
        $ideaId = (int) $idea['id'];
        $name = trim((string) ($idea['nombre'] ?? '')) ?: 'colaborador(a)';
        [$subject, $html] = mail_idea($idea, $evento, $motivo);

        $error = send_request_mail($pdo, 'idea', 'IDEA-' . $ideaId, $to, $name, $subject, $html);

        return $error === '' ? 'Se aviso por correo a ' . $to . '.' : 'No se pudo avisar por correo a ' . $to . ': ' . $error;
    } catch (Throwable $exception) {
        error_log('Buzon de ideas: aviso fallido: ' . $exception->getMessage());

        return 'No se pudo avisar por correo a ' . $to . '.';
    }
}

/** Administradores de usuarios del modulo con correo valido: [correo => nombre]. */
function alta_admin_recipients(PDO $pdo, PDO $menuPdo, array $actor): array
{
    $recipients = [];
    foreach (fetch_module_users($menuPdo, $pdo, $actor) as $u) {
        if ((int) $u['id'] === (int) $actor['id'] || !filter_var((string) $u['correo'], FILTER_VALIDATE_EMAIL)) {
            continue;
        }
        if (is_superadmin($u) || can_manage_users($u)) {
            $recipients[strtolower((string) $u['correo'])] = (string) $u['nombre'];
        }
    }

    return $recipients;
}

/** Avisa a los administradores que un jefe pidio el alta de una persona para su programa. */
function notify_alta_solicitada(PDO $pdo, PDO $menuPdo, array $actor, array $alta): void
{
    try {
        if (!mail_enabled($pdo)) {
            return;
        }
        foreach (alta_admin_recipients($pdo, $menuPdo, $actor) as $email => $name) {
            [$subject, $html] = mail_alta_solicitada($alta, $name, (string) $actor['nombre']);
            send_request_mail($pdo, 'alta', '', $email, $name, $subject, $html);
        }
    } catch (Throwable $exception) {
        error_log('Solicitudes internas: aviso de alta fallido: ' . $exception->getMessage());
    }
}

/** Avisa al jefe que su alta se completo (cuenta creada) o se descarto. */
function notify_alta_resuelta(PDO $pdo, PDO $menuPdo, array $alta, string $estado, string $actorName = '', string $motivo = ''): void
{
    try {
        if (!mail_enabled($pdo)) {
            return;
        }
        $stmt = $menuPdo->prepare('SELECT nombre, correo FROM usuarios WHERE id = ?');
        $stmt->execute([(int) $alta['solicitado_por']]);
        $jefe = $stmt->fetch();
        if (!$jefe || !filter_var((string) $jefe['correo'], FILTER_VALIDATE_EMAIL)) {
            return;
        }
        [$subject, $html] = mail_alta_resuelta($alta, (string) $jefe['nombre'], $estado, $actorName, $motivo);
        send_request_mail($pdo, 'alta', '', (string) $jefe['correo'], (string) $jefe['nombre'], $subject, $html);
    } catch (Throwable $exception) {
        error_log('Solicitudes internas: aviso de alta resuelta fallido: ' . $exception->getMessage());
    }
}

/** Tipos del registro de correos: [etiqueta, icono]. */
const MAIL_LOG_TIPOS = [
    'nueva' => ['Solicitud nueva', 'ti-inbox'],
    'avance' => ['Avance', 'ti-progress-check'],
    'asignacion' => ['Asignación', 'ti-user-check'],
    'tarea' => ['Tarea', 'ti-checklist'],
    'alta' => ['Alta de personal', 'ti-user-plus'],
    'idea' => ['Buzón de ideas', 'ti-bulb'],
    'prueba' => ['Prueba', 'ti-flask'],
];

/**
 * Todas las plantillas con datos de ejemplo, para la vista previa y el envio de prueba:
 * [clave => [etiqueta, quien la recibe, cuando se envia, icono, [asunto, html]]].
 */
function mail_template_catalog(array $user): array
{
    $sample = mail_sample_request();
    $actor = (string) ($user['nombre'] ?? 'Jefe del programa');
    $alta = ['nombre' => 'Ana López', 'correo' => 'ana.lopez@cengicana.org', 'cargo' => 'Técnica de campo', 'programa' => 'Programa destino', 'nota' => 'Se incorpora el lunes al equipo de muestreo.'];
    $idea = ['id' => 42, 'nombre' => 'Persona que envió la idea', 'area' => 'Procesos', 'area_otra' => '', 'propuesta' => 'Digitalizar las boletas de campo para evitar transcribirlas dos veces.'];

    return [
        'nueva' => ['Solicitud nueva', 'Jefes del programa destino (+ copias)', 'Al registrar una solicitud', 'ti-inbox', mail_new_request($sample, 'Jefe del programa destino')],
        'avance' => ['Avance', 'Solicitante', 'Al cambiar el estado (según la configuración)', 'ti-progress-check', mail_request_progress($sample, $actor, 'proceso', 'Ya pedimos la cotización al proveedor; esperamos respuesta el jueves.')],
        'cierre' => ['Completada', 'Solicitante', 'Al completar la solicitud', 'ti-circle-check', mail_request_progress($sample, $actor, 'completado', 'Los reactivos ya están en bodega; puedes pasar a recogerlos.')],
        'asignacion' => ['Asignación', 'Persona del equipo asignada', 'Al delegar como responsable o apoyo', 'ti-user-check', mail_assignment($sample, 'Persona del equipo', $actor, 'responsable', 'Prioriza esta; el proveedor cierra pedidos el viernes.')],
        'tarea' => ['Tarea', 'Persona a quien se asigna', 'Al crear una tarea con responsable', 'ti-checklist', mail_task($sample, 'Persona del equipo', $actor, 'Pedir tres cotizaciones', date('Y-m-d', strtotime('+2 days')))],
        'alta' => ['Alta de personal', 'Administradores de usuarios', 'Cuando un jefe pide una cuenta', 'ti-user-plus', mail_alta_solicitada($alta, 'Administrador', 'Jefe del programa')],
        'alta_lista' => ['Alta lista', 'Jefe que la pidió', 'Al crearse la cuenta', 'ti-user-check', mail_alta_resuelta($alta, 'Jefe del programa', 'completada')],
        'idea' => ['Buzón de ideas', 'Quien envió la idea (si dejó correo)', 'Al recibir y al cambiar de estado', 'ti-bulb', mail_idea($idea, 'aprobada')],
    ];
}

/** Resumen del registro de correos de los ultimos 30 dias. */
function mail_log_stats(PDO $pdo): array
{
    $row = $pdo->query(
        "SELECT SUM(estado = 'enviado') AS enviados, SUM(estado = 'fallido') AS fallidos, MAX(CASE WHEN estado = 'enviado' THEN creado_en END) AS ultimo
         FROM correo_registro WHERE creado_en >= DATE_SUB(NOW(), INTERVAL 30 DAY)"
    )->fetch() ?: [];

    return [
        'enviados' => (int) ($row['enviados'] ?? 0),
        'fallidos' => (int) ($row['fallidos'] ?? 0),
        'ultimo' => $row['ultimo'] ?? null,
    ];
}
