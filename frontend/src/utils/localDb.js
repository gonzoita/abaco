// Base de datos local del navegador (IndexedDB): copia de las cuentas,
// categorías y movimientos de cada espacio, por usuario, que se mantiene al
// día con backend/api/sync.php. Con ella la app responde sin conexión las
// pantallas principales aunque nunca se hayan abierto con esos filtros.
// La lógica (qué guardar, cómo filtrar, cómo superponer lo pendiente) está
// en localData.js; aquí solo se lee y escribe.
import { reactive } from 'vue'
import { normWs, planSnapshot } from './localData.js'

export const localDbState = reactive({
  syncing: false,
  lastSync: {},   // { personal: 'fecha ISO', business: ... }
  counts: {},     // { personal: { transactions, accounts, categories } }
  error: ''
})

const DB_NAME = 'abaco-local'
const STORES = ['transactions', 'accounts', 'categories']
let dbPromise = null

function openDb() {
  if (typeof indexedDB === 'undefined') return Promise.reject(new Error('Sin IndexedDB'))
  if (!dbPromise) {
    dbPromise = new Promise((resolve, reject) => {
      const req = indexedDB.open(DB_NAME, 1)
      req.onupgradeneeded = () => {
        const db = req.result
        for (const name of STORES) {
          if (!db.objectStoreNames.contains(name)) {
            const s = db.createObjectStore(name, { keyPath: 'k' })
            s.createIndex('scope', 'scope')
          }
        }
        if (!db.objectStoreNames.contains('meta')) db.createObjectStore('meta')
      }
      req.onsuccess = () => resolve(req.result)
      req.onerror = () => { dbPromise = null; reject(req.error) }
    })
  }
  return dbPromise
}

function run(stores, mode, fn) {
  return openDb().then(db => new Promise((resolve, reject) => {
    const t = db.transaction(stores, mode)
    let result
    const r = fn(t)
    if (r && 'onsuccess' in r) r.onsuccess = () => { result = r.result }
    t.oncomplete = () => resolve(result)
    t.onerror = () => reject(t.error)
    t.onabort = () => reject(t.error)
  }))
}

export function currentUserId() {
  try { return String(JSON.parse(localStorage.getItem('user') || '{}').id || '') } catch (e) { return '' }
}

const scopeOf = (ws) => `${currentUserId()}|${normWs(ws)}`

function readAll(store, ws) {
  return run([store], 'readonly', t => t.objectStore(store).index('scope').getAll(scopeOf(ws)))
    .then(rows => (rows || []).map(({ k, scope, ...rest }) => rest))
    .catch(() => [])
}

export const localTransactions = (ws) => readAll('transactions', ws)
export const localAccounts = (ws) => readAll('accounts', ws)
export const localCategories = (ws) => readAll('categories', ws)

export function localMeta(ws) {
  return run(['meta'], 'readonly', t => t.objectStore('meta').get(scopeOf(ws))).catch(() => undefined)
}

/** ¿Hay copia local de este espacio para responder sin conexión? */
export async function hasLocalCopy(ws) {
  const m = await localMeta(ws)
  return !!(m && m.since)
}

async function refreshCounts(ws) {
  const w = normWs(ws)
  const [t, a, c] = await Promise.all([localTransactions(w), localAccounts(w), localCategories(w)])
  localDbState.counts = { ...localDbState.counts, [w]: { transactions: t.length, accounts: a.length, categories: c.length } }
  const m = await localMeta(w)
  if (m && m.syncedAt) localDbState.lastSync = { ...localDbState.lastSync, [w]: m.syncedAt }
}

/** Guarda en la copia local lo que respondió sync.php. */
export async function applySnapshot(ws, snapshot) {
  const scope = scopeOf(ws)
  const localIds = (await localTransactions(ws)).map(t => Number(t.id))
  const plan = planSnapshot(localIds, snapshot)
  await run(['transactions', 'accounts', 'categories', 'meta'], 'readwrite', t => {
    const tx = t.objectStore('transactions')
    for (const row of plan.put) tx.put({ ...row, k: `${scope}|${row.id}`, scope })
    for (const id of plan.remove) tx.delete(`${scope}|${id}`)
    // Cuentas y categorías llegan completas: se reemplazan.
    for (const name of ['accounts', 'categories']) {
      const s = t.objectStore(name)
      const idx = s.index('scope')
      const req = idx.openCursor(IDBKeyRange.only(scope))
      req.onsuccess = () => {
        const cur = req.result
        if (cur) { cur.delete(); cur.continue(); return }
        for (const row of snapshot[name] || []) s.put({ ...row, k: `${scope}|${row.id}`, scope })
      }
    }
    t.objectStore('meta').put({ since: snapshot.server_time, syncedAt: new Date().toISOString() }, scope)
  })
  await refreshCounts(ws)
}

/**
 * Pone al día la copia local de un espacio. `rawFetch` es el fetch real
 * (sin la capa sin conexión); `apiBase` la URL de backend/api.
 */
const inFlight = {}
export function syncWorkspace(rawFetch, apiBase, ws) {
  const w = normWs(ws)
  const token = localStorage.getItem('token')
  if (!token || !currentUserId()) return Promise.resolve(false)
  if (inFlight[w]) return inFlight[w]
  inFlight[w] = (async () => {
    localDbState.syncing = true
    try {
      const meta = await localMeta(w)
      const since = meta && meta.since ? `&since=${encodeURIComponent(meta.since)}` : ''
      const res = await rawFetch(`${apiBase}/sync.php?workspace=${w}${since}`, {
        headers: { Authorization: `Bearer ${token}`, 'X-Workspace': w }
      })
      if (!res.ok) throw new Error(`HTTP ${res.status}`)
      const snapshot = await res.json()
      await applySnapshot(w, snapshot)
      localDbState.error = ''
      return true
    } catch (e) {
      localDbState.error = e.message
      return false
    } finally {
      localDbState.syncing = false
      delete inFlight[w]
    }
  })()
  return inFlight[w]
}

/** Borra la copia local (toda, o solo la del usuario actual). */
export function clearLocalDb() {
  return run([...STORES, 'meta'], 'readwrite', t => {
    for (const s of [...STORES, 'meta']) t.objectStore(s).clear()
  }).then(() => {
    localDbState.lastSync = {}
    localDbState.counts = {}
  }).catch(() => {})
}

export async function loadLocalDbState() {
  await Promise.all(['personal', 'business'].map(refreshCounts)).catch(() => {})
}
