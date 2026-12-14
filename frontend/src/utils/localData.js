// Lógica pura de la base de datos local (sin IndexedDB ni red): se prueba
// en localData.test.js.
//
// La copia local es un espejo de lo que hay en el servidor. Lo que el
// usuario hace sin conexión (crear, editar o borrar movimientos) NO toca ese
// espejo: vive en la cola y se "superpone" al leer. Así, cuando llega la
// siguiente sincronización, el espejo se reemplaza con la verdad del
// servidor y no hay que deshacer nada a mano.

const GMF_RATE = 0.004

/** Espacio de trabajo normalizado, igual que ws_norm() en el backend. */
export function normWs(ws) {
  return String(ws || '').toLowerCase() === 'business' ? 'business' : 'personal'
}

/**
 * Qué guardar y qué borrar en la copia local a partir de lo que mandó
 * sync.php. `localIds` son los ids que hay hoy en el teléfono.
 */
export function planSnapshot(localIds, snapshot) {
  const keep = new Set((snapshot.transaction_ids || []).map(Number))
  const remove = snapshot.full
    ? localIds.filter(id => !snapshot.transactions.some(t => t.id === id))
    : localIds.filter(id => !keep.has(Number(id)))
  return { put: snapshot.transactions || [], remove }
}

// ---------- Operaciones pendientes (cola) ----------

/**
 * Convierte un elemento de la cola en una operación sobre movimientos:
 * { kind: 'create'|'update'|'delete', id, data, prev, ref }.
 * Devuelve null si el elemento no es de movimientos.
 */
export function txOpFromQueueItem(item) {
  if (!item || !/transactions\.php/.test(item.url || '')) return null
  const params = new URLSearchParams((item.url.split('?')[1]) || '')
  const id = params.has('id') ? Number(params.get('id')) : null
  let data = null
  try { data = item.body ? JSON.parse(item.body) : null } catch (e) { data = null }
  const method = String(item.method).toUpperCase()
  if (method === 'POST' && !id) return { kind: 'create', id: item.localId, data, prev: null, ref: item.ref }
  if (method === 'PUT' && id) return { kind: 'update', id, data, prev: item.prev || null, ref: item.ref }
  if (method === 'DELETE' && id) return { kind: 'delete', id, data: null, prev: item.prev || null, ref: item.ref }
  return null
}

function rowFromData(id, data, accounts, categories, extra = {}) {
  const acc = accounts.find(a => Number(a.id) === Number(data.account_id))
  const cat = categories.find(c => Number(c.id) === Number(data.category_id))
  return {
    id,
    account_id: Number(data.account_id) || null,
    category_id: data.category_id ? Number(data.category_id) : null,
    type: data.type,
    amount: Number(data.amount) || 0,
    description: data.description || '',
    date: data.date || new Date().toISOString().slice(0, 10),
    tags: data.tags || null,
    installments_total: Number(data.installments_total) || 1,
    installments_current: 1,
    transfer_to_account_id: data.transfer_to_account_id ? Number(data.transfer_to_account_id) : null,
    account_name: acc ? acc.name : 'Cuenta',
    category_name: cat ? cat.name : null,
    category_color: cat ? cat.color : null,
    category_icon: cat ? cat.icon : null,
    ...extra
  }
}

/**
 * Aplica los pendientes sobre los movimientos del espejo: quita los
 * borrados, reemplaza los editados y agrega los creados (marcados con
 * pending: true para que la vista pueda mostrarlo).
 */
export function overlayTransactions(rows, ops, accounts = [], categories = []) {
  const byId = new Map(rows.map(r => [Number(r.id), r]))
  for (const op of ops) {
    if (op.kind === 'delete') byId.delete(Number(op.id))
    else if (op.kind === 'update' && byId.has(Number(op.id))) {
      const base = byId.get(Number(op.id))
      byId.set(Number(op.id), { ...base, ...rowFromData(base.id, { ...base, ...op.data }, accounts, categories), pending: true })
    } else if (op.kind === 'create' && op.data) {
      byId.set(Number(op.id), rowFromData(op.id, op.data, accounts, categories, { pending: true }))
    }
  }
  return [...byId.values()]
}

