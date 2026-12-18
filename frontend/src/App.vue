<script setup>
import { ref, computed, onMounted, onBeforeUnmount } from 'vue'
import { api, operationLabel } from './api'
import Controls from './Controls.vue'
import PetsView from './PetsView.vue'
import FeedingHistory from './FeedingHistory.vue'
import SensorChart from './SensorChart.vue'
const apiError = ref('')
const device = ref(null), points = ref([]), history = ref({ data: [], current_page: 1, last_page: 1, total: 0 })
const range = ref('1'), customFrom = ref(''), customTo = ref(''), tab = ref('overview'), rangeError = ref(''), queryBusy = ref(false), chartMeta = ref(null)
let timer, feedingPetTimer, tick = 0, generation = 0, disposed = false
const metrics = [
  {field:'gramos',label:'Alimento en el plato',unit:'kg',color:'#526b42'},
  {field:'nivel_pct',chart:'nivel_calibrado',label:'Alimento disponible',unit:'%',color:'#8d7b3d'}
]
const menu = {
  overview:'Vista general',pets:'Mascotas',dispense:'Servir croquetas',
  feeding:'Historial de alimentación',settings:'Configuración y calibración',history:'Historial de sensores'
}
const operationError=ref(''), summary=ref(null), operations=ref([])
const selectedPet=ref(null), serving=ref(false), dispenseId=ref(null)
const zeroingWeight=ref(false), zeroError=ref('')
const servingResult=computed(()=>operations.value.find(row=>row.id===dispenseId.value))
const online=computed(()=>state.value==='online')
const gateBlock=computed(()=>{
  const sensors = latest.value?.sensores
  if (!online.value) return 'Dispensador desconectado.'
  if (sensors?.modo === 'error') return 'El dispensador se detuvo por un error.'
  if (sensors?.modo !== 'idle') return 'Dispensador ocupado.'
  if (typeof sensors.timed_food_ready !== 'boolean') return 'Actualiza el firmware para servir con un solo botón.'
  if (!sensors.timed_food_ready) return sensors.habilitado ? 'Termina el ajuste con BOOT antes de servir.' : 'Servicio de croquetas deshabilitado.'
  return ''
})
const gateReady=computed(()=>!gateBlock.value)
const pendingOperation=computed(()=>operations.value.some(row=>
  ['sent','running','uncertain'].includes(row.state) && Date.now()-Date.parse(row.created_at.replace(' ','T')+'Z')<45000))
