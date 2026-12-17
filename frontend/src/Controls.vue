<script setup>
import { computed, onMounted, onBeforeUnmount, ref } from 'vue'
const props = defineProps({ online:Boolean, status:Object })
const items = {
  tare:['Ajustar peso de plato'],
  water_dry:['Registrar con nivel bajo'],
  water_wet:['Registrar con agua'],
  water_reference:['Registrar agua nueva'],
  weight:['Calibrar báscula',['value','Masa conocida (g)',1,5000]],
  stability:['Ajustar tolerancia de estabilidad',['value','Variación máxima (cuentas del sensor)',1,100000]],
  empty:['Registrar tolva vacía'],
  full:['Registrar tolva llena'],
  tds:['Calibrar TDS',['value','Solución patrón (ppm)',1,1000]],
  tds_limits:['Ajustar aviso TDS',['value','Límite inferior (ppm)',0,999],['high','Límite superior (ppm)',1,1000]]
}
const waterActions = ['water_dry','water_wet','water_reference']
const errors = {
  water_level_not_detected:'El sensor no detectó el estado indicado. Comprueba la altura del agua.',
  water_reference_unstable:'La señal de la sonda está inestable o falta verificar el nivel de agua.',
  actuator_interlock:'Deshabilita los actuadores antes de ajustar el agua.',
  invalid_or_unstable:'Lectura inestable o referencia inválida'
}
const labels={done:'Confirmada',running:'En curso',sent:'Esperando respuesta',failed:'Error',uncertain:'Entrega sin confirmar',rejected:'Rechazada'}
const full = ref(false), rows = ref([]), action = ref('weight'), values = ref({})
const error = ref(''), busy = ref(false)
const blocked = computed(() => !props.online || props.status?.habilitado !== false || props.status?.modo !== 'idle')
const latestTare = computed(() => rows.value.find(row => row.type === 'tare'))
let timer
async function request(body) {
  const r=await fetch('/api/calibration', {
    method: body ? 'POST' : 'GET',
    headers:{Accept:'application/json','Content-Type':'application/json'},
    body:body ? JSON.stringify(body) : undefined,
    signal:AbortSignal.timeout(10000)
  })
  const data=await r.json()
  if (r.status === 429) {
    const seconds = Number(r.headers.get('Retry-After'))
    throw new Error(seconds > 0 ? `Espera ${seconds} segundos antes de volver a intentar.` : 'Espera unos segundos antes de volver a intentar.')
  }
  if(!r.ok) throw new Error(Object.values(data.errors || {}).flat()[0] || data.message || 'No se pudo guardar el ajuste.')
  return data
}
async function refresh() {
  const data=await request()
  full.value=data.open
  rows.value=data.history
}
async function send(type, params) {
  if (blocked.value || busy.value) return
  if (type === 'tare' && !window.confirm('Comprueba que el plato esté vacío. ¿Ajustar el peso a cero?')) return
  busy.value=true
  error.value=''
  try { await request({type,params}); await refresh() }
  catch(e) { error.value=e.message }
  finally { busy.value=false }
}
function label(row) {
  if (row.state==='rejected' && errors[row.error]) return 'Rechazada: ' + errors[row.error]
  if (['sent','running'].includes(row.state) && Date.now()>Date.parse(row.expires_at.replace(' ','T')+'Z')+30000)
    return 'Resultado sin confirmar'
  return labels[row.state]
}
function time(s) {
  return new Date(s.replace(' ','T')+'Z').toLocaleString('es-MX',{timeZone:'America/Tijuana',dateStyle:'short',timeStyle:'short'})
}
onMounted(() => {
  refresh().catch(e=>{error.value=e.message})
  timer=setInterval(()=>refresh().catch(()=>{}),3000)
})
onBeforeUnmount(()=>clearInterval(timer))
</script>

<template>
  <section class="operator-panel" aria-label="Ajustes del dispensador">
    <h2>{{ full ? 'Calibración y ajustes' : 'Peso del plato' }}</h2>
    <p>Vacía el plato antes de ajustar el peso a cero.</p>
    <button class="primary" :disabled="blocked || busy" @click="send('tare',{})">Ajustar peso de plato</button>
    <p v-if="!blocked && status?.estable === false">La báscula aún detecta variaciones. Deja el plato quieto y comprueba que no roce la carcasa.</p>
    <p v-if="blocked">{{ online ? 'Deshabilita los actuadores para hacer ajustes.' : 'El dispensador está desconectado.' }}</p>
    <p v-if="error" role="alert" class="notice warning">{{ error }}</p>
    <p v-if="!full && latestTare" role="status">{{ label(latestTare) }}</p>
    <template v-if="full">
      <h3>Depósito de agua</h3>
      <p v-if="!status?.agua_prueba">Estos ajustes estarán disponibles cuando el ESP32 ejecute el nuevo firmware.</p>
      <template v-else>
        <p v-if="status.agua_prueba==='wet'">Con agua registrado. Ahora baja el agua por debajo del sensor.</p>
        <p v-else-if="status.agua_prueba==='dry'">Nivel bajo registrado. Ahora sube el agua por encima del sensor.</p>
        <p v-else-if="status.agua==='unknown'">Registra ambos niveles. Puedes empezar por el que tiene ahora el depósito.</p>
        <p v-else>Sensor de nivel verificado. Registra agua nueva cuando cambies el agua del depósito.</p>
        <div class="range-picker">
          <button class="secondary" :disabled="blocked || busy" @click="send('water_wet',{})">Registrar con agua</button>
          <button class="secondary" :disabled="blocked || busy" @click="send('water_dry',{})">Registrar con nivel bajo</button>
          <button class="secondary" :disabled="blocked || busy || status.agua!=='enough'"
            @click="send('water_reference',{})">Registrar agua nueva</button>
        </div>
      </template>
      <form class="custom-range" @submit.prevent="send(action,values)">
        <label>Calibración
          <select v-model="action" @change="values={}">
            <option v-for="(item,key) in items" v-show="key!=='tare' && !waterActions.includes(key)" :key="key" :value="key">{{ item[0] }}</option>
          </select>
        </label>
        <label v-for="[key,title,min,max] in items[action].slice(1)" :key="key">{{ title }}
          <input v-model.number="values[key]" type="number" step="any" :min="min" :max="max" required>
        </label>
        <button class="secondary" :disabled="blocked || busy">{{ items[action][0] }}</button>
      </form>
      <h3>Calibraciones recientes</h3>
      <div v-if="rows.length" class="table-wrap"><table>
        <thead><tr><th>Fecha y hora</th><th>Ajuste</th><th>Estado</th></tr></thead>
        <tbody><tr v-for="row in rows" :key="row.id">
          <td>{{ time(row.created_at) }}</td><td>{{ items[row.type][0] }}</td><td>{{ label(row) }}</td>
        </tr></tbody>
      </table></div>
    </template>
  </section>
</template>
