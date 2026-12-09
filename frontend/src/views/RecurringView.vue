<template>
  <div class="recurring-container fade-in">
    <div class="view-header">
      <h1 class="view-title">Gastos e ingresos fijos</h1>
      <p class="view-subtitle">Renta, internet, salario... se registran solos cuando llega su fecha.</p>
    </div>

    <div class="rec-summary glass-card">
      <div>
        <span class="rec-label">Fijos al mes (gastos)</span>
        <strong class="amount-negative">{{ formatMoney(monthlyExpense) }}</strong>
      </div>
      <div>
        <span class="rec-label">Fijos al mes (ingresos)</span>
        <strong class="amount-positive">{{ formatMoney(monthlyIncome) }}</strong>
      </div>
      <button class="btn-primary" @click="openModal()">
        <i class="fa-solid fa-plus"></i> Nuevo fijo
      </button>
    </div>

    <p v-if="notice" class="rec-notice">{{ notice }}</p>

    <div v-if="loading" class="rec-empty">Cargando...</div>
    <div v-else-if="items.length === 0" class="rec-empty">
      Aún no tienes gastos fijos. Agrega la renta, el internet o tu salario y Ábaco los registrará cada período.
    </div>

    <div v-else class="rec-list">
      <div v-for="r in items" :key="r.id" class="glass-card rec-item" :class="{ paused: !r.active }">
        <div class="rec-dot" :style="{ background: r.category_color || 'var(--color-primary)' }"></div>
        <div class="rec-main">
          <strong>{{ r.description }}</strong>
          <span class="rec-meta">
            {{ frequencyLabel(r.frequency) }} · {{ r.account_name || 'Cuenta' }} · {{ r.category_name || 'Sin categoría' }}
          </span>
          <span class="rec-meta">
            <template v-if="r.active">
              Próximo: {{ formatDate(r.next_due_date) }}
              <span v-if="!r.auto_post"> · te lo recuerdo, no se registra solo</span>
            </template>
            <template v-else>En pausa</template>
          </span>
        </div>
        <div class="rec-side">
          <strong :class="r.type === 'ingreso' ? 'amount-positive' : 'amount-negative'">
            {{ r.type === 'ingreso' ? '+' : '-' }}{{ formatMoney(r.amount) }}
          </strong>
          <div class="rec-actions">
            <button class="icon-btn" :title="r.active ? 'Pausar' : 'Reanudar'" @click="toggleActive(r)">
              <i :class="r.active ? 'fa-solid fa-pause' : 'fa-solid fa-play'"></i>
            </button>
            <button class="icon-btn" title="Editar" @click="openModal(r)"><i class="fa-solid fa-pen"></i></button>
            <button class="icon-btn danger" title="Eliminar" @click="remove(r)"><i class="fa-solid fa-trash"></i></button>
          </div>
        </div>
      </div>
    </div>

    <div v-if="showModal" class="modal-overlay" @click.self="showModal = false">
      <div class="glass-card modal-content">
        <div class="modal-header">
          <h3>{{ editing ? 'Editar fijo' : 'Nuevo gasto o ingreso fijo' }}</h3>
          <button class="btn-close" @click="showModal = false">&times;</button>
        </div>
        <form class="modal-form" @submit.prevent="save">
          <div class="type-switch">
            <button type="button" :class="{ active: form.type === 'egreso' }" @click="form.type = 'egreso'">Gasto</button>
            <button type="button" :class="{ active: form.type === 'ingreso' }" @click="form.type = 'ingreso'">Ingreso</button>
          </div>
          <div class="form-group">
            <label for="rec-desc">Nombre</label>
            <input id="rec-desc" v-model="form.description" placeholder="Ej: Renta, Internet, Netflix, Salario" required />
          </div>
          <div class="form-row">
            <div class="form-group">
              <label for="rec-amount">Monto</label>
              <input id="rec-amount" type="number" min="0" step="any" v-model.number="form.amount" required />
            </div>
            <div class="form-group">
              <label for="rec-freq">Frecuencia</label>
              <select id="rec-freq" v-model="form.frequency">
                <option value="mensual">Mensual</option>
                <option value="quincenal">Quincenal</option>
                <option value="semanal">Semanal</option>
                <option value="anual">Anual</option>
                <option value="diario">Diario</option>
              </select>
            </div>
          </div>
          <div class="form-row">
            <div class="form-group">
              <label for="rec-account">Cuenta / tarjeta</label>
              <select id="rec-account" v-model.number="form.account_id" required>
                <option disabled value="">Elige una cuenta</option>
                <option v-for="a in accounts" :key="a.id" :value="a.id">{{ a.name }}</option>
              </select>
            </div>
            <div class="form-group">
              <label for="rec-cat">Categoría</label>
              <select id="rec-cat" v-model.number="form.category_id" required>
                <option disabled value="">Elige una categoría</option>
                <option v-for="c in filteredCategories" :key="c.id" :value="c.id">{{ c.name }}</option>
              </select>
            </div>
          </div>
          <div class="form-group">
            <label for="rec-start">{{ editing ? 'Fecha de inicio' : 'Primer cobro' }}</label>
            <input id="rec-start" type="date" v-model="form.start_date" required />
            <small v-if="isPastStart" class="rec-hint">
              Como la fecha ya pasó, se registrarán de una vez los cobros vencidos (máximo 12).
            </small>
          </div>
          <label class="check-row">
            <input type="checkbox" v-model="form.auto_post" />
            Registrarlo solo cuando llegue la fecha
          </label>
          <p v-if="error" class="rec-error">{{ error }}</p>
          <button type="submit" class="btn-primary" :disabled="saving">
            {{ saving ? 'Guardando...' : 'Guardar' }}
          </button>
        </form>
      </div>
    </div>
  </div>
