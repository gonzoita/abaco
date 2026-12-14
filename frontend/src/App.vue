<template>
  <div class="app-container">
    <!-- Cabecera Móvil (Solo visible en pantallas móviles) -->
    <div v-if="isAuthenticated" class="mobile-header">
      <div class="mobile-logo-container" style="display:flex; align-items:center; gap:8px;">
        <img src="./assets/logo-white.png" class="logo-img logo-dark" alt="Ábaco" style="max-height: 28px;" />
        <img src="./assets/logo-black.png" class="logo-img logo-light" alt="Ábaco" style="max-height: 28px;" />
        
        <!-- Conmutador de Espacio (Personal ⇄ Mi Negocio) Móvil (Único lugar arriba en móviles) -->
        <button type="button" @click="toggleWorkspace" class="workspace-pill-btn" style="display:inline-flex; align-items:center; gap:5px; padding:4px 10px; border-radius:16px; background:rgba(255,255,255,0.08); border:1px solid var(--card-border); cursor:pointer; font-size:11px; font-weight:700; color:var(--text-primary); transition:all 0.2s ease;">
          <i :class="activeWorkspace === 'business' ? 'fa-solid fa-store' : 'fa-solid fa-user'" :style="{ color: 'var(--color-primary)' }"></i>
          <span>{{ activeWorkspace === 'business' ? (businessName || 'Mi Negocio') : 'Personal' }}</span>
          <i class="fa-solid fa-arrows-rotate" style="font-size:9px; color:var(--text-muted);"></i>
        </button>
      </div>
      <div class="mobile-header-actions" style="display: flex; align-items: center;">
        <button class="theme-toggle-btn-mobile" @click="togglePrivacyMode" :title="privacyMode ? 'Mostrar montos' : 'Ocultar montos (modo discreto)'" :aria-pressed="privacyMode" style="background:none; border:none; color:var(--text-primary); font-size:18px; cursor:pointer; margin-right:14px;">
          <i :class="privacyMode ? 'fa-solid fa-eye-slash' : 'fa-solid fa-eye'"></i>
        </button>
        <button class="theme-toggle-btn-mobile" @click="toggleTheme" title="Cambiar tema" style="background:none; border:none; color:var(--text-primary); font-size:18px; cursor:pointer;">
          <i :class="currentTheme === 'dark' ? 'fa-solid fa-sun' : 'fa-solid fa-moon'"></i>
        </button>
      </div>
    </div>

    <!-- Barra de navegación (Sidebar en desktop, Bottom bar en móvil) - Solo visible si está autenticado -->
    <nav v-if="isAuthenticated" class="mobile-nav">
      <!-- Logotipo oficial de Ábaco (Solo visible en desktop) -->
      <div class="sidebar-logo">
        <img src="./assets/logo-white.png" class="logo-img logo-dark" alt="Ábaco" />
        <img src="./assets/logo-black.png" class="logo-img logo-light" alt="Ábaco" />
      </div>

      <!-- Selector de Espacio (Personal ⇄ Mi Negocio) Exclusivo para Desktop Sidebar -->
      <div class="sidebar-workspace-card desktop-only-workspace" @click="toggleWorkspace" style="margin:10px 14px 16px 14px; padding:10px 12px; border-radius:12px; background:rgba(255,255,255,0.04); border:1px solid var(--card-border); display:flex; justify-content:space-between; align-items:center; cursor:pointer; transition:all 0.2s ease;">
        <div style="display:flex; align-items:center; gap:10px;">
          <div :style="{ background: 'var(--accent-soft)', padding:'8px', borderRadius:'8px', color: 'var(--color-primary)' }">
            <i :class="activeWorkspace === 'business' ? 'fa-solid fa-store' : 'fa-solid fa-user'" style="font-size:15px;"></i>
          </div>
          <div style="display:flex; flex-direction:column; text-align:left;">
            <span style="font-size:9px; text-transform:uppercase; font-weight:700; color:var(--text-muted); letter-spacing:0.5px;">Espacio Activo</span>
            <span style="font-size:13px; font-weight:700; color:var(--text-primary);">{{ activeWorkspace === 'business' ? (businessName || 'Mi Negocio') : 'Personal' }}</span>
          </div>
        </div>
        <i class="fa-solid fa-arrows-rotate" style="font-size:12px; color:var(--text-secondary);"></i>
      </div>

      <!-- Modo discreto: oculta los montos en toda la app (Solo Desktop; en móvil va arriba) -->
      <button type="button" class="nav-item privacy-toggle" @click="togglePrivacyMode" :aria-pressed="privacyMode">
        <i :class="privacyMode ? 'fa-solid fa-eye-slash nav-icon' : 'fa-solid fa-eye nav-icon'"></i>
        <span>{{ privacyMode ? 'Mostrar montos' : 'Modo discreto' }}</span>
      </button>

      <!-- Dashboard -->
      <router-link to="/" class="nav-item mobile-visible">
        <i class="fa-solid fa-table-columns nav-icon"></i>
        <span>Dashboard</span>
      </router-link>

      <!-- Cuentas y Tarjetas -->
      <router-link to="/accounts" class="nav-item mobile-visible">
        <i class="fa-solid fa-wallet nav-icon"></i>
        <span>Cuentas</span>
      </router-link>

      <!-- Botón Flotante Central "+" (Acciones Rápidas - Solo Móvil) -->
      <button class="nav-item mobile-only-action mobile-visible btn-central-plus" @click="showQuickActions = true">
        <div class="plus-icon-circle">
          <i class="fa-solid fa-plus"></i>
        </div>
        <span>Nuevo</span>
      </button>

      <!-- IA Asistente -->
      <router-link to="/ai" class="nav-item mobile-visible">
        <i class="fa-solid fa-wand-magic-sparkles nav-icon"></i>
        <span>Asesor IA</span>
      </router-link>

      <!-- Menú de Ajustes y Perfil (Solo Móvil - antes vivía arriba en el header) -->
      <button class="nav-item mobile-only-menu mobile-visible" @click="showMobileSettings = true">
        <div class="nav-menu-avatar">{{ userInitials }}</div>
        <span>Menú</span>
      </button>

      <!-- Presupuestos (Solo Desktop) -->
      <router-link to="/budgets" class="nav-item">
        <i class="fa-solid fa-chart-pie nav-icon"></i>
        <span>Presupuestos</span>
      </router-link>

      <!-- Gastos fijos (Solo Desktop) -->
      <router-link to="/recurring" class="nav-item">
        <i class="fa-solid fa-calendar-check nav-icon"></i>
        <span>Gastos fijos</span>
      </router-link>

      <!-- Logros (Solo Desktop) -->
      <router-link to="/achievements" class="nav-item">
        <i class="fa-solid fa-medal nav-icon"></i>
        <span>Logros</span>
      </router-link>

      <!-- Lista de compras (Solo Desktop) -->
      <router-link to="/shopping" class="nav-item">
        <i class="fa-solid fa-basket-shopping nav-icon"></i>
        <span>Compras</span>
      </router-link>

      <!-- Vacas entre amigos (Solo Desktop) -->
      <router-link to="/vacas" class="nav-item">
        <i class="fa-solid fa-people-group nav-icon"></i>
        <span>Vacas</span>
      </router-link>

      <!-- Préstamos (Solo Desktop) -->
      <router-link to="/loans" class="nav-item">
        <i class="fa-solid fa-hand-holding-dollar nav-icon"></i>
        <span>Préstamos</span>
      </router-link>

      <!-- Tutoriales en Video -->
      <router-link to="/tutorials" class="nav-item">
        <i class="fa-solid fa-film nav-icon"></i>
        <span>Tutoriales</span>
      </router-link>

      <!-- Reportes & Suscripciones -->
      <router-link to="/reports" class="nav-item">
        <i class="fa-solid fa-file-invoice-dollar nav-icon"></i>
        <span>Reportes</span>
      </router-link>

      <!-- Configuración (Solo Desktop) -->
      <router-link to="/settings" class="nav-item">
        <i class="fa-solid fa-sliders nav-icon"></i>
        <span>Ajustes</span>
      </router-link>

      <!-- Privacidad y Términos (Solo Desktop; en móvil vive en el ☰ Menú) -->
      <router-link to="/legal" class="nav-item">
        <i class="fa-solid fa-file-contract nav-icon"></i>
        <span>Legal</span>
      </router-link>

      <!-- Administración (Solo Desktop) -->
      <router-link v-if="isAdmin" to="/admin" class="nav-item">
        <i class="fa-solid fa-shield-halved nav-icon"></i>
        <span>Admin</span>
      </router-link>

      <!-- Cerrar Sesión -->
      <a href="#" @click.prevent="logout" class="nav-item">
        <i class="fa-solid fa-arrow-right-from-bracket nav-icon"></i>
        <span>Salir</span>
      </a>
    </nav>

    <!-- Bottom Sheet de Acciones Rápidas (Solo Móvil) -->
    <div class="quick-actions-overlay" v-if="showQuickActions" @click.self="showQuickActions = false">
      <div class="quick-actions-sheet glass-card">
        <div class="sheet-indicator"></div>
        <h3 class="sheet-title">Nueva Transacción</h3>
        <div class="sheet-options">
          <!-- 1º: Dictar por Voz con IA -->
          <button class="sheet-btn voice" @click="triggerQuickAction('voice')" style="background:var(--accent-soft); border:1px solid var(--accent-ring); color:var(--color-primary);">
            <div class="btn-icon-circle" style="background:var(--color-primary); color:#ffffff;"><i class="fa-solid fa-microphone"></i></div>
            <span style="font-weight:700;">Dictar por Voz (IA)</span>
          </button>

          <!-- 2º: Escanear Recibo -->
          <button class="sheet-btn scan" @click="triggerQuickAction('scan')">
            <div class="btn-icon-circle"><i class="fa-solid fa-camera"></i></div>
            <span>Escanear Recibo (IA)</span>
          </button>

          <!-- Registro rápido por texto -->
          <button class="sheet-btn quick" @click="triggerQuickAction('quick')">
            <div class="btn-icon-circle"><i class="fa-solid fa-bolt"></i></div>
            <span>Registro rápido (texto)</span>
          </button>

          <!-- 3º: Ingreso -->
          <button class="sheet-btn income" @click="triggerQuickAction('income')">
            <div class="btn-icon-circle"><i class="fa-solid fa-plus"></i></div>
            <span>Ingreso</span>
          </button>

          <!-- 4º: Gasto -->
          <button class="sheet-btn expense" @click="triggerQuickAction('expense')">
            <div class="btn-icon-circle"><i class="fa-solid fa-minus"></i></div>
            <span>Gasto</span>
          </button>
        </div>
        <button class="btn-sheet-close" @click="showQuickActions = false">Cancelar</button>
      </div>
    </div>

    <!-- Menú de Ajustes y Perfil Móvil (Estilo Apple iOS HIG) -->
    <div class="mobile-settings-overlay" v-if="showMobileSettings" @click.self="showMobileSettings = false">
      <div class="mobile-settings-sheet glass-card" :style="{ maxHeight: sheetMaxHeight }">
        <div class="sheet-indicator"></div>
        <div class="settings-sheet-header">
          <h3>Menú</h3>
          <button class="close-sheet-btn" @click="showMobileSettings = false">✕</button>
        </div>
        
        <div class="user-profile-summary">
          <div class="profile-avatar">
            {{ userInitials }}
          </div>
          <div class="profile-info">
            <strong>{{ user.name }}</strong>
            <span>{{ user.email }}</span>
          </div>
        </div>

        <div class="settings-menu-list">
          <router-link to="/budgets" class="settings-menu-item" @click="showMobileSettings = false">
            <span class="item-icon budgets-color">
              <i class="fa-solid fa-chart-pie"></i>
            </span>
            <span>Presupuestos</span>
            <i class="fa-solid fa-chevron-right arrow-icon"></i>
          </router-link>

          <router-link to="/recurring" class="settings-menu-item" @click="showMobileSettings = false">
            <span class="item-icon" style="background:#0ea5e9;">
              <i class="fa-solid fa-calendar-check"></i>
            </span>
            <span>Gastos fijos</span>
            <i class="fa-solid fa-chevron-right arrow-icon"></i>
          </router-link>

          <router-link to="/achievements" class="settings-menu-item" @click="showMobileSettings = false">
            <span class="item-icon" style="background:#eab308;">
              <i class="fa-solid fa-medal"></i>
            </span>
            <span>Logros y retos</span>
            <i class="fa-solid fa-chevron-right arrow-icon"></i>
          </router-link>

          <router-link to="/shopping" class="settings-menu-item" @click="showMobileSettings = false">
            <span class="item-icon" style="background:#10b981;">
              <i class="fa-solid fa-basket-shopping"></i>
            </span>
            <span>Lista de compras</span>
            <i class="fa-solid fa-chevron-right arrow-icon"></i>
          </router-link>

          <router-link to="/vacas" class="settings-menu-item" @click="showMobileSettings = false">
            <span class="item-icon" style="background:#ec4899;">
              <i class="fa-solid fa-people-group"></i>
            </span>
            <span>Vacas con amigos</span>
            <i class="fa-solid fa-chevron-right arrow-icon"></i>
          </router-link>

          <router-link to="/loans" class="settings-menu-item" @click="showMobileSettings = false">
            <span class="item-icon loans-color">
              <i class="fa-solid fa-hand-holding-dollar"></i>
            </span>
            <span>Préstamos</span>
            <i class="fa-solid fa-chevron-right arrow-icon"></i>
          </router-link>

          <router-link to="/tutorials" class="settings-menu-item" @click="showMobileSettings = false">
            <span class="item-icon" style="background:var(--color-primary);">
              <i class="fa-solid fa-film"></i>
            </span>
            <span>Tutoriales en Video</span>
            <i class="fa-solid fa-chevron-right arrow-icon"></i>
          </router-link>

          <router-link to="/reports" class="settings-menu-item" @click="showMobileSettings = false">
            <span class="item-icon" style="background:var(--color-primary);">
              <i class="fa-solid fa-file-invoice-dollar"></i>
            </span>
            <span>Reportes & Suscripciones</span>
            <i class="fa-solid fa-chevron-right arrow-icon"></i>
          </router-link>

          <router-link to="/settings" class="settings-menu-item" @click="showMobileSettings = false">
            <span class="item-icon settings-color">
              <i class="fa-solid fa-gear"></i>
            </span>
            <span>Ajustes y Categorías</span>
            <i class="fa-solid fa-chevron-right arrow-icon"></i>
          </router-link>

          <router-link v-if="isAdmin" to="/admin" class="settings-menu-item" @click="showMobileSettings = false">
            <span class="item-icon admin-color">
              <i class="fa-solid fa-shield-halved"></i>
            </span>
            <span>Administración</span>
            <i class="fa-solid fa-chevron-right arrow-icon"></i>
          </router-link>

          <router-link to="/legal" class="settings-menu-item" @click="showMobileSettings = false">
            <span class="item-icon" style="background:#64748b;">
              <i class="fa-solid fa-file-contract"></i>
            </span>
            <span>Privacidad y Términos</span>
            <i class="fa-solid fa-chevron-right arrow-icon"></i>
          </router-link>

          <hr class="menu-divider" />

          <a href="#" @click.prevent="logoutAndClose" class="settings-menu-item logout-item">
            <span class="item-icon logout-color">
              <i class="fa-solid fa-arrow-right-from-bracket"></i>
            </span>
            <span>Cerrar Sesión</span>
            <i class="fa-solid fa-chevron-right arrow-icon"></i>
          </a>
        </div>
      </div>
    </div>

    <!-- Contenido principal -->
    <main class="content-wrapper">
      <!-- Estado sin conexión: qué se está viendo y qué falta por enviar -->
      <div v-if="isAuthenticated && (!offline.online || offline.pending > 0 || offline.syncing)" class="offline-banner" :class="{ syncing: offline.online }" role="status">
        <i class="fa-solid" :class="offline.online ? 'fa-rotate fa-spin' : 'fa-wifi'"></i>
        <span v-if="!offline.online">
          Sin conexión{{ offline.servingCache ? ' · ves tus últimos datos guardados' : '' }}.
          <template v-if="offline.pending"> {{ offline.pending }} {{ offline.pending === 1 ? 'cambio espera' : 'cambios esperan' }} para enviarse.</template>
          <template v-else> Puedes seguir anotando gastos y usando tu lista de compras.</template>
        </span>
        <span v-else>Enviando {{ offline.pending }} {{ offline.pending === 1 ? 'cambio guardado' : 'cambios guardados' }} sin conexión...</span>
      </div>
      <div v-if="isAuthenticated && syncNotice" class="offline-banner done" role="status" @click="syncNotice = ''">
        <i class="fa-solid fa-circle-check"></i><span>{{ syncNotice }}</span>
      </div>
      <div v-if="isAuthenticated && offline.failed.length" class="offline-banner failed" role="alert">
        <i class="fa-solid fa-triangle-exclamation"></i>
        <span>No se pudo registrar: {{ offline.failed.map(f => f.desc + ' — ' + f.reason).join('; ') }}</span>
        <button class="offline-close" @click="offline.failed.splice(0)">&times;</button>
      </div>
      <router-view v-slot="{ Component }">
        <transition name="fade" mode="out-in">
          <component :is="Component" @auth-change="checkAuth" />
        </transition>
      </router-view>
    </main>
  </div>
