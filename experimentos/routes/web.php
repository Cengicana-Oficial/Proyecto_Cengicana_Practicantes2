<?php

use App\Http\Controllers\Admin\CatalogosController;
use App\Http\Controllers\Admin\UsuariosController;
use App\Http\Controllers\Analisis\AnalisisController;
use App\Http\Controllers\Auth\SsoController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\Investigacion\ClimaBaseController;
use App\Http\Controllers\Investigacion\ClimaController;
use App\Http\Controllers\Investigacion\EnsayosController;
use App\Http\Controllers\Investigacion\EvaluacionesController;
use App\Http\Controllers\Investigacion\FotosParcelaController;
use App\Http\Controllers\Investigacion\ProgramasController;
use App\Http\Controllers\Investigacion\ProyectosController;
use App\Http\Controllers\Investigacion\PruebaDatosController;
use App\Http\Controllers\Investigacion\VariablesController;
use App\Http\Controllers\NotificacionesController;
use App\Http\Controllers\Soporte\ArchivosController;
use App\Http\Controllers\Soporte\BitacoraController;
use App\Http\Controllers\Soporte\FormulariosController;
use App\Http\Controllers\Soporte\ImagenesGeoController;
use App\Http\Controllers\Soporte\LaboratorioController;
use App\Http\Controllers\Soporte\MuestrasConsultaController;
use App\Http\Controllers\Soporte\MuestrasController;
use App\Http\Controllers\Soporte\MuestrasGenController;
use App\Http\Controllers\Soporte\ReportesController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| contains the "web" middleware group. Now create something great!
|
*/

Route::redirect('/', '/login');

Auth::routes();

// Puente de SSO desde login/Menu.php del compendio (ver config/sso.php y
// App\Http\Controllers\Auth\SsoController). Fuera del grupo 'auth': esta
// ruta es la que crea la sesion.
Route::get('/sso/entrar', [SsoController::class, 'entrar'])
    ->middleware('throttle:10,1')
    ->name('sso.entrar');

