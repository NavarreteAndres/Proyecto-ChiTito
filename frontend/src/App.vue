<script setup>
import { ref, computed, onMounted, onBeforeUnmount } from 'vue'
import { api, control, operationLabel, localDate } from './api'
import Controls from './Controls.vue'
import PetsView from './PetsView.vue'
import FeedingHistory from './FeedingHistory.vue'
import SensorChart from './SensorChart.vue'
const apiError = ref('')
const device = ref(null), points = ref([]), history = ref({ data: [], current_page: 1, last_page: 1, total: 0 })
const range = ref('1'), customFrom = ref(''), customTo = ref(''), tab = ref('overview'), rangeError = ref(''), queryBusy = ref(false), chartMeta = ref(null)
let timer, tick = 0, generation = 0, disposed = false
const metrics = [
  {field:'gramos',label:'Alimento en el plato',unit:'kg',color:'#526b42'},
  {field:'nivel_pct',chart:'nivel_calibrado',label:'Alimento disponible',unit:'%',color:'#8d7b3d'}
]
const menu = {
  overview:'Vista general',pets:'Mascotas',dispense:'Servir croquetas',
  feeding:'Historial de alimentación',settings:'Configuración y calibración',history:'Historial de sensores'
}
const portions={small:'Porción pequeña',medium:'Media porción',full:'Porción completa'}
const authorized=ref(false), privateError=ref(''), summary=ref(null), operations=ref([])
const selectedPet=ref(null), chosen=ref('small'), portionEdit=ref({}), serving=ref(false), dispenseId=ref(null)
const servingResult=computed(()=>operations.value.find(row=>row.id===dispenseId.value))
const online=computed(()=>state.value==='online')
const gateBlock=computed(()=>{
  const sensors = latest.value?.sensores
  if (!online.value) return 'Dispensador desconectado.'
  if (sensors?.modo === 'error') return 'El dispensador se detuvo por un error.'
  if (sensors?.modo !== 'idle') return 'Dispensador ocupado.'
  if (!sensors?.servo_calibrated) return 'Guarda las posiciones de apertura y cierre de la compuerta.'
  if (sensors.estados?.gramos === 'pending') return 'Calibra la báscula para servir porciones en gramos.'
  if (sensors.estados?.gramos !== 'ok') return 'Báscula no disponible.'
  if (!sensors.estable) return 'Espera a que el peso del plato se estabilice.'
  if ((sensors.food_ready ?? sensors.habilitado) !== true) return 'Servicio de croquetas deshabilitado.'
  return ''
})
const gateReady=computed(()=>!gateBlock.value)
const pendingOperation=computed(()=>operations.value.some(row=>
  ['sent','running','uncertain'].includes(row.state) && Date.now()-Date.parse(row.created_at.replace(' ','T')+'Z')<45000))
