<template>
  <div class="shopping fade-in">
    <div class="view-header">
      <h1 class="view-title">Lista de compras</h1>
      <p class="view-subtitle">Anota lo que necesitas, márcalo en el carrito y al pagar queda el gasto registrado y el precio guardado para comparar.</p>
    </div>

    <div class="tabs">
      <button :class="{ active: tab === 'list' }" @click="tab = 'list'"><i class="fa-solid fa-basket-shopping"></i> Lista</button>
      <button :class="{ active: tab === 'prices' }" @click="tab = 'prices'"><i class="fa-solid fa-tags"></i> Precios</button>
    </div>

    <!-- ===== LISTA ===== -->
    <template v-if="tab === 'list'">
      <div class="list-picker">
        <select v-model="activeUuid" aria-label="Lista">
          <option v-for="l in lists" :key="l.uuid" :value="l.uuid">{{ l.name }} ({{ l.items.length }})</option>
        </select>
        <button class="icon-btn" title="Nueva lista" @click="newList"><i class="fa-solid fa-plus"></i></button>
        <button v-if="active" class="icon-btn" title="Renombrar" @click="renameList"><i class="fa-solid fa-pen"></i></button>
        <button v-if="active && lists.length > 1" class="icon-btn" title="Eliminar lista" @click="deleteList"><i class="fa-solid fa-trash"></i></button>
      </div>

      <form class="glass-card add-bar" @submit.prevent="addItem">
        <input
          v-model="draft"
          list="shop-products"
          placeholder="Ej: 2 kg papa 3500 · leche · arroz x3"
          aria-label="Agregar producto"
          autocomplete="off"
        />
        <button type="submit" class="btn-primary" :disabled="!draft.trim()"><i class="fa-solid fa-plus"></i></button>
        <datalist id="shop-products">
          <option v-for="p in prices" :key="p.key" :value="p.name">{{ formatMoney(p.last_price) }}</option>
        </datalist>
      </form>
      <p v-if="draftHint" class="draft-hint"><i class="fa-solid fa-lightbulb"></i> {{ draftHint }}</p>

      <div v-if="active && !active.items.length" class="empty">
        Lista vacía. Escribe arriba lo que necesitas; si ya lo compraste antes, te sugerimos el último precio.
      </div>

      <div v-if="active" class="items">
        <div v-for="it in sortedItems" :key="it.uuid" class="glass-card item" :class="{ checked: it.checked }">
          <button class="check" :aria-label="it.checked ? 'Sacar del carrito' : 'Al carrito'" @click="toggle(it)">
            <i :class="it.checked ? 'fa-solid fa-square-check' : 'fa-regular fa-square'"></i>
          </button>
          <div class="item-main" @click="editItem(it)">
            <span class="item-name">{{ it.name }}</span>
            <span class="item-qty">{{ fmtQty(it) }}<template v-if="it.price !== null"> · {{ formatMoney(it.price) }} c/u</template></span>
            <span v-if="hint(it)" class="item-hint" :class="hint(it).cls">
              <i class="fa-solid" :class="hint(it).icon"></i> {{ hint(it).text }}
            </span>
          </div>
          <strong class="item-cost">{{ itemCost(it) !== null ? formatMoney(itemCost(it)) : '—' }}</strong>
        </div>
      </div>

      <div v-if="active && active.items.length" class="glass-card totals">
        <div class="tot-row"><span>Estimado de la lista</span><strong>{{ formatMoney(totals.estimated) }}</strong></div>
        <div class="tot-row cart"><span>En el carrito ({{ totals.inCartCount }})</span><strong>{{ formatMoney(totals.inCart) }}</strong></div>
        <p v-if="totals.unpricedInCart" class="muted small">{{ totals.unpricedInCart }} {{ totals.unpricedInCart === 1 ? 'producto del carrito no tiene' : 'productos del carrito no tienen' }} precio: tócalo para anotarlo.</p>
        <button class="btn-primary pay" :disabled="!totals.inCartCount" @click="openCheckout">
          <i class="fa-solid fa-cash-register"></i> Pagar lo del carrito
        </button>
      </div>
    </template>

    <!-- ===== PRECIOS ===== -->
    <template v-else>
      <input v-model="priceSearch" class="price-search" placeholder="Buscar producto" aria-label="Buscar producto" />
      <div v-if="!filteredPrices.length" class="empty">
        Aún no hay precios. Cada vez que pagues lo del carrito, los precios quedan aquí para comparar entre tiendas y ver si subieron.
      </div>
      <div v-for="p in filteredPrices" :key="p.key" class="glass-card price-card">
        <div class="price-head">
          <strong>{{ p.name }}</strong>
          <span v-if="p.change_pct !== null && p.change_pct !== 0" class="change" :class="p.change_pct > 0 ? 'up' : 'down'">
            <i class="fa-solid" :class="p.change_pct > 0 ? 'fa-arrow-trend-up' : 'fa-arrow-trend-down'"></i>
            {{ p.change_pct > 0 ? '+' : '' }}{{ p.change_pct }}%
          </span>
        </div>
        <div class="price-line">
          <span>Último: <b>{{ formatMoney(p.last_price) }}</b><template v-if="p.last_store"> en {{ p.last_store }}</template> · {{ fmtDate(p.last_date) }}</span>
        </div>
        <div class="price-line best">
          <span><i class="fa-solid fa-trophy"></i> Más barato: <b>{{ formatMoney(p.min_price) }}</b><template v-if="p.min_store"> en {{ p.min_store }}</template> · {{ fmtDate(p.min_date) }}</span>
        </div>
        <div v-if="p.stores.length > 1" class="stores">
          <span v-for="s in p.stores" :key="s.store" class="store-chip">{{ s.store }} {{ formatMoney(s.price) }}</span>
        </div>
        <span class="muted small">Comprado {{ p.times }} {{ p.times === 1 ? 'vez' : 'veces' }} · promedio {{ formatMoney(p.avg_price) }}</span>
      </div>
    </template>

    <!-- Editar producto -->
    <div v-if="editing" class="modal-overlay" @click.self="editing = null">
      <div class="glass-card modal-content">
        <div class="modal-header">
          <h3>{{ editing.name || 'Producto' }}</h3>
          <button class="btn-close" @click="editing = null">&times;</button>
        </div>
        <form class="modal-form" @submit.prevent="saveEdit">
          <div class="form-group">
            <label for="s-name">Producto</label>
            <input id="s-name" v-model="editing.name" list="shop-products" required />
          </div>
          <div class="form-row">
            <div class="form-group">
              <label for="s-qty">Cantidad</label>
              <input id="s-qty" type="number" min="0.01" step="any" inputmode="decimal" v-model.number="editing.quantity" />
            </div>
            <div class="form-group">
              <label for="s-unit">Unidad</label>
              <select id="s-unit" v-model="editing.unit">
                <option value="">unidad</option>
                <option v-for="u in ['kg', 'g', 'lb', 'L', 'ml', 'und', 'paq', 'caja', 'doc']" :key="u" :value="u">{{ u }}</option>
              </select>
            </div>
          </div>
          <div class="form-group">
            <label for="s-price">Precio por {{ editing.unit || 'unidad' }}</label>
            <input id="s-price" type="number" min="0" step="any" inputmode="decimal" v-model.number="editing.price" placeholder="Opcional" />
            <small v-if="editHint" class="muted">{{ editHint }}</small>
          </div>
          <div class="modal-actions">
            <button type="button" class="btn-secondary danger" @click="removeItem(editing)"><i class="fa-solid fa-trash"></i> Quitar</button>
            <button type="submit" class="btn-primary">Guardar</button>
          </div>
        </form>
      </div>
    </div>

    <!-- Pagar -->
    <div v-if="checkout" class="modal-overlay" @click.self="checkout = null">
      <div class="glass-card modal-content">
        <div class="modal-header">
          <h3>Pagar {{ formatMoney(checkout.amount) }}</h3>
          <button class="btn-close" @click="checkout = null">&times;</button>
        </div>
        <form class="modal-form" @submit.prevent="confirmCheckout">
          <div class="form-group">
            <label for="c-amount">Total pagado</label>
            <input id="c-amount" type="number" min="1" step="any" inputmode="decimal" v-model.number="checkout.amount" required />
            <small class="muted">Puedes ajustarlo al valor exacto del recibo.</small>
          </div>
          <div class="form-group">
            <label for="c-store">¿Dónde compraste?</label>
            <input id="c-store" v-model="checkout.store" list="shop-stores" placeholder="Ej: D1, Éxito, la tienda de la esquina" />
            <datalist id="shop-stores"><option v-for="s in knownStores" :key="s" :value="s" /></datalist>
          </div>
          <div class="form-row">
            <div class="form-group">
              <label for="c-account">Pagado con</label>
              <select id="c-account" v-model.number="checkout.account_id" required>
                <option v-for="a in accounts" :key="a.id" :value="a.id">{{ a.name }}</option>
              </select>
            </div>
            <div class="form-group">
              <label for="c-cat">Categoría</label>
              <select id="c-cat" v-model="checkout.category_id">
                <option :value="null">Sin categoría</option>
                <option v-for="c in expenseCategories" :key="c.id" :value="c.id">{{ c.name }}</option>
              </select>
            </div>
          </div>
          <div class="form-group">
            <label for="c-date">Fecha</label>
            <input id="c-date" type="date" v-model="checkout.date" />
          </div>
          <p v-if="checkoutError" class="error-text">{{ checkoutError }}</p>
          <button type="submit" class="btn-primary" :disabled="busy">{{ busy ? 'Guardando...' : 'Registrar gasto y guardar precios' }}</button>
        </form>
      </div>
    </div>
  </div>
