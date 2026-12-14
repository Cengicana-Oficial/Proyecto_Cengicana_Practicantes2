<?php
/**
 * Tablas que forman la ficha propia del instructor (CV, documentos, código): se borran
 * junto con él. Cualquier otra tabla con instructor_id es historial y bloquea el borrado.
 */
const CENGI_INSTRUCTOR_TABLAS_FICHA = [
    'instructor_cv_digital', 'instructor_cv_enlaces', 'instructor_cv_historial',
    'instructor_documentos', 'instructor_codigos_secuencia_auditoria',
];

/**
 * El llamador mantiene la transacción para proteger comprobación y borrado.
 * Devuelve las rutas de archivos de la ficha (CV, foto, documentos) para borrarlas
 * del disco con cengi_instructor_limpiar_archivos() después del commit.
 */
function cengi_instructor_eliminar(PDO $db, int $id): array
{
    if (!$db->inTransaction()) throw new LogicException('Se requiere una transacción.');
    $stmt = $db->prepare('SELECT id, cv_path FROM instructores WHERE id = ? FOR UPDATE');
    $stmt->execute([$id]);
    $instructor = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($id < 1 || !$instructor) throw new InvalidArgumentException('El instructor ya no existe.');

    // Incluye relaciones sin clave foránea y las que utilicen otro nombre de columna.
    $relaciones = $db->query("SELECT c.TABLE_NAME AS tabla, c.COLUMN_NAME AS columna
        FROM information_schema.COLUMNS c
        JOIN information_schema.TABLES t ON t.TABLE_SCHEMA=c.TABLE_SCHEMA AND t.TABLE_NAME=c.TABLE_NAME
        WHERE c.TABLE_SCHEMA=DATABASE() AND t.TABLE_TYPE='BASE TABLE' AND c.COLUMN_NAME='instructor_id'
        UNION SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE
        WHERE TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_NAME='instructores'")->fetchAll(PDO::FETCH_ASSOC);
    $ficha = [];
    foreach ($relaciones as $r) {
        if (in_array($r['tabla'], CENGI_INSTRUCTOR_TABLAS_FICHA, true) && $r['columna'] === 'instructor_id') {
            $ficha[$r['tabla']] = true;
            continue;
        }
        $tabla = '`' . str_replace('`', '``', $r['tabla']) . '`';
        $columna = '`' . str_replace('`', '``', $r['columna']) . '`';
        // Un enlace de evaluación sin respuestas no es historial (queda al quitarlo de un curso).
        $sinRespuestas = $r['tabla'] === 'enlaces_evaluacion_instructor'
            ? ' AND EXISTS(SELECT 1 FROM evaluaciones_instructor ei WHERE ei.enlace_id = ' . $tabla . '.id)' : '';
        $stmt = $db->prepare("SELECT $columna FROM $tabla WHERE $columna = ?$sinRespuestas LIMIT 1 FOR UPDATE");
        $stmt->execute([$id]);
        if ($stmt->fetchColumn() !== false) {
            throw new InvalidArgumentException('No se puede eliminar: el instructor tiene historial de cursos, sesiones, planificación o evaluaciones. Puedes desactivarlo para conservarlo.');
        }
    }

    $archivos = [];
    if (!empty($instructor['cv_path'])) $archivos[] = $instructor['cv_path'];
    if (isset($ficha['instructor_documentos'])) {
        $q = $db->prepare('SELECT ruta FROM instructor_documentos WHERE instructor_id = ?');
        $q->execute([$id]);
        $archivos = array_merge($archivos, $q->fetchAll(PDO::FETCH_COLUMN));
    }
    if (isset($ficha['instructor_cv_digital'])) {
        $q = $db->prepare('SELECT datos FROM instructor_cv_digital WHERE instructor_id = ?');
        $q->execute([$id]);
        $datos = json_decode((string) $q->fetchColumn(), true);
        if (!empty($datos['foto'])) $archivos[] = $datos['foto'];
    }
    foreach (array_keys($ficha) as $tabla) {
        $db->prepare('DELETE FROM `' . $tabla . '` WHERE instructor_id = ?')->execute([$id]);
    }
    $db->prepare('DELETE FROM enlaces_evaluacion_instructor WHERE instructor_id = ?')->execute([$id]);
    $db->prepare('DELETE FROM instructores WHERE id = ?')->execute([$id]);
    return array_values(array_unique(array_filter($archivos, 'strlen')));
}

/** Borra del disco los archivos devueltos por cengi_instructor_eliminar(); solo dentro de uploads/instructores. */
function cengi_instructor_limpiar_archivos(array $rutas): void
{
    $base = realpath(__DIR__ . '/../uploads/instructores');
    if (!$base) return;
    foreach ($rutas as $ruta) {
        $url = cengi_normalizar_url_archivo($ruta);
        $path = strpos($url, '/uploads/') === 0 ? realpath(__DIR__ . '/..' . $url) : false;
        if ($path && strpos($path, $base . DIRECTORY_SEPARATOR) === 0 && is_file($path)) @unlink($path);
    }
}