async function refreshPrivate() {
  if (!authorized.value) return
  try {
    const [data,ops]=await Promise.all([control('pets/overview'),control('operations')])
    if (!authorized.value || disposed) return
    summary.value=data;operations.value=ops
  } catch (e) {
    if (e.status===403) clearAccess()
  }
}
const accessKey = 'chitito:private-access'
async function restoreAccess() {
  const current = new URL(window.location.href)
  const fragment = new URLSearchParams(current.hash.slice(1))
  let credential = fragment.get('acceso')
  if (credential !== null) {
    fragment.delete('acceso')
    current.hash = fragment.toString()
    window.history.replaceState(null, '', current)
  } else {
    try { credential=sessionStorage.getItem(accessKey) } catch {}
  }
  try {
    if (credential) {
      await control('browser-access',credential,'POST')
      try { sessionStorage.removeItem(accessKey) } catch {}
    }
    const data = await control('pets/overview')
    if (disposed) return
    authorized.value=true
    summary.value=data
    portionEdit.value={...(data.portions || {})}
    refreshPrivate()
  } catch {
    clearAccess()
    if (credential) privateError.value='No se pudo habilitar este navegador.'
  }
}
function clearAccess(){
  authorized.value=false
  summary.value=null
  operations.value=[]
  privateError.value=''
  dispenseId.value=null
  selectedPet.value=null
  portionEdit.value={}
}
async function lock(){
  try { await control('browser-access',undefined,'DELETE'); clearAccess() }
  catch { privateError.value='No se pudo cerrar el acceso. Inténtalo otra vez.' }
}
async function send(type,params) {
  const result=await control('operations',undefined,'POST',{type,params})
  refreshPrivate().catch(()=>{})
  return result
}
async function dispense() {
  if(!authorized.value || !gateReady.value || !summary.value?.portions?.[chosen.value] || serving.value || pendingOperation.value) return
  serving.value=true;privateError.value=''
  try{dispenseId.value=(await send('serve_food',{portion:chosen.value})).id}
  catch(e){privateError.value=e.message}
  finally{serving.value=false}
}
async function savePortions(){
  if (!authorized.value) return
  try{
    privateError.value=''
    const values=await control('pets/portions',undefined,'PUT',portionEdit.value)
    summary.value={...summary.value,portions:values}
  }catch(e){privateError.value=e.message}
}
function petHistory(id){selectedPet.value=id;tab.value='feeding'}
function navigate(key){if(key==='feeding')selectedPet.value=null;tab.value=key;privateError.value=''}
function reading(row, field) {
  if (!row) return 'Sin información'
  const status=row.sensores?.estados?.[field]
  if (!row.sensores || status==='pending') return 'Calibración pendiente'
  if (status !== 'ok') return status==='unavailable'?'Sensor no disponible':'Sin información'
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
    if (authorized.value) refreshPrivate()
    if (++tick % 5 === 0 && !queryBusy.value) await loadRange(history.value.current_page)
  } catch (e) { apiError.value = 'Sin conexión con la API. Se conservan las últimas lecturas.' }
}
async function loop() { await refresh(); if (!disposed) timer = setTimeout(loop, 3000) }
onMounted(() => { loop(); loadRange(); restoreAccess() })
onBeforeUnmount(() => { disposed = true; clearTimeout(timer); generation++ })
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
        <div :class="latest?.sensores?.estados?.[metric.field] === 'ok' ? 'metric-value' : 'sensor-message'">{{ reading(latest,metric.field) }}<small v-if="latest?.sensores?.estados?.[metric.field] === 'ok'">{{ metric.unit }}</small></div>
        <p v-if="detail(latest,metric.field)">{{ detail(latest,metric.field) }}</p>
        <div v-if="metric.unit === '%' && latest?.sensores?.estados?.[metric.field] === 'ok'" class="level-track" role="meter" :aria-label="metric.label" :aria-valuenow="latest[metric.field]" aria-valuemin="0" aria-valuemax="100"><span :style="{width:latest[metric.field]+'%'}"></span></div>
      </article></section>
      <section class="dispense-grid" aria-label="Actividad de las mascotas">
        <article class="metric-card controls-card"><h3>Última mascota identificada</h3>
          <p>{{ authorized ? summary?.identified?.nombre || 'Sin identificaciones' : 'Disponible con acceso de operador' }}</p>
          <p v-if="summary?.identified">{{ localDate(summary.identified.identified_at) }}</p>
        </article>
        <article class="metric-card controls-card"><h3>Último consumo estimado</h3>
          <p v-if="summary?.latest">{{ summary.latest.pet_name || 'Sin atribución' }} · {{ format(summary.latest.consumed_grams) }} g</p>
          <p v-else>{{ authorized ? 'Sin registros' : 'Disponible con acceso de operador' }}</p>
        </article>
      </section>
      <div class="range-picker overview-actions">
        <button class="primary" @click="navigate('dispense')">Servir croquetas</button>
        <button v-if="!authorized || summary?.pets===0" class="secondary" @click="navigate('pets')">Registrar la primera mascota</button>
      </div>
      </template>
      <section v-if="!['overview','history'].includes(tab)" class="operator-panel">
          <p v-if="authorized"><button class="secondary" @click="lock">Cerrar acceso en este navegador</button></p>
          <p v-else class="notice">Navegador sin permiso de control.</p>
          <PetsView v-if="tab==='pets' && authorized" :online="online" :status="latest?.sensores"
            :send="send" :operations="operations" :seconds="summary?.rfid_seconds || 30"
            @history="petHistory" @changed="refreshPrivate()" />
          <article v-if="tab==='pets' && !authorized" class="metric-card controls-card">
            <h2>Mascotas registradas</h2>
            <button class="primary" disabled>Registrar mascota</button>
          </article>
          <FeedingHistory v-if="tab==='feeding' && authorized" :initial-pet="selectedPet" />
          <article v-if="tab==='feeding' && !authorized" class="metric-card controls-card">
            <h2>Registros por mascota</h2>
            <button class="secondary" disabled>Consultar historial</button>
          </article>
          <Controls v-if="tab==='settings'" :online="online" :status="latest?.sensores" :send="send"
            :operations="operations" :read-only="!authorized" />
          <article v-if="tab==='settings'" class="metric-card controls-card">
            <h2>Tamaños de porción</h2>
            <form class="custom-range" @submit.prevent="savePortions">
              <label v-for="(text,key) in portions" :key="key">{{ text }} (g)
                <input v-model.number="portionEdit[key]" type="number" min="1" max="5000" required :disabled="!authorized">
              </label>
              <button class="primary" :disabled="!authorized">Guardar porciones</button>
            </form>
          </article>
          <article v-if="tab==='dispense'" class="metric-card controls-card">
            <h2>Porción adicional</h2>
            <fieldset class="portion-list">
              <legend>Tamaño</legend>
              <label v-for="(text,key) in portions" :key="key">
                <input v-model="chosen" type="radio" :value="key" name="portion">
                {{ text }} · {{ summary?.portions?.[key] ? summary.portions[key]+' g' : 'Sin configurar' }}
              </label>
            </fieldset>
            <p v-if="gateBlock">{{ gateBlock }}</p>
            <button class="primary" :disabled="!authorized || !gateReady || !summary?.portions?.[chosen] || serving || pendingOperation" @click="dispense">Servir croquetas</button>
            <progress v-if="latest?.sensores?.modo==='food'" :value="latest.sensores.progreso" max="100" aria-label="Dispensado"></progress>
            <p v-if="dispenseId" role="status">{{ servingResult ? operationLabel(servingResult) : 'Esperando confirmación' }}<template v-if="servingResult?.amount!=null"> · {{ format(servingResult.amount) }} g servidos</template></p>
          </article>
        <p v-if="privateError" class="notice warning" role="alert">{{ privateError }}</p>
      </section>
      <section v-if="['overview','history'].includes(tab)" class="data-section"><div class="section-heading"><div><h2>{{ tab === 'overview' ? 'La evolución de tus lecturas' : 'Mediciones almacenadas' }}</h2><p>{{ tab === 'overview' ? 'Promedios por intervalo · hora de Tijuana' : 'Lecturas originales · hora de Tijuana' }}</p></div><div class="range-picker"><label class="sr-only" for="range">Rango de fechas</label><select id="range" v-model="range" @change="range !== 'custom' && loadRange()"><option value="1">Última hora</option><option value="24">Últimas 24 horas</option><option value="168">Últimos 7 días</option><option value="custom">Rango personalizado</option></select><button class="secondary" @click="loadRange()" :disabled="queryBusy">{{ queryBusy ? 'Consultando…' : 'Actualizar' }}</button></div></div>
      <form v-if="range === 'custom'" class="custom-range" @submit.prevent="loadRange()"><label>Desde<input v-model="customFrom" type="datetime-local" required></label><label>Hasta<input v-model="customTo" type="datetime-local" required></label><button class="primary" :disabled="queryBusy">Aplicar rango</button><small>Se utiliza la zona horaria de este navegador.</small></form>
      <p v-if="rangeError" class="form-error" role="alert">{{ rangeError }}</p>
      <template v-if="tab === 'overview'"><div v-if="charts.length" class="charts-grid"><article v-for="metric in charts" :key="metric.field" class="chart-card"><h3>{{ metric.label }} <small>{{ metric.unit }}</small></h3><SensorChart :points="points" :field="metric.chart || metric.field" :label="metric.label" :unit="metric.unit" :color="metric.color" /></article></div><div v-else class="empty-state"><span>⌁</span><h3>Sin mediciones calibradas en este intervalo</h3><p>Prueba otro rango o espera la próxima comunicación del dispensador.</p></div><p v-if="chartMeta" class="aggregation-note">Cada punto resume {{ chartMeta.bucket_seconds }} segundos. Los valores originales se conservan en el historial.</p></template>
      <template v-else><div class="table-wrap"><table><thead><tr><th>Fecha y hora · Tijuana</th><th v-for="m in metrics" :key="m.field">{{ m.label }} {{ m.unit }}</th></tr></thead><tbody><tr v-for="row in history.data" :key="row.id"><td>{{ date(row.received_at) }}</td><td v-for="m in metrics" :key="m.field">{{ reading(row,m.field) }}</td></tr><tr v-if="!history.data.length"><td colspan="3" class="empty-row">No hay mediciones en este rango.</td></tr></tbody></table></div><div class="pagination"><span>{{ format(history.total) }} lecturas · Página {{ history.current_page }} de {{ history.last_page }}</span><div><button class="secondary" :disabled="queryBusy || history.current_page <= 1" @click="loadRange(history.current_page - 1)">Anterior</button><button class="secondary" :disabled="queryBusy || history.current_page >= history.last_page" @click="loadRange(history.current_page + 1)">Siguiente</button></div></div></template>
      </section>
      </main>
    </div>
  </div>
</template>
