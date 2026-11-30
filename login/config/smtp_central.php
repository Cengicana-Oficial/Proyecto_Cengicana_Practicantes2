<?php
declare(strict_types=1);

/*
 * Configuracion SMTP central del portal
 * -------------------------------------
 * Un solo servidor de correo para todos los modulos. Se edita en el portal
 * (login/correo/smtp.php, solo superadmin) y se guarda en usuarios_menu.configuracion_smtp
 * (fila id = 1). La contrasena se guarda cifrada (AES-256-GCM) con una clave derivada de
 * SIGEC_SSO_SECRET (login.env; sigec.env tiene la misma, por si SIGEC llega a enviar correos).
 * Si ese secreto cambia, hay que volver a escribir la contrasena en la pantalla.
 *
 * Precedencia: si la configuracion del portal esta activa y completa, gana; si no, cada
 * modulo sigue usando sus MAIL_* del .env como antes.
 *
 * Los modulos no leen la tabla directamente: preguntan con cengi_smtp_valor('MAIL_HOST'),
 * cengi_smtp_sobre_env($env) o cengi_smtp_aplicar_env(), que traducen tambien los nombres
 * del modulo Visitas (MAIL_USER, MAIL_PASS, MAIL_NAME).
 *
 * La tabla la crea deploy/mysql/migrar-esquema.php login (cengi_smtp_asegurar_tabla) y
 * deploy/mysql/init/01-usuarios-menu.sql; una peticion web nunca hace DDL.
 */

