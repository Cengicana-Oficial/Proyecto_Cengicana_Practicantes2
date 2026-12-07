<?php
declare(strict_types=1);

/* Reglas de reserva (antes private.* en Postgres). Fechas ya convertidas con cs_ts_in(). */

function cs_space_is_available(int $spaceId, string $inicio, string $fin, ?string $excluirOcurrencia = null): bool
{
    if ($fin <= $inicio) {
        return false;
    }
    $ok = cs_val(
        "SELECT (s.is_active=1
            AND EXISTS(SELECT 1 FROM space_rooms sr WHERE sr.space_id=s.id)
            AND NOT EXISTS(SELECT 1 FROM space_rooms sr JOIN rooms r ON r.id=sr.room_id WHERE sr.space_id=s.id AND r.is_active=0)
            AND NOT EXISTS(
              SELECT 1 FROM space_rooms sr JOIN room_blocks rb ON rb.room_id=sr.room_id AND rb.active=1
              WHERE sr.space_id=s.id AND rb.starts_at < ? AND rb.ends_at > ?
                AND (? IS NULL OR rb.occurrence_id IS NULL OR rb.occurrence_id <> ?)))
         FROM spaces s WHERE s.id=?",
        [$fin, $inicio, $excluirOcurrencia, $excluirOcurrencia, $spaceId]
    );
    return (int) $ok === 1;
}

function cs_validate_space_capacity(int $spaceId, int $configuracionId, int $asistentes): void
{
    $valido = cs_val(
        'SELECT 1 FROM spaces s WHERE s.id=? AND s.is_active=1
           AND EXISTS(SELECT 1 FROM space_rooms sr WHERE sr.space_id=s.id)
           AND NOT EXISTS(SELECT 1 FROM space_rooms sr JOIN rooms r ON r.id=sr.room_id WHERE sr.space_id=s.id AND r.is_active=0)',
        [$spaceId]
    );
    if ($valido === null) {
        cs_fail('El espacio no existe, está inactivo o contiene un salón físico inactivo.');
    }
    $codigos = cs_one('SELECT s.code AS space_code, c.code AS conf_code FROM spaces s JOIN configuration_types c ON c.id=? AND c.is_active=1 WHERE s.id=?', [$configuracionId, $spaceId]);
    if ($codigos === null) {
        cs_fail('El espacio o la configuración seleccionada no existe o está inactiva.');
    }
    [$espacio, $conf] = [$codigos['space_code'], $codigos['conf_code']];
    if (in_array($espacio, ['SPACE_1', 'SPACE_2', 'SPACE_1_2'], true) && !in_array($conf, ['U', 'SCHOOL'], true)) {
        cs_fail('Los salones 1 y 2 únicamente admiten las configuraciones Tipo U y Tipo Escuela.');
    }
    if ($espacio === 'SPACE_3' && !in_array($conf, ['U', 'SCHOOL', 'BOARDROOM'], true)) {
        cs_fail('El Salón 3 únicamente admite Tipo U, Tipo Escuela o Tipo Juntas.');
    }
    if (in_array($espacio, ['SPACE_4', 'SPACE_5', 'SPACE_6', 'SPACE_7', 'SPACE_8'], true) && $conf !== 'BOARDROOM') {
        cs_fail('Los salones 4, 5, 6, 7 y 8 únicamente admiten la configuración Tipo Juntas.');
    }
    $capacidad = cs_val('SELECT sc.capacity FROM space_capacities sc JOIN spaces s ON s.id=sc.space_id WHERE sc.space_id=? AND sc.configuration_type_id=? AND s.is_active=1', [$spaceId, $configuracionId]);
    if ($capacidad === null) {
        cs_fail('El espacio no admite la configuración seleccionada.');
    }
    if ($asistentes > (int) $capacidad) {
        cs_fail(sprintf('La cantidad de asistentes (%d) supera la capacidad del espacio (%d).', $asistentes, (int) $capacidad));
    }
}