</template>

<script>
import { ref, onMounted, watch } from 'vue'
import { getActiveProvider } from './utils/aiProvider.js'
import { privacyMode, togglePrivacyMode } from './utils/money.js'
import { offlineState, offlineFetch, startOfflineSync, flushQueue, syncNow, cacheClear } from './utils/offline.js'
import { unsubscribeOnLogout } from './utils/pushClient.js'
import { API_BASE } from './config.js'
import { useRouter, useRoute } from 'vue-router'

export default {
  name: 'App',
  setup() {
    const isAuthenticated = ref(false)
    const isAdmin = ref(false)
    const currentTheme = ref(localStorage.getItem('theme') || 'dark')
    const user = ref({ name: '', email: '' })
    const userInitials = ref('')
    const router = useRouter()
    const route = useRoute()

    // Estados de navegación móvil
    const showQuickActions = ref(false)
    const showMobileSettings = ref(false)

    // Bloquear el scroll de la página de fondo mientras cualquiera de las
    // hojas emergentes (Nuevo / Menú) está abierta. Sin esto, al arrastrar
    // dentro de la hoja para bajar hasta el final, el gesto se lo queda la
    // página de fondo (que es más larga) en vez del propio menú, y se
    // siente como que no deja desplazarse del todo.
    watch([showQuickActions, showMobileSettings], ([quick, settings]) => {
      document.body.style.overflow = (quick || settings) ? 'hidden' : ''
    })

    // Alto máximo del menú calculado con window.innerHeight en vez de
    // unidades vh/dvh: en una PWA instalada en pantalla de inicio (iOS
    // standalone), vh/dvh a veces se calculan mal y dejan contenido
    // inalcanzable aunque el scroll interno funcione bien. innerHeight
    // siempre refleja el alto real visible. Se recalcula cada vez que se
    // abre el menú (por si giró la pantalla o cambió el teclado) y al
    // rotar/redimensionar mientras está abierto.
    const sheetMaxHeight = ref('85vh')
    const recalcSheetMaxHeight = () => {
      sheetMaxHeight.value = Math.round(window.innerHeight * 0.85) + 'px'
    }
    watch(showMobileSettings, (open) => {
      if (open) recalcSheetMaxHeight()
    })
    window.addEventListener('resize', () => {
      if (showMobileSettings.value) recalcSheetMaxHeight()
    })

    const checkAuth = () => {
      isAuthenticated.value = !!localStorage.getItem('token')
      const userData = JSON.parse(localStorage.getItem('user') || '{}')
      user.value = userData
      isAdmin.value = userData.role === 'admin'
      // Al entrar (o cambiar de cuenta): enviar lo pendiente de esta cuenta y
      // poner al día su base de datos local.
      if (isAuthenticated.value) {
        flushQueue().catch(() => {})
        syncNow()
      }
      
      if (userData.name) {
        const parts = userData.name.split(' ')
        userInitials.value = parts.map(p => p[0]).join('').substring(0, 2).toUpperCase()
      } else {
        userInitials.value = 'U'
      }
    }

    const logout = () => {
      // Los avisos y la copia sin conexión son de esta cuenta: no se dejan en
      // el dispositivo. La baja de push sale antes de borrar el token.
      unsubscribeOnLogout()
      cacheClear()
      window._sessionExpiredHandled = false
      localStorage.removeItem('token')
      localStorage.removeItem('user')
      checkAuth()
      router.push('/login')
    }

    const logoutAndClose = () => {
      showMobileSettings.value = false
      logout()
    }

    const toggleTheme = () => {
      const newTheme = currentTheme.value === 'dark' ? 'light' : 'dark'
      currentTheme.value = newTheme
      localStorage.setItem('theme', newTheme)
      document.body.classList.toggle('light-theme', newTheme === 'light')
    }

    const triggerQuickAction = (actionType) => {
      showQuickActions.value = false
      router.push({ path: '/', query: { action: actionType, t: Date.now() } })
    }

    // Cierra la sesión vencida una sola vez y lleva al login explicando qué
    // pasó, en vez de dejar la app girando con un error de servidor engañoso.
    const handleSessionExpired = () => {
      if (window._sessionExpiredHandled) return
      window._sessionExpiredHandled = true

      localStorage.removeItem('token')
      localStorage.removeItem('user')
      checkAuth()
      router.push({ path: '/login', query: { expirada: '1' } })
    }

    // Interceptor global de fetch para inyectar automáticamente la cabecera X-Workspace y parámetro ?workspace=...
    // SOLO debe tocar peticiones a NUESTRO backend (contienen /api/ o .php):
    // agregarle X-Workspace a peticiones externas (p.ej. googleapis.com para
    // el respaldo en Google Drive) hace que el preflight CORS de esos
    // servicios la rechace por ser una cabecera no permitida, y el fetch
    // falla con el genérico "Failed to fetch" sin más detalle.
    if (!window._fetchPatched) {
      const originalFetch = window.fetch
      window.fetch = function(url, options = {}) {
        options = options || {}
        const isOwnBackend = typeof url === 'string' && (url.includes('/api/') || url.includes('.php'))

        if (isOwnBackend) {
          options.headers = options.headers || {}
          const ws = localStorage.getItem('active_workspace') || 'personal'

          const hasHeader = (name) => {
            if (options.headers instanceof Headers) return options.headers.has(name)
            if (Array.isArray(options.headers)) return options.headers.some(([k]) => k.toLowerCase() === name.toLowerCase())
            return Object.keys(options.headers).some(k => k.toLowerCase() === name.toLowerCase())
          }
          const setHeader = (name, value) => {
            if (options.headers instanceof Headers) options.headers.set(name, value)
            else if (Array.isArray(options.headers)) options.headers.push([name, value])
            else options.headers[name] = value
          }

          setHeader('X-Workspace', ws)
          // Proveedor de IA en uso (Gemini o Groq), para que el servidor sepa a
          // quién enviarle la clave. Si la petición ya trae uno explícito (la
          // verificación de una clave nueva en Ajustes) se respeta.
          if (!hasHeader('X-AI-Provider')) {
            setHeader('X-AI-Provider', getActiveProvider())
          }

          if (!url.includes('workspace=')) {
            const sep = url.includes('?') ? '&' : '?'
            url = `${url}${sep}workspace=${ws}`
          }
        }

        // Las peticiones a nuestro backend pasan por la capa sin conexión
        // (copia de lecturas y cola de movimientos nuevos).
        const doFetch = isOwnBackend ? offlineFetch(originalFetch, url, options) : originalFetch(url, options)
        return doFetch.then(response => {
          if (isOwnBackend) {
            // El backend renueva el token cuando le queda poca vida: si viene
            // uno nuevo, se guarda para que la sesión no caduque estando activo.
            const renovado = response.headers.get('X-Refreshed-Token')
            if (renovado) {
              try { localStorage.setItem('token', renovado) } catch (e) {}
            }

            // Sesión vencida o inválida. Antes esto no se manejaba en ningún
            // sitio: cada vista recibía un 401, lo trataba como "fallo de red"
            // y mostraba "no se pudo acceder al servidor" girando para siempre,
            // sin decirle al usuario que solo tenía que volver a entrar.
            // Se excluye auth.php porque ahí un 401 significa "credenciales
            // incorrectas", no sesión vencida.
            if (response.status === 401 && !url.includes('auth.php')) {
              handleSessionExpired()
            }
          }
          return response
        })
      }
      window._fetchPatched = true
      startOfflineSync(originalFetch, API_BASE)
      window._rawFetch = originalFetch
    }

    const offline = offlineState
    const syncNotice = ref('')
    let syncNoticeTimer = null
    window.addEventListener('abaco-synced', (e) => {
      const n = e.detail?.sent || 0
      syncNotice.value = n === 1 ? 'Se envió el cambio que guardaste sin conexión.' : `Se enviaron ${n} cambios que guardaste sin conexión.`
      clearTimeout(syncNoticeTimer)
      syncNoticeTimer = setTimeout(() => { syncNotice.value = '' }, 6000)
    })

    const activeWorkspace = ref(localStorage.getItem('active_workspace') || 'personal')
    const businessName = ref('')

    const updateBusinessNameFromStorage = () => {
      try {
        const u = JSON.parse(localStorage.getItem('user') || '{}')
        businessName.value = u.business_name || 'Mi Negocio'
      } catch (e) {
        businessName.value = 'Mi Negocio'
      }
    }

    watch(() => activeWorkspace.value, (newWs) => {
      document.body.classList.toggle('business-workspace-mode', newWs === 'business')
    }, { immediate: true })

    const toggleWorkspace = () => {
      const next = activeWorkspace.value === 'personal' ? 'business' : 'personal'
      activeWorkspace.value = next
      localStorage.setItem('active_workspace', next)
      window.dispatchEvent(new CustomEvent('workspace-changed', { detail: { workspace: next } }))
    }

    onMounted(() => {
      checkAuth()
      updateBusinessNameFromStorage()
      window.addEventListener('user-updated', updateBusinessNameFromStorage)

      // Cargar e inicializar tema
      const savedTheme = localStorage.getItem('theme') || 'dark'
      currentTheme.value = savedTheme
      document.body.classList.toggle('light-theme', savedTheme === 'light')
    })

    // Monitorear cambios en las rutas para validar autenticación
    watch(() => route.path, () => {
      checkAuth()
      updateBusinessNameFromStorage()
    })

    return {
      offline,
      syncNotice,
      activeWorkspace,
      businessName,
      toggleWorkspace,
      isAuthenticated,
      isAdmin,
      currentTheme,
      user,
      userInitials,
      checkAuth,
      logout,
      logoutAndClose,
      toggleTheme,
      showQuickActions,
      showMobileSettings,
      sheetMaxHeight,
      triggerQuickAction,
      privacyMode,
      togglePrivacyMode
    }
  }
}
</script>

