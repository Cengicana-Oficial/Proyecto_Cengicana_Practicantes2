# CengiSalas

Reserva de salones de Cengicaña. Forma parte del portal de Módulos: usa su inicio de sesión,
sus cuentas y el MySQL del sistema (base `cengi_salas`).

## Estructura

- `*.html` (raíz): páginas públicas y del módulo; se conservan las URLs ya compartidas.
  - `index.html`: aplicación (se entra desde el Menú del portal).
  - `tablero.html`: tablero para recepción o pantalla grande.
  - `solicitud-externa.html` y `solicitud-pago.html`: formularios para personas sin cuenta.
  - `seguimiento.html`: seguimiento de solicitudes externas por código.
- `modules/salas/js` y `css`: frontend. `datos.js` es el cliente de datos: ofrece al resto del
  JS la interfaz `rpc`/`from`/`channel` y habla con la API PHP.
- `api/`: API PHP (`index.php`) y sus reglas (`_lib/`): disponibilidad, capacidades, traslapes,
  aprobaciones, series, mantenimientos, incidencias, solicitudes comerciales y seguimiento.
- Esquema y catálogos: `deploy/mysql/init/72-cengisalas-schema.sql` (lo aplica
  `deploy/mysql/actualizar-bd.sh`). Acceso por usuario: `init/71-cengisalas-acceso.sql`.

## Acceso y roles

La identidad es la sesión del portal. El rol de CengiSalas (Usuario estándar, Gestor o
Administrador) se guarda en `usuarios_menu.cengisalas_module_access` y lo asigna un administrador
en *Roles y permisos* dentro del módulo. Los superadministradores del portal tienen acceso
completo. Las cuentas se crean en *Administración > Usuarios* del portal.

Los formularios públicos y el tablero no requieren sesión; tienen límite de envíos por IP y
correo. El seguimiento pide código y correo de contacto y limita las consultas por IP.

## Incluye

- Agenda diaria para Salón 1 a Salón 8.
- Vista mensual de calendario; al seleccionar una fecha se abre la solicitud con ese día bloqueado.
- Agenda diaria por salones y horas como vista predeterminada, con una vista de lista alternativa agrupada por salón.
- Desde la vista de lista, el administrador puede consultar, mover o cancelar reuniones aprobadas y pendientes.
- Tablero independiente con estado y agenda diaria de los ocho salones, que se actualiza solo cada pocos segundos cuando cambia una reunión o un mantenimiento.
- Módulo administrativo para programar y cancelar avisos de mantenimiento por día completo o por horario, con estados Programado, Cancelado y Finalizado calculados automáticamente.
- Módulo de incidencias por reunión aprobada: el administrador registra pantalla encendida, aire acondicionado sin personal y equipos faltantes; cada usuario consulta las incidencias de sus reuniones en tarjetas.
- Reportería administrativa mensual de reuniones aprobadas con cálculo de horas, kWh y consumo energético, exportable a PDF y XLSX.
- Bloqueo de nuevas reservas durante mantenimientos y señalización inmediata del salón en el tablero.
- Tres distribuciones disponibles según el salón: Tipo U, Tipo Escuela y Tipo Juntas.
- Salones 4, 5, 6, 7 y 8 limitados a Tipo Juntas; Salón 3 permite las tres; Salones 1 y 2 permiten Tipo U y Tipo Escuela.
- Datos de contacto del responsable del salón: nombre, correo electrónico y teléfono.
- Observaciones opcionales en solicitudes internas y externas, visibles en el detalle administrativo.
- Formulario público para solicitar salones sin registrarse; cada solicitud queda pendiente de aprobación administrativa.
- Seguimiento público estilo rastreo con el código de referencia y el correo de contacto de la solicitud, con avance y estado independiente para cada fecha recurrente.
- Clasificación por tipo: Reunión de Equipo de Trabajo, Comité o Visita.
- Solicitud opcional de café, gaseosa, galletas y agua pura restringida a Cengicaña, tanto para cuentas registradas como en el formulario público.
- Reuniones recurrentes semanales, quincenales, mensuales o con fechas específicas.
- Validación de disponibilidad en todas las fechas antes de crear o aprobar una serie.
- Revisión administrativa de series en una ventana con todas sus sesiones, salones, distribuciones y refacciones; aprobación completa o decisión fecha por fecha.
- Capacidad diferente según la configuración.
- Edición administrativa de capacidades y tarifas de uso para los salones 1, 2 y 3.
- Registro editable del consumo eléctrico estimado por hora, expresado en kWh, para cada salón.
- Separación entre Aprobación y Estado operativo de cada reunión; las reuniones finalizadas quedan solo para consulta.
- Enlace externo para solicitudes comerciales con cotización y bloqueo provisional de Salón principal o Salón de Formación.
- Reserva combinada de Salón 1 + Salón 2.
- Bloqueo y validación de conflictos en ambos salones cuando se combinan.
- Historial administrativo en lista, con pestañas por estado y filtro por fecha.
- Módulo administrativo independiente **Solicitudes pago**, con precio total cotizado y filtros por estado y fecha.
- Menús compactos de tres puntos para las acciones de solicitudes generales y comerciales.
- Catálogo ampliable de instituciones administrado desde el propio sistema.
- Separación visual de administradores y usuarios estándar.
- Registro de fecha y hora de aprobación, rechazo o cancelación, con identificación de quién canceló.
- El detalle de una solicitud rechazada conserva y muestra el motivo registrado.
- El administrador puede mover o cancelar reuniones aprobadas y volver a aprobar solicitudes rechazadas.
- El administrador puede cambiar el horario de reuniones pendientes, aprobadas o rechazadas, para una fecha específica o para toda la serie.
- Consulta y cancelación de reuniones propias.
- Diseño adaptable a dispositivos móviles.
