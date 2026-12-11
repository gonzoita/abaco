<template>
  <div class="vacas-container fade-in">
    <div class="view-header">
      <h1 class="view-title">Vacas con amigos</h1>
      <p class="view-subtitle">Para un viaje, una salida o el apartamento: cada uno anota lo que pagó y Ábaco dice quién le debe a quién.</p>
    </div>

    <!-- Invitación abierta desde un enlace -->
    <div v-if="joinCode" class="glass-card join-card">
      <template v-if="preview">
        <span class="join-kicker"><i class="fa-solid fa-envelope-open-text"></i> Te invitaron a una vaca</span>
        <h3>{{ preview.name }}</h3>
        <p class="muted">{{ preview.members.length }} persona(s): {{ preview.members.map(m => m.name).join(', ') }}</p>

        <template v-if="preview.already_member">
          <button class="btn-primary" @click="openVaca(preview.id)">Ya estás en esta vaca: abrirla</button>
        </template>
        <template v-else>
          <div v-if="guests.length" class="form-group">
            <label for="claim">¿Ya te anotaron? Elige tu nombre para quedarte con tus gastos</label>
            <select id="claim" v-model="claimId">
              <option :value="null">No, soy nuevo en esta vaca</option>
              <option v-for="g in guests" :key="g.id" :value="g.id">Soy {{ g.name }}</option>
            </select>
          </div>
          <button class="btn-primary" :disabled="busy" @click="join">
            {{ busy ? 'Uniéndote...' : 'Unirme a la vaca' }}
          </button>
        </template>
      </template>
      <p v-else-if="joinError" class="error-text">{{ joinError }}</p>
      <p v-else class="muted">Buscando la invitación...</p>
    </div>

    <div class="actions">
      <button class="btn-primary" @click="showCreate = true"><i class="fa-solid fa-plus"></i> Nueva vaca</button>
      <form class="code-form" @submit.prevent="goToCode">
        <input v-model="codeInput" placeholder="¿Tienes un código?" maxlength="12" aria-label="Código de invitación" />
        <button type="submit" class="btn-secondary" :disabled="!codeInput.trim()">Unirme</button>
      </form>
    </div>

    <div v-if="loading" class="empty">Cargando...</div>
    <div v-else-if="!vacas.length" class="empty">
      <i class="fa-solid fa-people-group"></i>
      <p>Aún no tienes vacas. Crea una para un viaje o un gasto compartido e invita a tus amigos con un enlace.</p>
    </div>
    <div v-else class="vaca-list">
      <button v-for="v in vacas" :key="v.id" class="glass-card vaca-item" @click="openVaca(v.id)">
        <div class="vaca-icon"><i class="fa-solid fa-people-group"></i></div>
        <div class="vaca-main">
          <strong>{{ v.name }}</strong>
          <span class="muted">{{ v.members }} personas · total {{ formatMoney(v.total) }}</span>
        </div>
        <div class="vaca-balance" :class="balanceClass(v.my_balance)">
          <small>{{ balanceLabel(v.my_balance) }}</small>
          <strong v-if="Math.abs(v.my_balance) >= 0.01">{{ formatMoney(Math.abs(v.my_balance)) }}</strong>
        </div>
      </button>
    </div>

    <!-- Crear -->
    <div v-if="showCreate" class="modal-overlay" @click.self="showCreate = false">
      <div class="glass-card modal-content">
        <div class="modal-header">
          <h3>Nueva vaca</h3>
          <button class="btn-close" @click="showCreate = false">&times;</button>
        </div>
        <form class="modal-form" @submit.prevent="create">
          <div class="form-group">
            <label for="vaca-name">Nombre</label>
            <input id="vaca-name" v-model="newName" placeholder="Ej: Viaje a Cartagena, Apartamento, Asado del sábado" required />
          </div>
          <div class="form-group">
            <label for="vaca-guests">¿Quiénes más? (opcional, separados por coma)</label>
            <input id="vaca-guests" v-model="newGuests" placeholder="Ej: Juan, Caro, Pipe" />
            <small class="muted">Los puedes anotar aunque no usen Ábaco. Si después se unen con el enlace, eligen su nombre y se quedan con sus gastos.</small>
          </div>
          <p v-if="createError" class="error-text">{{ createError }}</p>
          <button type="submit" class="btn-primary" :disabled="busy">{{ busy ? 'Creando...' : 'Crear vaca' }}</button>
        </form>
      </div>
    </div>
  </div>
</template>