<style>
/* Botón de modo discreto en la barra lateral: luce como un enlace más */
.privacy-toggle {
  text-align: left;
}
/* Botón de Tema Flotante (Apple HIG) */
.theme-toggle-floating {
  position: fixed;
  top: 14px;
  right: 14px;
  z-index: 1000;
  width: 36px;
  height: 36px;
  border-radius: 50%;
  background: var(--card-bg);
  backdrop-filter: blur(20px);
  -webkit-backdrop-filter: blur(20px);
  border: 1px solid var(--card-border);
  color: var(--text-primary);
  display: flex;
  align-items: center;
  justify-content: center;
  cursor: pointer;
  box-shadow: 0 4px 14px rgba(0, 0, 0, 0.12);
  transition: var(--transition-smooth);
}
.theme-toggle-floating:hover {
  transform: scale(1.05);
}
.theme-toggle-floating:active {
  transform: scale(0.95);
}

/* Estilos de Logo en Barra Lateral (Apple HIG) */
.sidebar-logo {
  display: none;
  width: 100%;
  padding-bottom: 20px;
  margin-bottom: 10px;
  border-bottom: 1px solid var(--card-border);
  justify-content: center;
  align-items: center;
}
.sidebar-logo .logo-img {
  max-height: 38px;
  width: auto;
}
.sidebar-logo .logo-light {
  display: none;
}
body.light-theme .sidebar-logo .logo-dark {
  display: none;
}
body.light-theme .sidebar-logo .logo-light {
  display: block;
}
@media (min-width: 769px) {
  .sidebar-logo {
    display: flex;
  }
}

