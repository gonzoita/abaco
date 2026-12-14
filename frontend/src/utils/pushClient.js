// Notificaciones push en el navegador: suscripción con la clave VAPID del
// servidor (backend/api/push.php).
import { API_BASE } from '../config.js'
import { urlBase64ToUint8Array } from './push.js'

const headers = (token = localStorage.getItem('token')) => ({ 'Content-Type': 'application/json', Authorization: `Bearer ${token}` })

async function api(action, body, token) {
  const res = await fetch(`${API_BASE}/push.php${action ? '?action=' + action : ''}`, {
    method: action ? 'POST' : 'GET',
    headers: headers(token || undefined),
    body: body ? JSON.stringify(body) : undefined
  })
  const data = await res.json().catch(() => ({}))
  if (!res.ok) throw new Error(data.error || 'No se pudo completar.')
  return data
}

async function registration() {
  const reg = await navigator.serviceWorker.getRegistration()
  if (reg) return reg
  return navigator.serviceWorker.register('./sw.js')
}

export async function currentSubscription() {
  try {
    const reg = await navigator.serviceWorker.getRegistration()
    return reg ? await reg.pushManager.getSubscription() : null
  } catch (e) { return null }
}

// Estado en el servidor para este navegador: clave pública, suscrito y preferencias.
export async function pushStatus() {
  const sub = await currentSubscription()
  const q = sub ? '?endpoint=' + encodeURIComponent(sub.endpoint) : ''
  const res = await fetch(`${API_BASE}/push.php${q}`, { headers: headers() })
  const data = await res.json().catch(() => ({}))
  if (!res.ok) throw new Error(data.error || 'No se pudo consultar las notificaciones.')
  return { ...data, subscribed: !!(sub && data.subscribed) }
}

export async function enablePush(publicKey) {
  const perm = await Notification.requestPermission()
  if (perm !== 'granted') throw new Error(perm === 'denied'
    ? 'El navegador tiene bloqueadas las notificaciones de Ábaco. Actívalas en los permisos del sitio.'
    : 'No se dio permiso para mostrar notificaciones.')
  const reg = await registration()
  await navigator.serviceWorker.ready
  let sub = await reg.pushManager.getSubscription()
  const key = urlBase64ToUint8Array(publicKey)
  // Una suscripción con otra clave (p. ej. tras cambiar VAPID) no sirve.
  if (sub && sub.options && sub.options.applicationServerKey) {
    const old = new Uint8Array(sub.options.applicationServerKey)
    if (old.length !== key.length || old.some((b, i) => b !== key[i])) { await sub.unsubscribe(); sub = null }
  }
  if (!sub) sub = await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: key })
  await api('subscribe', sub.toJSON())
  return sub
}

export async function disablePush(token) {
  const sub = await currentSubscription()
  if (!sub) return
  try { await api('unsubscribe', { endpoint: sub.endpoint }, token) } catch (e) { /* igual se quita del navegador */ }
  await sub.unsubscribe().catch(() => {})
}

export const savePushPrefs = (prefs) => api('prefs', prefs)
export const sendTestPush = () => api('test', {})

// Al cerrar sesión: este dispositivo deja de recibir avisos de esa cuenta.
// Se llama antes de borrar el token: se toma aquí, de forma síncrona.
export async function unsubscribeOnLogout() {
  const token = localStorage.getItem('token')
  try {
    if (!token || !('serviceWorker' in navigator)) return
    await disablePush(token)
  } catch (e) {}
}
