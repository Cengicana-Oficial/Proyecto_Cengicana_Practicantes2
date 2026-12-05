<template>
  <div class="an">
    <!-- ============ Controles (todo se aplica al instante) ============ -->
    <div class="an-ctrl">
      <div class="an-ctrl-top">
        <div class="an-f">
          <label>Variable</label>
          <select class="form-control form-control-sm" v-model="variable">
            <option v-for="v in variables" :key="v.id" :value="v.id">{{ v.nombre }} ({{ v.unidad }})</option>
          </select>
        </div>
        <div class="an-f" v-if="variable === 'gdd'">
          <label>T base (°C)</label>
          <input type="number" min="0" max="40" step="0.5" class="form-control form-control-sm an-tbase" v-model.number.lazy="tbase">
        </div>
        <div class="an-f">
          <label>Periodo</label>
          <div class="an-seg">
            <button type="button" :class="{ 'is-on': agrupar === 'semana' }" @click="agrupar = 'semana'">Semana</button>
            <button type="button" :class="{ 'is-on': agrupar === 'mes' }" @click="agrupar = 'mes'">Mes</button>
          </div>
        </div>
        <div class="an-f">
          <label>Comparar por</label>
          <div class="an-seg an-seg-lg">
            <button v-for="o in opcionesSeccion" :key="o.id" type="button" :class="{ 'is-on': seccion === o.id }" :disabled="o.off" :title="o.titulo" @click="seccion = o.id">
              <i :class="o.icono"></i> {{ o.txt }}
            </button>
          </div>
        </div>
        <div class="an-estado" :class="{ 'is-error': error && !cargando }">
          <template v-if="cargando"><i class="fas fa-spinner fa-spin"></i> Cargando {{ pendientes.join(', ') }}…</template>
          <template v-else-if="error"><i class="fas fa-exclamation-circle"></i> {{ error }} <a href="#" @click.prevent="reintentar">Reintentar</a></template>
          <template v-else-if="listo"><i class="fas fa-bolt"></i> Los graficos cambian al instante con estratos, zonas y años</template>
        </div>
      </div>

      <div class="an-grupos" :class="{ 'sin-zona': !hayZonas }">
        <section class="an-panel" :class="{ 'is-activo': seccion === 'estrato' }">
          <header>
            <span class="an-panel-t"><i class="fas fa-mountain"></i> Estratos</span>
            <span class="an-cuenta">{{ estratosSel.length }}/{{ estratosTodos.length }}</span>
            <span class="an-acc">
              <button type="button" @click="estratosSel = estratosTodos.slice()">Todos</button>
              <button type="button" @click="estratosSel = []">Ninguno</button>
            </span>
          </header>
          <div class="an-chips">
            <button v-for="e in estratosTodos" :key="e" type="button" :class="{ 'is-on': estratosSel.includes(e) }" :style="{ '--c': colorGrupo('estrato', e) }" :aria-pressed="estratosSel.includes(e)" @click="alternar(estratosSel, e)" @dblclick="estratosSel = [e]" title="Clic: agregar/quitar · Doble clic: solo este">
              <span class="an-dot"><i class="fas fa-check"></i></span>{{ etiqueta(e) }}<small>{{ cuentaEstrato(e) }}</small>
            </button>
          </div>
        </section>

        <section v-if="hayZonas" class="an-panel" :class="{ 'is-activo': seccion === 'zona' }">
          <header>
            <span class="an-panel-t"><i class="fas fa-map-marked-alt"></i> Zonas <small class="an-opc">opcional</small></span>
            <span class="an-cuenta">{{ zonasSel.length }}/{{ zonasTodas.length }}</span>
            <span class="an-acc">
              <button type="button" @click="zonasFuera = []">Todas</button>
              <button type="button" @click="zonasFuera = zonasTodas.slice()">Ninguna</button>
            </span>
          </header>
          <div class="an-chips">
            <button v-for="z in zonasTodas" :key="z" type="button" :class="{ 'is-on': zonasSel.includes(z) }" :style="{ '--c': colorGrupo('zona', z) }" :aria-pressed="zonasSel.includes(z)" @click="alternar(zonasFuera, z)" @dblclick="zonasFuera = zonasTodas.filter((x) => x !== z)" title="Clic: agregar/quitar · Doble clic: solo esta">
              <span class="an-dot"><i class="fas fa-check"></i></span>{{ etiqueta(z) }}<small>{{ cuentaZona(z) }}</small>
            </button>
          </div>
          <p v-if="cuentaZona('SIN ZONA')" class="an-panel-nota">{{ cuentaZona('SIN ZONA') }} de {{ estaciones.length }} estaciones aun no tienen zona.</p>
        </section>

        <section class="an-panel" :class="{ 'is-activo': seccion !== 'conjunto' && panelesPor === 'anio' }">
          <header>
            <span class="an-panel-t"><i class="far fa-calendar-alt"></i> Años</span>
            <span class="an-cuenta" :class="{ 'is-lleno': aniosSel.length >= 8 }">{{ aniosSel.length }}/8</span>
            <span class="an-acc">
              <button type="button" @click="aniosSel = aniosTodos.slice(-5)">Ultimos 5</button>
              <button type="button" @click="aniosSel = aniosTodos.slice(-2)">Ultimos 2</button>
              <button type="button" @click="aniosSel = []">Limpiar</button>
            </span>
          </header>
          <div class="an-chips an-anios">
            <button v-for="a in aniosTodos" :key="a" type="button" :class="{ 'is-on': aniosSel.includes(a) }" :style="{ '--c': colorAnio(a) }" :aria-pressed="aniosSel.includes(a)" @click="alternarAnio(a)">
              <span class="an-dot"><i class="fas fa-check"></i></span>{{ a }}
            </button>
          </div>
        </section>
      </div>
      <p v-if="!hayZonas && estaciones.length" class="an-info">
        <i class="fas fa-map-marked-alt"></i>
        La <b>zona</b> es opcional: ninguna estacion la tiene asignada todavia. Cuando se asigne en <i>Estaciones</i> apareceran aqui el filtro y la comparacion por zona.
      </p>

      <div class="an-f an-f-est">
        <label>
          Estaciones <small>({{ estacionesSel.length }} de {{ estacionesFiltro.length }} del filtro)</small>
          <a href="#" @click.prevent="verEstaciones = !verEstaciones">{{ verEstaciones ? 'ocultar' : 'elegir' }}</a>
        </label>
        <div v-if="verEstaciones" class="an-est">
          <label v-for="s in estacionesFiltro" :key="s.id"><input type="checkbox" :checked="!excluidas.includes(s.id)" @change="alternar(excluidas, s.id)"> {{ s.nombre }} <small>{{ s.estrato || '—' }}{{ s.zona ? ' · ' + s.zona : '' }}</small></label>
        </div>
      </div>
    </div>

    <!-- ============ Resultados ============ -->
    <div v-if="errorFiltro" class="an-vacio"><i class="fas fa-filter"></i> {{ errorFiltro }}</div>
    <div v-else-if="!listo" class="an-vacio" :class="{ 'is-error': error && !cargando }">
      <template v-if="error && !cargando"><i class="fas fa-exclamation-circle"></i> {{ error }}</template>
      <template v-else><i class="fas fa-spinner fa-spin"></i> Cargando datos de clima...</template>
    </div>
    <template v-else>
      <!-- Resumen por año (todas las estaciones del filtro) -->
      <div class="an-resumen">
        <div v-for="k in kpis" :key="k.anio" class="an-kpi" :style="{ '--c': colorAnio(k.anio) }">
          <span>{{ k.anio }}</span>
          <strong>{{ num(k.valor, meta.dec) }} <small>{{ meta.unidadAnual }}</small></strong>
          <small :class="{ 'is-bajo': k.cobertura < 80 }">{{ k.n }} est. · {{ k.cobertura }} % de datos</small>
          <small v-if="k.dif !== null" class="an-kpi-dif" :class="claseDif(k.dif)">{{ signo(k.dif) }} vs promedio</small>
        </div>
      </div>

      <!-- Resumen por estrato o zona -->
      <div v-if="seccion !== 'conjunto'" class="an-gres">
        <div v-for="g in M.grupos" :key="g.clave" class="an-gcard" :style="{ '--c': g.color }">
          <span>{{ g.nombre }}</span>
          <strong>{{ num(g.prom.anual, meta.dec) }} <small>{{ meta.unidadAnual }}</small></strong>
          <small>{{ g.ids.length }} est. · promedio {{ aniosTexto }}</small>
          <small v-if="g.difTotal !== null" class="an-kpi-dif" :class="claseDif(g.difTotal)">{{ signo(g.difTotal) }} vs todas</small>
        </div>
      </div>

      <!-- Grafico principal por periodo -->
      <div class="an-card">
        <div class="an-card-barra">
          <div class="an-seg an-seg-xs">
            <button v-for="o in vistasLinea" :key="o.id" type="button" :class="{ 'is-on': vistaLinea === o.id }" @click="vistaLinea = o.id">{{ o.txt }}</button>
          </div>
          <template v-if="seccion !== 'conjunto'">
            <span class="an-card-lbl">Un grafico por</span>
            <div class="an-seg an-seg-xs">
              <button type="button" :class="{ 'is-on': panelesPor === 'grupo' }" @click="panelesPor = 'grupo'"><i :class="seccion === 'zona' ? 'fas fa-map-marked-alt' : 'fas fa-mountain'"></i> {{ seccion === 'zona' ? 'Zona' : 'Estrato' }} <small>(lineas = años)</small></button>
              <button type="button" :class="{ 'is-on': panelesPor === 'anio' }" @click="panelesPor = 'anio'"><i class="far fa-calendar-alt"></i> Año <small>(lineas = {{ seccion === 'zona' ? 'zonas' : 'estratos' }})</small></button>
              <button type="button" :class="{ 'is-on': panelesPor === 'uno' }" @click="panelesPor = 'uno'"><i class="fas fa-chart-line"></i> Todo junto</button>
            </div>
            <label v-if="panelesPor !== 'uno'" class="an-check"><input v-model="mismaEscala" type="checkbox"> Misma escala</label>
          </template>
        </div>
        <div :class="{ 'an-paneles': chartsLinea.length > 1 }">
          <highcharts v-for="c in chartsLinea" :key="c.key" :options="c.op"></highcharts>
        </div>
      </div>

      <div class="an-grid mt-3">
        <!-- Total o promedio anual -->
        <div class="an-card">
          <div v-if="seccion !== 'conjunto'" class="an-card-barra">
            <span class="an-card-lbl">Eje horizontal</span>
            <div class="an-seg an-seg-xs">
              <button type="button" :class="{ 'is-on': ejeBarras === 'anio' }" @click="ejeBarras = 'anio'">Años</button>
              <button type="button" :class="{ 'is-on': ejeBarras === 'grupo' }" @click="ejeBarras = 'grupo'">{{ seccion === 'zona' ? 'Zonas' : 'Estratos' }}</button>
            </div>
          </div>
          <highcharts :options="chartBarras"></highcharts>
        </div>

        <!-- Matriz grupo x año con anomalias -->
        <div class="an-card an-tabla-wrap">
          <div class="an-tabla-t">
            <b>{{ meta.nombre }} {{ meta.sumable ? 'anual' : 'promedio' }}{{ seccion !== 'conjunto' ? ` por ${seccion} y año` : ' por año' }}</b>
            <button type="button" class="btn btn-link btn-sm ml-auto" @click="exportarTabla"><i class="fas fa-file-csv"></i> CSV</button>
          </div>
          <div class="table-responsive">
            <table class="table table-sm an-tabla">
              <thead>
                <tr>
                  <th>{{ seccion === 'zona' ? 'Zona' : (seccion === 'estrato' ? 'Estrato' : '') }}</th>
                  <th v-for="a in aniosVer" :key="a" class="text-right">{{ a }}</th>
                  <th class="text-right">Promedio</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="f in tabla" :key="f.clave" :class="{ 'is-total': f.total }">
                  <td><i class="an-dot-s" :style="{ background: f.color }"></i>{{ f.nombre }}</td>
                  <td v-for="c in f.celdas" :key="c.anio" class="text-right" :style="{ background: fondoDif(c.dif) }" :title="c.n ? `${c.n} estaciones` : ''">
                    <template v-if="c.valor !== null">
                      {{ num(c.valor, meta.dec) }}
                      <small v-if="c.dif !== null">{{ signo(c.dif) }}</small>
                    </template>
                    <span v-else class="an-muted">—</span>
                  </td>
                  <td class="text-right"><b>{{ num(f.promedio, meta.dec) }}</b></td>
                </tr>
              </tbody>
            </table>
          </div>
          <p class="an-leyenda">
            Debajo de cada valor: diferencia con el promedio de la misma fila.
            <span class="an-sw" :style="{ background: fondoDif(calidoArriba ? 99 : -99) }"></span> {{ calidoArriba ? 'mas alto' : 'mas seco' }}
            <span class="an-sw" :style="{ background: fondoDif(calidoArriba ? -99 : 99) }"></span> {{ calidoArriba ? 'mas bajo' : 'mas humedo' }}
          </p>
        </div>
      </div>

      <!-- Por estacion -->
      <div class="an-card mt-3">
        <highcharts :options="chartEstaciones"></highcharts>
      </div>

      <p class="an-nota">
        <i class="fas fa-info-circle"></i>
        {{ meta.sumable ? 'Valores sumados' : 'Valores promediados' }} por {{ agrupar === 'mes' ? 'mes' : 'semana (bloques de 7 dias desde el 1 de enero)' }} en cada estacion y luego promediados entre las estaciones de cada grupo.
        <template v-if="variable === 'vpd'"> DPV (FAO-56): es − ea, con e°(Tmax), e°(Tmin) y la humedad relativa minima y maxima del dia.</template>
        <template v-if="variable === 'gdd'"> Grados dia = max(0, (Tmax + Tmin)/2 − {{ tbase }} °C).</template>
        La linea punteada es el promedio de los años elegidos. Haga clic en la leyenda de un grafico para ocultar o mostrar series.
      </p>
    </template>
  </div>