</template>

<script>
import { ref, computed, onMounted, onUnmounted, watch } from 'vue'
import { API_BASE } from '../config.js'
import { formatMoney } from '../utils/money.js'
import { productKey, parseItemText, itemCost, listTotals, findPrice, priceVerdict, mergePurchaseIntoPrices, newUuid } from '../utils/shopping.js'
import { hasPendingFor } from '../utils/offline.js'

const todayIso = () => {
  const d = new Date()
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
}

export default {
  name: 'ShoppingView',
  setup() {
    const ws = () => localStorage.getItem('active_workspace') || 'personal'
    const userId = () => { try { return JSON.parse(localStorage.getItem('user') || '{}').id || '' } catch (e) { return '' } }
    // La lista vive primero en el teléfono: se usa en el supermercado, donde
    // muchas veces no hay señal. Cada cambio se guarda aquí al instante y se
    // envía al servidor (o a la cola sin conexión) por detrás.
    const storeKey = () => `abaco_shopping_${userId()}_${ws()}`

    const tab = ref('list')
    const lists = ref([])
    const prices = ref([])
    const activeUuid = ref('')
    const draft = ref('')
    const editing = ref(null)
    const checkout = ref(null)
    const checkoutError = ref('')
    const busy = ref(false)
    const priceSearch = ref('')
    const accounts = ref([])
    const categories = ref([])

    const headers = () => ({ 'Content-Type': 'application/json', Authorization: `Bearer ${localStorage.getItem('token')}` })

    const save = () => {
      try {
        localStorage.setItem(storeKey(), JSON.stringify({ lists: lists.value, prices: prices.value, active: activeUuid.value }))
      } catch (e) { /* sin espacio: igual queda en memoria y en el servidor */ }
    }
    const loadLocal = () => {
      try {
        const s = JSON.parse(localStorage.getItem(storeKey()) || 'null')
        if (s) { lists.value = s.lists || []; prices.value = s.prices || []; activeUuid.value = s.active || '' }
      } catch (e) {}
    }

    // Los envíos van en fila, en el mismo orden en que se hicieron.
    let chain = Promise.resolve()
    const send = (path, method, body) => {
      chain = chain.then(() => fetch(`${API_BASE}/${path}`, { method, headers: headers(), body: body ? JSON.stringify(body) : undefined }).catch(() => {}))
      return chain
    }

    const ensureList = () => {
      if (!lists.value.length) {
        const l = { uuid: newUuid(), name: 'Mercado', items: [] }
        lists.value.push(l)
        send('shopping.php?action=list', 'POST', { uuid: l.uuid, name: l.name })
      }
      if (!lists.value.some(l => l.uuid === activeUuid.value)) activeUuid.value = lists.value[0].uuid
    }

    const load = async () => {
      try {
        const res = await fetch(`${API_BASE}/shopping.php`, { headers: headers() })
        if (!res.ok) throw new Error()
        const fromCache = res.headers.get('X-Offline-Cache')
        const data = await res.json()
        // Si hay cambios de la lista esperando a enviarse, lo del teléfono es
        // más nuevo que lo del servidor: se conserva hasta que se envíen.
        if (!fromCache && !(await hasPendingFor('shopping.php', ws()))) {
          lists.value = data.lists || []
          prices.value = data.prices || []
        }
      } catch (e) { /* sin red y sin copia: se trabaja con lo del teléfono */ }
      ensureList()
      save()
    }

    const loadRefs = async () => {
      try {
        const [a, c] = await Promise.all([
          fetch(`${API_BASE}/accounts.php`, { headers: headers() }).then(r => r.json()),
          fetch(`${API_BASE}/categories.php`, { headers: headers() }).then(r => r.json())
        ])
        accounts.value = (Array.isArray(a) ? a : []).filter(x => !['prestamo_pagar'].includes(x.type))
        categories.value = Array.isArray(c) ? c : []
      } catch (e) {}
    }

    const active = computed(() => lists.value.find(l => l.uuid === activeUuid.value) || null)
    const sortedItems = computed(() => active.value
      ? [...active.value.items].sort((a, b) => (a.checked === b.checked ? a.position - b.position : (a.checked ? 1 : -1)))
      : [])
    const totals = computed(() => listTotals(active.value ? active.value.items : []))
    const expenseCategories = computed(() => categories.value.filter(c => !c.type || c.type === 'egreso' || c.type === 'gasto'))
    const knownStores = computed(() => [...new Set(prices.value.flatMap(p => p.stores.map(s => s.store)).concat(prices.value.map(p => p.last_store)).filter(Boolean))])
    const filteredPrices = computed(() => {
      const q = priceSearch.value.trim().toLowerCase()
      return q ? prices.value.filter(p => p.name.toLowerCase().includes(q)) : prices.value
    })

    const itemPayload = (it) => ({ uuid: it.uuid, list_uuid: it.list_uuid, name: it.name, quantity: it.quantity, unit: it.unit, price: it.price, store: it.store, checked: it.checked, position: it.position })

    const draftHint = computed(() => {
      const parsed = parseItemText(draft.value)
      const p = parsed.name && findPrice(prices.value, parsed.name)
      if (!p) return ''
      return `La última vez: ${formatMoney(p.last_price)}${p.last_store ? ' en ' + p.last_store : ''}` +
        (p.min_store && p.min_price < p.last_price ? ` · más barato en ${p.min_store} (${formatMoney(p.min_price)})` : '')
    })

    const addItem = () => {
      const parsed = parseItemText(draft.value)
      if (!parsed.name || !active.value) return
      const known = findPrice(prices.value, parsed.name)
      const it = {
        uuid: newUuid(),
        list_uuid: active.value.uuid,
        name: known && known.key === productKey(parsed.name) ? known.name : parsed.name,
        quantity: parsed.quantity,
        unit: parsed.unit,
        // Sin precio escrito, se propone el último que pagaste.
        price: parsed.price ?? (known ? known.last_price : null),
        store: '',
        checked: false,
        position: active.value.items.reduce((m, i) => Math.max(m, i.position), 0) + 1
      }
      active.value.items.push(it)
      draft.value = ''
      save()
      send('shopping.php?action=item', 'POST', itemPayload(it))
    }

    const toggle = (it) => {
      it.checked = !it.checked
      save()
      send('shopping.php?action=item', 'POST', { uuid: it.uuid, list_uuid: it.list_uuid, checked: it.checked })
    }

    const editItem = (it) => { editing.value = { ...it } }
    const saveEdit = () => {
      const e = editing.value
      const it = active.value.items.find(i => i.uuid === e.uuid)
      if (!it) { editing.value = null; return }
      Object.assign(it, {
        name: e.name.trim() || it.name,
        quantity: Number(e.quantity) > 0 ? Number(e.quantity) : 1,
        unit: e.unit || '',
        price: e.price === '' || e.price === null || e.price === undefined ? null : Number(e.price)
      })
      editing.value = null
      save()
      send('shopping.php?action=item', 'POST', itemPayload(it))
    }
    const removeItem = (e) => {
      active.value.items = active.value.items.filter(i => i.uuid !== e.uuid)
      editing.value = null
      save()
      send(`shopping.php?item=${encodeURIComponent(e.uuid)}`, 'DELETE')
    }

    const newList = () => {
      const name = (prompt('Nombre de la lista', 'Mercado del mes') || '').trim()
      if (!name) return
      const l = { uuid: newUuid(), name: name.slice(0, 60), items: [] }
      lists.value.push(l)
      activeUuid.value = l.uuid
      save()
      send('shopping.php?action=list', 'POST', { uuid: l.uuid, name: l.name })
    }
    const renameList = () => {
      const name = (prompt('Nuevo nombre', active.value.name) || '').trim()
      if (!name) return
      active.value.name = name.slice(0, 60)
      save()
      send('shopping.php?action=list', 'POST', { uuid: active.value.uuid, name: active.value.name })
    }
    const deleteList = () => {
      if (!confirm(`¿Eliminar la lista "${active.value.name}" y sus productos?`)) return
      const uuid = active.value.uuid
      lists.value = lists.value.filter(l => l.uuid !== uuid)
      ensureList()
      save()
      send(`shopping.php?list=${encodeURIComponent(uuid)}`, 'DELETE')
    }

    const hint = (it) => {
      const p = findPrice(prices.value, it.name)
      if (!p) return null
      const v = priceVerdict(p, it.price)
      if (v === 'best') return { cls: 'good', icon: 'fa-circle-check', text: p.times > 1 ? 'El mejor precio que has pagado' : `Lo pagaste a ${formatMoney(p.last_price)}` }
      if (v === 'above') return { cls: 'warn', icon: 'fa-triangle-exclamation', text: `Más barato${p.min_store ? ' en ' + p.min_store : ''}: ${formatMoney(p.min_price)}` }
      return { cls: '', icon: 'fa-clock-rotate-left', text: `Última vez ${formatMoney(p.last_price)}${p.last_store ? ' en ' + p.last_store : ''}` }
    }
    const editHint = computed(() => {
      const p = editing.value && findPrice(prices.value, editing.value.name)
      if (!p) return ''
      return `Última vez ${formatMoney(p.last_price)}${p.last_store ? ' en ' + p.last_store : ''} · el más barato ${formatMoney(p.min_price)}${p.min_store ? ' en ' + p.min_store : ''}`
    })

    const defaultCategory = () => {
      const c = expenseCategories.value.find(x => /mercado|supermercado|alimenta|comida|v[ií]veres|despensa/i.test(x.name))
      return c ? c.id : null
    }
    const openCheckout = async () => {
      checkoutError.value = ''
      if (!accounts.value.length) await loadRefs()
      checkout.value = {
        amount: totals.value.inCart,
        store: '',
        account_id: accounts.value[0] ? Number(accounts.value[0].id) : null,
        category_id: defaultCategory(),
        date: todayIso()
      }
    }

    const confirmCheckout = async () => {
      const c = checkout.value
      if (!c.account_id) { checkoutError.value = 'Elige con qué pagaste.'; return }
      if (!(Number(c.amount) > 0)) { checkoutError.value = 'El total debe ser mayor a cero.'; return }
      busy.value = true
      checkoutError.value = ''
      const bought = active.value.items.filter(i => i.checked)
      const store = c.store.trim()
      try {
        // 1) El gasto, por el flujo normal (sin red queda en la cola).
        const res = await fetch(`${API_BASE}/transactions.php`, {
          method: 'POST',
          headers: headers(),
          body: JSON.stringify({
            account_id: c.account_id,
            category_id: c.category_id,
            type: 'egreso',
            amount: Number(c.amount),
            description: `Compra: ${active.value.name}${store ? ' en ' + store : ''}`,
            date: c.date
          })
        })
        const data = await res.json().catch(() => ({}))
        if (!res.ok) throw new Error(data.error || 'No se pudo registrar el gasto.')
        // 2) Los precios y quitar lo comprado.
        send('shopping.php?action=purchased', 'POST', {
          items: bought.map(i => ({ uuid: i.uuid, name: i.name, quantity: i.quantity, unit: i.unit, price: i.price })),
          store,
          date: c.date
        })
        prices.value = mergePurchaseIntoPrices(prices.value, bought, store, c.date)
        active.value.items = active.value.items.filter(i => !i.checked)
        save()
        checkout.value = null
      } catch (e) {
        checkoutError.value = e.message
      } finally {
        busy.value = false
      }
    }

    const fmtQty = (it) => {
      const q = Number(it.quantity)
      const qs = Number.isInteger(q) ? String(q) : q.toLocaleString('es-CO')
      return it.unit ? `${qs} ${it.unit}` : `${qs} und`
    }
    const fmtDate = (s) => s ? new Date(s + 'T00:00:00').toLocaleDateString('es-ES', { day: 'numeric', month: 'short' }) : ''

    const reload = () => { lists.value = []; prices.value = []; loadLocal(); load(); loadRefs() }
    watch(activeUuid, save)
    onMounted(() => {
      reload()
      window.addEventListener('workspace-changed', reload)
      window.addEventListener('abaco-synced', load)
    })
    onUnmounted(() => {
      window.removeEventListener('workspace-changed', reload)
      window.removeEventListener('abaco-synced', load)
    })

    return {
      tab, lists, prices, activeUuid, active, draft, draftHint, editing, editHint, checkout, checkoutError, busy,
      priceSearch, filteredPrices, accounts, expenseCategories, knownStores, sortedItems, totals,
      addItem, toggle, editItem, saveEdit, removeItem, newList, renameList, deleteList, hint,
      openCheckout, confirmCheckout, itemCost, fmtQty, fmtDate, formatMoney
    }
  }
}
</script>

