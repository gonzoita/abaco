// frontend/src/utils/quickEntry.js
// Registro rápido por texto, sin IA: "150 tacos tarjeta bbva" ->
// { amount: 150, description: 'Tacos', account: Tarjeta BBVA, categoría
// Alimentación }. Funciona sin clave de IA y sin internet; lo que no
// entienda se deja para que el usuario lo complete en el formulario.

export const normalize = (s) => String(s || '')
  .toLowerCase()
  .normalize('NFD')
  .replace(/[̀-ͯ]/g, '')
  .trim()

// Palabras que no aportan a la descripción ("150 de tacos con la tarjeta").
const STOPWORDS = new Set(['de', 'del', 'en', 'con', 'la', 'el', 'los', 'las', 'un', 'una', 'por', 'para', 'a', 'al', 'y', 'mi', 'pago', 'pague', 'gaste', 'compre'])

// Palabras genéricas de nombres de cuentas: no identifican a una sola.
const GENERIC_ACCOUNT_WORDS = new Set(['tarjeta', 'credito', 'debito', 'cuenta', 'banco', 'tc'])

// Palabras que delatan un ingreso.
const INCOME_WORDS = ['ingreso', 'salario', 'sueldo', 'nomina', 'quincena', 'me pagaron', 'cobre', 'recibi', 'venta', 'vendi', 'honorarios', 'bono', 'prima', 'reembolso']

// Pistas de categoría -> nombres posibles de la categoría (la primera que
// exista entre las del usuario gana).
const CATEGORY_HINTS = [
  { words: ['taco', 'tacos', 'comida', 'almuerzo', 'desayuno', 'cena', 'restaurante', 'mercado', 'super', 'supermercado', 'pan', 'cafe', 'pizza', 'hamburguesa', 'domicilio', 'rappi', 'leche', 'huevos', 'frutas', 'carne', 'pollo'], names: ['alimentacion', 'comida', 'restaurantes', 'mercado'] },
  { words: ['uber', 'taxi', 'didi', 'bus', 'metro', 'transmilenio', 'gasolina', 'gasolinera', 'peaje', 'parqueadero', 'estacionamiento', 'pasaje', 'transporte'], names: ['transporte', 'gasolina'] },
  { words: ['farmacia', 'drogueria', 'medico', 'doctor', 'medicina', 'medicamentos', 'consulta', 'dentista', 'eps', 'salud', 'examen'], names: ['salud'] },
  { words: ['renta', 'arriendo', 'alquiler', 'hipoteca', 'administracion'], names: ['vivienda', 'arriendo', 'renta'] },
  { words: ['luz', 'agua', 'gas', 'internet', 'celular', 'telefono', 'plan', 'energia'], names: ['servicios publicos', 'servicios'] },
  { words: ['cine', 'netflix', 'spotify', 'disney', 'fiesta', 'bar', 'cerveza', 'concierto', 'juego', 'videojuego', 'salida'], names: ['entretenimiento', 'ocio'] },
  { words: ['colegio', 'universidad', 'curso', 'libro', 'libros', 'matricula', 'pension'], names: ['educacion'] },
  { words: ['ropa', 'zapatos', 'tenis', 'amazon', 'mercadolibre', 'regalo', 'tienda', 'compras'], names: ['compras', 'ropa'] },
  { words: ['salario', 'sueldo', 'nomina', 'quincena'], names: ['salario', 'nomina'] },
  { words: ['venta', 'vendi', 'honorarios'], names: ['ventas', 'otros ingresos', 'honorarios'] }
]

/**
 * Lee un monto: "150", "$20.000", "1.500.000", "25,50", "150k", "150 mil",
 * "1,5m", "2 millones". Devuelve { amount, consumed } con cuántos tokens usó.
 */
export function parseAmountTokens(tokens, i) {
  const raw = tokens[i]
  const m = raw.match(/^\$?(\d[\d.,]*)(k|mil|m|millones?|mill)?$/i)
  if (!m) return null
  let numStr = m[1]
  let suffix = (m[2] || '').toLowerCase()
  let consumed = 1
  const next = normalize(tokens[i + 1] || '')
  if (!suffix && ['mil', 'k', 'millon', 'millones', 'm'].includes(next)) {
    suffix = next
    consumed = 2
  }

  // Separadores: "1.500.000" o "1,500,000" son miles; "25,50" / "25.5" decimales.
  let value
  if (/^\d{1,3}([.,]\d{3})+$/.test(numStr)) {
    value = Number(numStr.replace(/[.,]/g, ''))
  } else {
    value = Number(numStr.replace(',', '.'))
  }
  if (!Number.isFinite(value) || value <= 0) return null

  if (suffix === 'k' || suffix === 'mil') value *= 1000
  else if (suffix.startsWith('m')) value *= 1000000
  return { amount: Math.round(value * 100) / 100, consumed }
}

