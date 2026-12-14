-- Visitas (visitas/): gestion de visitas, contactos, formularios de visitantes, pagos del
-- museo y reservas de salon en CengiSalas, sobre la base MySQL cengi_visitas (17-visitas-schema.sql).
-- Equivale a lo que la rama dev-edgar habia llevado a Supabase (30-41_visit*.sql y
-- visitas/database/2026*.sql). Idempotente: lo aplica deploy/mysql/actualizar-bd.sh.

SET NAMES utf8mb4;
USE cengi_visitas;

DROP PROCEDURE IF EXISTS cv_agregar_columna;
DELIMITER //
CREATE PROCEDURE cv_agregar_columna(IN p_tabla VARCHAR(64), IN p_columna VARCHAR(64), IN p_definicion TEXT)
BEGIN
  IF NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = p_tabla AND COLUMN_NAME = p_columna) THEN
    SET @cv_sql = CONCAT('ALTER TABLE `', p_tabla, '` ADD COLUMN `', p_columna, '` ', p_definicion);
    PREPARE cv_stmt FROM @cv_sql;
    EXECUTE cv_stmt;
    DEALLOCATE PREPARE cv_stmt;
  END IF;
END //
DELIMITER ;

CALL cv_agregar_columna('solicitudes', 'tipo_visita', "ENUM('cengicana','museo_azucar') NOT NULL DEFAULT 'cengicana' AFTER id_solicitante");
CALL cv_agregar_columna('solicitudes', 'fecha_subida_pdf', 'DATETIME NULL DEFAULT CURRENT_TIMESTAMP');
CALL cv_agregar_columna('solicitudes', 'fecha_envio_correo', 'DATETIME NULL');
CALL cv_agregar_columna('aprobacion_solicitud', 'comentario', 'TEXT NULL');
CALL cv_agregar_columna('aprobadores', 'estado', 'TINYINT NULL DEFAULT 1');
CALL cv_agregar_columna('areas_interes', 'profesional_area', "VARCHAR(150) NOT NULL DEFAULT ''");
CALL cv_agregar_columna('solicitantes', 'estado', 'TINYINT NULL DEFAULT 1');
CALL cv_agregar_columna('solicitud_museo', 'fecha_subida_pdf', 'DATETIME NULL');
CALL cv_agregar_columna('solicitud_museo', 'fecha_registro', 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP');
CALL cv_agregar_columna('solicitud_museo', 'pago_token', 'VARCHAR(64) NULL');
CALL cv_agregar_columna('solicitud_museo', 'ruta_comprobante_pago', 'VARCHAR(500) NULL');
CALL cv_agregar_columna('solicitud_museo', 'nombre_comprobante_pago', 'VARCHAR(255) NULL');
CALL cv_agregar_columna('solicitud_museo', 'fecha_comprobante_pago', 'DATETIME NULL');
CALL cv_agregar_columna('solicitud_museo', 'fecha_envio_formulario_pago', 'DATETIME NULL');
CALL cv_agregar_columna('solicitud_museo', 'correo_formulario_pago_enviado', 'TINYINT NOT NULL DEFAULT 0');
CALL cv_agregar_columna('solicitud_museo', 'monto_pagado', 'DECIMAL(10,2) NULL');
CALL cv_agregar_columna('solicitud_museo', 'observacion_pago', 'VARCHAR(1000) NULL');
CALL cv_agregar_columna('solicitud_museo', 'fecha_pago', 'DATETIME NULL');
CALL cv_agregar_columna('solicitud_museo', 'pago_actualizado_por', 'VARCHAR(150) NULL');
CALL cv_agregar_columna('solicitud_museo', 'pago_actualizado_en', 'DATETIME NULL');

DROP PROCEDURE IF EXISTS cv_agregar_columna;

-- Token del formulario de pago (unico cuando existe; MySQL admite varios NULL en un UNIQUE).
SET @cv_idx = (SELECT COUNT(*) FROM information_schema.STATISTICS
               WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'solicitud_museo' AND INDEX_NAME = 'ux_solicitud_museo_pago_token');
SET @cv_sql = IF(@cv_idx = 0, 'CREATE UNIQUE INDEX ux_solicitud_museo_pago_token ON solicitud_museo (pago_token)', 'SELECT 1');
PREPARE cv_stmt FROM @cv_sql; EXECUTE cv_stmt; DEALLOCATE PREPARE cv_stmt;

CREATE TABLE IF NOT EXISTS solicitud_gestion_visita (
  id_solicitud INT NOT NULL PRIMARY KEY,
  agenda_nombre VARCHAR(255) NULL,
  agenda_ruta VARCHAR(500) NULL,
  notif_areas_at DATETIME NULL,
  notif_institucion_at DATETIME NULL,
  contacto_guardado_at DATETIME NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT solicitud_gestion_visita_solicitud_fk FOREIGN KEY (id_solicitud) REFERENCES solicitudes(id_solicitud) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS solicitud_eventos_visita (
  id_evento BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  id_solicitud INT NOT NULL,
  tipo VARCHAR(60) NOT NULL,
  descripcion TEXT NOT NULL,
  actor VARCHAR(190) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_eventos_visita_solicitud (id_solicitud, created_at),
  CONSTRAINT solicitud_eventos_visita_solicitud_fk FOREIGN KEY (id_solicitud) REFERENCES solicitudes(id_solicitud) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS solicitud_fotos_visita (
  id_foto BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  id_solicitud INT NOT NULL,
  nombre_archivo VARCHAR(255) NOT NULL,
  ruta_archivo VARCHAR(500) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_fotos_visita_solicitud (id_solicitud),
  CONSTRAINT solicitud_fotos_visita_solicitud_fk FOREIGN KEY (id_solicitud) REFERENCES solicitudes(id_solicitud) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS solicitud_formularios_visitantes (
  id_formulario BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  id_solicitud INT NOT NULL,
  token_hash VARCHAR(64) NOT NULL,
  token_hint VARCHAR(12) NOT NULL DEFAULT '',
  fecha_creacion DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  fecha_envio DATETIME NULL,
  fecha_expiracion DATETIME NULL,
  fecha_completado DATETIME NULL,
  listado_ruta VARCHAR(500) NULL,
  listado_nombre VARCHAR(255) NULL,
  UNIQUE KEY solicitud_formularios_visitantes_solicitud_key (id_solicitud),
  UNIQUE KEY solicitud_formularios_visitantes_token_key (token_hash),
  CONSTRAINT solicitud_formularios_visitantes_solicitud_fk FOREIGN KEY (id_solicitud) REFERENCES solicitudes(id_solicitud) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS solicitud_visitantes (
  id_visitante BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  id_solicitud INT NOT NULL,
  nombre_completo VARCHAR(180) NOT NULL,
  orden INT NOT NULL DEFAULT 1,
  fecha_registro DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY solicitud_visitantes_orden_key (id_solicitud, orden),
  CONSTRAINT solicitud_visitantes_solicitud_fk FOREIGN KEY (id_solicitud) REFERENCES solicitudes(id_solicitud) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS contactos_visita (
  id_contacto INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  tipo ENUM('interno','externo') NOT NULL,
  nombre VARCHAR(150) NOT NULL,
  correo VARCHAR(150) NULL,
  telefono VARCHAR(30) NULL,
  institucion VARCHAR(200) NULL,
  cargo VARCHAR(120) NULL,
  id_area INT NULL,
  recibe_notificaciones TINYINT NOT NULL DEFAULT 1,
  notas VARCHAR(500) NULL,
  estado TINYINT NOT NULL DEFAULT 1,
  creado_por VARCHAR(150) NULL,
  creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  actualizado_por VARCHAR(150) NULL,
  actualizado_en DATETIME NULL,
  -- Correo unico por tipo y area entre los contactos activos (en Postgres era un indice parcial).
  correo_activo VARCHAR(320) GENERATED ALWAYS AS (IF(estado = 1 AND correo IS NOT NULL, CONCAT(tipo, ':', LOWER(correo), ':', COALESCE(id_area, 0)), NULL)) STORED,
  UNIQUE KEY ux_contactos_visita_correo (correo_activo),
  KEY ix_contactos_visita_tipo_estado (tipo, estado),
  CONSTRAINT contactos_visita_area_fk FOREIGN KEY (id_area) REFERENCES areas_interes(id_area)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Salon de CengiSalas reservado para una visita (la reserva vive en cengi_salas).
CREATE TABLE IF NOT EXISTS solicitud_reservas_cengisalas (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  id_solicitud INT NOT NULL,
  request_code VARCHAR(30) NOT NULL,
  space_id BIGINT NOT NULL,
  space_name VARCHAR(160) NOT NULL,
  configuration_id BIGINT NOT NULL,
  configuration_name VARCHAR(120) NOT NULL,
  hora_fin TIME NOT NULL,
  created_by VARCHAR(191) NULL,
  created_by_profile_id VARCHAR(36) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY solicitud_reservas_cengisalas_solicitud_key (id_solicitud),
  CONSTRAINT solicitud_reservas_cengisalas_solicitud_fk FOREIGN KEY (id_solicitud) REFERENCES solicitudes(id_solicitud) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Limite de envios del formulario publico por IP y por correo (AUD-2026-004/M-2).
CREATE TABLE IF NOT EXISTS limites_publicos (
  clave VARCHAR(100) NOT NULL,
  ventana DATETIME NOT NULL,
  intentos INT NOT NULL DEFAULT 0,
  PRIMARY KEY (clave, ventana)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Estados del flujo de gestion y anulacion de pagos.
INSERT INTO estados (nombre_estado) SELECT 'CANCELADO' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM estados WHERE UPPER(TRIM(nombre_estado)) = 'CANCELADO');
INSERT INTO estados (nombre_estado) SELECT 'ORGANIZANDO' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM estados WHERE UPPER(TRIM(nombre_estado)) = 'ORGANIZANDO');
INSERT INTO estados (nombre_estado) SELECT 'REVISION_DIRECTOR' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM estados WHERE UPPER(TRIM(nombre_estado)) = 'REVISION_DIRECTOR');
INSERT INTO estados (nombre_estado) SELECT 'NOTIFICADO' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM estados WHERE UPPER(TRIM(nombre_estado)) = 'NOTIFICADO');
INSERT INTO estado_pago (nombre_estado_pago) SELECT 'ANULADO' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM estado_pago WHERE UPPER(TRIM(nombre_estado_pago)) = 'ANULADO');

-- Museo del Azucar como area seleccionable (visitas/database/20260918_area_museo_azucar.sql).
UPDATE areas_interes SET estado = 1,
  correo_area = CASE WHEN correo_area IS NULL OR TRIM(correo_area) = '' THEN 'scapacitacion@cengicana.org' ELSE correo_area END
WHERE LOWER(TRIM(nombre_area)) = LOWER('Museo del Azúcar');
INSERT INTO areas_interes (nombre_area, estado, correo_area)
SELECT 'Museo del Azúcar', 1, 'scapacitacion@cengicana.org' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM areas_interes WHERE LOWER(TRIM(nombre_area)) = LOWER('Museo del Azúcar'));
