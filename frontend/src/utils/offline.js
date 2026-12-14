// Modo sin conexión.
//
// - Base de datos local (localDb.js): copia de cuentas, categorías y
//   movimientos de cada espacio, al día con sync.php. Sin red, esas
//   pantallas se responden desde ella, con cualquier filtro.
// - Copia de respuestas: el resto de lecturas (reportes, metas, logros...)
//   se guarda tal cual llegó y se muestra si luego no hay red.
// - Cola: crear, editar y borrar movimientos sin red queda guardado y se
//   envía solo al volver la conexión. Lo pendiente se ve de inmediato en las
//   listas y en los saldos (se "superpone" a la copia local, que sigue siendo
//   un espejo exacto del servidor). Cada envío lleva una referencia única
//   (X-Client-Ref) y el servidor no lo registra dos veces.
// - Lo demás (IA, administración, cambios en otras secciones) necesita
//   internet y falla con un mensaje claro en vez de quedarse cargando.
import { reactive } from 'vue'
import { normWs, txOpFromQueueItem, overlayTransactions, overlayBalances, queryTransactions } from './localData.js'
import {
  currentUserId, hasLocalCopy, localTransactions, localAccounts, localCategories,
  syncWorkspace, clearLocalDb
} from './localDb.js'

export const offlineState = reactive({
  online: typeof navigator === 'undefined' ? true : navigator.onLine !== false,
  servingCache: false, // la pantalla muestra datos guardados, no recién traídos
  pending: 0,          // cambios esperando a enviarse
  syncing: false,
  lastSynced: 0,       // cuántos se enviaron en la última sincronización
  failed: []           // envíos que el servidor rechazó (no se reintentan)
})

// ---------- Reglas (funciones puras, con pruebas) ----------

const NEVER_CACHE = ['ai.php', 'auth.php', 'admin', 'deploy', 'backup', 'export', 'migrate', 'reset', 'sync.php', 'push.php']

export function isOwnBackend(url) {
  return typeof url === 'string' && (url.includes('/api/') || url.includes('.php'))
}

function fileOf(url) {
  const path = url.split('?')[0]
  return path.substring(path.lastIndexOf('/') + 1)
}

function paramsOf(url) {
  return new URLSearchParams(url.split('?')[1] || '')
}

export function isCacheableGet(url, method = 'GET') {
  if (String(method).toUpperCase() !== 'GET' || !isOwnBackend(url)) return false
  const file = fileOf(url).toLowerCase()
  return !NEVER_CACHE.some(word => file.includes(word))
}

/**
 * Qué escrituras se pueden guardar en cola sin conexión:
 * - movimientos: crear (POST sin id), editar (PUT ?id=) y borrar (DELETE ?id=);
 * - lista de compras: todo (cada ítem lleva su propio uuid, así que repetir
 *   un envío no duplica nada).
 * Las subidas de archivos (FormData) no: necesitan internet.
 */
