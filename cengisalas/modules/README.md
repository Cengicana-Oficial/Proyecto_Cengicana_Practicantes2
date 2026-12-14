# Modulos de Cengicaña

La autenticacion, los perfiles y los permisos se centralizan en el portal de Modulos
(`usuarios_menu`). Cada modulo conserva su propia logica y su propia base MySQL.

## Estructura

- `salas`: JavaScript y CSS de agenda, solicitudes, administración y tablero. Sus HTML
  públicos permanecen en la raíz de `cengisalas/` para conservar las URLs.

Las rutas publicas de la raiz son deliberadas: funcionan como la capa `public/`
del repositorio y evitan romper enlaces ya compartidos.