<script>
import { ref, computed, onMounted, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { API_BASE } from '../config.js'
import { formatMoney } from '../utils/money.js'

export default {
  name: 'VacasView',
  setup() {
    const route = useRoute()
    const router = useRouter()
    const vacas = ref([])
    const loading = ref(true)
    const busy = ref(false)
    const showCreate = ref(false)
    const newName = ref('')
    const newGuests = ref('')
    const createError = ref('')
    const codeInput = ref('')
    const preview = ref(null)
    const joinError = ref('')
    const claimId = ref(null)

    const headers = () => ({ 'Content-Type': 'application/json', 'Authorization': `Bearer ${localStorage.getItem('token')}` })
    const joinCode = computed(() => route.params.code ? String(route.params.code).toUpperCase() : '')
    const guests = computed(() => (preview.value?.members || []).filter(m => m.is_guest))

    const load = async () => {
      loading.value = true
      try {
        const res = await fetch(`${API_BASE}/vacas.php`, { headers: headers() })
        if (res.ok) vacas.value = await res.json()
      } finally {
        loading.value = false
      }
    }

    const loadPreview = async () => {
      preview.value = null
      joinError.value = ''
      claimId.value = null
      if (!joinCode.value) return
      const res = await fetch(`${API_BASE}/vacas.php?code=${encodeURIComponent(joinCode.value)}`, { headers: headers() })
      const data = await res.json()
      if (res.ok) preview.value = data
      else joinError.value = data.error || 'No se encontró la invitación.'
    }

    const join = async () => {
      busy.value = true
      try {
        const res = await fetch(`${API_BASE}/vacas.php?action=join`, {
          method: 'POST', headers: headers(),
          body: JSON.stringify({ code: joinCode.value, claim_member_id: claimId.value })
        })
        const data = await res.json()
        if (!res.ok) throw new Error(data.error || 'No se pudo unir.')
        router.push(`/vacas/${data.id}`)
      } catch (e) {
        joinError.value = e.message
        preview.value = null
      } finally {
        busy.value = false
      }
    }

    const create = async () => {
      busy.value = true
      createError.value = ''
      try {
        const guestsList = newGuests.value.split(',').map(s => s.trim()).filter(Boolean)
        const res = await fetch(`${API_BASE}/vacas.php?action=create`, {
          method: 'POST', headers: headers(), body: JSON.stringify({ name: newName.value, guests: guestsList })
        })
        const data = await res.json()
        if (!res.ok) throw new Error(data.error || 'No se pudo crear.')
        router.push({ path: `/vacas/${data.id}`, query: { nueva: '1' } })
      } catch (e) {
        createError.value = e.message
      } finally {
        busy.value = false
      }
    }

    const goToCode = () => router.push(`/vacas/unirse/${codeInput.value.trim().toUpperCase()}`)
    const openVaca = (id) => router.push(`/vacas/${id}`)
    const balanceLabel = (b) => b > 0.009 ? 'Te deben' : b < -0.009 ? 'Debes' : 'A paz y salvo'
    const balanceClass = (b) => b > 0.009 ? 'pos' : b < -0.009 ? 'neg' : 'zero'

    onMounted(() => { load(); loadPreview() })
    watch(joinCode, loadPreview)

    return {
      vacas, loading, busy, showCreate, newName, newGuests, createError, codeInput,
      joinCode, preview, joinError, claimId, guests,
      join, create, goToCode, openVaca, balanceLabel, balanceClass, formatMoney
    }
  }
}
</script>

<style scoped>
.muted { color: var(--text-muted); font-size: 12.5px; }
.error-text { color: var(--color-danger); font-size: 13px; margin: 0; }
.join-card { padding: 18px; margin-bottom: 18px; display: flex; flex-direction: column; gap: 10px; border-color: var(--color-primary); }
.join-card h3 { margin: 0; font-size: 20px; color: var(--text-primary); }
.join-kicker { font-size: 12px; font-weight: 700; color: var(--color-primary); text-transform: uppercase; letter-spacing: 0.4px; }
.actions { display: flex; gap: 10px; flex-wrap: wrap; margin-bottom: 16px; align-items: center; }
.code-form { display: flex; gap: 8px; flex: 1 1 240px; }
.code-form input { flex: 1; min-width: 0; text-transform: uppercase; }
.code-form button { flex-shrink: 0; padding: 0 14px; }
.empty {
  text-align: center; padding: 30px 16px; color: var(--text-muted); font-size: 14px;
  border: 1px dashed var(--card-border); border-radius: 12px;
}
.empty i { font-size: 30px; margin-bottom: 8px; }
.vaca-list { display: flex; flex-direction: column; gap: 10px; }
.vaca-item {
  display: flex; align-items: center; gap: 12px; padding: 14px 16px;
  text-align: left; cursor: pointer; width: 100%; font: inherit; color: inherit;
}
.vaca-icon {
  width: 40px; height: 40px; border-radius: 12px; flex-shrink: 0;
  display: flex; align-items: center; justify-content: center;
  background: var(--accent-soft); color: var(--color-primary);
}
.vaca-main { flex: 1; display: flex; flex-direction: column; min-width: 0; }
.vaca-main strong { font-size: 15px; color: var(--text-primary); }
.vaca-balance { display: flex; flex-direction: column; align-items: flex-end; }
.vaca-balance small { font-size: 11px; color: var(--text-muted); }
.vaca-balance.pos strong { color: var(--color-success); }
.vaca-balance.neg strong { color: var(--color-danger); }
.vaca-balance.zero small { color: var(--color-success); }
</style>
