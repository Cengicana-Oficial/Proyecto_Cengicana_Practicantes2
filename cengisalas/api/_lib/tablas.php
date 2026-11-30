<?php
declare(strict_types=1);

/*
 * Lecturas que el navegador hacia con db.from(tabla).select(...). Cada tabla devuelve siempre
 * la forma que pide el JS de CengiSalas y aplica las mismas reglas que las politicas RLS de
 * Supabase (todas exigian sesion).
 */

function cs_table(string $tabla, array $filtros): array
{
    $c = cs_require_user();
    $amplio = cs_is_admin() || cs_can('ver_reportes');
    $activos = $amplio ? '' : ' WHERE is_active=1';
    switch ($tabla) {
        case 'rooms':
            return cs_rows(cs_all('SELECT id,code,name,location,is_active,hourly_consumption_kwh,allows_usage_cost,cost_one_hour,cost_four_to_eight_hours,cost_extra_hour_after_eight FROM rooms' . $activos . ' ORDER BY name'));
        case 'spaces':
            $espacios = cs_rows(cs_all('SELECT id,code,name,space_type,is_active FROM spaces' . $activos . ' ORDER BY name'));
            $salas = [];
            foreach (cs_all('SELECT space_id,room_id FROM space_rooms') as $r) {
                $salas[$r['space_id']][] = ['room_id' => (int) $r['room_id']];
            }
            $caps = [];
            foreach (cs_all('SELECT space_id,configuration_type_id,capacity FROM space_capacities') as $r) {
                $caps[$r['space_id']][] = ['configuration_type_id' => (int) $r['configuration_type_id'], 'capacity' => (int) $r['capacity']];
            }
            foreach ($espacios as &$e) {
                $e['space_rooms'] = $salas[$e['id']] ?? [];
                $e['space_capacities'] = $caps[$e['id']] ?? [];
            }
            return $espacios;
        case 'meeting_types':
            return cs_rows(cs_all('SELECT id,code,name,is_active FROM meeting_types' . $activos . ' ORDER BY id'));
        case 'configuration_types':
            return cs_rows(cs_all('SELECT id,code,name,is_active FROM configuration_types' . $activos . ' ORDER BY id'));
        case 'refreshments':
            return cs_rows(cs_all('SELECT id,code,name,is_active FROM refreshments' . (cs_is_admin() ? '' : ' WHERE is_active=1') . ' ORDER BY id'));
        case 'organizations':
            return cs_rows(cs_all('SELECT id,code,name,can_request_refreshments,is_active FROM organizations' . $activos . ' ORDER BY name'));
        case 'departments':
            return cs_rows(cs_all('SELECT id,organization_id,name,is_active FROM departments' . $activos . ' ORDER BY name'));
        case 'paid_space_offerings':
            $todas = cs_is_admin() || cs_can('ver_solicitudes_pago');
            return cs_rows(cs_all('SELECT id,code,name,description,allocation_mode,capacities,price_one_hour,price_four_to_eight_hours,price_extra_hour_after_eight,is_active FROM paid_space_offerings' . ($todas ? '' : ' WHERE is_active=1') . ' ORDER BY id'));
        case 'maintenance_events':
            return cs_rows(cs_all('SELECT * FROM maintenance_events ORDER BY starts_at'));
        case 'meeting_refreshments':
            return cs_meeting_refreshments($c);
        case 'vw_request_occurrences':
            return cs_request_occurrences($c);
        case 'profiles':
            return [cs_current_profile($c)];
    }
    cs_fail('Consulta no disponible.', 404);
}

/** Condicion de visibilidad de una solicitud (politicas meetings_read + occurrences_read). */
function cs_visibility_sql(array $c): array
{
    if (cs_is_admin()) {
        return ['1=1', []];
    }
    $pago = cs_can('ver_solicitudes_pago') ? 1 : 0;
    $reportes = cs_can('ver_reportes') ? 1 : 0;
    $sql = "(m.requested_by=? OR (m.request_source='paid' AND ?=1) OR (o.status='approved' AND ?=1))";
    return [$sql, [$c['uid'], $pago, $reportes]];
}

