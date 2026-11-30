# Despliegue con Docker

Ejecutar los comandos desde la raiz del proyecto, con Docker Desktop iniciado
en modo de contenedores Linux.

## Configuracion de esta maquina

En esta maquina el portal integrado funciona en el puerto 8085. Las
migraciones de bases existentes no se ejecutan automaticamente al recrear
los contenedores.

- Aplicacion: http://localhost:8085
- SIGEC: http://localhost:8085/sigec/login (tambien accesible desde el menu).
- MySQL: `127.0.0.1:33063`; dentro de Docker se usa `mysql:3306`.
- Los archivos `deploy/env/*.env` contienen la configuracion local y estan
  excluidos de Git y de las imagenes. Conservarlos junto con los respaldos.
- SMTP requiere completar las variables `MAIL_*` de los modulos que envian
  correo. Los valores de ejemplo no permiten enviar mensajes.

## Iniciar o actualizar

En desarrollo se agrega `docker-compose.dev.yml`, que monta el codigo del repo sin
reconstruir la imagen (no usarlo en el servidor; produccion sigue `deploy/PRODUCCION.md`):

```powershell
docker compose -f docker-compose.prod.yml -f docker-compose.dev.yml up -d --build --wait --wait-timeout 180
docker compose -f docker-compose.prod.yml exec -T -u www-data sigec php artisan migrate --force
```

En una instalacion nueva, crear los permisos y catalogos basicos de SIGEC:

```powershell
docker compose -f docker-compose.prod.yml exec -T -u www-data sigec php artisan db:seed --class=RolePermissionSeeder --force
docker compose -f docker-compose.prod.yml exec -T -u www-data sigec php artisan db:seed --class=IngenioSeeder --force
docker compose -f docker-compose.prod.yml exec -T -u www-data sigec php artisan db:seed --class=AnaliticoPorTipoSeeder --force
```

El esquema de los otros modulos se crea con `deploy/mysql/init` unicamente
cuando el volumen de MySQL esta vacio. Los cambios posteriores en esos SQL
requieren aplicar sus migraciones correspondientes a la base existente.

CengiSalas (base `cengi_salas`) y Visitas (base `cengi_visitas`) usan este mismo MySQL.
En una base existente, sus tablas las aplica `deploy/mysql/actualizar-bd.sh`
(`init/71`, `72` y `73`).

Un administrador de CengiSalas entra a Administracion > Roles y permisos,
elige un usuario registrado en el portal de Modulos y asigna uno de tres
perfiles fijos: Usuario estandar, Gestor (Principal, Solicitudes pago y
Reporteria) o Administrador (panel completo). Los superadministradores del
portal mantienen acceso completo y no se editan desde esa pantalla. Las cuentas
nuevas se crean en Administracion > Usuarios del portal.

## Estado, registros y parada

```powershell
docker compose -f docker-compose.prod.yml ps
docker compose -f docker-compose.prod.yml logs --tail=100
docker compose -f docker-compose.prod.yml stop
docker compose -f docker-compose.prod.yml start
```

MySQL y los archivos publicos de SIGEC se conservan en volumenes Docker;
los adjuntos de los demas modulos se guardan en `uploads/` del proyecto.
`docker compose down` conserva los volumenes; agregar `-v` borra la base
de datos y el almacenamiento de SIGEC.

## Otra maquina o dominio publico

Copiar cada `deploy/env/*.env.example` a su correspondiente archivo `.env`,
configurar la misma clave de MySQL en todos los modulos y generar secretos
propios para MySQL, SSO, cron y `APP_KEY` de Laravel. Los dos valores de
`SIGEC_SSO_SECRET` deben coincidir.

Para un dominio HTTPS, ajustar `SIGEC_URL` en `login.env` y `APP_URL` en
`sigec.env` a `https://DOMINIO/sigec`, establecer
`SESSION_SECURE_COOKIE=true` y configurar un proxy HTTPS hacia
`127.0.0.1:8085`. Los puertos del compose estan limitados al equipo local.
Despues de modificar los archivos de configuracion, ejecutar:

```powershell
docker compose -f docker-compose.prod.yml up -d
docker compose -f docker-compose.prod.yml exec -T -u www-data sigec php artisan config:clear
```

## Visitas independiente

Visitas vive en `visitas/` y comparte las cuentas del portal. Aplicar `php deploy/migrate_visitas.php --apply` después de `deploy/mysql/actualizar-bd.sh` para consolidar los registros anteriores. El panel de roles está en `/login/visitas_roles.php`. Ver [instalación, roles y pruebas](../visitas/README.md).
