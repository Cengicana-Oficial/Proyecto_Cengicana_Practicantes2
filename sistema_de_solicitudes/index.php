<?php
declare(strict_types=1);

session_start();

require __DIR__ . '/config/database.php';
require __DIR__ . '/includes/functions.php';
require __DIR__ . '/includes/mailer.php';

if (isset($_GET['logout'])) {
    session_destroy();
    header('Location: ../login/login.php');
    exit;
}

$user = current_user($menuPdo, $pdo);
if (!$user) {
    header('Location: ../login/login.php');
    exit;
}

if (!user_has_module_access($user, $menuPdo)) {
    header('Location: ../login/Menu.php');
    exit;
}

define('SOLICITUD_ASIGNACIONES', asignaciones_disponibles($pdo));
define('SOLICITUD_TAREAS', tareas_disponibles($pdo));

$view = $_GET['view'] ?? 'panel';
$message = $_GET['message'] ?? '';
$error = '';
$moduleIds = module_ids($menuPdo);

$programs = $pdo->query('SELECT * FROM programas WHERE activo = 1 ORDER BY nombre')->fetchAll();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    try {
        // Si el envio supera post_max_size, PHP descarta todo el formulario ($_POST vacio).
        if (!$_POST && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > ini_bytes('post_max_size')) {
            throw new RuntimeException('Los archivos superan el limite de ' . round(ini_bytes('post_max_size') / 1048576) . ' MB por envio. Adjunta menos archivos o envialos en varios seguimientos.');
        }
        if (!csrf_valido()) {
            throw new RuntimeException('El formulario expiró o no es válido. Recarga la página e intenta de nuevo.');
        }

        if ($action === 'crear_programa') {
            if (!can_manage_programs($user)) {
                throw new RuntimeException('No tienes permiso para crear programas.');
            }

            $name = trim($_POST['nombre'] ?? '');
            if ($name === '') {
                throw new RuntimeException('Escribe el nombre del programa.');
            }

            $stmt = $pdo->prepare('INSERT INTO programas (nombre) VALUES (?)');
            $stmt->execute([$name]);

            header('Location: index.php?view=programas&message=' . urlencode('Programa creado correctamente.'));
            exit;
        }

        if ($action === 'actualizar_programa') {
            if (!can_manage_programs($user)) {
                throw new RuntimeException('No tienes permiso para modificar programas.');
            }

            $programId = (int) ($_POST['programa_id'] ?? 0);
            $name = trim($_POST['nombre'] ?? '');

            if ($programId <= 0 || $name === '') {
                throw new RuntimeException('Completa los datos del programa.');
            }

            $stmt = $pdo->prepare('UPDATE programas SET nombre = ? WHERE id = ?');
            $stmt->execute([$name, $programId]);

            header('Location: index.php?view=programas&message=' . urlencode('Programa actualizado correctamente.'));
            exit;
        }

        if ($action === 'eliminar_programa') {
            if (!can_manage_programs($user)) {
                throw new RuntimeException('No tienes permiso para eliminar programas.');
            }

            $programId = (int) ($_POST['programa_id'] ?? 0);
            if ($programId <= 0) {
                throw new RuntimeException('Programa no valido.');
            }

            $usageStmt = $pdo->prepare(
                'SELECT
                    (SELECT COUNT(*) FROM usuario_programa WHERE programa_id = ?) +
                    (SELECT COUNT(*) FROM solicitudes WHERE programa_origen_id = ? OR programa_destino_id = ?)'
            );
            $usageStmt->execute([$programId, $programId, $programId]);
            if ((int) $usageStmt->fetchColumn() > 0) {
                throw new RuntimeException('No se puede eliminar el programa porque ya tiene usuarios o solicitudes relacionadas.');
            }

            $stmt = $pdo->prepare('DELETE FROM programas WHERE id = ?');
            $stmt->execute([$programId]);

            header('Location: index.php?view=programas&message=' . urlencode('Programa eliminado correctamente.'));
            exit;
        }

        if ($action === 'eliminar_solicitud' || $action === 'eliminar_idea') {
            if (!can_delete_records($user)) {
                throw new RuntimeException('Solo un administrador puede eliminar registros.');
            }
            $recordId = (int) ($_POST['id'] ?? 0);
            if ($action === 'eliminar_solicitud') {
                $codigoEliminado = eliminar_solicitud($pdo, $recordId);
                $vuelta = in_array($_POST['volver'] ?? '', ['mis', 'recibidas', 'asignadas', 'panel'], true) ? $_POST['volver'] : 'recibidas';
                header('Location: index.php?view=' . $vuelta . '&message=' . urlencode("Solicitud {$codigoEliminado} eliminada con su historial y adjuntos."));
            } else {
                eliminar_idea($pdo, $recordId);
                header('Location: index.php?view=buzon&message=' . urlencode("Idea #{$recordId} eliminada con su análisis e historial."));
            }
            exit;
        }

        if ($action === 'guardar_config_correo') {
            if (!can_manage_mail_settings($user)) {
                throw new RuntimeException('No tienes permiso para modificar la configuracion de correos.');
            }

            $invalidEmails = [];
            $copyEmails = parse_mail_list((string) ($_POST['correos_copia'] ?? ''), $invalidEmails);
            if ($invalidEmails) {
                throw new RuntimeException('Revisa estos correos en copia: ' . implode(', ', $invalidEmails));
            }

            save_mail_settings($pdo, [
                'activo' => isset($_POST['activo']) ? '1' : '0',
                'nueva_destino' => isset($_POST['nueva_destino']) ? '1' : '0',
                'nueva_direccion' => isset($_POST['nueva_direccion']) ? '1' : '0',
                'correos_copia' => implode(', ', $copyEmails),
                'avance_estados' => implode(',', array_intersect(MAIL_STATUSES, (array) ($_POST['avance_estados'] ?? []))),
            ]);

            header('Location: index.php?view=correos&message=' . urlencode('Configuracion de correos guardada.'));
            exit;
        }

        if ($action === 'probar_correo') {
            if (!can_manage_mail_settings($user)) {
                throw new RuntimeException('No tienes permiso para enviar correos de prueba.');
            }

            $testEmail = trim((string) ($_POST['correo_prueba'] ?? ''));
            if (!filter_var($testEmail, FILTER_VALIDATE_EMAIL)) {
                throw new RuntimeException('Escribe un correo valido para la prueba.');
            }

            $catalog = mail_template_catalog($user);
            $templateKey = (string) ($_POST['plantilla'] ?? 'nueva');
            [, , , , [$subject, $html]] = $catalog[$templateKey] ?? $catalog['nueva'];
            $mailError = send_request_mail($pdo, 'prueba', '', $testEmail, (string) $user['nombre'], '[Prueba] ' . $subject, $html);
            if ($mailError !== '') {
                throw new RuntimeException('No se pudo enviar el correo de prueba: ' . $mailError);
            }

            header('Location: index.php?view=correos&plantilla=' . urlencode($templateKey) . '&message=' . urlencode("Correo de prueba enviado a {$testEmail}. Revisa tu bandeja (y la carpeta de spam)."));
            exit;
        }

        if ($action === 'marcar_notificaciones') {
            mark_notifications_read($pdo, $user);

            // Volver a la misma vista; solo se aceptan rutas internas de este modulo.
            $return = (string) ($_POST['return'] ?? '');
            if (!preg_match('/^index\.php(\?[A-Za-z0-9_=&%.\-]*)?$/', $return)) {
                $return = 'index.php';
            }
            header('Location: ' . $return);
            exit;
        }

        if ($action === 'actualizar_programa_usuario') {
            if (!can_manage_users($user)) {
                throw new RuntimeException('No tienes permiso para modificar el programa de un usuario.');
            }

            $userId = (int) ($_POST['usuario_id'] ?? 0);
            $programId = (int) ($_POST['programa_id'] ?? 0);

            if ($userId <= 0) {
                throw new RuntimeException('Usuario no valido.');
            }

            if ($moduleIds) {
                $moduleCheckStmt = $menuPdo->prepare(
                    'SELECT COUNT(*) FROM usuario_modulo WHERE usuario_id = ? AND modulo_id IN (' . implode(',', array_fill(0, count($moduleIds), '?')) . ')'
                );
                $moduleCheckStmt->execute(array_merge([$userId], $moduleIds));
                if ((int) $moduleCheckStmt->fetchColumn() === 0) {
                    throw new RuntimeException('El usuario no pertenece a este modulo.');
                }
            }

            apply_posted_platform_role($menuPdo, $userId, $programId, find_program_id_by_name($programs, DIRECTOR_PROGRAM_NAME));
            save_user_program($pdo, $userId, $programId);

            header('Location: index.php?view=usuarios&message=' . urlencode('Programa y rol actualizados correctamente.'));
            exit;
        }

        if ($action === 'agregar_usuario_modulo') {
            if (!can_manage_users($user)) {
                throw new RuntimeException('No tienes permiso para agregar usuarios a este modulo.');
            }

            if (!$moduleIds) {
                throw new RuntimeException('El modulo Solicitudes Internas no esta registrado en la base principal.');
            }

            $userId = (int) ($_POST['usuario_id'] ?? 0);
            $programId = (int) ($_POST['programa_id'] ?? 0);

            if ($userId <= 0) {
                throw new RuntimeException('Selecciona un usuario de la lista de coincidencias antes de agregarlo.');
            }

            $existsStmt = $menuPdo->prepare('SELECT id FROM usuarios WHERE id = ?');
            $existsStmt->execute([$userId]);
            if (!$existsStmt->fetchColumn()) {
                throw new RuntimeException('El usuario seleccionado no existe.');
            }

            apply_posted_platform_role($menuPdo, $userId, $programId, find_program_id_by_name($programs, DIRECTOR_PROGRAM_NAME));

            $insertModule = $menuPdo->prepare('INSERT IGNORE INTO usuario_modulo (usuario_id, modulo_id) VALUES (?, ?)');
            foreach ($moduleIds as $moduleIdToAssign) {
                $insertModule->execute([$userId, $moduleIdToAssign]);
            }

            if ($programId > 0) {
                save_user_program($pdo, $userId, $programId);
            }

            header('Location: index.php?view=usuarios&message=' . urlencode('Usuario agregado al modulo correctamente.'));
            exit;
        }

        if ($action === 'crear_solicitud') {
            if (!can_create_requests($user)) {
                throw new RuntimeException('Tu usuario necesita un programa asignado para crear solicitudes.');
            }

            $type = $_POST['tipo'] ?? '';
            $title = trim($_POST['titulo'] ?? '');
            $description = trim($_POST['descripcion'] ?? '');
            $priority = $_POST['prioridad'] ?? 'media';
            $programOriginId = is_superadmin($user)
                ? (int) ($_POST['programa_origen_id'] ?? 0)
                : (int) ($user['programa_id'] ?? 0);
            $programDestinationId = $type === 'apoyo'
                ? (int) ($_POST['programa_destino_id'] ?? 0)
                : 0;

            $administrationId = find_program_id_by_name($programs, 'Administracion');

            if (!in_array($type, ['compra', 'ti', 'apoyo'], true) || $title === '' || $description === '') {
                throw new RuntimeException('Completa los campos obligatorios antes de guardar la solicitud.');
            }

            if ($type === 'apoyo') {
                if ($programOriginId <= 0 || $programDestinationId <= 0) {
                    throw new RuntimeException('Selecciona el programa origen y el programa destino.');
                }
                if ($programOriginId === $programDestinationId) {
                    throw new RuntimeException('El programa destino debe ser distinto al programa origen.');
                }
            } else {
                if ($administrationId === null) {
                    throw new RuntimeException('No se encontro el programa Administracion.');
                }

                $programDestinationId = $administrationId;
                if ($programOriginId <= 0) {
                    $programOriginId = $administrationId;
                }
            }

            // Se validan los adjuntos antes de registrar la solicitud.
            $adjuntosValidos = validar_adjuntos($_FILES['adjuntos'] ?? null);

            $code = next_codigo($pdo);
            $stmt = $pdo->prepare(
                'INSERT INTO solicitudes
                (codigo, solicitante_id, programa_origen_id, programa_destino_id, tipo, prioridad, titulo, descripcion, fecha_requerida, proveedor_sugerido, monto_estimado)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([
                $code,
                (int) $user['id'],
                $programOriginId,
                $programDestinationId > 0 ? $programDestinationId : null,
                $type,
                $priority,
                $title,
                $description,
                $_POST['fecha_requerida'] ?: null,
                trim($_POST['proveedor_sugerido'] ?? '') ?: null,
                $_POST['monto_estimado'] !== '' ? (float) $_POST['monto_estimado'] : null,
            ]);

            $requestId = (int) $pdo->lastInsertId();
            $pdo->prepare(
                'INSERT INTO seguimientos (solicitud_id, usuario_id, estado, observacion) VALUES (?, ?, ?, ?)'
            )->execute([$requestId, (int) $user['id'], 'recibido', 'Solicitud registrada en el sistema.']);

            guardar_adjuntos($pdo, $requestId, $code, $adjuntosValidos);

            notify_new_request($pdo, $menuPdo, $menuDbName, $user, $requestId);

            header('Location: index.php?view=mis&message=' . urlencode("Solicitud {$code} creada correctamente."));
            exit;
        }

        if ($action === 'actualizar_estado') {
            $requestId = (int) ($_POST['solicitud_id'] ?? 0);
            $status = $_POST['estado'] ?? '';

            $stmt = $pdo->prepare('SELECT s.*, ' . asignacion_columns_sql((int) $user['id'], $menuDbName) . ' FROM solicitudes s WHERE s.id = ?');
            $stmt->execute([$requestId]);
            $request = $stmt->fetch();

            // El personal de apoyo solo aporta comentarios y documentos: no cambia estado ni fecha.
            $soloAporte = $request && !can_manage_request($user, $request) && can_support_request($user, $request);
            if ($soloAporte) {
                $status = (string) $request['estado'];
                unset($_POST['fecha_entrega']);
            }

            if (!$request || !(can_manage_request($user, $request) || $soloAporte) || !in_array($status, ['recibido', 'proceso', 'completado', 'rechazado'], true)) {
                throw new RuntimeException('No puedes actualizar esta solicitud.');
            }

            if ($request['estado'] === 'completado') {
                throw new RuntimeException('Las solicitudes completadas ya no se pueden modificar.');
            }

            $adjuntosValidos = validar_adjuntos($_FILES['seguimiento_adjuntos'] ?? null);

            $observation = trim(str_replace("\r\n", "\n", (string) ($_POST['observacion'] ?? '')));
            if (mb_strlen($observation, 'UTF-8') > 4000) {
                throw new RuntimeException('La observacion admite hasta 4000 caracteres.');
            }
            if ($status === 'rechazado' && $observation === '') {
                throw new RuntimeException('Explica el motivo del rechazo; el solicitante lo vera en el seguimiento.');
            }

            // Reprogramar la fecha de entrega (p. ej. depende de un proveedor externo):
            // el motivo es obligatorio y el cambio queda en el historial.
            $fechaActual = (string) ($request['fecha_requerida'] ?? '');
            $fechaNueva = trim((string) ($_POST['fecha_entrega'] ?? ''));
            $cambiaFecha = $fechaNueva !== '' && $fechaNueva !== $fechaActual;
            if ($cambiaFecha) {
                $fechaObj = DateTimeImmutable::createFromFormat('!Y-m-d', $fechaNueva);
                if (!$fechaObj || $fechaObj->format('Y-m-d') !== $fechaNueva) {
                    throw new RuntimeException('La nueva fecha de entrega no es valida.');
                }
                if ($fechaObj < new DateTimeImmutable('today')) {
                    throw new RuntimeException('La nueva fecha de entrega no puede ser anterior a hoy.');
                }
                if ($observation === '') {
                    throw new RuntimeException('Explica en la observacion por que cambia la fecha de entrega; el solicitante lo vera.');
                }
                $observation = 'Fecha de entrega reprogramada: '
                    . ($fechaActual !== '' ? 'del ' . date('d/m/Y', strtotime($fechaActual)) . ' al ' : 'se fija para el ')
                    . $fechaObj->format('d/m/Y') . ".\n" . $observation;
            }

            $cambiaEstado = $status !== $request['estado'];
            if (!$cambiaEstado && !$cambiaFecha && $observation === '' && !$adjuntosValidos) {
                throw new RuntimeException('No hay nada que registrar: cambia el estado o la fecha, escribe una observacion o adjunta un documento.');
            }

            // Estado, fecha, seguimiento y adjuntos se registran juntos o no se registra nada.
            $pdo->beginTransaction();
            $pdo->prepare('UPDATE solicitudes SET estado = ? WHERE id = ?')->execute([$status, $requestId]);
            if ($cambiaFecha) {
                $pdo->prepare('UPDATE solicitudes SET fecha_requerida = ? WHERE id = ?')->execute([$fechaNueva, $requestId]);
            }
            if (SOLICITUD_ASIGNACIONES) {
                $pdo->prepare(
                    'INSERT INTO seguimientos (solicitud_id, usuario_id, estado, observacion, tipo) VALUES (?, ?, ?, ?, ?)'
                )->execute([$requestId, (int) $user['id'], $status, $observation ?: null, $soloAporte ? 'aporte' : 'seguimiento']);
            } else {
                $pdo->prepare(
                    'INSERT INTO seguimientos (solicitud_id, usuario_id, estado, observacion) VALUES (?, ?, ?, ?)'
                )->execute([$requestId, (int) $user['id'], $status, $observation ?: null]);
            }
            guardar_adjuntos($pdo, $requestId, $request['codigo'] . '_seguimiento', $adjuntosValidos);
            $pdo->commit();

            if (!$soloAporte) {
                notify_request_progress($pdo, $menuDbName, $user, $requestId, $status, $observation);
            }

            header('Location: index.php?view=detalle&id=' . $requestId . '&message=' . urlencode(match (true) {
                $soloAporte => 'Aporte registrado: el responsable y el jefe del programa lo veran en el historial.',
                $cambiaEstado => 'Estado actualizado a ' . estado_label($status) . ($cambiaFecha ? ' y fecha de entrega reprogramada.' : '.'),
                $cambiaFecha => 'Fecha de entrega reprogramada.',
                default => 'Seguimiento registrado.',
            }));
            exit;
        }

        if (in_array($action, ['asignar_personal', 'quitar_asignacion'], true)) {
            $requestId = (int) ($_POST['solicitud_id'] ?? 0);
            $stmt = $pdo->prepare('SELECT * FROM solicitudes WHERE id = ?');
            $stmt->execute([$requestId]);
            $request = $stmt->fetch();

            if (!SOLICITUD_ASIGNACIONES) {
                throw new RuntimeException('La delegacion aun no esta disponible: falta actualizar la base de datos.');
            }
            if (!$request || !can_delegate_request($user, $request)) {
                throw new RuntimeException('Solo el jefe del programa destino puede asignar personal a esta solicitud.');
            }
            if (in_array($request['estado'], ['completado', 'rechazado'], true)) {
                throw new RuntimeException('La solicitud ya esta cerrada: no se puede cambiar el equipo.');
            }

            $targetId = (int) ($_POST['usuario_id'] ?? 0);
            $staff = array_column(program_staff($pdo, $menuDbName, (int) $request['programa_destino_id'], $moduleIds), null, 'id');
            $current = array_column(request_team($pdo, $menuDbName, $requestId), null, 'usuario_id');
            $registrar = static function (string $texto, ?string $estado = null) use ($pdo, $requestId, $user, $request): void {
                $pdo->prepare(
                    "INSERT INTO seguimientos (solicitud_id, usuario_id, estado, observacion, tipo) VALUES (?, ?, ?, ?, 'asignacion')"
                )->execute([$requestId, (int) $user['id'], $estado ?? $request['estado'], $texto]);
            };

            if ($action === 'quitar_asignacion') {
                if (!isset($current[$targetId])) {
                    throw new RuntimeException('Esa persona no esta asignada a la solicitud.');
                }
                $pdo->beginTransaction();
                $pdo->prepare('DELETE FROM solicitud_asignaciones WHERE solicitud_id = ? AND usuario_id = ?')->execute([$requestId, $targetId]);
                $registrar("{$user['nombre']} quito a {$current[$targetId]['nombre']} del seguimiento.");
                $pdo->commit();
                header('Location: index.php?view=detalle&id=' . $requestId . '&message=' . urlencode($current[$targetId]['nombre'] . ' ya no esta asignado(a).'));
                exit;
            }

            $rol = (string) ($_POST['rol'] ?? '');
            $nota = trim(str_replace("\r\n", "\n", (string) ($_POST['nota'] ?? '')));
            if (!isset(ASIGNACION_ROLES[$rol])) {
                throw new RuntimeException('Elige si la persona sera responsable o apoyo.');
            }
            if (!isset($staff[$targetId])) {
                throw new RuntimeException('Solo puedes asignar personal del programa que recibio la solicitud.');
            }
            if (mb_strlen($nota, 'UTF-8') > 500) {
                throw new RuntimeException('La indicacion admite hasta 500 caracteres.');
            }
            if (isset($current[$targetId]) && $current[$targetId]['rol'] === $rol && $nota === (string) $current[$targetId]['nota']) {
                throw new RuntimeException($staff[$targetId]['nombre'] . ' ya esta asignado(a) como ' . mb_strtolower(ASIGNACION_ROLES[$rol]) . '.');
            }

            $pdo->beginTransaction();
            // Un solo responsable: si ya habia otro, pasa a ser apoyo (sigue enterado de la solicitud).
            $anterior = null;
            if ($rol === 'responsable') {
                foreach ($current as $miembro) {
                    if ($miembro['rol'] === 'responsable' && (int) $miembro['usuario_id'] !== $targetId) {
                        $anterior = $miembro;
                        $pdo->prepare("UPDATE solicitud_asignaciones SET rol = 'apoyo' WHERE solicitud_id = ? AND usuario_id = ?")
                            ->execute([$requestId, (int) $miembro['usuario_id']]);
                    }
                }
            }
            $pdo->prepare(
                'INSERT INTO solicitud_asignaciones (solicitud_id, usuario_id, rol, nota, asignado_por) VALUES (?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE rol = VALUES(rol), nota = VALUES(nota), asignado_por = VALUES(asignado_por), asignado_en = CURRENT_TIMESTAMP'
            )->execute([$requestId, $targetId, $rol, $nota !== '' ? $nota : null, (int) $user['id']]);
            $texto = "{$user['nombre']} asigno a {$staff[$targetId]['nombre']} como " . mb_strtolower(ASIGNACION_ROLES[$rol])
                . ($rol === 'responsable' ? ' del seguimiento' : '') . '.'
                . ($anterior ? " {$anterior['nombre']} pasa a apoyo." : '')
                . ($nota !== '' ? "\nIndicacion: {$nota}" : '');
            // Asignar un responsable pone la solicitud en proceso si aun estaba recibida.
            $pasaAProceso = $rol === 'responsable' && $request['estado'] === 'recibido';
            if ($pasaAProceso) {
                $pdo->prepare("UPDATE solicitudes SET estado = 'proceso' WHERE id = ?")->execute([$requestId]);
                $texto .= "\nLa solicitud pasa a En proceso.";
            }
            $registrar($texto, $pasaAProceso ? 'proceso' : null);
            $pdo->commit();

            if ((int) $targetId !== (int) $user['id']) {
                notify_request_assignment($pdo, $menuDbName, $user, $requestId, $staff[$targetId], $rol, $nota);
            }

            header('Location: index.php?view=detalle&id=' . $requestId . '&message=' . urlencode(
                $staff[$targetId]['nombre'] . ' quedo asignado(a) como ' . mb_strtolower(ASIGNACION_ROLES[$rol]) . '.'
            ));
            exit;
        }

        // Mi equipo: el jefe suma a su programa personas sin programa, o las quita.
        if (in_array($action, ['agregar_miembro_equipo', 'quitar_miembro_equipo'], true)) {
            if (!can_manage_own_team($user)) {
                throw new RuntimeException('Solo el jefe de programa administra el personal de su programa.');
            }
            if (!$moduleIds) {
                throw new RuntimeException('El modulo Solicitudes Internas no esta registrado en la base principal.');
            }
            $ownProgramId = (int) $user['programa_id'];
            $targetId = (int) ($_POST['usuario_id'] ?? 0);
            $targetStmt = $menuPdo->prepare('SELECT id, nombre, COALESCE(es_superadmin, 0) AS es_superadmin FROM usuarios WHERE id = ?');
            $targetStmt->execute([$targetId]);
            $target = $targetStmt->fetch();
            if (!$target) {
                throw new RuntimeException('Selecciona una persona de la lista.');
            }
            $programStmt = $pdo->prepare('SELECT programa_id FROM usuario_programa WHERE usuario_id = ?');
            $programStmt->execute([$targetId]);
            $targetProgramId = (int) $programStmt->fetchColumn();

            if ($action === 'quitar_miembro_equipo') {
                if ($targetProgramId !== $ownProgramId) {
                    throw new RuntimeException('Esa persona no pertenece a tu programa.');
                }
                if ($targetId === (int) $user['id']) {
                    throw new RuntimeException('No puedes quitarte de tu propio programa.');
                }
                $targetRole = module_role(['es_superadmin' => $target['es_superadmin'], 'permissions' => array_filter(explode(',', (string) $menuPdo->query(
                    'SELECT GROUP_CONCAT(pe.nombre_permiso) FROM usuario_modulo um
                     INNER JOIN rol_permiso rp ON rp.rol_id = um.rol_id INNER JOIN permisos pe ON pe.id = rp.permiso_id
                     WHERE um.usuario_id = ' . $targetId . ' AND um.modulo_id IN (' . implode(',', array_map('intval', $moduleIds)) . ')'
                )->fetchColumn()))]);
                if (in_array($targetRole, ['jefe', 'director', 'superadmin'], true)) {
                    throw new RuntimeException('Otro jefe o director solo lo cambia el administrador desde Usuarios.');
                }
                $pdo->prepare('DELETE FROM usuario_programa WHERE usuario_id = ? AND programa_id = ?')->execute([$targetId, $ownProgramId]);
                header('Location: index.php?view=equipo&message=' . urlencode($target['nombre'] . ' ya no forma parte de tu programa. Conserva lo que ya tenia asignado.'));
                exit;
            }

            if ((int) $target['es_superadmin'] === 1) {
                throw new RuntimeException('Un superadmin no se agrega a un programa desde aqui.');
            }
            if ($targetProgramId === $ownProgramId) {
                throw new RuntimeException($target['nombre'] . ' ya forma parte de tu programa.');
            }
            if ($targetProgramId > 0) {
                throw new RuntimeException($target['nombre'] . ' pertenece a otro programa. Pide al administrador que lo cambie desde Usuarios.');
            }

            // Sin acceso al modulo: se le da con el rol de colaborador. Con acceso, conserva su rol.
            team_add_member($pdo, $menuPdo, $moduleIds, $targetId, $ownProgramId);

            header('Location: index.php?view=equipo&message=' . urlencode($target['nombre'] . ' ahora forma parte de ' . ($user['programa'] ?? 'tu programa') . ': ya puedes asignarle solicitudes y tareas.'));
            exit;
        }

        // Altas de personal: el jefe pide la cuenta; el administrador la crea o la descarta.
        if (in_array($action, ['solicitar_alta_personal', 'cancelar_alta_personal', 'descartar_alta_personal'], true)) {
            if (!altas_disponibles($pdo)) {
                throw new RuntimeException('Las altas de personal aun no estan disponibles: falta actualizar la base de datos.');
            }

            if ($action === 'solicitar_alta_personal') {
                if (!can_manage_own_team($user)) {
                    throw new RuntimeException('Solo el jefe de programa pide altas para su programa.');
                }
                $ownProgramId = (int) $user['programa_id'];
                $nombreAlta = trim((string) ($_POST['nombre'] ?? ''));
                $correoAlta = mb_strtolower(trim((string) ($_POST['correo'] ?? '')), 'UTF-8');
                $cargoAlta = trim((string) ($_POST['cargo'] ?? ''));
                $notaAlta = trim((string) ($_POST['nota'] ?? ''));
                if ($nombreAlta === '' || !filter_var($correoAlta, FILTER_VALIDATE_EMAIL)) {
                    throw new RuntimeException('Escribe el nombre completo y un correo valido de la persona.');
                }

                // Si ya tiene cuenta no hace falta esperar al administrador.
                $cuentaStmt = $menuPdo->prepare('SELECT id, nombre, COALESCE(es_superadmin, 0) AS es_superadmin FROM usuarios WHERE LOWER(correo) = ? LIMIT 1');
                $cuentaStmt->execute([$correoAlta]);
                if ($cuenta = $cuentaStmt->fetch()) {
                    $programaCuentaStmt = $pdo->prepare('SELECT p.id, p.nombre FROM usuario_programa up INNER JOIN programas p ON p.id = up.programa_id WHERE up.usuario_id = ?');
                    $programaCuentaStmt->execute([(int) $cuenta['id']]);
                    $programaCuenta = $programaCuentaStmt->fetch();
                    if ((int) $cuenta['es_superadmin'] === 1) {
                        throw new RuntimeException($cuenta['nombre'] . ' es superadmin: no se agrega a un programa desde aqui.');
                    }
                    if ($programaCuenta && (int) $programaCuenta['id'] === $ownProgramId) {
                        throw new RuntimeException($cuenta['nombre'] . ' ya forma parte de tu programa.');
                    }
                    if ($programaCuenta) {
                        throw new RuntimeException($cuenta['nombre'] . ' ya tiene cuenta y pertenece a ' . $programaCuenta['nombre'] . '. Pide al administrador que lo cambie desde Usuarios.');
                    }
                    team_add_member($pdo, $menuPdo, $moduleIds, (int) $cuenta['id'], $ownProgramId);
                    header('Location: index.php?view=equipo&message=' . urlencode($cuenta['nombre'] . ' ya tenia cuenta: quedo agregado a tu programa.'));
                    exit;
                }

                $dupStmt = $pdo->prepare("SELECT COUNT(*) FROM altas_personal WHERE LOWER(correo) = ? AND estado = 'pendiente'");
                $dupStmt->execute([$correoAlta]);
                if ((int) $dupStmt->fetchColumn() > 0) {
                    throw new RuntimeException('Ya hay un alta pendiente para ese correo. El administrador la esta atendiendo.');
                }

                $pdo->prepare(
                    'INSERT INTO altas_personal (programa_id, nombre, correo, cargo, nota, solicitado_por) VALUES (?, ?, ?, ?, ?, ?)'
                )->execute([
                    $ownProgramId,
                    mb_substr($nombreAlta, 0, 150, 'UTF-8'),
                    mb_substr($correoAlta, 0, 190, 'UTF-8'),
                    $cargoAlta !== '' ? mb_substr($cargoAlta, 0, 150, 'UTF-8') : null,
                    $notaAlta !== '' ? mb_substr($notaAlta, 0, 500, 'UTF-8') : null,
                    (int) $user['id'],
                ]);
                notify_alta_solicitada($pdo, $menuPdo, $user, [
                    'nombre' => $nombreAlta, 'correo' => $correoAlta, 'cargo' => $cargoAlta, 'nota' => $notaAlta,
                    'programa' => (string) ($user['programa'] ?? ''),
                ]);

                header('Location: index.php?view=equipo&message=' . urlencode("Alta de {$nombreAlta} enviada al administrador. Cuando cree la cuenta, quedara en tu programa automaticamente."));
                exit;
            }

            $altaId = (int) ($_POST['alta_id'] ?? 0);
            $altaStmt = $pdo->prepare("SELECT * FROM altas_personal WHERE id = ? AND estado = 'pendiente'");
            $altaStmt->execute([$altaId]);
            $alta = $altaStmt->fetch();
            if (!$alta) {
                throw new RuntimeException('Esa alta ya no esta pendiente.');
            }

            if ($action === 'cancelar_alta_personal') {
                if (!can_manage_own_team($user) || (int) $alta['programa_id'] !== (int) $user['programa_id']) {
                    throw new RuntimeException('Solo el jefe del programa puede cancelar esta alta.');
                }
                $pdo->prepare("UPDATE altas_personal SET estado = 'cancelada', resuelto_por = ?, resuelto_en = NOW() WHERE id = ?")
                    ->execute([(int) $user['id'], $altaId]);
                header('Location: index.php?view=equipo&message=' . urlencode('Alta cancelada.'));
                exit;
            }

            if (!can_manage_users($user)) {
                throw new RuntimeException('Solo el administrador de usuarios descarta altas.');
            }
            $motivoAlta = trim((string) ($_POST['motivo'] ?? ''));
            $pdo->prepare("UPDATE altas_personal SET estado = 'descartada', resuelto_por = ?, resuelto_en = NOW(), motivo = ? WHERE id = ?")
                ->execute([(int) $user['id'], $motivoAlta !== '' ? mb_substr($motivoAlta, 0, 500, 'UTF-8') : null, $altaId]);
            notify_alta_resuelta($pdo, $menuPdo, $alta, 'descartada', (string) $user['nombre'], $motivoAlta);
            header('Location: index.php?view=usuarios&message=' . urlencode('Alta de ' . $alta['nombre'] . ' descartada.'));
            exit;
        }

        // Tareas de seguimiento de una solicitud.
        if (in_array($action, ['crear_tarea', 'marcar_tarea', 'eliminar_tarea'], true)) {
            if (!SOLICITUD_TAREAS) {
                throw new RuntimeException('Las tareas aun no estan disponibles: falta actualizar la base de datos.');
            }
            $requestId = (int) ($_POST['solicitud_id'] ?? 0);
            $stmt = $pdo->prepare('SELECT s.*, ' . asignacion_columns_sql((int) $user['id'], $menuDbName) . ' FROM solicitudes s WHERE s.id = ?');
            $stmt->execute([$requestId]);
            $request = $stmt->fetch();
            if (!$request || !can_view_request($user, $request)) {
                throw new RuntimeException('No se encontro la solicitud.');
            }
            if (in_array($request['estado'], ['completado', 'rechazado'], true)) {
                throw new RuntimeException('La solicitud ya esta cerrada: sus tareas no se pueden cambiar.');
            }
            $volver = 'index.php?view=detalle&id=' . $requestId . '#tareas';
            $registrarTarea = static function (string $texto) use ($pdo, $requestId, $user, $request): void {
                $pdo->prepare(
                    "INSERT INTO seguimientos (solicitud_id, usuario_id, estado, observacion, tipo) VALUES (?, ?, ?, ?, 'tarea')"
                )->execute([$requestId, (int) $user['id'], $request['estado'], $texto]);
            };

            if ($action === 'crear_tarea') {
                if (!can_manage_request($user, $request)) {
                    throw new RuntimeException('Solo el jefe del programa o el responsable crean tareas.');
                }
                $titulo = trim((string) ($_POST['titulo'] ?? ''));
                if ($titulo === '' || mb_strlen($titulo, 'UTF-8') > 255) {
                    throw new RuntimeException('Describe la tarea (hasta 255 caracteres).');
                }
                $fechaLimite = trim((string) ($_POST['fecha_limite'] ?? ''));
                if ($fechaLimite !== '') {
                    $fechaObj = DateTimeImmutable::createFromFormat('!Y-m-d', $fechaLimite);
                    if (!$fechaObj || $fechaObj->format('Y-m-d') !== $fechaLimite) {
                        throw new RuntimeException('La fecha limite no es valida.');
                    }
                }
                $asignadoId = (int) ($_POST['usuario_id'] ?? 0);
                $asignado = null;
                $sumarApoyo = false;
                if ($asignadoId > 0) {
                    // Solo personal del programa que recibio la solicitud.
                    $staff = array_column(program_staff($pdo, $menuDbName, (int) $request['programa_destino_id'], $moduleIds), null, 'id');
                    if (!isset($staff[$asignadoId])) {
                        throw new RuntimeException('Solo puedes asignar tareas a personal del programa que recibio la solicitud.');
                    }
                    $asignado = $staff[$asignadoId];
                    $equipo = array_column(request_team($pdo, $menuDbName, $requestId), 'rol', 'usuario_id');
                    if (SOLICITUD_ASIGNACIONES && !isset($equipo[$asignadoId])) {
                        if (!can_delegate_request($user, $request)) {
                            throw new RuntimeException('Esa persona no esta en el equipo de la solicitud: pide al jefe del programa que la sume.');
                        }
                        $sumarApoyo = true;
                    }
                }

                $pdo->beginTransaction();
                $pdo->prepare(
                    'INSERT INTO solicitud_tareas (solicitud_id, titulo, usuario_id, fecha_limite, creado_por) VALUES (?, ?, ?, ?, ?)'
                )->execute([$requestId, $titulo, $asignado ? $asignadoId : null, $fechaLimite !== '' ? $fechaLimite : null, (int) $user['id']]);
                if ($sumarApoyo) {
                    // Para que vea la solicitud, entra al equipo como apoyo.
                    $pdo->prepare(
                        "INSERT INTO solicitud_asignaciones (solicitud_id, usuario_id, rol, asignado_por) VALUES (?, ?, 'apoyo', ?)"
                    )->execute([$requestId, $asignadoId, (int) $user['id']]);
                }
                $registrarTarea("{$user['nombre']} agrego la tarea \"{$titulo}\""
                    . ($asignado ? " para {$asignado['nombre']}" : '')
                    . ($fechaLimite !== '' ? ' (limite ' . date('d/m/Y', strtotime($fechaLimite)) . ')' : '') . '.'
                    . ($sumarApoyo ? " {$asignado['nombre']} se suma al equipo como apoyo." : ''));
                $pdo->commit();

                if ($asignado && $asignadoId !== (int) $user['id']) {
                    notify_task_assignment($pdo, $menuDbName, $user, $requestId, $asignado, $titulo, $fechaLimite !== '' ? $fechaLimite : null);
                }
                header('Location: index.php?view=detalle&id=' . $requestId . '&message=' . urlencode('Tarea agregada.') . '#tareas');
                exit;
            }

            $taskStmt = $pdo->prepare('SELECT * FROM solicitud_tareas WHERE id = ? AND solicitud_id = ?');
            $taskStmt->execute([(int) ($_POST['tarea_id'] ?? 0), $requestId]);
            $task = $taskStmt->fetch();
            if (!$task) {
                throw new RuntimeException('La tarea ya no existe.');
            }

            if ($action === 'eliminar_tarea') {
                if (!can_manage_request($user, $request)) {
                    throw new RuntimeException('Solo el jefe del programa o el responsable eliminan tareas.');
                }
                $pdo->beginTransaction();
                $pdo->prepare('DELETE FROM solicitud_tareas WHERE id = ?')->execute([(int) $task['id']]);
                $registrarTarea("{$user['nombre']} elimino la tarea \"{$task['titulo']}\".");
                $pdo->commit();
                header('Location: ' . $volver);
                exit;
            }

            if (!can_check_task($user, $request, $task)) {
                throw new RuntimeException('Solo la persona asignada o quien gestiona la solicitud marca esta tarea.');
            }
            $hecha = $task['completada_en'] === null;
            $pdo->beginTransaction();
            $pdo->prepare('UPDATE solicitud_tareas SET completada_en = ' . ($hecha ? 'NOW()' : 'NULL') . ', completada_por = ? WHERE id = ?')
                ->execute([$hecha ? (int) $user['id'] : null, (int) $task['id']]);
            $registrarTarea($hecha
                ? "{$user['nombre']} completo la tarea \"{$task['titulo']}\"."
                : "{$user['nombre']} reabrio la tarea \"{$task['titulo']}\".");
            $pdo->commit();
            header('Location: ' . $volver);
            exit;
        }

        if (in_array($action, ['iniciar_analisis_idea','guardar_revision_idea', 'guardar_ponderacion_idea', 'decidir_idea', 'notificar_idea'], true)) {
            $ideaId = (int) ($_POST['idea_id'] ?? 0);
            $ideaStmt = $pdo->prepare('SELECT * FROM ideas WHERE id = ?');
            $ideaStmt->execute([$ideaId]);
            $ideaRow = $ideaStmt->fetch();
            if (!$ideaRow || !can_view_ideas($user)) {
                throw new RuntimeException('No se encontro la idea o no tienes permiso para verla.');
            }
            $ideaUrl = 'index.php?view=idea&id=' . $ideaId;
            $userId = (int) $user['id'];
            $notificar = !empty($_POST['notificar']);

            // Cambia el estado, lo deja en el historial y (si se pidio) avisa a quien envio la idea.
            $cambiarEstado = static function (string $nuevoEstado, ?string $motivo, bool $avisar) use ($pdo, $ideaRow, $ideaId, $userId): string {
                $pdo->prepare('UPDATE ideas SET estado = ? WHERE id = ?')->execute([$nuevoEstado, $ideaId]);
                registrar_historial_idea($pdo, $ideaId, $userId,
                    'Cambio el estado a ' . BUZON_ESTADOS[$nuevoEstado] . '.' . ($motivo !== null ? "\nMotivo: " . $motivo : ''));
                if (!$avisar) {
                    return '';
                }
                $aviso = notify_idea_submitter($pdo, $ideaRow, $nuevoEstado, (string) $motivo);
                if ($aviso !== '') {
                    registrar_historial_idea($pdo, $ideaId, $userId, $aviso);
                }

                return $aviso;
            };

            if ($action === 'iniciar_analisis_idea') {
                if (!can_manage_ideas($user)) {
                    throw new RuntimeException('No tienes permiso para gestionar ideas.');
                }
                $aviso = $ideaRow['estado'] === 'nueva' ? $cambiarEstado('en_analisis', null, $notificar) : '';

                header('Location: ' . $ideaUrl . '&message=' . urlencode(trim('Analisis iniciado. ' . $aviso)) . '#paso-analisis');
                exit;
            }

            if ($action === 'notificar_idea') {
                if (!can_manage_ideas($user) && !can_approve_ideas($user)) {
                    throw new RuntimeException('No tienes permiso para notificar la decision.');
                }
                if (!in_array($ideaRow['estado'], ['aprobada', 'rechazada', 'archivada'], true)) {
                    throw new RuntimeException('Primero debe registrarse la decision de Direccion General.');
                }
                if (idea_correo_remitente($ideaRow) === '') {
                    throw new RuntimeException('La propuesta es anonima o no tiene un correo valido.');
                }
                $stmt = $pdo->prepare('SELECT decision_motivo FROM idea_revisiones WHERE idea_id = ?');
                $stmt->execute([$ideaId]);
                $aviso = notify_idea_submitter($pdo, $ideaRow, $ideaRow['estado'], (string) $stmt->fetchColumn());
                registrar_historial_idea($pdo, $ideaId, $userId, $aviso);
                header('Location: ' . $ideaUrl . '&message=' . urlencode($aviso) . '#paso-notificacion');
                exit;
            }
            if (in_array($action, ['guardar_revision_idea', 'guardar_ponderacion_idea'], true) && !can_edit_idea_review($user, idea_responsable_ids($pdo, $ideaId))) {
                throw new RuntimeException('Solo quien gestiona el buzon o un responsable asignado puede editar esta idea.');
            }

            if ($action === 'guardar_revision_idea') {
                $nuevos = [];
                foreach (array_keys(IDEA_REVISION_CAMPOS) as $campo) {
                    $nuevos[$campo] = idea_texto_post($campo);
                }
                $costos = idea_costos_post();
                $nuevos += [
                    'costo_items' => $costos['items'],
                    'costo_estimado' => $costos['total'],
                    'costo_detalle' => idea_texto_post('costo_detalle'),
                    'requiere_analisis' => !empty($_POST['requiere_analisis']) ? 1 : 0,
                    'analisis_detalle' => idea_texto_post('analisis_detalle'),
                ];
                if ($nuevos['requiere_analisis'] === 1 && $nuevos['analisis_detalle'] === null) {
                    throw new RuntimeException('Indica que analisis adicional falta, quien lo hace y para cuando.');
                }

                // Solo se escribe (y se deja en el historial) lo que realmente cambio.
                $anteriorStmt = $pdo->prepare('SELECT ' . implode(', ', array_keys($nuevos)) . ' FROM idea_revisiones WHERE idea_id = ?');
                $anteriorStmt->execute([$ideaId]);
                $anterior = $anteriorStmt->fetch() ?: [];
                $etiquetas = array_map(static fn(array $c): string => $c[0], IDEA_REVISION_CAMPOS) + [
                    'costo_items' => 'Costo', 'costo_estimado' => 'Costo', 'costo_detalle' => 'Costo',
                    'requiere_analisis' => 'Conclusion', 'analisis_detalle' => 'Conclusion',
                ];
                $cambiados = [];
                foreach ($nuevos as $campo => $valor) {
                    $previo = $anterior[$campo] ?? null;
                    $igual = $campo === 'costo_estimado'
                        ? ($previo === null) === ($valor === null) && (float) $previo === (float) $valor
                        : (string) $previo === (string) $valor;
                    if (!$igual) {
                        $cambiados[$etiquetas[$campo]] = true;
                    }
                }

                // Responsables de seguimiento: solo quien gestiona el buzon los cambia.
                // La lista de usuarios del modulo solo se consulta si la seleccion cambio.
                $nombresResponsables = null;
                if (can_manage_ideas($user) && isset($_POST['responsables_enviados'])) {
                    $solicitados = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['responsables'] ?? [])))));
                    sort($solicitados);
                    $anteriores = idea_responsable_ids($pdo, $ideaId);
                    sort($anteriores);
                    if ($solicitados !== $anteriores) {
                        $permitidos = [];
                        foreach (fetch_module_users($menuPdo, $pdo, $user) as $moduleUser) {
                            $permitidos[(int) $moduleUser['id']] = $moduleUser['nombre'];
                        }
                        $elegidos = array_values(array_filter($solicitados, static fn(int $id): bool => isset($permitidos[$id])));
                        if ($elegidos !== $anteriores) {
                            $nombresResponsables = array_map(static fn(int $id): string => $permitidos[$id], $elegidos);
                        }
                    }
                }

                if (!$cambiados && $nombresResponsables === null) {
                    header('Location: ' . $ideaUrl . '&message=' . urlencode('No habia cambios que guardar.') . '#paso-' . (isset($_POST['continuar']) ? 'ponderacion' : 'analisis'));
                    exit;
                }

                $pdo->beginTransaction();
                if ($cambiados) {
                    $campos = array_merge(array_keys($nuevos), ['actualizado_por']);
                    $pdo->prepare(
                        'INSERT INTO idea_revisiones (idea_id, ' . implode(', ', $campos) . ')
                         VALUES (?' . str_repeat(', ?', count($campos)) . ')
                         ON DUPLICATE KEY UPDATE ' . implode(', ', array_map(static fn(string $c): string => "{$c} = VALUES({$c})", $campos))
                    )->execute(array_merge([$ideaId], array_values($nuevos), [$userId]));
                    registrar_historial_idea($pdo, $ideaId, $userId, 'Actualizo el analisis: ' . implode(', ', array_keys($cambiados)) . '.');
                }
                if ($nombresResponsables !== null) {
                    $pdo->prepare('DELETE FROM idea_responsables WHERE idea_id = ?')->execute([$ideaId]);
                    $insert = $pdo->prepare('INSERT INTO idea_responsables (idea_id, usuario_id) VALUES (?, ?)');
                    foreach ($elegidos as $responsableId) {
                        $insert->execute([$ideaId, $responsableId]);
                    }
                    registrar_historial_idea($pdo, $ideaId, $userId, $nombresResponsables
                        ? 'Responsables de seguimiento: ' . implode(', ', $nombresResponsables) . '.'
                        : 'Quito a todos los responsables de seguimiento.');
                }
                $aviso = $ideaRow['estado'] === 'nueva' ? $cambiarEstado('en_analisis', null, true) : '';
                $pdo->commit();

                header('Location: ' . $ideaUrl . '&message=' . urlencode(trim('Analisis guardado. ' . $aviso)) . '#paso-' . (isset($_POST['continuar']) ? 'ponderacion' : 'analisis'));
                exit;
            }

            if ($action === 'guardar_ponderacion_idea') {
                $notas = [];
                foreach (array_keys(IDEA_CRITERIOS) as $criterio) {
                    $nota = (int) ($_POST['pond_' . $criterio] ?? 0);
                    $notas[$criterio] = $nota >= 1 && $nota <= 5 ? $nota : null;
                }
                $puntaje = idea_puntaje($notas);
                $campos = array_merge(array_map(static fn(string $c): string => 'pond_' . $c, array_keys($notas)), ['pond_puntaje', 'pond_comentario', 'actualizado_por']);
                $valores = array_merge(array_values($notas), [$puntaje, idea_texto_post('pond_comentario'), $userId]);

                $pdo->beginTransaction();
                $pdo->prepare(
                    'INSERT INTO idea_revisiones (idea_id, ' . implode(', ', $campos) . ')
                     VALUES (?' . str_repeat(', ?', count($campos)) . ')
                     ON DUPLICATE KEY UPDATE ' . implode(', ', array_map(static fn(string $c): string => "{$c} = VALUES({$c})", $campos))
                )->execute(array_merge([$ideaId], $valores));
                registrar_historial_idea($pdo, $ideaId, $userId, $puntaje !== null
                    ? 'Pondero la idea: ' . $puntaje . '/100 (' . idea_recomendacion($puntaje)[1] . ').'
                    : 'Guardo una ponderacion incompleta.');
                $pdo->commit();

                header('Location: ' . $ideaUrl . '&message=' . urlencode($puntaje !== null ? 'Ponderacion guardada: ' . $puntaje . '/100.' : 'Ponderacion guardada; faltan criterios por calificar.') . '#paso-' . ($puntaje !== null ? 'decision' : 'ponderacion'));
                exit;
            }

            if ($action === 'decidir_idea') {
                if (!can_approve_ideas($user)) {
                    throw new RuntimeException('Solo Direccion General puede aprobar, rechazar o archivar la idea.');
                }
                $nuevoEstado = (string) ($_POST['estado'] ?? '');
                $motivo = idea_texto_post('motivo');
                if (!isset(BUZON_ESTADOS[$nuevoEstado]) || $nuevoEstado === 'nueva') {
                    throw new RuntimeException('Estado no valido.');
                }
                if (in_array($nuevoEstado, ['aprobada', 'rechazada', 'archivada'], true) && $motivo === null) {
                    throw new RuntimeException('Explica el motivo de la decision.');
                }

                $pdo->beginTransaction();
                if (in_array($nuevoEstado, ['aprobada', 'rechazada', 'archivada'], true)) {
                    $pdo->prepare(
                        'INSERT INTO idea_revisiones (idea_id, decision_motivo, decidido_por, decidido_en) VALUES (?, ?, ?, NOW())
                         ON DUPLICATE KEY UPDATE decision_motivo = VALUES(decision_motivo), decidido_por = VALUES(decidido_por), decidido_en = VALUES(decidido_en)'
                    )->execute([$ideaId, $motivo, $userId]);
                }
                $aviso = $cambiarEstado($nuevoEstado, $motivo, false);
                $pdo->commit();

                header('Location: ' . $ideaUrl . '&message=' . urlencode(trim('Idea #' . $ideaId . ': ' . BUZON_ESTADOS[$nuevoEstado] . '. ' . $aviso)) . '#paso-decision');
                exit;
            }
        }
    } catch (Throwable $exception) {
        if ($menuPdo->inTransaction()) {
            $menuPdo->rollBack();
        }
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $error = $exception->getMessage();
    }
}

