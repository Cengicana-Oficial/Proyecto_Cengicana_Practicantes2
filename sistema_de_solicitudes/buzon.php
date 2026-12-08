<?php
declare(strict_types=1);

/*
 * Buzon de ideas (publico)
 * ------------------------
 * Cualquier persona con el link puede enviar una idea: NO requiere sesion.
 * Las ideas se revisan dentro del modulo en index.php?view=buzon.
 */

session_start();

require __DIR__ . '/config/database.php';
require __DIR__ . '/includes/functions.php';
require __DIR__ . '/includes/mailer.php';

$errorEnvio = '';
$old = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $old = $_POST;

    try {
        // Campo trampa: invisible para personas, los bots suelen llenarlo.
        if (trim((string) ($_POST['sitio_web'] ?? '')) !== '') {
            header('Location: buzon.php?enviada=1#formulario');
            exit;
        }

        $ultimoEnvio = (int) ($_SESSION['buzon_ultimo_envio'] ?? 0);
        if ($ultimoEnvio > 0 && time() - $ultimoEnvio < BUZON_ESPERA_SEGUNDOS) {
            throw new RuntimeException('Acabas de enviar una idea. Espera unos segundos antes de enviar otra.');
        }

        $idea = validar_idea($_POST);
        $ipCliente = buzon_ip_cliente();
        $correoAcuse = mb_strtolower($idea['anonimo'] ? '' : idea_correo_remitente($idea), 'UTF-8');
        buzon_verificar_limite($pdo, $ipCliente, $correoAcuse);
        $foto = guardar_foto_idea($_FILES['foto'] ?? null);

        $pdo->prepare(
            'INSERT INTO ideas (area, area_otra, situacion, tiene_propuesta, propuesta, beneficio, foto_ruta, foto_mime, foto_nombre, anonimo, nombre, correo)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $idea['area'],
            $idea['area_otra'],
            $idea['situacion'],
            $idea['tiene_propuesta'],
            $idea['propuesta'],
            $idea['beneficio'],
            $foto['ruta'] ?? null,
            $foto['mime'] ?? null,
            $foto['nombre'] ?? null,
            $idea['anonimo'],
            $idea['nombre'],
            $idea['correo'],
        ]);
        // El id se toma aqui: buzon_registrar_envio hace otro INSERT y cambiaria lastInsertId().
        $ideaId = (int) $pdo->lastInsertId();

        buzon_registrar_envio($pdo, $ipCliente, $correoAcuse);

        // Acuse de recibo a quien la envio (solo si dejo correo y no es anonima).
        // Un fallo de correo nunca impide guardar la idea.
        try {
            $nuevaIdea = ['id' => $ideaId] + $idea;
            $aviso = notify_idea_submitter($pdo, $nuevaIdea, 'recibida');
            if ($aviso !== '') {
                registrar_historial_idea($pdo, $nuevaIdea['id'], 0, $aviso);
            }
        } catch (Throwable $avisoError) {
            error_log('[buzon] aviso de recibido: ' . $avisoError->getMessage());
        }

        $_SESSION['buzon_ultimo_envio'] = time();
        header('Location: buzon.php?enviada=1#formulario');
        exit;
    } catch (RuntimeException $exception) {
        $errorEnvio = $exception->getMessage();
    } catch (Throwable $exception) {
        error_log('[buzon] ' . $exception->getMessage());
        $errorEnvio = 'No pudimos guardar tu idea en este momento. Intenta de nuevo en unos minutos.';
    }
}

$enviada = isset($_GET['enviada']) && $errorEnvio === '';
$oldValue = static fn(string $key): string => e((string) ($old[$key] ?? ''));
$oldArea = (string) ($old['area'] ?? '');
$oldAnonimo = !empty($old['anonimo']);
$oldPropuesta = (string) ($old['tiene_propuesta'] ?? '');
$assetVersion = static fn(string $path): int => (int) @filemtime(__DIR__ . '/' . $path);
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Buzón de ideas · Cada mejora cuenta</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Bricolage+Grotesque:opsz,wght@12..96,500;12..96,700&family=Source+Sans+3:wght@400;600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="assets/css/buzon.css?v=<?= $assetVersion('assets/css/buzon.css') ?>">
</head>
<body>