</template>

<script>
import { ref, computed, onMounted } from 'vue'
import { API_BASE } from '../config.js'
import { formatMoney } from '../utils/money.js'
import { monthlyEquivalent } from '../utils/recurring.js'

const today = () => {
  const d = new Date()
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
}

export default {
  name: 'RecurringView',
  setup() {
    const items = ref([])
    const accounts = ref([])
    const categories = ref([])
    const loading = ref(true)
    const showModal = ref(false)
    const editing = ref(null)
    const saving = ref(false)
    const error = ref('')
    const notice = ref('')
    const emptyForm = () => ({
      type: 'egreso', description: '', amount: '', frequency: 'mensual',
      account_id: '', category_id: '', start_date: today(), auto_post: true
    })
    const form = ref(emptyForm())

    const headers = () => ({
      'Content-Type': 'application/json',
      'Authorization': `Bearer ${localStorage.getItem('token')}`,
      'X-Workspace': localStorage.getItem('active_workspace') || 'personal'
    })

    const load = async () => {
      loading.value = true
      try {
        const [r, a, c] = await Promise.all([
          fetch(`${API_BASE}/recurrences.php`, { headers: headers() }),
          fetch(`${API_BASE}/accounts.php`, { headers: headers() }),
          fetch(`${API_BASE}/categories.php`, { headers: headers() })
        ])
        if (r.ok) items.value = await r.json()
        if (a.ok) accounts.value = await a.json()
        if (c.ok) categories.value = await c.json()
      } catch (e) {
        console.error('Error al cargar los fijos:', e)
      } finally {
        loading.value = false
      }
    }

    const filteredCategories = computed(() => categories.value.filter(c => c.type === form.value.type))
    const isPastStart = computed(() => !editing.value && form.value.start_date && form.value.start_date < today())
    const active = computed(() => items.value.filter(i => i.active))
    const monthlyExpense = computed(() => active.value.filter(i => i.type !== 'ingreso').reduce((s, i) => s + monthlyEquivalent(i.amount, i.frequency), 0))
    const monthlyIncome = computed(() => active.value.filter(i => i.type === 'ingreso').reduce((s, i) => s + monthlyEquivalent(i.amount, i.frequency), 0))

    const openModal = (r = null) => {
      error.value = ''
      editing.value = r
      form.value = r
        ? { type: r.type, description: r.description, amount: r.amount, frequency: r.frequency,
            account_id: r.account_id, category_id: r.category_id, start_date: r.start_date, auto_post: !!r.auto_post }
        : emptyForm()
      showModal.value = true
    }

    const announce = (data, fallback) => {
      notice.value = data.posted > 0
        ? `${fallback} Se registraron ${data.posted} movimiento(s) vencido(s).`
        : fallback
      setTimeout(() => { notice.value = '' }, 5000)
    }

    const save = async () => {
      saving.value = true
      error.value = ''
      try {
        const url = editing.value ? `${API_BASE}/recurrences.php?id=${editing.value.id}` : `${API_BASE}/recurrences.php`
        const res = await fetch(url, {
          method: editing.value ? 'PUT' : 'POST',
          headers: headers(),
          body: JSON.stringify({ ...form.value, auto_post: form.value.auto_post ? 1 : 0 })
        })
        const data = await res.json()
        if (!res.ok) throw new Error(data.error || 'No se pudo guardar.')
        showModal.value = false
        announce(data, 'Guardado.')
        await load()
      } catch (e) {
        error.value = e.message
      } finally {
        saving.value = false
      }
    }

    const toggleActive = async (r) => {
      const res = await fetch(`${API_BASE}/recurrences.php?id=${r.id}`, {
        method: 'PUT', headers: headers(), body: JSON.stringify({ active: r.active ? 0 : 1 })
      })
      if (res.ok) announce(await res.json(), r.active ? 'En pausa.' : 'Reanudado.')
      await load()
    }

    const remove = async (r) => {
      if (!confirm(`¿Eliminar "${r.description}"? Los movimientos que ya se registraron se conservan.`)) return
      await fetch(`${API_BASE}/recurrences.php?id=${r.id}`, { method: 'DELETE', headers: headers() })
      await load()
    }

    const frequencyLabel = (f) => ({ diario: 'Diario', semanal: 'Semanal', quincenal: 'Quincenal', mensual: 'Mensual', anual: 'Anual' }[f] || f)
    const formatDate = (s) => s ? new Date(s + 'T00:00:00').toLocaleDateString('es-ES', { day: 'numeric', month: 'short', year: 'numeric' }) : ''

    onMounted(load)

    return {
      items, accounts, loading, showModal, editing, saving, error, notice, form,
      filteredCategories, isPastStart, monthlyExpense, monthlyIncome,
      openModal, save, toggleActive, remove, frequencyLabel, formatDate, formatMoney
    }
  }
}
</script>