<style scoped>
.muted { color: var(--text-muted); font-size: 13px; }
.small { font-size: 12px; }
.error-text { color: var(--color-danger); font-size: 13px; margin: 0; }
.empty { text-align: center; padding: 22px 16px; color: var(--text-muted); font-size: 14px; border: 1px dashed var(--card-border); border-radius: 12px; margin-bottom: 12px; }

.tabs { display: flex; gap: 6px; margin-bottom: 14px; }
.tabs button {
  flex: 1; height: 40px; border-radius: 10px; border: 1px solid var(--card-border); background: transparent;
  color: var(--text-secondary); font-weight: 600; cursor: pointer; display: flex; align-items: center; justify-content: center; gap: 6px;
}
.tabs button.active { background: var(--accent-soft); border-color: var(--color-primary); color: var(--text-primary); }

.list-picker { display: flex; gap: 8px; margin-bottom: 10px; }
.list-picker select { flex: 1; min-width: 0; }
.icon-btn { background: transparent; border: 1px solid var(--card-border); color: var(--text-secondary); width: 40px; height: 40px; border-radius: 10px; cursor: pointer; flex-shrink: 0; }

.add-bar { display: flex; gap: 8px; padding: 10px; margin-bottom: 6px; }
.add-bar input { flex: 1; min-width: 0; }
.add-bar button { width: 48px; flex-shrink: 0; }
.draft-hint { font-size: 12.5px; color: var(--text-secondary); margin: 0 0 10px 4px; }
.draft-hint i { color: #eab308; }

.items { display: flex; flex-direction: column; gap: 8px; margin: 10px 0 14px; }
.item { display: flex; align-items: center; gap: 10px; padding: 10px 12px; }
.item.checked { opacity: 0.62; }
.item.checked .item-name { text-decoration: line-through; }
.check { background: none; border: none; font-size: 22px; color: var(--color-primary); cursor: pointer; padding: 4px; flex-shrink: 0; }
.item-main { flex: 1; display: flex; flex-direction: column; min-width: 0; cursor: pointer; }
.item-name { color: var(--text-primary); font-weight: 600; font-size: 14.5px; }
.item-qty { color: var(--text-muted); font-size: 12.5px; }
.item-hint { font-size: 12px; color: var(--text-muted); margin-top: 2px; }
.item-hint.good { color: var(--color-success); }
.item-hint.warn { color: #eab308; }
.item-cost { color: var(--text-primary); font-size: 14px; font-variant-numeric: tabular-nums; }

.totals { padding: 14px; display: flex; flex-direction: column; gap: 8px; margin-bottom: 20px; }
.tot-row { display: flex; justify-content: space-between; color: var(--text-secondary); font-size: 14px; }
.tot-row.cart { color: var(--text-primary); font-size: 16px; }
.pay { margin-top: 4px; }

.price-search { width: 100%; margin-bottom: 12px; }
.price-card { padding: 12px 14px; margin-bottom: 8px; display: flex; flex-direction: column; gap: 4px; }
.price-head { display: flex; justify-content: space-between; align-items: center; color: var(--text-primary); }
.change { font-size: 12.5px; font-weight: 700; }
.change.up { color: var(--color-danger); }
.change.down { color: var(--color-success); }
.price-line { font-size: 13px; color: var(--text-secondary); }
.price-line.best { color: var(--color-success); }
.stores { display: flex; flex-wrap: wrap; gap: 6px; margin: 2px 0; }
.store-chip { font-size: 12px; padding: 3px 9px; border-radius: 12px; border: 1px solid var(--card-border); color: var(--text-secondary); }

.form-row { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
.modal-actions { display: flex; gap: 8px; }
.modal-actions button { flex: 1; }
.danger { color: var(--color-danger); }
</style>
