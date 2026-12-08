<?php
declare(strict_types=1);

function app_env_value(string $key, string $default = ''): string
{
    static $env = null;

    if ($env === null) {
        $env = [];
        $envPaths = [
            __DIR__ . '/../.env',
            dirname(__DIR__, 2) . '/.env',
            dirname(__DIR__, 2) . '/login/.env',
        ];

        foreach ($envPaths as $envPath) {
            if (!is_file($envPath)) {
                continue;
            }

            foreach (file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                $line = trim($line);
                if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
                    continue;
                }

                [$envKey, $envValue] = explode('=', $line, 2);
                $envKey = trim($envKey);
                if (!array_key_exists($envKey, $env)) {
                    $env[$envKey] = trim($envValue, " \t\n\r\0\x0B\"'");
                }
            }
        }
    }

    // Correo: la configuracion del portal (Administracion > Correo (SMTP)) gana sobre el .env.
    if (str_starts_with($key, 'MAIL_') && is_file($smtpCentral = dirname(__DIR__, 2) . '/login/config/smtp_central.php')) {
        require_once $smtpCentral;
        if (($portal = cengi_smtp_valor($key)) !== null) {
            return $portal;
        }
    }

    $value = getenv($key);
    if ($value !== false) {
        return (string) $value;
    }

    return $env[$key] ?? $default;
}

function app_table_exists(PDO $pdo, string $table): bool
{
    $stmt = $pdo->prepare(
        'SELECT COUNT(*)
         FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name = ?'
    );
    $stmt->execute([$table]);

    return (int) $stmt->fetchColumn() > 0;
}

function app_column_exists(PDO $pdo, string $table, string $column): bool
{
    $stmt = $pdo->prepare(
        'SELECT COUNT(*)
         FROM information_schema.columns
         WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?'
    );
    $stmt->execute([$table, $column]);

    return (int) $stmt->fetchColumn() > 0;
}

function app_add_column_if_missing(PDO $pdo, string $table, string $column, string $definition): void
{
    if (!app_column_exists($pdo, $table, $column)) {
        $pdo->exec("ALTER TABLE {$table} ADD COLUMN {$column} {$definition}");
    }
}

function app_foreign_key_exists(PDO $pdo, string $table, string $constraint): bool
{
    $stmt = $pdo->prepare(
        'SELECT COUNT(*)
         FROM information_schema.table_constraints
         WHERE table_schema = DATABASE()
           AND table_name = ?
           AND constraint_name = ?
           AND constraint_type = ?'
    );
    $stmt->execute([$table, $constraint, 'FOREIGN KEY']);

    return (int) $stmt->fetchColumn() > 0;
}

function app_drop_foreign_key_if_exists(PDO $pdo, string $table, string $constraint): void
{
    if (app_foreign_key_exists($pdo, $table, $constraint)) {
        $pdo->exec("ALTER TABLE {$table} DROP FOREIGN KEY {$constraint}");
    }
}

function app_normalize(string $value): string
{
    $value = trim(mb_strtolower($value, 'UTF-8'));
    $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);
    if ($ascii !== false) {
        $value = $ascii;
    }

    return preg_replace('/[^a-z0-9]+/', ' ', $value) ?: '';
}

/**
 * Tablas y columnas del modulo. Solo corre al desplegar (deploy/mysql/migrar-esquema.php, con el
 * usuario de migraciones): las peticiones no hacen DDL (AUD-2026-001/I-2).
 */
