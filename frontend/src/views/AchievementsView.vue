<template>
  <div class="ach-container fade-in">
    <div class="view-header">
      <h1 class="view-title">Logros</h1>
      <p class="view-subtitle">Tu racha, tus insignias y los retos de este mes.</p>
    </div>

    <div v-if="loading" class="ach-empty">Cargando...</div>
    <div v-else-if="!data" class="ach-empty">No se pudieron cargar tus logros. Intenta de nuevo en un momento.</div>

    <template v-else>
      <!-- Racha -->
      <div class="glass-card streak-card">
        <div class="streak-flame" :class="{ cold: data.streak.current === 0 }">
          <i class="fa-solid fa-fire"></i>
        </div>
        <div class="streak-text">
          <strong class="streak-number">{{ data.streak.current }} {{ data.streak.current === 1 ? 'día' : 'días' }}</strong>
          <span class="streak-label">seguidos registrando tus movimientos</span>
          <span class="streak-hint">
            <template v-if="data.streak.current === 0">Registra un movimiento hoy para empezar una racha nueva.</template>
            <template v-else-if="!data.streak.logged_today">¡Registra algo hoy para no perder la racha!</template>
            <template v-else>Hoy ya registraste. Mejor racha: {{ data.streak.best }} días.</template>
          </span>
        </div>
      </div>

      <!-- Retos del mes -->
      <div class="section">
        <div class="section-head">
          <h2 class="section-title">Retos de {{ monthName }}</h2>
          <span class="section-count">{{ data.challenges_done }} de {{ data.challenges.length }} logrados</span>
        </div>
        <div class="challenges">
          <div v-for="c in data.challenges" :key="c.id" class="glass-card challenge" :class="c.status">
            <div class="challenge-icon"><i :class="'fa-solid ' + c.icon"></i></div>
            <div class="challenge-body">
              <div class="challenge-top">
                <strong>{{ c.title }}</strong>
                <span class="status-tag" :class="c.status">
                  <i :class="statusIcon(c)"></i> {{ statusLabel(c) }}
                </span>
              </div>
              <div class="bar-track" :aria-label="`${Math.round(c.progress * 100)}%`">
                <div class="bar-fill" :class="{ warn: c.lower_is_better && !c.on_track }" :style="{ width: Math.max(2, c.progress * 100) + '%' }"></div>
              </div>
              <span class="challenge-detail">{{ c.detail }}</span>
            </div>
          </div>
        </div>
      </div>

      <!-- Insignias -->
      <div class="section">
        <div class="section-head">
          <h2 class="section-title">Insignias</h2>
          <span class="section-count">{{ data.earned_count }} de {{ data.badges.length }}</span>
        </div>
        <div class="badges">
          <div v-for="b in sortedBadges" :key="b.id" class="glass-card badge-card" :class="{ earned: b.earned, fresh: data.new_badges.includes(b.id) }"
               :title="b.earned ? `Ganada el ${formatDate(b.earned_at)}` : `Llevas ${Math.round(b.progress * 100)}%`">
            <div class="badge-medal"><i :class="'fa-solid ' + (b.earned ? b.icon : 'fa-lock')"></i></div>
            <strong>{{ b.name }}</strong>
            <span class="badge-desc">{{ b.description }}</span>
            <span v-if="b.earned" class="badge-date">{{ data.new_badges.includes(b.id) ? '¡Nueva!' : formatDate(b.earned_at) }}</span>
            <div v-else class="bar-track small"><div class="bar-fill" :style="{ width: Math.max(2, b.progress * 100) + '%' }"></div></div>
          </div>
        </div>
      </div>
    </template>
  </div>
</template>

<script>
import { ref, computed, onMounted } from 'vue'
import { API_BASE } from '../config.js'

const MONTHS = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre']

export default {
  name: 'AchievementsView',
  setup() {
    const data = ref(null)
    const loading = ref(true)

    const load = async () => {
      loading.value = true
      try {
        const res = await fetch(`${API_BASE}/achievements.php`, {
          headers: { 'Authorization': `Bearer ${localStorage.getItem('token')}` }
        })
        data.value = res.ok ? await res.json() : null
      } catch (e) {
        console.error('Error al cargar logros:', e)
      } finally {
        loading.value = false
      }
    }

    // Ganadas primero (las nuevas arriba), luego las más cercanas a ganarse
    const sortedBadges = computed(() => [...(data.value?.badges || [])].sort((a, b) =>
      Number(b.earned) - Number(a.earned) || b.progress - a.progress))

    const monthName = MONTHS[new Date().getMonth()]
    const statusLabel = (c) => c.status === 'logrado' ? 'Logrado' : c.status === 'fallido' ? 'Este mes no' : c.binary ? 'Pendiente' : (c.on_track ? 'Vas bien' : 'Vas atrasado')
    const statusIcon = (c) => c.status === 'logrado' ? 'fa-solid fa-circle-check' : c.status === 'fallido' ? 'fa-solid fa-circle-xmark' : c.binary ? 'fa-regular fa-circle' : (c.on_track ? 'fa-solid fa-circle-arrow-up' : 'fa-solid fa-triangle-exclamation')
    const formatDate = (s) => s ? new Date(s + 'T00:00:00').toLocaleDateString('es-ES', { day: 'numeric', month: 'short', year: 'numeric' }) : ''

    onMounted(load)
    return { data, loading, sortedBadges, monthName, statusLabel, statusIcon, formatDate }
  }
}
</script>

