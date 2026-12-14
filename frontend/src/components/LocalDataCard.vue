<template>
  <div class="glass-card local-data-card">
    <h3 class="card-title text-gradient-green">
      <i class="fa-solid fa-mobile-screen"></i> Datos en este dispositivo
    </h3>
    <p class="muted">
      Ábaco guarda una copia de tus cuentas, categorías y movimientos en este dispositivo.
      Así funciona sin internet: puedes ver, anotar, editar y borrar movimientos, y todo
      se envía solo cuando vuelve la conexión.
    </p>

    <div class="ld-grid">
      <div v-for="ws in workspaces" :key="ws.id" class="ld-ws">
        <span class="ld-ws-name"><i :class="ws.icon"></i> {{ ws.label }}</span>
        <template v-if="lastSync[ws.id] && counts[ws.id]">
          <span class="ld-line">{{ counts[ws.id].transactions }} movimientos · {{ counts[ws.id].accounts }} cuentas</span>
          <span class="muted small">Al día: {{ ago(lastSync[ws.id]) }}</span>
        </template>
        <span v-else class="muted small">Sin copia todavía. Se crea al abrir ese espacio con internet.</span>
      </div>
    </div>

    <div class="ld-status">
      <span v-if="offline.pending" class="ld-pending">
        <i class="fa-solid fa-clock-rotate-left"></i>
        {{ offline.pending }} {{ offline.pending === 1 ? 'cambio espera' : 'cambios esperan' }} para enviarse
      </span>
      <span v-else class="ld-ok"><i class="fa-solid fa-circle-check"></i> Todo enviado</span>
    </div>

    <div class="ld-actions">
      <button class="btn-primary" :disabled="busy || !offline.online" @click="syncAll">
        <i class="fa-solid fa-rotate" :class="{ 'fa-spin': busy }"></i>
        {{ offline.online ? 'Sincronizar ahora' : 'Sin conexión' }}
      </button>
      <button class="btn-secondary" :disabled="busy" @click="resetCopy">
        <i class="fa-solid fa-broom"></i> Rehacer la copia
      </button>
    </div>
    <p v-if="message" class="muted small">{{ message }}</p>
  </div>
</template>

<script>
import { ref, computed, onMounted } from 'vue'
import { localDbState, loadLocalDbState, clearLocalDb } from '../utils/localDb.js'
import { offlineState, flushQueue, syncNow } from '../utils/offline.js'

export default {
  name: 'LocalDataCard',
  setup() {
    const busy = ref(false)
    const message = ref('')
    const workspaces = [
      { id: 'personal', label: 'Personal', icon: 'fa-solid fa-user' },
      { id: 'business', label: 'Mi Negocio', icon: 'fa-solid fa-briefcase' }
    ]

    const ago = (iso) => {
      if (!iso) return 'nunca'
      const mins = Math.round((Date.now() - new Date(iso).getTime()) / 60000)
      if (mins < 1) return 'hace un momento'
      if (mins < 60) return `hace ${mins} min`
      const h = Math.round(mins / 60)
      if (h < 24) return `hace ${h} h`
      return new Date(iso).toLocaleDateString('es-ES', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' })
    }

    const syncAll = async () => {
      busy.value = true
      message.value = ''
      await flushQueue()
      const ok = await syncNow()
      await loadLocalDbState()
      message.value = ok ? 'Copia al día.' : 'No se pudo sincronizar. Revisa tu conexión.'
      busy.value = false
    }

    // Borra el espejo (no lo pendiente: eso se envía igual) y lo baja de nuevo.
    const resetCopy = async () => {
      if (!confirm('¿Borrar la copia de este dispositivo y bajarla de nuevo? Lo que tengas pendiente por enviar se conserva.')) return
      busy.value = true
      await clearLocalDb()
      busy.value = false
      if (offlineState.online) await syncAll()
      else message.value = 'La copia se rehará cuando vuelva la conexión.'
    }

    onMounted(loadLocalDbState)

    const counts = computed(() => localDbState.counts)
    const lastSync = computed(() => localDbState.lastSync)

    return { busy, message, workspaces, ago, syncAll, resetCopy, offline: offlineState, counts, lastSync }
  }
}
</script>

<style scoped>
.local-data-card { margin-bottom: 24px; }
.muted { color: var(--text-muted); font-size: 13px; line-height: 1.45; }
.small { font-size: 12px; }
.ld-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 10px; margin: 14px 0; }
.ld-ws { display: flex; flex-direction: column; gap: 3px; padding: 12px; border: 1px solid var(--card-border); border-radius: 12px; }
.ld-ws-name { font-weight: 700; color: var(--text-primary); font-size: 14px; display: flex; gap: 6px; align-items: center; }
.ld-line { color: var(--text-secondary); font-size: 13px; }
.ld-status { margin-bottom: 12px; font-size: 13px; }
.ld-pending { color: #eab308; }
.ld-ok { color: var(--color-success); }
.ld-actions { display: flex; gap: 8px; flex-wrap: wrap; }
.ld-actions button { flex: 1 1 160px; }
</style>
