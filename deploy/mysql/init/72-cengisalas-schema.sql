-- CengiSalas (reserva de salones) sobre MySQL. Reemplaza el esquema de Supabase
-- (cengisalas/database/supabase, retirado). Idempotente: deploy/mysql/actualizar-bd.sh lo
-- aplica sobre una base existente y en un volumen nuevo corre como parte de init/.
-- Usuarios, roles y permisos salen de usuarios_menu (cengisalas_module_access); aqui solo se
-- guarda el perfil operativo (institucion/area) de cada cuenta del portal.
-- Fechas y horas en hora de Guatemala (el servidor MySQL corre en -06:00).

SET NAMES utf8mb4;

CREATE DATABASE IF NOT EXISTS cengi_salas CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE cengi_salas;

CREATE TABLE IF NOT EXISTS organizations (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  code VARCHAR(60) NOT NULL,
  name VARCHAR(190) NOT NULL,
  can_request_refreshments TINYINT(1) NOT NULL DEFAULT 0,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY organizations_code_key (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS departments (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT NOT NULL,
  name VARCHAR(190) NOT NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY departments_org_name_key (organization_id, name),
  CONSTRAINT departments_org_fk FOREIGN KEY (organization_id) REFERENCES organizations(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Perfil de CengiSalas de una cuenta del portal (usuarios_menu.usuarios.id).
CREATE TABLE IF NOT EXISTS profiles (
  portal_user_id INT NOT NULL PRIMARY KEY,
  full_name VARCHAR(190) NOT NULL,
  email VARCHAR(190) NULL,
  organization_id BIGINT NULL,
  department_id BIGINT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT profiles_org_fk FOREIGN KEY (organization_id) REFERENCES organizations(id),
  CONSTRAINT profiles_dept_fk FOREIGN KEY (department_id) REFERENCES departments(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS meeting_types (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  code VARCHAR(60) NOT NULL,
  name VARCHAR(190) NOT NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  UNIQUE KEY meeting_types_code_key (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS configuration_types (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  code VARCHAR(60) NOT NULL,
  name VARCHAR(190) NOT NULL,
  description TEXT NULL,
  image_path VARCHAR(255) NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  UNIQUE KEY configuration_types_code_key (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS refreshments (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  code VARCHAR(60) NOT NULL,
  name VARCHAR(190) NOT NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  UNIQUE KEY refreshments_code_key (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rooms (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  code VARCHAR(60) NOT NULL,
  name VARCHAR(190) NOT NULL,
  location VARCHAR(190) NULL,
  description TEXT NULL,
  hourly_consumption_kwh DECIMAL(10,2) NOT NULL DEFAULT 0,
  allows_usage_cost TINYINT(1) NOT NULL DEFAULT 0,
  cost_one_hour DECIMAL(12,2) NULL,
  cost_four_to_eight_hours DECIMAL(12,2) NULL,
  cost_extra_hour_after_eight DECIMAL(12,2) NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_by VARCHAR(36) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY rooms_code_key (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS spaces (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  code VARCHAR(60) NOT NULL,
  name VARCHAR(190) NOT NULL,
  space_type ENUM('single','combined') NOT NULL DEFAULT 'single',
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_by VARCHAR(36) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY spaces_code_key (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS space_rooms (
  space_id BIGINT NOT NULL,
  room_id BIGINT NOT NULL,
  PRIMARY KEY (space_id, room_id),
  CONSTRAINT space_rooms_space_fk FOREIGN KEY (space_id) REFERENCES spaces(id) ON DELETE CASCADE,
  CONSTRAINT space_rooms_room_fk FOREIGN KEY (room_id) REFERENCES rooms(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS space_capacities (
  space_id BIGINT NOT NULL,
  configuration_type_id BIGINT NOT NULL,
  capacity INT NOT NULL,
  PRIMARY KEY (space_id, configuration_type_id),
  CONSTRAINT space_capacities_space_fk FOREIGN KEY (space_id) REFERENCES spaces(id) ON DELETE CASCADE,
  CONSTRAINT space_capacities_conf_fk FOREIGN KEY (configuration_type_id) REFERENCES configuration_types(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS paid_space_offerings (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  code ENUM('MAIN_HALL','TRAINING_HALL','EXECUTIVE_HALL') NOT NULL,
  name VARCHAR(190) NOT NULL,
  description TEXT NULL,
  allocation_mode ENUM('combined','either','single') NOT NULL,
  capacities JSON NOT NULL,
  price_one_hour DECIMAL(12,2) NOT NULL DEFAULT 0,
  price_four_to_eight_hours DECIMAL(12,2) NOT NULL DEFAULT 0,
  price_extra_hour_after_eight DECIMAL(12,2) NOT NULL DEFAULT 0,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY paid_space_offerings_code_key (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS meetings (
  id CHAR(36) NOT NULL PRIMARY KEY,
  request_code VARCHAR(30) NOT NULL,
  requested_by VARCHAR(36) NULL,
  requester_name VARCHAR(190) NOT NULL,
  requester_email VARCHAR(190) NULL,
  contact_name VARCHAR(190) NULL,
  contact_email VARCHAR(190) NULL,
  contact_phone VARCHAR(40) NULL,
  request_source ENUM('registered','public','paid') NOT NULL DEFAULT 'registered',
  paid_offering_code VARCHAR(40) NULL,
  quoted_amount DECIMAL(12,2) NULL,
  payment_status ENUM('pending','quoted','paid','cancelled') NOT NULL DEFAULT 'pending',
  request_organization_id BIGINT NOT NULL,
  request_department_id BIGINT NULL,
  meeting_type_id BIGINT NOT NULL,
  configuration_type_id BIGINT NOT NULL,
  title VARCHAR(180) NOT NULL,
  description TEXT NULL,
  observations VARCHAR(1000) NULL,
  attendees INT NOT NULL,
  recurrence_type ENUM('none','weekly','biweekly','monthly','custom') NOT NULL DEFAULT 'none',
  recurrence_interval INT NOT NULL DEFAULT 1,
  recurrence_end_date DATE NULL,
  timezone VARCHAR(60) NOT NULL DEFAULT 'America/Guatemala',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY meetings_request_code_key (request_code),
  KEY meetings_requested_by_idx (requested_by),
  KEY meetings_contact_email_idx (contact_email, created_at),
  CONSTRAINT meetings_org_fk FOREIGN KEY (request_organization_id) REFERENCES organizations(id),
  CONSTRAINT meetings_dept_fk FOREIGN KEY (request_department_id) REFERENCES departments(id),
  CONSTRAINT meetings_type_fk FOREIGN KEY (meeting_type_id) REFERENCES meeting_types(id),
  CONSTRAINT meetings_conf_fk FOREIGN KEY (configuration_type_id) REFERENCES configuration_types(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS meeting_occurrences (
  id CHAR(36) NOT NULL PRIMARY KEY,
  meeting_id CHAR(36) NOT NULL,
  space_id BIGINT NOT NULL,
  configuration_type_id BIGINT NOT NULL,
  starts_at DATETIME NOT NULL,
  ends_at DATETIME NOT NULL,
  status ENUM('pending','approved','rejected','cancelled') NOT NULL DEFAULT 'pending',
  paid_offering_code VARCHAR(40) NULL,
  quoted_amount DECIMAL(12,2) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY occurrences_meeting_start_key (meeting_id, starts_at),
  KEY occurrences_range_idx (starts_at, ends_at),
  CONSTRAINT occurrences_meeting_fk FOREIGN KEY (meeting_id) REFERENCES meetings(id) ON DELETE CASCADE,
  CONSTRAINT occurrences_space_fk FOREIGN KEY (space_id) REFERENCES spaces(id),
  CONSTRAINT occurrences_conf_fk FOREIGN KEY (configuration_type_id) REFERENCES configuration_types(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS meeting_refreshments (
  meeting_id CHAR(36) NOT NULL,
  refreshment_id BIGINT NOT NULL,
  quantity INT NULL,
  notes TEXT NULL,
  PRIMARY KEY (meeting_id, refreshment_id),
  CONSTRAINT meeting_refreshments_meeting_fk FOREIGN KEY (meeting_id) REFERENCES meetings(id) ON DELETE CASCADE,
  CONSTRAINT meeting_refreshments_ref_fk FOREIGN KEY (refreshment_id) REFERENCES refreshments(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS maintenance_events (
  id CHAR(36) NOT NULL PRIMARY KEY,
  room_id BIGINT NOT NULL,
  title VARCHAR(190) NOT NULL DEFAULT 'Mantenimiento',
  reason TEXT NOT NULL,
  starts_at DATETIME NOT NULL,
  ends_at DATETIME NOT NULL,
  all_day TINYINT(1) NOT NULL DEFAULT 0,
  status ENUM('scheduled','cancelled','completed') NOT NULL DEFAULT 'scheduled',
  created_by VARCHAR(36) NULL,
  cancelled_by VARCHAR(36) NULL,
  cancelled_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT maintenance_room_fk FOREIGN KEY (room_id) REFERENCES rooms(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Ocupacion por salon fisico. MySQL no tiene restricciones de exclusion: la API valida el
-- traslape dentro de la misma transaccion y con un candado (cengisalas_api_lock).
CREATE TABLE IF NOT EXISTS room_blocks (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  room_id BIGINT NOT NULL,
  occurrence_id CHAR(36) NULL,
  maintenance_id CHAR(36) NULL,
  block_type ENUM('meeting','maintenance','payment_hold') NOT NULL,
  starts_at DATETIME NOT NULL,
  ends_at DATETIME NOT NULL,
  active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY room_blocks_room_idx (room_id, active, starts_at, ends_at),
  KEY room_blocks_occurrence_idx (occurrence_id),
  KEY room_blocks_maintenance_idx (maintenance_id),
  CONSTRAINT room_blocks_room_fk FOREIGN KEY (room_id) REFERENCES rooms(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS meeting_occurrence_status_history (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  occurrence_id CHAR(36) NOT NULL,
  from_status ENUM('pending','approved','rejected','cancelled') NULL,
  to_status ENUM('pending','approved','rejected','cancelled') NOT NULL,
  reason TEXT NULL,
  changed_by VARCHAR(36) NULL,
  actor_name VARCHAR(190) NOT NULL,
  actor_role ENUM('admin','user') NOT NULL,
  changed_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  KEY status_history_occ_idx (occurrence_id, to_status, changed_at),
  CONSTRAINT status_history_occ_fk FOREIGN KEY (occurrence_id) REFERENCES meeting_occurrences(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS meeting_occurrence_space_history (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  occurrence_id CHAR(36) NOT NULL,
  old_space_id BIGINT NULL,
  new_space_id BIGINT NOT NULL,
  changed_by VARCHAR(36) NULL,
  actor_name VARCHAR(190) NOT NULL,
  actor_role ENUM('admin','user') NOT NULL,
  reason TEXT NULL,
  changed_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  KEY space_history_occ_idx (occurrence_id, changed_at),
  CONSTRAINT space_history_occ_fk FOREIGN KEY (occurrence_id) REFERENCES meeting_occurrences(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS meeting_incidents (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  occurrence_id CHAR(36) NOT NULL,
  incident_type ENUM('screen_on','ac_unattended','missing_equipment','other') NOT NULL,
  item_name VARCHAR(200) NULL,
  notes VARCHAR(1000) NULL,
  incident_key VARCHAR(255) GENERATED ALWAYS AS (CONCAT(incident_type, ':', COALESCE(LOWER(TRIM(item_name)), ''))) STORED,
  status ENUM('open','resolved') NOT NULL DEFAULT 'open',
  reported_by VARCHAR(36) NULL,
  reported_by_name VARCHAR(190) NOT NULL DEFAULT 'Sistema',
  resolved_at DATETIME NULL,
  resolved_by VARCHAR(36) NULL,
  resolved_by_name VARCHAR(190) NULL,
  resolution_notes VARCHAR(1000) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY meeting_incidents_key (occurrence_id, incident_key),
  CONSTRAINT meeting_incidents_occ_fk FOREIGN KEY (occurrence_id) REFERENCES meeting_occurrences(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS meeting_incident_reviews (
  occurrence_id CHAR(36) NOT NULL PRIMARY KEY,
  result ENUM('no_issues','with_issues') NOT NULL,
  reviewed_by VARCHAR(36) NULL,
  reviewed_by_name VARCHAR(190) NOT NULL DEFAULT 'Sistema',
  reviewed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT incident_reviews_occ_fk FOREIGN KEY (occurrence_id) REFERENCES meeting_occurrences(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS audit_log (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  actor_id VARCHAR(36) NULL,
  actor_role ENUM('admin','user') NULL,
  action VARCHAR(80) NOT NULL,
  entity_type VARCHAR(60) NOT NULL,
  entity_id VARCHAR(64) NOT NULL,
  old_data JSON NULL,
  new_data JSON NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  KEY audit_entity_idx (entity_type, entity_id, action, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Avisos de cambio para refrescar pantallas abiertas (reemplaza Supabase Realtime: el
-- navegador consulta los eventos nuevos cada pocos segundos).
CREATE TABLE IF NOT EXISTS board_events (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  event_type VARCHAR(40) NOT NULL,
  entity_type VARCHAR(60) NOT NULL,
  entity_id VARCHAR(64) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY board_events_created_idx (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS request_code_sequences (
  request_year INT NOT NULL PRIMARY KEY,
  last_number BIGINT NOT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Limite de consultas publicas por IP (seguimiento y formularios externos).
CREATE TABLE IF NOT EXISTS public_rate_limits (
  bucket VARCHAR(40) NOT NULL,
  ip VARCHAR(45) NOT NULL,
  window_start DATETIME NOT NULL,
  hits INT NOT NULL DEFAULT 0,
  PRIMARY KEY (bucket, ip, window_start)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Catalogos iniciales (los mismos que traia Supabase). INSERT IGNORE: no pisa cambios.
INSERT IGNORE INTO organizations (id, code, name, can_request_refreshments, is_active) VALUES
  (1,'CENGICANA','Cengicaña',1,1),(2,'ICC','ICC',0,1),(3,'ATAGUA','Atagua',0,1),(4,'ASAZGUA','Asazgua',0,1),
  (5,'FUNDAZUCAR','Fundazucar',0,1),(6,'INNOVAHUB','Innovahub',0,1),(7,'EXTERNAL','Externo',0,1);
INSERT IGNORE INTO departments (id, organization_id, name) VALUES
  (1,1,'Administración'),(2,1,'Tecnología'),(3,1,'Dirección'),(4,1,'Operaciones'),(5,7,'Externo');
INSERT IGNORE INTO meeting_types (id, code, name) VALUES
  (1,'TEAM','Reunión de Equipo de Trabajo'),(2,'COMMITTEE','Comité'),(3,'VISIT','Visita');
INSERT IGNORE INTO configuration_types (id, code, name, description, image_path) VALUES
  (1,'U','Tipo U','Mesas formando una U para facilitar la conversación.','assets/tipo-u.svg'),
  (2,'SCHOOL','Tipo Escuela','Mesas en espina de pescado orientadas al instructor.','assets/tipo-escuela.svg'),
  (3,'BOARDROOM','Tipo Juntas','Mesa central con sillas alrededor para reuniones de junta.','assets/tipo-juntas.svg');
INSERT IGNORE INTO refreshments (id, code, name) VALUES
  (1,'COFFEE','Café'),(2,'SODA','Gaseosa'),(3,'COOKIES','Galletas'),(4,'WATER','Agua Pura');
INSERT IGNORE INTO rooms (id, code, name, location, allows_usage_cost, cost_one_hour, cost_four_to_eight_hours, cost_extra_hour_after_eight) VALUES
  (1,'ROOM_1','Salón 1','Nivel 1',1,0,0,0),(2,'ROOM_2','Salón 2','Nivel 1',1,0,0,0),(3,'ROOM_3','Salón 3','Nivel 1',1,0,0,0),
  (4,'ROOM_4','Salón 4','Nivel 2',0,NULL,NULL,NULL),(5,'ROOM_5','Salón 5','Nivel 2',0,NULL,NULL,NULL),(6,'ROOM_6','Salón 6','Nivel 2',0,NULL,NULL,NULL),
  (7,'ROOM_7','Salón 7','Nivel 3',0,NULL,NULL,NULL),(8,'ROOM_8','Salón 8','Nivel 3',0,NULL,NULL,NULL);
INSERT IGNORE INTO spaces (id, code, name, space_type) VALUES
  (1,'SPACE_1','Salón 1','single'),(2,'SPACE_2','Salón 2','single'),(3,'SPACE_3','Salón 3','single'),
  (4,'SPACE_4','Salón 4','single'),(5,'SPACE_5','Salón 5','single'),(6,'SPACE_6','Salón 6','single'),
  (7,'SPACE_7','Salón 7','single'),(8,'SPACE_8','Salón 8','single'),(9,'SPACE_1_2','Salón 1 + Salón 2','combined');
INSERT IGNORE INTO space_rooms (space_id, room_id) VALUES
  (1,1),(2,2),(3,3),(4,4),(5,5),(6,6),(7,7),(8,8),(9,1),(9,2);
INSERT IGNORE INTO space_capacities (space_id, configuration_type_id, capacity) VALUES
  (1,1,14),(1,2,24),(2,1,16),(2,2,24),(3,1,12),(3,2,20),(3,3,12),(4,3,14),(5,3,10),(6,3,16),(7,3,18),(8,3,20),(9,1,30),(9,2,48);
INSERT IGNORE INTO paid_space_offerings (id, code, name, description, allocation_mode, capacities) VALUES
  (1,'MAIN_HALL','Salón principal','Salones 1 y 2 combinados para eventos de mayor capacidad.','combined','{"U": 30, "SCHOOL": 48}'),
  (2,'TRAINING_HALL','Salón de Formación','Salón 1 o Salón 2 según disponibilidad.','either','{"U": 16, "SCHOOL": 24}'),
  (3,'EXECUTIVE_HALL','Salón Ejecutivo','Salón 3 para reuniones ejecutivas de hasta 15 personas.','single','{"U": 12, "SCHOOL": 20, "BOARDROOM": 12}');
