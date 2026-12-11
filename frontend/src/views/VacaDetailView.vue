<template>
  <div class="vaca-detail fade-in">
    <router-link to="/vacas" class="back-link"><i class="fa-solid fa-chevron-left"></i> Mis vacas</router-link>

    <div v-if="loading && !vaca" class="empty">Cargando...</div>
    <div v-else-if="error && !vaca" class="empty">{{ error }}</div>

    <template v-else-if="vaca">
      <div class="view-header head-row">
        <div>
          <h1 class="view-title">{{ vaca.name }}</h1>
          <p class="view-subtitle">{{ vaca.members.length }} personas · total gastado {{ formatMoney(vaca.total) }}</p>
        </div>
      </div>

      <!-- Invitar -->
      <div class="glass-card invite-card" :class="{ highlight: justCreated }">
        <div class="invite-text">
          <strong>{{ justCreated ? '¡Lista! Ahora invita a tus amigos' : 'Invitar amigos' }}</strong>
          <span class="muted">Comparte el enlace o el código <b class="code">{{ vaca.code }}</b>. Cada uno entra con su cuenta de Ábaco.</span>
        </div>
        <div class="invite-actions">
          <button class="btn-primary" @click="share"><i class="fa-solid fa-share-nodes"></i> {{ canShare ? 'Compartir' : 'Copiar enlace' }}</button>
          <button class="btn-secondary" @click="showGuest = true"><i class="fa-solid fa-user-plus"></i> Anotar a alguien</button>
        </div>
        <span v-if="copied" class="copied">Enlace copiado</span>
      </div>

      <!-- Mi resumen -->
      <div class="glass-card me-card" :class="balanceClass(myBalance)">
        <span class="muted">Tu saldo</span>
        <strong class="me-amount">{{ myBalance > 0.009 ? 'Te deben ' : myBalance < -0.009 ? 'Debes ' : '' }}{{ Math.abs(myBalance) >= 0.01 ? formatMoney(Math.abs(myBalance)) : 'Estás a paz y salvo' }}</strong>
        <button class="btn-primary add-expense" @click="openExpense"><i class="fa-solid fa-plus"></i> Agregar gasto</button>
      </div>

      <!-- Quién le paga a quién -->
      <div class="section">
        <h2 class="section-title">Para quedar a paz y salvo</h2>
        <div v-if="!vaca.plan.length" class="empty small">
          <i class="fa-solid fa-circle-check"></i> Nadie le debe a nadie.
        </div>
        <div v-else class="plan">
          <div v-for="(p, i) in vaca.plan" :key="i" class="glass-card plan-row" :class="{ mine: p.from === vaca.me || p.to === vaca.me }">
            <span class="plan-who">
              <strong>{{ memberName(p.from) }}</strong>
              <i class="fa-solid fa-arrow-right"></i>
              <strong>{{ memberName(p.to) }}</strong>
            </span>
            <strong class="plan-amount">{{ formatMoney(p.amount) }}</strong>
            <button class="btn-secondary plan-btn" @click="settle(p)" :disabled="busy">Ya pagó</button>
          </div>
        </div>
      </div>

      <!-- Saldos -->
      <div class="section">
        <h2 class="section-title">Saldos</h2>
        <div class="glass-card members">
          <div v-for="m in vaca.members" :key="m.id" class="member-row">
            <span class="avatar" :style="{ background: avatarColor(m.id) }">{{ initials(m.name) }}</span>
            <span class="member-name">
              {{ m.name }}<span v-if="m.is_me" class="muted"> (tú)</span>
              <small v-if="m.is_guest" class="muted">sin cuenta todavía</small>
            </span>
            <span class="member-bal" :class="balanceClass(m.balance)">
              {{ m.balance > 0.009 ? '+' : m.balance < -0.009 ? '-' : '' }}{{ formatMoney(Math.abs(m.balance)) }}
            </span>
          </div>
        </div>
      </div>

      <!-- Gastos -->
      <div class="section">
        <h2 class="section-title">Gastos</h2>
        <div v-if="!vaca.expenses.length" class="empty small">Todavía no hay gastos. El que pague algo, que lo anote.</div>
        <div v-else class="expenses">
          <div v-for="e in vaca.expenses" :key="e.id" class="glass-card expense-row">
            <div class="expense-main">
              <strong>{{ e.description }}</strong>
              <span class="muted">
                {{ e.paid_by === vaca.me ? 'Pagaste tú' : 'Pagó ' + memberName(e.paid_by) }} · {{ formatDate(e.date) }} ·
                {{ e.split_among.length === vaca.members.length ? 'entre todos' : 'entre ' + e.split_among.map(memberName).join(', ') }}
              </span>
            </div>
            <div class="expense-side">
              <strong>{{ formatMoney(e.amount) }}</strong>
              <small v-if="e.my_share > 0" class="muted">tu parte {{ formatMoney(e.my_share) }}</small>
            </div>
            <button class="icon-btn" title="Eliminar gasto" @click="removeExpense(e)"><i class="fa-solid fa-trash"></i></button>
          </div>
        </div>
      </div>

      <!-- Pagos registrados -->
      <div v-if="vaca.settlements.length" class="section">
        <h2 class="section-title">Pagos entre ustedes</h2>
        <div class="expenses">
          <div v-for="s in vaca.settlements" :key="s.id" class="glass-card expense-row">
            <div class="expense-main">
              <strong>{{ settlementText(s) }}</strong>
              <span class="muted">{{ formatDate(s.date) }}</span>
            </div>
            <div class="expense-side"><strong>{{ formatMoney(s.amount) }}</strong></div>
            <button class="icon-btn" title="Deshacer pago" @click="removeSettlement(s)"><i class="fa-solid fa-rotate-left"></i></button>
          </div>
        </div>
      </div>

      <button v-if="vaca.is_owner" class="delete-link" @click="removeVaca">Eliminar esta vaca</button>
    </template>

    <!-- Agregar gasto -->
    <div v-if="showExpense" class="modal-overlay" @click.self="showExpense = false">
      <div class="glass-card modal-content">
        <div class="modal-header">
          <h3>Agregar gasto</h3>
          <button class="btn-close" @click="showExpense = false">&times;</button>
        </div>
        <form class="modal-form" @submit.prevent="saveExpense">
          <div class="form-group">
            <label for="e-desc">¿En qué?</label>
            <input id="e-desc" v-model="form.description" placeholder="Ej: Gasolina, Hotel, Mercado" required />
          </div>
          <div class="form-row">
            <div class="form-group">
              <label for="e-amount">Monto</label>
              <input id="e-amount" type="number" min="0" step="any" inputmode="decimal" v-model.number="form.amount" required />
            </div>
            <div class="form-group">
              <label for="e-paid">¿Quién pagó?</label>
              <select id="e-paid" v-model.number="form.paid_by">
                <option v-for="m in vaca.members" :key="m.id" :value="m.id">{{ m.is_me ? m.name + ' (yo)' : m.name }}</option>
              </select>
            </div>
          </div>
          <div class="form-group">
            <div class="split-head">
              <label>¿Entre quiénes se divide?</label>
              <button type="button" class="link-btn" @click="toggleAll">{{ form.split_among.length === vaca.members.length ? 'Ninguno' : 'Todos' }}</button>
            </div>
            <div class="split-list">
              <label v-for="m in vaca.members" :key="m.id" class="split-item" :class="{ on: form.split_among.includes(m.id) }">
                <input type="checkbox" :value="m.id" v-model="form.split_among" />
                {{ m.name }}
              </label>
            </div>
            <small v-if="form.amount > 0 && form.split_among.length" class="muted">
              {{ formatMoney(form.amount / form.split_among.length) }} por persona
            </small>
          </div>
          <div class="form-group">
            <label for="e-date">Fecha</label>
            <input id="e-date" type="date" v-model="form.date" />
          </div>
          <p v-if="formError" class="error-text">{{ formError }}</p>
          <button type="submit" class="btn-primary" :disabled="busy">{{ busy ? 'Guardando...' : 'Guardar gasto' }}</button>
        </form>
      </div>
    </div>

    <!-- Anotar a alguien sin cuenta -->
    <div v-if="showGuest" class="modal-overlay" @click.self="showGuest = false">
      <div class="glass-card modal-content">
        <div class="modal-header">
          <h3>Anotar a alguien</h3>
          <button class="btn-close" @click="showGuest = false">&times;</button>
        </div>
        <form class="modal-form" @submit.prevent="addGuest">
          <div class="form-group">
            <label for="g-name">Nombre</label>
            <input id="g-name" v-model="guestName" placeholder="Ej: Caro" required />
            <small class="muted">No necesita tener Ábaco. Si después se une con el enlace, elige este nombre y se queda con sus gastos.</small>
          </div>
          <p v-if="formError" class="error-text">{{ formError }}</p>
          <button type="submit" class="btn-primary" :disabled="busy">Agregar</button>
        </form>
      </div>
    </div>
  </div>