function cs_generate_request_code(): string
{
    $anio = (int) date('Y');
    do {
        cs_exec('INSERT INTO request_code_sequences(request_year,last_number) VALUES (?,1) ON DUPLICATE KEY UPDATE last_number=last_number+1', [$anio]);
        $n = (int) cs_val('SELECT last_number FROM request_code_sequences WHERE request_year=?', [$anio]);
        $codigo = $anio . '-' . ($n < 1000 ? str_pad((string) $n, 3, '0', STR_PAD_LEFT) : (string) $n);
    } while (cs_val('SELECT 1 FROM meetings WHERE UPPER(request_code)=?', [strtoupper($codigo)]) !== null);
    return $codigo;
}

/**
 * Inserta bloques de ocupacion para todos los salones fisicos del espacio, verificando que no
 * se traslapen con otro bloque activo (equivale a room_blocks_no_overlap). Ignora los bloques
 * de la misma ocurrencia indicada en $ignorarOcurrencia.
 */
function cs_block_space(int $spaceId, string $tipo, string $inicio, string $fin, ?string $ocurrenciaId, ?string $mantenimientoId, string $mensajeTraslape, ?string $ignorarOcurrencia = null): void
{
    foreach (cs_all('SELECT room_id FROM space_rooms WHERE space_id=?', [$spaceId]) as $sala) {
        cs_assert_room_free((int) $sala['room_id'], $inicio, $fin, $ignorarOcurrencia, $mensajeTraslape);
        cs_exec('INSERT INTO room_blocks(room_id,occurrence_id,maintenance_id,block_type,starts_at,ends_at) VALUES (?,?,?,?,?,?)',
            [(int) $sala['room_id'], $ocurrenciaId, $mantenimientoId, $tipo, $inicio, $fin]);
    }
}

function cs_assert_room_free(int $roomId, string $inicio, string $fin, ?string $ignorarOcurrencia, string $mensaje): void
{
    $choque = cs_val(
        'SELECT 1 FROM room_blocks WHERE room_id=? AND active=1 AND starts_at < ? AND ends_at > ?
           AND (? IS NULL OR occurrence_id IS NULL OR occurrence_id <> ?) LIMIT 1',
        [$roomId, $fin, $inicio, $ignorarOcurrencia, $ignorarOcurrencia]
    );
    if ($choque !== null) {
        cs_fail($mensaje);
    }
}

/** Lee y valida la lista de fechas enviada por el navegador. */
function cs_parse_occurrences(mixed $lista, int $max = 100): array
{
    if (!is_array($lista) || !array_is_list($lista)) {
        cs_fail('Las fechas deben enviarse como un arreglo JSON.');
    }
    if (count($lista) > $max) {
        cs_fail("La solicitud debe incluir entre 1 y $max fechas.");
    }
    $salida = [];
    foreach ($lista as $item) {
        if (!is_array($item)) {
            cs_fail('Las fechas son inválidas.');
        }
        $salida[] = [
            'space_id' => cs_int($item['space_id'] ?? null),
            'configuration_type_id' => cs_int($item['configuration_type_id'] ?? null),
            'offering_code' => isset($item['offering_code']) && is_string($item['offering_code']) ? strtoupper(trim($item['offering_code'])) : null,
            'starts_at' => isset($item['starts_at']) ? cs_ts_in($item['starts_at'], 'fecha de inicio') : null,
            'ends_at' => isset($item['ends_at']) ? cs_ts_in($item['ends_at'], 'fecha de finalización') : null,
        ];
    }
    return $salida;
}

const CS_RECURRENCIAS = ['none', 'weekly', 'biweekly', 'monthly', 'custom'];

