<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { api, operationLabel } from './api'
const props=defineProps({online:Boolean,status:Object,send:Function,operations:Array,seconds:Number})
const emit=defineEmits(['history','changed'])
const pets=ref([]), dialog=ref(null), name=ref(''), error=ref(''), busy=ref(false), editing=ref(null)
const enrollmentId=ref(null), target=ref(null), until=ref(0), clock=ref(Date.now())
const enrollment=computed(()=>props.operations.find(op=>op.id===enrollmentId.value))
const remaining=computed(()=>Math.max(0,Math.ceil((until.value-clock.value)/1000)))
watch(()=>enrollment.value?.state,state=>{
  if(state==='running'){clock.value=Date.now();until.value=clock.value+props.seconds*1000}
})
const detected=computed(()=>enrollment.value?.state==='done' && enrollment.value.tag_detected)
const alreadyLinked=computed(()=>detected.value && enrollment.value.tag_linked)
let timer
async function fetchPets(){pets.value=await api('pets')}
async function start(pet=null){
  if(busy.value) return
  target.value=pet;name.value='';error.value='';enrollmentId.value=null
  clock.value=Date.now(); until.value=clock.value+15*1000
  busy.value=true
  try { enrollmentId.value=(await props.send('rfid_enroll',{})).id }
  catch(e){error.value=e.message;until.value=0}
  finally{busy.value=false}
}
function register(pet=null){dialog.value.showModal();start(pet)}
async function save() {
  if(!detected.value || alreadyLinked.value || busy.value) return
  busy.value=true;error.value=''
  try {
    await api('pets','POST',{operation_id:enrollmentId.value,...(target.value?{pet_id:target.value.id}:{nombre:name.value})})
    dialog.value.close();await fetchPets();emit('changed')
  } catch(e){error.value=e.message}
  finally{busy.value=false}
}
async function mutate(path,method,data){
  try{error.value='';await api(path,method,data);editing.value=null;await fetchPets();emit('changed')}
  catch(e){error.value=e.message}
}
function rename(pet){editing.value={id:pet.id,nombre:pet.nombre}}
function remove(pet){
  if(window.confirm(`¿Eliminar a ${pet.nombre}? Se conservará su historial.`))
    mutate('pets/'+pet.id,'DELETE')
}
function unlink(pet,tag){
  if(window.confirm(`¿Desvincular el llavero de ${pet.nombre}?`))
    mutate(`pets/${pet.id}/tags/${tag.id}`,'DELETE')
}
onMounted(()=>{fetchPets().catch(e=>{error.value=e.message});timer=setInterval(()=>{clock.value=Date.now()},500)})
onBeforeUnmount(()=>clearInterval(timer))
</script>

<template>
  <section>
    <button class="primary" :disabled="!online || !status?.rfid_ready" @click="register()">Registrar mascota</button>
    <p v-if="!online || !status?.rfid_ready">Lector RFID no disponible.</p>
    <p v-if="error" role="alert" class="notice warning">{{ error }}</p>
    <p v-if="!pets.length">Aún no hay mascotas registradas.</p>
    <div v-else class="dispense-grid">
      <article v-for="pet in pets" :key="pet.id" class="metric-card controls-card">
        <h2>{{ pet.nombre }}</h2>
        <form v-if="editing?.id===pet.id" class="range-picker" @submit.prevent="mutate('pets/'+pet.id,'PATCH',{nombre:editing.nombre})">
          <label>Nombre <input v-model.trim="editing.nombre" maxlength="80" required></label>
          <button class="secondary">Guardar nombre</button>
        </form>
        <div v-for="(tag,index) in pet.tags" :key="tag.id" class="tag-entry">
          <span>Llavero {{ index + 1 }}</span><button class="secondary" @click="unlink(pet,tag)">Desvincular</button>
        </div>
        <div class="range-picker">
          <button class="secondary" :disabled="!online || !status?.rfid_ready" @click="register(pet)">Añadir llavero</button>
          <button class="secondary" @click="rename(pet)">Cambiar nombre</button>
          <button class="secondary" @click="emit('history',pet.id)">Ver historial</button>
          <button class="secondary" @click="remove(pet)">Eliminar</button>
        </div>
      </article>
    </div>
    <dialog ref="dialog" class="pet-dialog">
      <h2>{{ target ? 'Vincular llavero' : 'Registrar mascota' }}</h2>
      <p v-if="alreadyLinked" role="status">Este llavero ya está vinculado a una mascota. Retíralo y acerca otro.</p>
      <p v-else-if="detected" role="status">Llavero detectado.</p>
      <p v-else-if="remaining && !['failed','rejected','uncertain'].includes(enrollment?.state)" role="status">
        Acerca el llavero RFID al lector de ChiTito. <span v-if="enrollment?.state==='running'">{{ remaining }} s</span>
      </p>
      <p v-else role="status">{{ enrollment ? operationLabel(enrollment) : 'Sin lectura de llavero' }}</p>
      <p v-if="error" role="alert">{{ error }}</p>
      <form v-if="detected && !alreadyLinked" class="controls-card compact-form" @submit.prevent="save">
        <label v-if="!target">Nombre de la mascota <input v-model.trim="name" maxlength="80" required></label>
        <button class="primary" :disabled="busy">{{ target ? 'Vincular llavero' : 'Guardar mascota' }}</button>
      </form>
      <div class="range-picker">
        <button v-if="alreadyLinked || (!detected && (!remaining || ['failed','rejected','uncertain'].includes(enrollment?.state)))"
          class="secondary" :disabled="busy" @click="start(target)">{{ alreadyLinked ? 'Leer otro llavero' : 'Reintentar' }}</button>
        <button class="secondary" @click="dialog.close()">Cerrar</button>
      </div>
    </dialog>
  </section>
</template>