[$visibleWhere, $visibleParams] = request_scope_sql($user);
[$sentWhere, $sentParams] = sent_scope_sql($user);
[$receivedWhere, $receivedParams] = received_scope_sql($user);

// Cada consulta se ejecuta solo en la vista que la usa (antes corrian en todas las paginas).
$stats = ['total' => 0, 'recibidas' => 0, 'proceso' => 0, 'completadas' => 0, 'rechazadas' => 0];
$recentRequests = [];
$urgentRequests = [];
if ($view === 'panel') {
    $statsStmt = $pdo->prepare(
        "SELECT
            COUNT(*) AS total,
            SUM(estado = 'recibido') AS recibidas,
            SUM(estado = 'proceso') AS proceso,
            SUM(estado = 'completado') AS completadas,
            SUM(estado = 'rechazado') AS rechazadas
         FROM solicitudes s
         WHERE {$visibleWhere}"
    );
    $statsStmt->execute($visibleParams);
    $stats = $statsStmt->fetch() ?: $stats;

    $recentStmt = $pdo->prepare(
        "SELECT s.id, s.codigo, s.titulo, s.tipo, s.estado, s.creado_en,
                po.nombre AS programa_origen, pd.nombre AS programa_destino
         FROM solicitudes s
         INNER JOIN programas po ON po.id = s.programa_origen_id
         LEFT JOIN programas pd ON pd.id = s.programa_destino_id
         WHERE {$visibleWhere}
         ORDER BY s.creado_en DESC
         LIMIT 6"
    );
    $recentStmt->execute($visibleParams);
    $recentRequests = $recentStmt->fetchAll();

    $urgentStmt = $pdo->prepare(
        "SELECT s.id, s.codigo, s.titulo, s.estado, s.fecha_requerida, pd.nombre AS programa_destino
         FROM solicitudes s
         LEFT JOIN programas pd ON pd.id = s.programa_destino_id
         WHERE {$visibleWhere}
           AND s.prioridad = 'alta'
           AND s.estado IN ('recibido', 'proceso')
         ORDER BY s.fecha_requerida IS NULL, s.fecha_requerida, s.creado_en
         LIMIT 5"
    );
    $urgentStmt->execute($visibleParams);
    $urgentRequests = $urgentStmt->fetchAll();
}