</template>

<script>
import { PALETA, COLOR_ESTRATO, GRIS, EXPORTAR } from './clima-util';

const ESTRATOS = ['ALTO', 'MEDIO', 'BAJO', 'LITORAL'];
const ZONAS = ['OESTE', 'CENTRO-OESTE', 'CENTRO', 'CENTRO-ESTE', 'ESTE', 'ESTE-ESTE'];
const MESES = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];
const TRAZOS = ['Solid', 'ShortDash', 'ShortDot', 'DashDot', 'LongDash', 'Dot', 'LongDashDot', 'ShortDashDot'];
const NOMBRE_TRAZO = ['continuo', 'guiones', 'puntos', 'guion-punto', 'guion largo', 'punteado', 'guion largo-punto', 'guion-punto corto'];
// Diferencia que se pinta con el color mas intenso en la matriz (en % para sumables, en la unidad para el resto).
const ESCALA_DIF = { tmed: 1.5, tmax: 1.5, tmin: 1.5, hr: 6, vpd: 0.3, radiacion: 2, viento: 3 };
const VARIABLES = [
  { id: 'lluvia', nombre: 'Precipitacion', unidad: 'mm', unidadAnual: 'mm/año', dec: 0, sumable: true },
  { id: 'radiacion', nombre: 'Radiacion solar', unidad: 'MJ/m²·dia', unidadAnual: 'MJ/m²·dia', dec: 1, sumable: false },
  { id: 'tmed', nombre: 'Temperatura media', unidad: '°C', unidadAnual: '°C', dec: 1, sumable: false },
  { id: 'tmax', nombre: 'Temperatura maxima', unidad: '°C', unidadAnual: '°C', dec: 1, sumable: false },
  { id: 'tmin', nombre: 'Temperatura minima', unidad: '°C', unidadAnual: '°C', dec: 1, sumable: false },
  { id: 'hr', nombre: 'Humedad relativa', unidad: '%', unidadAnual: '%', dec: 0, sumable: false },
  { id: 'vpd', nombre: 'Deficit de presion de vapor', unidad: 'kPa', unidadAnual: 'kPa', dec: 2, sumable: false },
  { id: 'gdd', nombre: 'Grados dia', unidad: '°C·dia', unidadAnual: '°C·dia/año', dec: 0, sumable: true },
  { id: 'eto', nombre: 'Evapotranspiracion (ETo)', unidad: 'mm', unidadAnual: 'mm/año', dec: 0, sumable: true },
  { id: 'viento', nombre: 'Viento', unidad: 'km/h', unidadAnual: 'km/h', dec: 1, sumable: false },
];