export function isQueueableWrite(url, method, body) {
  const m = String(method).toUpperCase()
  if (!isOwnBackend(url) || !['POST', 'PUT', 'DELETE'].includes(m)) return false
  if (body !== undefined && body !== null && typeof body !== 'string') return false
  const file = fileOf(url)
  const p = paramsOf(url)
  if (file === 'shopping.php') return true
  if (file !== 'transactions.php' || p.has('action')) return false
  if (m === 'POST') return !p.has('id') && typeof body === 'string'
  return p.has('id') && Number(p.get('id')) !== 0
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

export function newClientRef() {
  const rnd = (typeof crypto !== 'undefined' && crypto.randomUUID)
    ? crypto.randomUUID().replace(/-/g, '')
    : Math.random().toString(36).slice(2) + Date.now().toString(36)
  return 'off-' + rnd.slice(0, 32)
}

// Qué hacer con la respuesta del servidor a un envío de la cola.
export function classifySyncResult(status, method = 'POST') {
  if (status >= 200 && status < 300) return 'done'
  if (status === 404 && String(method).toUpperCase() === 'DELETE') return 'done' // ya no existía
  if (status === 401) return 'stop'           // sesión vencida: esperar a que vuelva a entrar
  if (status >= 400 && status < 500) return 'reject' // datos inválidos: no tiene sentido reintentar
  return 'retry'                              // error del servidor: reintentar más tarde
}

// ---------- Almacenamiento de copia y cola (IndexedDB) ----------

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

/** Al cerrar sesión: la copia y la base local son de esta cuenta. */
export function cacheClear() {
  return Promise.all([tx('cache', 'readwrite', s => s.clear()).catch(() => {}), clearLocalDb()])
}

function queueAll() {
  return tx('queue', 'readonly', s => s.getAll()).then(items =>
    (items || []).sort((a, b) => a.createdAt - b.createdAt)
  ).catch(() => [])
}

function queuePut(item) {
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

/** ¿Hay cambios sin enviar a este recurso (p. ej. 'shopping.php') en el espacio? */
export async function hasPendingFor(file, ws) {
  return (await myQueue()).some(i => fileOf(i.url) === file && normWs(i.ws) === normWs(ws))
}

/** Operaciones de movimientos pendientes en un espacio. */
async function pendingTxOps(ws) {
  return (await myQueue())
    .filter(i => normWs(i.ws) === normWs(ws))
    .map(txOpFromQueueItem)
    .filter(Boolean)
}

// ---------- Respuestas desde la base local ----------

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

function wsOf(url, headers = {}) {
  const fromUrl = paramsOf(url).get('workspace')
  const h = Object.keys(headers).find(k => k.toLowerCase() === 'x-workspace')
  return normWs(fromUrl || (h ? headers[h] : null) || localStorage.getItem('active_workspace'))
}

/**
 * Responde desde la base local las lecturas que puede responder
 * (listas de cuentas, categorías y movimientos). null si no puede.
 */
async function answerFromLocal(url) {
  const file = fileOf(url)
  const p = paramsOf(url)
  if (!['accounts.php', 'categories.php', 'transactions.php'].includes(file) || p.has('id')) return null
  const ws = wsOf(url)
  if (!(await hasLocalCopy(ws))) return null
  const [accounts, categories, ops] = await Promise.all([localAccounts(ws), localCategories(ws), pendingTxOps(ws)])
  let body
  if (file === 'accounts.php') body = overlayBalances(accounts, ops)
  else if (file === 'categories.php') body = categories
  else body = queryTransactions(overlayTransactions(await localTransactions(ws), ops, accounts, categories), p, accounts, categories)
  return json(body, 200, { 'X-Offline-Local': '1' })
}

/** El movimiento tal como se ve ahora (con lo pendiente aplicado). */
async function currentTxRow(ws, id) {
  const [rows, accounts, categories, ops] = await Promise.all([localTransactions(ws), localAccounts(ws), localCategories(ws), pendingTxOps(ws)])
  return overlayTransactions(rows, ops, accounts, categories).find(r => Number(r.id) === Number(id)) || null
}

const OFFLINE_SAVED = 'Sin conexión: quedó guardado en este dispositivo y se enviará solo cuando vuelva internet.'

/**
 * Cambios sobre un movimiento anotado sin conexión que aún no se ha enviado
 * (id negativo): se ajusta o se quita de la cola, sin pasar por la red.
 */
async function editPendingCreate(url, method, body) {
  const id = Number(paramsOf(url).get('id'))
  const item = (await myQueue()).find(i => i.localId === id)
  if (!item) return json({ error: 'Ese movimiento ya no está pendiente.' }, 404)
  if (method === 'DELETE') {
    await queueRemove(item.ref)
    await refreshPending()
    return json({ message: 'Se quitó el movimiento pendiente.', offline: true }, 200)
  }
  let data = {}
  try { data = { ...JSON.parse(item.body || '{}'), ...JSON.parse(body || '{}') } } catch (e) {}
  await queuePut({ ...item, body: JSON.stringify(data) })
  return json({ message: OFFLINE_SAVED, offline: true, queued: true }, 200)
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
    const isTx = fileOf(url) === 'transactions.php'
    if (isTx && method !== 'POST' && Number(paramsOf(url).get('id')) < 0) {
      return editPendingCreate(url, method, options.body)
    }
    const headers = headersToObject(options.headers)
    const refKey = Object.keys(headers).find(k => k.toLowerCase() === 'x-client-ref')
    const ref = refKey ? headers[refKey] : newClientRef()
    if (!refKey) headers['X-Client-Ref'] = ref
    // Si ya hay cambios esperando, este va detrás de ellos (no se adelanta).
    const queuedBefore = offlineState.pending > 0
    if (!queuedBefore) {
      try {
        const res = await rawFetch(url, { ...options, headers })
        setOnline(true)
        return res
      } catch (err) {
        // No salió, o no se supo si llegó: va a la cola con la misma
        // referencia, así el servidor no lo registra dos veces.
      }
    }
    const ws = wsOf(url, headers)
    const { Authorization, authorization, ...rest } = headers
    const item = { ref, userId: currentUserId(), ws, url, method, headers: rest, body: options.body, createdAt: Date.now() }
    if (isTx && method === 'POST') item.localId = -Date.now()
    if (isTx && method !== 'POST') item.prev = await currentTxRow(ws, paramsOf(url).get('id'))
    await queuePut(item)
    if (!queuedBefore) setOnline(false)
    await refreshPending()
    if (queuedBefore) flushSoon()
    return json({ message: OFFLINE_SAVED, offline: true, queued: true }, 202, { 'X-Offline-Queued': '1' })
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
      setOnline(false)
      offlineState.servingCache = true
      const local = await answerFromLocal(url).catch(() => null)
      if (local) return local
      const hit = await cacheGet(key)
      if (!hit) { offlineState.servingCache = false; throw err }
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

// ---------- Envío de la cola y sincronización ----------

let rawFetchRef = null
let apiBaseRef = ''

function describe(item) {
  try {
    const b = JSON.parse(item.body || '{}')
    if (b.description || b.amount) return `${b.description || b.type || 'Movimiento'} (${b.amount})`
    if (b.name) return b.name
  } catch (e) {}
  return item.method === 'DELETE' ? 'Un borrado' : 'Un cambio'
}

/**
 * Envía la cola en orden. Se detiene al primer fallo de red para no
 * desordenar los cambios. Devuelve cuántos se enviaron.
 */
let flushing = null
export function flushQueue(rawFetch = rawFetchRef) {
  if (flushing) return flushing
  if (!rawFetch) return Promise.resolve(0)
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
      const verdict = classifySyncResult(res.status, item.method)
      if (verdict === 'done') {
        await queueRemove(item.ref)
        sent++
      } else if (verdict === 'reject') {
        let reason = 'El servidor no lo aceptó.'
        try { reason = (await res.json()).error || reason } catch (e) {}
        offlineState.failed.push({ desc: describe(item), reason })
        await queueRemove(item.ref)
      } else {
        break
      }
    }
    await refreshPending()
    offlineState.syncing = false
    if (sent > 0) {
      offlineState.lastSynced = sent
      // Primero se pone al día la copia local; luego las vistas recargan.
      await syncNow()
      window.dispatchEvent(new CustomEvent('abaco-synced', { detail: { sent } }))
    }
    return sent
  })().finally(() => { flushing = null })
  return flushing
}

