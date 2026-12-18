export async function api(path) {
  const r = await fetch('/api/' + path, { headers: { Accept: 'application/json' }, signal: AbortSignal.timeout(12000) })
  const data = await r.json().catch(() => ({}))
  if (!r.ok) {
    const error = new Error(r.status === 429 ? 'Demasiados intentos. Espera un minuto.' : (Object.values(data.errors || {}).flat()[0] || data.message || 'No se pudo consultar el servidor.'))
    error.status = r.status
    throw error
  }
  return data
}
export async function control(path, token, method = 'GET', body) {
  const response = await fetch('/api/' + path, {
    method,
    headers: { Accept: 'application/json', ...(token ? {Authorization:'Bearer '+token} : {}),
      ...(body === undefined ? {} : {'Content-Type':'application/json'}) },
    body: body === undefined ? undefined : JSON.stringify(body),
    signal: AbortSignal.timeout(10000)
  })
  if (response.status === 204) return null
  const data = await response.json().catch(() => ({}))
  if (!response.ok) {
    const error = new Error(Object.values(data.errors || {}).flat()[0] || data.message || 'La solicitud no pudo completarse.')
    error.status = response.status
    throw error
  }
  return data
}
export const operationStates = {
  sent:'Enviada', running:'En curso', done:'Confirmada', failed:'Error',
  rejected:'Rechazada', uncertain:'Entrega sin confirmar'
}
const reasons = {
  invalid_or_unstable:'La lectura no está estable o la referencia es inválida.',
  invalid_servo:'Revisa los límites del servo y deshabilita el actuador.',
  gate_jog_interlock:'Falta habilitar la prueba local o el paso supera el límite.',
  actuator_not_ready:'Actuador deshabilitado o sin calibrar.',
  rfid_timeout:'No se recibió un llavero a tiempo.',
  multiple_tags:'Acerca un solo llavero.',
  rfid_unavailable:'Lector RFID no disponible.',
  outside_tolerance:'La porción quedó fuera de la tolerancia.',
  food_interlock:'El dispensado se detuvo por seguridad.',
  pet_near_plate:'Retira la mascota del área de la compuerta.',
  no_food_flow:'No se detectó caída de croquetas.',
  unstable_final_weight:'El peso final no se estabilizó.',
  sensor_interlock:'Báscula no disponible o inestable.',
  amount_out_of_range:'Cantidad fuera de los límites configurados.',
  settings_not_saved:'El ESP32 no pudo guardar el ajuste.'
}
export function operationLabel(row) {
  if (!row) return ''
  if (['sent','running'].includes(row.state) && Date.now() - Date.parse(row.expires_at.replace(' ','T')+'Z') > 125000)
    return 'Resultado sin confirmar'
  return [operationStates[row.state], reasons[row.error]].filter(Boolean).join(' · ')
}
export function localDate(value) {
  if (!value) return '—'
  const iso = value.includes('T') ? value : value.replace(' ','T') + 'Z'
  return new Date(iso).toLocaleString('es-MX',{timeZone:'America/Tijuana',dateStyle:'short',timeStyle:'short'})
}
