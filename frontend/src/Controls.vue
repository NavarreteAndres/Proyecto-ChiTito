<script setup>
import { computed, ref } from 'vue'
import { operationLabel } from './api'
const props = defineProps({ status:Object, online:Boolean, send:Function, operations:Array })
const fields = {
  weight:[['value','Masa conocida (g)']],
  thresholds:[['value','Banda de cero (g)'],['low','Aviso de alimento bajo (%)']],
  stability:[['value','Tolerancia de estabilidad (cuentas)']],
  food_servo:[['closed','Ángulo cerrado (°)'],['opened','Ángulo abierto (°)'],
    ['travel','Tiempo de cierre (ms)'],['limit','Duración máxima (ms)'],
    ['maximum','Límite de porción (g)'],['no_flow','Espera sin caída de alimento (ms)'],
    ['tolerance','Tolerancia de porción (g)'],['fine_at','Apertura fina a partir de (g)'],['fine','Ángulo fino (°)']]
}
const actions = {weight:'Calibrar báscula',empty:'Registrar tolva vacía',full:'Registrar tolva llena',
  thresholds:'Ajustar avisos y cero',stability:'Ajustar estabilidad'}
const action=ref('weight'), values=ref({}), servo=ref({fine_at:0,fine:-1}), error=ref(''), busy=ref(false), lastId=ref(null)
const result=computed(()=>props.operations.find(op=>op.id===lastId.value))
const blocked=computed(()=>!props.online || busy.value || props.status?.modo!=='idle')
async function submit(type,params) {
  if(blocked.value) return
  busy.value=true; error.value=''
  try { lastId.value=(await props.send(type,params)).id }
  catch(e){error.value=e.message}
  finally{busy.value=false}
}
function tare(){
  if(window.confirm('¿El plato está vacío y quieto?')) submit('tare',{})
}
</script>

<template>
  <section class="operator-panel">
    <div class="dispense-grid">
      <article class="metric-card controls-card">
        <h2>Báscula y tolva</h2>
        <button class="primary" :disabled="blocked" @click="tare">Tarar plato</button>
        <form class="controls-card compact-form" @submit.prevent="submit(action,values)">
          <label>Ajuste <select v-model="action" @change="values={}">
            <option v-for="(text,key) in actions" :key="key" :value="key">{{ text }}</option>
          </select></label>
          <label v-for="[key,label] in fields[action] || []" :key="key">{{ label }}
            <input v-model.number="values[key]" type="number" step="any" required>
          </label>
          <button class="secondary" :disabled="blocked">{{ actions[action] }}</button>
        </form>
      </article>
      <article class="metric-card controls-card">
        <h2>Calibración de compuerta</h2>
        <p>Prueba supervisada con la tolva vacía y la cremallera desacoplada.</p>
        <p>Ángulo de prueba: {{ status?.gate_angle ?? 'Sin referencia local' }}</p>
        <div class="range-picker">
          <button class="secondary" :disabled="blocked || !status?.habilitado || status?.gate_angle == null" @click="submit('gate_jog',{value:-2})">−2°</button>
          <button class="secondary" :disabled="blocked || !status?.habilitado || status?.gate_angle == null" @click="submit('gate_jog',{value:2})">+2°</button>
        </div>
        <form class="controls-card compact-form" @submit.prevent="submit('food_servo',servo)">
          <label v-for="[key,label] in fields.food_servo" :key="key">{{ label }}
            <input v-model.number="servo[key]" type="number" step="any" required>
          </label>
          <button class="secondary" :disabled="blocked || status?.habilitado !== false">Guardar posiciones verificadas</button>
        </form>
      </article>
    </div>
    <p v-if="error" class="notice warning" role="alert">{{ error }}</p>
    <p v-if="lastId" role="status">{{ result ? operationLabel(result) : 'Esperando confirmación' }}</p>
  </section>
</template>
