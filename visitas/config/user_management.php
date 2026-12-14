<?php
declare(strict_types=1);

function visitas_portal_role_id(PDO $db, string $role): int
{
    $label = cengisalas_roles()['visitas'][$role] ?? null;
    if ($label === null) throw new InvalidArgumentException('Selecciona un rol de Visitas válido.');
    $db->prepare('INSERT INTO roles(nombre_rol) VALUES (?) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)')->execute(['Visitas - ' . $label]);
    $id = (int) $db->lastInsertId();
    $check = $db->prepare('SELECT COUNT(*) FROM rol_permiso WHERE rol_id=?');
    $check->execute([$id]);
    if ($id <= 0 || (int) $check->fetchColumn() !== 0) throw new RuntimeException('El rol base contiene permisos globales y requiere revisión.');
    return $id;
}

// Las cuentas nuevas se crean en Administracion > Usuarios del portal (AUD-2026-004/M-4);
// Visitas solo asigna su rol a cuentas existentes (login/visitas_roles.php).
