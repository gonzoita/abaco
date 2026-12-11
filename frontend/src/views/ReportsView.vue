<template>
  <div class="reports-container fade-in">
    <!-- Encabezado de Vista -->
    <div class="view-header">
      <h1 class="view-title">Reportes & Suscripciones</h1>
      <p class="view-subtitle">Exporta tus movimientos y revisa los cargos recurrentes detectados este mes</p>
    </div>

    <!-- Selector de período -->
    <div class="glass-card" style="padding:14px 16px; margin-bottom:16px; display:flex; gap:10px; align-items:flex-end; flex-wrap:wrap;">
      <div style="flex:1 1 140px;">
        <label style="display:block; font-size:11px; color:var(--text-secondary); margin-bottom:4px; font-weight:600;">Mes</label>
        <select v-model.number="reportMonth" style="width:100%; height:38px; border-radius:8px; border:1px solid var(--card-border); background:rgba(255,255,255,0.05); color:var(--text-primary); padding:0 8px; font-size:13px; outline:none;">
          <option value="1">Enero</option>
          <option value="2">Febrero</option>
          <option value="3">Marzo</option>
          <option value="4">Abril</option>
          <option value="5">Mayo</option>
          <option value="6">Junio</option>
          <option value="7">Julio</option>
          <option value="8">Agosto</option>
          <option value="9">Septiembre</option>
          <option value="10">Octubre</option>
          <option value="11">Noviembre</option>
          <option value="12">Diciembre</option>
        </select>
      </div>
      <div style="flex:1 1 100px;">
        <label style="display:block; font-size:11px; color:var(--text-secondary); margin-bottom:4px; font-weight:600;">Año</label>
        <select v-model.number="reportYear" style="width:100%; height:38px; border-radius:8px; border:1px solid var(--card-border); background:rgba(255,255,255,0.05); color:var(--text-primary); padding:0 8px; font-size:13px; outline:none;">
          <option value="2026">2026</option>
          <option value="2025">2025</option>
          <option value="2024">2024</option>
        </select>
      </div>
    </div>

    <!-- Análisis del mes (backend/api/spending.php) -->
    <div v-if="spending" class="glass-card analysis-card">
      <h4 class="card-heading">
        <i class="fa-solid fa-chart-column"></i> Gastos de {{ spending.period.label }}
      </h4>

      <div class="hero-row">
        <div class="hero">
          <span class="hero-label">Gastaste</span>
          <strong class="hero-value">{{ formatCurrency(spending.totals.expense) }}</strong>
          <span class="hero-delta" v-if="spending.totals.expense_change_pct !== null">
            <i :class="spending.totals.expense_change_pct > 0 ? 'fa-solid fa-arrow-up' : 'fa-solid fa-arrow-down'"></i>
            {{ Math.abs(spending.totals.expense_change_pct) }}% {{ spending.totals.expense_change_pct > 0 ? 'más' : 'menos' }} que en {{ spending.previous_period.label }}
          </span>
          <span class="hero-delta" v-else>Sin gastos en {{ spending.previous_period.label }} para comparar</span>
        </div>
        <div class="hero">
          <span class="hero-label">Ingresaste</span>
          <strong class="hero-value">{{ formatCurrency(spending.totals.income) }}</strong>
          <span class="hero-delta" v-if="spending.totals.income_change_pct !== null">
            <i :class="spending.totals.income_change_pct >= 0 ? 'fa-solid fa-arrow-up' : 'fa-solid fa-arrow-down'"></i>
            {{ Math.abs(spending.totals.income_change_pct) }}% {{ spending.totals.income_change_pct >= 0 ? 'más' : 'menos' }} que el mes anterior
          </span>
        </div>
      </div>

      <div v-if="spending.by_account.length" class="block">
        <h5 class="block-title">Por cuenta y tarjeta</h5>
        <div class="bars" role="list">
          <div v-for="a in spending.by_account" :key="a.account_id" class="bar-row" role="listitem"
               :title="`${a.name}: ${formatCurrency(a.total)} en ${a.count} gasto(s)`">
            <span class="bar-name"><i :class="accountIcon(a.type)"></i> {{ a.name }}</span>
            <div class="bar-track"><div class="bar-fill" :style="{ width: barWidth(a.total, maxAccount) }"></div></div>
            <span class="bar-value">{{ formatCurrency(a.total) }}</span>
          </div>
        </div>
        <p class="block-note">
          <template v-for="(t, i) in spending.by_account_type" :key="t.type">
            {{ i ? ' · ' : '' }}{{ accountTypeLabel(t.type) }}: {{ sharePct(t.total) }}%
          </template>
        </p>
      </div>

      <div v-if="spending.by_category.length" class="block">
        <h5 class="block-title">Por categoría, contra {{ spending.previous_period.label }}</h5>
        <table class="compare-table">
          <thead>
            <tr><th>Categoría</th><th>Este mes</th><th>Mes anterior</th><th>Cambio</th></tr>
          </thead>
          <tbody>
            <tr v-for="c in spending.by_category" :key="c.category_id ?? c.name">
              <td>{{ c.name }}</td>
              <td>{{ formatCurrency(c.current) }}</td>
              <td class="muted">{{ formatCurrency(c.previous) }}</td>
              <td :class="c.diff > 0 ? 'up' : (c.diff < 0 ? 'down' : 'muted')">
                <template v-if="c.change_pct !== null">
                  <i :class="c.diff > 0 ? 'fa-solid fa-arrow-up' : (c.diff < 0 ? 'fa-solid fa-arrow-down' : 'fa-solid fa-equals')"></i>
                  {{ Math.abs(c.change_pct) }}%
                </template>
                <template v-else>Nuevo</template>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <div class="block">
        <h5 class="block-title"><i class="fa-solid fa-bug"></i> Gastos hormiga</h5>
        <p v-if="!spending.small_expenses.items.length" class="block-note">
          No se detectaron gastos pequeños repetidos este mes. ¡Bien!
        </p>
        <template v-else>
          <p class="block-note">
            Compras pequeñas que se repiten sumaron <strong>{{ formatCurrency(spending.small_expenses.total) }}</strong>
            ({{ spending.small_expenses.share }}% de tus gastos del mes).
          </p>
          <div class="ants">
            <div v-for="a in spending.small_expenses.items" :key="a.name" class="ant-row">
              <span>{{ a.name }} <small>×{{ a.count }}</small></span>
              <strong>{{ formatCurrency(a.total) }}</strong>
            </div>
          </div>
        </template>
      </div>
    </div>

    <!-- Exportación de Reportes -->
    <div class="glass-card" style="padding:18px; margin-bottom:16px;">
      <h4 style="margin:0 0 12px 0; font-size:13px; text-transform:uppercase; letter-spacing:0.5px; color:var(--text-secondary); font-weight:700;">
        <i class="fa-solid fa-file-export" style="color:var(--color-accent); margin-right:6px;"></i> Exportar movimientos del período
      </h4>
      <div style="display:flex; gap:10px; flex-wrap:wrap;">
        <button @click="downloadReport('html')" class="btn-primary" style="flex:1 1 140px; height:42px; font-size:13px; border-radius:8px; display:flex; align-items:center; justify-content:center; gap:6px;">
          <i class="fa-solid fa-file-pdf"></i> Reporte PDF
        </button>
        <button @click="downloadReport('csv')" class="btn-secondary" style="flex:1 1 140px; height:42px; font-size:13px; border-radius:8px; display:flex; align-items:center; justify-content:center; gap:6px;">
          <i class="fa-solid fa-file-excel"></i> Excel / CSV
        </button>
      </div>
    </div>

    <!-- Suscripciones detectadas -->
    <div class="glass-card" style="padding:18px;">
      <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:14px;">
        <h4 style="margin:0; font-size:13px; text-transform:uppercase; letter-spacing:0.5px; color:var(--text-secondary); font-weight:700;">
          <i class="fa-solid fa-rotate" style="color:var(--color-accent); margin-right:6px;"></i> Suscripciones detectadas
        </h4>
        <span v-if="insightsData" style="font-size:12px; font-weight:700; color:var(--text-primary);">
          {{ formatCurrency(insightsData.subscriptions.monthly_total) }}/mes
        </span>
      </div>

      <div v-if="loading" style="text-align:center; padding:30px; color:var(--text-muted);">Cargando...</div>

      <div v-else-if="!insightsData || insightsData.subscriptions.items.length === 0" style="text-align:center; padding:24px; color:var(--text-muted); font-size:13px;">
        No se detectaron suscripciones o cargos recurrentes este mes.
      </div>

      <div v-else class="subscriptions-list">
        <div v-for="(sub, idx) in insightsData.subscriptions.items" :key="idx" class="subscription-row">
          <div>
            <strong style="font-size:13.5px; color:var(--text-primary);">{{ sub.name }}</strong>
            <div v-if="sub.category" style="font-size:11.5px; color:var(--text-muted);">{{ sub.category }}</div>
          </div>
          <strong style="font-size:14px; color:var(--color-danger);">{{ formatCurrency(sub.amount) }}</strong>
        </div>
      </div>
    </div>
  </div>