/* ==========================================================================
   MENÚ AJUSTES MÓVIL ESTILO APPLE (iOS HIG)
   ========================================================================== */
.mobile-settings-overlay {
  position: fixed;
  top: 0;
  left: 0;
  right: 0;
  bottom: 0;
  background: rgba(0, 0, 0, 0.4);
  z-index: 2000;
  display: flex;
  justify-content: flex-end;
  align-items: flex-end;
  backdrop-filter: blur(10px);
  -webkit-backdrop-filter: blur(10px);
}

.mobile-settings-sheet {
  width: 100%;
  max-height: 85vh;
  max-height: 85dvh; /* dvh: alto real visible en móvil, sin la barra de direcciones */
  border-radius: var(--radius-lg) var(--radius-lg) 0 0;
  background: var(--card-bg);
  border: 1px solid var(--card-border);
  border-bottom: none;
  padding: 24px;
  display: flex;
  flex-direction: column;
  animation: slideUpMobile 0.4s cubic-bezier(0.16, 1, 0.3, 1);
  overflow-y: auto;
  /* Sin esto, al llegar al final del menú el gesto de arrastre "se pasa" a
     la página de fondo (que sigue siendo más larga) en vez de quedarse
     quieto - se sentía como que el menú no dejaba bajar del todo. */
  overscroll-behavior: contain;
  -webkit-overflow-scrolling: touch;
  touch-action: pan-y;
  /* Bug clásico de flexbox: un contenedor flex con overflow-y:auto que es a
     su vez hijo de otro flex (aquí, .mobile-settings-overlay) puede no
     encogerse por debajo del tamaño de su contenido si no se fuerza
     min-height:0 - en algunos navegadores eso deja el overflow "atascado"
     aunque overflow-y:auto esté puesto. */
  min-height: 0;
}