function matchAccount(words, accounts) {
  if (!accounts || accounts.length === 0) return { account: null, used: [] }
  let best = null
  let bestScore = 0
  let bestUsed = []
  for (const acc of accounts) {
    const nameWords = normalize(`${acc.name || ''} ${acc.bank_name || ''}`).split(/\s+/).filter(w => w.length >= 2)
    const used = words.filter(w => w.length >= 2 && !STOPWORDS.has(w) && !GENERIC_ACCOUNT_WORDS.has(w) && nameWords.includes(w))
    let score = used.length * 2
    // "tarjeta" / "credito" apuntan a tarjetas; "efectivo" a efectivo.
    if (words.includes('efectivo') && acc.type === 'efectivo') { score += 2; used.push('efectivo') }
    if ((words.includes('tarjeta') || words.includes('credito') || words.includes('tc')) && acc.type === 'tarjeta_credito') {
      score += 1
      used.push(...['tarjeta', 'credito', 'tc'].filter(w => words.includes(w)))
    }
    if (score > bestScore) { best = acc; bestScore = score; bestUsed = used }
  }
  // Solo "tarjeta" sin nombre y con varias tarjetas: no se adivina.
  if (best && bestScore === 1) {
    const cards = accounts.filter(a => a.type === 'tarjeta_credito')
    if (cards.length > 1) return { account: null, used: [] }
  }
  return { account: best, used: [...new Set(bestUsed)] }
}

function matchCategory(words, categories, type) {
  const own = (categories || []).filter(c => !type || c.type === type)
  if (own.length === 0) return { category: null, used: [] }
  const byName = own.map(c => ({ c, n: normalize(c.name) }))

  // 1. Una palabra igual al nombre de una categoría ("transporte", "salud").
  for (const w of words) {
    const hit = byName.find(x => x.n === w || x.n.split(/\s+/).includes(w))
    if (hit && w.length >= 4) return { category: hit.c, used: [] }
  }
  // 2. Pistas conocidas ("tacos" -> Alimentación).
  for (const hint of CATEGORY_HINTS) {
    if (words.some(w => hint.words.includes(w))) {
      for (const name of hint.names) {
        const hit = byName.find(x => x.n === name || x.n.startsWith(name))
        if (hit) return { category: hit.c, used: [] }
      }
    }
  }
  return { category: null, used: [] }
}

function isoDate(d) {
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
}

/**
 * Interpreta el texto. ctx: { accounts, categories, today: Date }.
 * Devuelve { amount, type, description, account_id, category_id, date,
 * account, category } — los campos que no reconozca quedan en null.
 */
export function parseQuickEntry(text, ctx = {}) {
  const today = ctx.today instanceof Date ? ctx.today : new Date()
  const original = String(text || '').trim()
  const result = {
    amount: null, type: 'egreso', description: '', date: isoDate(today),
    account_id: null, category_id: null, account: null, category: null
  }
  if (!original) return result

  let rawTokens = original.split(/\s+/)
  const norm = normalize(original)

  if (original.startsWith('+') || INCOME_WORDS.some(w => norm.includes(w))) result.type = 'ingreso'
  rawTokens = rawTokens.map(t => t.replace(/^[+-](?=\$?\d)/, ''))

  // Monto: el primer número que aparezca.
  const keep = []
  for (let i = 0; i < rawTokens.length; i++) {
    if (result.amount === null) {
      const parsed = parseAmountTokens(rawTokens, i)
      if (parsed) {
        result.amount = parsed.amount
        i += parsed.consumed - 1
        continue
      }
    }
    keep.push(rawTokens[i])
  }

  // Fecha: "ayer", "antier"/"anteayer".
  const dayWords = { ayer: 1, antier: 2, anteayer: 2 }
  const afterDate = []
  for (const t of keep) {
    const n = normalize(t)
    if (dayWords[n] !== undefined) {
      const d = new Date(today)
      d.setDate(d.getDate() - dayWords[n])
      result.date = isoDate(d)
    } else if (n !== 'hoy') {
      afterDate.push(t)
    }
  }

  const words = afterDate.map(normalize)
  const { account, used } = matchAccount(words, ctx.accounts)
  if (account) {
    result.account = account
    result.account_id = Number(account.id)
  }
  const { category } = matchCategory(words, ctx.categories, result.type)
  if (category) {
    result.category = category
    result.category_id = Number(category.id)
  }

  // Descripción: lo que sobra, sin la cuenta ni las palabras de relleno.
  const usedSet = new Set(used)
  let desc = afterDate.filter((t, idx) => {
    const n = words[idx]
    return !usedSet.has(n) && !(STOPWORDS.has(n) && idx === 0)
  })
  // Quitar conectores sueltos al final ("tacos con" tras sacar la tarjeta).
  while (desc.length && STOPWORDS.has(normalize(desc[desc.length - 1]))) desc.pop()
  while (desc.length && STOPWORDS.has(normalize(desc[0]))) desc.shift()
  const d = desc.join(' ').trim()
  result.description = d ? d.charAt(0).toUpperCase() + d.slice(1) : (category ? category.name : '')
  return result
}