$mailSettings = [];
$mailLog = [];
$mailPreviews = [];
$mailStats = ['enviados' => 0, 'fallidos' => 0, 'ultimo' => null];
if ($view === 'correos' && can_manage_mail_settings($user)) {
    $mailSettings = mail_settings($pdo);
    $mailLog = $pdo->query('SELECT * FROM correo_registro ORDER BY id DESC LIMIT 50')->fetchAll();
    $mailStats = mail_log_stats($pdo);
    $mailPreviews = mail_template_catalog($user);
}

$programUsage = [];
if ($view === 'programas' && can_view_programs($user)) {
    $programUsageRows = $pdo->query(
        "SELECT p.id,
                (SELECT COUNT(*) FROM usuario_programa up WHERE up.programa_id = p.id) AS usuarios,
                (SELECT COUNT(*) FROM solicitudes s WHERE s.programa_origen_id = p.id) AS enviadas,
                (SELECT COUNT(*) FROM solicitudes s WHERE s.programa_destino_id = p.id) AS recibidas
         FROM programas p
         WHERE p.activo = 1"
    )->fetchAll();
    foreach ($programUsageRows as $row) {
        $programUsage[(int) $row['id']] = $row;
    }
}

$programCounts = [];
if ($view === 'panel' && can_view_received_requests($user)) {
    $programCardsSql = "
        SELECT p.id, p.nombre, COUNT(s.id) AS total
        FROM programas p
        LEFT JOIN solicitudes s ON s.programa_destino_id = p.id
    ";
    $programCardsWhere = [];
    $programCardsParams = [];

    if (!can_view_all_requests($user) && !empty($user['programa_id'])) {
        $programCardsWhere[] = 'p.id = ?';
        $programCardsParams[] = (int) $user['programa_id'];
    }

    $programCardsWhere[] = 'p.activo = 1';
    $programCardsSql .= ' WHERE ' . implode(' AND ', $programCardsWhere);
    $programCardsSql .= ' GROUP BY p.id, p.nombre ORDER BY p.nombre';
    $programCardsStmt = $pdo->prepare($programCardsSql);
    $programCardsStmt->execute($programCardsParams);
    $programCounts = $programCardsStmt->fetchAll();
}

// Columnas de las listas: sin la descripcion completa (TEXT), con un extracto para la
// busqueda y la fecha de la ultima actividad (ultimo seguimiento).
$requestListColumns = "s.id, s.codigo, s.titulo, s.tipo, s.prioridad, s.estado, s.fecha_requerida, s.creado_en,
        s.solicitante_id, s.programa_destino_id, s.monto_estimado, LEFT(s.descripcion, 160) AS extracto,
        po.nombre AS programa_origen, pd.nombre AS programa_destino,
        (SELECT MAX(sg.creado_en) FROM seguimientos sg WHERE sg.solicitud_id = s.id) AS ultima_actividad,
        " . asignacion_columns_sql((int) $user['id'], $menuDbName);

$visibleRequests = [];
if ($view === 'mis') {
    $myStmt = $pdo->prepare(
        "SELECT {$requestListColumns}
         FROM solicitudes s
         INNER JOIN programas po ON po.id = s.programa_origen_id
         LEFT JOIN programas pd ON pd.id = s.programa_destino_id
         WHERE {$sentWhere}
         ORDER BY s.creado_en DESC"
    );
    $myStmt->execute($sentParams);
    $visibleRequests = $myStmt->fetchAll();
}

$receivedRequests = [];
$destinationFilter = isset($_GET['programa_destino']) ? (int) $_GET['programa_destino'] : 0;
if ($view === 'recibidas' && can_view_received_requests($user)) {
    $receivedListSql = "SELECT {$requestListColumns}, u.nombre AS solicitante
         FROM solicitudes s
         INNER JOIN {$menuDbName}.usuarios u ON u.id = s.solicitante_id
         INNER JOIN programas po ON po.id = s.programa_origen_id
         LEFT JOIN programas pd ON pd.id = s.programa_destino_id
         WHERE {$receivedWhere}";
    $receivedListParams = $receivedParams;
    if ($destinationFilter > 0) {
        $receivedListSql .= ' AND s.programa_destino_id = ?';
        $receivedListParams[] = $destinationFilter;
    }
    $receivedListSql .= ' ORDER BY s.creado_en DESC';
    $receivedListStmt = $pdo->prepare($receivedListSql);
    $receivedListStmt->execute($receivedListParams);
    $receivedRequests = $receivedListStmt->fetchAll();
}

// Solicitudes delegadas al usuario (responsable o apoyo); el contador va en el menu.
$assignedRequests = [];
$assignedOpenCount = 0;
if (SOLICITUD_ASIGNACIONES) {
    $assignedCountStmt = $pdo->prepare(
        "SELECT COUNT(*) FROM solicitud_asignaciones sa
         INNER JOIN solicitudes s ON s.id = sa.solicitud_id
         WHERE sa.usuario_id = ? AND s.estado IN ('recibido', 'proceso')"
    );
    $assignedCountStmt->execute([(int) $user['id']]);
    $assignedOpenCount = (int) $assignedCountStmt->fetchColumn();

    if ($view === 'asignadas') {
        [$assignedWhere, $assignedParams] = assigned_scope_sql($user);
        $assignedStmt = $pdo->prepare(
            "SELECT {$requestListColumns}, u.nombre AS solicitante
             FROM solicitudes s
             INNER JOIN {$menuDbName}.usuarios u ON u.id = s.solicitante_id
             INNER JOIN programas po ON po.id = s.programa_origen_id
             LEFT JOIN programas pd ON pd.id = s.programa_destino_id
             WHERE {$assignedWhere}
             ORDER BY s.creado_en DESC"
        );
        $assignedStmt->execute($assignedParams);
        $assignedRequests = $assignedStmt->fetchAll();
    }
}

// Solicitudes con novedades sin leer (para marcarlas en las listas).
$unreadRequestIds = in_array($view, ['mis', 'recibidas', 'asignadas'], true) ? unread_request_ids($pdo, $user) : [];

$selectedDestination = null;
foreach ($programs as $program) {
    if ((int) $program['id'] === $destinationFilter) {
        $selectedDestination = $program;
        break;
    }
}

// La tabla usuario_programa vive en la base local de este modulo y no es
// visible para login/usuarios/eliminar_usuario.php, por lo que puede quedar
// con registros huerfanos cuando un usuario se elimina o pierde el modulo
// desde el modulo central. Se limpia antes de listar usuarios.
if ($moduleIds) {
    $moduleOrphanPlaceholders = implode(',', array_fill(0, count($moduleIds), '?'));
    $pdo->prepare(
        "DELETE up FROM usuario_programa up
         WHERE NOT EXISTS (
             SELECT 1 FROM {$menuDbName}.usuario_modulo um
             WHERE um.usuario_id = up.usuario_id
               AND um.modulo_id IN ({$moduleOrphanPlaceholders})
         )"
    )->execute($moduleIds);
}

// Altas de personal: al abrir Usuarios o Mi equipo, las cuentas ya creadas pasan a su programa.
$altasCompletadasAhora = [];
if (in_array($view, ['usuarios', 'equipo'], true) && altas_disponibles($pdo)) {
    $altasCompletadasAhora = altas_sincronizar($pdo, $menuPdo, $menuDbName, $moduleIds);
    foreach ($altasCompletadasAhora as $altaHecha) {
        notify_alta_resuelta($pdo, $menuPdo, $altaHecha, 'completada');
    }
}
$altasPendientesTotal = can_manage_users($user) ? altas_pendientes_count($pdo) : 0;
$altasAdmin = $view === 'usuarios' && can_manage_users($user) ? altas_listar($pdo, $menuDbName) : [];
$altasEquipo = $view === 'equipo' && can_manage_own_team($user) ? altas_listar($pdo, $menuDbName, (int) $user['programa_id'], false) : [];

$users = can_view_users($user) ? fetch_module_users($menuPdo, $pdo, $user) : [];
$assignableRoles = $view === 'usuarios' && can_manage_users($user) ? assignable_module_roles($menuPdo) : [];

$availableUsers = [];
if (can_manage_users($user) && $moduleIds) {
    $availablePlaceholders = implode(',', array_fill(0, count($moduleIds), '?'));
    $availableStmt = $menuPdo->prepare(
        "SELECT id, nombre, correo
         FROM usuarios
         WHERE id NOT IN (
             SELECT usuario_id FROM usuario_modulo WHERE modulo_id IN ({$availablePlaceholders})
         )
         ORDER BY nombre"
    );
    $availableStmt->execute($moduleIds);
    $availableUsers = $availableStmt->fetchAll();
}

// Mi equipo (jefe de programa): personal de su programa, su carga y a quien puede sumar.
$teamStaff = [];
$teamCandidates = [];
if ($view === 'equipo' && can_manage_own_team($user)) {
    $teamStaff = program_staff($pdo, $menuDbName, (int) $user['programa_id'], $moduleIds);
    $roleByUser = [];
    foreach ($users ?: fetch_module_users($menuPdo, $pdo, $user) as $moduleUser) {
        $roleByUser[(int) $moduleUser['id']] = $moduleUser;
    }
    foreach ($teamStaff as &$persona) {
        $info = $roleByUser[(int) $persona['id']] ?? null;
        $persona['rol_modulo'] = $info ? module_role($info) : 'ninguno';
        $persona['nombre_rol'] = $info['nombre_rol'] ?? '';
    }
    unset($persona);
    $teamCandidates = team_candidates($menuPdo, $pdo, $moduleIds);
}

$detail = null;
$team = [];
$staffOptions = [];
$tasks = [];
$taskAssignees = [];
$followUps = [];
$attachments = [];
$requestAttachments = [];
$attachmentsByFollowUp = [];
if ($view === 'detalle' && isset($_GET['id'])) {
    $detailStmt = $pdo->prepare(
        "SELECT s.*, u.nombre AS solicitante, po.nombre AS programa_origen, pd.nombre AS programa_destino,
                " . asignacion_columns_sql((int) $user['id'], $menuDbName) . "
         FROM solicitudes s
         INNER JOIN {$menuDbName}.usuarios u ON u.id = s.solicitante_id
         INNER JOIN programas po ON po.id = s.programa_origen_id
         LEFT JOIN programas pd ON pd.id = s.programa_destino_id
         WHERE s.id = ?"
    );
    $detailStmt->execute([(int) $_GET['id']]);
    $detail = $detailStmt->fetch();

    if ($detail && !can_view_request($user, $detail)) {
        $detail = null;
        $error = 'No tienes permiso para ver esta solicitud.';
    }

    if ($detail) {
        // Abrir la solicitud marca como leidas sus notificaciones.
        mark_notifications_read($pdo, $user, (int) $detail['id']);

        // Equipo de seguimiento y, para el jefe, el personal de su programa que puede asignar.
        $team = request_team($pdo, $menuDbName, (int) $detail['id']);
        $staffOptions = (SOLICITUD_ASIGNACIONES || SOLICITUD_TAREAS) && can_manage_request($user, $detail) && $detail['programa_destino_id']
            ? program_staff($pdo, $menuDbName, (int) $detail['programa_destino_id'], $moduleIds)
            : [];
        $tasks = request_tasks($pdo, $menuDbName, (int) $detail['id']);
        // Personas a las que se puede asignar una tarea: el jefe elige a cualquiera de su
        // programa (entra al equipo como apoyo); el responsable, solo al equipo ya armado.
        $taskAssignees = $staffOptions;
        if (SOLICITUD_ASIGNACIONES && !can_delegate_request($user, $detail)) {
            $enEquipo = array_flip(array_map('intval', array_column($team, 'usuario_id')));
            $taskAssignees = array_values(array_filter($staffOptions, static fn(array $p): bool => isset($enEquipo[(int) $p['id']])));
        }

        $followStmt = $pdo->prepare(
            "SELECT sg.*, " . seguimiento_tipo_sql() . " AS tipo_evento, u.nombre
             FROM seguimientos sg
             INNER JOIN {$menuDbName}.usuarios u ON u.id = sg.usuario_id
             WHERE sg.solicitud_id = ?
             ORDER BY sg.creado_en DESC"
        );
        $followStmt->execute([(int) $_GET['id']]);
        $followUps = $followStmt->fetchAll();

        $attachmentStmt = $pdo->prepare('SELECT * FROM adjuntos WHERE solicitud_id = ? ORDER BY subido_en DESC');
        $attachmentStmt->execute([(int) $_GET['id']]);
        $attachments = $attachmentStmt->fetchAll();

        // Los adjuntos de un seguimiento se muestran junto a ese seguimiento (el que se
        // registro en el mismo momento); los demas son los de la solicitud original.
        $attachmentsByFollowUp = [];
        $requestAttachments = [];
        foreach ($attachments as $attachment) {
            $uploadedAt = strtotime((string) $attachment['subido_en']);
            $owner = null;
            if (str_contains((string) $attachment['ruta'], '_seguimiento_')) {
                foreach ($followUps as $followUp) {
                    if (abs(strtotime((string) $followUp['creado_en']) - $uploadedAt) <= 10) {
                        $owner = (int) $followUp['id'];
                        break;
                    }
                }
            }
            if ($owner === null) {
                $requestAttachments[] = $attachment;
            } else {
                $attachmentsByFollowUp[$owner][] = $attachment;
            }
        }
    }
}

$ideas = [];
$ideaCounts = array_fill_keys(array_keys(BUZON_ESTADOS), 0);
$buzonPublicUrl = '';
$ideaRevisions = [];
if ($view === 'buzon' && can_view_ideas($user)) {
    $ideas = $pdo->query(
        "SELECT i.*,
            (SELECT GROUP_CONCAT(u.nombre ORDER BY u.nombre SEPARATOR ', ')
             FROM idea_responsables ir
             INNER JOIN {$menuDbName}.usuarios u ON u.id = ir.usuario_id
             WHERE ir.idea_id = i.id) AS responsables
         FROM ideas i
         ORDER BY i.creado_en DESC, i.id DESC"
    )->fetchAll();
    $asignacionesStmt = $pdo->prepare('SELECT idea_id FROM idea_responsables WHERE usuario_id = ?');
    $asignacionesStmt->execute([(int) $user['id']]);
    $ideasAsignadas = array_fill_keys(array_map('intval', $asignacionesStmt->fetchAll(PDO::FETCH_COLUMN)), true);
    foreach ($ideas as $idea) {
        $ideaCounts[$idea['estado']] = ($ideaCounts[$idea['estado']] ?? 0) + 1;
    }
    foreach ($pdo->query('SELECT * FROM idea_revisiones')->fetchAll() as $revisionRow) {
        $ideaRevisions[(int) $revisionRow['idea_id']] = $revisionRow;
    }

    $https = ($_SERVER['HTTPS'] ?? '') === 'on' || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    $basePath = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/index.php')), '/');
    $buzonPublicUrl = ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $basePath . '/buzon.php';
}

// Seguimiento de una idea (view=idea): revision, responsables, decision y lluvia de ideas.
$ideaDetail = null;
$ideaRevision = null;
$ideaResponsables = [];
$ideaAportes = [];
$ideaCandidatos = [];
$ideaRevisionNoGuardada = false;
if ($view === 'idea' && can_view_ideas($user) && isset($_GET['id'])) {
    $ideaDetailStmt = $pdo->prepare('SELECT * FROM ideas WHERE id = ?');
    $ideaDetailStmt->execute([(int) $_GET['id']]);
    $ideaDetail = $ideaDetailStmt->fetch() ?: null;

    if ($ideaDetail) {
        $ideaDetailId = (int) $ideaDetail['id'];

        $revisionStmt = $pdo->prepare(
            "SELECT r.*, ua.nombre AS actualizado_por_nombre, ud.nombre AS decidido_por_nombre
             FROM idea_revisiones r
             LEFT JOIN {$menuDbName}.usuarios ua ON ua.id = r.actualizado_por
             LEFT JOIN {$menuDbName}.usuarios ud ON ud.id = r.decidido_por
             WHERE r.idea_id = ?"
        );
        $revisionStmt->execute([$ideaDetailId]);
        $ideaRevision = $revisionStmt->fetch() ?: null;

        // Si guardar el analisis fallo, se vuelve a mostrar lo que la persona escribio.
        if ($error !== '' && ($_POST['action'] ?? '') === 'guardar_revision_idea' && (int) ($_POST['idea_id'] ?? 0) === $ideaDetailId) {
            $ideaRevision = idea_revision_desde_post($ideaRevision);
            $ideaRevisionNoGuardada = true;
        }

        $responsablesStmt = $pdo->prepare(
            "SELECT u.id, u.nombre, u.correo
             FROM idea_responsables ir
             INNER JOIN {$menuDbName}.usuarios u ON u.id = ir.usuario_id
             WHERE ir.idea_id = ?
             ORDER BY u.nombre"
        );
        $responsablesStmt->execute([$ideaDetailId]);
        $ideaResponsables = $responsablesStmt->fetchAll();

        $aportesStmt = $pdo->prepare(
            "SELECT a.*, COALESCE(u.nombre, 'Usuario eliminado') AS nombre
             FROM idea_aportes a
             LEFT JOIN {$menuDbName}.usuarios u ON u.id = a.usuario_id
             WHERE a.idea_id = ? AND a.tipo = 'sistema'
             ORDER BY a.creado_en DESC, a.id DESC"
        );
        $aportesStmt->execute([$ideaDetailId]);
        $ideaAportes = $aportesStmt->fetchAll();

        if (can_manage_ideas($user)) {
            $ideaCandidatos = fetch_module_users($menuPdo, $pdo, $user);
        }
    }
}

$notifications = fetch_notifications($pdo, $menuDbName, $user);
$notificationsReturn = 'index.php' . ($_GET ? '?' . http_build_query(array_diff_key($_GET, ['message' => 1])) : '');

$active = static fn(string $name): string => $view === $name ? 'is-active' : '';

$sidebarTitles = [
    'panel' => ['Panel', 'Resumen de solicitudes visibles para tu usuario'],
    'mis' => ['Enviadas', 'Solicitudes que has enviado'],
    'recibidas' => ['Recibidas', 'Solicitudes recibidas por tu programa'],
    'asignadas' => ['Asignadas a mi', 'Solicitudes que te delegaron para dar seguimiento o apoyar'],
    'usuarios' => ['Usuarios', 'Usuarios del modulo'],
    'equipo' => ['Mi equipo', 'Personal de tu programa al que puedes asignar solicitudes y tareas'],
    'programas' => ['Programas', 'Programas y direcciones'],
    'correos' => ['Correos', 'Avisos por correo de las solicitudes'],
    'nueva' => ['Nueva solicitud', 'Registra una nueva solicitud'],
    'detalle' => ['Detalle de solicitud', 'Seguimiento de la solicitud'],
    'buzon' => ['Buzon de ideas', 'Ideas y sugerencias enviadas desde el formulario publico'],
    'idea' => ['Seguimiento de idea', 'Revision, responsables y decision sobre la propuesta'],
];
[$topbarTitle, $topbarSub] = $sidebarTitles[$view] ?? ['Sistema de solicitudes', 'CENGICANA'];

$userInitials = '';
foreach (preg_split('/\s+/', trim((string) $user['nombre']), -1, PREG_SPLIT_NO_EMPTY) as $namePart) {
    $userInitials .= mb_strtoupper(mb_substr($namePart, 0, 1, 'UTF-8'), 'UTF-8');
    if (mb_strlen($userInitials, 'UTF-8') >= 2) {
        break;
    }
}
$userInitials = $userInitials !== '' ? $userInitials : 'U';
?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>CengiColabora · Solicitudes internas</title>
    <link rel="icon" type="image/svg+xml" href="assets/img/logo-cengicolabora.svg">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800;900&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@tabler/icons-webfont@latest/tabler-icons.min.css">
    <link rel="stylesheet" href="assets/css/styles.css?v=<?= (int) @filemtime(__DIR__ . '/assets/css/styles.css') ?>">
    <link rel="stylesheet" href="assets/css/cengicolabora.css?v=<?= (int) @filemtime(__DIR__ . '/assets/css/cengicolabora.css') ?>">