function app_esquema_database(PDO $pdo): void
{
    // El modulo ahora usa usuarios de la base principal `usuarios_menu`.
    // Estas FK antiguas apuntaban a la tabla local `usuarios` y rompen al guardar
    // solicitudes o seguimientos con IDs del login central.
    if (app_table_exists($pdo, 'solicitudes')) {
        app_drop_foreign_key_if_exists($pdo, 'solicitudes', 'solicitudes_ibfk_1');
    }
    if (app_table_exists($pdo, 'seguimientos')) {
        app_drop_foreign_key_if_exists($pdo, 'seguimientos', 'seguimientos_ibfk_2');
    }

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS programas (
            id INT AUTO_INCREMENT PRIMARY KEY,
            nombre VARCHAR(120) NOT NULL UNIQUE,
            activo TINYINT(1) NOT NULL DEFAULT 1,
            creado_en TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS usuario_programa (
            usuario_id INT NOT NULL PRIMARY KEY,
            programa_id INT NOT NULL,
            creado_en TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            actualizado_en TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_usuario_programa_programa (programa_id)
        ) ENGINE=InnoDB"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS solicitudes (
            id INT AUTO_INCREMENT PRIMARY KEY,
            codigo VARCHAR(20) NOT NULL UNIQUE,
            solicitante_id INT NOT NULL,
            programa_origen_id INT NOT NULL,
            programa_destino_id INT NULL,
            tipo ENUM('compra','ti','apoyo') NOT NULL,
            prioridad ENUM('baja','media','alta') NOT NULL DEFAULT 'media',
            estado ENUM('recibido','proceso','completado','rechazado') NOT NULL DEFAULT 'recibido',
            titulo VARCHAR(180) NOT NULL,
            descripcion TEXT NOT NULL,
            fecha_requerida DATE NULL,
            proveedor_sugerido VARCHAR(160) NULL,
            monto_estimado DECIMAL(12,2) NULL,
            creado_en TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            actualizado_en TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            FOREIGN KEY (programa_origen_id) REFERENCES programas(id),
            FOREIGN KEY (programa_destino_id) REFERENCES programas(id)
        ) ENGINE=InnoDB"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS seguimientos (
            id INT AUTO_INCREMENT PRIMARY KEY,
            solicitud_id INT NOT NULL,
            usuario_id INT NOT NULL,
            estado ENUM('recibido','proceso','completado','rechazado') NOT NULL,
            observacion TEXT NULL,
            creado_en TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (solicitud_id) REFERENCES solicitudes(id) ON DELETE CASCADE
        ) ENGINE=InnoDB"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS adjuntos (
            id INT AUTO_INCREMENT PRIMARY KEY,
            solicitud_id INT NOT NULL,
            nombre_original VARCHAR(255) NOT NULL,
            ruta VARCHAR(255) NOT NULL,
            mime_type VARCHAR(120) NULL,
            tamano_bytes INT NULL,
            subido_en TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (solicitud_id) REFERENCES solicitudes(id) ON DELETE CASCADE
        ) ENGINE=InnoDB"
    );

    // Delegacion: el jefe del programa destino asigna personal de su programa a la solicitud.
    // 'responsable' da el seguimiento (estado, fecha); 'apoyo' aporta comentarios y documentos.
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS solicitud_asignaciones (
            solicitud_id INT NOT NULL,
            usuario_id INT NOT NULL,
            rol ENUM('responsable','apoyo') NOT NULL DEFAULT 'apoyo',
            nota VARCHAR(500) NULL,
            asignado_por INT NOT NULL,
            asignado_en TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (solicitud_id, usuario_id),
            INDEX idx_asignaciones_usuario (usuario_id),
            FOREIGN KEY (solicitud_id) REFERENCES solicitudes(id) ON DELETE CASCADE
        ) ENGINE=InnoDB"
    );
    // 'seguimiento' (estado/observacion), 'aporte' (comentario de apoyo) o 'asignacion' (cambios del equipo).
    app_add_column_if_missing($pdo, 'seguimientos', 'tipo', "VARCHAR(20) NOT NULL DEFAULT 'seguimiento'");

    // Tareas de seguimiento: lista de pendientes de la solicitud, cada una con
    // una persona del programa destino (opcional) y fecha limite.
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS solicitud_tareas (
            id INT AUTO_INCREMENT PRIMARY KEY,
            solicitud_id INT NOT NULL,
            titulo VARCHAR(255) NOT NULL,
            usuario_id INT NULL,
            fecha_limite DATE NULL,
            completada_en DATETIME NULL,
            completada_por INT NULL,
            creado_por INT NOT NULL,
            creado_en TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_tareas_solicitud (solicitud_id),
            INDEX idx_tareas_usuario (usuario_id, completada_en),
            FOREIGN KEY (solicitud_id) REFERENCES solicitudes(id) ON DELETE CASCADE
        ) ENGINE=InnoDB"
    );

    // Notificaciones: cada seguimiento es un evento; aqui se registra cuales ya leyo cada usuario.
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS notificaciones_leidas (
            usuario_id INT NOT NULL,
            seguimiento_id INT NOT NULL,
            leido_en TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (usuario_id, seguimiento_id),
            FOREIGN KEY (seguimiento_id) REFERENCES seguimientos(id) ON DELETE CASCADE
        ) ENGINE=InnoDB"
    );

    // Buzon de ideas: formulario publico (buzon.php), no requiere sesion.
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS ideas (
            id INT AUTO_INCREMENT PRIMARY KEY,
            area VARCHAR(80) NOT NULL,
            area_otra VARCHAR(80) NULL,
            situacion TEXT NOT NULL,
            propuesta TEXT NOT NULL,
            beneficio TEXT NOT NULL,
            foto_ruta VARCHAR(255) NULL,
            foto_mime VARCHAR(40) NULL,
            anonimo TINYINT(1) NOT NULL DEFAULT 0,
            nombre VARCHAR(80) NULL,
            correo VARCHAR(120) NULL,
            estado ENUM('nueva','en_analisis','aprobada','rechazada','archivada') NOT NULL DEFAULT 'nueva',
            creado_en TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            actualizado_en TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_ideas_estado (estado)
        ) ENGINE=InnoDB"
    );

    // Pregunta "¿Tienes una propuesta?" (si es 0, propuesta y beneficio quedan vacios)
    // y adjunto de apoyo: foto o documento con su nombre original.
    app_add_column_if_missing($pdo, 'ideas', 'tiene_propuesta', 'TINYINT(1) NOT NULL DEFAULT 1 AFTER situacion');
    app_add_column_if_missing($pdo, 'ideas', 'foto_nombre', 'VARCHAR(160) NULL AFTER foto_mime');
    $fotoMimeLargo = (int) $pdo->query(
        "SELECT CHARACTER_MAXIMUM_LENGTH FROM information_schema.columns
         WHERE table_schema = DATABASE() AND table_name = 'ideas' AND column_name = 'foto_mime'"
    )->fetchColumn();
    if ($fotoMimeLargo > 0 && $fotoMimeLargo < 120) {
        $pdo->exec('ALTER TABLE ideas MODIFY foto_mime VARCHAR(120) NULL');
    }

    // Estados del seguimiento: 'revisada' (version anterior) pasa a 'en_analisis'.
    $estadoTipo = (string) $pdo->query(
        "SELECT COLUMN_TYPE FROM information_schema.columns
         WHERE table_schema = DATABASE() AND table_name = 'ideas' AND column_name = 'estado'"
    )->fetchColumn();
    if (!str_contains($estadoTipo, 'en_analisis')) {
        $pdo->exec("ALTER TABLE ideas MODIFY estado ENUM('nueva','revisada','en_analisis','aprobada','rechazada','archivada') NOT NULL DEFAULT 'nueva'");
        $pdo->exec("UPDATE ideas SET estado = 'en_analisis' WHERE estado = 'revisada'");
        $pdo->exec("ALTER TABLE ideas MODIFY estado ENUM('nueva','en_analisis','aprobada','rechazada','archivada') NOT NULL DEFAULT 'nueva'");
    }

    // Revision de la idea: analisis de viabilidad y decision (una fila por idea).
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS idea_revisiones (
            idea_id INT NOT NULL PRIMARY KEY,
            recursos TEXT NULL,
            implicaciones_legales TEXT NULL,
            implicaciones_reglamentarias TEXT NULL,
            implicaciones_organizacionales TEXT NULL,
            costo_estimado DECIMAL(12,2) NULL,
            costo_detalle TEXT NULL,
            riesgos TEXT NULL,
            oportunidades TEXT NULL,
            requisitos TEXT NULL,
            requiere_analisis TINYINT(1) NOT NULL DEFAULT 0,
            analisis_detalle TEXT NULL,
            decision_motivo TEXT NULL,
            decidido_por INT NULL,
            decidido_en DATETIME NULL,
            actualizado_por INT NULL,
            actualizado_en TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            FOREIGN KEY (idea_id) REFERENCES ideas(id) ON DELETE CASCADE
        ) ENGINE=InnoDB"
    );

    app_add_column_if_missing($pdo, 'idea_revisiones', 'costo_items', 'TEXT NULL');

    // Ponderacion de la idea (1-5 por criterio, ver IDEA_CRITERIOS) y su puntaje 0-100.
    foreach (['impacto', 'viabilidad', 'costo', 'riesgo', 'alineacion'] as $criterio) {
        app_add_column_if_missing($pdo, 'idea_revisiones', 'pond_' . $criterio, 'TINYINT NULL');
    }
    app_add_column_if_missing($pdo, 'idea_revisiones', 'pond_puntaje', 'DECIMAL(5,1) NULL');
    app_add_column_if_missing($pdo, 'idea_revisiones', 'pond_comentario', 'TEXT NULL');

    // Responsables de seguimiento (usuarios del portal, login.usuarios).
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS idea_responsables (
            idea_id INT NOT NULL,
            usuario_id INT NOT NULL,
            asignado_en TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (idea_id, usuario_id),
            FOREIGN KEY (idea_id) REFERENCES ideas(id) ON DELETE CASCADE
        ) ENGINE=InnoDB"
    );

    // Lluvia de ideas sobre la propuesta: aportes etiquetados + bitacora ('sistema').
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS idea_aportes (
            id INT AUTO_INCREMENT PRIMARY KEY,
            idea_id INT NOT NULL,
            usuario_id INT NOT NULL,
            tipo ENUM('comentario','recurso','implicacion','costo','riesgo','oportunidad','requisito','sistema') NOT NULL DEFAULT 'comentario',
            texto TEXT NOT NULL,
            creado_en TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_idea_aportes_idea (idea_id, creado_en),
            FOREIGN KEY (idea_id) REFERENCES ideas(id) ON DELETE CASCADE
        ) ENGINE=InnoDB"
    );

    // Avisos por correo (includes/mailer.php): que se envia y el historial de envios.
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS configuracion_correo (
            clave VARCHAR(60) NOT NULL PRIMARY KEY,
            valor TEXT NOT NULL,
            actualizado_en TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS correo_registro (
            id INT AUTO_INCREMENT PRIMARY KEY,
            tipo VARCHAR(20) NOT NULL,
            solicitud_codigo VARCHAR(20) NULL,
            destinatario VARCHAR(190) NOT NULL,
            asunto VARCHAR(255) NOT NULL,
            estado ENUM('enviado','fallido') NOT NULL,
            error VARCHAR(255) NULL,
            creado_en TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_correo_registro_creado (creado_en)
        ) ENGINE=InnoDB"
    );

    // Altas de personal: el jefe pide la cuenta de alguien para su programa; el administrador
    // la crea en el portal y, al existir el correo, la persona queda en el programa del jefe.
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS altas_personal (
            id INT AUTO_INCREMENT PRIMARY KEY,
            programa_id INT NOT NULL,
            nombre VARCHAR(150) NOT NULL,
            correo VARCHAR(190) NOT NULL,
            cargo VARCHAR(150) NULL,
            nota VARCHAR(500) NULL,
            estado ENUM('pendiente','completada','descartada','cancelada') NOT NULL DEFAULT 'pendiente',
            solicitado_por INT NOT NULL,
            solicitado_en TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            resuelto_por INT NULL,
            resuelto_en DATETIME NULL,
            usuario_id INT NULL,
            motivo VARCHAR(500) NULL,
            INDEX idx_altas_estado (estado, programa_id),
            INDEX idx_altas_correo (correo),
            FOREIGN KEY (programa_id) REFERENCES programas(id) ON DELETE CASCADE
        ) ENGINE=InnoDB"
    );

    // Limite persistente del buzon publico (por IP y por correo destinatario del acuse).
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS buzon_envios (
            id INT AUTO_INCREMENT PRIMARY KEY,
            ip VARCHAR(45) NOT NULL,
            correo VARCHAR(190) NULL,
            creado_en TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_buzon_envios_ip (ip, creado_en),
            INDEX idx_buzon_envios_correo (correo, creado_en)
        ) ENGINE=InnoDB"
    );
}