/** private.create_request_core: solicitudes registradas y publicas. Devuelve [meeting_id, request_code]. */
function cs_create_request_core(array $p): array
{
    $source = $p['source'];
    if (!in_array($source, ['registered', 'public'], true)) {
        cs_fail('Origen de solicitud inválido.');
    }
    if (cs_val('SELECT 1 FROM organizations WHERE id=? AND is_active=1', [$p['organization_id']]) === null) {
        cs_fail('Organización inválida o inactiva.');
    }
    $contacto = cs_text($p['contact_name']) ?? '';
    if (mb_strlen($contacto) < 3) {
        cs_fail('Debe indicar el nombre del responsable del salón.');
    }
    $correo = cs_text($p['contact_email']) ?? '';
    if (!preg_match('/^[^\s@]+@[^\s@]+\.[^\s@]+$/u', $correo) || strlen($correo) > 190) {
        cs_fail('Debe indicar un correo electrónico válido.');
    }
    $telefono = cs_text($p['contact_phone']) ?? '';
    $digitos = strlen(preg_replace('/\D/', '', $telefono));
    if ($digitos < 7 || $digitos > 15 || strlen($telefono) > 40) {
        cs_fail('Debe indicar un teléfono válido de 7 a 15 dígitos.');
    }
    $titulo = cs_text($p['title']) ?? '';
    if (mb_strlen($titulo) < 3 || mb_strlen($titulo) > 180) {
        cs_fail('El título debe contener entre 3 y 180 caracteres.');
    }
    $asistentes = $p['attendees'];
    if ($asistentes === null || $asistentes <= 0) {
        cs_fail('La cantidad de asistentes debe ser mayor que cero.');
    }
    if (cs_val('SELECT 1 FROM meeting_types WHERE id=? AND is_active=1', [$p['meeting_type_id']]) === null) {
        cs_fail('Tipo de reunión inválido o inactivo.');
    }
    if (cs_val('SELECT 1 FROM configuration_types WHERE id=? AND is_active=1', [$p['configuration_type_id']]) === null) {
        cs_fail('Configuración inválida o inactiva.');
    }
    $recurrencia = $p['recurrence_type'];
    if (!in_array($recurrencia, CS_RECURRENCIAS, true)) {
        cs_fail('Tipo de recurrencia inválido.');
    }
    $fechas = $p['occurrences'];
    $n = count($fechas);
    if ($n < 1 || $n > 100) {
        cs_fail('La solicitud debe incluir entre 1 y 100 fechas.');
    }
    if ($recurrencia === 'none' && $n !== 1) {
        cs_fail('Una reunión no recurrente debe contener exactamente una fecha.');
    }
    if ($recurrencia !== 'none' && $n < 2) {
        cs_fail('Una reunión recurrente debe contener al menos dos fechas.');
    }
    for ($i = 0; $i < $n; $i++) {
        for ($j = $i + 1; $j < $n; $j++) {
            if ($fechas[$i]['starts_at'] !== null && $fechas[$j]['starts_at'] !== null
                && $fechas[$i]['ends_at'] > $fechas[$j]['starts_at'] && $fechas[$j]['ends_at'] > $fechas[$i]['starts_at']) {
                cs_fail('Dos fechas de la misma solicitud se traslapan entre sí.');
            }
        }
    }
    $refacciones = array_values(array_unique(array_map('intval', $p['refreshment_ids'])));
    foreach ($refacciones as $rid) {
        if (cs_val('SELECT 1 FROM refreshments WHERE id=? AND is_active=1', [$rid]) === null) {
            cs_fail('Una o más opciones de refacción son inválidas.');
        }
    }
    $finRecurrencia = $p['recurrence_end_date'];
    foreach ($fechas as &$f) {
        $f['configuration_type_id'] ??= $p['configuration_type_id'];
        if ($f['space_id'] === null || $f['configuration_type_id'] === null || $f['starts_at'] === null || $f['ends_at'] === null || $f['ends_at'] <= $f['starts_at']) {
            cs_fail('Cada fecha debe incluir espacio, distribución, inicio y finalización válidos.');
        }
        if (cs_val('SELECT 1 FROM configuration_types WHERE id=? AND is_active=1', [$f['configuration_type_id']]) === null) {
            cs_fail('Una distribución seleccionada es inválida o está inactiva.');
        }
        if ($finRecurrencia !== null && substr($f['starts_at'], 0, 10) > $finRecurrencia) {
            cs_fail('Una fecha excede la fecha final de recurrencia.');
        }
        cs_validate_space_capacity($f['space_id'], $f['configuration_type_id'], $asistentes);
        if (!cs_space_is_available($f['space_id'], $f['starts_at'], $f['ends_at'])) {
            cs_fail('Uno de los salones seleccionados ya está ocupado en su horario.');
        }
    }
    unset($f);

    $meetingId = cs_uuid();
    $codigo = cs_generate_request_code();
    cs_exec('INSERT INTO meetings(id,request_code,requested_by,requester_name,requester_email,request_organization_id,request_department_id,meeting_type_id,configuration_type_id,title,description,observations,attendees,recurrence_type,recurrence_end_date,contact_name,contact_email,contact_phone,request_source)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)', [
        $meetingId, $codigo, $p['requested_by'], trim((string) $p['requester_name']), $p['requester_email'] !== null ? strtolower(trim($p['requester_email'])) : null,
        $p['organization_id'], $p['department_id'], $p['meeting_type_id'], $p['configuration_type_id'], $titulo, cs_text($p['description']),
        $p['observations'], $asistentes, $recurrencia, $finRecurrencia, $contacto, strtolower($correo), $telefono, $source,
    ]);
    foreach ($refacciones as $rid) {
        cs_exec('INSERT INTO meeting_refreshments(meeting_id,refreshment_id) VALUES (?,?)', [$meetingId, $rid]);
    }
    usort($fechas, fn($a, $b) => strcmp($a['starts_at'], $b['starts_at']));
    foreach ($fechas as $f) {
        $occ = cs_uuid();
        cs_exec('INSERT INTO meeting_occurrences(id,meeting_id,space_id,configuration_type_id,starts_at,ends_at) VALUES (?,?,?,?,?,?)',
            [$occ, $meetingId, $f['space_id'], $f['configuration_type_id'], $f['starts_at'], $f['ends_at']]);
        cs_exec('INSERT INTO meeting_occurrence_status_history(occurrence_id,from_status,to_status,reason,changed_by,actor_name,actor_role) VALUES (?,NULL,\'pending\',?,?,?,?)',
            [$occ, $source === 'public' ? 'Solicitud pública creada' : 'Solicitud creada', $p['requested_by'], $contacto, $p['actor_role']]);
        cs_exec('INSERT INTO meeting_occurrence_space_history(occurrence_id,old_space_id,new_space_id,changed_by,actor_name,actor_role,reason) VALUES (?,NULL,?,?,?,?,\'Espacio solicitado\')',
            [$occ, $f['space_id'], $p['requested_by'], $contacto, $p['actor_role']]);
    }
    cs_audit($source === 'public' ? 'create_public_request' : 'create_request', 'meeting', $meetingId,
        ['request_code' => $codigo, 'occurrences' => $n, 'source' => $source], null, $p['actor_role'], $source === 'public');
    cs_event('request', 'meeting', $meetingId);
    return [$meetingId, $codigo];
}