if (!function_exists('cengi_smtp_config')) {

    /** Variables del .env del portal (LOGIN_ENV_FILE en los workers, login/.env en la web). */
    function cengi_smtp_env_portal(): array
    {
        static $env = null;

        if ($env !== null) {
            return $env;
        }

        $env = [];
        $ruta = getenv('LOGIN_ENV_FILE') ?: __DIR__ . '/../.env';
        foreach (is_file($ruta) ? (file($ruta, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : [] as $linea) {
            $linea = trim($linea);
            if ($linea === '' || $linea[0] === '#' || !str_contains($linea, '=')) {
                continue;
            }
            [$clave, $valor] = explode('=', $linea, 2);
            $env[trim($clave)] ??= trim($valor, " \t\"'");
        }

        return $env;
    }

    /** Conexion propia a usuarios_menu con las credenciales del portal; null si no se puede. */
    function cengi_smtp_pdo(): ?PDO
    {
        static $pdo = false;

        if ($pdo !== false) {
            return $pdo;
        }

        $env = cengi_smtp_env_portal();
        $host = $env['DB_HOST'] ?? '';
        $usuario = $env['DB_USER'] ?? '';
        if ($host === '' || $usuario === '') {
            return $pdo = null;
        }

        try {
            $pdo = new PDO(
                sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $host, $env['DB_PORT'] ?? '3306', $env['DB_NAME'] ?? 'usuarios_menu'),
                $usuario,
                $env['DB_PASS'] ?? '',
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_TIMEOUT => 5]
            );
        } catch (Throwable $e) {
            error_log('SMTP central: no se pudo conectar a usuarios_menu: ' . $e->getMessage());
            $pdo = null;
        }

        return $pdo;
    }

    function cengi_smtp_asegurar_tabla(PDO $pdo): void
    {
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS configuracion_smtp (
                id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
                activo TINYINT(1) NOT NULL DEFAULT 1,
                host VARCHAR(190) NOT NULL DEFAULT '',
                puerto SMALLINT UNSIGNED NOT NULL DEFAULT 2525,
                cifrado VARCHAR(10) NOT NULL DEFAULT 'tls',
                usuario VARCHAR(190) NOT NULL DEFAULT '',
                clave_cifrada TEXT NULL,
                remitente_correo VARCHAR(190) NOT NULL DEFAULT '',
                remitente_nombre VARCHAR(120) NOT NULL DEFAULT 'CENGICAÑA',
                actualizado_por INT NULL,
                actualizado_en TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
    }

    /** Clave de cifrado de la contrasena SMTP (derivada de SIGEC_SSO_SECRET). */
    function cengi_smtp_clave_cifrado(): string
    {
        $secreto = (string) (getenv('SIGEC_SSO_SECRET') ?: (cengi_smtp_env_portal()['SIGEC_SSO_SECRET'] ?? ''));

        return $secreto === '' ? '' : hash('sha256', 'cengi-smtp|' . $secreto, true);
    }

    function cengi_smtp_cifrar(string $plano): string
    {
        $clave = cengi_smtp_clave_cifrado();
        if ($clave === '') {
            throw new RuntimeException('Falta SIGEC_SSO_SECRET en login/.env: sin esa clave no se puede guardar la contraseña cifrada.');
        }
        $iv = random_bytes(12);
        $tag = '';
        $cifrado = openssl_encrypt($plano, 'aes-256-gcm', $clave, OPENSSL_RAW_DATA, $iv, $tag);
        if ($cifrado === false) {
            throw new RuntimeException('No se pudo cifrar la contraseña SMTP.');
        }

        return 'v1:' . base64_encode($iv . $tag . $cifrado);
    }

    function cengi_smtp_descifrar(?string $guardado): string
    {
        $clave = cengi_smtp_clave_cifrado();
        if ($guardado === null || !str_starts_with($guardado, 'v1:') || $clave === '') {
            return '';
        }
        $crudo = base64_decode(substr($guardado, 3), true);
        if ($crudo === false || strlen($crudo) < 29) {
            return '';
        }
        $plano = openssl_decrypt(substr($crudo, 28), 'aes-256-gcm', $clave, OPENSSL_RAW_DATA, substr($crudo, 0, 12), substr($crudo, 12, 16));

        return $plano === false ? '' : $plano;
    }

    /**
     * Fila guardada en el portal (o null si no hay tabla, fila o conexion). Se relee cada
     * 60 s para que los workers en bucle tomen los cambios sin reiniciarse.
     */
    function cengi_smtp_fila_portal(bool $recargar = false): ?array
    {
        static $fila = null;
        static $leidoEn = 0;

        if (!$recargar && $leidoEn > 0 && time() - $leidoEn < 60) {
            return $fila;
        }
        $leidoEn = time();
        $fila = null;

        $pdo = cengi_smtp_pdo();
        if ($pdo === null) {
            return null;
        }
        try {
            $fila = $pdo->query('SELECT * FROM configuracion_smtp WHERE id = 1')->fetch() ?: null;
        } catch (Throwable $e) {
            // Tabla aun no creada (falta migrar-esquema.php login): se usa el .env.
            $fila = null;
        }

        return $fila;
    }

    /** Configuracion del portal ya descifrada, o null si no esta activa o le falta algun dato. */
    function cengi_smtp_config(bool $recargar = false): ?array
    {
        $fila = cengi_smtp_fila_portal($recargar);
        if ($fila === null || (int) $fila['activo'] !== 1) {
            return null;
        }

        $config = cengi_smtp_config_de_fila($fila);

        return cengi_smtp_completa($config) ? $config : null;
    }

    /** Fila de la tabla -> configuracion normalizada (sin validar). */
    function cengi_smtp_config_de_fila(array $fila): array
    {
        return [
            'host' => trim((string) $fila['host']),
            'port' => (int) $fila['puerto'],
            'encryption' => in_array($fila['cifrado'], ['tls', 'ssl', 'none'], true) ? (string) $fila['cifrado'] : 'tls',
            'username' => trim((string) $fila['usuario']),
            'password' => cengi_smtp_descifrar($fila['clave_cifrada'] ?? null),
            'from_address' => trim((string) $fila['remitente_correo']),
            'from_name' => trim((string) $fila['remitente_nombre']) ?: 'CENGICAÑA',
        ];
    }

    function cengi_smtp_completa(array $config): bool
    {
        return $config['host'] !== '' && $config['port'] > 0 && $config['username'] !== '' && $config['password'] !== ''
            && filter_var($config['from_address'], FILTER_VALIDATE_EMAIL) !== false;
    }

    /** Valores MAIL_* equivalentes (incluye los nombres de Visitas y de Laravel). */
    function cengi_smtp_variables(array $config): array
    {
        return [
            'MAIL_MAILER' => 'smtp',
            'MAIL_HOST' => $config['host'],
            'MAIL_PORT' => (string) $config['port'],
            'MAIL_ENCRYPTION' => $config['encryption'],
            'MAIL_SMTP_AUTH' => '1',
            'MAIL_USERNAME' => $config['username'],
            'MAIL_PASSWORD' => $config['password'],
            'MAIL_FROM_ADDRESS' => $config['from_address'],
            'MAIL_FROM_NAME' => $config['from_name'],
            // Modulo Visitas
            'MAIL_USER' => $config['username'],
            'MAIL_PASS' => $config['password'],
            'MAIL_NAME' => $config['from_name'],
        ];
    }

    /** Valor de una variable MAIL_* segun el portal, o null para seguir con el .env del modulo. */
    function cengi_smtp_valor(string $clave): ?string
    {
        if (!str_starts_with($clave, 'MAIL_') || ($config = cengi_smtp_config()) === null) {
            return null;
        }

        return cengi_smtp_variables($config)[$clave] ?? null;
    }

    /** Devuelve $env con las MAIL_* del portal encima (si el portal esta activo). */
    function cengi_smtp_sobre_env(array $env): array
    {
        $config = cengi_smtp_config();

        return $config === null ? $env : array_merge($env, cengi_smtp_variables($config));
    }

    /** Pone las MAIL_* del portal en $_ENV, $_SERVER y getenv() (modulos que leen el entorno directo). */
    function cengi_smtp_aplicar_env(): void
    {
        $config = cengi_smtp_config();
        if ($config === null) {
            return;
        }
        foreach (cengi_smtp_variables($config) as $clave => $valor) {
            $_ENV[$clave] = $valor;
            $_SERVER[$clave] = $valor;
            putenv("{$clave}={$valor}");
        }
    }

    /** Valor de PHPMailer::$SMTPSecure para el cifrado elegido ('' = sin cifrado). */
    function cengi_smtp_secure(string $cifrado, int $puerto = 0): string
    {
        $cifrado = strtolower(trim($cifrado));
        if ($cifrado === '') {
            $cifrado = $puerto === 465 ? 'ssl' : 'tls';
        }

        return match ($cifrado) {
            'ssl', 'smtps' => 'ssl',
            'none', 'no', 'false', '0' => '',
            default => 'tls',
        };
    }
}