<style scoped>
.ach-empty {
  text-align: center;
  padding: 30px 16px;
  color: var(--text-muted);
  border: 1px dashed var(--card-border);
  border-radius: 12px;
}
.streak-card { display: flex; align-items: center; gap: 18px; padding: 20px; margin-bottom: 22px; }
.streak-flame {
  width: 64px; height: 64px; border-radius: 50%; flex-shrink: 0;
  display: flex; align-items: center; justify-content: center;
  font-size: 30px; color: #f97316; background: rgba(249, 115, 22, 0.14);
}
.streak-flame.cold { color: var(--text-muted); background: rgba(127, 127, 127, 0.12); }
.streak-text { display: flex; flex-direction: column; gap: 2px; }
.streak-number { font-size: 26px; color: var(--text-primary); }
.streak-label { font-size: 13px; color: var(--text-secondary); }
.streak-hint { font-size: 12.5px; color: var(--text-muted); margin-top: 4px; }

.section { margin-bottom: 24px; }
.section-head { display: flex; justify-content: space-between; align-items: baseline; margin-bottom: 12px; }
.section-title { font-size: 18px; font-weight: 700; color: var(--text-primary); margin: 0; }
.section-count { font-size: 12.5px; color: var(--text-muted); }

.challenges { display: flex; flex-direction: column; gap: 10px; }
.challenge { display: flex; gap: 14px; padding: 14px 16px; align-items: flex-start; }
.challenge.fallido { opacity: 0.6; }
.challenge-icon {
  width: 38px; height: 38px; border-radius: 10px; flex-shrink: 0;
  display: flex; align-items: center; justify-content: center;
  background: var(--accent-soft); color: var(--color-primary);
}
.challenge.logrado .challenge-icon { background: rgba(16, 185, 129, 0.15); color: var(--color-success); }
.challenge-body { flex: 1; display: flex; flex-direction: column; gap: 8px; min-width: 0; }
.challenge-top { display: flex; justify-content: space-between; gap: 10px; align-items: flex-start; }
.challenge-top strong { font-size: 14px; color: var(--text-primary); }
.challenge-detail { font-size: 12px; color: var(--text-muted); }
.status-tag { font-size: 11px; font-weight: 600; white-space: nowrap; color: var(--text-secondary); }
.status-tag.logrado { color: var(--color-success); }
.status-tag.fallido { color: var(--text-muted); }

.bar-track { height: 8px; border-radius: 4px; background: rgba(127, 127, 127, 0.14); overflow: hidden; }
.bar-track.small { height: 6px; width: 100%; margin-top: auto; }
.bar-fill { height: 100%; border-radius: 4px; background: var(--color-primary); transition: width 0.4s ease; }
.challenge.logrado .bar-fill { background: var(--color-success); }
.bar-fill.warn { background: var(--color-warning); }

.badges { display: grid; grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); gap: 10px; }
.badge-card {
  display: flex; flex-direction: column; align-items: center; text-align: center;
  gap: 6px; padding: 16px 12px;
}
.badge-card:not(.earned) { opacity: 0.7; }
.badge-card.fresh { border-color: var(--color-primary); box-shadow: 0 0 0 1px var(--color-primary); }
.badge-medal {
  width: 52px; height: 52px; border-radius: 50%;
  display: flex; align-items: center; justify-content: center; font-size: 22px;
  background: rgba(127, 127, 127, 0.14); color: var(--text-muted);
}
.badge-card.earned .badge-medal { background: rgba(234, 179, 8, 0.16); color: #eab308; }
.badge-card strong { font-size: 13.5px; color: var(--text-primary); }
.badge-desc { font-size: 11.5px; color: var(--text-muted); line-height: 1.35; }
.badge-date { font-size: 11px; color: var(--color-success); font-weight: 600; }
@media (max-width: 600px) {
  .badges { grid-template-columns: repeat(2, 1fr); }
  .challenge-top { flex-direction: column; gap: 2px; }
}
</style>