const media = (xs) => {
  let s = 0;
  let n = 0;
  xs.forEach((x) => { if (x !== null && x !== undefined) { s += x; n += 1; } });
  return n ? s / n : null;
};
const fmt = (v, d) => (v === null || v === undefined ? '—' : Number(v).toLocaleString('es-GT', { minimumFractionDigits: d, maximumFractionDigits: d }));

export default {
  name: 'ClimaAnalisis',
  props: {
    estaciones: { type: Array, default: () => [] },
  },
  data() {
    const y = new Date().getFullYear();
    return {
      variables: VARIABLES,
      variable: 'lluvia',
      tbase: 18,
      agrupar: 'semana',
      estratosSel: [...ESTRATOS, 'SIN ESTRATO'],
      // Zonas quitadas del filtro (las que se asignen despues entran por defecto).
      zonasFuera: [],
      aniosSel: [y - 4, y - 3, y - 2, y - 1, y],
      aniosTodos: Array.from({ length: y - 2009 + 1 }, (_, i) => 2009 + i),
      excluidas: [],
      verEstaciones: false,
      // Como se comparan los graficos: conjunto (todas), por estrato o por zona.
      seccion: 'estrato',
      vistaLinea: 'valores',
      panelesPor: 'grupo',
      mismaEscala: true,
      ejeBarras: 'anio',
      // Los datos por año se guardan en this.cache (no reactivo); cacheVer avisa cuando llegan.
      cacheVer: 0,
      cargando: 0,
      pendientes: [],
      error: null,
    };
  },
  computed: {
    meta() { return VARIABLES.find((v) => v.id === this.variable); },
    clave() { return this.variable === 'gdd' ? `gdd|${this.agrupar}|${this.tbase}` : `${this.variable}|${this.agrupar}`; },
    nPer() { return this.agrupar === 'mes' ? 12 : 52; },
    categorias() { return Array.from({ length: this.nPer }, (_, i) => (this.agrupar === 'mes' ? MESES[i] : i + 1)); },
    etiquetaPeriodo() { return this.agrupar === 'mes' ? 'Mes' : 'Semana'; },
    estratosTodos() { return [...ESTRATOS, 'SIN ESTRATO']; },
    // Solo las zonas que tienen estaciones (orden geografico; las desconocidas al final).
    zonasTodas() {
      const presentes = [...new Set(this.estaciones.map((s) => s.zona || 'SIN ZONA'))];
      return [...ZONAS.filter((z) => presentes.includes(z)), ...presentes.filter((z) => !ZONAS.includes(z))];
    },
    zonasSel() { return this.zonasTodas.filter((z) => !this.zonasFuera.includes(z)); },
    hayZonas() { return this.estaciones.some((s) => s.zona); },
    opcionesSeccion() {
      return [
        { id: 'conjunto', txt: 'Todas juntas', icono: 'fas fa-globe-americas', titulo: 'Promedio de todas las estaciones del filtro' },
        { id: 'estrato', txt: 'Estrato', icono: 'fas fa-mountain', titulo: 'Separar los graficos por estrato' },
        { id: 'zona', txt: 'Zona', icono: 'fas fa-map-marked-alt', off: !this.hayZonas, titulo: this.hayZonas ? 'Separar los graficos por zona' : 'Ninguna estacion tiene zona asignada' },
      ];
    },
    estacionesFiltro() {
      return this.estaciones.filter((s) => this.estratosSel.includes(s.estrato || 'SIN ESTRATO')
        && (!this.hayZonas || this.zonasSel.includes(s.zona || 'SIN ZONA')));
    },
    estacionesSel() { return this.estacionesFiltro.filter((s) => !this.excluidas.includes(s.id)); },
    errorFiltro() {
      if (!this.estaciones.length) return null;
      if (!this.estacionesSel.length) return `Ninguna estacion cumple el filtro: elija al menos un estrato${this.hayZonas ? ' y una zona' : ''}.`;
      if (!this.aniosSel.length) return 'Elija al menos un año.';
      return null;
    },
    aniosOrden() { return this.aniosSel.slice().sort((a, b) => a - b); },
    // Años con datos ya cargados para la variable/periodo actual.
    aniosVer() {
      this.cacheVer; // eslint-disable-line no-unused-expressions
      const c = this.cache[this.clave] || {};
      return this.aniosOrden.filter((a) => c[a]);
    },
    listo() { return this.aniosVer.length > 0 && this.estacionesSel.length > 0; },
    aniosTexto() {
      const a = this.aniosVer;
      return a.length > 1 ? `${a[0]}–${a[a.length - 1]}` : String(a[0] || '');
    },
    grupos() {
      if (this.seccion === 'conjunto') return [{ clave: '*', nombre: 'Todas', color: '#1f5632', ids: this.estacionesSel.map((s) => s.id) }];
      const campo = this.seccion;
      const sin = campo === 'zona' ? 'SIN ZONA' : 'SIN ESTRATO';
      const orden = campo === 'zona' ? [...ZONAS, sin] : [...ESTRATOS, sin];
      const mapa = {};
      this.estacionesSel.forEach((s) => { const g = s[campo] || sin; (mapa[g] = mapa[g] || []).push(s.id); });
      const claves = [...orden.filter((g) => mapa[g]), ...Object.keys(mapa).filter((g) => !orden.includes(g))];
      return claves.map((g) => ({ clave: g, nombre: this.etiqueta(g), color: this.colorGrupo(campo, g), ids: mapa[g] }));
    },
    // Agregados: total (todas las estaciones del filtro) y por grupo, por año y promedio entre años.
    M() {
      if (!this.listo) return { total: null, grupos: [] };
      const calc = (ids) => {
        const porAnio = {};
        this.aniosVer.forEach((a) => { porAnio[a] = this.agregar(ids, a); });
        const prom = {
          serie: Array.from({ length: this.nPer }, (_, i) => media(this.aniosVer.map((a) => porAnio[a].serie[i]))),
          anual: media(this.aniosVer.map((a) => porAnio[a].anual)),
        };
        return { porAnio, prom };
      };
      const total = calc(this.estacionesSel.map((s) => s.id));
      const grupos = this.grupos.map((g) => {
        const r = calc(g.ids);
        return { ...g, ...r, difTotal: this.diferencia(r.prom.anual, total.prom.anual) };
      });
      return { total, grupos };
    },
    kpis() {
      const hoy = new Date();
      const diaHoy = Math.floor((hoy - new Date(hoy.getFullYear(), 0, 0)) / 86400000);
      return this.aniosVer.map((a) => {
        const x = this.M.total.porAnio[a];
        const diasAnio = a === hoy.getFullYear() ? diaHoy : (a % 4 === 0 ? 366 : 365);
        return {
          anio: a, valor: x.anual, n: x.n,
          cobertura: x.n ? Math.min(100, Math.round((1000 * x.dias) / (x.n * diasAnio)) / 10) : 0,
          dif: this.aniosVer.length > 1 ? this.diferencia(x.anual, this.M.total.prom.anual) : null,
        };
      });
    },
    vistasLinea() {
      return [
        { id: 'valores', txt: this.agrupar === 'mes' ? 'Mensual' : 'Semanal' },
        ...(this.meta.sumable ? [{ id: 'acumulada', txt: 'Acumulada' }] : []),
        { id: 'diferencia', txt: 'Diferencia vs promedio' },
      ];
    },
    nombreVista() {
      return { valores: this.agrupar === 'mes' ? 'mensual' : 'semanal', acumulada: 'acumulada', diferencia: 'diferencia con el promedio' }[this.vistaLinea];
    },
    chartsLinea() {
      const v = this.vistaLinea;
      const nombre = this.meta.nombre;
      const t = (serie, base) => this.transformar(serie, base, v);
      const promLinea = (prom) => (v === 'diferencia' ? [] : [{ name: `Promedio ${this.aniosTexto}`, data: t(prom.serie, prom.serie), color: GRIS, dashStyle: 'ShortDash', lineWidth: 2 }]);
      const lineasAnios = (b) => [
        ...this.aniosVer.map((a) => ({ name: String(a), color: this.colorAnio(a), lineWidth: 2, data: t(b.porAnio[a].serie, b.prom.serie) })),
        ...promLinea(b.prom),
      ];

      if (this.seccion === 'conjunto') {
        return [{ key: 'total', op: this.linea(`${nombre} ${this.nombreVista} por año`, lineasAnios(this.M.total), { alto: 360, sub: `Todas las estaciones del filtro (${this.estacionesSel.length})` }) }];
      }
      const plural = this.seccion === 'zona' ? 'zonas' : 'estratos';
      let charts;
      if (this.panelesPor === 'grupo') {
        charts = this.M.grupos.map((g) => ({
          key: `g-${g.clave}`,
          op: this.linea(`${g.nombre}: ${nombre.toLowerCase()} ${this.nombreVista}`, lineasAnios(g), { color: g.color, sub: `${this.seccion === 'zona' ? 'Zona' : 'Estrato'} · ${g.ids.length} estaciones · lineas = años` }),
        }));
      } else if (this.panelesPor === 'anio') {
        charts = this.aniosVer.map((a) => {
          const series = this.M.grupos.map((g) => ({ name: g.nombre, color: g.color, lineWidth: 2, data: t(g.porAnio[a].serie, g.prom.serie) }));
          if (v !== 'diferencia') series.push({ name: 'Todas', color: GRIS, dashStyle: 'ShortDash', lineWidth: 1.5, data: t(this.M.total.porAnio[a].serie, null) });
          return {
            key: `a-${a}`,
            op: this.linea(`${a}: ${nombre.toLowerCase()} ${this.nombreVista} por ${this.seccion}`, series, { color: this.colorAnio(a), sub: v === 'diferencia' ? `Cada ${this.seccion} contra su propio promedio ${this.aniosTexto}` : `lineas = ${plural}; punteada = todas las estaciones` }),
          };
        });
      } else {
        const series = [];
        this.M.grupos.forEach((g) => {
          this.aniosVer.forEach((a, i) => {
            series.push({ name: this.aniosVer.length > 1 ? `${g.nombre} · ${a}` : g.nombre, color: g.color, dashStyle: TRAZOS[i % TRAZOS.length], lineWidth: 2, data: t(g.porAnio[a].serie, g.prom.serie) });
          });
        });
        const sub = this.aniosVer.length > 1 ? `Color = ${this.seccion}; trazo = año (${this.aniosVer.map((a, i) => `${a}: ${NOMBRE_TRAZO[i % 8]}`).join(', ')})` : '';
        return [{ key: 'uno', op: this.linea(`${nombre} ${this.nombreVista} por ${this.seccion} y año`, series, { alto: 420, sub }) }];
      }
      // Misma escala: el mismo eje Y en todos los paneles para comparar a simple vista.
      if (this.mismaEscala && charts.length > 1) {
        const vals = charts.flatMap((c) => c.op.series.flatMap((s) => s.data)).filter((x) => x !== null && x !== undefined);
        if (vals.length) {
          const max = Math.max(...vals);
          const min = Math.min(0, ...vals);
          charts.forEach((c) => { c.op.yAxis.max = max; c.op.yAxis.min = min; });
        }
      }
      return charts;
    },
    chartBarras() {
      const um = this.meta.unidadAnual;
      const dec = this.meta.dec;
      let categorias;
      let series;
      let leyenda = true;
      if (this.seccion === 'conjunto') {
        categorias = this.aniosVer.map(String);
        series = [{ name: 'Todas', colorByPoint: true, data: this.aniosVer.map((a) => ({ y: this.M.total.porAnio[a].anual, n: this.M.total.porAnio[a].n, color: this.colorAnio(a) })) }];
        leyenda = false;
      } else if (this.ejeBarras === 'anio') {
        categorias = this.aniosVer.map(String);
        series = this.M.grupos.map((g) => ({ name: g.nombre, color: g.color, data: this.aniosVer.map((a) => ({ y: g.porAnio[a].anual, n: g.porAnio[a].n })) }));
      } else {
        categorias = this.M.grupos.map((g) => g.nombre);
        series = this.aniosVer.map((a) => ({ name: String(a), color: this.colorAnio(a), data: this.M.grupos.map((g) => ({ y: g.porAnio[a].anual, n: g.porAnio[a].n })) }));
      }
      const prom = this.M.total.prom.anual;
      return {
        chart: { type: 'column', height: 360, style: { fontFamily: 'inherit' } },
        title: { text: `${this.meta.nombre} ${this.meta.sumable ? 'anual' : 'promedio'}${this.seccion === 'conjunto' ? ' por año' : ` por ${this.seccion} y año`}`, style: this.estiloTitulo },
        credits: { enabled: false }, exporting: EXPORTAR,
        xAxis: { categories: categorias, lineColor: '#CED2D5' },
        yAxis: {
          title: { text: um }, gridLineColor: '#edf1ec',
          plotLines: prom !== null ? [{ value: prom, color: GRIS, width: 1, dashStyle: 'ShortDash', zIndex: 4, label: { text: `Promedio todas ${fmt(prom, dec)}`, style: { color: GRIS, fontSize: '10px' } } }] : [],
        },
        tooltip: {
          shared: true, useHTML: true,
          pointFormatter() { return `<span style="color:${this.color}">●</span> ${this.series.name}: <b>${fmt(this.y, dec)}</b> ${um} <small>(${this.n} est.)</small><br>`; },
        },
        plotOptions: {
          column: {
            borderRadius: 3, borderWidth: 0, groupPadding: 0.1, pointPadding: 0.04,
            dataLabels: { enabled: series.length * categorias.length <= 16, format: `{y:.${dec}f}`, style: { fontWeight: '600', fontSize: '10px', textOutline: 'none', color: '#33402a' } },
          },
        },
        legend: { enabled: leyenda, itemStyle: { fontWeight: '600', fontSize: '11px' } },
        series,
      };
    },
    // Matriz: filas = grupos (+ fila de todas), columnas = años; la diferencia es contra el promedio de la fila.
    tabla() {
      const fila = (clave, nombre, color, b, total) => ({
        clave, nombre, color, total, promedio: b.prom.anual,
        celdas: this.aniosVer.map((a) => {
          const x = b.porAnio[a];
          return { anio: a, valor: x.anual, n: x.n, dif: this.aniosVer.length > 1 ? this.diferencia(x.anual, b.prom.anual) : null };
        }),
      });
      const filas = this.seccion === 'conjunto' ? [] : this.M.grupos.map((g) => fila(g.clave, g.nombre, g.color, g, false));
      filas.push(fila('*', 'Todas las estaciones', GRIS, this.M.total, true));
      return filas;
    },
    calidoArriba() { return !['lluvia', 'hr'].includes(this.variable); },
    chartEstaciones() {
      const campo = this.seccion === 'zona' ? 'zona' : 'estrato';
      const sin = campo === 'zona' ? 'SIN ZONA' : 'SIN ESTRATO';
      const c = this.cache[this.clave] || {};
      const est = this.estacionesSel
        .map((s) => ({ s, v: media(this.aniosVer.map((a) => (c[a][s.id] ? c[a][s.id].a : null))) }))
        .filter((x) => x.v !== null)
        .sort((a, b) => b.v - a.v);
      const grupos = [...new Set(est.map((x) => x.s[campo] || sin))];
      const prom = this.M.total.prom.anual;
      const um = this.meta.unidadAnual;
      const dec = this.meta.dec;
      return {
        chart: { type: 'bar', height: Math.max(220, 24 * est.length + 100), style: { fontFamily: 'inherit' } },
        title: { text: `${this.meta.nombre} ${this.meta.sumable ? 'anual' : 'promedio'} por estacion (promedio ${this.aniosTexto})`, style: this.estiloTitulo },
        subtitle: { text: `Color por ${campo}`, style: { fontSize: '11px', color: '#6b7568' } },
        credits: { enabled: false }, exporting: EXPORTAR,
        xAxis: { categories: est.map((x) => x.s.nombre), lineColor: '#CED2D5' },
        yAxis: {
          title: { text: um }, gridLineColor: '#edf1ec',
          plotLines: prom !== null ? [{ value: prom, color: GRIS, width: 1, dashStyle: 'ShortDash', zIndex: 4, label: { text: `Promedio ${fmt(prom, dec)}`, style: { color: GRIS, fontSize: '10px' } } }] : [],
        },
        tooltip: { pointFormatter() { return `<b>${fmt(this.y, dec)}</b> ${um}<br>Estrato: ${this.estrato}${this.zona ? `<br>Zona: ${this.zona}` : ''}`; } },
        plotOptions: { bar: { grouping: false, borderRadius: 3, borderWidth: 0, pointPadding: 0.12, groupPadding: 0.04, dataLabels: { enabled: true, format: `{y:.${dec}f}`, style: { fontWeight: '600', textOutline: 'none', color: '#33402a' } } } },
        legend: { enabled: true, itemStyle: { fontWeight: '600', fontSize: '11px' } },
        series: [
          {
            name: this.meta.nombre, showInLegend: false,
            data: est.map((x) => ({ y: x.v, color: this.colorGrupo(campo, x.s[campo] || sin), estrato: x.s.estrato || 'Sin estrato', zona: x.s.zona })),
          },
          ...grupos.map((g) => ({ name: this.etiqueta(g), color: this.colorGrupo(campo, g), data: [], type: 'bar' })),
        ],
      };
    },
    estiloTitulo() { return { fontSize: '13px', fontWeight: '700', color: '#1f5632' }; },
  },
  watch: {
    clave() { this.programarCarga(); },
    aniosSel() { this.programarCarga(); },
    variable() {
      if (this.vistaLinea === 'acumulada' && !this.meta.sumable) this.vistaLinea = 'valores';
    },
    hayZonas(v) { if (!v && this.seccion === 'zona') this.seccion = 'estrato'; },
  },
  created() {
    this.cache = {};
    this.enCurso = {};
  },
  mounted() { this.cargar(); },
  beforeDestroy() { clearTimeout(this.temporizador); },
  methods: {
    programarCarga() {
      clearTimeout(this.temporizador);
      this.temporizador = setTimeout(() => this.cargar(), 250);
    },
    reintentar() { this.error = null; this.cargar(); },
    // Pide solo los años que faltan para la variable/periodo actual (todas las estaciones; el filtro es local).
    cargar() {
      const clave = this.clave;
      const c = this.cache[clave] || (this.cache[clave] = {});
      const faltan = this.aniosOrden.filter((a) => !c[a] && !this.enCurso[`${clave}|${a}`]);
      if (!faltan.length) return;
      faltan.forEach((a) => { this.enCurso[`${clave}|${a}`] = true; });
      this.cargando += 1;
      this.pendientes = faltan;
      window.axios.get('/investigacion/clima/analisis', { params: { anios: faltan, variable: this.variable, agrupar: this.agrupar, tbase: this.tbase } })
        .then(({ data }) => {
          faltan.forEach((a) => { c[a] = Object.freeze(data.anios[a] || {}); });
          this.error = null;
          this.cacheVer += 1;
        })
        .catch((err) => {
          const res = err.response;
          this.error = (res && res.data && (res.data.errors ? Object.values(res.data.errors).flat()[0] : res.data.message)) || 'No se pudieron cargar los datos.';
        })
        .finally(() => {
          faltan.forEach((a) => { delete this.enCurso[`${clave}|${a}`]; });
          this.cargando -= 1;
          if (!this.cargando) this.pendientes = [];
        });
    },
    // Promedio entre estaciones de un año: por periodo y anual.
    agregar(ids, a) {
      const d = this.cache[this.clave][a];
      const suma = new Array(this.nPer).fill(0);
      const cnt = new Array(this.nPer).fill(0);
      const anuales = [];
      let dias = 0;
      ids.forEach((id) => {
        const e = d[id];
        if (!e) return;
        e.p.forEach((v, i) => { if (v !== null) { suma[i] += v; cnt[i] += 1; } });
        anuales.push(e.a);
        dias += e.d;
      });
      return { serie: suma.map((s, i) => (cnt[i] ? s / cnt[i] : null)), anual: media(anuales), n: anuales.length, dias };
    },
    transformar(serie, base, vista) {
      if (vista === 'acumulada') return this.acumular(serie);
      if (vista === 'diferencia') return serie.map((v, i) => (v === null || !base || base[i] === null ? null : v - base[i]));
      return serie;
    },
    acumular(datos) {
      let s = 0;
      const ultimo = datos.reduce((u, v, i) => (v !== null ? i : u), -1);
      return datos.map((v, i) => (i > ultimo ? null : (s += v || 0)));
    },
    linea(titulo, series, { alto = 300, color = null, sub = '' } = {}) {
      return {
        chart: { type: 'line', height: alto, zoomType: 'x', style: { fontFamily: 'inherit' } },
        title: { text: titulo, style: { ...this.estiloTitulo, ...(color ? { color } : {}) } },
        subtitle: { text: sub, style: { fontSize: '11px', color: '#6b7568' } },
        credits: { enabled: false }, exporting: EXPORTAR,
        xAxis: { categories: this.categorias, title: { text: this.etiquetaPeriodo }, tickInterval: this.agrupar === 'mes' ? 1 : 4, lineColor: '#CED2D5', crosshair: true },
        yAxis: { title: { text: this.meta.unidad }, gridLineColor: '#edf1ec', plotLines: this.vistaLinea === 'diferencia' ? [{ value: 0, color: GRIS, width: 1 }] : [] },
        tooltip: { shared: true, valueDecimals: this.meta.dec, valueSuffix: ` ${this.meta.unidad}`, headerFormat: `<b>${this.etiquetaPeriodo} {point.key}</b><br>` },
        plotOptions: { series: { marker: { enabled: false, states: { hover: { enabled: true, radius: 4 } } }, connectNulls: false } },
        legend: { itemStyle: { fontWeight: '600', fontSize: '11px' } },
        series,
      };
    },
    colorAnio(a) { return PALETA[((a % 8) + 8) % 8]; },
    colorGrupo(campo, g) {
      if (campo === 'estrato') return COLOR_ESTRATO[g] || GRIS;
      if (g === 'SIN ZONA') return '#8a8f87';
      const i = ZONAS.indexOf(g);
      return PALETA[(i >= 0 ? i : ZONAS.length + this.zonasTodas.indexOf(g)) % PALETA.length];
    },
    etiqueta(g) { return { 'SIN ESTRATO': 'Sin estrato', 'SIN ZONA': 'Sin zona' }[g] || g; },
    // Sumables: diferencia en %; promedios (temperatura, HR...): diferencia en la unidad.
    diferencia(v, base) {
      if (v === null || v === undefined || base === null || base === undefined) return null;
      if (this.meta.sumable) return base ? (100 * (v - base)) / base : null;
      return v - base;
    },
    signo(d) {
      const dec = this.meta.sumable ? 0 : Math.max(1, this.meta.dec);
      const t = `${d >= 0 ? '+' : '−'}${fmt(Math.abs(d), dec)}`;
      return this.meta.sumable ? `${t} %` : `${t} ${this.meta.unidad}`;
    },
    // Lluvia y HR: arriba = mas humedo (azul). Resto: arriba = mas alto/calido (naranja).
    claseDif(d) { return (d >= 0) === this.calidoArriba ? 'is-calido' : 'is-humedo'; },
    fondoDif(d) {
      if (d === null || d === undefined) return '';
      const escala = this.meta.sumable ? 30 : (ESCALA_DIF[this.variable] || 2);
      const alfa = Math.min(1, Math.abs(d) / escala) * 0.42;
      const calido = (d >= 0) === this.calidoArriba;
      return calido ? `rgba(235, 104, 52, ${alfa.toFixed(3)})` : `rgba(42, 120, 214, ${alfa.toFixed(3)})`;
    },
    cuentaEstrato(e) { return this.estaciones.filter((s) => (s.estrato || 'SIN ESTRATO') === e).length; },
    cuentaZona(z) { return this.estaciones.filter((s) => (s.zona || 'SIN ZONA') === z).length; },
    alternar(lista, v) {
      const i = lista.indexOf(v);
      if (i >= 0) lista.splice(i, 1); else lista.push(v);
    },
    alternarAnio(a) {
      const i = this.aniosSel.indexOf(a);
      if (i >= 0) this.aniosSel.splice(i, 1);
      else if (this.aniosSel.length < 8) this.aniosSel.push(a);
      else this.$swal.fire({ toast: true, position: 'top-end', icon: 'info', title: 'Maximo 8 años', text: 'Quite un año para agregar otro.', timer: 2200, showConfirmButton: false });
    },
    exportarTabla() {
      const d = this.meta.dec;
      const n = (v) => (v === null || v === undefined ? '' : Number(v).toFixed(d).replace('.', ','));
      const cab = this.seccion === 'zona' ? 'Zona' : (this.seccion === 'estrato' ? 'Estrato' : 'Grupo');
      const filas = [
        [cab, ...this.aniosVer, 'Promedio', ...this.aniosVer.map((a) => `Dif. ${a}`), ...this.aniosVer.map((a) => `Estaciones ${a}`)].join(';'),
        ...this.tabla.map((f) => [
          f.nombre, ...f.celdas.map((c) => n(c.valor)), n(f.promedio),
          ...f.celdas.map((c) => (c.dif === null ? '' : c.dif.toFixed(this.meta.sumable ? 1 : 2).replace('.', ','))),
          ...f.celdas.map((c) => c.n),
        ].join(';')),
      ];
      const blob = new Blob([`﻿${this.meta.nombre} (${this.meta.unidadAnual})\n${filas.join('\n')}`], { type: 'text/csv;charset=utf-8' });
      const a = document.createElement('a');
      a.href = URL.createObjectURL(blob);
      a.download = `analisis-${this.variable}-${this.seccion}.csv`;
      a.click();
      setTimeout(() => URL.revokeObjectURL(a.href), 1000);
    },
    num(v, d) { return fmt(v, d); },
  },
};
</script>

