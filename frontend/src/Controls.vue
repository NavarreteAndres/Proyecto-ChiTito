<script setup>
import { ref, onBeforeUnmount, watch } from 'vue'
const props = defineProps({ online:Boolean, status:Object })
const token = ref(''), error = ref(''), rows = ref([]), busy = ref(false)
const action = ref('tare'), values = ref({}), amountKg = ref(0.05), amountMl = ref(50)
const items = {
  tare:['Tarar plato'], weight:['Calibrar báscula',['value','Masa conocida (g)']],
  empty:['Registrar tolva vacía'], full:['Registrar tolva llena'],
  stability:['Ajustar estabilidad de báscula',['value','Amplitud máxima observada (cuentas)']],
  thresholds:['Ajustar avisos',['value','Banda de cero (g)'],['low','Alimento bajo (%)']],
  tds:['Calibrar TDS',['value','Solución patrón (ppm)']],
  tds_limits:['Ajustar aviso TDS',['value','Límite inferior (ppm)'],['high','Límite superior (ppm)']],
  water_volume:['Registrar prueba de agua',['value','Volumen recogido (ml)']],
  food_servo:['Configurar servo de croquetas',['closed','Ángulo de cierre'],['opened','Ángulo de apertura'],
    ['travel','Tiempo de cierre (ms)'],['limit','Tiempo máximo (ms)'],['maximum','Ración máxima (g)'],
    ['no_flow','Tiempo sin aumento de peso (ms)'],['tolerance','Tolerancia (g)'],
    ['fine_at','Entrar en apertura fina a esta distancia de la meta (g, 0 para desactivar)'],['fine','Ángulo fino o -1']],
  water_servo:['Configurar servo de agua',['closed','Ángulo de cierre'],['opened','Ángulo de apertura'],
    ['travel','Tiempo de cierre (ms)'],['limit','Tiempo máximo (ms)'],['maximum','Volumen máximo (ml)']],
  pump:['Configurar recirculación',['enabled','Activar recirculación'],['on','Encendida (ms)'],
    ['wait','Pausa entre ciclos (ms)'],['max','Tiempo máximo (ms)']]
}
const reasonsForServing = kind => {
  if (!props.online) return 'Dispensador desconectado.'
  if (kind === 'food' && props.status?.estados?.gramos !== 'ok') return 'Calibra la báscula para servir por peso.'
  if (kind === 'water' && props.status?.agua !== 'enough') return props.status?.agua === 'low'
    ? 'El nivel de agua es bajo.' : 'Falta verificar el sensor de nivel de agua.'
  if (!props.status?.habilitado) return 'Actuador deshabilitado en el dispensador.'
  if (props.status?.modo !== 'idle') return 'El dispensador está ocupado.'
  return token.value ? '' : 'Se requiere la credencial de operador.'
}
const states={sent:'Enviada, esperando confirmación',running:'En ejecución',done:'Confirmada',failed:'Error',rejected:'Rechazada',uncertain:'Entrega sin confirmar'}
const modes={idle:'En espera',food:'Sirviendo croquetas',water:'Sirviendo agua',pump:'Bomba encendida',closing_food:'Cerrando croquetas',closing_water:'Cerrando agua',error:'Operación interrumpida'}
const reasons={expired:'Orden vencida',busy:'Hay otra operación activa',sensor_interlock:'Sensor o nivel de agua no apto',
  actuator_not_ready:'Actuador deshabilitado o sin configurar',amount_out_of_range:'Cantidad fuera de rango',
  invalid_or_unstable:'Lectura inestable o referencia inválida',no_food_flow:'La báscula no detectó aumento de peso',
  food_interlock:'Límite de tiempo o error en la báscula',water_interlock:'Nivel de agua insuficiente o parada local',
  unstable_final_weight:'Peso final inestable',outside_tolerance:'Ración fuera de tolerancia',
  water_calibration_or_limit:'Calibración de agua pendiente o tiempo fuera de rango'}