.settings-sheet-header {
  display: flex;
  justify-content: space-between;
  align-items: center;
  margin-bottom: 24px;
  flex-shrink: 0;
}

.settings-sheet-header h3 {
  font-size: 20px;
  font-weight: 700;
  color: var(--text-primary);
}

.close-sheet-btn {
  background: rgba(255, 255, 255, 0.08);
  border: none;
  color: var(--text-secondary);
  width: 32px;
  height: 32px;
  border-radius: 50%;
  font-size: 14px;
  display: flex;
  align-items: center;
  justify-content: center;
  cursor: pointer;
}
body.light-theme .close-sheet-btn {
  background: rgba(0, 0, 0, 0.05);
}

/* Resumen del perfil */
.user-profile-summary {
  display: flex;
  align-items: center;
  gap: 16px;
  background: rgba(255, 255, 255, 0.02);
  padding: 16px;
  border-radius: var(--radius-md);
  border: 1px solid var(--card-border);
  margin-bottom: 24px;
  flex-shrink: 0;
}
body.light-theme .user-profile-summary {
  background: rgba(0, 0, 0, 0.01);
}

.profile-avatar {
  width: 50px;
  height: 50px;
  border-radius: 50%;
  background: var(--color-primary);
  color: #ffffff;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 18px;
  font-weight: 700;
}