function app_bootstrap_database(PDO $pdo): void
{
    if (defined('ESQUEMA_MIGRANDO')) {
        app_esquema_database($pdo);
    }

    if ((int) $pdo->query('SELECT COUNT(*) FROM programas')->fetchColumn() === 0) {
        $pdo->exec(
            "INSERT INTO programas (id, nombre) VALUES
                (1, 'Variedades'),
                (2, 'Fisiologia y produccion agricola'),
                (3, 'Transferencia de Tecnologia'),
                (4, 'Manejo Integrado de Plagas y Enfermedades'),
                (5, 'Agromecanica Digital'),
                (6, 'Administracion'),
                (7, 'Laboratorio Agroindustrial'),
                (8, 'Direccion')"
        );
    }
}

function app_bootstrap_menu_data(PDO $menuPdo): void
{
    if (app_table_exists($menuPdo, 'modulos')) {
        $stmt = $menuPdo->prepare('SELECT id FROM modulos WHERE LOWER(nombre) = ? LIMIT 1');
        $stmt->execute(['solicitudes internas']);
        if (!$stmt->fetchColumn()) {
            $insert = $menuPdo->prepare('INSERT INTO modulos (nombre) VALUES (?)');
            $insert->execute(['Solicitudes internas']);
        }
    }

    if (!app_table_exists($menuPdo, 'permisos')) {
        return;
    }

    $permissions = [
        'solicitudes_internas.crear' => 'Permite crear solicitudes desde su programa y ver las que el usuario envio',
        'solicitudes_internas.ver' => 'Permite ver las solicitudes que otros programas envian al programa del usuario',
        'solicitudes_internas.gestionar' => 'Permite cambiar estado y dar seguimiento a las solicitudes recibidas por el programa del usuario',
        'solicitudes_internas.ver_todas' => 'Permite ver (solo lectura) todas las solicitudes entre programas',
        'solicitudes_internas.usuarios.ver' => 'Permite ver usuarios del modulo Sistema de solicitudes',
        'solicitudes_internas.usuarios.gestionar' => 'Permite crear, editar y eliminar usuarios del modulo Sistema de solicitudes',
        'solicitudes_internas.programas.ver' => 'Permite ver programas del modulo Sistema de solicitudes',
        'solicitudes_internas.programas.gestionar' => 'Permite crear, editar y eliminar programas del modulo Sistema de solicitudes',
        'solicitudes_internas.buzon.ver' => 'Permite ver las ideas recibidas en el Buzon de ideas',
        'solicitudes_internas.buzon.gestionar' => 'Permite marcar como revisadas o archivar las ideas del Buzon de ideas',
    ];

    $stmt = $menuPdo->prepare(
        'INSERT INTO permisos (nombre_permiso, descripcion) VALUES (?, ?)
         ON DUPLICATE KEY UPDATE descripcion = VALUES(descripcion)'
    );

    foreach ($permissions as $name => $description) {
        $stmt->execute([$name, $description]);
    }

    app_bootstrap_module_roles($menuPdo);
}