</template>

<script>
import { ref, computed, onMounted, watch } from 'vue'
import { API_BASE } from '../config.js'
import { formatMoney } from '../utils/money.js'

export default {
  name: 'ReportsView',
  setup() {
    const insightsData = ref(null)
    const loading = ref(false)
    const reportMonth = ref(new Date().getMonth() + 1)
    const reportYear = ref(new Date().getFullYear())
    const currencyCode = ref('COP')

    const formatCurrency = (val) => formatMoney(val, { currency: currencyCode.value })

    const downloadReport = (format) => {
      const token = localStorage.getItem('token')
      const url = `${API_BASE}/export_report.php?format=${format}&month=${reportMonth.value}&year=${reportYear.value}&token=${token}`
      window.open(url, '_blank')
    }

    const fetchInsights = async () => {
      loading.value = true
      const token = localStorage.getItem('token')
      const ws = localStorage.getItem('active_workspace') || 'personal'
      try {
        const user = JSON.parse(localStorage.getItem('user') || '{}')
        if (user.currency) currencyCode.value = user.currency

        const res = await fetch(`${API_BASE}/insights.php`, {
          headers: { 'Authorization': `Bearer ${token}`, 'X-Workspace': ws }
        })
        if (res.ok) {
          insightsData.value = await res.json()
        }
      } catch (err) {
        console.error('Error al cargar suscripciones:', err)
      } finally {
        loading.value = false
      }
    }

    const spending = ref(null)
    const fetchSpending = async () => {
      try {
        const res = await fetch(`${API_BASE}/spending.php?month=${reportMonth.value}&year=${reportYear.value}`, {
          headers: { 'Authorization': `Bearer ${localStorage.getItem('token')}` }
        })
        spending.value = res.ok ? await res.json() : null
      } catch (err) {
        console.error('Error al cargar el análisis de gastos:', err)
      }
    }
    const maxAccount = computed(() => Math.max(1, ...(spending.value?.by_account || []).map(a => a.total)))
    const barWidth = (value, max) => `${Math.max(2, Math.round((value / max) * 100))}%`
    const sharePct = (value) => {
      const total = spending.value?.totals.expense || 0
      return total > 0 ? Math.round((value / total) * 100) : 0
    }
    const accountTypeLabel = (t) => ({ efectivo: 'Efectivo', banco: 'Débito / banco', tarjeta_credito: 'Tarjeta de crédito', prestamo_pagar: 'Préstamo', otro: 'Otros' }[t] || 'Otros')
    const accountIcon = (t) => ({ efectivo: 'fa-solid fa-money-bill-wave', banco: 'fa-solid fa-building-columns', tarjeta_credito: 'fa-solid fa-credit-card' }[t] || 'fa-solid fa-wallet')

    onMounted(() => { fetchInsights(); fetchSpending() })
    watch(() => [reportMonth.value, reportYear.value], () => { fetchInsights(); fetchSpending() })

    return {
      spending,
      maxAccount,
      barWidth,
      sharePct,
      accountTypeLabel,
      accountIcon,
      insightsData,
      loading,
      reportMonth,
      reportYear,
      formatCurrency,
      downloadReport
    }
  }
}
</script>

