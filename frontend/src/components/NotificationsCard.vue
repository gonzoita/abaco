<template>
  <div class="glass-card notif-card">
    <h3 class="card-title text-gradient-green">
      <i class="fa-solid fa-bell"></i> Notificaciones
    </h3>
    <p class="muted">
      Avisos en este dispositivo, aunque Ábaco esté cerrado: cuando alguien mueve una vaca,
      cuando te acercas al tope del presupuesto, los pagos que vencen y si tu racha está por romperse.
    </p>

    <div v-if="!support.supported" class="notif-hint">
      <template v-if="support.needsInstall">
        <i class="fa-solid fa-mobile-screen-button"></i>
        En iPhone y iPad los avisos llegan solo con Ábaco en la pantalla de inicio:
        toca <i class="fa-solid fa-arrow-up-from-bracket"></i> <b>Compartir</b> → <b>Agregar a inicio</b>,
        abre Ábaco desde ese ícono y vuelve aquí.
      </template>
      <template v-else>
        <i class="fa-solid fa-circle-info"></i>
        Este navegador no admite notificaciones. Prueba con Chrome, Edge, Firefox o Safari actualizado.
      </template>
    </div>

    <template v-else>
      <div class="notif-status">
        <span v-if="loading" class="muted"><i class="fa-solid fa-spinner fa-spin"></i> Revisando…</span>
        <span v-else-if="subscribed" class="ok"><i class="fa-solid fa-circle-check"></i> Activas en este dispositivo</span>
        <span v-else class="muted"><i class="fa-regular fa-bell-slash"></i> Apagadas en este dispositivo</span>
      </div>

      <div class="notif-actions">
        <button v-if="!subscribed" class="btn-primary" :disabled="busy || loading || !offline.online" @click="enable">
          <i class="fa-solid fa-bell"></i> Activar notificaciones
        </button>
        <template v-else>
          <button class="btn-secondary" :disabled="busy || !offline.online" @click="test">
            <i class="fa-solid fa-paper-plane"></i> Enviar una de prueba
          </button>
          <button class="btn-secondary" :disabled="busy" @click="disable">
            <i class="fa-regular fa-bell-slash"></i> Apagar aquí
          </button>
        </template>
      </div>

      <div v-if="subscribed" class="notif-prefs">
        <label v-for="k in kinds" :key="k.id" class="notif-pref">
          <input type="checkbox" :checked="prefs[k.id]" :disabled="busy || !offline.online" @change="toggle(k.id, $event.target.checked)" />
          <span>
            <b>{{ k.label }}</b>
            <span class="muted small">{{ k.desc }}</span>
          </span>
        </label>
        <p class="muted small">Estas preferencias valen para todos tus dispositivos.</p>
      </div>
    </template>

    <p v-if="message" class="muted small" :class="{ err: isError }">{{ message }}</p>
  </div>
</template>

<script>
import { ref, reactive, onMounted } from 'vue'
import { pushSupport } from '../utils/push.js'
import { pushStatus, enablePush, disablePush, savePushPrefs, sendTestPush } from '../utils/pushClient.js'
import { offlineState } from '../utils/offline.js'

export default {
  name: 'NotificationsCard',
  setup() {
    const support = pushSupport()
    const loading = ref(true)
    const busy = ref(false)
    const subscribed = ref(false)
    const publicKey = ref('')
    const message = ref('')
    const isError = ref(false)
    const prefs = reactive({ vacas: true, presupuesto: true, pagos: true, racha: true })
    const kinds = [
      { id: 'vacas', label: 'Vacas con amigos', desc: 'Alguien entra, anota un gasto o salda cuentas.' },
      { id: 'presupuesto', label: 'Presupuesto', desc: 'Al llegar al 80 % y al 100 % de una categoría o del mes.' },
      { id: 'pagos', label: 'Pagos por vencer', desc: 'Recordatorios, tarjetas y gastos fijos de hoy y mañana.' },
      { id: 'racha', label: 'Racha', desc: 'En la noche, si aún no anotas nada y tu racha va a romperse.' }
    ]

    const say = (text, error = false) => { message.value = text; isError.value = error }

    const refresh = async () => {
      if (!support.supported) { loading.value = false; return }
      loading.value = true
      try {
        const s = await pushStatus()
        publicKey.value = s.public_key
        subscribed.value = s.subscribed
        Object.assign(prefs, s.prefs || {})
      } catch (e) {
        if (offlineState.online) say(e.message, true)
      }
      loading.value = false
    }

    const run = async (fn) => {
      busy.value = true
      say('')
      try { await fn() } catch (e) { say(e.message || 'No se pudo completar.', true) }
      busy.value = false
    }

    const enable = () => run(async () => {
      if (!publicKey.value) await refresh()
      await enablePush(publicKey.value)
      subscribed.value = true
      say('Listo: este dispositivo recibirá los avisos.')
    })
    const disable = () => run(async () => {
      await disablePush()
      subscribed.value = false
      say('Ya no llegarán avisos a este dispositivo.')
    })
    const test = () => run(async () => {
      await sendTestPush()
      say('Aviso enviado. Si no aparece, revisa que el sistema no tenga silenciado el navegador.')
    })
    const toggle = (id, value) => run(async () => {
      prefs[id] = value
      const r = await savePushPrefs({ ...prefs })
      Object.assign(prefs, r.prefs || {})
    })

    onMounted(refresh)

    return { support, loading, busy, subscribed, message, isError, prefs, kinds, enable, disable, test, toggle, offline: offlineState }
  }
}
</script>

<style scoped>
.notif-card { margin-bottom: 24px; }
.muted { color: var(--text-muted); font-size: 13px; line-height: 1.45; }
.small { font-size: 12px; }
.err { color: var(--color-danger, #ef4444); }
.ok { color: var(--color-success); }
.notif-hint { margin-top: 12px; padding: 12px; border: 1px dashed var(--card-border); border-radius: 12px; font-size: 13px; color: var(--text-secondary); line-height: 1.5; }
.notif-status { margin: 14px 0 10px; font-size: 13px; }
.notif-actions { display: flex; gap: 8px; flex-wrap: wrap; }
.notif-actions button { flex: 1 1 160px; }
.notif-prefs { margin-top: 16px; display: flex; flex-direction: column; gap: 10px; }
.notif-pref { display: flex; gap: 10px; align-items: flex-start; cursor: pointer; }
.notif-pref input { margin-top: 3px; width: 18px; height: 18px; accent-color: var(--color-primary); flex-shrink: 0; }
.notif-pref > span { display: flex; flex-direction: column; gap: 2px; color: var(--text-primary); font-size: 14px; }
</style>