let flushTimer = null
function flushSoon() {
  clearTimeout(flushTimer)
  flushTimer = setTimeout(() => { flushQueue().catch(() => {}) }, 500)
}

/** Pone al día la base local del espacio activo. */
export function syncNow(ws = localStorage.getItem('active_workspace')) {
  if (!rawFetchRef || !offlineState.online) return Promise.resolve(false)
  return syncWorkspace(rawFetchRef, apiBaseRef, ws)
}

/**
 * Engancha los eventos del navegador: al volver la red se envía la cola y se
 * sincroniza; mientras haya pendientes se reintenta cada 30 s, y la base
 * local se refresca cada 5 minutos y al cambiar de espacio.
 */
export function startOfflineSync(rawFetch, apiBase) {
  rawFetchRef = rawFetch
  apiBaseRef = apiBase
  const tryFlush = () => { flushQueue(rawFetch).catch(() => {}) }
  window.addEventListener('online', () => { setOnline(true); tryFlush(); syncNow() })
  window.addEventListener('offline', () => setOnline(false))
  window.addEventListener('workspace-changed', () => syncNow())
  window.addEventListener('user-updated', () => { tryFlush(); syncNow() })
  setInterval(() => { if (offlineState.pending > 0) tryFlush() }, 30000)
  setInterval(() => { if (document.visibilityState === 'visible') syncNow() }, 5 * 60 * 1000)
  refreshPending().then(items => { if (items.length) tryFlush() })
  syncNow()
}
