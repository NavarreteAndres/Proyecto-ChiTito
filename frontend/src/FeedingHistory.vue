<script setup>
import { computed, onMounted, ref } from 'vue'
import { api, localDate } from './api'
import SensorChart from './SensorChart.vue'
const props=defineProps({initialPet:[Number,String]})
const period=ref('day'), pet=ref(props.initialPet || '')
const day=ref(new Intl.DateTimeFormat('sv-SE',{timeZone:'America/Tijuana'}).format(new Date()))
const data=ref(null),error=ref(''),busy=ref(false)
const identification={identified:'Identificada',ambiguous:'Ambigua',unidentified:'Sin identificar'}
const daily=computed(()=>data.value?.daily || [])
const points=computed(()=>{
  const totals=new Map()
  for(const row of daily.value) totals.set(row.day,(totals.get(row.day)||0)+Number(row.grams))
  return Array.from(totals,([date,grams])=>({received_at:date+'T12:00:00-08:00',grams}))
})
const comparison=computed(()=>{
  const totals=new Map()
  for(const row of daily.value) {
    const key=row.pet_id??row.identification
    const entry=totals.get(key)||{name:row.pet||identification[row.identification],grams:0}
    entry.grams+=Number(row.grams);totals.set(key,entry)
  }
  return Array.from(totals.values())
})
const maximum=computed(()=>Math.max(1,...comparison.value.map(row=>row.grams)))
const grams=value=>Number(value).toLocaleString('es-MX',{minimumFractionDigits:1,maximumFractionDigits:1})
const visitGrams=(value,row)=>`${Number(row.weight_estimated)===1 ? '≈ ' : ''}${grams(value)} g`
async function load(page=1){
 if(busy.value)return
 busy.value=true;error.value=''
 try{
  const q=new URLSearchParams({day:day.value,period:period.value,page})
  if(pet.value) q.set('pet_id',pet.value)
  data.value=await api('pets/history?'+q)
 }catch(e){error.value=e.message}
 finally{busy.value=false}
}
onMounted(()=>load())
</script>

<template>
  <section>
    <form class="custom-range" @submit.prevent="load()">
      <label>Fecha <input v-model="day" type="date" required></label>
      <label>Periodo <select v-model="period"><option value="day">Día</option><option value="week">Semana</option><option value="month">Mes</option></select></label>
      <label>Mascota <select v-model="pet"><option value="">Todas</option><option v-for="p in data?.pets || []" :key="p.id" :value="p.id">{{ p.nombre }}</option></select></label>
      <button class="primary" :disabled="busy">Consultar</button>
    </form>
    <p v-if="error" role="alert" class="notice warning">{{ error }}</p>
    <template v-if="data">
      <p><strong>{{ grams(data.total_grams) }} g estimados</strong> · {{ data.from }} a {{ data.to }} · hora de Tijuana</p>
      <p v-if="!daily.length">Sin registros de alimentación en este periodo.</p>
      <template v-else>
        <div class="dispense-grid">
          <article class="chart-card"><h3>Consumo estimado por día</h3><SensorChart :points="points" field="grams" label="Gramos por día" unit="g" date-only /></article>
          <article class="chart-card"><h3>Consumo estimado por mascota</h3>
            <div v-for="row in comparison" :key="row.name" class="comparison-row">
              <span>{{ row.name }}</span><meter :value="row.grams" :max="maximum" :aria-label="row.name"></meter><strong>{{ grams(row.grams) }} g</strong>
            </div>
          </article>
        </div>
        <h2>Totales diarios</h2>
        <div class="table-wrap"><table>
          <thead><tr><th>Día</th><th>Mascota</th><th>Visitas con consumo</th><th>Total estimado</th></tr></thead>
          <tbody><tr v-for="row in daily" :key="row.day+'-'+(row.pet_id||row.identification)">
            <td>{{ row.day }}</td><td>{{ row.pet || identification[row.identification] }}</td><td>{{ row.visits }}</td><td>{{ grams(row.grams) }} g</td>
          </tr></tbody>
        </table></div>
        <h2>Visitas</h2>
        <div class="table-wrap"><table>
          <thead><tr><th>Mascota</th><th>Inicio</th><th>Fin</th><th>Inicial</th><th>Final</th><th>Consumido estimado</th><th>Duración</th><th>Identificación</th></tr></thead>
          <tbody><tr v-for="row in data.records.data" :key="row.id">
            <td>{{ row.pet_name || '—' }}</td><td>{{ localDate(row.started_at) }}</td><td>{{ localDate(row.ended_at) }}</td>
            <td>{{ visitGrams(row.initial_grams,row) }}</td><td>{{ visitGrams(row.final_grams,row) }}</td><td>{{ visitGrams(row.consumed_grams,row) }}</td>
            <td>{{ row.duration_seconds }} s</td><td>{{ identification[row.identification] }}</td>
          </tr></tbody>
        </table></div>
        <div class="pagination"><span>Página {{ data.records.current_page }} de {{ data.records.last_page }}</span><div>
          <button class="secondary" :disabled="busy || data.records.current_page<=1" @click="load(data.records.current_page-1)">Anterior</button>
          <button class="secondary" :disabled="busy || data.records.current_page>=data.records.last_page" @click="load(data.records.current_page+1)">Siguiente</button>
        </div></div>
      </template>
    </template>
  </section>
</template>