function cs_request_occurrences(array $c): array
{
    [$donde, $params] = cs_visibility_sql($c);
    $filas = cs_all(
        "SELECT o.id AS occurrence_id, m.id AS meeting_id, m.request_code, m.title, m.description, m.requested_by, m.requester_name, m.requester_email,
                org.name AS organization_name, d.name AS department_name, mt.name AS meeting_type_name, ct.name AS configuration_name,
                m.attendees, m.recurrence_type, m.recurrence_end_date, s.id AS space_id, s.name AS space_name, o.starts_at, o.ends_at, o.status,
                o.created_at AS requested_at,
                (SELECT h.changed_at FROM meeting_occurrence_status_history h WHERE h.occurrence_id=o.id AND h.to_status='approved' ORDER BY h.changed_at DESC LIMIT 1) AS approved_at,
                rj.changed_at AS rejected_at, rj.reason AS rejection_reason, rj.actor_name AS rejected_by_name,
                cn.changed_at AS cancelled_at, cn.reason AS cancellation_reason, cn.actor_role AS cancelled_by_role, cn.actor_name AS cancelled_by_name,
                mv.changed_at AS last_moved_at, old_space.name AS previous_space_name, mv.reason AS movement_reason,
                (SELECT a.created_at FROM audit_log a WHERE a.entity_type='meeting_occurrence' AND a.entity_id=o.id AND a.action='reschedule' ORDER BY a.created_at DESC LIMIT 1) AS last_rescheduled_at,
                m.contact_name, m.contact_email, m.contact_phone, m.request_source, m.observations,
                COALESCE(o.paid_offering_code, m.paid_offering_code) AS paid_offering_code, m.quoted_amount, m.payment_status,
                o.quoted_amount AS occurrence_quoted_amount
           FROM meeting_occurrences o
           JOIN meetings m ON m.id=o.meeting_id
           JOIN organizations org ON org.id=m.request_organization_id
           LEFT JOIN departments d ON d.id=m.request_department_id
           JOIN meeting_types mt ON mt.id=m.meeting_type_id
           JOIN configuration_types ct ON ct.id=o.configuration_type_id
           JOIN spaces s ON s.id=o.space_id
           LEFT JOIN meeting_occurrence_status_history rj ON rj.id=(SELECT h.id FROM meeting_occurrence_status_history h WHERE h.occurrence_id=o.id AND h.to_status='rejected' ORDER BY h.changed_at DESC LIMIT 1)
           LEFT JOIN meeting_occurrence_status_history cn ON cn.id=(SELECT h.id FROM meeting_occurrence_status_history h WHERE h.occurrence_id=o.id AND h.to_status='cancelled' ORDER BY h.changed_at DESC LIMIT 1)
           LEFT JOIN meeting_occurrence_space_history mv ON mv.id=(SELECT sh.id FROM meeting_occurrence_space_history sh WHERE sh.occurrence_id=o.id AND sh.old_space_id IS NOT NULL ORDER BY sh.changed_at DESC LIMIT 1)
           LEFT JOIN spaces old_space ON old_space.id=mv.old_space_id
          WHERE $donde
          ORDER BY o.starts_at",
        $params
    );
    foreach ($filas as &$f) {
        foreach (['approved_at', 'rejected_at', 'cancelled_at', 'last_moved_at', 'last_rescheduled_at'] as $k) {
            if ($f[$k] !== null) {
                $f[$k] = substr((string) $f[$k], 0, 19);
            }
        }
    }
    return cs_rows($filas);
}

function cs_meeting_refreshments(array $c): array
{
    $admin = cs_is_admin() ? 1 : 0;
    $pago = cs_can('ver_solicitudes_pago') ? 1 : 0;
    $filas = cs_all(
        "SELECT mr.meeting_id, r.name FROM meeting_refreshments mr JOIN meetings m ON m.id=mr.meeting_id JOIN refreshments r ON r.id=mr.refreshment_id
          WHERE ?=1 OR m.requested_by=? OR (m.request_source='paid' AND ?=1)",
        [$admin, $c['uid'], $pago]
    );
    return array_map(fn($f) => ['meeting_id' => $f['meeting_id'], 'refreshments' => ['name' => $f['name']]], $filas);
}

/** Perfil del usuario actual con la forma de profiles + organizations + departments. */
function cs_current_profile(array $c): array
{
    $org = $c['organization_id'] !== null ? cs_one('SELECT name,code,can_request_refreshments FROM organizations WHERE id=?', [$c['organization_id']]) : null;
    $dep = $c['department_id'] !== null ? cs_one('SELECT name FROM departments WHERE id=?', [$c['department_id']]) : null;
    return [
        'id' => $c['uid'],
        'portal_user_id' => $c['portal_id'],
        'full_name' => $c['name'],
        'role' => $c['role'],
        'is_superadmin' => $c['super'],
        'is_active' => true,
        'account_status' => 'active',
        'status_reason' => null,
        'organizations' => $org === null ? null : ['name' => $org['name'], 'code' => $org['code'], 'can_request_refreshments' => (bool) $org['can_request_refreshments']],
        'department' => $dep,
    ];
}