/**
 * Crea en la plataforma (login/roles/roles.php) los roles base del modulo si no
 * existen. Solo asigna permisos al crearlos: si despues se editan desde la
 * gestion de roles, esos cambios se respetan.
 */
function app_bootstrap_module_roles(PDO $menuPdo): void
{
    if (!app_table_exists($menuPdo, 'roles') || !app_table_exists($menuPdo, 'rol_permiso')) {
        return;
    }

    $roles = [
        'Jefe de programa' => ['solicitudes_internas.crear', 'solicitudes_internas.ver', 'solicitudes_internas.gestionar'],
        'Colaborador de programa' => ['solicitudes_internas.crear'],
        'Director' => ['solicitudes_internas.crear', 'solicitudes_internas.ver', 'solicitudes_internas.gestionar', 'solicitudes_internas.ver_todas'],
    ];

    $findRole = $menuPdo->prepare('SELECT id FROM roles WHERE nombre_rol = ? LIMIT 1');
    $insertRole = $menuPdo->prepare('INSERT INTO roles (nombre_rol) VALUES (?)');
    $assignPermission = $menuPdo->prepare(
        'INSERT IGNORE INTO rol_permiso (rol_id, permiso_id)
         SELECT ?, id FROM permisos WHERE nombre_permiso = ?'
    );

    foreach ($roles as $roleName => $rolePermissions) {
        $findRole->execute([$roleName]);
        if ($findRole->fetchColumn()) {
            continue;
        }

        $insertRole->execute([$roleName]);
        $roleId = (int) $menuPdo->lastInsertId();
        foreach ($rolePermissions as $permission) {
            $assignPermission->execute([$roleId, $permission]);
        }
    }
}