let timer, generation=0
async function call(method, payload) {
  const response=await fetch('/api/operations',{
    method,headers:{Accept:'application/json',Authorization:'Bearer '+token.value,'Content-Type':'application/json'},
    body:payload?JSON.stringify(payload):undefined,signal:AbortSignal.timeout(12000)
  })
  const data=await response.json()
  if(!response.ok) throw new Error(response.status===403?'Credencial de operador no válida o controles deshabilitados.':data.message)
  return data
}
async function refresh() {
  const current=generation
  if(!token.value) return
  try {const result=await call('GET');if(current===generation) rows.value=result}
  catch(e){if(current===generation) error.value=e.message}
}
async function submit(type, params) {
  if (!token.value || !props.online || busy.value) return
  if (type === 'serve_food' && reasonsForServing('food')) return
  if (type === 'serve_water' && reasonsForServing('water')) return
  busy.value=true;error.value=''
  try {await call('POST',{type,params});await refresh()}
  catch(e){error.value=e.message}
  finally{busy.value=false}
}
function settings() {
  const params={...values.value}
  if(action.value==='pump') params.enabled=!!params.enabled
  submit(action.value,params)
}
watch(action,()=>{values.value={}})
watch(token,()=>{generation++;rows.value=[];error.value='';clearInterval(timer)
  if(token.value){refresh();timer=setInterval(refresh,3000)}
})
onBeforeUnmount(()=>{generation++;clearInterval(timer)})
function label(row) {
  if((row.state==='sent'||row.state==='running') && Date.now()-Date.parse(row.expires_at.replace(' ','T')+'Z')>30000)
    return 'Resultado sin confirmar'
  return states[row.state]
}
</script>

<template>
  <section class="operator-panel">
    <h2>Controles del dispensador</h2>
    <p>{{ !online ? 'Dispositivo desconectado' : modes[status?.modo] || 'Sin información' }} · {{ online && status?.habilitado ? 'Actuadores habilitados' : 'Actuadores deshabilitados' }}</p>
    <progress v-if="online && status?.progreso != null" :value="status.progreso" max="100" aria-label="Progreso de la operación"></progress>
    <form class="custom-range" @submit.prevent="refresh">
      <label>Credencial de operador <input v-model.lazy.trim="token" type="password" autocomplete="off"></label>
      <button type="submit" class="secondary">Consultar operaciones</button>
    </form>
    <p v-if="error" role="alert" class="notice warning">{{ error }}</p>
    <div class="metric-grid">
        <form class="metric-card controls-card" @submit.prevent="submit('serve_food',{value:amountKg*1000})">
          <h3>Servir croquetas</h3>
          <div class="range-picker"><button v-for="n in [0.05,0.1,0.2]" :key="n" type="button" class="secondary" @click="amountKg=n">{{ n.toFixed(3) }} kg</button></div>
          <label>Cantidad (kg) <input v-model.number="amountKg" required type="number" min="0.001" max="5" step="0.001"></label>
          <p v-if="reasonsForServing('food')">{{ reasonsForServing('food') }}</p>
          <button class="primary" :disabled="busy || !!reasonsForServing('food')">Servir croquetas</button>
        </form>
        <form class="metric-card controls-card" @submit.prevent="submit('serve_water',{value:amountMl})">
          <h3>Servir agua</h3>
          <div class="range-picker"><button v-for="n in [50,100,200]" :key="n" type="button" class="secondary" @click="amountMl=n">{{ n }} ml</button></div>
          <label>Volumen estimado (ml) <input v-model.number="amountMl" required type="number" min="1" max="5000" step="1"></label>
          <p v-if="reasonsForServing('water')">{{ reasonsForServing('water') }}</p>
          <button class="primary" :disabled="busy || !!reasonsForServing('water')">Servir agua</button>
        </form>
        <form class="metric-card controls-card" @submit.prevent="settings">
          <h3>Calibración y ajustes</h3>
          <label>Acción <select v-model="action"><option v-for="(entry,key) in items" :key="key" :value="key">{{ entry[0] }}</option></select></label>
          <label v-for="[key,title] in items[action].slice(1)" :key="key">{{ title }}
            <input v-if="key==='enabled'" v-model="values[key]" type="checkbox">
            <input v-else v-model.number="values[key]" type="number" step="any" required>
          </label>
          <p v-if="action==='tare'">Vacía el plato antes de tarar.</p>
          <p v-if="action==='water_volume'">Introduce el volumen medido en la última prueba local.</p>
          <button class="primary" :disabled="busy || !online || !token">{{ items[action][0] }}</button>
        </form>
      </div>
    <template v-if="token">
      <h3>Operaciones recientes</h3>
      <div v-if="rows.length" class="table-wrap"><table><thead><tr><th>Operación</th><th>Estado</th><th>Resultado</th></tr></thead>
        <tbody><tr v-for="row in rows" :key="row.id">
          <td>{{ items[row.type]?.[0] || (row.type==='serve_food'?'Servir croquetas':'Servir agua') }}</td>
          <td>{{ label(row) }}<span v-if="row.error"> · {{ reasons[row.error] || row.error }}</span></td>
          <td>{{ row.amount == null ? '—' : row.type==='serve_food' ? (row.amount/1000).toFixed(3)+' kg' : Math.round(row.amount)+' ml estimados' }}</td>
        </tr></tbody></table></div>
      <p v-else>Sin operaciones registradas.</p>
    </template>
  </section>
</template>