/** Espacio fisico que corresponde a una oferta comercial en un horario (o null). */
function cs_paid_space_for(string $modo, string $inicio, string $fin, ?string $configCode = null, ?int $asistentes = null): ?int
{
    if ($modo === 'combined') {
        $id = cs_val("SELECT id FROM spaces WHERE code='SPACE_1_2' AND is_active=1");
        return $id === null ? null : (int) $id;
    }
    if ($modo === 'single') {
        $id = cs_val("SELECT id FROM spaces WHERE code='SPACE_3' AND is_active=1");
        return $id === null ? null : (int) $id;
    }
    foreach (cs_all("SELECT s.id FROM spaces s WHERE s.code IN ('SPACE_1','SPACE_2') AND s.is_active=1 ORDER BY s.code='SPACE_1' DESC") as $s) {
        if (!cs_space_is_available((int) $s['id'], $inicio, $fin)) {
            continue;
        }
        if ($configCode !== null && cs_val('SELECT 1 FROM space_capacities sc JOIN configuration_types c ON c.id=sc.configuration_type_id WHERE sc.space_id=? AND c.code=? AND sc.capacity>=?', [(int) $s['id'], $configCode, (int) $asistentes]) === null) {
            continue;
        }
        return (int) $s['id'];
    }
    return null;
}

function cs_paid_quote(array $oferta, string $inicio, string $fin): float
{
    $horas = (strtotime($fin) - strtotime($inicio)) / 3600;
    if ($horas <= 3) {
        return (float) $oferta['price_one_hour'] * $horas;
    }
    if ($horas <= 8) {
        return (float) $oferta['price_four_to_eight_hours'];
    }
    return (float) $oferta['price_four_to_eight_hours'] + ($horas - 8) * (float) $oferta['price_extra_hour_after_eight'];
}