<header class="hero">
  <div class="hero-inner">
    <div>
      <span class="tag">Buzón de ideas · Cada mejora cuenta</span>
      <h1>¡Ayúdanos a mejorar nuestro centro de investigación!</h1>
      <p>Invitamos a todo el personal, desde campo hasta las áreas técnicas, profesionales y administrativas, a compartir sus ideas, sugerencias y oportunidades de mejora.</p>
      <p>No importa el puesto que desempeñes: tu experiencia diaria es valiosa y puede ayudarnos a trabajar mejor, fortalecer nuestros procesos y construir un entorno más seguro, eficiente y colaborativo.</p>
      <p class="cierre">Una idea puede convertirse en una gran mejora.</p>
      <a class="btn" href="#formulario">Compartir mi idea</a>
    </div>
    <img class="hero-img" src="assets/img/buzon-hero.jpg" alt="Foco encendido con plantas de caña de azúcar en su interior">
  </div>
</header>

<main>
  <section id="para-quien">
    <h2>Tu voz cuenta, estés donde estés</h2>
    <p class="intro">Las mejores ideas suelen venir de quien hace el trabajo todos los días.</p>
    <div class="roles">
      <div class="role"><svg viewBox="0 0 48 48" aria-hidden="true"><path d="M24 40V18M24 18c-8 0-12-5-12-12 8 0 12 5 12 12zM24 28c7 0 11-4 11-10-7 0-11 4-11 10z"/><path d="M8 40h32"/></svg><strong>Campo</strong></div>
      <div class="role"><svg viewBox="0 0 48 48" aria-hidden="true"><path d="M18 6h12M20 6v14L9 40a3 3 0 0 0 3 4h24a3 3 0 0 0 3-4L28 20V6"/><path d="M14 32h20"/></svg><strong>Áreas técnicas</strong></div>
      <div class="role"><svg viewBox="0 0 48 48" aria-hidden="true"><circle cx="24" cy="15" r="8"/><path d="M8 42c0-10 7-15 16-15s16 5 16 15"/></svg><strong>Profesionales</strong></div>
      <div class="role"><svg viewBox="0 0 48 48" aria-hidden="true"><rect x="9" y="8" width="30" height="34" rx="3"/><path d="M16 18h16M16 26h16M16 34h9"/></svg><strong>Administrativas</strong></div>
    </div>
  </section>

  <section id="categorias">
    <h2>¿Sobre qué puedes opinar?</h2>
    <p class="intro">Elige el tema que más se acerque a tu idea. Si no encaja en ninguno, usa «Otra».</p>

    <div class="cats">
      <!-- Para agregar fotos: guarda la imagen en assets/img/ y agrega --img:url('assets/img/archivo.jpg') al style de .photo. -->
      <article class="cat">
        <div class="photo" style="--c1:#3e9a5e;--c2:#175233">
          <span class="ico"><svg viewBox="0 0 48 48" aria-hidden="true"><path d="M8 41h32"/><path d="M13 45h22" opacity=".55"/><path d="M24 41V22"/><path class="f" d="M24 29c-7 0-11-4.5-11-11 7 0 11 4.5 11 11z"/><path class="f" d="M24 24c0-6.5 4-11 11-11 0 6.5-4 11-11 11z"/><path d="M38 6l2.5 2.5L38 11M40.5 8.5H33"/></svg></span>
        </div>
        <div class="txt"><h3>Procesos y trabajo de campo</h3><p>Optimizar actividades, reducir tiempos, facilitar labores y organizar mejor el trabajo diario.</p></div>
      </article>
      <article class="cat">
        <div class="photo" style="--c1:#2d8a9a;--c2:#14434d">
          <span class="ico"><svg viewBox="0 0 48 48" aria-hidden="true"><path d="M18 5h12M20.5 5v13L10.6 36.4A4 4 0 0 0 14.1 42h19.8a4 4 0 0 0 3.5-5.6L27.5 18V5"/><path class="f" d="M14.5 29h19l4 7.4a3 3 0 0 1-2.7 4.6H13.2a3 3 0 0 1-2.7-4.6z"/><circle cx="21" cy="34" r="1.6"/><circle cx="27" cy="31.5" r="1.1"/><path d="M38 9l1 2.4 2.4 1-2.4 1-1 2.4-1-2.4-2.4-1 2.4-1z"/></svg></span>
        </div>
        <div class="txt"><h3>Investigación y calidad</h3><p>Mejorar protocolos, registros, manejo de muestras, ensayos, resultados y calidad de los datos.</p></div>
      </article>
      <article class="cat">
        <div class="photo" style="--c1:#e0a02e;--c2:#8a5410">
          <span class="ico"><svg viewBox="0 0 48 48" aria-hidden="true"><path class="f" d="M24 4.5l15.5 6v11.5c0 10.2-6.6 17.6-15.5 21.5C15.1 39.6 8.5 32.2 8.5 22V10.5z"/><path d="M24 31.5s-7.5-4.4-7.5-9.6a4 4 0 0 1 7.5-2 4 4 0 0 1 7.5 2c0 5.2-7.5 9.6-7.5 9.6z"/></svg></span>
        </div>
        <div class="txt"><h3>Seguridad y bienestar</h3><p>Prevenir accidentes, mejorar las condiciones de trabajo y cuidar la salud del equipo.</p></div>
      </article>
      <article class="cat">
        <div class="photo" style="--c1:#82a832;--c2:#3f5716">
          <span class="ico"><svg viewBox="0 0 48 48" aria-hidden="true"><path d="M5 43h38"/><rect class="f" x="8" y="31" width="8" height="12" rx="1.6"/><rect class="f" x="20" y="25" width="8" height="18" rx="1.6"/><rect class="f" x="32" y="19" width="8" height="24" rx="1.6"/><path d="M8 22l10-8 7 5 14-12"/><path d="M33 7h6v6"/></svg></span>
        </div>
        <div class="txt"><h3>Recursos y eficiencia</h3><p>Aprovechar mejor materiales, equipos, instalaciones, tiempo y presupuesto.</p></div>
      </article>
      <article class="cat">
        <div class="photo" style="--c1:#5b72bd;--c2:#28336b">
          <span class="ico"><svg viewBox="0 0 48 48" aria-hidden="true"><path class="f" d="M5 10a4 4 0 0 1 4-4h19a4 4 0 0 1 4 4v10a4 4 0 0 1-4 4H16l-7 5.5V24a4 4 0 0 1-4-4z"/><path d="M36 17h3a4 4 0 0 1 4 4v10a4 4 0 0 1-4 4v5.5L32 35H24a4 4 0 0 1-4-4v-3"/><path class="dot" d="M12.5 15h.01M18.5 15h.01M24.5 15h.01"/></svg></span>
        </div>
        <div class="txt"><h3>Comunicación y trabajo en equipo</h3><p>Mejorar la colaboración entre departamentos, el ambiente laboral y la comunicación interna.</p></div>
      </article>
      <article class="cat">
        <div class="photo" style="--c1:#5c7a6b;--c2:#243a30">
          <span class="ico"><svg viewBox="0 0 48 48" aria-hidden="true"><path class="f" d="M24 5a12.5 12.5 0 0 0-7.4 22.6c1.4 1 2.2 2.6 2.2 4.3V34h10.4v-2.1c0-1.7.8-3.3 2.2-4.3A12.5 12.5 0 0 0 24 5z"/><path d="M19 38.5h10M21 43h6"/><path d="M24 34v-8l-3.5-3.5M24 26l3.5-3.5"/><path d="M40 6v5M37.5 8.5h5M7 30v3M5.5 31.5h3"/></svg></span>
        </div>
        <div class="txt"><h3>Otra idea</h3><p>¿Tu idea no encaja en ningún tema? También es bienvenida: elige «Otra» en el formulario.</p></div>
      </article>
    </div>
  </section>

  <section id="formulario">
    <div class="form-wrap">
      <?php if ($enviada): ?>
        <div class="resultado" role="status">
          <h3>¡Gracias! Recibimos tu idea</h3>
          <p>Tu propuesta llegó al equipo responsable del buzón. Cada idea se revisa con atención.</p>
          <a class="btn" href="buzon.php#formulario">Enviar otra idea</a>
        </div>
      <?php else: ?>
      <div class="form-head">
        <h2>Comparte tu idea</h2>
        <p>Tu experiencia, tus ideas y tus propuestas pueden hacer la diferencia. Puedes presentar una idea sencilla o una propuesta más desarrollada.</p>
      </div>

      <?php if ($errorEnvio !== ''): ?>
        <div class="alerta-error" role="alert">
          <?= e($errorEnvio) ?>
          <?php if (!empty($_FILES['foto']['name'])): ?><br>Si habías elegido un archivo, vuelve a seleccionarlo.<?php endif; ?>
        </div>
      <?php endif; ?>

      <form id="formIdea" action="buzon.php#formulario" method="post" enctype="multipart/form-data" novalidate>
        <div class="trampa" aria-hidden="true">
          <label for="sitio_web">No llenes este campo</label>
          <input type="text" id="sitio_web" name="sitio_web" tabindex="-1" autocomplete="off">
        </div>

        <fieldset>
          <legend>1. Área de mejora</legend>
          <div class="choices" id="areas">
            <?php foreach (BUZON_AREAS as $index => $area): ?>
              <label class="choice"><input type="radio" name="area" value="<?= e($area) ?>"<?= $index === 0 ? ' required' : '' ?><?= $oldArea === $area ? ' checked' : '' ?>><span><?= e($area) ?></span></label>
            <?php endforeach; ?>
          </div>
          <div id="otraWrap" hidden>
            <label for="otra" class="label" style="font-size:1rem">¿Cuál?</label>
            <input type="text" id="otra" name="area_otra" maxlength="80" placeholder="Escribe el tema de tu idea" value="<?= $oldValue('area_otra') ?>">
          </div>
          <div class="error" id="errArea" style="display:none">Elige un área de mejora.</div>
          <div class="ideas" id="ideas" hidden></div>
        </fieldset>

        <fieldset>
          <label class="label" for="situacion">2. ¿Qué situación o problema has identificado?</label>
          <p class="hint">Describe qué pasa, dónde y con qué frecuencia.</p>
          <textarea id="situacion" name="situacion" maxlength="800" required><?= $oldValue('situacion') ?></textarea>
          <div class="count"><span data-count="situacion">0</span>/800</div>
          <div class="error">Cuéntanos brevemente qué has observado.</div>
        </fieldset>

        <fieldset>
          <legend>3. ¿Tienes alguna propuesta para corregirlo?</legend>
          <p class="hint">Si aún no la tienes, no pasa nada: reportar el problema ya ayuda.</p>
          <div class="choices choices-sino" id="tienePropuesta">
            <label class="choice"><input type="radio" name="tiene_propuesta" value="si" required<?= $oldPropuesta === 'si' ? ' checked' : '' ?>><span>Sí, tengo una propuesta</span></label>
            <label class="choice"><input type="radio" name="tiene_propuesta" value="no"<?= $oldPropuesta === 'no' ? ' checked' : '' ?>><span>No, solo quiero reportarlo</span></label>
          </div>
          <div class="error" id="errPropuesta" style="display:none">Elige Sí o No.</div>
        </fieldset>

        <div id="bloquePropuesta"<?= $oldPropuesta === 'si' ? '' : ' hidden' ?>>
          <fieldset>
            <label class="label" for="propuesta">4. ¿Cuál es tu propuesta de mejora?</label>
            <p class="hint">No tiene que ser perfecta. Una idea inicial también vale.</p>
            <textarea id="propuesta" name="propuesta" maxlength="800"><?= $oldValue('propuesta') ?></textarea>
            <div class="count"><span data-count="propuesta">0</span>/800</div>
            <div class="error">Escribe tu propuesta de mejora.</div>
          </fieldset>

          <fieldset>
            <label class="label" for="beneficio">5. ¿Qué beneficio tendría esta propuesta?</label>
            <p class="hint">Por ejemplo: ahorro de tiempo, menos riesgos, mejores datos, menor costo.</p>
            <textarea id="beneficio" name="beneficio" maxlength="500"><?= $oldValue('beneficio') ?></textarea>
            <div class="count"><span data-count="beneficio">0</span>/500</div>
            <div class="error">Indica qué se lograría con tu idea.</div>
          </fieldset>
        </div>

        <fieldset>
          <span class="label"><span data-num-adjunto><?= $oldPropuesta === 'si' ? '6' : '4' ?></span>. Foto o archivo de apoyo (opcional)</span>
          <p class="hint">Una foto, un PDF, un Word o un Excel ayudan a entender el problema. Hasta 10 MB.</p>
          <label class="drop" for="foto">
            <svg viewBox="0 0 48 48" aria-hidden="true"><path d="M28 6H14a4 4 0 0 0-4 4v28a4 4 0 0 0 4 4h20a4 4 0 0 0 4-4V16z"/><path d="M28 6v10h10"/><path d="M24 34V22"/><path d="M19 27l5-5 5 5"/></svg>
            <span><strong>Toca para elegir una foto o un archivo</strong><br><span id="nombreFoto" style="color:var(--ink-soft);font-size:.93rem">JPG, PNG, PDF, Word (.docx) o Excel (.xlsx)</span></span>
            <input type="file" id="foto" name="foto" accept="image/jpeg,image/png,application/pdf,.pdf,.docx,.xlsx,application/vnd.openxmlformats-officedocument.wordprocessingml.document,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet">
          </label>
          <div class="error" id="errFoto">El archivo debe ser JPG, PNG, PDF, Word (.docx) o Excel (.xlsx) y pesar menos de 10 MB.</div>
          <img id="preview" alt="Vista previa de la foto seleccionada">
          <button type="button" id="quitarFoto">Quitar archivo</button>
        </fieldset>

        <fieldset>
          <label class="anon" for="anonimo">
            <input type="checkbox" id="anonimo" name="anonimo" value="1"<?= $oldAnonimo ? ' checked' : '' ?>>
            <span><strong>Prefiero compartir mi sugerencia de forma anónima.</strong><br>
            <span style="color:var(--ink-soft);font-size:.93rem">Si no marcas esta casilla, puedes dejar tus datos: con tu correo te avisaremos cada vez que tu idea avance.</span></span>
          </label>
          <div id="datosPersonales"<?= $oldAnonimo ? ' hidden' : '' ?>>
            <div>
              <label for="nombre">Nombre (opcional)</label>
              <input type="text" id="nombre" name="nombre" maxlength="80" autocomplete="name" value="<?= $oldValue('nombre') ?>">
            </div>
            <div>
              <label for="correo">Correo (opcional)</label>
              <input type="email" id="correo" name="correo" maxlength="120" autocomplete="email" value="<?= $oldValue('correo') ?>">
              <div class="error">Escribe un correo válido.</div>
            </div>
          </div>
        </fieldset>

        <div class="actions">
          <button type="submit" class="btn" id="btnEnviar">Enviar mi idea</button>
          <button type="reset" class="btn secondary" id="btnLimpiar">Limpiar formulario</button>
        </div>

        <p class="note">Tu idea llegará al equipo responsable del buzón. Si eliges enviarla de forma anónima, no se guarda tu nombre ni tu correo.</p>
      </form>
      <?php endif; ?>
    </div>
  </section>
</main>

<footer>Buzón de ideas · Cada mejora cuenta · CENGICANA</footer>

<script src="assets/js/buzon.js?v=<?= $assetVersion('assets/js/buzon.js') ?>"></script>
</body>
</html>
