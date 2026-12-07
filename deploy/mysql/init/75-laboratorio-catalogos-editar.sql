-- Cengilabs: la edición de catálogos (análisis, métodos, equipos, campos y tipos de muestra)
-- pasó de laboratorio.analisis.editar a laboratorio.catalogos.editar (commit 8d0c0b6).
-- sembrar_permisos_base() solo crea el permiso; sin esto ningún rol lo tendría tras desplegar.
-- Se asigna a los roles que lo traen en laboratorio/config/roles_laboratorio.php
-- (Superadmin y Jefe de laboratorio). AUD-2026-006/M-1. Idempotente.
-- Espejo de deploy/mysql/migrations/20261207_laboratorio_catalogos_editar.sql
USE usuarios_menu;

INSERT IGNORE INTO permisos (nombre_permiso, descripcion)
VALUES ('laboratorio.catalogos.editar', 'Editar catálogos de análisis y de tipos de muestra');

INSERT IGNORE INTO rol_permiso (rol_id, permiso_id)
SELECT r.id, p.id
FROM roles r
JOIN permisos p ON p.nombre_permiso = 'laboratorio.catalogos.editar'
WHERE r.nombre_rol IN ('Superadmin', 'Jefe de laboratorio');
