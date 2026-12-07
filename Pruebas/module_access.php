<?php
// Lectura para el menu central: no inicia ni modifica la sesion.
function tech_module_has_access(int $userId): bool {
    if ($userId < 1) return false;
    try {
        require_once __DIR__ . '/Conexion.php';
        $stmt = tech_mysql()->prepare("SELECT 1 FROM user_access WHERE user_id=? AND (rol='admin' OR (rol='profesional' AND area<>'' AND area<>'Todas'))");
        $stmt->execute([$userId]);
        return (bool) $stmt->fetchColumn();
    } catch (Throwable $e) {
        error_log('Servicios Técnicos: no se pudo consultar el acceso del menú.');
        return false;
    }
}
