<script setup>
import { ref, computed, onMounted, onBeforeUnmount } from 'vue'
import { api } from './api'
import Controls from './Controls.vue'
import SensorChart from './SensorChart.vue'
const apiError = ref('')
const device = ref(null), points = ref([]), history = ref({ data: [], current_page: 1, last_page: 1, total: 0 })
const range = ref('1'), customFrom = ref(''), customTo = ref(''), tab = ref('overview'), rangeError = ref(''), queryBusy = ref(false), chartMeta = ref(null)
let timer, tick = 0, generation = 0, disposed = false
const metrics = [
  {field:'gramos',label:'Alimento en el plato',unit:'kg',color:'#526b42'},
  {field:'nivel_pct',chart:'nivel_calibrado',label:'Alimento disponible',unit:'%',color:'#8d7b3d'},
  {field:'agua',label:'Nivel de agua'},
  {field:'ppm',label:'Estado del agua (TDS)',unit:'ppm',color:'#3e7168'}
]
function waterIndicator(row, field) {
  const sensors = row?.sensores
  if (field === 'agua') {
    if (sensors?.agua === 'enough') return { text:'Nivel suficiente', tone:'good' }
    if (sensors?.agua === 'low') return { text:'Nivel bajo', tone:'bad' }
  }
  if (field !== 'ppm' || !sensors) return null
  if (sensors.tds_cambio === 'changed' || sensors.tds_estado === 'maintenance')
    return { text:'Revisar agua', tone:'bad' }
  if (sensors.tds_cambio === 'checking') return { text:'Verificando cambio' }
  if (sensors.tds_cambio === 'unavailable') return { text:'Sin comparación disponible' }
  if (sensors.tds_cambio === 'similar' || sensors.tds_estado === 'normal')
    return { text:'Agua en buen estado', tone:'good' }
  return null
}
const waterCards = computed(() => ({
  agua:waterIndicator(latest.value,'agua'),
  ppm:waterIndicator(latest.value,'ppm')
}))
function reading(row, field) {
  if (!row) return 'Sin información'
  if (field === 'agua') return waterIndicator(row,field)?.text || 'Sin información'
  if (!row.sensores) return ['gramos','nivel_pct'].includes(field) ? 'Sensor desconectado' : 'Sin información'
  const status = row.sensores.estados?.[field]
  if (field === 'ppm' && status !== 'ok' && waterIndicator(row,field))
    return waterIndicator(row,field).text
  if (status !== 'ok') return {pending:'Sensor desconectado',unavailable:'Sensor no disponible'}[status] || 'Sin información'
  return field === 'gramos' ? (row.gramos/1000).toFixed(3) : format(row[field])
}
function detail(row, field) {
  if (row?.sensores?.estados?.[field] !== 'ok') return ''
  if (field === 'nivel_pct') return row.nivel_pct === 0 ? 'Depósito vacío' : row.nivel_pct <= row.sensores.bajo_pct ? 'Nivel bajo' : 'Alimento suficiente'
  if (field === 'gramos') return row.gramos === 0 ? 'Plato vacío' : row.sensores.estable === false ? 'Lectura inestable' : ''
  return ''
}
const charts = computed(() => metrics.filter(m => m.unit && points.value.some(p => p[m.chart || m.field] != null)))
const latest = computed(() => device.value?.latest)
const stateLabels = { online: 'Conectado', offline: 'Desconectado', stale: 'Sin datos recientes', unknown: 'Sin información' }
const state = computed(() => apiError.value ? (latest.value ? 'stale' : 'unknown') : (device.value?.connection_state || 'unknown'))
const consumerHealthy = computed(() => !apiError.value && device.value?.consumer?.connected && Date.now() - Date.parse(device.value.consumer.heartbeat_at) < 30000)
const receiving = computed(() => consumerHealthy.value && state.value === 'online')
const format = v => v === null || v === undefined ? '—' : Number(v).toLocaleString('es-MX', { maximumFractionDigits: 2 })
const date = v => v ? new Intl.DateTimeFormat('es-MX', { timeZone: 'America/Tijuana', dateStyle: 'medium', timeStyle: 'medium' }).format(new Date(v)) : 'Sin comunicación registrada'
function bounds() {
  const to = range.value === 'custom' ? new Date(customTo.value) : new Date()
  const from = range.value === 'custom' ? new Date(customFrom.value) : new Date(to.getTime() - Number(range.value) * 3600000)
  if (!Number.isFinite(from.getTime()) || !Number.isFinite(to.getTime()) || from > to || to - from > 366 * 86400000) throw new Error('Selecciona un rango válido de hasta 366 días.')
  return new URLSearchParams({ from: from.toISOString().replace('.000Z', '+00:00').replace(/\.\d{3}Z$/, '+00:00'), to: to.toISOString().replace(/\.\d{3}Z$/, '+00:00') })
}
async function loadRange(page = 1) {
  const current = ++generation
  queryBusy.value = true
  rangeError.value = ''
  try {
    const q = bounds()
    const [chart, rows] = await Promise.all([api('telemetry/chart?' + q), api('telemetry/history?' + q + '&page=' + page)])
    if (current !== generation || disposed) return
    points.value = chart.data.map(point => ({...point, gramos: point.gramos == null ? null : point.gramos/1000})); chartMeta.value = chart.meta; history.value = rows
  } catch (e) { if (current === generation) rangeError.value = e.message }
  finally { if (current === generation) queryBusy.value = false }
}
async function refresh() {
  if (disposed) return
  try {
    const r = await api('device')
    if (disposed) return
    device.value = r.data; apiError.value = ''
    if (++tick % 5 === 0 && !queryBusy.value) await loadRange(history.value.current_page)
  } catch (e) { apiError.value = 'Sin conexión con la API. Se conservan las últimas lecturas.' }
}
async function loop() { await refresh(); if (!disposed) timer = setTimeout(loop, 3000) }
onMounted(() => { loop(); loadRange() })
onBeforeUnmount(() => { disposed = true; clearTimeout(timer); generation++ })
</script>
<template>
  <div class="app-layout">
    <aside class="sidebar"><div class="brand"><span class="brand-mark">ct</span><span>ChiTito<small>SMART DISPENSER</small></span></div><div class="nav-caption">MI DISPENSADOR</div><nav aria-label="Navegación"><button :class="{ active: tab === 'overview' }" @click="tab = 'overview'">◫ <span>Vista general</span></button><button :class="{ active: tab === 'history' }" @click="tab = 'history'">≡ <span>Historial de lecturas</span></button></nav></aside>
    <div class="main-area">
      <main class="content"><div class="page-heading"><div><span class="eyebrow">CHITITO</span><h1>{{ tab === 'overview' ? 'Tu dispensador, al día.' : 'Historial de lecturas' }}</h1><p>{{ tab === 'overview' ? 'Alimento y agua de tu mascota.' : 'Explora las mediciones almacenadas de tu dispensador.' }}</p></div><span class="poll-indicator"><i :class="{ live: receiving }"></i>{{ receiving ? 'Recepción activa' : consumerHealthy ? 'Esperando mediciones' : 'Recepción sin confirmar' }}</span></div>
      <p v-if="apiError" class="notice warning" role="alert">{{ apiError }}</p>
      <section class="connection-strip"><div><span class="status-dot" :class="state"></span><strong>{{ stateLabels[state] }}</strong><span class="device-name">Dispensador</span></div><div><small>ÚLTIMA ACTUALIZACIÓN</small><span>{{ date(device?.last_seen_at) }}</span></div></section>
      <p v-if="state !== 'online' && latest" class="notice">Estas son las últimas mediciones recibidas; ya no se consideran actuales.</p><p v-if="!latest" class="notice">Todavía no hay lecturas. Los valores aparecerán cuando el dispensador envíe mediciones.</p>
      <template v-if="tab === 'overview'"><section class="metric-grid"><article v-for="metric in metrics" :key="metric.field" class="metric-card">
        <div class="metric-label">{{ metric.label }}</div>
        <div v-if="waterCards[metric.field]" class="water-indicator" :class="state === 'online' && waterCards[metric.field].tone">
          <span v-if="state === 'online' && waterCards[metric.field].tone" class="water-mark" aria-hidden="true">{{ waterCards[metric.field].tone === 'good' ? '✓' : '✕' }}</span>
          <span>{{ waterCards[metric.field].text }}</span>
        </div>
        <p v-if="waterCards[metric.field] && metric.field === 'ppm' && latest?.sensores?.estados?.ppm === 'ok'" class="water-value">{{ format(latest.ppm) }} ppm</p>
        <div v-if="!waterCards[metric.field]" :class="latest?.sensores?.estados?.[metric.field] === 'ok' && metric.unit ? 'metric-value' : 'sensor-message'">{{ reading(latest,metric.field) }}<small v-if="latest?.sensores?.estados?.[metric.field] === 'ok' && metric.unit">{{ metric.unit }}</small></div>
        <p v-if="detail(latest,metric.field)">{{ detail(latest,metric.field) }}</p>
        <div v-if="metric.unit === '%' && latest?.sensores?.estados?.[metric.field] === 'ok'" class="level-track" role="meter" :aria-label="metric.label" :aria-valuenow="latest[metric.field]" aria-valuemin="0" aria-valuemax="100"><span :style="{width:latest[metric.field]+'%'}"></span></div>
      </article>
      </section>
      <section aria-label="Dispensado">
        <h2>Dispensado</h2>
        <div class="dispense-grid">
          <article class="metric-card controls-card">
            <h3>Croquetas</h3>
            <p class="water-indicator bad"><span class="water-mark" aria-hidden="true">✕</span>Motor desconectado</p>
            <label for="food-amount">Cantidad (g)</label>
            <input id="food-amount" type="number" inputmode="numeric" disabled>
            <button class="primary" type="button" disabled>Servir croquetas</button>
          </article>
          <article class="metric-card controls-card">
            <h3>Agua</h3>
            <p class="water-indicator bad"><span class="water-mark" aria-hidden="true">✕</span>Motor desconectado</p>
            <button class="primary" type="button" disabled>Servir agua</button>
          </article>
        </div>
      </section>
      <Controls :online="state === 'online'" :status="latest?.sensores" /></template>
      <section class="data-section"><div class="section-heading"><div><h2>{{ tab === 'overview' ? 'La evolución de tus lecturas' : 'Mediciones almacenadas' }}</h2><p>{{ tab === 'overview' ? 'Promedios por intervalo · hora de Tijuana' : 'Lecturas originales · hora de Tijuana' }}</p></div><div class="range-picker"><label class="sr-only" for="range">Rango de fechas</label><select id="range" v-model="range" @change="range !== 'custom' && loadRange()"><option value="1">Última hora</option><option value="24">Últimas 24 horas</option><option value="168">Últimos 7 días</option><option value="custom">Rango personalizado</option></select><button class="secondary" @click="loadRange()" :disabled="queryBusy">{{ queryBusy ? 'Consultando…' : 'Actualizar' }}</button></div></div>
      <form v-if="range === 'custom'" class="custom-range" @submit.prevent="loadRange()"><label>Desde<input v-model="customFrom" type="datetime-local" required></label><label>Hasta<input v-model="customTo" type="datetime-local" required></label><button class="primary" :disabled="queryBusy">Aplicar rango</button><small>Se utiliza la zona horaria de este navegador.</small></form>
      <p v-if="rangeError" class="form-error" role="alert">{{ rangeError }}</p>
      <template v-if="tab === 'overview'"><div v-if="charts.length" class="charts-grid"><article v-for="metric in charts" :key="metric.field" class="chart-card"><h3>{{ metric.label }} <small>{{ metric.unit }}</small></h3><SensorChart :points="points" :field="metric.chart || metric.field" :label="metric.label" :unit="metric.unit" :color="metric.color" /></article></div><div v-else class="empty-state"><span>⌁</span><h3>Sin mediciones calibradas en este intervalo</h3><p>Prueba otro rango o espera la próxima comunicación del dispensador.</p></div><p v-if="chartMeta" class="aggregation-note">Cada punto resume {{ chartMeta.bucket_seconds }} segundos. Los valores originales se conservan en el historial.</p></template>
      <template v-else><div class="table-wrap"><table><thead><tr><th>Fecha y hora · Tijuana</th><th v-for="m in metrics" :key="m.field">{{ m.label }} {{ m.unit }}</th></tr></thead><tbody><tr v-for="row in history.data" :key="row.id"><td>{{ date(row.received_at) }}</td><td v-for="m in metrics" :key="m.field">{{ reading(row,m.field) }}</td></tr><tr v-if="!history.data.length"><td colspan="5" class="empty-row">No hay mediciones en este rango.</td></tr></tbody></table></div><div class="pagination"><span>{{ format(history.total) }} lecturas · Página {{ history.current_page }} de {{ history.last_page }}</span><div><button class="secondary" :disabled="queryBusy || history.current_page <= 1" @click="loadRange(history.current_page - 1)">Anterior</button><button class="secondary" :disabled="queryBusy || history.current_page >= history.last_page" @click="loadRange(history.current_page + 1)">Siguiente</button></div></div></template>
      </section>
      </main>
    </div>
  </div>
</template>