<style scoped>
.analysis-card { padding: 18px; margin-bottom: 16px; }
.card-heading {
  margin: 0 0 14px 0;
  font-size: 13px;
  text-transform: uppercase;
  letter-spacing: 0.5px;
  color: var(--text-secondary);
  font-weight: 700;
}
.card-heading i { color: var(--color-accent); margin-right: 6px; }
.hero-row { display: flex; gap: 16px; flex-wrap: wrap; margin-bottom: 8px; }
.hero { flex: 1 1 200px; display: flex; flex-direction: column; gap: 2px; }
.hero-label { font-size: 12px; color: var(--text-secondary); }
.hero-value { font-size: 26px; color: var(--text-primary); font-variant-numeric: tabular-nums; }
.hero-delta { font-size: 12px; color: var(--text-muted); }
.block { margin-top: 18px; }
.block-title { margin: 0 0 10px 0; font-size: 13px; font-weight: 700; color: var(--text-primary); }
.block-title i { color: var(--text-muted); margin-right: 4px; }
.block-note { font-size: 12.5px; color: var(--text-secondary); margin: 8px 0 0; line-height: 1.5; }
.bars { display: flex; flex-direction: column; gap: 8px; }
.bar-row { display: grid; grid-template-columns: minmax(90px, 30%) 1fr auto; align-items: center; gap: 10px; padding: 2px 0; }
.bar-name { font-size: 12.5px; color: var(--text-primary); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.bar-name i { color: var(--text-muted); width: 16px; }
.bar-track { height: 10px; border-radius: 0 4px 4px 0; background: rgba(127, 127, 127, 0.12); overflow: hidden; }
.bar-fill { height: 100%; background: var(--color-primary); border-radius: 0 4px 4px 0; transition: width 0.4s ease; }
.bar-row:hover .bar-fill { filter: brightness(1.15); }
.bar-value { font-size: 12.5px; font-weight: 600; color: var(--text-primary); font-variant-numeric: tabular-nums; }
.compare-table { width: 100%; border-collapse: collapse; font-size: 12.5px; }
.compare-table th { text-align: left; font-weight: 600; color: var(--text-muted); padding: 6px 4px; border-bottom: 1px solid var(--card-border); }
.compare-table td { padding: 7px 4px; border-bottom: 1px solid var(--card-border); color: var(--text-primary); font-variant-numeric: tabular-nums; }
.compare-table th:not(:first-child), .compare-table td:not(:first-child) { text-align: right; }
.compare-table .muted { color: var(--text-muted); }
.compare-table .up { color: var(--color-danger); }
.compare-table .down { color: var(--color-success); }
.ants { display: flex; flex-direction: column; gap: 6px; margin-top: 10px; }
.ant-row { display: flex; justify-content: space-between; font-size: 13px; color: var(--text-primary); }
.ant-row small { color: var(--text-muted); }
@media (max-width: 600px) {
  .bar-row { grid-template-columns: 1fr auto; }
  .bar-track { grid-column: 1 / -1; grid-row: 2; }
  .compare-table th:nth-child(3), .compare-table td:nth-child(3) { display: none; }
}
.subscriptions-list {
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.subscription-row {
  display: flex;
  justify-content: space-between;
  align-items: center;
  padding: 12px 14px;
  border-radius: 10px;
  background: rgba(255, 255, 255, 0.03);
  border: 1px solid var(--card-border);
}

body.light-theme .subscription-row {
  background: rgba(0, 0, 0, 0.015);
}
</style>