.profile-info {
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.profile-info strong {
  font-size: 16px;
  color: var(--text-primary);
}

.profile-info span {
  font-size: 13px;
  color: var(--text-muted);
}

/* Lista de items */
.settings-menu-list {
  display: flex;
  flex-direction: column;
  background: rgba(255, 255, 255, 0.02);
  border-radius: var(--radius-md);
  border: 1px solid var(--card-border);
  overflow: hidden;
  /* CAUSA REAL DEL BUG: .mobile-settings-sheet es flex-column con
     overflow-y:auto, y por defecto TODOS sus hijos flex tienen
     flex-shrink:1 - así que el layout comprimía esta lista para que todo
     "cupiera" dentro de max-height, y como esta lista tiene overflow:hidden,
     esa compresión recortaba/escondía los últimos ítems (Admin, Legal,
     Cerrar Sesión) en vez de dejar que el padre entrara en scroll. Con
     flex-shrink:0 la lista mantiene su alto real y el padre sí scrollea. */
  flex-shrink: 0;
  margin-bottom: 20px;
}
body.light-theme .settings-menu-list {
  background: rgba(0, 0, 0, 0.01);
}

.settings-menu-item {
  display: flex;
  align-items: center;
  padding: 16px;
  text-decoration: none;
  color: var(--text-primary);
  font-size: 15px;
  font-weight: 500;
  transition: var(--transition-smooth);
  border-bottom: 1px solid var(--card-border);
}

.settings-menu-item:last-child {
  border-bottom: none;
}

.settings-menu-item:hover {
  background: rgba(255, 255, 255, 0.05);
}
body.light-theme .settings-menu-item:hover {
  background: rgba(0, 0, 0, 0.02);
}

.item-icon {
  width: 32px;
  height: 32px;
  border-radius: 8px;
  display: flex;
  align-items: center;
  justify-content: center;
  color: #fff;
  font-size: 14px;
  margin-right: 14px;
}

.budgets-color { background: #ff9f0a; }
.loans-color { background: #30d158; }
.settings-color { background: #8e8e93; }
.admin-color { background: var(--color-primary); }
.logout-color { background: #ff453a; }

body.light-theme .budgets-color { background: #ff9500; }
body.light-theme .loans-color { background: #2fa84e; }
body.light-theme .settings-color { background: #8e8e93; }
body.light-theme .admin-color { background: var(--color-primary); }
body.light-theme .logout-color { background: #ff3b30; }

.arrow-icon {
  margin-left: auto;
  font-size: 12px;
  color: var(--text-muted);
}

.menu-divider {
  border: 0;
  border-top: 1px solid var(--card-border);
  margin: 0;
}

.logout-item span {
  color: var(--color-danger);
}

/* Avatar del ítem "Menú" en la barra inferior móvil (mismo estilo que el
   avatar que antes vivía en el header de arriba, ahora reubicado abajo) */
.nav-menu-avatar {
  width: 22px;
  height: 22px;
  border-radius: 50%;
  background: var(--color-primary);
  color: #fff;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 9.5px;
  font-weight: 700;
}
.nav-item.router-link-active .nav-menu-avatar,
.nav-item.active .nav-menu-avatar {
  box-shadow: 0 0 0 2px var(--color-primary);
}

@media (max-width: 768px) {
  .desktop-only-workspace {
    display: none !important;
  }
}
</style>

<style>
/* Estilos globales importados en main.css */
.offline-banner {
  display: flex; align-items: center; gap: 10px; margin: 0 0 14px; padding: 10px 14px;
  border-radius: 12px; font-size: 13px; line-height: 1.35;
  background: rgba(234, 179, 8, 0.12); border: 1px solid rgba(234, 179, 8, 0.35); color: var(--text-primary);
}
.offline-banner i { color: #eab308; flex-shrink: 0; }
.offline-banner.syncing { background: rgba(59, 130, 246, 0.12); border-color: rgba(59, 130, 246, 0.35); }
.offline-banner.syncing i { color: #3b82f6; }
.offline-banner.done { background: rgba(16, 185, 129, 0.12); border-color: rgba(16, 185, 129, 0.35); cursor: pointer; }
.offline-banner.done i { color: #10b981; }
.offline-banner.failed { background: rgba(239, 68, 68, 0.12); border-color: rgba(239, 68, 68, 0.35); }
.offline-banner.failed i { color: #ef4444; }
.offline-banner span { flex: 1; }
.offline-close { background: none; border: none; color: var(--text-secondary); font-size: 18px; cursor: pointer; }
</style>
