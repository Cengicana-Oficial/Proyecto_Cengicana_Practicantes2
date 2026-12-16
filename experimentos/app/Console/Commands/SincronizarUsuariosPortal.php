<?php

namespace App\Console\Commands;

use App\Services\RolesPortal;
use Illuminate\Console\Command;

/**
 * Trae a SIGEC (base local) a los usuarios que en el portal tienen el modulo Experimentos con un
 * rol, y les pone ese rol. Antes lo hacia la pantalla Formularios en cada GET; ahora corre
 * programado (Kernel) y la pantalla solo lo dispara como respaldo, a lo mas cada 10 minutos.
 */
class SincronizarUsuariosPortal extends Command
{
    protected $signature = 'experimentos:sincronizar-usuarios';

    protected $description = 'Crea o actualiza en SIGEC los usuarios del portal que tienen el modulo Experimentos';

    public function handle(RolesPortal $portal)
    {
        $cambios = $portal->sincronizarUsuariosLocales();
        $this->info("Usuarios creados o actualizados: {$cambios}");

        return 0;
    }
}