async function refreshControls() {
  try {
    const [data,ops]=await Promise.all([api('pets/overview'),api('operations')])
    if (disposed) return
    summary.value=data;operations.value=ops
    clearTimeout(feedingPetTimer)
    if (data.feeding_pet) {
      feedingPetTimer=setTimeout(()=>{ summary.value.feeding_pet=null },data.feeding_pet.seconds_remaining*1000)
    }
  } catch {}
}
async function send(type,params) {
  const result=await api('operations','POST',{type,params})
  refreshControls()
  return result
}
async function dispense() {
  if(!gateReady.value || serving.value || pendingOperation.value) return
  serving.value=true;operationError.value=''
  try{dispenseId.value=(await send('serve_timed_food',{})).id}
  catch(e){operationError.value=e.message}
  finally{serving.value=false}
}
function petHistory(id){selectedPet.value=id;tab.value='feeding'}
function navigate(key){if(key==='feeding')selectedPet.value=null;tab.value=key;operationError.value=''}
function reading(row, field, weightUnit='kg') {
  if (!row) return 'Sin información'
  if (field==='gramos' && weightUnit==='g' && row.gramos_estimados!=null) return `≈ ${formatGrams.format(row.gramos_estimados)}`
  const status=row.sensores?.estados?.[field]
  if (!row.sensores || status==='pending') return 'Calibración pendiente'
  if (status !== 'ok') return status==='unavailable'?'Sensor no disponible':'Sin información'
  if (field==='gramos') return weightUnit==='kg' ? (row.gramos/1000).toFixed(3) : formatGrams.format(row.gramos)
  return format(row[field])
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
const estimatedGrams = computed(()=>latest.value?.gramos_estimados ?? null)
const uncalibratedSignal = computed(()=>online.value && latest.value?.sensores?.estados?.gramos==='pending' &&
  Number.isFinite(latest.value.peso_raw))
async function zeroEstimatedWeight() {
  if (!uncalibratedSignal.value || zeroingWeight.value) return
  zeroingWeight.value=true; zeroError.value=''
  try {
    await api('telemetry/weight-zero','POST')
    await refresh()
  } catch (e) { zeroError.value=e.message }
  finally { zeroingWeight.value=false }
}
const consumerHealthy = computed(() => !apiError.value && device.value?.consumer?.connected && Date.now() - Date.parse(device.value.consumer.heartbeat_at) < 30000)
const receiving = computed(() => consumerHealthy.value && state.value === 'online')
const format = v => v === null || v === undefined ? '—' : Number(v).toLocaleString('es-MX', { maximumFractionDigits: 2 })
const formatGrams = new Intl.NumberFormat('es-MX',{minimumFractionDigits:1,maximumFractionDigits:1})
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
    points.value = chart.data.map(point => {
      const grams=point.gramos ?? point.gramos_estimados
      return {...point, gramos: grams == null ? null : grams/1000, weightEstimated: point.gramos == null && grams != null}
    }); chartMeta.value = chart.meta; history.value = rows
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
async function loop() { await Promise.all([refresh(), refreshControls()]); if (!disposed) timer = setTimeout(loop, 3000) }
onMounted(() => { loop(); loadRange() })
onBeforeUnmount(() => { disposed = true; clearTimeout(timer); clearTimeout(feedingPetTimer); generation++ })
</script>
<template>
  <div class="app-layout">
    <aside class="sidebar"><div class="brand"><span class="brand-mark">ct</span><span>ChiTito<small>SMART DISPENSER</small></span></div><div class="nav-caption">MI DISPENSADOR</div><nav aria-label="Navegación">
      <button v-for="(label,key) in menu" :key="key" :class="{active:tab===key}" @click="navigate(key)">{{ label }}</button>
    </nav></aside>
    <div class="main-area">
      <main class="content"><div class="page-heading"><div><span class="eyebrow">CHITITO</span><h1>{{ menu[tab] }}</h1></div><span class="poll-indicator"><i :class="{ live: receiving }"></i>{{ receiving ? 'Recepción activa' : consumerHealthy ? 'Esperando mediciones' : 'Recepción sin confirmar' }}</span></div>
      <p v-if="apiError" class="notice warning" role="alert">{{ apiError }}</p>
      <section class="connection-strip"><div><span class="status-dot" :class="state"></span><strong>{{ stateLabels[state] }}</strong><span class="device-name">Dispensador</span></div><div><small>ÚLTIMA ACTUALIZACIÓN</small><span>{{ date(device?.last_seen_at) }}</span></div></section>
      <p v-if="state !== 'online' && latest" class="notice">Estas son las últimas mediciones recibidas; ya no se consideran actuales.</p><p v-if="!latest" class="notice">Todavía no hay lecturas. Los valores aparecerán cuando el dispensador envíe mediciones.</p>
      <template v-if="tab === 'overview'">
      <section class="metric-grid"><article v-for="metric in metrics" :key="metric.field" class="metric-card">
        <div class="metric-label">{{ metric.label }}</div>
        <div v-if="metric.field === 'gramos' && estimatedGrams !== null" class="metric-value">≈ {{ formatGrams.format(estimatedGrams) }}<small>g</small></div>
        <div v-else :class="latest?.sensores?.estados?.[metric.field] === 'ok' ? 'metric-value' : 'sensor-message'">{{ reading(latest,metric.field) }}<small v-if="latest?.sensores?.estados?.[metric.field] === 'ok'">{{ metric.unit }}</small></div>
        <p v-if="detail(latest,metric.field)">{{ detail(latest,metric.field) }}</p>
        <p v-if="metric.field === 'gramos' && latest?.sensores?.estados?.gramos !== 'ok'">
          <button v-if="uncalibratedSignal" class="secondary" :disabled="zeroingWeight || latest.sensores.modo!=='idle'"
            @click="zeroEstimatedWeight">Calibrar báscula</button>
          <button v-else class="secondary" @click="navigate('settings')">Ver lectura de la báscula</button>
        </p>
        <p v-if="metric.field === 'gramos' && zeroError" class="form-error" role="alert">{{ zeroError }}</p>
        <div v-if="metric.unit === '%' && latest?.sensores?.estados?.[metric.field] === 'ok'" class="level-track" role="meter" :aria-label="metric.label" :aria-valuenow="latest[metric.field]" aria-valuemin="0" aria-valuemax="100"><span :style="{width:latest[metric.field]+'%'}"></span></div>
      </article></section>
      <section class="dispense-grid" aria-label="Actividad de las mascotas">
        <article class="metric-card controls-card">
          <div><h3>Mis mascotas</h3><p class="pet-consumption-caption">Consumo estimado en las últimas 24 horas</p></div>
          <ul v-if="summary?.consumption_24h?.length" class="pet-consumption-list">
            <li v-for="pet in summary.consumption_24h" :key="pet.id">
              <span>{{ pet.nombre }}</span><strong>{{ formatGrams.format(pet.grams) }} g</strong>
            </li>
          </ul>
          <p v-else>{{ summary?.consumption_24h ? 'Sin mascotas registradas.' : 'Sin información' }}</p>
        </article>
        <article class="metric-card controls-card"><h3>Mascota alimentándose</h3>
          <p class="feeding-pet" aria-live="polite">{{ summary?.feeding_pet?.nombre || 'Sin detección reciente' }}</p>
        </article>
        <article class="metric-card controls-card"><h3>Último consumo estimado</h3>
          <p v-if="summary?.latest">{{ summary.latest.pet_name || 'Sin atribución' }} · {{ formatGrams.format(summary.latest.consumed_grams) }} g</p>
          <p v-else>{{ summary ? 'Sin registros' : 'Sin información' }}</p>
        </article>
      </section>
      <div class="range-picker overview-actions">
        <button class="primary" @click="navigate('dispense')">Servir croquetas</button>
        <button v-if="summary?.pets===0" class="secondary" @click="navigate('pets')">Registrar la primera mascota</button>
      </div>
      </template>
      <section v-if="!['overview','history'].includes(tab)" class="operator-panel">
          <PetsView v-if="tab==='pets'" :online="online" :status="latest?.sensores"
            :send="send" :operations="operations" :seconds="summary?.rfid_seconds || 30"
            @history="petHistory" @changed="refreshControls()" />
          <FeedingHistory v-if="tab==='feeding'" :initial-pet="selectedPet" />
          <Controls v-if="tab==='settings'" :online="online" :measurement="latest" :status="latest?.sensores" :send="send"
            :operations="operations" />
          <article v-if="tab==='dispense'" class="metric-card controls-card">
            <p v-if="gateBlock">{{ gateBlock }}</p>
            <button class="primary" :disabled="!gateReady || serving || pendingOperation" @click="dispense">Servir croquetas</button>
            <p v-if="dispenseId" role="status">{{ servingResult ? operationLabel(servingResult) : 'Esperando confirmación' }}<template v-if="servingResult?.amount!=null"> · {{ formatGrams.format(servingResult.amount) }} g servidos</template></p>
          </article>
        <p v-if="operationError" class="notice warning" role="alert">{{ operationError }}</p>
      </section>
      <section v-if="['overview','history'].includes(tab)" class="data-section"><div class="section-heading"><div><h2>{{ tab === 'overview' ? 'La evolución de tus lecturas' : 'Mediciones almacenadas' }}</h2><p>{{ tab === 'overview' ? 'Promedios por intervalo · hora de Tijuana' : 'Lecturas originales · hora de Tijuana' }}</p></div><div class="range-picker"><label class="sr-only" for="range">Rango de fechas</label><select id="range" v-model="range" @change="range !== 'custom' && loadRange()"><option value="1">Última hora</option><option value="24">Últimas 24 horas</option><option value="168">Últimos 7 días</option><option value="custom">Rango personalizado</option></select><button class="secondary" @click="loadRange()" :disabled="queryBusy">{{ queryBusy ? 'Consultando…' : 'Actualizar' }}</button></div></div>
      <form v-if="range === 'custom'" class="custom-range" @submit.prevent="loadRange()"><label>Desde<input v-model="customFrom" type="datetime-local" required></label><label>Hasta<input v-model="customTo" type="datetime-local" required></label><button class="primary" :disabled="queryBusy">Aplicar rango</button><small>Se utiliza la zona horaria de este navegador.</small></form>
      <p v-if="rangeError" class="form-error" role="alert">{{ rangeError }}</p>
      <template v-if="tab === 'overview'"><div v-if="charts.length" class="charts-grid"><article v-for="metric in charts" :key="metric.field" class="chart-card"><h3>{{ metric.label }} <small>{{ metric.unit }}</small></h3><SensorChart :points="points" :field="metric.chart || metric.field" :label="metric.label" :unit="metric.unit" :color="metric.color" /></article></div><div v-else class="empty-state"><span>⌁</span><h3>Sin mediciones en este intervalo</h3><p>Prueba otro rango o espera la próxima comunicación del dispensador.</p></div><p v-if="chartMeta" class="aggregation-note">Cada punto resume {{ chartMeta.bucket_seconds }} segundos. Los valores originales se conservan en el historial.</p></template>
      <template v-else><div class="table-wrap"><table><thead><tr><th>Fecha y hora · Tijuana</th><th v-for="m in metrics" :key="m.field">{{ m.label }} {{ m.field==='gramos' ? 'g' : m.unit }}</th></tr></thead><tbody><tr v-for="row in history.data" :key="row.id"><td>{{ date(row.received_at) }}</td><td v-for="m in metrics" :key="m.field">{{ reading(row,m.field,'g') }}</td></tr><tr v-if="!history.data.length"><td colspan="3" class="empty-row">No hay mediciones en este rango.</td></tr></tbody></table></div><div class="pagination"><span>{{ format(history.total) }} lecturas · Página {{ history.current_page }} de {{ history.last_page }}</span><div><button class="secondary" :disabled="queryBusy || history.current_page <= 1" @click="loadRange(history.current_page - 1)">Anterior</button><button class="secondary" :disabled="queryBusy || history.current_page >= history.last_page" @click="loadRange(history.current_page + 1)">Siguiente</button></div></div></template>
      </section>
      </main>
    </div>
  </div>
</template>
