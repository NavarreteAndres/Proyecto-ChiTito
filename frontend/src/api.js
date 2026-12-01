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
