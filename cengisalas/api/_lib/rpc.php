<?php
declare(strict_types=1);

/*
 * Funciones que el navegador invoca con db.rpc(nombre, args). Mismos nombres, parametros y
 * respuestas que las funciones de Postgres de Supabase a las que reemplazan.
 * CS_RPC_PUBLICAS: las que antes tenian GRANT a anon (formularios y tablero publicos).
 */

const CS_RPC_PUBLICAS = [
    'get_public_space_availability_by_occurrence', 'get_public_request_catalogs', 'create_external_meeting_request',
    'get_paid_offering_availability_by_occurrence', 'get_paid_request_catalogs', 'create_paid_meeting_request',
    'get_public_board', 'track_external_request', 'get_signup_organizations', 'get_paid_available_offerings',
    'get_public_available_rooms',
];

/** Escrituras: se ejecutan en transaccion con el candado de reservas. */
const CS_RPC_ESCRITURA = [
    'create_external_meeting_request', 'create_paid_meeting_request', 'create_meeting_request', 'cancel_occurrence',
    'approve_occurrence', 'reject_occurrence', 'admin_reschedule_occurrence', 'move_occurrence', 'admin_save_meeting_incidents',
    'admin_set_incident_status', 'cancel_maintenance', 'schedule_maintenance', 'admin_create_organization',
    'admin_update_room_capacities_and_costs', 'admin_update_paid_offering', 'admin_create_room', 'admin_update_room',
    'purge_old_board_events',
];

/** Las cuentas y sus permisos se administran en el portal (usuarios_menu), no en CengiSalas. */
const CS_RPC_CUENTAS_PORTAL = [
    'admin_approve_user', 'admin_reject_user', 'admin_change_user_role', 'admin_delete_user_logically', 'admin_restore_user',
    'admin_save_profile_permissions', 'admin_set_profile_module_role', 'get_admin_users', 'get_admin_permission_matrix',
];

function cs_rpc(string $nombre, array $a): mixed
{
    if (in_array($nombre, CS_RPC_CUENTAS_PORTAL, true)) {
        cs_fail('Las cuentas y sus roles se administran desde el portal de Módulos (Administración > Usuarios y Roles y permisos de CengiSalas).', 410);
    }
    $fn = 'rpc_' . $nombre;
    if (!preg_match('/^[a-z_]+$/', $nombre) || !function_exists($fn)) {
        cs_fail('Operación no disponible.', 404);
    }
    if (!in_array($nombre, CS_RPC_PUBLICAS, true)) {
        cs_require_user();
    }
    return in_array($nombre, CS_RPC_ESCRITURA, true) ? cs_tx(fn() => $fn($a)) : $fn($a);
}

/* ===================== Publicas ===================== */

