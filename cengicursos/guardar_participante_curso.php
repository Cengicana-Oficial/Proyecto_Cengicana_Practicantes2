<?php
require_once "revisar_permisos.php";
require_once "conexion.php";
require_once __DIR__ . '/inscripcion_registro.php';

cengi_require_admin("ver_cursos.php");

$db = conectar();

$cui = trim((string) ($_POST['cui'] ?? ''));
$nombre = trim((string) ($_POST['nombre'] ?? ''));
$ingenioID = (int) ($_POST['ingenio'] ?? 0);
$cursoID = (int) ($_POST['curso'] ?? 0);
$area = trim((string) ($_POST['area'] ?? ''));
$puesto = trim((string) ($_POST['puesto'] ?? ''));
$correo = trim((string) ($_POST['correo'] ?? ''));
$gradoAcademico = trim((string) ($_POST['grado_academico'] ?? ''));
$telefono = trim((string) ($_POST['telefono'] ?? ''));
$usuarioID = cengi_usuario_actual_id();
// Desde el modal de "Seguimiento por curso" se vuelve a esa misma pantalla
// para poder seguir inscribiendo; desde agregar_participantes1.php se
// mantiene el flujo hacia Inscripciones y pagos.
$volverSeguimiento = ($_POST['volver'] ?? '') === 'seguimiento';
$urlSeguimiento = "ver_participante_curso.php?id=" . $cursoID;

if (!cengi_ve_todo_por_rol_o_ingenio()) {
    $ingenioID = cengi_ingenio_id_actual();
}

if (
    $nombre === '' ||
    $ingenioID <= 0 ||
    $cursoID <= 0 ||
    $area === '' ||
    $puesto === ''
) {
    header("Location: " . ($volverSeguimiento
        ? $urlSeguimiento . "&error=participante_datos#participantes"
        : "agregar_participantes1.php?curso_id=" . $cursoID));
    exit;
}

if ($correo !== '' && !filter_var($correo, FILTER_VALIDATE_EMAIL)) {
    header("Location: " . ($volverSeguimiento
        ? $urlSeguimiento . "&error=participante_correo#participantes"
        : "agregar_participantes1.php?curso_id=" . $cursoID . "&error=correo"));
    exit;
}

$stmtBuscarParticipante = $db->prepare("
    SELECT id
    FROM participantes
    WHERE cui_participantes = ?
    LIMIT 1
");

$stmtInsertParticipante = $db->prepare("
    INSERT INTO participantes (
        ingenio_id,
        usuarios_id,
        cui_participantes,
        nombre_participantes,
        puesto_participantes,
        area_participantes,
        correo_participantes,
        grado_academico_participantes,
        telefono_participantes,
        estado_participantes,
        creado
    )
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1, NOW())
");

$stmtActualizarParticipante = $db->prepare("
    UPDATE participantes
    SET
        ingenio_id = ?,
        usuarios_id = ?,
        nombre_participantes = ?,
        puesto_participantes = ?,
        area_participantes = ?,
        correo_participantes = COALESCE(NULLIF(?, ''), correo_participantes),
        grado_academico_participantes = COALESCE(NULLIF(?, ''), grado_academico_participantes),
        telefono_participantes = COALESCE(NULLIF(?, ''), telefono_participantes),
        estado_participantes = 1,
        actualizado = NOW()
    WHERE id = ?
");

$stmtBuscarAsignacion = $db->prepare("
    SELECT id
    FROM asignaciones
    WHERE participantes_id = ?
      AND cursos_id = ?
    LIMIT 1
");

$stmtInsertAsignacion = $db->prepare("
    INSERT INTO asignaciones (
        participantes_id,
        usuarios_id,
        cursos_id,
        estado_asignaciones,
        creado
    )
    VALUES (?, ?, ?, 1, NOW())
");

$stmtActualizarAsignacion = $db->prepare("
    UPDATE asignaciones
    SET
        usuarios_id = ?,
        estado_asignaciones = 1,
        actualizado = NOW()
    WHERE id = ?
");

try {
    $db->beginTransaction();

    // El CUI es opcional: si no se proporciona se asigna un correlativo
    // generado con formato "NNNND" que continua a partir del ultimo usado
    // (ver cengi_cui_nd_generar() en conexion.php).
    if ($cui === '') {
        $cui = cengi_cui_nd_generar($db);
    }

    $stmtBuscarParticipante->execute([$cui]);
    $participanteID = $stmtBuscarParticipante->fetchColumn();

    if ($participanteID) {
        $stmtActualizarParticipante->execute([
            $ingenioID,
            $usuarioID,
            $nombre,
            $puesto,
            $area,
            $correo,
            $gradoAcademico,
            $telefono,
            $participanteID,
        ]);
    } else {
        $stmtInsertParticipante->execute([
            $ingenioID,
            $usuarioID,
            $cui,
            $nombre,
            $puesto,
            $area,
            $correo,
            $gradoAcademico,
            $telefono,
        ]);
        $participanteID = (int) $db->lastInsertId();
    }

    cengi_ins_alta_curso($db, $participanteID, $cursoID);

    $db->commit();
} catch (Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    if ($volverSeguimiento) {
        header("Location: " . $urlSeguimiento . "&error=asignacion#participantes");
        exit;
    }
}

if ($volverSeguimiento) {
    header("Location: " . $urlSeguimiento . "&mensaje=participante_agregado#participantes");
    exit;
}

header("Location: inscripciones.php?curso=" . $cursoID);
exit;
?>
