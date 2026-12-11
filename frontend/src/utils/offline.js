// Modo sin conexión.
//
// - Lecturas: cada GET exitoso a nuestro backend se guarda en IndexedDB. Si
//   luego no hay red, se responde con la última copia guardada (marcada con
//   la cabecera X-Offline-Cache) para que la app siga mostrando los datos.
// - Escrituras: un movimiento nuevo (POST a transactions.php) que no logra
//   salir queda en una cola local y se envía solo cuando vuelve la conexión.
//   Cada envío lleva una referencia única (X-Client-Ref) y el servidor no lo
//   registra dos veces aunque llegue repetido.
// - Lo demás (editar, borrar, IA, administración) necesita internet y falla
//   con un mensaje claro en vez de quedarse cargando.
import { reactive } from 'vue'

export const offlineState = reactive({
  online: typeof navigator === 'undefined' ? true : navigator.onLine !== false,
  servingCache: false, // la pantalla muestra datos guardados, no recién traídos
  pending: 0,          // movimientos esperando a enviarse
  syncing: false,
  lastSynced: 0,       // cuántos se enviaron en la última sincronización
  failed: []           // envíos que el servidor rechazó (no se reintentan)
})

// ---------- Reglas (funciones puras, con pruebas) ----------

const NEVER_CACHE = ['ai.php', 'auth.php', 'admin', 'deploy', 'backup', 'export', 'migrate', 'reset']

export function isOwnBackend(url) {
  return typeof url === 'string' && (url.includes('/api/') || url.includes('.php'))
}

function fileOf(url) {
  const path = url.split('?')[0]
  return path.substring(path.lastIndexOf('/') + 1)
}

export function isCacheableGet(url, method = 'GET') {
  if (String(method).toUpperCase() !== 'GET' || !isOwnBackend(url)) return false
  const file = fileOf(url).toLowerCase()
  return !NEVER_CACHE.some(word => file.includes(word))
}

// Solo la creación de movimientos se guarda en cola: es lo que se necesita
// anotar en el momento (en el mercado, en el bus) y es seguro de repetir
// gracias a la referencia única. Editar o borrar sin red podría chocar con
// cambios hechos desde otro dispositivo.
export function isQueueableWrite(url, method, body) {
  if (String(method).toUpperCase() !== 'POST' || !isOwnBackend(url)) return false
  if (fileOf(url) !== 'transactions.php') return false
  const query = url.split('?')[1] || ''
  const params = new URLSearchParams(query)
  if (params.has('id') || params.has('action')) return false
  return typeof body === 'string'
}

