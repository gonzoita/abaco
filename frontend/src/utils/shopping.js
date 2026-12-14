// Lógica de la lista de compras (pura, con pruebas en shopping.test.js).

const UNITS = {
  kg: 'kg', kilo: 'kg', kilos: 'kg', g: 'g', gr: 'g', gramos: 'g', lb: 'lb', libra: 'lb', libras: 'lb',
  l: 'L', lt: 'L', litro: 'L', litros: 'L', ml: 'ml', und: 'und', un: 'und', unidad: 'und', unidades: 'und',
  paquete: 'paq', paquetes: 'paq', paq: 'paq', caja: 'caja', cajas: 'caja', docena: 'doc', docenas: 'doc'
}

/** Misma clave que shop_product_key() en el backend. */
export function productKey(name) {
  return String(name || '')
    .toLowerCase()
    .normalize('NFD').replace(/[̀-ͯ]/g, '')
    .replace(/[^a-z0-9 ]+/g, ' ')
    .replace(/\s+/g, ' ')
    .trim()
}

function parseNumber(s) {
  // "4.500" y "4,500" son miles; "1,5" y "1.5" con 1-2 decimales son decimales.
  const t = String(s).replace(/^\$/, '')
  if (/^\d{1,3}([.,]\d{3})+$/.test(t)) return Number(t.replace(/[.,]/g, ''))
  return Number(t.replace(',', '.'))
}

/**
 * Lo que la persona escribe en una línea:
 *   "leche"            → 1 leche
 *   "2 leche"          → 2 leche
 *   "2 kg papa 3500"   → 2 kg de papa a $3.500 c/u
 *   "arroz x3 $4.200"  → 3 arroz a $4.200
 *   "huevos 30 und"    → 30 und de huevos
 * El precio es por unidad (el de la etiqueta).
 */
export function parseItemText(text) {
  let words = String(text || '').trim().split(/\s+/).filter(Boolean)
  let quantity = 1
  let unit = ''
  let price = null

  // Precio al final: un número "grande" o con $.
  const last = words[words.length - 1]
  if (words.length > 1 && last && /^\$?\d[\d.,]*$/.test(last)) {
    const n = parseNumber(last)
    if (last.startsWith('$') || n >= 100) { price = n; words.pop() }
  }

  // "x3" en cualquier lugar.
  const xi = words.findIndex(w => /^x\d+([.,]\d+)?$/i.test(w))
  if (xi >= 0) { quantity = parseNumber(words[xi].slice(1)); words.splice(xi, 1) }

  // Cantidad y unidad al inicio ("2 kg", "1,5 l", "2kg").
  if (words.length > 1) {
    const m = words[0].match(/^(\d+(?:[.,]\d+)?)([a-zA-Z]+)?$/)
    if (m) {
      quantity = parseNumber(m[1])
      words.shift()
      const u = (m[2] || '').toLowerCase()
      if (u && UNITS[u]) unit = UNITS[u]
      else if (!u && words.length > 1 && UNITS[words[0].toLowerCase()]) unit = UNITS[words.shift().toLowerCase()]
      if (words[0] && /^de$/i.test(words[0]) && words.length > 1) words.shift()
    }
  }

  // Cantidad y unidad al final ("huevos 30 und").
  if (!unit && words.length > 2 && UNITS[words[words.length - 1].toLowerCase()] && /^\d+([.,]\d+)?$/.test(words[words.length - 2])) {
    unit = UNITS[words.pop().toLowerCase()]
    quantity = parseNumber(words.pop())
  }

  const name = words.join(' ').trim()
  if (!(quantity > 0)) quantity = 1
  return { name: name ? name.charAt(0).toUpperCase() + name.slice(1) : '', quantity, unit, price }
}

/** Costo de un ítem (cantidad × precio unitario); null si no tiene precio. */
export function itemCost(item) {
  if (item.price === null || item.price === undefined || item.price === '') return null
  return Math.round(Number(item.quantity || 1) * Number(item.price) * 100) / 100
}

/** Totales de una lista: lo estimado, lo que va en el carrito y lo que falta por precio. */
export function listTotals(items) {
  const sum = list => Math.round(list.reduce((s, i) => s + (itemCost(i) || 0), 0) * 100) / 100
  const checked = items.filter(i => i.checked)
  return {
    estimated: sum(items),
    inCart: sum(checked),
    inCartCount: checked.length,
    unpricedInCart: checked.filter(i => itemCost(i) === null).length,
    pending: items.length - checked.length
  }
}

/** Resumen de precios de un producto (de la lista que manda el servidor). */
export function findPrice(prices, name) {
  const key = productKey(name)
  return key ? (prices || []).find(p => p.key === key) || null : null
}

/**
 * Cómo está el precio anotado frente al historial:
 * 'best' (es el más barato visto), 'above' (hay más barato) o null.
 */
export function priceVerdict(summary, price) {
  if (!summary || price === null || price === undefined || price === '') return null
  const p = Number(price)
  if (p <= summary.min_price) return 'best'
  if (p > summary.min_price * 1.02) return 'above'
  return null
}

/**
 * Actualiza el resumen de precios con una compra, sin esperar al servidor
 * (para que sin conexión ya se vea el precio nuevo).
 */
export function mergePurchaseIntoPrices(prices, items, store, date) {
  const out = (prices || []).map(p => ({ ...p, stores: [...(p.stores || [])] }))
  for (const it of items) {
    const price = Number(it.price)
    const key = productKey(it.name)
    if (!key || !(price > 0)) continue
    let p = out.find(x => x.key === key)
    if (!p) {
      p = { key, name: it.name, last_price: price, last_store: store || '', last_date: date, min_price: price, min_store: store || '', min_date: date, avg_price: price, change_pct: null, times: 0, stores: [] }
      out.push(p)
    } else {
      p.change_pct = p.last_price > 0 ? Math.round((price - p.last_price) / p.last_price * 1000) / 10 : null
      if (price < p.min_price) { p.min_price = price; p.min_store = store || ''; p.min_date = date }
      p.avg_price = Math.round(((p.avg_price * p.times) + price) / (p.times + 1) * 100) / 100
      p.last_price = price; p.last_store = store || ''; p.last_date = date
    }
    p.times += 1
    if (store) {
      p.stores = p.stores.filter(s => s.store !== store).concat({ store, price, date }).sort((a, b) => a.price - b.price)
    }
  }
  return out
}

export function newUuid() {
  if (typeof crypto !== 'undefined' && crypto.randomUUID) return crypto.randomUUID()
  return 'u' + Date.now().toString(36) + Math.random().toString(36).slice(2, 12)
}