</template>

<script>
import { ref, computed, onMounted, onUnmounted } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { API_BASE } from '../config.js'
import { formatMoney } from '../utils/money.js'

const COLORS = ['#3b82f6', '#10b981', '#f59e0b', '#ec4899', '#8b5cf6', '#14b8a6', '#ef4444', '#6366f1']
const todayIso = () => {
  const d = new Date()
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
}

export default {
  name: 'VacaDetailView',
  setup() {
    const route = useRoute()
    const router = useRouter()
    const vaca = ref(null)
    const loading = ref(true)
    const error = ref('')
    const busy = ref(false)
    const showExpense = ref(false)
    const showGuest = ref(false)
    const guestName = ref('')
    const formError = ref('')
    const copied = ref(false)
    const justCreated = ref(route.query.nueva === '1')
    const form = ref({ description: '', amount: '', paid_by: null, split_among: [], date: todayIso() })
    const canShare = typeof navigator !== 'undefined' && !!navigator.share

    const id = computed(() => Number(route.params.id))
    const headers = () => ({ 'Content-Type': 'application/json', 'Authorization': `Bearer ${localStorage.getItem('token')}` })

    const load = async (silent = false) => {
      if (!silent) loading.value = true
      try {
        const res = await fetch(`${API_BASE}/vacas.php?id=${id.value}`, { headers: headers() })
        const data = await res.json()
        if (!res.ok) throw new Error(data.error || 'No se pudo abrir la vaca.')
        vaca.value = data
        error.value = ''
      } catch (e) {
        error.value = e.message
      } finally {
        loading.value = false
      }
    }

    // Lo que anotan los demás aparece solo: se refresca cada 15 s mientras la
    // pantalla está visible.
    let timer = null
    const tick = () => { if (document.visibilityState === 'visible' && !showExpense.value) load(true) }

    const myBalance = computed(() => vaca.value?.members.find(m => m.is_me)?.balance || 0)
    const memberName = (mid) => {
      const m = vaca.value?.members.find(x => x.id === mid)
      if (!m) return '¿?'
      return m.is_me ? 'Tú' : m.name
    }

    const post = async (action, body) => {
      busy.value = true
      formError.value = ''
      try {
        const res = await fetch(`${API_BASE}/vacas.php?action=${action}&id=${id.value}`, { method: 'POST', headers: headers(), body: JSON.stringify(body) })
        const data = await res.json()
        if (!res.ok) throw new Error(data.error || 'No se pudo guardar.')
        await load(true)
        return true
      } catch (e) {
        formError.value = e.message
        return false
      } finally {
        busy.value = false
      }
    }

    const del = async (query) => {
      await fetch(`${API_BASE}/vacas.php?id=${id.value}&${query}`, { method: 'DELETE', headers: headers() })
      await load(true)
    }

    const openExpense = () => {
      formError.value = ''
      form.value = { description: '', amount: '', paid_by: vaca.value.me, split_among: vaca.value.members.map(m => m.id), date: todayIso() }
      showExpense.value = true
    }
    const toggleAll = () => {
      form.value.split_among = form.value.split_among.length === vaca.value.members.length ? [] : vaca.value.members.map(m => m.id)
    }
    const saveExpense = async () => { if (await post('expense', form.value)) showExpense.value = false }
    const addGuest = async () => {
      if (await post('guest', { name: guestName.value })) { showGuest.value = false; guestName.value = '' }
    }
    const settle = async (p) => {
      if (!confirm(p.from === vaca.value.me ? `¿Ya le pagaste ${formatMoney(p.amount)} a ${memberName(p.to)}?` : `¿${memberName(p.from)} ya ${p.to === vaca.value.me ? 'te pagó' : 'le pagó a ' + memberName(p.to)} ${formatMoney(p.amount)}?`)) return
      await post('settle', { from: p.from, to: p.to, amount: p.amount })
    }
    const removeExpense = async (e) => { if (confirm(`¿Eliminar "${e.description}"?`)) await del(`expense_id=${e.id}`) }
    const removeSettlement = async (s) => { if (confirm('¿Deshacer este pago?')) await del(`settlement_id=${s.id}`) }
    const removeVaca = async () => {
      if (!confirm('¿Eliminar la vaca para todos? Se borran sus gastos y pagos.')) return
      await fetch(`${API_BASE}/vacas.php?id=${id.value}`, { method: 'DELETE', headers: headers() })
      router.push('/vacas')
    }

    const inviteLink = () => `${window.location.origin}${window.location.pathname}#/vacas/unirse/${vaca.value.code}`
    const share = async () => {
      const url = inviteLink()
      const text = `Únete a la vaca "${vaca.value.name}" en Ábaco para anotar los gastos y saber quién le debe a quién. Código: ${vaca.value.code}`
      if (canShare) {
        try { await navigator.share({ title: vaca.value.name, text, url }) } catch (e) { /* el usuario canceló */ }
        return
      }
      try {
        await navigator.clipboard.writeText(`${text}\n${url}`)
        copied.value = true
        setTimeout(() => { copied.value = false }, 2500)
      } catch (e) {
        window.prompt('Copia este enlace:', url)
      }
    }

    const settlementText = (s) => {
      if (s.from === vaca.value.me) return `Le pagaste a ${memberName(s.to)}`
      return `${memberName(s.from)} te pagó`.replace(' te pagó', s.to === vaca.value.me ? ' te pagó' : ` le pagó a ${memberName(s.to)}`)
    }
    const balanceClass = (b) => b > 0.009 ? 'pos' : b < -0.009 ? 'neg' : 'zero'
    const initials = (n) => n.split(/\s+/).map(p => p[0]).join('').slice(0, 2).toUpperCase()
    const avatarColor = (mid) => COLORS[mid % COLORS.length]
    const formatDate = (s) => new Date(s + 'T00:00:00').toLocaleDateString('es-ES', { day: 'numeric', month: 'short' })

    onMounted(() => {
      load()
      timer = setInterval(tick, 15000)
      if (justCreated.value) router.replace({ path: route.path })
    })
    onUnmounted(() => clearInterval(timer))

    return {
      vaca, loading, error, busy, showExpense, showGuest, guestName, formError, copied, justCreated, form, canShare,
      myBalance, memberName, openExpense, toggleAll, saveExpense, addGuest, settle,
      removeExpense, removeSettlement, removeVaca, share, settlementText, balanceClass, initials, avatarColor, formatDate, formatMoney
    }
  }
}
</script>