// La clave de la copia guardada es la ruta con su query (que incluye el
// espacio de trabajo), sin el origen: así sirve igual en dev y producción.
export function cacheKeyFor(url) {
  try {
    const u = new URL(url, 'http://local')
    const params = [...u.searchParams.entries()]
      .filter(([k]) => k !== '_' && k !== 't')
      .sort(([a], [b]) => a.localeCompare(b))
    const q = new URLSearchParams(params).toString()
    return u.pathname.replace(/^.*\/backend\/api\//, 'api/') + (q ? '?' + q : '')
  } catch (e) {
    return url
  }
}

function currentUserId() {
  try { return String(JSON.parse(localStorage.getItem('user') || '{}').id || '') } catch (e) { return '' }
}

export function newClientRef() {
  const rnd = (typeof crypto !== 'undefined' && crypto.randomUUID)
    ? crypto.randomUUID().replace(/-/g, '')
    : Math.random().toString(36).slice(2) + Date.now().toString(36)
  return 'off-' + rnd.slice(0, 32)
}

// Qué hacer con la respuesta del servidor a un envío de la cola.
export function classifySyncResult(status) {
  if (status >= 200 && status < 300) return 'done'
  if (status === 401) return 'stop'           // sesión vencida: esperar a que vuelva a entrar
  if (status >= 400 && status < 500) return 'reject' // datos inválidos: no tiene sentido reintentar
  return 'retry'                              // error del servidor: reintentar más tarde
}

// ---------- Almacenamiento (IndexedDB) ----------

const DB_NAME = 'abaco-offline'
const DB_VERSION = 1
let dbPromise = null

function openDb() {
  if (typeof indexedDB === 'undefined') return Promise.reject(new Error('Sin IndexedDB'))
  if (!dbPromise) {
    dbPromise = new Promise((resolve, reject) => {
      const req = indexedDB.open(DB_NAME, DB_VERSION)
      req.onupgradeneeded = () => {
        const db = req.result
        if (!db.objectStoreNames.contains('cache')) db.createObjectStore('cache')
        if (!db.objectStoreNames.contains('queue')) db.createObjectStore('queue', { keyPath: 'ref' })
      }
      req.onsuccess = () => resolve(req.result)
      req.onerror = () => { dbPromise = null; reject(req.error) }
    })
  }
  return dbPromise
}

function tx(store, mode, fn) {
  return openDb().then(db => new Promise((resolve, reject) => {
    const t = db.transaction(store, mode)
    const s = t.objectStore(store)
    let result
    const r = fn(s)
    if (r) r.onsuccess = () => { result = r.result }
    t.oncomplete = () => resolve(result)
    t.onerror = () => reject(t.error)
    t.onabort = () => reject(t.error)
  }))
}

export function cachePut(key, body) {
  return tx('cache', 'readwrite', s => s.put({ body, savedAt: Date.now() }, key)).catch(() => {})
}

export function cacheGet(key) {
  return tx('cache', 'readonly', s => s.get(key)).catch(() => undefined)
}

export function cacheClear() {
  return tx('cache', 'readwrite', s => s.clear()).catch(() => {})
}

function queueAll() {
  return tx('queue', 'readonly', s => s.getAll()).then(items =>
    (items || []).sort((a, b) => a.createdAt - b.createdAt)
  ).catch(() => [])
}

function queueAdd(item) {
  return tx('queue', 'readwrite', s => s.put(item))
}

function queueRemove(ref) {
  return tx('queue', 'readwrite', s => s.delete(ref)).catch(() => {})
}

// Solo los pendientes de quien tiene la sesión abierta: si otra persona entra
// en el mismo dispositivo, no se envían con su cuenta.
async function myQueue() {
  const me = currentUserId()
  return (await queueAll()).filter(i => (i.userId || '') === me)
}

export async function refreshPending() {
  const items = await myQueue()
  offlineState.pending = items.length
  return items
}

export async function pendingItems() {
  return myQueue()
}

// ---------- Integración con fetch ----------

const json = (obj, status, extra = {}) => new Response(JSON.stringify(obj), {
  status,
  headers: { 'Content-Type': 'application/json', ...extra }
})

function headersToObject(headers) {
  if (!headers) return {}
  if (headers instanceof Headers) return Object.fromEntries(headers.entries())
  if (Array.isArray(headers)) return Object.fromEntries(headers)
  return { ...headers }
}

function setOnline(value) {
  offlineState.online = value
  if (value) offlineState.servingCache = false
}

/**
 * Envuelve una llamada a fetch ya preparada (URL con workspace, cabeceras
 * puestas) con el comportamiento sin conexión. `rawFetch` es el fetch real.
 */
export async function offlineFetch(rawFetch, url, options = {}) {
  const method = (options.method || 'GET').toUpperCase()

  if (isQueueableWrite(url, method, options.body)) {
    const headers = headersToObject(options.headers)
    const hasRef = Object.keys(headers).some(k => k.toLowerCase() === 'x-client-ref')
    const ref = hasRef ? headers[Object.keys(headers).find(k => k.toLowerCase() === 'x-client-ref')] : newClientRef()
    if (!hasRef) headers['X-Client-Ref'] = ref
    const opts = { ...options, headers }
    try {
      const res = await rawFetch(url, opts)
      setOnline(true)
      return res
    } catch (err) {
      // No salió (o no se supo si llegó): se guarda y se envía después con la
      // misma referencia, así el servidor no lo duplica.
      const { Authorization, authorization, ...rest } = headers
      try {
        await queueAdd({ ref, userId: currentUserId(), url, method, headers: rest, body: options.body, createdAt: Date.now() })
      } catch (e) {
        throw err
      }
      setOnline(false)
      await refreshPending()
      return json({
        message: 'Sin conexión: quedó guardado en este dispositivo y se enviará solo cuando vuelva internet.',
        offline: true,
        queued: true
      }, 202, { 'X-Offline-Queued': '1' })
    }
  }

  if (isCacheableGet(url, method)) {
    const key = currentUserId() + '|' + cacheKeyFor(url)
    try {
      const res = await rawFetch(url, options)
      setOnline(true)
      if (res.ok && (res.headers.get('Content-Type') || '').includes('json')) {
        res.clone().text().then(body => cachePut(key, body)).catch(() => {})
      }
      return res
    } catch (err) {
      const hit = await cacheGet(key)
      setOnline(false)
      if (!hit) throw err
      offlineState.servingCache = true
      return new Response(hit.body, {
        status: 200,
        headers: { 'Content-Type': 'application/json', 'X-Offline-Cache': String(hit.savedAt) }
      })
    }
  }

  try {
    const res = await rawFetch(url, options)
    if (isOwnBackend(url)) setOnline(true)
    return res
  } catch (err) {
    if (!isOwnBackend(url)) throw err
    setOnline(false)
    return json({ error: 'Sin conexión a internet. Esta acción se puede hacer cuando vuelva la señal.' }, 503, { 'X-Offline': '1' })
  }
}

/**
 * Envía la cola en orden. Se detiene al primer fallo de red para no
 * desordenar los movimientos. Devuelve cuántos se enviaron.
 */
let flushing = null
export function flushQueue(rawFetch) {
  if (flushing) return flushing
  flushing = (async () => {
    const items = await myQueue()
    if (!items.length) { offlineState.pending = 0; return 0 }
    offlineState.syncing = true
    let sent = 0
    for (const item of items) {
      const token = localStorage.getItem('token')
      if (!token) break
      let res
      try {
        res = await rawFetch(item.url, {
          method: item.method,
          headers: { ...item.headers, 'X-Client-Ref': item.ref, Authorization: `Bearer ${token}` },
          body: item.body
        })
      } catch (e) {
        setOnline(false)
        break
      }
      setOnline(true)
      const verdict = classifySyncResult(res.status)
      if (verdict === 'done') {
        await queueRemove(item.ref)
        sent++
      } else if (verdict === 'reject') {
        let reason = 'El servidor no lo aceptó.'
        try { reason = (await res.json()).error || reason } catch (e) {}
        let desc = ''
        try { const b = JSON.parse(item.body); desc = `${b.description || b.type || 'Movimiento'} (${b.amount})` } catch (e) {}
        offlineState.failed.push({ desc, reason })
        await queueRemove(item.ref)
      } else {
        break
      }
    }
    await refreshPending()
    offlineState.syncing = false
    if (sent > 0) {
      offlineState.lastSynced = sent
      window.dispatchEvent(new CustomEvent('abaco-synced', { detail: { sent } }))
    }
    return sent
  })().finally(() => { flushing = null })
  return flushing
}

/**
 * Engancha los eventos del navegador: al volver la red se envía la cola, y
 * mientras haya pendientes se reintenta cada 30 s.
 */
export function startOfflineSync(rawFetch) {
  const tryFlush = () => { flushQueue(rawFetch).catch(() => {}) }
  window.addEventListener('online', () => { setOnline(true); tryFlush() })
  window.addEventListener('offline', () => setOnline(false))
  setInterval(() => { if (offlineState.pending > 0) tryFlush() }, 30000)
  refreshPending().then(items => { if (items.length) tryFlush() })
}
