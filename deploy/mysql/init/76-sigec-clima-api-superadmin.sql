-- Experimentos (SIGEC): la sincronizacion con la API del ICC paso de gestionar_clima (spatie) a
-- sigec.clima_api.gestionar (portal), que la migracion de Laravel crea sin darselo a nadie.
-- Se asigna al rol Superadmin del portal. Los usuarios con es_superadmin = 1 ya lo tienen por
-- Gate::before (entran como "administrador"); esto lo deja visible en Roles y permisos.
-- AUD-2026-006/B-1. Idempotente.
-- Espejo de deploy/mysql/migrations/20261207_sigec_clima_api_superadmin.sql
USE usuarios_menu;

INSERT IGNORE INTO permisos (nombre_permiso, descripcion)
VALUES ('sigec.clima_api.gestionar', 'Conexion con la API del ICC en Clima (configurar, probar y sincronizar)');

INSERT IGNORE INTO rol_permiso (rol_id, permiso_id)
SELECT r.id, p.id
FROM roles r
JOIN permisos p ON p.nombre_permiso = 'sigec.clima_api.gestionar'
WHERE r.nombre_rol = 'Superadmin';
