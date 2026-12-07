# Visitas

Módulo independiente de solicitudes de visitas. Entrada desde /login/Menu.php o /visitas/; formulario público en /visitas/public/solicitud_visita.php.

Comparte usuarios e inicio de sesión con el portal. Usa la base MySQL `cengi_visitas` (`deploy/mysql/init/17-visitas-schema.sql` y `73-visitas-gestion.sql`), guarda los adjuntos en `visitas/uploads` (en producción, `uploads/visitas`) y puede reservar salones directamente en CengiSalas.

## Roles

El panel /login/visitas_roles.php asigna a cuentas existentes del portal uno de cuatro roles (las cuentas se crean en Administración > Usuarios):

- Asistente Dirección: acceso completo.
- Director General: acceso completo.
- Coordinador de Visitas: acceso completo.
- Gestor de Pagos: únicamente Reportes y Pagos, incluida la exportación CSV.

Los tres primeros roles y los superadministradores administran los accesos. Las asignaciones usan cengisalas_module_access con module_code=visitas y conservan el acceso a otros módulos.

El Gestor de Pagos tiene una lista explícita de rutas permitidas en el servidor; los reportes no incluyen datos internos de las otras secciones.

La autorización se revalida contra el portal en cada petición privada. La cookie CENGISALAS_VISIT separa la sesión del módulo de la del portal. Los administradores no pueden cambiar su propio acceso ni el de superadministradores.

## Instalación y actualización

1. Construir la imagen con docker compose -f docker-compose.prod.yml build app.
2. Aplicar el esquema con deploy/mysql/actualizar-bd.sh (incluye init/73-visitas-gestion.sql).
3. Iniciar con docker compose -f docker-compose.prod.yml up -d app.
4. Ejecutar docker compose -f docker-compose.prod.yml run --rm --no-deps -T app php deploy/migrate_visitas.php y después --apply. La migración es repetible y unifica Visitas CengiSalas y Solicitud de visitas conservando asignaciones; los roles explícitos tienen prioridad. Los códigos anteriores (admin, user, payments) se leen como Coordinador de Visitas, Asistente Dirección y Gestor de Pagos.
5. php deploy/check_visitas.php dentro del contenedor revisa la sintaxis del módulo.

La configuración se monta desde deploy/env/visitas.env en visitas/.env (la misma que Pruebas/.env). VISITS_PUBLIC_URL puede indicar el origen o la carpeta /visitas. Las dependencias de Composer van en la imagen. Los adjuntos persisten en uploads/visitas.

Apache redirige las rutas anteriores /cengisalas/modules/visitas/ y /Pruebas/public/ al único módulo nuevo, preservando parámetros y método HTTP. La carpeta Pruebas sigue disponible para el módulo de servicio técnico.

## Diseño

Las pantallas comparten la navegación y cabecera de `config/presentation.php`, el tema `assets/module-theme.css` y la navegación móvil de `assets/module-shell.js`. La paleta, los tamaños y las tipografías Inter/Space Grotesk siguen los módulos de Cursos y Solicitudes internas. El tema se carga al final para adaptar también las tablas, los formularios y los diálogos heredados.