<style scoped>
.back-link { display: inline-flex; align-items: center; gap: 6px; color: var(--text-secondary); text-decoration: none; font-size: 13px; margin-bottom: 10px; }
.muted { color: var(--text-muted); font-size: 12.5px; }
.error-text { color: var(--color-danger); font-size: 13px; margin: 0; }
.empty { text-align: center; padding: 26px 16px; color: var(--text-muted); font-size: 14px; border: 1px dashed var(--card-border); border-radius: 12px; }
.empty.small { padding: 16px; font-size: 13px; }
.empty.small i { color: var(--color-success); margin-right: 4px; }

.invite-card { padding: 16px; margin-bottom: 14px; display: flex; flex-direction: column; gap: 12px; }
.invite-card.highlight { border-color: var(--color-primary); box-shadow: 0 0 0 1px var(--color-primary); }
.invite-text { display: flex; flex-direction: column; gap: 4px; }
.invite-text strong { color: var(--text-primary); font-size: 15px; }
.code { letter-spacing: 1.5px; color: var(--text-primary); }
.invite-actions { display: flex; gap: 8px; flex-wrap: wrap; }
.invite-actions button { flex: 1 1 150px; }
.copied { font-size: 12px; color: var(--color-success); }

.me-card { padding: 16px; margin-bottom: 20px; display: flex; flex-direction: column; gap: 4px; }
.me-amount { font-size: 22px; color: var(--text-primary); }
.me-card.pos .me-amount { color: var(--color-success); }
.me-card.neg .me-amount { color: var(--color-danger); }
.add-expense { margin-top: 10px; }