$dbHost = app_env_value('DB_MENU_HOST', app_env_value('DB_HOST', '127.0.0.1'));
$dbPort = app_env_value('DB_MENU_PORT', app_env_value('DB_PORT', '3307'));
$dbUser = app_env_value('DB_MENU_USER', app_env_value('DB_USER', 'root'));
$dbPass = app_env_value('DB_MENU_PASS', app_env_value('DB_PASS', ''));
$menuDbName = app_env_value('DB_MENU_NAME', app_env_value('DB_NAME', 'usuarios_menu'));
$solicitudesDbName = app_env_value('DB_SOLICITUDES_NAME', app_env_value('SISTEMA_SOLICITUDES_DB_NAME', 'sistema_solicitudes'));
if (defined('ESQUEMA_MIGRANDO')) {
    // deploy/mysql/migrar-esquema.php: el esquema se crea con el usuario de migraciones.
    $dbUser = (string) getenv('MIGRADOR_USER');
    $dbPass = (string) getenv('MIGRADOR_PASS');
}

try {
    $pdoOptions = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_TIMEOUT => 10,
    ];

    if (defined('ESQUEMA_MIGRANDO')) {
        $serverPdo = new PDO(
            "mysql:host={$dbHost};port={$dbPort};charset=utf8mb4",
            $dbUser,
            $dbPass,
            $pdoOptions
        );

        $serverPdo->exec(
            'CREATE DATABASE IF NOT EXISTS `' . str_replace('`', '``', $solicitudesDbName) . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
        );
    }

    $pdo = new PDO(
        "mysql:host={$dbHost};port={$dbPort};dbname={$solicitudesDbName};charset=utf8mb4",
        $dbUser,
        $dbPass,
        $pdoOptions
    );

    $menuPdo = new PDO(
        "mysql:host={$dbHost};port={$dbPort};dbname={$menuDbName};charset=utf8mb4",
        $dbUser,
        $dbPass,
        $pdoOptions
    );

    app_bootstrap_database($pdo);
    app_bootstrap_menu_data($menuPdo);
} catch (PDOException $e) {
    if (defined('ESQUEMA_MIGRANDO')) {
        throw $e;
    }
    http_response_code(500);
    exit(
        'No se pudo conectar a la base de datos. Verifica la configuracion de MySQL. Detalle: '
        . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8')
    );
}
