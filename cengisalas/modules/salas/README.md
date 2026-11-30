# Modulo de Salones

Contiene los recursos del frontend de CengiSalas:

- `js/`: agenda, solicitudes, administración, tablero y seguimiento. `datos.js` es el
  cliente de datos que usan los demás scripts.
- `css/`: estilos de las páginas públicas y autenticadas.

Los archivos HTML permanecen en la raíz porque son las rutas públicas ya
compartidas. La API está en `cengisalas/api/` y el esquema en
`deploy/mysql/init/72-cengisalas-schema.sql`.
