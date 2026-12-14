<?php
// Base MySQL del modulo (servicios_tecnicos; deploy/mysql/init/74-servicios-tecnicos.sql).
// Servidor y usuario salen de Pruebas/.env (deploy/env/visitas.env en Docker) o, si faltan,
// de login/.env. El nombre de la base se puede cambiar con TECH_DB_NAME.
function tech_env(string $key, string $default = ''): string {
    static $env = null;
    if ($env === null) {
        $env = [];
        foreach ([dirname(__DIR__) . '/login/.env', __DIR__ . '/.env'] as $file) {
            if (!is_file($file)) continue;
            foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                $line = trim($line);
                if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) continue;
                [$k, $v] = explode('=', $line, 2);
                $env[trim($k)] = trim($v, " \t\n\r\0\x0B\"'");
            }
        }
    }
    $value = getenv($key);
    return $value !== false && $value !== '' ? (string) $value : ($env[$key] ?? $default);
}

function tech_mysql(): PDO {
    try {
        $pdo = new PDO(
            sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', tech_env('DB_HOST', 'mysql'), tech_env('DB_PORT', '3306'), tech_env('TECH_DB_NAME', 'servicios_tecnicos')),
            tech_env('DB_USER'),
            tech_env('DB_PASS', tech_env('DB_PASSWORD')),
            [
                PDO::ATTR_TIMEOUT => 10,
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]
        );
        $pdo->exec("SET time_zone='-06:00'");
        return $pdo;
    } catch (PDOException $e) {
        throw new RuntimeException('No se pudo conectar con la base de Servicios Técnicos.', 0, $e);
    }
}

