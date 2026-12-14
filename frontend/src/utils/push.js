// Notificaciones push: funciones puras (sin red), testeadas en push.test.js.
// La suscripción está en pushClient.js; el aviso lo muestra public/sw.js.

// Clave VAPID en base64url -> bytes, como la pide pushManager.subscribe.
export function urlBase64ToUint8Array(b64) {
  const pad = '='.repeat((4 - (b64.length % 4)) % 4)
  const raw = atob((b64 + pad).replace(/-/g, '+').replace(/_/g, '/'))
  const out = new Uint8Array(raw.length)
  for (let i = 0; i < raw.length; i++) out[i] = raw.charCodeAt(i)
  return out
}

// ¿Qué puede hacer este navegador? En iPhone/iPad solo funciona con la app
// agregada a la pantalla de inicio (iOS 16.4+).
export function pushSupport(nav = globalThis.navigator, win = globalThis.window) {
  const ua = (nav && nav.userAgent) || ''
  const ios = /iPad|iPhone|iPod/.test(ua) || (/Macintosh/.test(ua) && nav && nav.maxTouchPoints > 1)
  const standalone = !!(win && ((win.matchMedia && win.matchMedia('(display-mode: standalone)').matches) || (nav && nav.standalone)))
  const apis = !!(nav && 'serviceWorker' in nav && win && 'PushManager' in win && 'Notification' in win)
  if (apis) return { supported: true, ios, needsInstall: false }
  return { supported: false, ios, needsInstall: ios && !standalone }
}