Route::middleware(['auth'])->group(function () {
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
    Route::get('/notificaciones', [NotificacionesController::class, 'index'])->name('notificaciones.index');
    Route::post('/notificaciones/vistas', [NotificacionesController::class, 'vistas'])->name('notificaciones.vistas');

    Route::group(['as' => 'investigacion.', 'prefix' => 'investigacion'], function () {
        Route::get('programas', [ProgramasController::class, 'index'])->name('programas.index')->middleware('can:menu.proyectos');
        Route::post('programas', [ProgramasController::class, 'store'])->name('programas.store');
        Route::put('programas/{programa}', [ProgramasController::class, 'update'])->name('programas.update');
        Route::delete('programas/{programa}', [ProgramasController::class, 'destroy'])->name('programas.destroy');

        Route::get('proyectos', [ProyectosController::class, 'index'])->name('proyectos.index')->middleware('can:menu.proyectos');
        Route::get('proyectos/codigo', [ProyectosController::class, 'codigo'])->name('proyectos.codigo');
        Route::post('proyectos', [ProyectosController::class, 'store'])->name('proyectos.store');
        Route::put('proyectos/{proyecto}', [ProyectosController::class, 'update'])->name('proyectos.update');
        Route::delete('proyectos/{proyecto}', [ProyectosController::class, 'destroy'])->name('proyectos.destroy');
        Route::post('proyectos/{proyecto}/equipo', [ProyectosController::class, 'guardarIntegrante'])->name('proyectos.equipo.store');
        Route::delete('proyectos/{proyecto}/equipo/{asignacion}', [ProyectosController::class, 'quitarIntegrante'])->name('proyectos.equipo.destroy');

        Route::get('ensayos', [EnsayosController::class, 'index'])->name('ensayos.index')->middleware('can:menu.ensayos');
        Route::get('ensayos/codigo', [EnsayosController::class, 'codigo'])->name('ensayos.codigo');
        Route::post('ensayos', [EnsayosController::class, 'store'])->name('ensayos.store');
        Route::put('ensayos/{ensayo}', [EnsayosController::class, 'update'])->name('ensayos.update');
        Route::delete('ensayos/{ensayo}', [EnsayosController::class, 'destroy'])->name('ensayos.destroy');
        Route::get('ensayos/{ensayo}', [EnsayosController::class, 'show'])->name('ensayos.show');
        Route::post('ensayos/{ensayo}/ciclos/siguiente', [EnsayosController::class, 'siguienteCiclo'])->name('ensayos.ciclos.siguiente');
        Route::delete('ensayos/{ensayo}/ciclos/ultimo', [EnsayosController::class, 'deshacerCiclo'])->name('ensayos.ciclos.deshacer');
        Route::put('ensayos/ciclos/{ciclo}', [EnsayosController::class, 'actualizarCiclo'])->name('ensayos.ciclos.update');
        Route::post('ensayos/{ensayo}/plan', [EnsayosController::class, 'storeActividad'])->name('ensayos.plan.store');
        Route::get('ensayos/{ensayo}/plan/excel', [EnsayosController::class, 'planExcel'])->name('ensayos.plan.excel');
        // Datos de las pruebas tecnicas (tabla libre + grafica de calibracion).
        Route::put('ensayos/{ensayo}/datos', [PruebaDatosController::class, 'guardar'])->name('ensayos.datos.guardar');
        Route::post('ensayos/{ensayo}/datos/importar', [PruebaDatosController::class, 'importar'])->name('ensayos.datos.importar');
        Route::get('ensayos/{ensayo}/datos/excel', [PruebaDatosController::class, 'excel'])->name('ensayos.datos.excel');
        Route::post('ensayos/{ensayo}/plan/importar', [EnsayosController::class, 'importarPlan'])->name('ensayos.plan.importar');
        Route::put('plan/{actividad}', [EnsayosController::class, 'updateActividad'])->name('plan.update');
        Route::post('plan/{actividad}/realizada', [EnsayosController::class, 'realizarActividad'])->name('plan.realizar');
        Route::delete('plan/{actividad}', [EnsayosController::class, 'destroyActividad'])->name('plan.destroy');
        Route::post('ensayos/{ensayo}/tratamientos', [EnsayosController::class, 'storeTratamiento'])->name('ensayos.tratamientos.store');
        Route::put('tratamientos/{tratamiento}', [EnsayosController::class, 'updateTratamiento'])->name('tratamientos.update');
        Route::delete('tratamientos/{tratamiento}', [EnsayosController::class, 'destroyTratamiento'])->name('tratamientos.destroy');
        Route::post('ensayos/{ensayo}/parcelas/generar', [EnsayosController::class, 'generarParcelas'])->name('ensayos.parcelas.generar');
        Route::post('ensayos/{ensayo}/parcelas/aleatorizar', [EnsayosController::class, 'aleatorizarParcelas'])->name('ensayos.parcelas.aleatorizar');
        Route::post('ensayos/{ensayo}/parcelas/intercambiar', [EnsayosController::class, 'intercambiarParcelas'])->name('ensayos.parcelas.intercambiar');
        Route::put('parcelas/{parcela}', [EnsayosController::class, 'updateParcela'])->name('parcelas.update');
        Route::post('ensayos/{ensayo}/croquis', [EnsayosController::class, 'storeCroquis'])->name('ensayos.croquis.store');
        Route::put('ensayos/{ensayo}/croquis', [EnsayosController::class, 'updateCroquis'])->name('ensayos.croquis.update');
        Route::delete('ensayos/{ensayo}/croquis', [EnsayosController::class, 'destroyCroquis'])->name('ensayos.croquis.destroy');
        Route::put('ensayos/{ensayo}/parcelas/geometria', [EnsayosController::class, 'guardarGeometrias'])->name('ensayos.parcelas.geometria');
        Route::post('ensayos/{ensayo}/ndvi', [EnsayosController::class, 'storeNdvi'])->name('ensayos.ndvi.store');
        Route::delete('ndvi/{registro}', [EnsayosController::class, 'destroyNdvi'])->name('ndvi.destroy');
        Route::post('ensayos/{ensayo}/ndvi-imagenes', [EnsayosController::class, 'storeNdviImagen'])->name('ensayos.ndvi-imagenes.store');
        Route::put('ndvi-imagenes/{imagen}', [EnsayosController::class, 'updateNdviImagen'])->name('ndvi-imagenes.update');
        Route::delete('ndvi-imagenes/{imagen}', [EnsayosController::class, 'destroyNdviImagen'])->name('ndvi-imagenes.destroy');
        Route::post('ndvi-imagenes/{imagen}/tratamientos', [EnsayosController::class, 'ndviImagenATratamientos'])->name('ndvi-imagenes.tratamientos');

        // Registro fotografico por parcela y fecha (pestaña Fotos, captura de formularios, informe).
        Route::get('ensayos/{ensayo}/fotos', [FotosParcelaController::class, 'index'])->name('ensayos.fotos.index');
        Route::post('ensayos/{ensayo}/fotos', [FotosParcelaController::class, 'store'])->name('ensayos.fotos.store');
        Route::put('fotos/{foto}', [FotosParcelaController::class, 'update'])->name('fotos.update');
        Route::delete('fotos/{foto}', [FotosParcelaController::class, 'destroy'])->name('fotos.destroy');

        // Las rutas de la pagina Clima exigen menu.clima; listar estaciones, sus datos y el estado ICC
        // quedan sin el, porque tambien los usa la pestaña Clima de cada ensayo.
        Route::get('clima/estaciones', [ClimaController::class, 'estaciones'])->name('clima.estaciones');
        Route::post('clima/estaciones', [ClimaController::class, 'store'])->name('clima.estaciones.store')->middleware('can:menu.clima');
        Route::put('clima/estaciones/{estacion}', [ClimaController::class, 'update'])->name('clima.estaciones.update')->middleware('can:menu.clima');
        Route::delete('clima/estaciones/{estacion}', [ClimaController::class, 'destroy'])->name('clima.estaciones.destroy')->middleware('can:menu.clima');
        Route::get('clima/estaciones/{estacion}/datos', [ClimaController::class, 'datos'])->name('clima.estaciones.datos');
        Route::post('clima/estaciones/{estacion}/importar', [ClimaController::class, 'importar'])->name('clima.estaciones.importar')->middleware('can:menu.clima');
        Route::get('clima', [ClimaController::class, 'pagina'])->name('clima.index')->middleware('can:menu.clima');
        Route::get('clima/consulta', [ClimaController::class, 'consulta'])->name('clima.consulta')->middleware('can:menu.clima');
        Route::get('clima/analisis', [ClimaController::class, 'analisis'])->name('clima.analisis')->middleware('can:menu.clima');
        Route::get('clima/serie', [ClimaController::class, 'serie'])->name('clima.serie')->middleware('can:menu.clima');
        Route::get('clima/base/estado', [ClimaBaseController::class, 'estado'])->name('clima.base.estado')->middleware('can:menu.clima');
        Route::get('clima/base/cobertura-mes', [ClimaBaseController::class, 'coberturaMes'])->name('clima.base.cobertura')->middleware('can:menu.clima');
        Route::get('clima/base/bitacora', [ClimaBaseController::class, 'bitacora'])->name('clima.base.bitacora')->middleware('can:menu.clima');
        Route::get('clima/calidad/rangos', [ClimaBaseController::class, 'rangos'])->name('clima.calidad.rangos')->middleware('can:menu.clima');
        Route::put('clima/calidad/rangos', [ClimaBaseController::class, 'guardarRangos'])->name('clima.calidad.rangos.guardar')->middleware('can:menu.clima');
        Route::post('clima/calidad/revisar', [ClimaBaseController::class, 'revisar'])->name('clima.calidad.revisar')->middleware('can:menu.clima');
        Route::get('clima/calidad/hallazgos', [ClimaBaseController::class, 'hallazgos'])->name('clima.calidad.hallazgos')->middleware('can:menu.clima');
        Route::post('clima/calidad/accion', [ClimaBaseController::class, 'accion'])->name('clima.calidad.accion')->middleware('can:menu.clima');
        Route::post('clima/estaciones-catalogo', [ClimaController::class, 'importarCatalogo'])->name('clima.estaciones.catalogo')->middleware('can:menu.clima');
        Route::get('clima/estaciones-plantilla', [ClimaController::class, 'plantillaCatalogo'])->name('clima.estaciones.plantilla')->middleware('can:menu.clima');
        Route::get('clima/icc', [ClimaController::class, 'iccEstado'])->name('clima.icc');
        Route::post('clima/icc/sincronizar', [ClimaController::class, 'iccSincronizar'])->name('clima.icc.sincronizar')->middleware('can:menu.clima');
        Route::get('clima/icc/config', [ClimaController::class, 'iccConfig'])->name('clima.icc.config')->middleware('can:menu.clima');
        Route::put('clima/icc/config', [ClimaController::class, 'iccConfigGuardar'])->name('clima.icc.config.guardar')->middleware('can:menu.clima');
        Route::post('clima/icc/probar', [ClimaController::class, 'iccProbar'])->name('clima.icc.probar')->middleware('can:menu.clima');

        Route::get('variables', [VariablesController::class, 'index'])->name('variables.index')->middleware('can:menu.variables');
        Route::post('variables', [VariablesController::class, 'store'])->name('variables.store');
        Route::put('variables/{variable}', [VariablesController::class, 'update'])->name('variables.update');
        Route::delete('variables/{variable}', [VariablesController::class, 'destroy'])->name('variables.destroy');
        Route::get('variables/{variable}/resumen', [VariablesController::class, 'resumen'])->name('variables.resumen');
        Route::post('variables/lote', [VariablesController::class, 'lote'])->name('variables.lote');

        Route::get('evaluaciones', [EvaluacionesController::class, 'index'])->name('evaluaciones.index')->middleware('can:menu.evaluaciones');
        Route::post('evaluaciones', [EvaluacionesController::class, 'store'])->name('evaluaciones.store');
        Route::post('evaluaciones/lote', [EvaluacionesController::class, 'lote'])->name('evaluaciones.lote');
        Route::get('evaluaciones/laboratorio', [EvaluacionesController::class, 'laboratorio'])->name('evaluaciones.laboratorio');
        Route::put('evaluaciones/{evaluacion}', [EvaluacionesController::class, 'update'])->name('evaluaciones.update');
        Route::delete('evaluaciones/{evaluacion}', [EvaluacionesController::class, 'destroy'])->name('evaluaciones.destroy');
    });

    Route::group(['as' => 'soporte.', 'prefix' => 'soporte'], function () {
        // El trabajo de laboratorio vive en el modulo Laboratorio del portal; SIGEC solo consulta sus resultados.
        Route::get('laboratorio', fn () => redirect()->route('soporte.muestras.index', ['tab' => 'seguimiento']))->name('laboratorio.index');
        // Muestras: pestañas Generar etiquetas y Seguimiento (las rutas antiguas redirigen aqui).
        Route::get('muestras', [MuestrasController::class, 'index'])->name('muestras.index')->middleware('can:menu.muestras');

        Route::get('muestras/generar', [MuestrasGenController::class, 'index'])->name('muestras-gen.index')->middleware('can:menu.muestras');
        Route::post('muestras/generar', [MuestrasGenController::class, 'store'])->name('muestras-gen.store')->middleware('can:menu.muestras');
        Route::get('muestras/generar/lote', [MuestrasGenController::class, 'lote'])->name('muestras-gen.lote')->middleware('can:menu.muestras');
        Route::post('muestras/campos', [MuestrasGenController::class, 'guardarCampo'])->name('muestras-campos.store')->middleware('can:menu.muestras');
        Route::put('muestras/campos/{campo}', [MuestrasGenController::class, 'guardarCampo'])->name('muestras-campos.update')->middleware('can:menu.muestras');
        Route::delete('muestras/campos/{campo}', [MuestrasGenController::class, 'eliminarCampo'])->name('muestras-campos.destroy')->middleware('can:menu.muestras');

        Route::get('muestras/consulta', [MuestrasConsultaController::class, 'index'])->name('muestras-consulta.index')->middleware('can:menu.muestras');
        Route::put('muestras/consulta/{muestra}', [MuestrasConsultaController::class, 'update'])->name('muestras-consulta.update')->middleware('can:menu.muestras');
        Route::post('muestras/consulta/lote', [MuestrasConsultaController::class, 'lote'])->name('muestras-consulta.lote')->middleware('can:menu.muestras');
        Route::post('muestras/consulta/sincronizar-laboratorio', [MuestrasConsultaController::class, 'sincronizarLaboratorio'])->name('muestras-consulta.sincronizar')->middleware('can:menu.muestras');
        Route::get('muestras/consulta/vinculos-sugeridos', [MuestrasConsultaController::class, 'sugerencias'])->name('muestras-consulta.sugerencias')->middleware('can:menu.muestras');
        Route::get('muestras/consulta/envios-laboratorio', [MuestrasConsultaController::class, 'enviosLaboratorio'])->name('muestras-consulta.envios')->middleware('can:menu.muestras');
        Route::post('muestras/consulta/vincular', [MuestrasConsultaController::class, 'vincular'])->name('muestras-consulta.vincular')->middleware('can:menu.muestras');
        Route::post('muestras/consulta/{muestra}/desvincular', [MuestrasConsultaController::class, 'desvincular'])->name('muestras-consulta.desvincular')->middleware('can:menu.muestras');
        Route::get('imagenes-geo', [ImagenesGeoController::class, 'index'])->name('imagenes-geo.index')->middleware('can:menu.imagenes_geo');
        Route::post('imagenes-geo', [ImagenesGeoController::class, 'store'])->name('imagenes-geo.store')->middleware('can:menu.imagenes_geo');
        Route::delete('imagenes-geo/{imagen}', [ImagenesGeoController::class, 'destroy'])->name('imagenes-geo.destroy')->middleware('can:menu.imagenes_geo');

        // Las graficas se integraron: campo y laboratorio en Evaluaciones › Graficos; clima en Ensayos › Clima.
        Route::get('graficas', fn () => redirect()->route('investigacion.evaluaciones.index', ['tab' => 'graficos', 'vista' => 'tiempo']))->name('graficas.index');

        Route::get('archivos', [ArchivosController::class, 'index'])->name('archivos.index')->middleware('can:menu.archivos');
        Route::post('archivos', [ArchivosController::class, 'store'])->name('archivos.store');
        Route::put('archivos/{archivo}', [ArchivosController::class, 'update'])->name('archivos.update');
        Route::delete('archivos/{archivo}', [ArchivosController::class, 'destroy'])->name('archivos.destroy');

        Route::get('bitacora', [BitacoraController::class, 'index'])->name('bitacora.index');
        Route::get('bitacora/listado', [BitacoraController::class, 'listado'])->name('bitacora.listado');
        Route::post('bitacora', [BitacoraController::class, 'store'])->name('bitacora.store');
        Route::put('bitacora/{bitacora}', [BitacoraController::class, 'update'])->name('bitacora.update');
        Route::delete('bitacora/{bitacora}', [BitacoraController::class, 'destroy'])->name('bitacora.destroy');
        Route::get('formularios', [FormulariosController::class, 'index'])->name('formularios.index')->middleware('can:menu.formularios');
        Route::post('formularios', [FormulariosController::class, 'store'])->name('formularios.store');
        Route::put('formularios/{formulario}', [FormulariosController::class, 'update'])->name('formularios.update');
        Route::delete('formularios/{formulario}', [FormulariosController::class, 'destroy'])->name('formularios.destroy');
        Route::post('formularios/{formulario}/asignaciones', [FormulariosController::class, 'storeAsignacion'])->name('formularios.asignaciones.store');
        Route::delete('formularios/asignaciones/{asignacion}', [FormulariosController::class, 'destroyAsignacion'])->name('formularios.asignaciones.destroy');
        Route::put('formularios/asignaciones/{asignacion}', [FormulariosController::class, 'updateAsignacion'])->name('formularios.asignaciones.update');
        Route::post('formularios/{formulario}/mi-asignacion', [FormulariosController::class, 'miAsignacion'])->name('formularios.mi-asignacion');
        Route::get('formularios/asignaciones/{asignacion}/respuestas', [FormulariosController::class, 'respuestasAsignacion'])->name('formularios.asignaciones.respuestas');
        Route::post('formularios/asignaciones/{asignacion}/respuestas', [FormulariosController::class, 'guardarRespuestas'])->name('formularios.asignaciones.guardar');
        Route::get('formularios/{formulario}/respuestas', [FormulariosController::class, 'respuestasFormulario'])->name('formularios.respuestas');
        Route::post('formularios/respuestas/promover', [FormulariosController::class, 'promover'])->name('formularios.respuestas.promover');
        Route::delete('formularios/respuestas/{respuesta}', [FormulariosController::class, 'destroyRespuesta'])->name('formularios.respuestas.destroy');

        // Exportar evaluaciones tambien se usa desde Evaluaciones: queda solo con la ability del controlador.
        Route::get('reportes', [ReportesController::class, 'index'])->name('reportes.index')->middleware('can:menu.reportes');
        Route::get('reportes/exportar/evaluaciones', [ReportesController::class, 'exportarEvaluaciones'])->name('reportes.exportar-evaluaciones');
        Route::get('reportes/exportar/muestras-lab', [ReportesController::class, 'exportarMuestrasLab'])->name('reportes.exportar-muestras-lab')->middleware('can:menu.reportes');
        Route::get('reportes/exportar/ensayos', [ReportesController::class, 'exportarEnsayos'])->name('reportes.exportar-ensayos')->middleware('can:menu.reportes');
        Route::get('reportes/exportar/bitacora', [ReportesController::class, 'exportarBitacora'])->name('reportes.exportar-bitacora')->middleware('can:menu.reportes');
        Route::get('reportes/exportar/parcelas', [ReportesController::class, 'exportarParcelas'])->name('reportes.exportar-parcelas')->middleware('can:menu.reportes');
        Route::get('reportes/exportar/ndvi', [ReportesController::class, 'exportarNdvi'])->name('reportes.exportar-ndvi')->middleware('can:menu.reportes');
        Route::get('reportes/informe/{ensayo}', [ReportesController::class, 'informe'])->name('reportes.informe');
        Route::get('reportes/resumen/{ensayo}', [ReportesController::class, 'resumenEnsayo'])->name('reportes.resumen-ensayo');
    });

    Route::get('analisis', fn () => redirect()->route('analisis.index'));
    Route::group(['as' => 'analisis.', 'prefix' => 'importar'], function () {
        Route::get('/', [AnalisisController::class, 'index'])->name('index')->middleware('can:menu.importacion');
        Route::get('plantilla', [AnalisisController::class, 'plantilla'])->name('plantilla');
        Route::post('importar', [AnalisisController::class, 'importar'])->name('importar');
    });

    Route::group(['as' => 'admin.', 'prefix' => 'admin'], function () {
        Route::get('usuarios', [UsuariosController::class, 'index'])->name('usuarios.index');
        // Los usuarios se crean en el portal; aqui solo se asigna su rol en Experimentos.
        Route::post('usuarios/acceso', [UsuariosController::class, 'asignar'])->name('usuarios.asignar');
        Route::delete('usuarios/acceso/{portalId}', [UsuariosController::class, 'quitar'])->where('portalId', '[0-9]+')->name('usuarios.quitar');

        Route::get('catalogos', [CatalogosController::class, 'index'])->name('catalogos.index');
        Route::post('catalogos/sincronizar', [CatalogosController::class, 'sincronizar'])->name('catalogos.sincronizar');
        Route::post('catalogos/disenos', [CatalogosController::class, 'guardarDiseno'])->name('catalogos.disenos.store');
        Route::put('catalogos/disenos/{diseno}', [CatalogosController::class, 'guardarDiseno'])->name('catalogos.disenos.update');
        Route::delete('catalogos/disenos/{diseno}', [CatalogosController::class, 'eliminarDiseno'])->name('catalogos.disenos.destroy');
        Route::post('catalogos/tipos-muestra', [CatalogosController::class, 'guardarTipo'])->name('catalogos.tipos.store');
        Route::put('catalogos/tipos-muestra/{tipo}', [CatalogosController::class, 'guardarTipo'])->name('catalogos.tipos.update');
        Route::delete('catalogos/tipos-muestra/{tipo}', [CatalogosController::class, 'eliminarTipo'])->name('catalogos.tipos.destroy');
    });
});