function rpc_get_signup_organizations(array $a): array
{
    return cs_rows(cs_all("SELECT id,code,name FROM organizations WHERE is_active=1
        ORDER BY FIELD(code,'CENGICANA','ICC','ATAGUA','ASAZGUA','FUNDAZUCAR','INNOVAHUB')=0,
                 FIELD(code,'CENGICANA','ICC','ATAGUA','ASAZGUA','FUNDAZUCAR','INNOVAHUB'), code='EXTERNAL', name"));
}

function cs_capacities_by_code(int $spaceId): array
{
    $mapa = [];
    foreach (cs_all('SELECT ct.code,sc.capacity FROM space_capacities sc JOIN configuration_types ct ON ct.id=sc.configuration_type_id WHERE sc.space_id=?', [$spaceId]) as $r) {
        $mapa[$r['code']] = (int) $r['capacity'];
    }
    return $mapa;
}

function rpc_get_public_request_catalogs(array $a): array
{
    $salas = [];
    foreach (cs_all("SELECT r.id,r.code,r.name,r.location,s.id AS space_id FROM rooms r JOIN space_rooms sr ON sr.room_id=r.id
                     JOIN spaces s ON s.id=sr.space_id AND s.space_type='single' WHERE r.is_active=1 AND s.is_active=1 ORDER BY r.name") as $r) {
        $salas[] = ['id' => (int) $r['id'], 'code' => $r['code'], 'name' => $r['name'], 'location' => $r['location'],
            'spaceId' => (int) $r['space_id'], 'capacities' => (object) cs_capacities_by_code((int) $r['space_id'])];
    }
    $combinado = cs_one("SELECT id,code,name FROM spaces WHERE code='SPACE_1_2' AND is_active=1 LIMIT 1");
    return [
        'organizations' => array_map(fn($o) => ['id' => (int) $o['id'], 'code' => $o['code'], 'name' => $o['name'], 'canRequestRefreshments' => (bool) $o['can_request_refreshments']],
            cs_all('SELECT id,code,name,can_request_refreshments FROM organizations WHERE is_active=1 ORDER BY name')),
        'meetingTypes' => cs_all('SELECT id,code,name FROM meeting_types WHERE is_active=1 ORDER BY id'),
        'configurations' => cs_all('SELECT id,code,name,description FROM configuration_types WHERE is_active=1 ORDER BY id'),
        'refreshments' => cs_all('SELECT id,code,name FROM refreshments WHERE is_active=1 ORDER BY id'),
        'rooms' => $salas,
        'combinedSpace' => $combinado === null ? null : ['id' => (int) $combinado['id'], 'code' => $combinado['code'], 'name' => $combinado['name'],
            'capacities' => (object) cs_capacities_by_code((int) $combinado['id'])],
    ];
}

function rpc_get_paid_request_catalogs(array $a): array
{
    return [
        'organizations' => cs_all('SELECT id,code,name FROM organizations WHERE is_active=1 ORDER BY name'),
        'meetingTypes' => cs_all('SELECT id,code,name FROM meeting_types WHERE is_active=1 ORDER BY id'),
        'configurations' => cs_all('SELECT id,code,name,description FROM configuration_types WHERE is_active=1 ORDER BY id'),
        'offerings' => cs_rows(cs_all('SELECT * FROM paid_space_offerings WHERE is_active=1 ORDER BY id')),
    ];
}

/** Lista de {starts_at, ends_at} para consultas de disponibilidad (silenciosa ante datos malos). */
function cs_ranges(mixed $lista): array
{
    if (!is_array($lista) || !array_is_list($lista) || count($lista) === 0 || count($lista) > 100) {
        return [];
    }
    $salida = [];
    foreach ($lista as $item) {
        try {
            $salida[] = [cs_ts_in($item['starts_at'] ?? null), cs_ts_in($item['ends_at'] ?? null)];
        } catch (CsError) {
            return [];
        }
    }
    return $salida;
}

function rpc_get_public_space_availability_by_occurrence(array $a): array
{
    $resultado = [];
    $espacios = cs_all('SELECT id,code,name FROM spaces WHERE is_active=1 ORDER BY name');
    foreach (cs_ranges($a['p_occurrences'] ?? null) as [$ini, $fin]) {
        $libres = [];
        if ($fin > $ini) {
            foreach ($espacios as $s) {
                if (cs_space_is_available((int) $s['id'], $ini, $fin)) {
                    $libres[] = ['id' => (int) $s['id'], 'code' => $s['code'], 'name' => $s['name']];
                }
            }
        }
        $resultado[] = ['date' => substr($ini, 0, 10), 'startsAt' => cs_ts_out($ini), 'endsAt' => cs_ts_out($fin), 'spaces' => $libres];
    }
    return $resultado;
}

function rpc_get_public_available_rooms(array $a): array
{
    $rangos = cs_ranges($a['p_occurrences'] ?? null);
    if (!$rangos) {
        return [];
    }
    $resultado = [];
    foreach (cs_all("SELECT r.id,r.code,r.name,s.id AS space_id FROM rooms r JOIN space_rooms sr ON sr.room_id=r.id
                     JOIN spaces s ON s.id=sr.space_id AND s.space_type='single' AND s.is_active=1 WHERE r.is_active=1 ORDER BY r.name") as $r) {
        $ok = true;
        foreach ($rangos as [$ini, $fin]) {
            if ($ini >= $fin || !cs_space_is_available((int) $r['space_id'], $ini, $fin)) {
                $ok = false;
                break;
            }
        }
        if ($ok) {
            $resultado[] = ['id' => (int) $r['id'], 'code' => $r['code'], 'name' => $r['name']];
        }
    }
    return $resultado;
}

function rpc_get_paid_available_offerings(array $a): array
{
    $rangos = cs_ranges($a['p_occurrences'] ?? null);
    if (!$rangos) {
        return [];
    }
    $resultado = [];
    foreach (cs_all("SELECT code,allocation_mode FROM paid_space_offerings WHERE is_active=1 ORDER BY FIELD(code,'TRAINING_HALL','EXECUTIVE_HALL','MAIN_HALL')") as $o) {
        $ok = true;
        foreach ($rangos as [$ini, $fin]) {
            $espacio = cs_paid_space_for($o['allocation_mode'], $ini, $fin);
            if ($espacio === null || !cs_space_is_available($espacio, $ini, $fin)) {
                $ok = false;
                break;
            }
        }
        if ($ok) {
            $resultado[] = $o['code'];
        }
    }
    return $resultado;
}

function rpc_get_paid_offering_availability_by_occurrence(array $a): array
{
    $ofertas = cs_all('SELECT code,allocation_mode FROM paid_space_offerings WHERE is_active=1 ORDER BY id');
    $resultado = [];
    foreach (cs_ranges($a['p_occurrences'] ?? null) as [$ini, $fin]) {
        $codigos = [];
        if ($fin > $ini) {
            foreach ($ofertas as $o) {
                $espacio = cs_paid_space_for($o['allocation_mode'], $ini, $fin);
                if ($espacio !== null && cs_space_is_available($espacio, $ini, $fin)) {
                    $codigos[] = $o['code'];
                }
            }
        }
        $resultado[] = ['date' => substr($ini, 0, 10), 'startsAt' => cs_ts_out($ini), 'endsAt' => cs_ts_out($fin), 'offeringCodes' => $codigos];
    }
    return $resultado;
}

function cs_day_bounds(mixed $fecha): array
{
    $dia = cs_date_in($fecha) ?? date('Y-m-d');
    return [$dia . ' 00:00:00', date('Y-m-d', strtotime($dia . ' +1 day')) . ' 00:00:00'];
}

function rpc_get_public_board(array $a): array
{
    [$ini, $fin] = cs_day_bounds($a['p_date'] ?? null);
    $filas = cs_all(
        "SELECT * FROM (
           SELECT 'meeting' AS item_type,o.id AS item_id,r.id AS room_id,r.name AS room_name,s.name AS space_name,m.title,m.description AS details,
                  o.starts_at,o.ends_at,o.status,ct.name AS configuration_name,mt.name AS meeting_type_name,m.attendees,m.requester_name
             FROM meeting_occurrences o JOIN meetings m ON m.id=o.meeting_id JOIN spaces s ON s.id=o.space_id
             JOIN space_rooms sr ON sr.space_id=s.id JOIN rooms r ON r.id=sr.room_id
             JOIN configuration_types ct ON ct.id=o.configuration_type_id JOIN meeting_types mt ON mt.id=m.meeting_type_id
            WHERE o.status='approved' AND o.starts_at<? AND o.ends_at>?
           UNION ALL
           SELECT 'maintenance',me.id,r.id,r.name,r.name,me.title,me.reason,me.starts_at,me.ends_at,me.status,NULL,NULL,NULL,NULL
             FROM maintenance_events me JOIN rooms r ON r.id=me.room_id
            WHERE me.status='scheduled' AND me.starts_at<? AND me.ends_at>?
           UNION ALL
           SELECT 'room',NULL,r.id,r.name,r.name,NULL,r.location,NULL,NULL,'active',NULL,NULL,NULL,NULL FROM rooms r WHERE r.is_active=1
         ) t ORDER BY room_id, starts_at IS NULL, starts_at",
        [$fin, $ini, $fin, $ini]
    );
    return cs_rows($filas);
}

function rpc_track_external_request(array $a): array
{
    cs_rate_limit('seguimiento', 30, 600);
    $codigo = strtoupper(trim((string) ($a['p_request_code'] ?? '')));
    // El codigo es correlativo (AAAA-NNN): ademas se exige el correo de contacto de la
    // solicitud para que no se puedan recorrer las de otras personas (AUD-2026-004/M-1).
    $correo = strtolower(trim((string) ($a['p_contact_email'] ?? '')));
    if (!preg_match('/^[0-9]{4}-[0-9]{3,}$/', $codigo) || $correo === '' || strlen($correo) > 190) {
        return ['found' => false];
    }
    $m = cs_one(
        "SELECT m.*,org.name AS org_name,mt.name AS type_name,ct.name AS conf_name FROM meetings m
           JOIN organizations org ON org.id=m.request_organization_id JOIN meeting_types mt ON mt.id=m.meeting_type_id
           JOIN configuration_types ct ON ct.id=m.configuration_type_id
          WHERE m.request_source IN ('public','paid') AND UPPER(m.request_code)=? AND LOWER(m.contact_email)=? LIMIT 1",
        [$codigo, $correo]
    );
    if ($m === null) {
        return ['found' => false];
    }
    $ocurrencias = cs_all(
        "SELECT o.*,s.name AS space_name,ct.name AS conf_name,
                (SELECT h.changed_at FROM meeting_occurrence_status_history h WHERE h.occurrence_id=o.id AND h.to_status=o.status ORDER BY h.changed_at DESC LIMIT 1) AS status_changed_at,
                (SELECT h.reason FROM meeting_occurrence_status_history h WHERE h.occurrence_id=o.id AND h.to_status=o.status ORDER BY h.changed_at DESC LIMIT 1) AS status_reason
           FROM meeting_occurrences o JOIN spaces s ON s.id=o.space_id JOIN configuration_types ct ON ct.id=o.configuration_type_id
          WHERE o.meeting_id=? ORDER BY o.starts_at",
        [$m['id']]
    );
    $conteo = ['pending' => 0, 'approved' => 0, 'rejected' => 0, 'cancelled' => 0];
    $ultimo = $m['updated_at'];
    $lista = [];
    foreach ($ocurrencias as $o) {
        $conteo[$o['status']]++;
        $cambio = $o['status_changed_at'] !== null ? substr($o['status_changed_at'], 0, 19) : $o['updated_at'];
        $ultimo = max($ultimo, $cambio);
        $lista[] = [
            'startsAt' => cs_ts_out($o['starts_at']), 'endsAt' => cs_ts_out($o['ends_at']), 'status' => $o['status'],
            'spaceName' => $o['space_name'], 'configuration' => $o['conf_name'],
            'statusAt' => cs_ts_out($o['status_changed_at'] !== null ? substr($o['status_changed_at'], 0, 19) : $o['created_at']),
            'reason' => in_array($o['status'], ['rejected', 'cancelled'], true) ? $o['status_reason'] : null,
        ];
    }
    $estados = array_keys(array_filter($conteo));
    return [
        'found' => true, 'requestCode' => $m['request_code'], 'title' => $m['title'], 'organization' => $m['org_name'],
        'meetingType' => $m['type_name'], 'configuration' => $m['conf_name'], 'attendees' => (int) $m['attendees'],
        'recurrenceType' => $m['recurrence_type'], 'createdAt' => cs_ts_out($m['created_at']), 'updatedAt' => cs_ts_out($ultimo),
        'overallStatus' => count($estados) === 1 ? $estados[0] : 'mixed', 'summary' => $conteo, 'occurrences' => $lista,
    ];
}

function rpc_create_external_meeting_request(array $a): string
{
    if (cs_text($a['p_website'] ?? null) !== null) {
        cs_fail('No fue posible procesar la solicitud.');
    }
    cs_rate_limit('solicitud_publica', 10, 3600);
    $obs = cs_text($a['p_observations'] ?? null);
    if ($obs !== null && mb_strlen($obs) > 1000) {
        cs_fail('Las observaciones no pueden superar 1,000 caracteres.');
    }
    $org = cs_int($a['p_organization_id'] ?? null);
    $refacciones = is_array($a['p_refreshment_ids'] ?? null) ? $a['p_refreshment_ids'] : [];
    if ($refacciones && cs_val('SELECT 1 FROM organizations WHERE id=? AND is_active=1 AND can_request_refreshments=1', [$org]) === null) {
        cs_fail('La refacción solo está disponible para solicitudes de Cengicaña.');
    }
    $correo = strtolower(trim((string) ($a['p_contact_email'] ?? '')));
    if ((int) cs_val("SELECT COUNT(*) FROM meetings WHERE request_source='public' AND LOWER(contact_email)=? AND created_at > NOW() - INTERVAL 1 HOUR", [$correo]) >= 5) {
        cs_fail('Se alcanzó el límite de solicitudes para este correo. Intenta nuevamente más tarde.');
    }
    $nombre = (string) ($a['p_contact_name'] ?? '');
    [, $codigo] = cs_create_request_core([
        'requested_by' => null, 'requester_name' => $nombre, 'requester_email' => $correo, 'organization_id' => $org, 'department_id' => null,
        'actor_role' => 'user', 'source' => 'public', 'contact_name' => $nombre, 'contact_email' => $correo,
        'contact_phone' => $a['p_contact_phone'] ?? null, 'title' => $a['p_title'] ?? null, 'description' => $a['p_description'] ?? null,
        'meeting_type_id' => cs_int($a['p_meeting_type_id'] ?? null), 'configuration_type_id' => cs_int($a['p_configuration_type_id'] ?? null),
        'attendees' => cs_int($a['p_attendees'] ?? null), 'occurrences' => cs_parse_occurrences($a['p_occurrences'] ?? null),
        'recurrence_type' => (string) ($a['p_recurrence_type'] ?? 'none'), 'recurrence_end_date' => cs_date_in($a['p_recurrence_end_date'] ?? null),
        'refreshment_ids' => array_map('cs_int', $refacciones), 'observations' => $obs,
    ]);
    return $codigo;
}

function rpc_create_paid_meeting_request(array $a): string
{
    if (cs_text($a['p_website'] ?? null) !== null) {
        cs_fail('No fue posible procesar la solicitud.');
    }
    cs_rate_limit('solicitud_publica', 10, 3600);
    $recurrencia = (string) ($a['p_recurrence_type'] ?? 'none');
    if (!in_array($recurrencia, CS_RECURRENCIAS, true)) {
        cs_fail('Tipo de recurrencia inválido.');
    }
    $fechas = cs_parse_occurrences($a['p_occurrences'] ?? null);
    if (count($fechas) < 1) {
        cs_fail('Las fechas son inválidas.');
    }
    if ($recurrencia === 'none' && count($fechas) !== 1) {
        cs_fail('Una reunión no recurrente debe contener una fecha.');
    }
    if ($recurrencia !== 'none' && count($fechas) < 2) {
        cs_fail('Una reunión recurrente debe contener al menos dos fechas.');
    }
    $org = cs_int($a['p_organization_id'] ?? null);
    if (cs_val('SELECT 1 FROM organizations WHERE id=? AND is_active=1', [$org]) === null) {
        cs_fail('Organización inválida.');
    }
    $tipo = cs_int($a['p_meeting_type_id'] ?? null);
    if (cs_val('SELECT 1 FROM meeting_types WHERE id=? AND is_active=1', [$tipo]) === null) {
        cs_fail('Tipo de reunión inválido.');
    }
    $asistentes = cs_int($a['p_attendees'] ?? null);
    if ($asistentes === null || $asistentes <= 0) {
        cs_fail('La cantidad de asistentes debe ser mayor que cero.');
    }
    $nombre = cs_text($a['p_contact_name'] ?? null);
    $correo = cs_text($a['p_contact_email'] ?? null);
    $telefono = cs_text($a['p_contact_phone'] ?? null);
    if ($nombre === null || $correo === null || $telefono === null) {
        cs_fail('Completa los datos de contacto.');
    }
    if (!filter_var($correo, FILTER_VALIDATE_EMAIL) || mb_strlen($nombre) > 190 || strlen($telefono) > 40) {
        cs_fail('Revisa los datos de contacto.');
    }
    $titulo = cs_text($a['p_title'] ?? null) ?? '';
    if (mb_strlen($titulo) < 3 || mb_strlen($titulo) > 180) {
        cs_fail('El título debe contener entre 3 y 180 caracteres.');
    }
    $obs = cs_text($a['p_observations'] ?? null);
    if ($obs !== null && mb_strlen($obs) > 1000) {
        cs_fail('Las observaciones no pueden superar 1,000 caracteres.');
    }
    $confBase = cs_int($a['p_configuration_type_id'] ?? null);
    $ofertaBase = strtoupper(trim((string) ($a['p_offering_code'] ?? '')));

    // Primera pasada: validar y cotizar; segunda: insertar (igual que la funcion original).
    $plan = [];
    $total = 0.0;
    foreach ($fechas as $f) {
        if ($f['starts_at'] === null || $f['ends_at'] === null) {
            cs_fail('Las fechas son inválidas.');
        }
        $codigoOferta = $f['offering_code'] ?: $ofertaBase;
        $confId = $f['configuration_type_id'] ?? $confBase;
        $oferta = cs_one('SELECT * FROM paid_space_offerings WHERE code=? AND is_active=1', [$codigoOferta]);
        $confCode = cs_val('SELECT code FROM configuration_types WHERE id=? AND is_active=1', [$confId]);
        if ($oferta === null || $confCode === null) {
            cs_fail('El espacio comercial o la distribución seleccionada no es válida.');
        }
        $capacidades = json_decode((string) $oferta['capacities'], true) ?: [];
        if ((int) ($capacidades[$confCode] ?? 0) < $asistentes) {
            cs_fail('La capacidad del espacio comercial es insuficiente en una de las fechas.');
        }
        $espacio = cs_paid_space_for($oferta['allocation_mode'], $f['starts_at'], $f['ends_at'], $confCode, $asistentes);
        if ($espacio === null) {
            cs_fail('El espacio comercial no está disponible en una de las fechas.');
        }
        cs_validate_space_capacity($espacio, (int) $confId, $asistentes);
        if (!cs_space_is_available($espacio, $f['starts_at'], $f['ends_at'])) {
            cs_fail('El espacio solicitado ya está ocupado en una de las fechas.');
        }
        if ($f['ends_at'] <= $f['starts_at']) {
            cs_fail('La hora final debe ser posterior a la hora de inicio.');
        }
        $cotizacion = cs_paid_quote($oferta, $f['starts_at'], $f['ends_at']);
        $total += $cotizacion;
        $plan[] = [$f, $oferta['code'], (int) $confId, $espacio, round($cotizacion, 2)];
    }
    for ($i = 0; $i < count($plan); $i++) {
        for ($j = $i + 1; $j < count($plan); $j++) {
            if ($plan[$i][0]['ends_at'] > $plan[$j][0]['starts_at'] && $plan[$j][0]['ends_at'] > $plan[$i][0]['starts_at']) {
                cs_fail('Dos fechas de la misma solicitud se traslapan entre sí.');
            }
        }
    }
    $ofertaPrincipal = cs_val('SELECT code FROM paid_space_offerings WHERE code=? AND is_active=1', [$ofertaBase]);
    if ($ofertaPrincipal === null) {
        cs_fail('Oferta comercial no encontrada.');
    }
    $id = cs_uuid();
    $codigo = cs_generate_request_code();
    cs_exec("INSERT INTO meetings(id,request_code,requester_name,requester_email,request_organization_id,meeting_type_id,configuration_type_id,title,description,observations,attendees,recurrence_type,recurrence_end_date,contact_name,contact_email,contact_phone,request_source,paid_offering_code,quoted_amount,payment_status)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,'paid',?,?,'quoted')", [
        $id, $codigo, $nombre, strtolower($correo), $org, $tipo, $confBase, $titulo, cs_text($a['p_description'] ?? null), $obs, $asistentes,
        $recurrencia, cs_date_in($a['p_recurrence_end_date'] ?? null), $nombre, strtolower($correo), $telefono, $ofertaPrincipal, round($total, 2),
    ]);
    foreach ($plan as [$f, $codigoOferta, $confId, $espacio, $cotizacion]) {
        $occ = cs_uuid();
        cs_exec('INSERT INTO meeting_occurrences(id,meeting_id,space_id,configuration_type_id,paid_offering_code,quoted_amount,starts_at,ends_at) VALUES (?,?,?,?,?,?,?,?)',
            [$occ, $id, $espacio, $confId, $codigoOferta, $cotizacion, $f['starts_at'], $f['ends_at']]);
        cs_exec("INSERT INTO meeting_occurrence_status_history(occurrence_id,to_status,reason,actor_name,actor_role) VALUES (?,'pending','Solicitud externa comercial creada',?,'user')", [$occ, $nombre]);
        cs_block_space($espacio, 'payment_hold', $f['starts_at'], $f['ends_at'], $occ, null, 'El espacio solicitado ya está ocupado en una de las fechas.');
    }
    cs_audit('create_paid_request', 'meeting', $id, ['request_code' => $codigo, 'quoted_amount' => round($total, 2)], null, 'user', true);
    cs_event('request', 'meeting', $id);
    return $codigo;
}

/* ===================== Usuarios con sesion ===================== */

function rpc_get_my_module_permissions(array $a): array
{
    if (strtolower((string) ($a['p_module_code'] ?? '')) !== 'salas') {
        return [];
    }
    $c = cs_require_user();
    $permisos = $c['super'] ? CS_PERMISOS : $c['perms'];
    sort($permisos);
    return array_map(fn($p) => ['permission_code' => $p], $permisos);
}

function rpc_get_my_modules(array $a): array
{
    $c = cs_require_user();
    return [['code' => 'salas', 'name' => 'CengiSalas', 'description' => 'Reserva de salones', 'route' => 'index.html',
        'module_role' => $c['salas_role'], 'sort_order' => 1]];
}

function rpc_check_space_availability(array $a): bool
{
    cs_require_user();
    $excluir = $a['p_exclude_occurrence_id'] ?? null;
    return cs_space_is_available((int) cs_int($a['p_space_id'] ?? null), cs_ts_in($a['p_starts_at'] ?? null), cs_ts_in($a['p_ends_at'] ?? null), cs_is_uuid($excluir) ? $excluir : null);
}

function rpc_get_agenda(array $a): array
{
    $c = cs_require_user();
    [$ini, $fin] = cs_day_bounds($a['p_date'] ?? null);
    $admin = cs_is_admin() ? 1 : 0;
    return cs_rows(cs_all(
        "SELECT o.id AS occurrence_id,m.id AS meeting_id,m.request_code,m.title,s.id AS space_id,s.name AS space_name,o.starts_at,o.ends_at,o.status,
                m.requester_name,mt.name AS meeting_type_name,ct.name AS configuration_name,m.attendees
           FROM meeting_occurrences o JOIN meetings m ON m.id=o.meeting_id JOIN spaces s ON s.id=o.space_id
           JOIN meeting_types mt ON mt.id=m.meeting_type_id JOIN configuration_types ct ON ct.id=o.configuration_type_id
          WHERE o.starts_at<? AND o.ends_at>? AND (?=1 OR o.status='approved' OR m.requested_by=?)
          ORDER BY o.starts_at,s.name",
        [$fin, $ini, $admin, $c['uid']]
    ));
}

function rpc_get_incident_occurrences(array $a): array
{
    $c = cs_require_user();
    $filas = cs_all(
        "SELECT o.id AS occurrence_id,m.id AS meeting_id,m.request_code,m.title,m.requester_name,m.requested_by,org.name AS organization_name,
                s.id AS space_id,s.name AS space_name,o.starts_at,o.ends_at,o.status,ct.name AS configuration_name,m.attendees,
                r.result AS review_result,r.reviewed_by_name,r.reviewed_at
           FROM meeting_occurrences o JOIN meetings m ON m.id=o.meeting_id JOIN organizations org ON org.id=m.request_organization_id
           JOIN spaces s ON s.id=o.space_id JOIN configuration_types ct ON ct.id=o.configuration_type_id
           LEFT JOIN meeting_incident_reviews r ON r.occurrence_id=o.id
          WHERE o.status='approved' AND (?=1 OR m.requested_by=?)
          ORDER BY o.starts_at DESC,s.name",
        [cs_is_admin() ? 1 : 0, $c['uid']]
    );
    $incidencias = [];
    if ($filas) {
        $ids = array_column($filas, 'occurrence_id');
        $marcas = implode(',', array_fill(0, count($ids), '?'));
        foreach (cs_all("SELECT * FROM meeting_incidents WHERE occurrence_id IN ($marcas) ORDER BY incident_type,item_name IS NOT NULL,item_name,id", $ids) as $i) {
            $incidencias[$i['occurrence_id']][] = [
                'id' => (int) $i['id'], 'type' => $i['incident_type'], 'itemName' => $i['item_name'], 'notes' => $i['notes'],
                'reportedBy' => $i['reported_by_name'], 'createdAt' => cs_ts_out($i['created_at']), 'updatedAt' => cs_ts_out($i['updated_at']),
                'status' => $i['status'], 'resolvedAt' => cs_ts_out($i['resolved_at']), 'resolvedBy' => $i['resolved_by_name'],
                'resolutionNotes' => $i['resolution_notes'],
            ];
        }
    }
    return array_map(function ($f) use ($incidencias) {
        $f = cs_out($f);
        $f['incidents'] = $incidencias[$f['occurrence_id']] ?? [];
        return $f;
    }, $filas);
}

function rpc_create_meeting_request(array $a): string
{
    $c = cs_require_user();
    $obs = cs_text($a['p_observations'] ?? null);
    if ($obs !== null && mb_strlen($obs) > 1000) {
        cs_fail('Las observaciones no pueden superar 1,000 caracteres.');
    }
    if ($c['organization_id'] === null) {
        cs_fail('El usuario debe tener una organización asignada.');
    }
    $refacciones = is_array($a['p_refreshment_ids'] ?? null) ? $a['p_refreshment_ids'] : [];
    if ($refacciones && cs_val('SELECT 1 FROM organizations WHERE id=? AND can_request_refreshments=1 AND is_active=1', [$c['organization_id']]) === null) {
        cs_fail('La refacción solo está disponible para usuarios de Cengicaña.');
    }
    [$id] = cs_create_request_core([
        'requested_by' => $c['uid'], 'requester_name' => $c['name'], 'requester_email' => $c['email'],
        'organization_id' => $c['organization_id'], 'department_id' => $c['department_id'], 'actor_role' => $c['role'], 'source' => 'registered',
        'contact_name' => $a['p_contact_name'] ?? null, 'contact_email' => $a['p_contact_email'] ?? null, 'contact_phone' => $a['p_contact_phone'] ?? null,
        'title' => $a['p_title'] ?? null, 'description' => $a['p_description'] ?? null,
        'meeting_type_id' => cs_int($a['p_meeting_type_id'] ?? null), 'configuration_type_id' => cs_int($a['p_configuration_type_id'] ?? null),
        'attendees' => cs_int($a['p_attendees'] ?? null), 'occurrences' => cs_parse_occurrences($a['p_occurrences'] ?? null),
        'recurrence_type' => (string) ($a['p_recurrence_type'] ?? 'none'), 'recurrence_end_date' => cs_date_in($a['p_recurrence_end_date'] ?? null),
        'refreshment_ids' => array_map('cs_int', $refacciones), 'observations' => $obs,
    ]);
    return $id;
}

function cs_target_occurrence(mixed $id): array
{
    if (!cs_is_uuid($id)) {
        cs_fail('Reunión no encontrada.', 404);
    }
    $o = cs_one('SELECT * FROM meeting_occurrences WHERE id=? FOR UPDATE', [$id]);
    if ($o === null) {
        cs_fail('Reunión no encontrada.', 404);
    }
    return $o;
}

/** Ocurrencias afectadas: la indicada o toda la serie, con estado y vigencia filtrados. */
function cs_series(array $objetivo, bool $serie, array $estados, bool $soloFuturas): array
{
    $marcas = implode(',', array_fill(0, count($estados), '?'));
    return cs_all(
        "SELECT o.*,m.attendees FROM meeting_occurrences o JOIN meetings m ON m.id=o.meeting_id
          WHERE (o.id=? OR (?=1 AND o.meeting_id=?)) AND o.status IN ($marcas)" . ($soloFuturas ? ' AND o.ends_at>NOW()' : '') . '
          ORDER BY o.starts_at FOR UPDATE',
        [$objetivo['id'], $serie ? 1 : 0, $objetivo['meeting_id'], ...$estados]
    );
}

function cs_status_history(string $occ, ?string $de, string $a, string $motivo, string $rol): void
{
    $c = cs_ctx();
    cs_exec('INSERT INTO meeting_occurrence_status_history(occurrence_id,from_status,to_status,reason,changed_by,actor_name,actor_role) VALUES (?,?,?,?,?,?,?)',
        [$occ, $de, $a, $motivo, $c['uid'] ?? null, cs_actor_name(), $rol]);
}

function cs_require_unfinished(array $o): void
{
    if ($o['ends_at'] <= cs_now()) {
        cs_fail('La reunión ya finalizó y no admite modificaciones.');
    }
}

function rpc_approve_occurrence(array $a): int
{
    cs_require_admin();
    $objetivo = cs_target_occurrence($a['p_occurrence_id'] ?? null);
    cs_require_unfinished($objetivo);
    if (!in_array($objetivo['status'], ['pending', 'rejected'], true)) {
        cs_fail('Solo se pueden aprobar solicitudes pendientes o rechazadas.');
    }
    $n = 0;
    foreach (cs_series($objetivo, cs_bool($a['p_apply_to_series'] ?? false), ['pending', 'rejected'], true) as $o) {
        cs_validate_space_capacity((int) $o['space_id'], (int) $o['configuration_type_id'], (int) $o['attendees']);
        cs_exec("UPDATE room_blocks SET active=0 WHERE occurrence_id=? AND block_type='payment_hold' AND active=1", [$o['id']]);
        cs_block_space((int) $o['space_id'], 'meeting', $o['starts_at'], $o['ends_at'], $o['id'], null,
            'No se puede aprobar: uno de los salones físicos ya está ocupado en ese horario.');
        cs_exec("UPDATE meeting_occurrences SET status='approved' WHERE id=?", [$o['id']]);
        cs_status_history($o['id'], $o['status'], 'approved', 'Aprobada por administración', 'admin');
        cs_event('upsert', 'meeting_occurrence', $o['id']);
        $n++;
    }
    cs_audit('approve', 'meeting_occurrence', $objetivo['id'], ['affected' => $n], null, 'admin');
    return $n;
}

function rpc_reject_occurrence(array $a): int
{
    cs_require_admin();
    $motivo = cs_text($a['p_reason'] ?? null);
    if ($motivo === null) {
        cs_fail('Debe indicar el motivo del rechazo.');
    }
    $objetivo = cs_target_occurrence($a['p_occurrence_id'] ?? null);
    cs_require_unfinished($objetivo);
    if ($objetivo['status'] !== 'pending') {
        cs_fail('Solo se pueden rechazar solicitudes pendientes.');
    }
    $n = 0;
    foreach (cs_series($objetivo, cs_bool($a['p_apply_to_series'] ?? false), ['pending'], true) as $o) {
        cs_exec("UPDATE room_blocks SET active=0 WHERE occurrence_id=? AND block_type='payment_hold' AND active=1", [$o['id']]);
        cs_exec("UPDATE meeting_occurrences SET status='rejected' WHERE id=?", [$o['id']]);
        cs_status_history($o['id'], 'pending', 'rejected', $motivo, 'admin');
        cs_event('remove', 'meeting_occurrence', $o['id']);
        $n++;
    }
    cs_audit('reject', 'meeting_occurrence', $objetivo['id'], ['affected' => $n, 'reason' => $motivo], null, 'admin');
    return $n;
}

function rpc_cancel_occurrence(array $a): int
{
    $c = cs_require_user();
    $objetivo = cs_target_occurrence($a['p_occurrence_id'] ?? null);
    $duenio = cs_val('SELECT requested_by FROM meetings WHERE id=?', [$objetivo['meeting_id']]);
    if (!cs_is_admin() && $duenio !== $c['uid']) {
        cs_fail('Solo puede cancelar sus propias reuniones.', 403);
    }
    if (!in_array($objetivo['status'], ['pending', 'approved'], true)) {
        cs_fail('Solo se pueden cancelar solicitudes pendientes o aprobadas.');
    }
    $motivo = cs_text($a['p_reason'] ?? null);
    $n = 0;
    foreach (cs_series($objetivo, cs_bool($a['p_apply_to_series'] ?? false), ['pending', 'approved'], false) as $o) {
        if ($o['ends_at'] <= cs_now()) {
            // Equivale al disparador prevent_finished_occurrence_changes.
            cs_fail('La reunión ya finalizó y no admite modificaciones.');
        }
        cs_exec('UPDATE room_blocks SET active=0 WHERE occurrence_id=? AND active=1', [$o['id']]);
        cs_exec("UPDATE meeting_occurrences SET status='cancelled' WHERE id=?", [$o['id']]);
        cs_status_history($o['id'], $o['status'], 'cancelled', $motivo ?? 'Cancelada', $c['role']);
        cs_event('remove', 'meeting_occurrence', $o['id']);
        $n++;
    }
    cs_audit('cancel', 'meeting_occurrence', $objetivo['id'], ['affected' => $n, 'reason' => $motivo]);
    return $n;
}

function rpc_admin_reschedule_occurrence(array $a): int
{
    cs_require_admin();
    $hIni = (string) ($a['p_start_time'] ?? '');
    $hFin = (string) ($a['p_end_time'] ?? '');
    if (!preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $hIni) || !preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $hFin) || $hFin <= $hIni) {
        cs_fail('La hora final debe ser posterior a la hora de inicio.');
    }
    $hIni = substr($hIni . ':00', 0, 8);
    $hFin = substr($hFin . ':00', 0, 8);
    $motivo = cs_text($a['p_reason'] ?? 'Cambio de horario por administración');
    if ($motivo === null) {
        cs_fail('Debe indicar el motivo del cambio de horario.');
    }
    $objetivo = cs_target_occurrence($a['p_occurrence_id'] ?? null);
    cs_require_unfinished($objetivo);
    if ($objetivo['status'] === 'cancelled') {
        cs_fail('No se puede cambiar el horario de una reunión cancelada.');
    }
    $n = 0;
    foreach (cs_series($objetivo, cs_bool($a['p_apply_to_series'] ?? false), ['pending', 'approved', 'rejected'], true) as $o) {
        $dia = substr($o['starts_at'], 0, 10);
        [$ini, $fin] = ["$dia $hIni", "$dia $hFin"];
        cs_validate_space_capacity((int) $o['space_id'], (int) $o['configuration_type_id'], (int) $o['attendees']);
        if (!cs_space_is_available((int) $o['space_id'], $ini, $fin, $o['id'])) {
            cs_fail('No se puede cambiar el horario: el salón está ocupado en una de las fechas seleccionadas.');
        }
        if ($o['status'] === 'approved') {
            foreach (cs_all('SELECT room_id FROM room_blocks WHERE occurrence_id=? AND active=1', [$o['id']]) as $b) {
                cs_assert_room_free((int) $b['room_id'], $ini, $fin, $o['id'], 'No se puede cambiar el horario: uno de los salones físicos ya está ocupado.');
            }
            cs_exec('UPDATE room_blocks SET starts_at=?,ends_at=? WHERE occurrence_id=? AND active=1', [$ini, $fin, $o['id']]);
        }
        cs_exec('UPDATE meeting_occurrences SET starts_at=?,ends_at=? WHERE id=?', [$ini, $fin, $o['id']]);
        cs_audit('reschedule', 'meeting_occurrence', $o['id'], ['starts_at' => cs_ts_out($ini), 'ends_at' => cs_ts_out($fin), 'reason' => $motivo],
            ['starts_at' => cs_ts_out($o['starts_at']), 'ends_at' => cs_ts_out($o['ends_at'])], 'admin');
        cs_event('upsert', 'meeting_occurrence', $o['id']);
        $n++;
    }
    return $n;
}

function rpc_move_occurrence(array $a): int
{
    $c = cs_require_admin();
    $nuevo = (int) cs_int($a['p_new_space_id'] ?? null);
    $objetivo = cs_target_occurrence($a['p_occurrence_id'] ?? null);
    cs_require_unfinished($objetivo);
    if ($objetivo['status'] === 'cancelled') {
        cs_fail('No se puede mover una reunión cancelada.');
    }
    $motivo = cs_text($a['p_reason'] ?? null);
    $n = 0;
    foreach (cs_series($objetivo, cs_bool($a['p_apply_to_series'] ?? false), ['pending', 'approved', 'rejected'], true) as $o) {
        cs_validate_space_capacity($nuevo, (int) $o['configuration_type_id'], (int) $o['attendees']);
        if ($o['status'] === 'approved') {
            cs_exec('UPDATE room_blocks SET active=0 WHERE occurrence_id=? AND active=1', [$o['id']]);
            cs_block_space($nuevo, 'meeting', $o['starts_at'], $o['ends_at'], $o['id'], null,
                'No se puede mover: uno de los salones físicos ya está ocupado en ese horario.');
        }
        cs_exec('UPDATE meeting_occurrences SET space_id=? WHERE id=?', [$nuevo, $o['id']]);
        cs_exec("INSERT INTO meeting_occurrence_space_history(occurrence_id,old_space_id,new_space_id,changed_by,actor_name,actor_role,reason) VALUES (?,?,?,?,?,'admin',?)",
            [$o['id'], (int) $o['space_id'], $nuevo, $c['uid'], cs_actor_name(), $motivo ?? 'Cambio de salón']);
        cs_event('upsert', 'meeting_occurrence', $o['id']);
        $n++;
    }
    cs_audit('move', 'meeting_occurrence', $objetivo['id'], ['new_space_id' => $nuevo, 'affected' => $n, 'reason' => $motivo], null, 'admin');
    return $n;
}

function rpc_admin_save_meeting_incidents(array $a): ?bool
{
    $c = cs_require_admin();
    $o = cs_target_occurrence($a['p_occurrence_id'] ?? null);
    if ($o['status'] !== 'approved') {
        cs_fail('Solo se pueden registrar incidencias en reuniones aprobadas.');
    }
    $lista = $a['p_incidents'] ?? null;
    if (!is_array($lista) || !array_is_list($lista) || count($lista) > 100) {
        cs_fail('La lista de incidencias no es válida.');
    }
    $llaves = [];
    foreach ($lista as $item) {
        $tipo = strtolower((string) cs_text($item['type'] ?? null));
        $nombre = cs_text($item['itemName'] ?? null);
        $nota = cs_text($item['notes'] ?? null);
        if (!in_array($tipo, ['screen_on', 'ac_unattended', 'missing_equipment', 'other'], true)) {
            cs_fail('Tipo de incidencia inválido.');
        }
        if ($tipo === 'missing_equipment' && $nombre === null) {
            cs_fail('Cada equipo faltante debe tener un nombre.');
        }
        if ($tipo === 'other' && $nombre === null) {
            cs_fail('Describe la incidencia marcada como Otro.');
        }
        if (!in_array($tipo, ['missing_equipment', 'other'], true)) {
            $nombre = null;
        }
        if (mb_strlen((string) $nombre) > 200) {
            cs_fail('La descripción no puede superar 200 caracteres.');
        }
        if (mb_strlen((string) $nota) > 1000) {
            cs_fail('La observación no puede superar 1000 caracteres.');
        }
        $llaves[] = $tipo . ':' . mb_strtolower((string) $nombre);
        cs_exec('INSERT INTO meeting_incidents(occurrence_id,incident_type,item_name,notes,reported_by,reported_by_name) VALUES (?,?,?,?,?,?)
                 ON DUPLICATE KEY UPDATE notes=VALUES(notes),updated_at=NOW()', [$o['id'], $tipo, $nombre, $nota, $c['uid'], cs_actor_name()]);
    }
    if ($llaves) {
        $marcas = implode(',', array_fill(0, count($llaves), '?'));
        cs_exec("DELETE FROM meeting_incidents WHERE occurrence_id=? AND incident_key NOT IN ($marcas)", [$o['id'], ...$llaves]);
    } else {
        cs_exec('DELETE FROM meeting_incidents WHERE occurrence_id=?', [$o['id']]);
    }
    cs_exec('INSERT INTO meeting_incident_reviews(occurrence_id,result,reviewed_by,reviewed_by_name,reviewed_at) VALUES (?,?,?,?,NOW())
             ON DUPLICATE KEY UPDATE result=VALUES(result),reviewed_by=VALUES(reviewed_by),reviewed_by_name=VALUES(reviewed_by_name),reviewed_at=NOW()',
        [$o['id'], $llaves ? 'with_issues' : 'no_issues', $c['uid'], cs_actor_name()]);
    cs_audit('save_incidents', 'meeting_occurrence', $o['id'], ['incidents' => $lista], null, 'admin');
    cs_event('incident', 'meeting_occurrence', $o['id']);
    return null;
}

function rpc_admin_set_incident_status(array $a): ?bool
{
    $c = cs_require_admin();
    $estado = strtolower((string) cs_text($a['p_status'] ?? null));
    $nota = cs_text($a['p_notes'] ?? null);
    if (!in_array($estado, ['open', 'resolved'], true)) {
        cs_fail('Estado de seguimiento inválido.');
    }
    if (mb_strlen((string) $nota) > 1000) {
        cs_fail('La nota no puede superar 1000 caracteres.');
    }
    $id = (int) cs_int($a['p_incident_id'] ?? null);
    $occ = cs_val('SELECT occurrence_id FROM meeting_incidents WHERE id=? FOR UPDATE', [$id]);
    if ($occ === null) {
        cs_fail('No se encontró la incidencia.');
    }
    $resuelta = $estado === 'resolved';
    cs_exec('UPDATE meeting_incidents SET status=?,resolved_at=?,resolved_by=?,resolved_by_name=?,resolution_notes=? WHERE id=?', [
        $estado, $resuelta ? cs_now() : null, $resuelta ? $c['uid'] : null, $resuelta ? cs_actor_name() : null, $resuelta ? $nota : null, $id,
    ]);
    cs_audit('set_incident_status', 'meeting_incident', (string) $id, ['status' => $estado, 'notes' => $nota], null, 'admin');
    cs_event('incident', 'meeting_occurrence', $occ);
    return null;
}

function rpc_schedule_maintenance(array $a): string
{
    $c = cs_require_admin();
    $ini = cs_ts_in($a['p_starts_at'] ?? null);
    $fin = cs_ts_in($a['p_ends_at'] ?? null);
    if ($fin <= $ini) {
        cs_fail('La fecha final debe ser posterior a la inicial.');
    }
    $motivo = cs_text($a['p_reason'] ?? null);
    if ($motivo === null) {
        cs_fail('Debe indicar el motivo del mantenimiento.');
    }
    $sala = (int) cs_int($a['p_room_id'] ?? null);
    if (cs_val('SELECT 1 FROM rooms WHERE id=? AND is_active=1', [$sala]) === null) {
        cs_fail('Salón inválido o inactivo.');
    }
    $id = cs_uuid();
    cs_exec('INSERT INTO maintenance_events(id,room_id,title,reason,starts_at,ends_at,all_day,created_by) VALUES (?,?,?,?,?,?,?,?)',
        [$id, $sala, cs_text($a['p_title'] ?? null) ?? 'Mantenimiento', $motivo, $ini, $fin, cs_bool($a['p_all_day'] ?? false) ? 1 : 0, $c['uid']]);
    cs_assert_room_free($sala, $ini, $fin, null, 'No se puede agendar el mantenimiento: el salón ya está ocupado.');
    cs_exec("INSERT INTO room_blocks(room_id,maintenance_id,block_type,starts_at,ends_at) VALUES (?,?,'maintenance',?,?)", [$sala, $id, $ini, $fin]);
    cs_event('upsert', 'maintenance', $id);
    cs_audit('schedule', 'maintenance', $id, ['room_id' => $sala, 'starts_at' => cs_ts_out($ini), 'ends_at' => cs_ts_out($fin)], null, 'admin');
    return $id;
}

function rpc_cancel_maintenance(array $a): ?bool
{
    $c = cs_require_admin();
    $id = $a['p_maintenance_id'] ?? null;
    if (!cs_is_uuid($id) || cs_val("SELECT 1 FROM maintenance_events WHERE id=? AND status='scheduled' FOR UPDATE", [$id]) === null) {
        cs_fail('El mantenimiento no existe o ya no está programado.');
    }
    cs_exec('UPDATE room_blocks SET active=0 WHERE maintenance_id=? AND active=1', [$id]);
    cs_exec("UPDATE maintenance_events SET status='cancelled',cancelled_by=?,cancelled_at=NOW() WHERE id=?", [$c['uid'], $id]);
    cs_event('remove', 'maintenance', $id);
    cs_audit('cancel', 'maintenance', $id, ['reason' => $a['p_reason'] ?? null], null, 'admin');
    return null;
}

function rpc_admin_create_organization(array $a): int
{
    cs_require_admin();
    $nombre = cs_text($a['p_name'] ?? null);
    if ($nombre === null) {
        cs_fail('Debe indicar el nombre de la institución.');
    }
    $codigo = trim(strtoupper((string) preg_replace('/[^A-Za-z0-9]+/', '_', trim((string) ($a['p_code'] ?? '')))), '_');
    if ($codigo === '' || strlen($codigo) > 60 || mb_strlen($nombre) > 190) {
        cs_fail('Debe indicar un código válido.');
    }
    if (cs_val('SELECT 1 FROM organizations WHERE code=?', [$codigo]) !== null) {
        cs_fail('Ya existe una institución con ese código.');
    }
    cs_exec('INSERT INTO organizations(code,name,can_request_refreshments,is_active) VALUES (?,?,0,1)', [$codigo, $nombre]);
    $id = (int) cs_db()->lastInsertId();
    cs_audit('create', 'organization', (string) $id, ['code' => $codigo, 'name' => $nombre], null, 'admin');
    cs_event('upsert', 'organization', (string) $id);
    return $id;
}

function cs_require_permission(string $permiso): array
{
    $c = cs_require_user();
    if (!cs_can($permiso) && !cs_is_admin()) {
        cs_fail('No tienes permiso para esta acción.', 403);
    }
    return $c;
}

function rpc_admin_create_room(array $a): int
{
    $c = cs_require_admin();
    $nombre = cs_text($a['p_name'] ?? null);
    if ($nombre === null) {
        cs_fail('El nombre es obligatorio.');
    }
    $u = (int) cs_int($a['p_u_capacity'] ?? null);
    $escuela = (int) cs_int($a['p_school_capacity'] ?? null);
    if ($u <= 0 || $escuela <= 0) {
        cs_fail('Las capacidades deben ser mayores que cero.');
    }
    $sufijo = strtoupper(substr(bin2hex(random_bytes(4)), 0, 8));
    cs_exec('INSERT INTO rooms(code,name,location,description,created_by) VALUES (?,?,?,?,?)',
        ['ROOM_' . $sufijo, $nombre, cs_text($a['p_location'] ?? null), cs_text($a['p_description'] ?? null), $c['uid']]);
    $sala = (int) cs_db()->lastInsertId();
    cs_exec("INSERT INTO spaces(code,name,space_type,created_by) VALUES (?,?,'single',?)", ['SPACE_' . $sufijo, $nombre, $c['uid']]);
    $espacio = (int) cs_db()->lastInsertId();
    cs_exec('INSERT INTO space_rooms(space_id,room_id) VALUES (?,?)', [$espacio, $sala]);
    cs_exec("INSERT INTO space_capacities(space_id,configuration_type_id,capacity)
             SELECT ?,id,? FROM configuration_types WHERE code='U' UNION ALL SELECT ?,id,? FROM configuration_types WHERE code='SCHOOL'",
        [$espacio, $u, $espacio, $escuela]);
    cs_audit('create', 'room', (string) $sala, ['name' => $nombre], null, 'admin');
    cs_event('upsert', 'room', (string) $sala);
    return $sala;
}

function rpc_admin_update_room(array $a): ?bool
{
    cs_require_admin();
    $sala = (int) cs_int($a['p_room_id'] ?? null);
    $nombre = cs_text($a['p_name'] ?? null);
    if ($nombre === null) {
        cs_fail('El nombre es obligatorio.');
    }
    $u = (int) cs_int($a['p_u_capacity'] ?? null);
    $escuela = (int) cs_int($a['p_school_capacity'] ?? null);
    if ($u <= 0 || $escuela <= 0) {
        cs_fail('Las capacidades deben ser mayores que cero.');
    }
    $activo = cs_bool($a['p_is_active'] ?? false);
    if (!$activo && cs_val('SELECT 1 FROM room_blocks WHERE room_id=? AND active=1 AND ends_at>NOW() LIMIT 1', [$sala]) !== null) {
        cs_fail('No puede desactivar un salón con reservas o mantenimientos futuros.');
    }
    if (cs_val('SELECT 1 FROM rooms WHERE id=?', [$sala]) === null) {
        cs_fail('Salón no encontrado.');
    }
    cs_exec('UPDATE rooms SET name=?,location=?,description=?,is_active=? WHERE id=?',
        [$nombre, cs_text($a['p_location'] ?? null), cs_text($a['p_description'] ?? null), $activo ? 1 : 0, $sala]);
    $espacio = cs_val("SELECT sr.space_id FROM space_rooms sr JOIN spaces s ON s.id=sr.space_id WHERE sr.room_id=? AND s.space_type='single'", [$sala]);
    if ($espacio === null) {
        cs_fail('Salón no encontrado.');
    }
    cs_exec('UPDATE spaces SET name=?,is_active=? WHERE id=?', [$nombre, $activo ? 1 : 0, $espacio]);
    cs_exec('UPDATE spaces s SET s.is_active = NOT EXISTS(SELECT 1 FROM (SELECT sr.space_id FROM space_rooms sr JOIN rooms r ON r.id=sr.room_id WHERE r.is_active=0) x WHERE x.space_id=s.id)
             WHERE s.id IN (SELECT space_id FROM (SELECT space_id FROM space_rooms WHERE room_id=?) y)', [$sala]);
    cs_exec("INSERT INTO space_capacities(space_id,configuration_type_id,capacity)
             SELECT ?,id,? FROM configuration_types WHERE code='U' UNION ALL SELECT ?,id,? FROM configuration_types WHERE code='SCHOOL'
             ON DUPLICATE KEY UPDATE capacity=VALUES(capacity)", [$espacio, $u, $espacio, $escuela]);
    cs_audit('update', 'room', (string) $sala, ['name' => $nombre, 'is_active' => $activo], null, 'admin');
    cs_event('upsert', 'room', (string) $sala);
    return null;
}

function rpc_admin_update_room_capacities_and_costs(array $a): ?bool
{
    cs_require_admin();
    $sala = (int) cs_int($a['p_room_id'] ?? null);
    $room = cs_one('SELECT * FROM rooms WHERE id=?', [$sala]);
    $espacio = cs_val("SELECT sr.space_id FROM space_rooms sr JOIN spaces s ON s.id=sr.space_id WHERE sr.room_id=? AND s.space_type='single'", [$sala]);
    if ($room === null || $espacio === null) {
        cs_fail('Salón no encontrado.');
    }
    $capacidades = $a['p_capacities'] ?? null;
    if (!is_array($capacidades) || array_is_list($capacidades) && $capacidades !== []) {
        cs_fail('Las capacidades deben enviarse como un objeto.');
    }
    $consumo = cs_num($a['p_hourly_consumption_kwh'] ?? null);
    if ($consumo === null || $consumo < 0) {
        cs_fail('El consumo eléctrico por hora debe ser cero o mayor.');
    }
    $esperadas = (int) cs_val('SELECT COUNT(*) FROM space_capacities WHERE space_id=?', [$espacio]);
    if ($esperadas === 0 || count($capacidades) !== $esperadas) {
        cs_fail('Debes indicar todas las capacidades permitidas para el salón.');
    }
    foreach ($capacidades as $codigo => $valor) {
        if (!preg_match('/^[1-9][0-9]*$/', (string) $valor)) {
            cs_fail('Cada capacidad debe ser un número entero mayor que cero.');
        }
        $n = cs_exec('UPDATE space_capacities sc JOIN configuration_types ct ON ct.id=sc.configuration_type_id SET sc.capacity=? WHERE sc.space_id=? AND ct.code=?',
            [(int) $valor, $espacio, (string) $codigo]);
        if ($n === 0 && cs_val('SELECT 1 FROM space_capacities sc JOIN configuration_types ct ON ct.id=sc.configuration_type_id WHERE sc.space_id=? AND ct.code=?', [$espacio, (string) $codigo]) === null) {
            cs_fail("La configuración $codigo no está permitida para este salón.");
        }
    }
    $tarifas = [cs_num($a['p_cost_one_hour'] ?? null), cs_num($a['p_cost_four_to_eight_hours'] ?? null), cs_num($a['p_cost_extra_hour_after_eight'] ?? null)];
    if ((int) $room['allows_usage_cost'] === 1) {
        if (in_array(null, $tarifas, true)) {
            cs_fail('Debes completar las tres tarifas del salón.');
        }
        if (min($tarifas) < 0) {
            cs_fail('Las tarifas no pueden ser negativas.');
        }
        cs_exec('UPDATE rooms SET hourly_consumption_kwh=?,cost_one_hour=?,cost_four_to_eight_hours=?,cost_extra_hour_after_eight=? WHERE id=?', [$consumo, ...$tarifas, $sala]);
    } else {
        if ($tarifas !== [null, null, null]) {
            cs_fail('Las tarifas de uso solo aplican a los salones 1, 2 y 3.');
        }
        cs_exec('UPDATE rooms SET hourly_consumption_kwh=?,cost_one_hour=NULL,cost_four_to_eight_hours=NULL,cost_extra_hour_after_eight=NULL WHERE id=?', [$consumo, $sala]);
    }
    // La capacidad de los espacios combinados es la suma de sus salones fisicos.
    cs_exec("UPDATE space_capacities target JOIN (
               SELECT combined.id AS space_id, cc.configuration_type_id, SUM(single_cap.capacity) AS capacity
                 FROM spaces combined JOIN space_capacities cc ON cc.space_id=combined.id
                 JOIN space_rooms cr ON cr.space_id=combined.id
                 JOIN space_rooms sl ON sl.room_id=cr.room_id
                 JOIN spaces single_space ON single_space.id=sl.space_id AND single_space.space_type='single'
                 JOIN space_capacities single_cap ON single_cap.space_id=single_space.id AND single_cap.configuration_type_id=cc.configuration_type_id
                WHERE combined.space_type='combined' AND EXISTS(SELECT 1 FROM space_rooms ch WHERE ch.space_id=combined.id AND ch.room_id=?)
                GROUP BY combined.id, cc.configuration_type_id) totals
               ON totals.space_id=target.space_id AND totals.configuration_type_id=target.configuration_type_id
             SET target.capacity=totals.capacity", [$sala]);
    cs_audit('update_capacities_costs_and_consumption', 'room', (string) $sala, [
        'capacities' => $capacidades, 'hourly_consumption_kwh' => $consumo, 'cost_one_hour' => $tarifas[0],
        'cost_four_to_eight_hours' => $tarifas[1], 'cost_extra_hour_after_eight' => $tarifas[2],
    ], null, 'admin');
    cs_event('upsert', 'room', (string) $sala);
    return null;
}

function rpc_admin_update_paid_offering(array $a): ?bool
{
    cs_require_admin();
    $nombre = cs_text($a['p_name'] ?? null);
    $precios = [cs_num($a['p_price_one_hour'] ?? null), cs_num($a['p_price_four_to_eight_hours'] ?? null), cs_num($a['p_price_extra_hour_after_eight'] ?? null)];
    if ($nombre === null || in_array(null, $precios, true) || min($precios) < 0) {
        cs_fail('Nombre y precios inválidos.');
    }
    $capacidades = $a['p_capacities'] ?? null;
    if (!is_array($capacidades)) {
        cs_fail('Las capacidades deben enviarse como un objeto.');
    }
    foreach ($capacidades as $codigo => $valor) {
        if (!is_string($codigo) || !preg_match('/^[A-Z_]{1,40}$/', $codigo) || !is_numeric($valor) || (int) $valor < 0) {
            cs_fail('Capacidades inválidas.');
        }
        $capacidades[$codigo] = (int) $valor;
    }
    $id = (int) cs_int($a['p_offering_id'] ?? null);
    if (cs_val('SELECT 1 FROM paid_space_offerings WHERE id=? AND is_active=1', [$id]) === null) {
        cs_fail('Oferta comercial no encontrada.');
    }
    cs_exec('UPDATE paid_space_offerings SET name=?,description=?,capacities=?,price_one_hour=?,price_four_to_eight_hours=?,price_extra_hour_after_eight=? WHERE id=?',
        [$nombre, cs_text($a['p_description'] ?? null), json_encode((object) $capacidades), ...$precios, $id]);
    return null;
}

function rpc_purge_old_board_events(array $a): int
{
    cs_require_admin();
    return cs_exec('DELETE FROM board_events WHERE created_at < NOW() - INTERVAL 1 DAY');
}