</head>
<body>
<div class="app" data-manual-permission-roles="[]">
    <aside class="sidebar" id="appSidebar">
        <a class="sidebar-brand" href="index.php?view=panel">
            <img class="sidebar-brand-logo" src="assets/img/logo-cengicolabora.svg" alt="" aria-hidden="true">
            <span class="sidebar-brand-copy">
                <strong>Cengi<b>Colabora</b></strong>
                <small>Solicitudes internas</small>
            </span>
        </a>

        <nav class="sidebar-nav" id="sidebarNav">
            <div class="sidebar-nav-group">
                <div class="sidebar-nav-label">Solicitudes</div>
                <a href="index.php?view=panel" class="sidebar-nav-item <?= e($active('panel')) ?>">
                    <i class="ti ti-layout-dashboard"></i><span>Panel</span>
                </a>
                <a href="index.php?view=mis" class="sidebar-nav-item <?= e($active('mis')) ?>">
                    <i class="ti ti-send"></i><span>Enviadas</span>
                </a>
                <?php if (can_view_received_requests($user)): ?>
                    <a href="index.php?view=recibidas" class="sidebar-nav-item <?= e($active('recibidas')) ?>">
                        <i class="ti ti-inbox"></i><span>Recibidas</span>
                    </a>
                <?php endif; ?>
                <?php if (SOLICITUD_ASIGNACIONES): ?>
                    <a href="index.php?view=asignadas" class="sidebar-nav-item <?= e($active('asignadas')) ?>">
                        <i class="ti ti-user-check"></i><span>Asignadas a mi</span>
                        <?php if ($assignedOpenCount > 0): ?><span class="nav-count" title="Abiertas"><?= $assignedOpenCount ?></span><?php endif; ?>
                    </a>
                <?php endif; ?>
                <?php if (can_manage_own_team($user)): ?>
                    <a href="index.php?view=equipo" class="sidebar-nav-item <?= e($active('equipo')) ?>">
                        <i class="ti ti-users-group"></i><span>Mi equipo</span>
                    </a>
                <?php endif; ?>
                <?php if (can_create_requests($user)): ?>
                    <a href="index.php?view=nueva" class="sidebar-nav-item <?= e($active('nueva')) ?>">
                        <i class="ti ti-plus"></i><span>Nueva solicitud</span>
                    </a>
                <?php endif; ?>
                <?php if (can_view_ideas($user)): ?>
                    <a href="index.php?view=buzon" class="sidebar-nav-item <?= in_array($view, ['buzon', 'idea'], true) ? 'is-active' : '' ?>">
                        <i class="ti ti-bulb"></i><span>Buzon de ideas</span>
                    </a>
                <?php endif; ?>
            </div>

            <?php if (can_view_users($user) || can_view_programs($user) || can_manage_mail_settings($user)): ?>
                <div class="sidebar-nav-group">
                    <div class="sidebar-nav-label">Administracion</div>
                    <?php if (can_view_users($user)): ?>
                        <a href="index.php?view=usuarios" class="sidebar-nav-item <?= e($active('usuarios')) ?>">
                            <i class="ti ti-users"></i><span>Usuarios</span>
                            <?php if ($altasPendientesTotal > 0): ?><span class="nav-count" title="Altas de personal pendientes"><?= $altasPendientesTotal ?></span><?php endif; ?>
                        </a>
                    <?php endif; ?>
                    <?php if (can_view_programs($user)): ?>
                        <a href="index.php?view=programas" class="sidebar-nav-item <?= e($active('programas')) ?>">
                            <i class="ti ti-building"></i><span>Programas</span>
                        </a>
                    <?php endif; ?>
                    <?php if (can_manage_mail_settings($user)): ?>
                        <a href="index.php?view=correos" class="sidebar-nav-item <?= e($active('correos')) ?>">
                            <i class="ti ti-mail-cog"></i><span>Correos</span>
                        </a>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </nav>

        <div class="sidebar-foot">
            <a href="../login/Menu.php" class="sidebar-nav-item sidebar-menu-link">
                <i class="ti ti-home"></i><span>Menu principal</span>
            </a>
            <a href="index.php?logout=1" class="sidebar-nav-item sidebar-logout-link">
                <i class="ti ti-logout-2"></i><span>Cerrar sesion</span>
            </a>
        </div>
    </aside>

    <header class="topbar">
        <button type="button" class="menu-toggle" id="sidebarToggle" aria-label="Abrir menu" aria-expanded="false" aria-controls="appSidebar">
            <span></span><span></span><span></span>
        </button>
        <div class="topbar-titles">
            <div class="topbar-title"><?= e($topbarTitle) ?></div>
            <div class="topbar-sub"><?= e($topbarSub) ?></div>
        </div>
        <div class="topbar-right">
            <div class="notif" id="notif">
                <button type="button" class="notif-toggle" id="notifToggle" aria-haspopup="true" aria-expanded="false" aria-controls="notifPanel"
                        aria-label="Notificaciones<?= $notifications['unread'] ? ': ' . (int) $notifications['unread'] . ' sin leer' : '' ?>">
                    <i class="ti ti-bell"></i>
                    <?php if ($notifications['unread'] > 0): ?>
                        <span class="notif-badge"><?= $notifications['unread'] > 9 ? '9+' : (int) $notifications['unread'] ?></span>
                    <?php endif; ?>
                </button>
                <div class="notif-panel" id="notifPanel" hidden>
                    <div class="notif-head">
                        <div>
                            <strong>Notificaciones</strong>
                            <span><?= $notifications['unread'] ? (int) $notifications['unread'] . ' sin leer' : 'Estas al dia' ?></span>
                        </div>
                        <?php if ($notifications['unread'] > 0): ?>
                            <form method="post"><?= csrf_field() ?>
                                <input type="hidden" name="action" value="marcar_notificaciones">
                                <input type="hidden" name="return" value="<?= e($notificationsReturn) ?>">
                                <button type="submit" class="notif-mark"><i class="ti ti-checks"></i>Marcar todas como leidas</button>
                            </form>
                        <?php endif; ?>
                    </div>
                    <?php if (!$notifications['items']): ?>
                        <div class="notif-empty">
                            <i class="ti ti-bell-off"></i>
                            <span>No tienes notificaciones de los ultimos <?= NOTIFICATION_DAYS ?> dias.</span>
                        </div>
                    <?php else: ?>
                        <ul class="notif-list">
                            <?php foreach ($notifications['items'] as $notification): ?>
                                <?php $notificationView = notification_view($notification, $user); ?>
                                <li>
                                    <a class="notif-item<?= (int) $notification['leida'] === 0 ? ' is-unread' : '' ?>" href="index.php?view=detalle&id=<?= (int) $notification['solicitud_id'] ?>">
                                        <span class="notif-icon tone-<?= e($notificationView['tone']) ?>"><i class="ti <?= e($notificationView['icon']) ?>"></i></span>
                                        <span class="notif-body">
                                            <span class="notif-text"><?= e($notificationView['text']) ?></span>
                                            <?php if (!empty($notification['observacion']) && (int) $notification['es_nueva'] === 0): ?>
                                                <span class="notif-obs">"<?= e(mb_strimwidth((string) $notification['observacion'], 0, 90, '…', 'UTF-8')) ?>"</span>
                                            <?php endif; ?>
                                            <span class="notif-time"><?= e(time_ago((string) $notification['creado_en'])) ?></span>
                                        </span>
                                    </a>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </div>
            </div>
            <span class="topbar-pill"><?= e(module_role_label(module_role($user))) ?><?= !empty($user['programa']) ? ' · ' . e($user['programa']) : '' ?></span>
            <div class="topbar-userbox">
                <div class="topbar-avatar"><?= e($userInitials) ?></div>
                <div class="topbar-userbox-copy">
                    <div class="topbar-userbox-name"><?= e($user['nombre']) ?></div>
                    <div class="topbar-userbox-role"><?= e(module_role_label(module_role($user))) ?></div>
                </div>
            </div>
        </div>
    </header>

    <main class="container">
        <?php if ($message): ?><div class="alert"><?= e($message) ?></div><?php endif; ?>
        <?php if ($error): ?><div class="alert error"><?= e($error) ?></div><?php endif; ?>

        <?php if ($view === 'panel'): ?>
            <?php
            $statTotal = (int) $stats['total'];
            $statSegments = [
                ['key' => 'recibido', 'label' => 'Recibidas', 'icon' => 'ti-mail-opened', 'value' => (int) $stats['recibidas']],
                ['key' => 'proceso', 'label' => 'En proceso', 'icon' => 'ti-loader-2', 'value' => (int) $stats['proceso']],
                ['key' => 'completado', 'label' => 'Completadas', 'icon' => 'ti-circle-check', 'value' => (int) $stats['completadas']],
                ['key' => 'rechazado', 'label' => 'Rechazadas', 'icon' => 'ti-circle-x', 'value' => (int) $stats['rechazadas']],
            ];
            $pct = static fn(int $value): float => $statTotal > 0 ? round($value * 100 / $statTotal, 1) : 0.0;
            $firstName = preg_split('/\s+/', trim((string) $user['nombre']))[0] ?? '';
            $maxProgramTotal = max(1, ...array_map(static fn($p) => (int) $p['total'], $programCounts ?: [['total' => 0]]));
            $months = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
            $todayLabel = date('j') . ' de ' . $months[(int) date('n') - 1] . ' de ' . date('Y');
            $today = date('Y-m-d');
            ?>
            <section class="panel-hero">
                <div>
                    <div class="panel-hero-date"><i class="ti ti-calendar"></i><?= e($todayLabel) ?></div>
                    <h1 class="panel-hero-title">Hola, <?= e($firstName) ?></h1>
                    <p class="panel-hero-sub">
                        <?php if ($statTotal === 0): ?>
                            Aun no hay solicitudes visibles para tu usuario.
                        <?php else: ?>
                            Tienes <strong><?= (int) $stats['recibidas'] + (int) $stats['proceso'] ?></strong> solicitudes abiertas
                            y <strong><?= count($urgentRequests) ?></strong> de prioridad alta pendientes.
                        <?php endif; ?>
                    </p>
                    <div class="cb-hero-brand">
                        <img src="assets/img/logo-cengicolabora.svg" alt="" aria-hidden="true">
                        <strong>Cengi<b>Colabora</b></strong>
                        <span>· parte del ecosistema Cengitech</span>
                    </div>
                </div>
                <div class="panel-hero-actions">
                    <?php if (can_view_received_requests($user)): ?>
                        <a class="btn-outline" href="index.php?view=recibidas"><i class="ti ti-inbox"></i>Ver recibidas</a>
                    <?php endif; ?>
                    <?php if (can_create_requests($user)): ?>
                        <a class="btn-primary" href="index.php?view=nueva"><i class="ti ti-plus"></i>Nueva solicitud</a>
                    <?php endif; ?>
                </div>
            </section>

            <section class="kpi-row">
                <div class="kpi-card kpi-total">
                    <div class="kpi-icon"><i class="ti ti-files"></i></div>
                    <div class="kpi-num"><?= $statTotal ?></div>
                    <div class="kpi-label">Total solicitudes</div>
                </div>
                <?php foreach ($statSegments as $segment): ?>
                    <div class="kpi-card kpi-<?= e($segment['key']) ?>">
                        <div class="kpi-icon"><i class="ti <?= e($segment['icon']) ?>"></i></div>
                        <div class="kpi-num"><?= $segment['value'] ?></div>
                        <div class="kpi-label"><?= e($segment['label']) ?> <span class="kpi-pct"><?= $pct($segment['value']) ?>%</span></div>
                    </div>
                <?php endforeach; ?>
            </section>

            <section class="panel-card">
                <div class="panel-card-head">
                    <div>
                        <div class="panel-card-title">Distribucion por estado</div>
                        <div class="panel-card-sub"><?= $pct((int) $stats['completadas']) ?>% de las solicitudes ya fueron completadas</div>
                    </div>
                </div>
                <div class="status-bar" role="img" aria-label="Distribucion de solicitudes por estado">
                    <?php if ($statTotal === 0): ?>
                        <span class="status-bar-empty"></span>
                    <?php endif; ?>
                    <?php foreach ($statSegments as $segment): ?>
                        <?php if ($segment['value'] > 0): ?>
                            <span class="status-bar-seg seg-<?= e($segment['key']) ?>" style="width: <?= $pct($segment['value']) ?>%" title="<?= e($segment['label']) ?>: <?= $segment['value'] ?>"></span>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </div>
                <div class="status-legend">
                    <?php foreach ($statSegments as $segment): ?>
                        <span><i class="legend-dot seg-<?= e($segment['key']) ?>"></i><?= e($segment['label']) ?> <strong><?= $segment['value'] ?></strong></span>
                    <?php endforeach; ?>
                </div>
            </section>

            <div class="panel-columns">
                <section class="panel-card">
                    <div class="panel-card-head">
                        <div>
                            <div class="panel-card-title">Actividad reciente</div>
                            <div class="panel-card-sub">Ultimas solicitudes visibles para tu usuario</div>
                        </div>
                        <a class="panel-card-link" href="index.php?view=mis">Ver enviadas <i class="ti ti-arrow-right"></i></a>
                    </div>
                    <?php if (!$recentRequests): ?>
                        <div class="panel-empty"><i class="ti ti-inbox-off"></i>No hay solicitudes registradas.</div>
                    <?php else: ?>
                        <ul class="recent-list">
                            <?php foreach ($recentRequests as $request): ?>
                                <li>
                                    <a class="recent-item" href="index.php?view=detalle&id=<?= (int) $request['id'] ?>">
                                        <div class="recent-main">
                                            <div class="recent-title"><span class="recent-code"><?= e($request['codigo']) ?></span><?= e($request['titulo']) ?></div>
                                            <div class="recent-meta">
                                                <?= e($request['programa_origen']) ?>
                                                <i class="ti ti-arrow-narrow-right"></i>
                                                <?= e($request['programa_destino'] ?: 'No aplica') ?>
                                                · <?= e(date('d/m/Y', strtotime($request['creado_en']))) ?>
                                            </div>
                                        </div>
                                        <?= badge_estado($request['estado']) ?>
                                    </a>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </section>

                <section class="panel-card panel-card-urgent">
                    <div class="panel-card-head">
                        <div>
                            <div class="panel-card-title"><i class="ti ti-alert-triangle"></i>Prioridad alta</div>
                            <div class="panel-card-sub">Pendientes o en proceso</div>
                        </div>
                    </div>
                    <?php if (!$urgentRequests): ?>
                        <div class="panel-empty"><i class="ti ti-mood-smile"></i>No hay solicitudes urgentes pendientes.</div>
                    <?php else: ?>
                        <ul class="urgent-list">
                            <?php foreach ($urgentRequests as $request): ?>
                                <?php $overdue = !empty($request['fecha_requerida']) && $request['fecha_requerida'] < $today; ?>
                                <li>
                                    <a class="urgent-item" href="index.php?view=detalle&id=<?= (int) $request['id'] ?>">
                                        <div class="recent-title"><span class="recent-code"><?= e($request['codigo']) ?></span><?= e($request['titulo']) ?></div>
                                        <div class="recent-meta">
                                            <?= e($request['programa_destino'] ?: 'No aplica') ?> · <?= e(estado_label($request['estado'])) ?>
                                        </div>
                                        <?php if (!empty($request['fecha_requerida'])): ?>
                                            <div class="urgent-date<?= $overdue ? ' is-overdue' : '' ?>">
                                                <i class="ti ti-clock"></i>
                                                <?= $overdue ? 'Vencida el ' : 'Requerida para el ' ?><?= e(date('d/m/Y', strtotime($request['fecha_requerida']))) ?>
                                            </div>
                                        <?php endif; ?>
                                    </a>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </section>
            </div>

            <?php if (can_view_received_requests($user)): ?>
            <div class="section-header panel-section-header">
                <div>
                    <div class="section-title">Solicitudes por programa destino</div>
                    <div class="section-sub">El jefe de programa ve las solicitudes que llegan a su programa. El superadmin ve todas.</div>
                </div>
            </div>
            <section class="programs-grid">
                <?php foreach ($programCounts as $program): ?>
                    <?php $programTotal = (int) $program['total']; ?>
                    <a class="program-card card<?= $programTotal === 0 ? ' is-empty' : '' ?>" href="index.php?view=recibidas&programa_destino=<?= (int) $program['id'] ?>">
                        <div class="program-card-top">
                            <div class="program-card-icon"><i class="ti ti-building"></i></div>
                            <div class="program-card-num"><?= $programTotal ?></div>
                        </div>
                        <div class="program-card-name"><?= e($program['nombre']) ?></div>
                        <div class="program-card-bar"><span style="width: <?= round($programTotal * 100 / $maxProgramTotal) ?>%"></span></div>
                        <div class="program-card-count"><?= $programTotal === 1 ? '1 solicitud' : $programTotal . ' solicitudes' ?></div>
                    </a>
                <?php endforeach; ?>
            </section>
            <?php endif; ?>
        <?php endif; ?>

        <?php if ($view === 'mis'): ?>
            <div class="section-header">
                <div>
                    <div class="section-title">Solicitudes enviadas</div>
                    <div class="section-sub">
                        <?= is_superadmin($user)
                            ? 'Como superadmin ves el historial completo.'
                            : 'Aqui solo ves las solicitudes que tu usuario ha enviado.' ?>
                    </div>
                </div>
                <?php if (can_create_requests($user)): ?>
                    <a class="btn-primary" href="index.php?view=nueva"><i class="ti ti-plus"></i>Nueva solicitud</a>
                <?php endif; ?>
            </div>
            <?php render_table($visibleRequests, 'tabla-mis', $user, false, $unreadRequestIds); ?>
        <?php endif; ?>

        <?php if ($view === 'recibidas' && !can_view_received_requests($user)): ?>
            <div class="alert error">Solo el jefe de programa puede ver las solicitudes recibidas por su programa.</div>
        <?php elseif ($view === 'recibidas'): ?>
            <div class="section-header">
                <div>
                    <div class="section-title">Solicitudes recibidas<?= $selectedDestination ? ' · ' . e($selectedDestination['nombre']) : '' ?></div>
                    <div class="section-sub">
                        <?php if ($selectedDestination): ?>
                            Mostrando solicitudes recibidas por este programa.
                        <?php elseif (can_view_all_requests($user)): ?>
                            <?= module_role($user) === 'director' ? 'Como director ves todas las solicitudes entre programas en solo lectura; solo gestionas las dirigidas a ' . e(DIRECTOR_PROGRAM_NAME) . '.' : 'Vista general de solicitudes recibidas por los programas.' ?>
                        <?php else: ?>
                            Aqui aparecen las solicitudes que llegaron a tu programa asignado.
                        <?php endif; ?>
                    </div>
                </div>
                <?php if ($selectedDestination): ?>
                    <a class="btn-outline" href="index.php?view=panel">Volver a programas</a>
                <?php endif; ?>
            </div>
            <?php render_table($receivedRequests, 'tabla-recibidas', $user, true, $unreadRequestIds, 'abiertas'); ?>
        <?php endif; ?>

        <?php if ($view === 'asignadas'): ?>
            <div class="section-header">
                <div>
                    <div class="section-title">Asignadas a mi</div>
                    <div class="section-sub">Solicitudes que el jefe de tu programa te delego. Como <strong>responsable</strong> registras el avance, cambias el estado y reprogramas la fecha; como <strong>apoyo</strong> aportas comentarios y documentos.</div>
                </div>
            </div>
            <?php if (!$assignedRequests): ?>
                <div class="panel-empty"><i class="ti ti-mood-smile"></i>No tienes solicitudes asignadas por ahora.</div>
            <?php else: ?>
                <?php render_table($assignedRequests, 'tabla-asignadas', $user, true, $unreadRequestIds, 'abiertas'); ?>
            <?php endif; ?>
        <?php endif; ?>

        <?php if ($view === 'equipo'): ?>
            <?php if (!can_manage_own_team($user)): ?>
                <div class="alert error">Solo el jefe de un programa administra su equipo.</div>
            <?php else: ?>
                <div class="section-header">
                    <div>
                        <div class="section-title">Mi equipo · <?= e($user['programa'] ?? '') ?></div>
                        <div class="section-sub">Solo el personal de tu programa aparece al delegar una solicitud o asignar una tarea.</div>
                    </div>
                </div>

                <div class="team-page">
                    <section class="panel-card team-add-card">
                        <div class="panel-card-head">
                            <div>
                                <div class="panel-card-title"><i class="ti ti-user-plus"></i>Agregar a mi programa</div>
                                <div class="panel-card-sub">Personas de la plataforma que aun no tienen programa en este modulo.</div>
                            </div>
                        </div>
                        <?php if (!$teamCandidates): ?>
                            <p class="form-hint">Todas las personas con cuenta ya tienen un programa. Si alguien de otro programa debe pasar al tuyo, pidelo al administrador; si aun no tiene cuenta, solicita su alta abajo.</p>
                        <?php else: ?>
                            <form method="post" class="team-add-form"><?= csrf_field() ?>
                                <input type="hidden" name="action" value="agregar_miembro_equipo">
                                <div class="form-group user-search">
                                    <label class="form-label" for="agregar_usuario_buscar">Persona <span class="req">*</span></label>
                                    <input type="text" class="form-control" id="agregar_usuario_buscar" placeholder="Buscar por nombre o correo..." autocomplete="off"
                                           data-users="<?= e(json_encode(array_map(
                                               static fn(array $u): array => ['id' => (int) $u['id'], 'label' => $u['nombre'] . ' — ' . $u['correo'] . ((int) $u['tiene_modulo'] ? '' : ' (sin acceso al modulo)')],
                                               $teamCandidates
                                           ), JSON_UNESCAPED_UNICODE)) ?>">
                                    <input type="hidden" id="agregar_usuario_id" name="usuario_id" required>
                                    <div class="user-search-results" id="agregar_usuario_resultados" hidden></div>
                                    <div class="form-hint" id="agregar_usuario_hint">Escribe y elige de la lista. Si no tenia acceso al modulo, entra como colaborador.</div>
                                </div>
                                <div class="actions">
                                    <button class="btn-primary" type="submit" id="agregar_usuario_submit"><i class="ti ti-user-plus"></i>Agregar a <?= e($user['programa'] ?? 'mi programa') ?></button>
                                </div>
                            </form>
                        <?php endif; ?>

                        <?php if (altas_disponibles($pdo)): ?>
                            <?php $oldAlta = $error !== '' && ($_POST['action'] ?? '') === 'solicitar_alta_personal' ? $_POST : []; ?>
                            <details class="alta-request"<?= $oldAlta ? ' open' : '' ?>>
                                <summary><i class="ti ti-user-question"></i>¿La persona no aparece? <span>Solicitar alta de una cuenta nueva</span></summary>
                                <p class="form-hint">Solo el administrador crea cuentas en la plataforma. Envia los datos: cuando cree la cuenta con ese correo, la persona quedara en <b><?= e($user['programa'] ?? 'tu programa') ?></b> como colaborador y te avisaremos.</p>
                                <form method="post" class="alta-form"><?= csrf_field() ?>
                                    <input type="hidden" name="action" value="solicitar_alta_personal">
                                    <div class="nr-grid-2">
                                        <div class="form-group">
                                            <label class="form-label" for="alta_nombre">Nombre completo <span class="req">*</span></label>
                                            <input class="form-control" id="alta_nombre" name="nombre" maxlength="150" required value="<?= e((string) ($oldAlta['nombre'] ?? '')) ?>">
                                        </div>
                                        <div class="form-group">
                                            <label class="form-label" for="alta_correo">Correo institucional <span class="req">*</span></label>
                                            <input class="form-control" type="email" id="alta_correo" name="correo" maxlength="190" required placeholder="nombre@cengicana.org" value="<?= e((string) ($oldAlta['correo'] ?? '')) ?>">
                                        </div>
                                        <div class="form-group">
                                            <label class="form-label" for="alta_cargo">Cargo <small>(opcional)</small></label>
                                            <input class="form-control" id="alta_cargo" name="cargo" maxlength="150" value="<?= e((string) ($oldAlta['cargo'] ?? '')) ?>">
                                        </div>
                                        <div class="form-group">
                                            <label class="form-label" for="alta_nota">Nota para el administrador <small>(opcional)</small></label>
                                            <input class="form-control" id="alta_nota" name="nota" maxlength="500" placeholder="Ej.: ingresa el lunes como tecnico de campo" value="<?= e((string) ($oldAlta['nota'] ?? '')) ?>">
                                        </div>
                                    </div>
                                    <div class="actions">
                                        <button class="btn-primary" type="submit"><i class="ti ti-send"></i>Enviar al administrador</button>
                                    </div>
                                </form>
                            </details>
                        <?php endif; ?>

                        <?php if ($altasEquipo): ?>
                            <?php $estadosAlta = ['pendiente' => ['Esperando cuenta', 'ti-hourglass'], 'completada' => ['En tu equipo', 'ti-circle-check'], 'descartada' => ['Descartada', 'ti-circle-x'], 'cancelada' => ['Cancelada', 'ti-ban']]; ?>
                            <div class="alta-mine">
                                <div class="detail-label">Altas solicitadas</div>
                                <ul class="altas-list is-compact">
                                    <?php foreach (array_slice($altasEquipo, 0, 8) as $alta): ?>
                                        <?php [$estadoTexto, $estadoIcono] = $estadosAlta[$alta['estado']] ?? [$alta['estado'], 'ti-point']; ?>
                                        <li class="alta-item is-<?= e($alta['estado']) ?>">
                                            <div class="alta-info">
                                                <strong><?= e($alta['nombre']) ?></strong>
                                                <span><?= e($alta['correo']) ?> · <?= e(date('d/m/Y', strtotime((string) $alta['solicitado_en']))) ?></span>
                                                <?php if ($alta['estado'] === 'descartada' && $alta['motivo']): ?><span class="alta-note">Motivo: <?= e($alta['motivo']) ?></span><?php endif; ?>
                                            </div>
                                            <span class="alta-status is-<?= e($alta['estado']) ?>"><i class="ti <?= e($estadoIcono) ?>"></i><?= e($estadoTexto) ?></span>
                                            <?php if ($alta['estado'] === 'pendiente'): ?>
                                                <form method="post" onsubmit="return confirm('¿Cancelar el alta de <?= e(addslashes((string) $alta['nombre'])) ?>?');"><?= csrf_field() ?>
                                                    <input type="hidden" name="action" value="cancelar_alta_personal">
                                                    <input type="hidden" name="alta_id" value="<?= (int) $alta['id'] ?>">
                                                    <button type="submit" class="icon-action is-danger" title="Cancelar alta" aria-label="Cancelar alta"><i class="ti ti-x"></i></button>
                                                </form>
                                            <?php endif; ?>
                                        </li>
                                    <?php endforeach; ?>
                                </ul>
                            </div>
                        <?php endif; ?>
                    </section>

                    <section class="panel-card">
                        <div class="panel-card-head">
                            <div>
                                <div class="panel-card-title"><i class="ti ti-users-group"></i>Personal del programa <span class="count-pill"><?= count($teamStaff) ?></span></div>
                                <div class="panel-card-sub">Carga actual: solicitudes abiertas asignadas y tareas pendientes.</div>
                            </div>
                            <?php if (count($teamStaff) > 6): ?>
                                <input type="search" class="form-control team-filter" placeholder="Filtrar..." data-filter-list="#team-staff-list" aria-label="Filtrar personal">
                            <?php endif; ?>
                        </div>
                        <?php if (!$teamStaff): ?>
                            <p class="form-hint">Aun no hay personal en tu programa. Agrega a las personas de tu equipo para poder delegarles solicitudes.</p>
                        <?php else: ?>
                            <?php $maxCarga = max(1, ...array_map(static fn(array $p): int => (int) $p['abiertas'] + (int) $p['tareas'], $teamStaff)); ?>
                            <ul class="staff-list" id="team-staff-list">
                                <?php foreach ($teamStaff as $persona): ?>
                                    <?php
                                    $iniciales = '';
                                    foreach (array_slice(preg_split('/\s+/', trim((string) $persona['nombre']), -1, PREG_SPLIT_NO_EMPTY), 0, 2) as $parte) {
                                        $iniciales .= mb_strtoupper(mb_substr($parte, 0, 1, 'UTF-8'), 'UTF-8');
                                    }
                                    $carga = (int) $persona['abiertas'] + (int) $persona['tareas'];
                                    $esYo = (int) $persona['id'] === (int) $user['id'];
                                    $esJefe = in_array($persona['rol_modulo'], ['jefe', 'director', 'superadmin'], true);
                                    ?>
                                    <li class="staff-row" data-filter-text="<?= e(mb_strtolower($persona['nombre'] . ' ' . $persona['correo'], 'UTF-8')) ?>">
                                        <span class="team-avatar"><?= e($iniciales ?: '?') ?></span>
                                        <div class="staff-info">
                                            <strong><?= e($persona['nombre']) ?><?= $esYo ? ' <small>(tu)</small>' : '' ?></strong>
                                            <small><?= e($persona['correo']) ?></small>
                                        </div>
                                        <span class="role-badge role-<?= e($persona['rol_modulo']) ?>"><?= e($persona['nombre_rol'] ?: module_role_label($persona['rol_modulo'])) ?></span>
                                        <div class="staff-load" title="<?= e(staff_load_label($persona)) ?>">
                                            <span class="staff-load-bar"><span style="width: <?= (int) round(100 * $carga / $maxCarga) ?>%"></span></span>
                                            <small><?= e(staff_load_label($persona)) ?></small>
                                        </div>
                                        <div class="staff-actions">
                                            <?php if (!$esYo && !$esJefe): ?>
                                                <form method="post" onsubmit="return confirm('¿Quitar a <?= e(addslashes((string) $persona['nombre'])) ?> de tu programa? Conserva lo que ya tiene asignado.');"><?= csrf_field() ?>
                                                    <input type="hidden" name="action" value="quitar_miembro_equipo">
                                                    <input type="hidden" name="usuario_id" value="<?= (int) $persona['id'] ?>">
                                                    <button type="submit" class="btn-icon is-danger" title="Quitar de mi programa" aria-label="Quitar a <?= e($persona['nombre']) ?>"><i class="ti ti-user-minus"></i></button>
                                                </form>
                                            <?php endif; ?>
                                        </div>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                    </section>
                </div>
            <?php endif; ?>
        <?php endif; ?>

        <?php if ($view === 'usuarios'): ?>
            <?php if (!can_view_users($user)): ?>
                <div class="alert error">No tienes permiso para ver usuarios.</div>
            <?php else: ?>
                <?php $directionProgramId = find_program_id_by_name($programs, DIRECTOR_PROGRAM_NAME); ?>
                <div class="section-header">
                    <div>
                        <div class="section-title">Usuarios del modulo</div>
                        <div class="section-sub">Quien entra a Solicitudes internas, a que programa pertenece y que puede hacer.</div>
                    </div>
                </div>

                <?php if (can_manage_users($user)): ?>
                    <ol class="users-steps" aria-label="Como dar acceso a una persona">
                        <li>
                            <span class="users-step-num">1</span>
                            <div>
                                <strong>La persona existe en la plataforma</strong>
                                <span>Si aun no tiene cuenta, <a href="../login/usuarios/crear_usuario.php?scope=solicitudes">creala aqui</a>. Despues vuelve a esta pantalla.</span>
                            </div>
                        </li>
                        <li>
                            <span class="users-step-num">2</span>
                            <div>
                                <strong>Agregala al modulo con su programa y rol</strong>
                                <span>El programa decide de donde salen sus solicitudes y a quien se le pueden delegar.</span>
                            </div>
                        </li>
                        <li>
                            <span class="users-step-num">3</span>
                            <div>
                                <strong>Ajusta en la tabla cuando cambie algo</strong>
                                <span>Cambia programa o rol en su fila y pulsa <b>Guardar</b> en esa misma fila.</span>
                            </div>
                        </li>
                    </ol>
                <?php endif; ?>

                <?php if ($altasAdmin): ?>
                    <section class="altas-panel" aria-label="Altas de personal pendientes">
                        <div class="altas-panel-head">
                            <div>
                                <strong><i class="ti ti-user-plus"></i>Altas de personal pendientes <span class="count-pill"><?= count($altasAdmin) ?></span></strong>
                                <span>Los jefes pidieron estas cuentas para su equipo. Al crear la cuenta con ese correo, la persona queda sola en el programa como colaborador.</span>
                            </div>
                        </div>
                        <ul class="altas-list">
                            <?php foreach ($altasAdmin as $alta): ?>
                                <?php
                                $cuentaOtroPrograma = (int) ($alta['cuenta_id'] ?? 0) > 0 && (int) ($alta['cuenta_programa_id'] ?? 0) > 0 && (int) $alta['cuenta_programa_id'] !== (int) $alta['programa_id'];
                                $crearUrl = '../login/usuarios/crear_usuario.php?' . http_build_query(['scope' => 'solicitudes', 'nombre' => $alta['nombre'], 'correo' => $alta['correo']]);
                                ?>
                                <li class="alta-item">
                                    <span class="user-avatar"><?= e(mb_strtoupper(mb_substr((string) $alta['nombre'], 0, 1, 'UTF-8'), 'UTF-8')) ?></span>
                                    <div class="alta-info">
                                        <strong><?= e($alta['nombre']) ?></strong>
                                        <span><?= e($alta['correo']) ?><?= $alta['cargo'] ? ' · ' . e($alta['cargo']) : '' ?></span>
                                        <span class="alta-meta"><i class="ti ti-sitemap"></i><?= e($alta['programa']) ?> · pedida por <?= e($alta['solicitante'] ?? 'un jefe') ?> el <?= e(date('d/m/Y', strtotime((string) $alta['solicitado_en']))) ?></span>
                                        <?php if ($alta['nota']): ?><span class="alta-note">“<?= e($alta['nota']) ?>”</span><?php endif; ?>
                                        <?php if ($cuentaOtroPrograma): ?><span class="role-warning"><i class="ti ti-alert-triangle"></i>Ya tiene cuenta y esta en <?= e($alta['cuenta_programa']) ?>: cambialo de programa en la tabla o descarta el alta.</span><?php endif; ?>
                                    </div>
                                    <div class="alta-actions">
                                        <?php if (!$cuentaOtroPrograma): ?>
                                            <a class="btn-primary btn-sm" href="<?= e($crearUrl) ?>"><i class="ti ti-user-plus"></i>Crear cuenta</a>
                                        <?php endif; ?>
                                        <form method="post" onsubmit="var m = prompt('Motivo para descartar (se le enviara al jefe, opcional):', ''); if (m === null) return false; this.motivo.value = m;"><?= csrf_field() ?>
                                            <input type="hidden" name="action" value="descartar_alta_personal">
                                            <input type="hidden" name="alta_id" value="<?= (int) $alta['id'] ?>">
                                            <input type="hidden" name="motivo" value="">
                                            <button type="submit" class="btn-outline btn-sm">Descartar</button>
                                        </form>
                                    </div>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    </section>
                <?php endif; ?>

                <details class="roles-help">
                    <summary><i class="ti ti-help-circle"></i>¿Que puede hacer cada rol? <span>Ver descripcion de los roles</span></summary>
                    <section class="roles-legend" aria-label="Roles del modulo">
                        <div class="role-card role-card-colaborador">
                            <span class="role-badge role-colaborador"><i class="ti ti-user"></i>Colaborador (equipo del programa)</span>
                            <p>Es el personal de apoyo del programa. Crea solicitudes desde su programa y atiende las que su jefe le delega: las ve en <b>Asignadas a mi</b> con sus tareas.</p>
                            <p class="role-card-req"><i class="ti ti-checklist"></i>Necesita: un programa</p>
                        </div>
                        <div class="role-card role-card-jefe">
                            <span class="role-badge role-jefe"><i class="ti ti-user-star"></i>Jefe de programa</span>
                            <p>Recibe y gestiona las solicitudes que otros programas envian a <strong>su programa</strong>, las delega a su equipo y arma su personal en <b>Mi equipo</b>.</p>
                            <p class="role-card-req"><i class="ti ti-checklist"></i>Necesita: el programa que dirige</p>
                        </div>
                        <div class="role-card role-card-director">
                            <span class="role-badge role-director"><i class="ti ti-building-community"></i>Director</span>
                            <p>Ve todas las solicitudes entre programas en <strong>solo lectura</strong>; solo cambia el estado de las dirigidas a <?= e(DIRECTOR_PROGRAM_NAME) ?>.</p>
                            <p class="role-card-req"><i class="ti ti-checklist"></i>Necesita: el programa <?= e(DIRECTOR_PROGRAM_NAME) ?></p>
                        </div>
                        <div class="role-card role-card-superadmin">
                            <span class="role-badge role-superadmin"><i class="ti ti-shield-star"></i>Superadmin</span>
                            <p>Ve y gestiona todas las solicitudes, usuarios y programas. Se asigna solo desde la plataforma.</p>
                        </div>
                    </section>
                    <p class="roles-note">
                        <i class="ti ti-arrows-split"></i>
                        <b>Responsable</b> y <b>Apoyo</b> no son roles: el jefe los elige en cada solicitud al delegarla. El responsable da el seguimiento; el apoyo aporta comentarios y documentos.
                    </p>
                    <p class="roles-note">
                        <i class="ti ti-info-circle"></i>
                        El rol que eliges aqui solo cambia su acceso a Solicitudes internas; sus roles en otros modulos no se tocan.
                        <?php if (is_superadmin($user)): ?>
                            Puedes ajustar los permisos de cada rol en <a href="../login/roles/roles.php">Gestion de roles</a>.
                        <?php endif; ?>
                    </p>
                </details>

                <?php if (can_manage_users($user) && !$availableUsers): ?>
                    <div class="users-empty-add">
                        <span class="users-empty-add-icon"><i class="ti ti-user-check"></i></span>
                        <div class="users-empty-add-copy">
                            <strong>Todos los usuarios de la plataforma ya estan en este modulo</strong>
                            <span>Para agregar a otra persona, primero creala en la plataforma; despues aparecera aqui para asignarle su programa y su rol. Para cambiar a alguien que ya esta, usa la tabla de abajo.</span>
                        </div>
                        <a class="btn-primary" href="../login/usuarios/crear_usuario.php?scope=solicitudes"><i class="ti ti-user-plus"></i>Crear usuario nuevo</a>
                    </div>
                <?php elseif (can_manage_users($user)): ?>
                    <form class="form-card add-user-card" method="post" id="agregar_usuario_form" data-direction-program="<?= (int) $directionProgramId ?>"><?= csrf_field() ?>
                        <input type="hidden" name="action" value="agregar_usuario_modulo">
                        <div class="add-user-head">
                            <strong><i class="ti ti-user-plus"></i>Agregar una persona al modulo</strong>
                            <span><?= count($availableUsers) ?> persona<?= count($availableUsers) === 1 ? '' : 's' ?> de la plataforma aun no tiene<?= count($availableUsers) === 1 ? '' : 'n' ?> acceso.</span>
                        </div>
                        <div class="add-user-grid">
                            <div class="form-group user-search">
                                <label class="form-label" for="agregar_usuario_buscar"><span class="field-step">1</span>Persona <span class="req">*</span></label>
                                <input
                                    type="text"
                                    class="form-control"
                                    id="agregar_usuario_buscar"
                                    placeholder="Buscar por nombre o correo..."
                                    autocomplete="off"
                                    data-users="<?= e(json_encode(array_map(
                                        static fn(array $u): array => ['id' => (int) $u['id'], 'label' => $u['nombre'] . ' — ' . $u['correo']],
                                        $availableUsers
                                    ), JSON_UNESCAPED_UNICODE)) ?>"
                                >
                                <input type="hidden" id="agregar_usuario_id" name="usuario_id" required>
                                <div class="user-search-results" id="agregar_usuario_resultados" hidden></div>
                                <div class="form-hint" id="agregar_usuario_hint">Escribe y elige de la lista. ¿No aparece? <a href="../login/usuarios/crear_usuario.php?scope=solicitudes">Crear usuario nuevo</a>.</div>
                            </div>
                            <div class="form-group">
                                <label class="form-label" for="agregar_usuario_rol"><span class="field-step">2</span>Rol <?php if ($assignableRoles): ?><span class="req">*</span><?php endif; ?></label>
                                <select class="form-control" id="agregar_usuario_rol" name="rol_id" <?= $assignableRoles ? 'required' : '' ?>>
                                    <option value=""><?= $assignableRoles ? 'Elige que podra hacer...' : 'Mantener su rol actual' ?></option>
                                    <?php foreach ($assignableRoles as $roleId => $roleInfo): ?>
                                        <option value="<?= (int) $roleId ?>" data-kind="<?= e($roleInfo['modulo']) ?>"><?= e($roleInfo['nombre']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <div class="form-hint" data-role-hint>Colaborador crea solicitudes; jefe gestiona las que llegan a su programa.</div>
                            </div>
                            <div class="form-group">
                                <label class="form-label" for="agregar_usuario_programa"><span class="field-step">3</span>Programa</label>
                                <select class="form-control" id="agregar_usuario_programa" name="programa_id">
                                    <option value="">Sin programa</option>
                                    <?php foreach ($programs as $program): ?>
                                        <option value="<?= (int) $program['id'] ?>"><?= e($program['nombre']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <div class="form-hint" data-program-hint>Sin programa no puede crear solicitudes ni recibir delegaciones.</div>
                            </div>
                        </div>
                        <div class="add-user-foot">
                            <p class="add-user-summary" data-add-summary aria-live="polite">Elige la persona, su rol y su programa.</p>
                            <button class="btn-primary" type="submit" id="agregar_usuario_submit"><i class="ti ti-user-plus"></i>Agregar al modulo</button>
                        </div>
                    </form>
                <?php endif; ?>

                <?php
                // Resumen por programa: personas, jefe(s) y carga; es lo que despues
                // aparece al delegar solicitudes y tareas (solo personal del programa).
                $userLoads = staff_loads($pdo);
                $usersPerProgram = [];
                $programHeads = [];
                $programLoad = [];
                foreach ($users as $userItem) {
                    $pid = (int) ($userItem['programa_id'] ?? 0);
                    $usersPerProgram[$pid] = ($usersPerProgram[$pid] ?? 0) + 1;
                    $carga = $userLoads[(int) $userItem['id']] ?? [];
                    $programLoad[$pid] = ($programLoad[$pid] ?? 0) + (int) ($carga['abiertas'] ?? 0) + (int) ($carga['tareas'] ?? 0);
                    if ($pid > 0 && in_array(module_role($userItem), ['jefe', 'director'], true)) {
                        $programHeads[$pid][] = $userItem['nombre'];
                    }
                }
                $programsWithoutHead = array_filter($programs, static fn(array $p): bool => empty($programHeads[(int) $p['id']]));
                ?>
                <section class="program-summary" aria-label="Personal por programa">
                    <div class="program-summary-head">
                        <div>
                            <strong><i class="ti ti-sitemap"></i>Personal por programa</strong>
                            <span>Al delegar una solicitud o asignar una tarea solo aparece el personal de su programa. Cada jefe completa el suyo en <b>Mi equipo</b>.</span>
                        </div>
                        <?php if ($programsWithoutHead): ?>
                            <span class="program-summary-warn"><i class="ti ti-alert-triangle"></i><?= count($programsWithoutHead) ?> programa<?= count($programsWithoutHead) === 1 ? '' : 's' ?> sin jefe: nadie puede delegar sus solicitudes</span>
                        <?php endif; ?>
                    </div>
                    <div class="program-summary-grid">
                        <?php foreach ($programs as $program): ?>
                            <?php $pid = (int) $program['id']; $sinJefe = empty($programHeads[$pid]); ?>
                            <button type="button" class="program-chip<?= $sinJefe ? ' is-warn' : '' ?>" data-program-pick="<?= $pid ?>" title="Ver el personal de <?= e($program['nombre']) ?>">
                                <span class="program-chip-name"><?= e($program['nombre']) ?></span>
                                <span class="program-chip-head"><i class="ti ti-<?= $sinJefe ? 'user-exclamation' : 'user-star' ?>"></i><?= $sinJefe ? 'Sin jefe asignado' : e(implode(', ', $programHeads[$pid])) ?></span>
                                <span class="program-chip-stats">
                                    <span><i class="ti ti-users"></i><?= (int) ($usersPerProgram[$pid] ?? 0) ?></span>
                                    <span title="Solicitudes abiertas y tareas pendientes asignadas"><i class="ti ti-briefcase"></i><?= (int) ($programLoad[$pid] ?? 0) ?></span>
                                </span>
                            </button>
                        <?php endforeach; ?>
                        <?php if (!empty($usersPerProgram[0])): ?>
                            <button type="button" class="program-chip is-none" data-program-pick="0" title="Usuarios sin programa: no se les puede delegar nada">
                                <span class="program-chip-name">Sin programa</span>
                                <span class="program-chip-head"><i class="ti ti-user-question"></i>No pueden recibir solicitudes ni tareas</span>
                                <span class="program-chip-stats"><span><i class="ti ti-users"></i><?= (int) $usersPerProgram[0] ?></span></span>
                            </button>
                        <?php endif; ?>
                    </div>
                </section>

                <?php
                // Quien necesita atencion: sin rol en el modulo o sin programa (los superadmin no cuentan).
                $attentionOf = static function (array $u): string {
                    $rol = module_role($u);
                    if ($rol === 'superadmin') return '';
                    if ($rol === 'ninguno') return 'Sin rol en este modulo: no puede crear ni ver solicitudes';
                    if (empty($u['programa_id'])) return 'Sin programa: no puede crear solicitudes ni recibir delegaciones';
                    return '';
                };
                $attentionCount = count(array_filter($users, static fn(array $u): bool => $attentionOf($u) !== ''));
                $userInitialsOf = static function (string $nombre): string {
                    $out = '';
                    foreach (array_slice(preg_split('/\s+/', trim($nombre), -1, PREG_SPLIT_NO_EMPTY), 0, 2) as $parte) {
                        $out .= mb_strtoupper(mb_substr($parte, 0, 1, 'UTF-8'), 'UTF-8');
                    }
                    return $out !== '' ? $out : '?';
                };
                ?>
                <div class="users-toolbar">
                    <div class="users-search">
                        <i class="ti ti-search"></i>
                        <input type="search" class="form-control" placeholder="Buscar por nombre o correo..." data-filter-list="#users-table-body" aria-label="Buscar usuario">
                    </div>
                    <select class="form-control" data-filter-program="#users-table-body" aria-label="Filtrar por programa">
                        <option value="">Todos los programas (<?= count($users) ?>)</option>
                        <?php foreach ($programs as $program): ?>
                            <option value="<?= (int) $program['id'] ?>"><?= e($program['nombre']) ?> (<?= (int) ($usersPerProgram[(int) $program['id']] ?? 0) ?>)</option>
                        <?php endforeach; ?>
                        <option value="0">Sin programa (<?= (int) ($usersPerProgram[0] ?? 0) ?>)</option>
                    </select>
                    <?php if ($attentionCount > 0): ?>
                        <button type="button" class="users-attention-toggle" data-filter-attention="#users-table-body" aria-pressed="false">
                            <i class="ti ti-alert-triangle"></i>Por completar <span><?= $attentionCount ?></span>
                        </button>
                    <?php endif; ?>
                    <span class="users-count" data-filter-count="#users-table-body"><?= count($users) ?> usuario<?= count($users) === 1 ? '' : 's' ?></span>
                </div>

                <div class="table-card users-table-card">
                    <div class="table-wrap">
                        <table class="users-table">
                            <thead>
                            <tr>
                                <th>Persona</th>
                                <th>Programa</th>
                                <th>Rol en Solicitudes</th>
                                <th>Carga</th>
                                <?php if (can_manage_users($user)): ?><th class="users-col-actions"><span class="sr-only">Acciones</span></th><?php endif; ?>
                            </tr>
                            </thead>
                            <tbody id="users-table-body" data-direction-program="<?= (int) $directionProgramId ?>">
                            <?php if (!$users): ?>
                                <tr><td colspan="<?= can_manage_users($user) ? 5 : 4 ?>">No hay usuarios para mostrar.</td></tr>
                            <?php endif; ?>
                            <tr class="users-no-results" data-filter-empty hidden><td colspan="<?= can_manage_users($user) ? 5 : 4 ?>"><i class="ti ti-user-search"></i>Ningun usuario coincide con el filtro.</td></tr>
                            <?php foreach ($users as $userItem): ?>
                                <?php
                                $formId = 'usuario-programa-form-' . (int) $userItem['id'];
                                $itemRole = module_role($userItem);
                                $attention = $attentionOf($userItem);
                                $esYo = (int) $userItem['id'] === (int) $user['id'];
                                ?>
                                <tr data-filter-text="<?= e(mb_strtolower($userItem['nombre'] . ' ' . $userItem['correo'] . ' ' . ($userItem['ingenio'] ?? ''), 'UTF-8')) ?>" data-program="<?= (int) ($userItem['programa_id'] ?? 0) ?>" data-attention="<?= $attention !== '' ? '1' : '0' ?>" class="<?= $attention !== '' ? 'needs-attention' : '' ?>">
                                    <td>
                                        <?php if (can_manage_users($user)): ?><form id="<?= e($formId) ?>" method="post"><?= csrf_field() ?></form><?php endif; ?>
                                        <div class="user-cell">
                                            <span class="user-avatar role-<?= e($itemRole) ?>"><?= e($userInitialsOf((string) $userItem['nombre'])) ?></span>
                                            <div class="user-cell-text">
                                                <strong><?= e($userItem['nombre']) ?><?php if ($esYo): ?> <span class="user-you">Tu</span><?php endif; ?></strong>
                                                <span class="user-mail"><?= e($userItem['correo']) ?></span>
                                                <span class="user-org"><i class="ti ti-building-factory-2"></i><?= e($userItem['ingenio'] ?: 'Sin ingenio') ?></span>
                                            </div>
                                        </div>
                                    </td>
                                    <td>
                                        <?php if (can_manage_users($user)): ?>
                                            <input form="<?= e($formId) ?>" type="hidden" name="action" value="actualizar_programa_usuario">
                                            <input form="<?= e($formId) ?>" type="hidden" name="usuario_id" value="<?= (int) $userItem['id'] ?>">
                                            <select form="<?= e($formId) ?>" class="form-control table-input user-program-select<?= empty($userItem['programa_id']) && $itemRole !== 'superadmin' ? ' is-missing' : '' ?>" name="programa_id" data-original="<?= (int) ($userItem['programa_id'] ?? 0) ?: '' ?>">
                                                <option value="">Sin programa</option>
                                                <?php foreach ($programs as $program): ?>
                                                    <option value="<?= (int) $program['id'] ?>" <?= (int) ($userItem['programa_id'] ?? 0) === (int) $program['id'] ? 'selected' : '' ?>>
                                                        <?= e($program['nombre']) ?>
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                        <?php else: ?>
                                            <?= e($userItem['programa'] ?: 'Sin programa') ?>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($itemRole === 'superadmin' || !can_manage_users($user)): ?>
                                            <span class="role-badge role-<?= e($itemRole) ?>"><i class="ti ti-<?= $itemRole === 'superadmin' ? 'shield-star' : 'user' ?>"></i><?= e($itemRole === 'superadmin' ? 'Superadmin' : ($userItem['nombre_rol'] ?: 'Sin rol')) ?></span>
                                            <?php if ($itemRole === 'superadmin'): ?><div class="role-sub">Acceso total al modulo</div><?php endif; ?>
                                        <?php else: ?>
                                            <?php
                                            $currentRoleId = (int) $userItem['rol_id'];
                                            $roleAssignable = isset($assignableRoles[$currentRoleId]);
                                            // Rol que no se asigna desde aqui pero que si da permisos (p. ej. un rol de plataforma amplio).
                                            $roleExternal = !$roleAssignable && $itemRole !== 'ninguno';
                                            ?>
                                            <select form="<?= e($formId) ?>" class="form-control table-input user-program-select user-role-select<?= $roleAssignable || $roleExternal ? '' : ' is-missing' ?>" name="rol_id" data-original="<?= $roleAssignable ? $currentRoleId : '' ?>" title="<?= $roleExternal ? e('Rol de la plataforma: se cambia en Administracion > Usuarios') : '' ?>">
                                                <?php if (!$roleAssignable): ?>
                                                    <option value="" selected><?= $roleExternal ? e($userItem['nombre_rol'] . ' (plataforma)') : 'Asignar rol...' ?></option>
                                                <?php endif; ?>
                                                <?php foreach ($assignableRoles as $roleId => $roleInfo): ?>
                                                    <option value="<?= (int) $roleId ?>" data-kind="<?= e($roleInfo['modulo']) ?>" <?= $roleId === $currentRoleId ? 'selected' : '' ?>><?= e($roleInfo['nombre']) ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                            <?php if ($attention !== ''): ?>
                                                <div class="role-warning"><i class="ti ti-alert-triangle"></i><?= e($attention) ?></div>
                                            <?php endif; ?>
                                            <?php if ($itemRole === 'ninguno' && $userItem['nombre_rol']): ?>
                                                <div class="role-sub">Rol en la plataforma: <?= e($userItem['nombre_rol']) ?></div>
                                            <?php endif; ?>
                                            <div class="role-warning" data-row-hint hidden></div>
                                        <?php endif; ?>
                                    </td>
                                    <?php $cargaUsuario = $userLoads[(int) $userItem['id']] ?? []; ?>
                                    <td>
                                        <?php if ($cargaUsuario && ((int) ($cargaUsuario['abiertas'] ?? 0) + (int) ($cargaUsuario['tareas'] ?? 0)) > 0): ?>
                                            <span class="load-pill" title="Solicitudes abiertas y tareas pendientes asignadas"><i class="ti ti-briefcase"></i><?= e(staff_load_label($cargaUsuario)) ?></span>
                                        <?php else: ?>
                                            <span class="load-pill is-empty">Libre</span>
                                        <?php endif; ?>
                                    </td>
                                    <?php if (can_manage_users($user)): ?>
                                        <td class="users-col-actions">
                                            <div class="users-actions">
                                                <div class="row-save" data-row-save hidden>
                                                    <button form="<?= e($formId) ?>" class="btn-row-save" type="submit"><i class="ti ti-device-floppy"></i>Guardar</button>
                                                    <button type="button" class="btn-row-undo" data-row-undo title="Deshacer el cambio" aria-label="Deshacer el cambio"><i class="ti ti-arrow-back-up"></i></button>
                                                </div>
                                                <a class="icon-action" href="../login/usuarios/editar_usuario.php?id=<?= (int) $userItem['id'] ?>&scope=solicitudes" title="Editar datos del usuario" aria-label="Editar a <?= e($userItem['nombre']) ?>"><i class="ti ti-pencil"></i></a>
                                                <?php if ($itemRole !== 'superadmin' && !$esYo): ?>
                                                    <a class="icon-action is-danger" href="../login/usuarios/eliminar_usuario.php?id=<?= (int) $userItem['id'] ?>&scope=solicitudes" title="Quitar del modulo o eliminar (pide confirmacion)" aria-label="Quitar a <?= e($userItem['nombre']) ?>"><i class="ti ti-user-minus"></i></a>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                    <?php endif; ?>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            <?php endif; ?>
        <?php endif; ?>

        <?php if ($view === 'programas'): ?>
            <?php if (!can_view_programs($user)): ?>
                <div class="alert error">No tienes permiso para ver programas.</div>
            <?php else: ?>
                <?php
                $canManagePrograms = can_manage_programs($user);
                $usageTotals = ['usuarios' => 0, 'solicitudes' => 0];
                foreach ($programUsage as $usage) {
                    $usageTotals['usuarios'] += (int) $usage['usuarios'];
                    $usageTotals['solicitudes'] += (int) $usage['recibidas'];
                }
                ?>
                <div class="programs-head">
                    <div>
                        <div class="section-title">Programas y direcciones</div>
                        <div class="programs-summary">
                            <span><i class="ti ti-building"></i><strong><?= count($programs) ?></strong> programas</span>
                            <span><i class="ti ti-users"></i><strong><?= $usageTotals['usuarios'] ?></strong> usuarios asignados</span>
                            <span><i class="ti ti-files"></i><strong><?= $usageTotals['solicitudes'] ?></strong> solicitudes recibidas</span>
                        </div>
                    </div>
                </div>

                <div class="programs-toolbar">
                    <label class="programs-search">
                        <i class="ti ti-search"></i>
                        <input type="search" id="buscar-programas" placeholder="Buscar programa..." oninput="filterPrograms('buscar-programas', 'lista-programas')">
                    </label>
                    <?php if ($canManagePrograms): ?>
                        <form class="programs-create" method="post"><?= csrf_field() ?>
                            <input type="hidden" name="action" value="crear_programa">
                            <input class="form-control" name="nombre" placeholder="Nombre del nuevo programa" aria-label="Nombre del nuevo programa" required>
                            <button class="btn-primary" type="submit"><i class="ti ti-plus"></i>Crear</button>
                        </form>
                    <?php endif; ?>
                </div>

                <section class="program-list<?= $canManagePrograms ? ' can-manage' : '' ?>" id="lista-programas">
                    <div class="program-list-head" aria-hidden="true">
                        <span>Programa</span>
                        <span>Usuarios</span>
                        <span>Enviadas</span>
                        <span>Recibidas</span>
                        <?php if ($canManagePrograms): ?><span></span><?php endif; ?>
                    </div>
                    <?php foreach ($programs as $program): ?>
                        <?php
                        $programId = (int) $program['id'];
                        $programFormId = 'programa-form-' . $programId;
                        $usage = $programUsage[$programId] ?? ['usuarios' => 0, 'enviadas' => 0, 'recibidas' => 0];
                        $inUse = ((int) $usage['usuarios'] + (int) $usage['enviadas'] + (int) $usage['recibidas']) > 0;
                        ?>
                        <article class="program-admin-card program-row" data-name="<?= e(mb_strtolower($program['nombre'], 'UTF-8')) ?>">
                            <div class="program-row-name">
                                <span class="program-admin-icon"><i class="ti ti-building"></i></span>
                                <?php if ($canManagePrograms): ?>
                                    <form id="<?= e($programFormId) ?>" class="program-admin-form" method="post"><?= csrf_field() ?>
                                        <input type="hidden" name="action" value="actualizar_programa">
                                        <input type="hidden" name="programa_id" value="<?= $programId ?>">
                                        <input class="program-admin-name" name="nombre" value="<?= e($program['nombre']) ?>" data-original="<?= e($program['nombre']) ?>" aria-label="Nombre del programa" title="Haz clic para editar el nombre" required>
                                    </form>
                                <?php else: ?>
                                    <div class="program-admin-title"><?= e($program['nombre']) ?></div>
                                <?php endif; ?>
                            </div>
                            <span class="program-row-stat<?= (int) $usage['usuarios'] === 0 ? ' is-zero' : '' ?>" data-label="Usuarios"><i class="ti ti-users"></i><?= (int) $usage['usuarios'] ?></span>
                            <span class="program-row-stat<?= (int) $usage['enviadas'] === 0 ? ' is-zero' : '' ?>" data-label="Enviadas"><i class="ti ti-send"></i><?= (int) $usage['enviadas'] ?></span>
                            <a class="program-row-stat program-row-link<?= (int) $usage['recibidas'] === 0 ? ' is-zero' : '' ?>" data-label="Recibidas" href="index.php?view=recibidas&programa_destino=<?= $programId ?>" title="Ver solicitudes recibidas"><i class="ti ti-inbox"></i><?= (int) $usage['recibidas'] ?></a>
                            <?php if ($canManagePrograms): ?>
                                <div class="program-admin-actions">
                                    <button form="<?= e($programFormId) ?>" class="icon-btn icon-btn-save" type="submit" title="Guardar cambios" aria-label="Guardar cambios"><i class="ti ti-check"></i></button>
                                    <form method="post" onsubmit="return confirm('Se eliminara este programa. Continuar?');"><?= csrf_field() ?>
                                        <input type="hidden" name="action" value="eliminar_programa">
                                        <input type="hidden" name="programa_id" value="<?= $programId ?>">
                                        <button class="icon-btn icon-btn-danger" type="submit"
                                            <?= $inUse ? 'disabled title="No se puede eliminar: tiene usuarios o solicitudes relacionadas"' : 'title="Eliminar programa"' ?>
                                            aria-label="Eliminar programa"><i class="ti ti-trash"></i></button>
                                    </form>
                                </div>
                            <?php endif; ?>
                        </article>
                    <?php endforeach; ?>
                </section>
                <div class="panel-empty hidden" id="lista-programas-vacio"><i class="ti ti-search-off"></i>Ningun programa coincide con la busqueda.</div>
                <?php if (!$programs): ?>
                    <div class="panel-empty"><i class="ti ti-building-off"></i>No hay programas registrados.</div>
                <?php endif; ?>
            <?php endif; ?>
        <?php endif; ?>

        <?php if ($view === 'buzon'): ?>
            <?php if (!can_view_ideas($user)): ?>
                <div class="alert error">No tienes permiso para ver el buzon de ideas.</div>
            <?php else: ?>
                <?php $canManageIdeas = can_manage_ideas($user); ?>
                <div class="section-header">
                    <div>
                        <div class="section-title">Buzon de ideas</div>
                        <div class="section-sub">Cualquier persona con el link puede enviar ideas, sin iniciar sesion.</div>
                    </div>
                    <a class="btn-outline" href="buzon.php" target="_blank" rel="noopener"><i class="ti ti-external-link"></i>Abrir formulario</a>
                </div>

                <div class="buzon-link card">
                    <span class="buzon-link-icon"><i class="ti ti-link"></i></span>
                    <div class="buzon-link-copy">
                        <strong>Link publico del formulario</strong>
                        <input class="form-control" id="buzon-url" value="<?= e($buzonPublicUrl) ?>" readonly aria-label="Link publico del buzon de ideas" onclick="this.select()">
                    </div>
                    <button type="button" class="btn-primary" onclick="copyBuzonLink(this)"><i class="ti ti-copy"></i>Copiar link</button>
                </div>

                <div class="filters">
                    <div class="search-box"><input class="form-control" id="buscar-ideas" oninput="filterIdeas()" placeholder="Buscar idea..."></div>
                    <button class="filter-chip active" data-estado="todas" onclick="setIdeaFilter(this)">Todas (<?= count($ideas) ?>)</button>
                    <?php foreach (BUZON_ESTADOS as $estadoKey => $estadoLabel): ?>
                        <button class="filter-chip" data-estado="<?= e($estadoKey) ?>" onclick="setIdeaFilter(this)"><?= e($estadoLabel) ?> (<?= (int) $ideaCounts[$estadoKey] ?>)</button>
                    <?php endforeach; ?>
                    <label class="idea-sort">Ordenar
                        <select class="form-control" id="ordenar-ideas" onchange="sortIdeas(this.value)">
                            <option value="recientes">Mas recientes</option>
                            <option value="puntaje">Mayor puntaje</option>
                        </select>
                    </label>
                </div>

                <section class="idea-list" id="lista-ideas">
                    <?php foreach ($ideas as $idea): ?>
                        <?php
                        $ideaId = (int) $idea['id'];
                        $cardRevision = $ideaRevisions[$ideaId] ?? null;
                        $cardPuedeAnalizar = can_edit_idea_review($user, isset($ideasAsignadas[$ideaId]) ? [(int) $user['id']] : []);
                        $cardPuedeAprobar = can_approve_ideas($user);
                        $cardPuedeNotificar = (can_manage_ideas($user) || $cardPuedeAprobar)
                            && in_array($idea['estado'], ['aprobada', 'rechazada', 'archivada'], true)
                            && idea_correo_remitente($idea) !== '';
                        $cardPuntaje = $cardRevision && $cardRevision['pond_puntaje'] !== null ? (float) $cardRevision['pond_puntaje'] : null;
                        ?>
                        <article class="idea-card card" id="idea-<?= $ideaId ?>" data-estado="<?= e($idea['estado']) ?>" data-puntaje="<?= $cardPuntaje ?? -1 ?>" data-orden="<?= $ideaId ?>">
                            <header class="idea-card-head">
                                <div>
                                    <div class="idea-card-title">
                                        <strong>#<?= $ideaId ?></strong>
                                        <?= e($idea['area']) ?><?= $idea['area_otra'] ? ': ' . e($idea['area_otra']) : '' ?>
                                    </div>
                                    <div class="idea-card-meta">
                                        <span><i class="ti ti-calendar"></i><?= e(date('d/m/Y H:i', strtotime((string) $idea['creado_en']))) ?></span>
                                        <?php if ((int) $idea['anonimo'] === 1): ?>
                                            <span><i class="ti ti-user-off"></i>Anonimo</span>
                                        <?php else: ?>
                                            <span><i class="ti ti-user"></i><?= e($idea['nombre'] ?: 'Sin nombre') ?></span>
                                            <?php if ($idea['correo']): ?>
                                                <span><i class="ti ti-mail"></i><a href="mailto:<?= e($idea['correo']) ?>"><?= e($idea['correo']) ?></a></span>
                                            <?php endif; ?>
                                        <?php endif; ?>
                                    </div>
                                </div>
                                <?= badge_idea_estado($idea['estado']) ?>
                            </header>
                            <?php $cardConPropuesta = (int) ($idea['tiene_propuesta'] ?? 1) === 1; ?>
                            <p class="idea-card-preview"><?php if (!$cardConPropuesta): ?><span class="idea-tag-reporte" title="Solo reportó la situación, sin propuesta">Solo reporte</span> <?php endif; ?><?= e($cardConPropuesta ? $idea['propuesta'] : $idea['situacion']) ?></p>
                            <details class="idea-card-expand">
                                <summary><?= $cardConPropuesta ? 'Ver propuesta completa' : 'Ver reporte completo' ?></summary>
                            <dl class="idea-card-body">
                                <dt>Situacion o problema</dt>
                                <dd><?= nl2br(e($idea['situacion'])) ?></dd>
                                <?php if ($cardConPropuesta): ?>
                                    <dt>Propuesta de mejora</dt>
                                    <dd><?= nl2br(e($idea['propuesta'])) ?></dd>
                                    <dt>Beneficio esperado</dt>
                                    <dd><?= nl2br(e($idea['beneficio'])) ?></dd>
                                <?php else: ?>
                                    <dt>Propuesta de mejora</dt>
                                    <dd class="idea-sin-propuesta">Sin propuesta: solo reportó la situación.</dd>
                                <?php endif; ?>
                            </dl>
                            </details>
                            <?php [$avanceLleno, $avanceTotal] = idea_revision_avance($cardRevision, (string) $idea['responsables'] !== ''); ?>
                            <footer class="idea-card-foot">
                                <?php if ($cardAdjunto = idea_adjunto($idea)): ?>
                                    <?php if ($cardAdjunto[0]): ?>
                                        <a class="idea-photo" href="buzon_foto.php?id=<?= $ideaId ?>" target="_blank" rel="noopener">
                                            <img src="buzon_foto.php?id=<?= $ideaId ?>" alt="Foto adjunta a la idea #<?= $ideaId ?>" loading="lazy">
                                        </a>
                                    <?php else: ?>
                                        <a class="idea-file is-compact" href="buzon_foto.php?id=<?= $ideaId ?>" target="_blank" rel="noopener" title="<?= e($cardAdjunto[1]) ?>"><i class="ti <?= e($cardAdjunto[2]) ?>"></i></a>
                                    <?php endif; ?>
                                <?php endif; ?>
                                <div class="idea-follow-summary">
                                    <?= badge_idea_puntaje($cardPuntaje) ?>
                                    <span title="Avance del analisis"><i class="ti ti-checklist"></i>Analisis <?= $avanceLleno ?>/<?= $avanceTotal ?></span>
                                    <span><i class="ti ti-users"></i><?= $idea['responsables'] ? e($idea['responsables']) : 'Sin responsables' ?></span>
                                    <?php if (idea_correo_remitente($idea) === ''): ?>
                                        <span title="No se le puede avisar por correo"><i class="ti ti-mail-off"></i>Sin aviso</span>
                                    <?php endif; ?>
                                    <?php if ((int) ($cardRevision['requiere_analisis'] ?? 0) === 1): ?>
                                        <span class="idea-flag"><i class="ti ti-microscope"></i>Requiere analisis</span>
                                    <?php endif; ?>
                                </div>
                                <div class="idea-actions">
                                    <?php if ($cardPuedeAnalizar): ?>
                                        <a class="btn-outline btn-sm" href="index.php?view=idea&id=<?= $ideaId ?>#paso-analisis">Análisis</a>
                                    <?php endif; ?>
                                    <?php if ($cardPuedeAprobar): ?>
                                        <a class="btn-outline btn-sm" href="index.php?view=idea&id=<?= $ideaId ?>#paso-decision">Aprobación</a>
                                    <?php endif; ?>
                                    <?php if ($cardPuedeNotificar): ?>
                                        <a class="btn-outline btn-sm" href="index.php?view=idea&id=<?= $ideaId ?>#paso-notificacion">Notificación</a>
                                    <?php endif; ?>
                                    <a class="btn-primary btn-sm" href="index.php?view=idea&id=<?= $ideaId ?>">Ver detalle</a>
                                    <?php if (can_delete_records($user)): ?>
                                        <form method="post" class="inline-form" data-confirm="¿Eliminar la idea #<?= $ideaId ?>? Se borran también su análisis, historial y adjunto. No se puede deshacer."><?= csrf_field() ?>
                                            <input type="hidden" name="action" value="eliminar_idea">
                                            <input type="hidden" name="id" value="<?= $ideaId ?>">
                                            <button type="submit" class="icon-action is-danger" title="Eliminar idea (solo administradores)" aria-label="Eliminar idea #<?= $ideaId ?>"><i class="ti ti-trash"></i></button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </footer>
                        </article>
                    <?php endforeach; ?>
                </section>
                <div class="panel-empty hidden" id="lista-ideas-vacio"><i class="ti ti-search-off"></i>Ninguna idea coincide con el filtro.</div>
                <?php if (!$ideas): ?>
                    <div class="panel-empty"><i class="ti ti-bulb-off"></i>Todavia no se han recibido ideas. Comparte el link del formulario.</div>
                <?php endif; ?>
            <?php endif; ?>
        <?php endif; ?>

        <?php if ($view === 'idea'): ?>
            <?php if (!can_view_ideas($user)): ?>
                <div class="alert error">No tienes permiso para ver el buzon de ideas.</div>
            <?php elseif (!$ideaDetail): ?>
                <div class="alert error">No se encontro la idea.</div>
                <a class="btn-outline" href="index.php?view=buzon">Volver al buzon</a>
            <?php else: ?>
                <?php require __DIR__ . '/includes/idea-seguimiento.php'; ?>
            <?php endif; ?>
        <?php endif; ?>

        <?php if ($view === 'correos'): ?>
            <?php if (!can_manage_mail_settings($user)): ?>
                <div class="alert error">No tienes permiso para configurar los correos.</div>
            <?php else: ?>
                <?php
                $mailSender = mail_smtp_sender();
                $progressStatuses = explode(',', $mailSettings['avance_estados']);
                $mailOn = $mailSettings['activo'] === '1' && mail_env_enabled();
                $copyList = parse_mail_list($mailSettings['correos_copia']);
                $previewKey = isset($mailPreviews[$_GET['plantilla'] ?? '']) ? (string) $_GET['plantilla'] : 'nueva';
                $logFailed = count(array_filter($mailLog, static fn(array $r): bool => $r['estado'] !== 'enviado'));
                ?>
                <div class="section-header">
                    <div>
                        <div class="section-title">Avisos por correo</div>
                        <div class="section-sub">Quién recibe un correo, cómo se ve y qué se ha enviado.</div>
                    </div>
                </div>

                <div class="mail-kpis">
                    <div class="mail-kpi <?= $mailSender !== '' ? 'is-ok' : 'is-bad' ?>">
                        <i class="ti <?= $mailSender !== '' ? 'ti-server-2' : 'ti-alert-triangle' ?>"></i>
                        <div><span>Servidor SMTP</span><strong><?= $mailSender !== '' ? 'Listo' : 'Sin configurar' ?></strong>
                            <small><?= $mailSender !== '' ? e($mailSender) : 'Administración › Correo (SMTP) del portal' ?></small></div>
                    </div>
                    <div class="mail-kpi <?= $mailOn ? 'is-ok' : 'is-warn' ?>">
                        <i class="ti <?= $mailOn ? 'ti-bell-ringing' : 'ti-bell-off' ?>"></i>
                        <div><span>Avisos</span><strong><?= $mailOn ? 'Encendidos' : 'Apagados' ?></strong>
                            <small><?= !mail_env_enabled() ? 'Apagado desde el servidor (SOLICITUDES_CORREO_ACTIVO=0)' : ($mailOn ? 'Se envían según la configuración' : 'Solo queda la campana del sistema') ?></small></div>
                    </div>
                    <div class="mail-kpi">
                        <i class="ti ti-send"></i>
                        <div><span>Enviados · 30 días</span><strong><?= (int) $mailStats['enviados'] ?></strong>
                            <small><?= $mailStats['ultimo'] ? 'Último: ' . e(date('d/m/Y H:i', strtotime((string) $mailStats['ultimo']))) : 'Sin envíos recientes' ?></small></div>
                    </div>
                    <div class="mail-kpi <?= $mailStats['fallidos'] > 0 ? 'is-bad' : '' ?>">
                        <i class="ti ti-mail-x"></i>
                        <div><span>Fallidos · 30 días</span><strong><?= (int) $mailStats['fallidos'] ?></strong>
                            <small><?= $mailStats['fallidos'] > 0 ? 'Revisa el detalle en el historial' : 'Sin errores' ?></small></div>
                    </div>
                </div>

                <div class="mail-grid">
                    <form class="form-card mail-config" method="post" action="index.php?view=correos"><?= csrf_field() ?>
                        <input type="hidden" name="action" value="guardar_config_correo">

                        <label class="mail-toggle">
                            <input type="checkbox" name="activo" value="1" <?= $mailSettings['activo'] === '1' ? 'checked' : '' ?>>
                            <span class="mail-toggle-track" aria-hidden="true"></span>
                            <span class="mail-toggle-text"><strong>Enviar avisos por correo</strong><small>Interruptor general. Apagado, los avisos solo aparecen en la campana del sistema.</small></span>
                        </label>

                        <section class="mail-block">
                            <header><i class="ti ti-inbox"></i><div><strong>Solicitud nueva</strong><small>Quién se entera cuando llega una solicitud</small></div></header>
                            <label class="mail-check">
                                <input type="checkbox" name="nueva_destino" value="1" <?= $mailSettings['nueva_destino'] === '1' ? 'checked' : '' ?>>
                                <span><strong>Jefes del programa que la recibe</strong><small>Recomendado: son quienes la toman y la delegan.</small></span>
                            </label>
                            <label class="mail-check">
                                <input type="checkbox" name="nueva_direccion" value="1" <?= $mailSettings['nueva_direccion'] === '1' ? 'checked' : '' ?>>
                                <span><strong>Copia a Dirección y superadmin</strong><small>Para dar visibilidad general de lo que entra.</small></span>
                            </label>
                            <div class="form-group">
                                <label class="form-label" for="correos_copia">Correos adicionales en copia <?php if ($copyList): ?><span class="mail-count"><?= count($copyList) ?></span><?php endif; ?></label>
                                <textarea class="form-control mail-textarea" id="correos_copia" name="correos_copia" rows="2" placeholder="compras@cengicana.org, soporte@cengicana.org"><?= e($mailSettings['correos_copia']) ?></textarea>
                                <div class="form-hint">Reciben todas las solicitudes nuevas. Separa varios con coma.</div>
                            </div>
                        </section>

                        <section class="mail-block">
                            <header><i class="ti ti-progress-check"></i><div><strong>Avances al solicitante</strong><small>Se avisa cuando su solicitud pasa a estos estados, con el comentario del seguimiento</small></div></header>
                            <div class="mail-chips">
                                <?php foreach (MAIL_STATUSES as $statusOption): ?>
                                    <label class="mail-chip mail-chip-<?= e($statusOption) ?>">
                                        <input type="checkbox" name="avance_estados[]" value="<?= e($statusOption) ?>" <?= in_array($statusOption, $progressStatuses, true) ? 'checked' : '' ?>>
                                        <span><i class="ti ti-check"></i><?= e(estado_label($statusOption)) ?></span>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        </section>

                        <section class="mail-block mail-block-info">
                            <header><i class="ti ti-bolt"></i><div><strong>Siempre activos</strong><small>Se envían mientras el interruptor general esté encendido</small></div></header>
                            <ul class="mail-always">
                                <li><i class="ti ti-user-check"></i>Asignación a responsable o apoyo</li>
                                <li><i class="ti ti-checklist"></i>Tarea asignada</li>
                                <li><i class="ti ti-user-plus"></i>Altas de personal (pedida, lista o descartada)</li>
                                <li><i class="ti ti-bulb"></i>Avances del Buzón de ideas</li>
                            </ul>
                        </section>

                        <div class="actions">
                            <button class="btn-primary" type="submit"><i class="ti ti-device-floppy"></i>Guardar configuración</button>
                        </div>
                    </form>

                    <div class="mail-studio" data-mail-studio>
                        <div class="mail-studio-head">
                            <div>
                                <div class="mail-studio-title">Plantillas</div>
                                <div class="mail-studio-sub">Así llega cada aviso (datos de ejemplo).</div>
                            </div>
                        </div>
                        <div class="mail-tabs" role="tablist">
                            <?php foreach ($mailPreviews as $key => [$tplLabel, , , $tplIcon]): ?>
                                <button type="button" role="tab" class="mail-tab <?= $key === $previewKey ? 'is-active' : '' ?>" data-mail-tab="<?= e($key) ?>" aria-selected="<?= $key === $previewKey ? 'true' : 'false' ?>">
                                    <i class="ti <?= e($tplIcon) ?>"></i><?= e($tplLabel) ?>
                                </button>
                            <?php endforeach; ?>
                        </div>
                        <?php foreach ($mailPreviews as $key => [$tplLabel, $tplTo, $tplWhen, , [$tplSubject, $tplHtml]]): ?>
                            <div class="mail-preview-pane" data-mail-preview="<?= e($key) ?>" <?= $key === $previewKey ? '' : 'hidden' ?>>
                                <div class="mail-envelope">
                                    <div><span>Para</span><?= e($tplTo) ?></div>
                                    <div><span>Cuándo</span><?= e($tplWhen) ?></div>
                                    <div><span>Asunto</span><strong><?= e($tplSubject) ?></strong></div>
                                </div>
                                <div class="mail-device">
                                    <iframe class="mail-preview-frame" title="Vista previa: <?= e($tplLabel) ?>" sandbox loading="lazy" srcdoc="<?= e($tplHtml) ?>"></iframe>
                                </div>
                            </div>
                        <?php endforeach; ?>
                        <form class="mail-test-bar" method="post" action="index.php?view=correos"><?= csrf_field() ?>
                            <input type="hidden" name="action" value="probar_correo">
                            <input type="hidden" name="plantilla" value="<?= e($previewKey) ?>" data-mail-test-template>
                            <i class="ti ti-send"></i>
                            <label class="sr-only" for="correo_prueba">Enviar prueba a</label>
                            <input class="form-control" type="email" id="correo_prueba" name="correo_prueba" value="<?= e((string) $user['correo']) ?>" placeholder="correo@cengicana.org" required>
                            <button class="btn-primary" type="submit" <?= $mailSender === '' ? 'disabled title="Configura primero el servidor SMTP"' : '' ?>>Enviar prueba de <span data-mail-test-label><?= e($mailPreviews[$previewKey][0]) ?></span></button>
                        </form>
                    </div>
                </div>

                <div class="section-header users-section-header">
                    <div>
                        <div class="section-title">Historial de envíos</div>
                        <div class="section-sub">Los <?= count($mailLog) ?> correos más recientes enviados por el módulo.</div>
                    </div>
                    <?php if ($mailLog): ?>
                        <div class="mail-log-filter" role="group" aria-label="Filtrar historial">
                            <button type="button" class="is-active" data-mail-log-filter="todos">Todos <span><?= count($mailLog) ?></span></button>
                            <button type="button" data-mail-log-filter="fallido" <?= $logFailed ? '' : 'disabled' ?>>Fallidos <span><?= $logFailed ?></span></button>
                        </div>
                    <?php endif; ?>
                </div>
                <?php if (!$mailLog): ?>
                    <div class="panel-empty"><i class="ti ti-mail"></i>Todavía no se ha enviado ningún correo.</div>
                <?php else: ?>
                    <div class="table-card table-wrap">
                        <table class="mail-log">
                            <thead>
                                <tr><th>Aviso</th><th>Para</th><th>Asunto</th><th>Fecha</th><th>Resultado</th></tr>
                            </thead>
                            <tbody>
                                <?php foreach ($mailLog as $logRow): ?>
                                    <?php
                                    [$logLabel, $logIcon] = MAIL_LOG_TIPOS[$logRow['tipo']] ?? [ucfirst((string) $logRow['tipo']), 'ti-mail'];
                                    $logOk = $logRow['estado'] === 'enviado';
                                    $logTime = strtotime((string) $logRow['creado_en']);
                                    ?>
                                    <tr data-mail-log-row="<?= $logOk ? 'enviado' : 'fallido' ?>" class="<?= $logOk ? '' : 'is-failed' ?>">
                                        <td><span class="mail-type mail-type-<?= e((string) $logRow['tipo']) ?>"><i class="ti <?= e($logIcon) ?>"></i><?= e($logLabel) ?></span>
                                            <?php if (!empty($logRow['solicitud_codigo'])): ?><div class="mail-log-code"><?= e((string) $logRow['solicitud_codigo']) ?></div><?php endif; ?></td>
                                        <td class="mail-log-to"><?= e($logRow['destinatario']) ?></td>
                                        <td class="mail-log-subject"><?= e($logRow['asunto']) ?></td>
                                        <td class="mail-log-date" title="<?= e(date('d/m/Y H:i:s', $logTime)) ?>"><?= e(date('d/m/Y', $logTime)) ?><small><?= e(date('H:i', $logTime)) ?></small></td>
                                        <td>
                                            <?php if ($logOk): ?>
                                                <span class="mail-result is-ok"><i class="ti ti-circle-check"></i>Enviado</span>
                                            <?php else: ?>
                                                <span class="mail-result is-bad"><i class="ti ti-alert-circle"></i>Fallido</span>
                                                <div class="mail-log-error"><?= e((string) $logRow['error']) ?></div>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                                <tr class="mail-log-empty" hidden><td colspan="5">No hay envíos fallidos.</td></tr>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
        <?php endif; ?>

        <?php if ($view === 'nueva'): ?>
            <?php if (!can_create_requests($user)): ?>
                <div class="alert error">Tu usuario necesita un programa asignado para crear solicitudes.</div>
            <?php else: ?>
                <?php
                // Si el envio fallo, se conserva lo escrito (los adjuntos el navegador no los guarda).
                $old = $error !== '' && ($_POST['action'] ?? '') === 'crear_solicitud' ? $_POST : [];
                $oldTipo = (string) ($old['tipo'] ?? '');
                $oldPrioridad = in_array($old['prioridad'] ?? '', ['baja', 'media', 'alta'], true) ? $old['prioridad'] : 'media';
                $oldOrigen = (int) ($old['programa_origen_id'] ?? ($user['programa_id'] ?? 0));
                $oldDestino = (int) ($old['programa_destino_id'] ?? 0);
                $tiposSolicitud = [
                    'compra' => ['ti-shopping-cart', 'Requerimiento de compra', 'Materiales, equipo o servicios. Lo recibe Administracion.'],
                    'ti' => ['ti-device-laptop', 'Soporte TI', 'Equipo, accesos, sistemas o red. Lo recibe Administracion.'],
                    'apoyo' => ['ti-users-group', 'Apoyo entre areas', 'Pide ayuda o un servicio a otro programa.'],
                ];
                ?>
                <div class="section-header">
                    <div>
                        <div class="section-title">Nueva solicitud</div>
                        <div class="section-sub">Cuentanos que necesitas; la solicitud llega al jefe del area que la atiende y te avisamos de cada avance.</div>
                    </div>
                </div>
                <form class="nr-layout" method="post" enctype="multipart/form-data" id="nueva-solicitud" data-today="<?= e(date('Y-m-d')) ?>"><?= csrf_field() ?>
                    <input type="hidden" name="action" value="crear_solicitud">
                    <div class="nr-main">
                        <!-- 1. Tipo -->
                        <section class="nr-section">
                            <header class="nr-section-head"><span class="nr-num">1</span><div><h2>¿Que necesitas?</h2><p>Elige el tipo; el formulario se ajusta a tu eleccion.</p></div></header>
                            <div class="nr-types" role="radiogroup" aria-label="Tipo de solicitud">
                                <?php foreach ($tiposSolicitud as $valor => [$icono, $nombre, $ayuda]): ?>
                                    <label class="nr-type">
                                        <input type="radio" name="tipo" value="<?= e($valor) ?>" required <?= $oldTipo === $valor ? 'checked' : '' ?>>
                                        <span class="nr-type-icon"><i class="ti <?= e($icono) ?>"></i></span>
                                        <span class="nr-type-name"><?= e($nombre) ?></span>
                                        <span class="nr-type-help"><?= e($ayuda) ?></span>
                                        <i class="ti ti-circle-check-filled nr-type-check" aria-hidden="true"></i>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        </section>

                        <!-- 2. Ruta -->
                        <section class="nr-section" data-needs-tipo>
                            <header class="nr-section-head"><span class="nr-num">2</span><div><h2>¿De donde sale y a quien llega?</h2><p id="programa_origen_hint"><?= is_superadmin($user) ? 'Como superadmin puedes elegir el programa origen.' : 'Sale desde el programa asignado a tu usuario.' ?></p></div></header>
                            <div class="nr-route">
                                <div class="form-group">
                                    <label class="form-label" id="programa_origen_label" for="programa_origen_id">Area solicitante <span class="req">*</span></label>
                                    <select class="form-control" id="programa_origen_id" name="programa_origen_id" data-user-program-id="<?= (int) ($user['programa_id'] ?? 0) ?>" <?= is_superadmin($user) ? '' : 'disabled data-locked-by-role="1"' ?> required>
                                        <?php foreach ($programs as $program): ?>
                                            <option value="<?= (int) $program['id'] ?>" data-program-name="<?= e(strtolower($program['nombre'])) ?>" <?= (int) $program['id'] === $oldOrigen ? 'selected' : '' ?>>
                                                <?= e($program['nombre']) ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                    <?php if (!is_superadmin($user)): ?>
                                        <input type="hidden" name="programa_origen_id" value="<?= (int) ($user['programa_id'] ?? 0) ?>">
                                    <?php endif; ?>
                                </div>
                                <span class="nr-route-arrow" aria-hidden="true"><i class="ti ti-arrow-right"></i></span>
                                <div class="form-group hidden" id="campo-programa-destino">
                                    <label class="form-label" for="programa_destino_id">Hacia <span class="req">*</span></label>
                                    <select class="form-control" id="programa_destino_id" name="programa_destino_id">
                                        <option value="">Elige el programa...</option>
                                        <?php foreach ($programs as $program): ?>
                                            <option value="<?= (int) $program['id'] ?>" <?= (int) $program['id'] === $oldDestino ? 'selected' : '' ?>><?= e($program['nombre']) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="form-group" id="destino-fijo">
                                    <span class="form-label">Hacia</span>
                                    <div class="nr-fixed-dest"><i class="ti ti-building"></i><span data-destino-fijo>Elige primero el tipo</span></div>
                                </div>
                            </div>
                        </section>

                        <!-- 3. Detalle -->
                        <section class="nr-section" data-needs-tipo>
                            <header class="nr-section-head"><span class="nr-num">3</span><div><h2>Detalle</h2><p>Un buen titulo y el contexto ayudan a resolverlo mas rapido.</p></div></header>
                            <div class="form-group">
                                <label class="form-label nr-label-count" for="titulo"><span>Titulo <span class="req">*</span></span><span class="nr-count" data-count-for="titulo">0/180</span></label>
                                <input class="form-control nr-input-lg" type="text" id="titulo" name="titulo" maxlength="180" required value="<?= e((string) ($old['titulo'] ?? '')) ?>" placeholder="Ej.: Compra de reactivos para analisis de suelos">
                            </div>
                            <div class="nr-grid-2 hidden" id="campos-compra">
                                <div class="form-group">
                                    <label class="form-label" for="proveedor_sugerido">Proveedor sugerido</label>
                                    <input class="form-control" type="text" id="proveedor_sugerido" name="proveedor_sugerido" value="<?= e((string) ($old['proveedor_sugerido'] ?? '')) ?>" placeholder="Opcional">
                                </div>
                                <div class="form-group">
                                    <label class="form-label" for="monto_estimado">Monto estimado</label>
                                    <div class="nr-money"><span>Q</span><input class="form-control" type="number" step="0.01" min="0" id="monto_estimado" name="monto_estimado" value="<?= e((string) ($old['monto_estimado'] ?? '')) ?>" placeholder="0.00"></div>
                                </div>
                            </div>
                            <div class="form-group">
                                <label class="form-label nr-label-count" for="descripcion"><span>Descripcion detallada <span class="req">*</span></span><span class="nr-count" data-count-for="descripcion">0 caracteres</span></label>
                                <textarea class="form-control nr-textarea" id="descripcion" name="descripcion" required rows="5" data-autogrow placeholder="¿Que se necesita, para que y por que? Incluye cantidades, ubicacion o cualquier dato que ayude."><?= e((string) ($old['descripcion'] ?? '')) ?></textarea>
                            </div>
                        </section>

                        <!-- 4. Plazo -->
                        <section class="nr-section" data-needs-tipo>
                            <header class="nr-section-head"><span class="nr-num">4</span><div><h2>Prioridad y plazo</h2><p>Usa Alta solo si detiene el trabajo; el area responsable la vera primero.</p></div></header>
                            <div class="nr-grid-2">
                                <div class="form-group">
                                    <span class="form-label">Prioridad <span class="req">*</span></span>
                                    <div class="nr-segment" role="radiogroup" aria-label="Prioridad">
                                        <?php foreach (['baja' => 'Baja', 'media' => 'Media', 'alta' => 'Alta'] as $valor => $etiqueta): ?>
                                            <label class="is-<?= $valor ?>"><input type="radio" name="prioridad" value="<?= $valor ?>" <?= $oldPrioridad === $valor ? 'checked' : '' ?>><span><i class="nr-dot"></i><?= $etiqueta ?></span></label>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                                <div class="form-group">
                                    <label class="form-label" for="fecha_requerida">Fecha requerida <small>(opcional)</small></label>
                                    <input class="form-control" type="date" id="fecha_requerida" name="fecha_requerida" min="<?= e(date('Y-m-d')) ?>" value="<?= e((string) ($old['fecha_requerida'] ?? '')) ?>">
                                    <div class="nr-quick-dates" aria-label="Atajos de fecha">
                                        <button type="button" data-days="3">En 3 dias</button>
                                        <button type="button" data-days="7">1 semana</button>
                                        <button type="button" data-days="14">2 semanas</button>
                                        <button type="button" data-days="30">1 mes</button>
                                    </div>
                                </div>
                            </div>
                        </section>

                        <!-- 5. Adjuntos -->
                        <section class="nr-section" data-needs-tipo>
                            <header class="nr-section-head"><span class="nr-num">5</span><div><h2>Adjuntos <small>(opcional)</small></h2><p>Cotizaciones, especificaciones, fotos o capturas del problema.</p></div></header>
                            <?php render_dropzone('adjuntos', 'adjuntos'); ?>
                            <?php if ($old): ?><p class="form-hint form-hint-warn"><i class="ti ti-paperclip"></i>Si habias adjuntado archivos, vuelve a seleccionarlos.</p><?php endif; ?>
                        </section>
                    </div>

                    <!-- Resumen lateral -->
                    <aside class="nr-aside">
                        <div class="nr-summary">
                            <div class="nr-summary-head">
                                <strong>Resumen</strong>
                                <span class="nr-progress-label" data-nr-progress>0 de 3 listos</span>
                            </div>
                            <div class="nr-progress"><span data-nr-bar></span></div>
                            <dl class="nr-summary-list">
                                <div><dt>Tipo</dt><dd data-sum="tipo">—</dd></div>
                                <div><dt>Ruta</dt><dd data-sum="ruta">—</dd></div>
                                <div><dt>Prioridad</dt><dd data-sum="prioridad">—</dd></div>
                                <div><dt>Para</dt><dd data-sum="fecha">Sin fecha</dd></div>
                                <div><dt>Adjuntos</dt><dd data-sum="adjuntos">Ninguno</dd></div>
                            </dl>
                            <ul class="nr-checklist">
                                <li data-check="tipo"><i class="ti ti-circle"></i>Tipo de solicitud</li>
                                <li data-check="destino" hidden><i class="ti ti-circle"></i>Programa destino</li>
                                <li data-check="titulo"><i class="ti ti-circle"></i>Titulo</li>
                                <li data-check="descripcion"><i class="ti ti-circle"></i>Descripcion</li>
                            </ul>
                            <button class="btn-primary nr-submit" type="submit"><i class="ti ti-send"></i>Enviar solicitud</button>
                            <a class="nr-cancel" href="index.php?view=mis">Cancelar</a>
                            <p class="nr-summary-note"><i class="ti ti-mail"></i>Recibiras un correo con el codigo y cada cambio de estado.</p>
                        </div>
                    </aside>
                </form>
            <?php endif; ?>
        <?php endif; ?>

        <?php if ($view === 'detalle'): ?>
            <?php if (!$detail): ?>
                <div class="alert error">No se encontro la solicitud.</div>
            <?php else: ?>
                <?php
                $estadoActual = (string) $detail['estado'];
                $abierta = !in_array($estadoActual, ['completado', 'rechazado'], true);
                $diasRestantes = $detail['fecha_requerida'] ? dias_hasta((string) $detail['fecha_requerida']) : null;
                $plazo = match (true) {
                    $diasRestantes === null || !$abierta => null,
                    $diasRestantes < 0 => ['is-late', 'Vencida hace ' . -$diasRestantes . ' dia' . ($diasRestantes === -1 ? '' : 's')],
                    $diasRestantes === 0 => ['is-soon', 'Vence hoy'],
                    $diasRestantes <= 3 => ['is-soon', 'Faltan ' . $diasRestantes . ' dia' . ($diasRestantes === 1 ? '' : 's')],
                    default => ['', 'Faltan ' . $diasRestantes . ' dias'],
                };
                $pasosEstado = ['recibido' => 'Recibido', 'proceso' => 'En proceso', $estadoActual === 'rechazado' ? 'rechazado' : 'completado' => $estadoActual === 'rechazado' ? 'Rechazado' : 'Completado'];
                $indiceActual = array_search($estadoActual, array_keys($pasosEstado), true);
                $puedeDelegar = SOLICITUD_ASIGNACIONES && can_delegate_request($user, $detail);
                $puedeGestionar = can_manage_request($user, $detail);
                $volverA = (int) $detail['solicitante_id'] === (int) $user['id'] ? 'mis' : (!empty($detail['mi_asignacion']) && !can_delegate_request($user, $detail) ? 'asignadas' : 'recibidas');
                $tareasHechas = count(array_filter($tasks, static fn(array $t): bool => $t['completada_en'] !== null));
                $iniciales = static function (string $nombre): string {
                    $out = '';
                    foreach (array_slice(preg_split('/\s+/', trim($nombre), -1, PREG_SPLIT_NO_EMPTY), 0, 2) as $parte) {
                        $out .= mb_strtoupper(mb_substr($parte, 0, 1, 'UTF-8'), 'UTF-8');
                    }
                    return $out !== '' ? $out : '?';
                };
                $conteoEventos = ['seguimiento' => 0, 'aporte' => 0, 'asignacion' => 0, 'tarea' => 0];
                foreach ($followUps as $followUp) {
                    $tipoEvento = (string) ($followUp['tipo_evento'] ?? 'seguimiento');
                    $conteoEventos[$tipoEvento] = ($conteoEventos[$tipoEvento] ?? 0) + 1;
                }
                ?>

                <!-- ===== Encabezado ===== -->
                <section class="request-head">
                    <div class="request-head-top">
                        <a class="request-back" data-back-to-list href="index.php?view=<?= e($volverA) ?>"><i class="ti ti-arrow-left"></i>Volver</a>
                        <div class="request-tools">
                            <button type="button" class="btn-outline btn-sm" data-copy-link title="Copiar el enlace de esta solicitud"><i class="ti ti-link"></i><span>Copiar enlace</span></button>
                            <button type="button" class="btn-outline btn-sm" onclick="window.print()" title="Imprimir o guardar en PDF"><i class="ti ti-printer"></i><span>Imprimir</span></button>
                            <?php if (can_delete_records($user)): ?>
                                <form method="post" class="inline-form" data-confirm="¿Eliminar la solicitud <?= e($detail['codigo']) ?>? Se borran también su historial, tareas, asignaciones y adjuntos. No se puede deshacer."><?= csrf_field() ?>
                                    <input type="hidden" name="action" value="eliminar_solicitud">
                                    <input type="hidden" name="id" value="<?= (int) $detail['id'] ?>">
                                    <input type="hidden" name="volver" value="<?= e($volverA) ?>">
                                    <button type="submit" class="btn-outline btn-sm btn-delete" title="Solo administradores"><i class="ti ti-trash"></i><span>Eliminar</span></button>
                                </form>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="request-head-main">
                        <div>
                            <span class="request-code"><?= e($detail['codigo']) ?></span>
                            <h1 class="request-title"><?= e($detail['titulo']) ?></h1>
                            <div class="request-badges">
                                <?= badge_tipo($detail['tipo']) ?> <?= badge_estado($detail['estado']) ?> <?= badge_prioridad($detail['prioridad']) ?>
                                <?php if ($plazo): ?><span class="due-chip <?= e($plazo[0]) ?>"><i class="ti ti-clock"></i><?= e($plazo[1]) ?></span><?php endif; ?>
                                <?php if (!empty($detail['mi_asignacion'])): ?><span class="assign-chip is-<?= e($detail['mi_asignacion']) ?>"><i class="ti ti-<?= $detail['mi_asignacion'] === 'responsable' ? 'flag' : 'lifebuoy' ?>"></i><?= $detail['mi_asignacion'] === 'responsable' ? 'Te toca dar seguimiento' : 'Eres apoyo' ?></span><?php endif; ?>
                            </div>
                        </div>
                        <ol class="request-progress" aria-label="Estado de la solicitud">
                            <?php foreach (array_keys($pasosEstado) as $i => $clave): ?>
                                <li class="<?= $i < $indiceActual || ($i === $indiceActual && !$abierta) ? 'is-done' : ($i === $indiceActual ? 'is-current' : '') ?> <?= $clave === 'rechazado' ? 'is-rejected' : '' ?>" <?= $i === $indiceActual ? 'aria-current="step"' : '' ?>>
                                    <span><?= $clave === 'rechazado' ? '<i class="ti ti-x"></i>' : ($i < $indiceActual || !$abierta ? '<i class="ti ti-check"></i>' : $i + 1) ?></span><?= e($pasosEstado[$clave]) ?>
                                </li>
                            <?php endforeach; ?>
                        </ol>
                    </div>
                </section>

                <div class="request-layout">
                    <!-- ===== Columna principal ===== -->
                    <div class="request-col-main">
                        <section class="panel-card">
                            <div class="panel-card-head">
                                <div class="panel-card-title"><i class="ti ti-file-description"></i>Descripcion</div>
                            </div>
                            <div class="detail-text request-description"><?= nl2br(e($detail['descripcion'])) ?></div>
                            <?php if ($requestAttachments): ?>
                                <div class="detail-label request-subhead">Adjuntos de la solicitud (<?= count($requestAttachments) ?>)</div>
                                <div class="attachment-list">
                                    <?php foreach ($requestAttachments as $attachment): ?><?= adjunto_link($attachment) ?><?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                        </section>

                        <?php if (!$puedeGestionar && module_role($user) === 'director'): ?>
                            <div class="readonly-note"><i class="ti ti-eye"></i>Solo lectura: como director puedes consultar esta solicitud, pero solo cambias el estado de las dirigidas a <?= e(DIRECTOR_PROGRAM_NAME) ?>.</div>
                        <?php endif; ?>

                        <?php if ($puedeGestionar && $detail['estado'] !== 'completado'): ?>
                            <?php
                            // Si hubo error al guardar, se conserva lo que se habia escrito.
                            $postSeguimiento = $error !== '' && ($_POST['action'] ?? '') === 'actualizar_estado';
                            $estadoSugerido = $postSeguimiento ? (string) ($_POST['estado'] ?? $estadoActual) : ($estadoActual === 'recibido' ? 'proceso' : $estadoActual);
                            ?>
                            <form method="post" enctype="multipart/form-data" class="panel-card request-update" id="registrar" data-request-update data-estado-actual="<?= e($estadoActual) ?>"><?= csrf_field() ?>
                                <input type="hidden" name="action" value="actualizar_estado">
                                <input type="hidden" name="solicitud_id" value="<?= (int) $detail['id'] ?>">
                                <div class="panel-card-head">
                                    <div>
                                        <div class="panel-card-title"><i class="ti ti-pencil-plus"></i>Registrar seguimiento</div>
                                        <div class="panel-card-sub">El solicitante vera el estado, la observacion y los documentos.</div>
                                    </div>
                                </div>
                                <div class="status-choice" role="radiogroup" aria-label="Nuevo estado">
                                    <?php foreach (['recibido' => ['Recibido', 'ti-inbox'], 'proceso' => ['En proceso', 'ti-progress'], 'completado' => ['Completado', 'ti-circle-check'], 'rechazado' => ['Rechazado', 'ti-circle-x']] as $valor => [$etiqueta, $icono]): ?>
                                        <label class="is-<?= $valor ?>">
                                            <input type="radio" name="estado" value="<?= $valor ?>" <?= $estadoSugerido === $valor ? 'checked' : '' ?>>
                                            <span><i class="ti <?= $icono ?>"></i><?= $etiqueta ?><?= $valor === $estadoActual ? ' <small>(actual)</small>' : '' ?></span>
                                        </label>
                                    <?php endforeach; ?>
                                </div>
                                <p class="form-hint" data-estado-hint></p>
                                <?php if ($tasks && $tareasHechas < count($tasks)): ?>
                                    <p class="form-hint form-hint-warn" data-tareas-pendientes="<?= count($tasks) - $tareasHechas ?>" hidden><i class="ti ti-alert-triangle"></i>Quedan <?= count($tasks) - $tareasHechas ?> tarea(s) pendiente(s). Puedes completar la solicitud igual, pero revisalas.</p>
                                <?php endif; ?>
                                <div class="form-grid">
                                    <div class="form-group">
                                        <label class="form-label" for="fecha_entrega">Fecha de entrega</label>
                                        <input class="form-control" type="date" id="fecha_entrega" name="fecha_entrega" min="<?= e(min(date('Y-m-d'), (string) ($detail['fecha_requerida'] ?: date('Y-m-d')))) ?>" value="<?= e($postSeguimiento ? (string) ($_POST['fecha_entrega'] ?? '') : (string) ($detail['fecha_requerida'] ?? '')) ?>" data-fecha-actual="<?= e((string) ($detail['fecha_requerida'] ?? '')) ?>">
                                        <small class="form-hint">Cambiala si la entrega depende de terceros (p. ej. un proveedor). Se pedira el motivo.</small>
                                    </div>
                                    <div class="form-group form-full">
                                        <label class="form-label" for="observacion">Observacion <span data-obs-required class="hidden">(obligatoria)</span></label>
                                        <textarea class="form-control" id="observacion" name="observacion" rows="3" maxlength="4000" placeholder="Comentario visible para el solicitante."><?= $postSeguimiento ? e((string) ($_POST['observacion'] ?? '')) : '' ?></textarea>
                                    </div>
                                    <div class="form-group form-full">
                                        <label class="form-label" for="seguimiento_adjuntos">Documentos de respaldo</label>
                                        <?php render_dropzone('seguimiento_adjuntos', 'seguimiento_adjuntos'); ?>
                                        <?php if ($postSeguimiento): ?><small class="form-hint form-hint-error">Vuelve a seleccionar los archivos: no se conservan si hubo un error.</small><?php endif; ?>
                                    </div>
                                </div>
                                <div class="actions">
                                    <button class="btn-primary" type="submit"><i class="ti ti-device-floppy"></i>Guardar seguimiento</button>
                                </div>
                            </form>
                        <?php elseif (can_support_request($user, $detail) && $abierta): ?>
                            <?php $postAporte = $error !== '' && ($_POST['action'] ?? '') === 'actualizar_estado'; ?>
                            <form method="post" enctype="multipart/form-data" class="panel-card request-update" id="registrar" data-request-support><?= csrf_field() ?>
                                <input type="hidden" name="action" value="actualizar_estado">
                                <input type="hidden" name="solicitud_id" value="<?= (int) $detail['id'] ?>">
                                <input type="hidden" name="estado" value="<?= e($estadoActual) ?>">
                                <div class="panel-card-head">
                                    <div>
                                        <div class="panel-card-title"><i class="ti ti-lifebuoy"></i>Aportar como apoyo</div>
                                        <div class="panel-card-sub">El responsable<?= ($detail['responsable'] ?? '') !== '' ? ' (' . e($detail['responsable']) . ')' : '' ?> y el jefe del programa lo veran; el estado lo cambia el responsable.</div>
                                    </div>
                                </div>
                                <div class="form-grid">
                                    <div class="form-group form-full">
                                        <label class="form-label" for="observacion_apoyo">Comentario</label>
                                        <textarea class="form-control" id="observacion_apoyo" name="observacion" rows="3" maxlength="4000" placeholder="Ej.: ya consulte con el proveedor, la entrega seria el viernes."><?= $postAporte ? e((string) ($_POST['observacion'] ?? '')) : '' ?></textarea>
                                    </div>
                                    <div class="form-group form-full">
                                        <label class="form-label" for="seguimiento_adjuntos">Documentos</label>
                                        <?php render_dropzone('seguimiento_adjuntos', 'seguimiento_adjuntos'); ?>
                                    </div>
                                </div>
                                <div class="actions">
                                    <button class="btn-primary" type="submit"><i class="ti ti-send"></i>Enviar aporte</button>
                                </div>
                            </form>
                        <?php elseif ($detail['estado'] === 'completado'): ?>
                            <div class="readonly-note"><i class="ti ti-lock"></i>La solicitud esta completada y ya no admite cambios.</div>
                        <?php endif; ?>

                        <section class="panel-card" id="historial">
                            <div class="panel-card-head">
                                <div class="panel-card-title"><i class="ti ti-history"></i>Historial <span class="count-pill"><?= count($followUps) ?></span></div>
                                <?php if (count(array_filter($conteoEventos)) > 1): ?>
                                    <div class="history-filter" role="group" aria-label="Filtrar historial">
                                        <button type="button" class="is-on" data-history-filter="">Todo</button>
                                        <?php foreach (['seguimiento' => 'Estados', 'aporte' => 'Aportes', 'asignacion' => 'Equipo', 'tarea' => 'Tareas'] as $tipoFiltro => $etiquetaFiltro): ?>
                                            <?php if (!empty($conteoEventos[$tipoFiltro])): ?>
                                                <button type="button" data-history-filter="<?= e($tipoFiltro) ?>"><?= e($etiquetaFiltro) ?> <small><?= (int) $conteoEventos[$tipoFiltro] ?></small></button>
                                            <?php endif; ?>
                                        <?php endforeach; ?>
                                    </div>
                                <?php endif; ?>
                            </div>
                            <div class="timeline">
                                <?php foreach ($followUps as $followUp): ?>
                                    <?php $tipoEvento = (string) ($followUp['tipo_evento'] ?? 'seguimiento'); ?>
                                    <div class="timeline-item is-<?= e($tipoEvento === 'seguimiento' ? $followUp['estado'] : $tipoEvento) ?>" data-history-type="<?= e($tipoEvento) ?>">
                                        <div class="timeline-title">
                                            <?php if ($tipoEvento === 'asignacion'): ?>
                                                <span class="badge badge-asignacion"><i class="ti ti-users-plus"></i>Equipo</span>
                                            <?php elseif ($tipoEvento === 'aporte'): ?>
                                                <span class="badge badge-aporte"><i class="ti ti-lifebuoy"></i>Aporte</span>
                                            <?php elseif ($tipoEvento === 'tarea'): ?>
                                                <span class="badge badge-tarea"><i class="ti ti-checklist"></i>Tarea</span>
                                            <?php else: ?>
                                                <?= badge_estado((string) $followUp['estado']) ?>
                                            <?php endif; ?>
                                            <?= e($followUp['nombre']) ?>
                                            <span class="timeline-meta" title="<?= e(date('d/m/Y H:i', strtotime($followUp['creado_en']))) ?>"><?= e(date('d/m/Y H:i', strtotime($followUp['creado_en']))) ?></span>
                                        </div>
                                        <?php if ($followUp['observacion']): ?><div class="timeline-obs"><?= nl2br(e($followUp['observacion'])) ?></div><?php endif; ?>
                                        <?php if (!empty($attachmentsByFollowUp[(int) $followUp['id']])): ?>
                                            <div class="attachment-list"><?php foreach ($attachmentsByFollowUp[(int) $followUp['id']] as $attachment): ?><?= adjunto_link($attachment) ?><?php endforeach; ?></div>
                                        <?php endif; ?>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </section>
                    </div>

                    <!-- ===== Columna lateral ===== -->
                    <aside class="request-col-side">
                        <section class="panel-card side-card">
                            <div class="panel-card-title"><i class="ti ti-info-circle"></i>Resumen</div>
                            <dl class="side-facts">
                                <div><dt>Solicitante</dt><dd><?= e($detail['solicitante']) ?></dd></div>
                                <div><dt>De → para</dt><dd><?= e($detail['programa_origen']) ?> <i class="ti ti-arrow-right"></i> <?= e($detail['programa_destino'] ?: 'No aplica') ?></dd></div>
                                <div><dt>Creada</dt><dd><?= e(date('d/m/Y H:i', strtotime((string) $detail['creado_en']))) ?></dd></div>
                                <div><dt>Fecha de entrega</dt><dd><?= $detail['fecha_requerida'] ? e(date('d/m/Y', strtotime((string) $detail['fecha_requerida']))) : 'Sin fecha' ?></dd></div>
                                <?php if (SOLICITUD_ASIGNACIONES): ?>
                                    <div><dt>Responsable</dt><dd><?= ($detail['responsable'] ?? '') !== '' ? e($detail['responsable']) : '<span class="is-unassigned">Sin responsable</span>' ?></dd></div>
                                <?php endif; ?>
                                <?php if ($detail['tipo'] === 'compra' || $detail['proveedor_sugerido'] || $detail['monto_estimado'] !== null): ?>
                                    <div><dt>Proveedor sugerido</dt><dd><?= e($detail['proveedor_sugerido'] ?: 'Sin proveedor sugerido') ?></dd></div>
                                    <div><dt>Monto estimado</dt><dd><?= $detail['monto_estimado'] !== null ? '<strong>Q ' . e(number_format((float) $detail['monto_estimado'], 2)) . '</strong>' : 'Sin monto' ?></dd></div>
                                <?php endif; ?>
                            </dl>
                        </section>

                        <?php if (SOLICITUD_ASIGNACIONES && ($team || $puedeDelegar)): ?>
                            <section class="panel-card side-card" id="equipo">
                                <div class="panel-card-title"><i class="ti ti-users-group"></i>Equipo de seguimiento <?php if ($team): ?><span class="count-pill"><?= count($team) ?></span><?php endif; ?></div>
                                <?php if (!$team): ?>
                                    <p class="team-empty"><i class="ti ti-user-question"></i>Aun no se delega. Asigna a alguien de <?= e($detail['programa_destino']) ?> como responsable y suma apoyo si hace falta.</p>
                                <?php else: ?>
                                    <ul class="team-list">
                                        <?php foreach ($team as $miembro): ?>
                                            <?php $esYo = (int) $miembro['usuario_id'] === (int) $user['id']; ?>
                                            <li class="team-member is-<?= e($miembro['rol']) ?>">
                                                <span class="team-avatar"><?= e($iniciales((string) $miembro['nombre'])) ?></span>
                                                <div class="team-info">
                                                    <strong><?= e($miembro['nombre']) ?><?= $esYo ? ' <small>(tu)</small>' : '' ?></strong>
                                                    <span class="assign-chip is-<?= e($miembro['rol']) ?>"><i class="ti ti-<?= $miembro['rol'] === 'responsable' ? 'flag' : 'lifebuoy' ?>"></i><?= e(ASIGNACION_ROLES[$miembro['rol']] ?? $miembro['rol']) ?></span>
                                                    <?php if ($miembro['nota']): ?><div class="team-note"><i class="ti ti-message-2"></i><?= nl2br(e($miembro['nota'])) ?></div><?php endif; ?>
                                                    <small class="team-meta">Por <?= e($miembro['asignado_por_nombre'] ?: '—') ?> · <?= e(date('d/m/Y', strtotime((string) $miembro['asignado_en']))) ?></small>
                                                </div>
                                                <?php if ($puedeDelegar && $abierta): ?>
                                                    <form method="post" class="team-remove" onsubmit="return confirm('¿Quitar a <?= e(addslashes((string) $miembro['nombre'])) ?> del seguimiento?');"><?= csrf_field() ?>
                                                        <input type="hidden" name="action" value="quitar_asignacion">
                                                        <input type="hidden" name="solicitud_id" value="<?= (int) $detail['id'] ?>">
                                                        <input type="hidden" name="usuario_id" value="<?= (int) $miembro['usuario_id'] ?>">
                                                        <button type="submit" class="btn-icon" title="Quitar del seguimiento" aria-label="Quitar a <?= e($miembro['nombre']) ?>"><i class="ti ti-user-minus"></i></button>
                                                    </form>
                                                <?php endif; ?>
                                            </li>
                                        <?php endforeach; ?>
                                    </ul>
                                <?php endif; ?>

                                <?php if ($puedeDelegar && $abierta): ?>
                                    <?php if (!$staffOptions): ?>
                                        <p class="form-hint">No hay personal de <?= e($detail['programa_destino']) ?> en el modulo.
                                            <?php if (can_manage_own_team($user) && (int) $user['programa_id'] === (int) $detail['programa_destino_id']): ?>
                                                Agregalo en <a href="index.php?view=equipo">Mi equipo</a>.
                                            <?php elseif (can_manage_users($user)): ?>
                                                Asignales el programa en <a href="index.php?view=usuarios">Usuarios</a>.
                                            <?php endif; ?>
                                        </p>
                                    <?php else: ?>
                                        <?php
                                        $rolesEquipo = array_column($team, 'rol', 'usuario_id');
                                        $tieneResponsable = in_array('responsable', $rolesEquipo, true);
                                        ?>
                                        <details class="side-form" <?= $team ? '' : 'open' ?>>
                                            <summary><i class="ti ti-user-plus"></i>Asignar persona de <?= e($detail['programa_destino']) ?><i class="ti ti-chevron-down side-form-chev"></i></summary>
                                            <form method="post" class="team-assign" data-team-assign><?= csrf_field() ?>
                                                <input type="hidden" name="action" value="asignar_personal">
                                                <input type="hidden" name="solicitud_id" value="<?= (int) $detail['id'] ?>">
                                                <div class="form-group">
                                                    <label class="form-label" for="asignar_usuario">Persona <small>(solo personal de <?= e($detail['programa_destino']) ?>)</small></label>
                                                    <select class="form-control" id="asignar_usuario" name="usuario_id" required>
                                                        <option value="">Selecciona...</option>
                                                        <?php foreach ($staffOptions as $persona): ?>
                                                            <?php $rolActual = $rolesEquipo[(int) $persona['id']] ?? null; ?>
                                                            <option value="<?= (int) $persona['id'] ?>" data-rol="<?= e((string) $rolActual) ?>"><?= e($persona['nombre']) ?><?= (int) $persona['id'] === (int) $user['id'] ? ' (yo)' : '' ?><?= $rolActual ? ' · ya es ' . e(mb_strtolower(ASIGNACION_ROLES[$rolActual])) : ' · ' . e(staff_load_label($persona)) ?></option>
                                                        <?php endforeach; ?>
                                                    </select>
                                                </div>
                                                <div class="form-group">
                                                    <span class="form-label">Rol</span>
                                                    <div class="team-role-choice" role="radiogroup" aria-label="Rol en la solicitud">
                                                        <label><input type="radio" name="rol" value="responsable" <?= $tieneResponsable ? '' : 'checked' ?>><span><i class="ti ti-flag"></i>Responsable</span></label>
                                                        <label><input type="radio" name="rol" value="apoyo" <?= $tieneResponsable ? 'checked' : '' ?>><span><i class="ti ti-lifebuoy"></i>Apoyo</span></label>
                                                    </div>
                                                </div>
                                                <div class="form-group">
                                                    <label class="form-label" for="asignar_nota">Indicacion (opcional)</label>
                                                    <input class="form-control" id="asignar_nota" name="nota" maxlength="500" placeholder="Ej.: cotizar con 3 proveedores.">
                                                </div>
                                                <p class="form-hint" data-team-hint>El responsable registra el avance, cambia el estado y reprograma la fecha. El apoyo aporta comentarios y documentos.<?= $tieneResponsable ? ' Si eliges otro responsable, el actual pasa a apoyo.' : '' ?></p>
                                                <button class="btn-primary" type="submit"><i class="ti ti-user-plus"></i>Asignar</button>
                                            </form>
                                        </details>
                                    <?php endif; ?>
                                <?php endif; ?>
                            </section>
                        <?php endif; ?>

                        <?php if (SOLICITUD_TAREAS && ($tasks || ($puedeGestionar && $abierta))): ?>
                            <section class="panel-card side-card" id="tareas">
                                <div class="panel-card-title"><i class="ti ti-checklist"></i>Tareas <?php if ($tasks): ?><span class="count-pill"><?= $tareasHechas ?>/<?= count($tasks) ?></span><?php endif; ?></div>
                                <?php if ($tasks): ?>
                                    <div class="task-progress" role="progressbar" aria-valuemin="0" aria-valuemax="<?= count($tasks) ?>" aria-valuenow="<?= $tareasHechas ?>" aria-label="Tareas completadas">
                                        <span style="width: <?= (int) round(100 * $tareasHechas / count($tasks)) ?>%"></span>
                                    </div>
                                    <ul class="task-list">
                                        <?php foreach ($tasks as $task): ?>
                                            <?php
                                            $hecha = $task['completada_en'] !== null;
                                            $diasTarea = !$hecha && $task['fecha_limite'] ? dias_hasta((string) $task['fecha_limite']) : null;
                                            $puedeMarcar = $abierta && can_check_task($user, $detail, $task);
                                            $esMia = (int) ($task['usuario_id'] ?? 0) === (int) $user['id'];
                                            ?>
                                            <li class="task-item<?= $hecha ? ' is-done' : '' ?><?= $esMia && !$hecha ? ' is-mine' : '' ?>">
                                                <?php if ($puedeMarcar): ?>
                                                    <form method="post" class="task-check-form"><?= csrf_field() ?>
                                                        <input type="hidden" name="action" value="marcar_tarea">
                                                        <input type="hidden" name="solicitud_id" value="<?= (int) $detail['id'] ?>">
                                                        <input type="hidden" name="tarea_id" value="<?= (int) $task['id'] ?>">
                                                        <button type="submit" class="task-check" title="<?= $hecha ? 'Reabrir tarea' : 'Marcar como hecha' ?>" aria-label="<?= $hecha ? 'Reabrir' : 'Completar' ?>: <?= e($task['titulo']) ?>"><i class="ti ti-<?= $hecha ? 'square-check-filled' : 'square' ?>"></i></button>
                                                    </form>
                                                <?php else: ?>
                                                    <span class="task-check is-static"><i class="ti ti-<?= $hecha ? 'square-check-filled' : 'square' ?>"></i></span>
                                                <?php endif; ?>
                                                <div class="task-body">
                                                    <span class="task-title"><?= e($task['titulo']) ?></span>
                                                    <small class="task-meta">
                                                        <?php if ($task['asignado']): ?><span><i class="ti ti-user"></i><?= e($task['asignado']) ?><?= $esMia ? ' (tu)' : '' ?></span><?php endif; ?>
                                                        <?php if ($hecha): ?>
                                                            <span><i class="ti ti-check"></i><?= e(date('d/m/Y', strtotime((string) $task['completada_en']))) ?><?= $task['completada_por_nombre'] ? ' · ' . e($task['completada_por_nombre']) : '' ?></span>
                                                        <?php elseif ($task['fecha_limite']): ?>
                                                            <span class="<?= $diasTarea !== null && $diasTarea < 0 ? 'is-late' : ($diasTarea !== null && $diasTarea <= 2 ? 'is-soon' : '') ?>"><i class="ti ti-calendar-due"></i><?= e(date('d/m/Y', strtotime((string) $task['fecha_limite']))) ?><?= $diasTarea !== null && $diasTarea < 0 ? ' · vencida' : '' ?></span>
                                                        <?php endif; ?>
                                                    </small>
                                                </div>
                                                <?php if ($puedeGestionar && $abierta): ?>
                                                    <form method="post" onsubmit="return confirm('¿Eliminar la tarea?');"><?= csrf_field() ?>
                                                        <input type="hidden" name="action" value="eliminar_tarea">
                                                        <input type="hidden" name="solicitud_id" value="<?= (int) $detail['id'] ?>">
                                                        <input type="hidden" name="tarea_id" value="<?= (int) $task['id'] ?>">
                                                        <button type="submit" class="btn-icon is-ghost" title="Eliminar tarea" aria-label="Eliminar: <?= e($task['titulo']) ?>"><i class="ti ti-trash"></i></button>
                                                    </form>
                                                <?php endif; ?>
                                            </li>
                                        <?php endforeach; ?>
                                    </ul>
                                <?php else: ?>
                                    <p class="team-empty"><i class="ti ti-list-check"></i>Divide el trabajo en pasos y asigna cada uno a alguien del programa.</p>
                                <?php endif; ?>

                                <?php if ($puedeGestionar && $abierta): ?>
                                    <details class="side-form" <?= $tasks ? '' : 'open' ?>>
                                        <summary><i class="ti ti-plus"></i>Nueva tarea<i class="ti ti-chevron-down side-form-chev"></i></summary>
                                        <form method="post" class="task-form"><?= csrf_field() ?>
                                            <input type="hidden" name="action" value="crear_tarea">
                                            <input type="hidden" name="solicitud_id" value="<?= (int) $detail['id'] ?>">
                                            <div class="form-group">
                                                <label class="form-label" for="tarea_titulo">Tarea</label>
                                                <input class="form-control" id="tarea_titulo" name="titulo" maxlength="255" required placeholder="Ej.: solicitar 3 cotizaciones">
                                            </div>
                                            <div class="form-group">
                                                <label class="form-label" for="tarea_usuario">Asignar a <small>(solo personal de <?= e($detail['programa_destino'] ?: 'el programa') ?>)</small></label>
                                                <select class="form-control" id="tarea_usuario" name="usuario_id">
                                                    <option value="">Sin asignar</option>
                                                    <?php foreach ($taskAssignees as $persona): ?>
                                                        <option value="<?= (int) $persona['id'] ?>"><?= e($persona['nombre']) ?><?= (int) $persona['id'] === (int) $user['id'] ? ' (yo)' : '' ?> · <?= e(staff_load_label($persona)) ?></option>
                                                    <?php endforeach; ?>
                                                </select>
                                                <?php if ($puedeDelegar): ?><small class="form-hint">Si no esta en el equipo, se suma como apoyo para que vea la solicitud.</small><?php endif; ?>
                                            </div>
                                            <div class="form-group">
                                                <label class="form-label" for="tarea_fecha">Fecha limite (opcional)</label>
                                                <input class="form-control" type="date" id="tarea_fecha" name="fecha_limite" min="<?= e(date('Y-m-d')) ?>">
                                            </div>
                                            <button class="btn-primary" type="submit"><i class="ti ti-plus"></i>Agregar tarea</button>
                                        </form>
                                    </details>
                                <?php endif; ?>
                            </section>
                        <?php endif; ?>
                    </aside>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </main>
</div>
<script src="assets/js/app.js?v=<?= (int) @filemtime(__DIR__ . '/assets/js/app.js') ?>"></script>
</body>
</html>