.section { margin-bottom: 20px; }
.section-title { font-size: 16px; font-weight: 700; color: var(--text-primary); margin: 0 0 10px; }
.plan { display: flex; flex-direction: column; gap: 8px; }
.plan-row { display: flex; align-items: center; gap: 10px; padding: 12px 14px; flex-wrap: wrap; }
.plan-row.mine { border-color: var(--color-primary); }
.plan-who { display: flex; align-items: center; gap: 8px; flex: 1 1 160px; color: var(--text-primary); font-size: 14px; }
.plan-who i { color: var(--text-muted); font-size: 12px; }
.plan-amount { color: var(--text-primary); font-size: 15px; }
.plan-btn { height: 34px; padding: 0 12px; font-size: 12.5px; }

.members { padding: 6px 14px; }
.member-row { display: flex; align-items: center; gap: 10px; padding: 10px 0; border-bottom: 1px solid var(--card-border); }
.member-row:last-child { border-bottom: none; }
.avatar { width: 32px; height: 32px; border-radius: 50%; display: flex; align-items: center; justify-content: center; color: #fff; font-size: 12px; font-weight: 700; flex-shrink: 0; }
.member-name { flex: 1; display: flex; flex-direction: column; color: var(--text-primary); font-size: 14px; min-width: 0; }
.member-bal { font-weight: 700; font-size: 14px; font-variant-numeric: tabular-nums; }
.member-bal.pos { color: var(--color-success); }
.member-bal.neg { color: var(--color-danger); }
.member-bal.zero { color: var(--text-muted); }

.expenses { display: flex; flex-direction: column; gap: 8px; }
.expense-row { display: flex; align-items: center; gap: 10px; padding: 12px 14px; }
.expense-main { flex: 1; display: flex; flex-direction: column; min-width: 0; }
.expense-main strong { color: var(--text-primary); font-size: 14px; }
.expense-side { display: flex; flex-direction: column; align-items: flex-end; }
.expense-side strong { color: var(--text-primary); font-size: 14px; }
.icon-btn { background: transparent; border: 1px solid var(--card-border); color: var(--text-secondary); width: 30px; height: 30px; border-radius: 8px; cursor: pointer; flex-shrink: 0; }

.form-row { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
.split-head { display: flex; justify-content: space-between; align-items: center; }
.link-btn { background: none; border: none; color: var(--color-primary); font-size: 12.5px; cursor: pointer; font-weight: 600; }
.split-list { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 6px; }
.split-item {
  display: inline-flex; align-items: center; gap: 6px; padding: 6px 12px; border-radius: 20px;
  border: 1px solid var(--card-border); font-size: 13px; color: var(--text-secondary); cursor: pointer;
}
.split-item.on { border-color: var(--color-primary); background: var(--accent-soft); color: var(--text-primary); }
.split-item input { width: auto; margin: 0; }
.delete-link { background: none; border: none; color: var(--color-danger); font-size: 13px; cursor: pointer; margin: 10px 0 20px; }
@media (max-width: 600px) {
  .form-row { grid-template-columns: 1fr; }
}
</style>