<style scoped>
/* Controles */
.an-ctrl { display: flex; flex-direction: column; gap: 12px; padding: 12px 14px; border: 1px solid #e3e7e1; border-radius: 12px; background: #fff; }
.an-ctrl-top { display: flex; flex-wrap: wrap; gap: 10px 18px; align-items: flex-end; }
.an-f { display: flex; flex-direction: column; gap: 4px; }
.an-f > label { margin: 0; color: #1f5632; font-size: 11.5px; font-weight: 700; text-transform: uppercase; letter-spacing: .03em; }
.an-f > label small { color: #6b7568; font-weight: 500; text-transform: none; }
.an-f > label a { margin-left: 6px; font-size: 11px; text-transform: none; }
.an-tbase { width: 90px; }
.an-seg { display: inline-flex; flex-wrap: wrap; padding: 3px; border: 1px solid #e3e7e1; border-radius: 8px; background: #f3f5f1; }
.an-seg button { padding: 4px 12px; border: 0; border-radius: 6px; background: transparent; color: #5b6658; font-size: 12px; font-weight: 600; }
.an-seg button i { margin-right: 3px; }
.an-seg button small { opacity: .75; font-size: 10px; font-weight: 500; }
.an-seg button.is-on { background: #73BC25; color: #fff; }
.an-seg button:disabled { opacity: .45; cursor: not-allowed; }
.an-seg-lg button { padding: 5px 14px; font-size: 12.5px; }
.an-estado { margin-left: auto; align-self: center; color: #4f8a12; font-size: 12px; font-weight: 600; }
.an-estado i { margin-right: 4px; }
.an-estado.is-error { color: #b84d00; }
.an-f-est { flex: 1 1 100%; }

/* Paneles de Estratos / Zonas / Años */
.an-grupos { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1.25fr) minmax(0, 1.35fr); gap: 12px; }
.an-grupos.sin-zona { grid-template-columns: minmax(0, 1fr) minmax(0, 1.6fr); }
.an-panel { display: flex; flex-direction: column; gap: 9px; padding: 10px 12px 12px; border: 1px solid #e3e7e1; border-top: 3px solid #CED2D5; border-radius: 10px; background: #fafcf7; transition: border-color .15s ease, box-shadow .15s ease; }
.an-panel.is-activo { border-top-color: #73BC25; box-shadow: 0 0 0 1px #cfe6b4; }
.an-panel > header { display: flex; align-items: center; gap: 8px; }
.an-panel-t { color: #1f5632; font-size: 11.5px; font-weight: 700; letter-spacing: .03em; text-transform: uppercase; }
.an-panel-t i { margin-right: 3px; color: #73BC25; }
.an-opc { margin-left: 4px; color: #8a8f87; font-size: 10px; font-weight: 600; text-transform: none; letter-spacing: 0; }
.an-panel-nota { margin: 0; color: #7c868d; font-size: 11px; }
.an-cuenta { padding: 1px 7px; border-radius: 999px; background: #eef6e2; color: #3e6b14; font-size: 11px; font-weight: 700; font-variant-numeric: tabular-nums; }
.an-cuenta.is-lleno { background: #fff1e6; color: #b84d00; }
.an-acc { display: flex; gap: 2px; margin-left: auto; }
.an-acc button { padding: 1px 6px; border: 0; border-radius: 5px; background: transparent; color: #4f8a12; font-size: 11px; font-weight: 600; }
.an-acc button:hover { background: #eef6e2; color: #1f5632; }
.an-info { margin: 0; padding: 6px 10px; border-radius: 8px; background: #f3f5f1; color: #5b6658; font-size: 11.5px; }
.an-info i { margin-right: 4px; color: #73BC25; }

/* Chips: apagado = gris con aro de color; encendido = tinte de color con check */
.an-chips { display: flex; flex-wrap: wrap; gap: 6px; }
.an-chips button {
  --c: #73BC25;
  display: inline-flex; align-items: center; gap: 6px;
  padding: 4px 10px 4px 6px; border: 1px solid #CED2D5; border-radius: 999px; background: #fff; color: #6b7568; font-size: 12px; font-weight: 600; line-height: 1.2;
  transition: background-color .12s ease, border-color .12s ease, color .12s ease;
  user-select: none;
}
.an-chips button:hover { border-color: var(--c); color: #26331f; }
.an-chips button:focus-visible { outline: 2px solid rgba(115, 188, 37, .5); outline-offset: 1px; }
.an-chips button small { padding: 0 5px; border-radius: 999px; background: #f0f2f0; color: #7c868d; font-size: 10.5px; font-weight: 700; }
.an-chips button.is-on { border-color: var(--c); background: color-mix(in srgb, var(--c) 15%, #fff); color: #1e2a1a; }
.an-chips button.is-on small { background: #fff; color: #33402a; }
.an-dot { display: inline-flex; flex: none; align-items: center; justify-content: center; width: 15px; height: 15px; border: 2px solid var(--c); border-radius: 50%; background: #fff; }
.an-dot i { display: none; color: #fff; font-size: 8px; }
.an-chips button.is-on .an-dot { background: var(--c); }
.an-chips button.is-on .an-dot i { display: block; }
.an-anios { display: grid; grid-template-columns: repeat(auto-fill, minmax(70px, 1fr)); gap: 5px; }
.an-anios button { justify-content: flex-start; font-variant-numeric: tabular-nums; }
@media (max-width: 1199px) { .an-grupos, .an-grupos.sin-zona { grid-template-columns: 1fr 1fr; } .an-panel:last-child { grid-column: 1 / -1; } }
@media (max-width: 767px) { .an-grupos, .an-grupos.sin-zona { grid-template-columns: 1fr; } }
.an-est { display: grid; grid-template-columns: repeat(auto-fill, minmax(190px, 1fr)); gap: 2px 10px; max-height: 160px; overflow-y: auto; padding: 6px 8px; border: 1px solid #edf1ec; border-radius: 8px; font-size: 12px; }
.an-est label { margin: 0; font-weight: 400; }
.an-est small { color: #8a8f87; }

/* Estados */
.an-vacio { display: flex; flex-direction: column; align-items: center; gap: 6px; margin-top: 12px; padding: 40px 16px; border: 1px dashed #CED2D5; border-radius: 12px; color: #6b7568; font-size: 13px; text-align: center; }
.an-vacio > i { color: #CED2D5; font-size: 26px; }
.an-vacio.is-error { border-color: #ffd2b3; color: #b84d00; }

/* Tarjetas de resumen */
.an-resumen, .an-gres { display: grid; grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); gap: 8px; margin: 12px 0 0; }
.an-kpi, .an-gcard { display: flex; flex-direction: column; padding: 8px 12px; border: 1px solid #e3e7e1; border-left: 4px solid var(--c); border-radius: 10px; background: #fff; }
.an-gcard { background: color-mix(in srgb, var(--c) 6%, #fff); }
.an-kpi span, .an-gcard span { color: #6b7568; font-size: 12px; font-weight: 700; }
.an-gcard span { color: var(--c); }
.an-kpi strong, .an-gcard strong { color: #1e2a1a; font-size: 18px; font-variant-numeric: tabular-nums; }
.an-kpi strong small, .an-gcard strong small { color: #6b7568; font-size: 11px; font-weight: 500; }
.an-kpi > small, .an-gcard > small { color: #6b7568; font-size: 11px; }
.an-kpi > small.is-bajo { color: #b84d00; font-weight: 600; }
.an-kpi-dif { font-weight: 700; }
.is-calido { color: #b84d00 !important; }
.is-humedo { color: #1d63b8 !important; }

/* Tarjetas de graficos */
.an-card { margin-top: 12px; padding: 8px; border: 1px solid #e3e7e1; border-radius: 12px; background: #fff; }
.an-grid { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); gap: 12px; }
.an-grid > .an-card { margin-top: 0; }
.an-card-barra { display: flex; flex-wrap: wrap; align-items: center; gap: 6px 10px; padding: 2px 2px 8px; margin-bottom: 4px; border-bottom: 1px solid #f0f2ee; }
.an-card-lbl { color: #6b7568; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: .03em; }
.an-seg-xs { padding: 2px; }
.an-seg-xs button { padding: 2px 9px; font-size: 11.5px; }
.an-check { display: inline-flex; align-items: center; gap: 6px; margin: 0; color: #33402a; font-size: 11.5px; font-weight: 500; }
.an-paneles { display: grid; grid-template-columns: repeat(auto-fit, minmax(420px, 1fr)); gap: 8px 14px; }
@media (max-width: 991px) { .an-grid { grid-template-columns: 1fr; } .an-paneles { grid-template-columns: 1fr; } }

/* Matriz grupo x año */
.an-tabla-wrap { padding: 10px 12px; }
.an-tabla-t { display: flex; flex-wrap: wrap; align-items: baseline; gap: 4px 10px; margin-bottom: 6px; color: #1f5632; font-size: 13px; }
.an-tabla { margin: 0; font-size: 12.5px; font-variant-numeric: tabular-nums; }
.an-tabla th { border-top: 0; color: #1f5632; font-size: 11.5px; white-space: nowrap; }
.an-tabla td { white-space: nowrap; vertical-align: middle; }
.an-tabla td small { display: block; color: #4a5547; font-size: 10px; font-weight: 600; line-height: 1.1; }
.an-tabla tr.is-total td { border-top: 2px solid #dfe5db; font-weight: 700; }
.an-dot-s { display: inline-block; width: 9px; height: 9px; margin-right: 6px; border-radius: 50%; }
.an-muted { color: #b5bab2; }
.an-leyenda { margin: 6px 0 0; color: #6b7568; font-size: 11px; }
.an-sw { display: inline-block; width: 12px; height: 12px; margin: 0 3px 0 8px; border-radius: 3px; vertical-align: -2px; }
.an-nota { margin-top: 10px; color: #6b7568; font-size: 11.5px; }
</style>