// Efecto de un movimiento en el saldo de cada cuenta, como lo hace
// transactions.php (incluido el 4x1000 de las cuentas no exentas).
function effects(tx, accounts) {
  const amount = Number(tx.amount) || 0
  const out = []
  const src = accounts.find(a => Number(a.id) === Number(tx.account_id))
  const gmf = src && Number(src.tax_exempt || 0) === 0 && (tx.type === 'egreso' || tx.type === 'transferencia')
    ? Math.round(amount * GMF_RATE * 100) / 100 : 0
  if (tx.type === 'ingreso') out.push([tx.account_id, amount])
  else if (tx.type === 'egreso') out.push([tx.account_id, -amount - gmf])
  else if (tx.type === 'transferencia') {
    out.push([tx.account_id, -amount - gmf])
    if (tx.transfer_to_account_id) out.push([tx.transfer_to_account_id, amount])
  }
  return out
}

/** Saldos de las cuentas con los pendientes ya aplicados. */
export function overlayBalances(accounts, ops) {
  const delta = new Map()
  const add = (list, sign) => list.forEach(([id, v]) => delta.set(Number(id), (delta.get(Number(id)) || 0) + sign * v))
  for (const op of ops) {
    if (op.kind === 'create' && op.data) add(effects(op.data, accounts), 1)
    else if (op.kind === 'delete' && op.prev) add(effects(op.prev, accounts), -1)
    else if (op.kind === 'update' && op.prev) {
      add(effects(op.prev, accounts), -1)
      add(effects({ ...op.prev, ...op.data }, accounts), 1)
    }
  }
  return accounts.map(a => {
    const d = delta.get(Number(a.id))
    return d ? { ...a, balance: Math.round((Number(a.balance) + d) * 100) / 100, pending: true } : a
  })
}

/**
 * Filtra, une y ordena como el GET de transactions.php (mismos parámetros),
 * para responder la lista sin conexión.
 */
export function queryTransactions(rows, params, accounts = [], categories = []) {
  const p = params instanceof URLSearchParams ? params : new URLSearchParams(params || '')
  const num = k => (p.has(k) ? parseInt(p.get(k), 10) : null)
  const accountId = num('account_id')
  const categoryId = num('category_id')
  const type = p.get('type')
  const start = p.get('start_date')
  const end = p.get('end_date')
  let limit = num('limit') || 50
  if (limit <= 0) limit = 50
  if (limit > 2000) limit = 2000

  const accName = new Map(accounts.map(a => [Number(a.id), a.name]))
  const catBy = new Map(categories.map(c => [Number(c.id), c]))

  return rows
    .filter(t => !accountId || Number(t.account_id) === accountId)
    .filter(t => (p.get('uncategorized') === '1' ? !t.category_id : (!categoryId || Number(t.category_id) === categoryId)))
    .filter(t => p.get('installments') !== '1' || (Number(t.installments_total) > 1 && t.type === 'egreso'))
    .filter(t => !type || t.type === type)
    .filter(t => !start || t.date >= start)
    .filter(t => !end || t.date <= end)
    .map(t => {
      const cat = catBy.get(Number(t.category_id))
      return {
        ...t,
        account_name: t.account_name || accName.get(Number(t.account_id)) || 'Cuenta',
        category_name: t.category_name ?? (cat ? cat.name : null),
        category_color: t.category_color ?? (cat ? cat.color : null),
        category_icon: t.category_icon ?? (cat ? cat.icon : null)
      }
    })
    .sort((a, b) => {
      if (a.date !== b.date) return a.date < b.date ? 1 : -1
      // Lo anotado sin conexión es lo más reciente del día.
      if (!!a.pending !== !!b.pending && (a.id < 0 || b.id < 0)) return a.id < 0 ? -1 : 1
      return Number(b.id) - Number(a.id)
    })
    .slice(0, limit)
}
