// Service worker de Ábaco: permite abrir la app sin conexión.
//
// Antes se desactivó porque servía versiones viejas después de cada deploy.
// Esta versión evita ese problema por diseño:
// - La página (index.html / navegaciones) va SIEMPRE primero a la red; la
//   copia guardada solo se usa si no hay conexión. Con red, el usuario
//   recibe la versión recién publicada.
// - Solo los archivos de assets/ con hash en el nombre (BUILD-xxxx.js) se
//   sirven desde caché: un deploy genera nombres nuevos, así que una copia
//   guardada nunca puede quedar desactualizada.
// - La API (backend/api) no pasa por aquí: los datos sin conexión los maneja
//   la app (src/utils/offline.js) con IndexedDB, por usuario.
const PAGES = 'abaco-pages-v4'
const ASSETS = 'abaco-assets-v4'
const MAX_ASSETS = 120

self.addEventListener('install', (event) => {
  event.waitUntil(
    caches.open(PAGES)
      .then((cache) => cache.addAll(['./', './index.html', './manifest.json']))
      .catch(() => {})
      .then(() => self.skipWaiting())
  )
})

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys()
      .then((keys) => Promise.all(keys.filter((k) => k !== PAGES && k !== ASSETS).map((k) => caches.delete(k))))
      .then(() => self.clients.claim())
  )
})

// Recorta el caché de assets: las versiones de deploys anteriores sobran.
async function trimAssets() {
  const cache = await caches.open(ASSETS)
  const keys = await cache.keys()
  for (let i = 0; i < keys.length - MAX_ASSETS; i++) await cache.delete(keys[i])
}

// Tras traer la página con red, guarda en caché TODAS las pantallas de esta
// versión (el bundle principal nombra cada vista que carga bajo demanda),
// para que cualquier sección abra sin conexión aunque no se haya visitado.
async function warmAssets(html, baseUrl) {
  try {
    const cache = await caches.open(ASSETS)
    const entry = [...html.matchAll(/assets\/[\w.-]+\.(?:js|css)/g)].map((m) => m[0])
    const urls = new Set(entry.map((p) => new URL(p, baseUrl).href))
    for (const p of entry.filter((e) => e.endsWith('.js'))) {
      const res = await fetch(new URL(p, baseUrl))
      if (!res.ok) continue
      const code = await res.clone().text()
      await cache.put(new URL(p, baseUrl).href, res)
      for (const m of code.matchAll(/"\.\/([\w.-]+\.(?:js|css))"/g)) {
        urls.add(new URL('assets/' + m[1], baseUrl).href)
      }
    }
    for (const u of urls) {
      if (!(await cache.match(u))) {
        const res = await fetch(u).catch(() => null)
        if (res && res.ok) await cache.put(u, res)
      }
    }
    await trimAssets()
  } catch (e) { /* sin red o sin espacio: se intentará en la próxima visita */ }
}

function isPage(request, url) {
  return request.mode === 'navigate' || url.pathname.endsWith('/') || url.pathname.endsWith('index.html') || url.pathname.endsWith('manifest.json')
}

self.addEventListener('fetch', (event) => {
  const { request } = event
  if (request.method !== 'GET') return
  const url = new URL(request.url)
  if (url.origin !== self.location.origin) return
  if (url.pathname.includes('/backend/') || url.pathname.endsWith('sw.js')) return

  if (isPage(request, url)) {
    event.respondWith(
      fetch(request)
        .then((res) => {
          if (res.ok) {
            const copy = res.clone()
            caches.open(PAGES).then((c) => c.put(request.mode === 'navigate' ? './index.html' : request, copy))
            if (!url.pathname.endsWith('manifest.json')) {
              const forWarm = res.clone()
              event.waitUntil(forWarm.text().then((html) => warmAssets(html, new URL('./', self.location.href).href)))
            }
          }
          return res
        })
        .catch(async () => {
          const cache = await caches.open(PAGES)
          return (await cache.match(request)) || (await cache.match('./index.html')) || Response.error()
        })
    )
    return
  }

  if (url.pathname.includes('/assets/')) {
    event.respondWith(
      caches.open(ASSETS).then(async (cache) => {
        const hit = await cache.match(request)
        if (hit) return hit
        const res = await fetch(request)
        if (res.ok) {
          cache.put(request, res.clone()).then(trimAssets)
        }
        return res
      })
    )
    return
  }

  // Íconos, favicon y demás: de la red, y la copia guardada si no hay señal.
  event.respondWith(
    fetch(request)
      .then((res) => {
        if (res.ok) {
          const copy = res.clone()
          caches.open(PAGES).then((c) => c.put(request, copy))
        }
        return res
      })
      .catch(() => caches.match(request).then((hit) => hit || Response.error()))
  )
})

// --- Notificaciones push -------------------------------------------------
// El servidor (backend/lib/push.php) manda {title, body, url, tag} cifrado.
self.addEventListener('push', (event) => {
  let data = {}
  try { data = event.data ? event.data.json() : {} } catch (e) { data = { body: event.data && event.data.text() } }
  const title = data.title || 'Ábaco'
  event.waitUntil(self.registration.showNotification(title, {
    body: data.body || '',
    tag: data.tag || undefined,
    renotify: !!data.tag,
    icon: './icons/icon-192x192.jpg',
    data: { url: data.url || '/' }
  }))
})

// Al tocar la notificación: enfoca una pestaña abierta de Ábaco y la lleva a
// la pantalla indicada, o abre una nueva.
self.addEventListener('notificationclick', (event) => {
  event.notification.close()
  const path = (event.notification.data && event.notification.data.url) || '/'
  const base = new URL('./', self.location.href)
  // La app usa rutas con hash (#/vacas/3).
  const target = base.href + '#' + (path.startsWith('/') ? path : '/' + path)
  event.waitUntil((async () => {
    const all = await self.clients.matchAll({ type: 'window', includeUncontrolled: true })
    for (const c of all) {
      if (c.url.startsWith(base.href)) {
        await c.focus()
        c.postMessage({ type: 'abaco-navigate', path })
        return
      }
    }
    await self.clients.openWindow(target)
  })())
})
