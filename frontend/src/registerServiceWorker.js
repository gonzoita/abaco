// Registra el service worker que permite abrir Ábaco sin conexión
// (public/sw.js). En desarrollo (vite dev) no se registra para no
// interferir con la recarga en caliente.
if ('serviceWorker' in navigator && import.meta.env.PROD) {
  window.addEventListener('load', () => {
    navigator.serviceWorker.register('./sw.js').catch((err) => {
      console.warn('No se pudo activar el modo sin conexión:', err)
    })
  })
}