<style scoped>
.rec-summary {
  display: flex;
  gap: 20px;
  align-items: center;
  flex-wrap: wrap;
  padding: 16px 18px;
  margin-bottom: 16px;
}
.rec-summary > div { display: flex; flex-direction: column; flex: 1 1 140px; }
.rec-summary strong { font-size: 20px; }
.rec-label { font-size: 11px; color: var(--text-secondary); font-weight: 600; text-transform: uppercase; letter-spacing: 0.4px; }
.rec-notice {
  background: var(--accent-soft);
  border: 1px solid var(--accent-ring);
  color: var(--text-primary);
  padding: 10px 14px;
  border-radius: 10px;
  font-size: 13px;
  margin-bottom: 12px;
}
.rec-empty {
  text-align: center;
  padding: 30px 16px;
  color: var(--text-muted);
  font-size: 14px;
  border: 1px dashed var(--card-border);
  border-radius: 12px;
}
.rec-list { display: flex; flex-direction: column; gap: 10px; }
.rec-item { display: flex; align-items: center; gap: 12px; padding: 14px 16px; }
.rec-item.paused { opacity: 0.55; }
.rec-dot { width: 10px; height: 10px; border-radius: 50%; flex-shrink: 0; }
.rec-main { display: flex; flex-direction: column; flex: 1; min-width: 0; }
.rec-main strong { font-size: 14.5px; color: var(--text-primary); }
.rec-meta { font-size: 12px; color: var(--text-muted); }
.rec-side { display: flex; flex-direction: column; align-items: flex-end; gap: 6px; }
.rec-actions { display: flex; gap: 4px; }
.icon-btn {
  background: transparent;
  border: 1px solid var(--card-border);
  color: var(--text-secondary);
  width: 30px;
  height: 30px;
  border-radius: 8px;
  cursor: pointer;
}
.icon-btn.danger:hover { color: var(--color-danger); border-color: var(--color-danger); }
.type-switch { display: flex; gap: 8px; }
.type-switch button {
  flex: 1;
  height: 38px;
  border-radius: 8px;
  border: 1px solid var(--card-border);
  background: transparent;
  color: var(--text-secondary);
  font-weight: 600;
  cursor: pointer;
}
.type-switch button.active { background: var(--accent-soft); border-color: var(--color-primary); color: var(--text-primary); }
.form-row { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
.check-row { display: flex; align-items: center; gap: 8px; font-size: 13px; color: var(--text-secondary); }
.check-row input { width: auto; }
.rec-hint { font-size: 11.5px; color: var(--text-muted); }
.rec-error { color: var(--color-danger); font-size: 13px; margin: 0; }
@media (max-width: 600px) {
  .form-row { grid-template-columns: 1fr; }
  .rec-item { flex-wrap: wrap; }
  .rec-side { width: 100%; flex-direction: row; justify-content: space-between; align-items: center; }
}
</style>
