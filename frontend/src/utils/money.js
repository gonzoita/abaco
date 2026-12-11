// frontend/src/utils/money.js
// Formato de dinero único para todas las vistas, con "modo discreto": un
// interruptor que oculta los montos (útil en la calle o en una reunión).
// privacyMode es un ref de Vue, así que cualquier plantilla que llame a
// formatMoney se vuelve a pintar sola al cambiarlo.
import { ref } from 'vue'

const STORAGE_KEY = 'privacy_mode'
export const MASK = '••••'

function readStored() {
  try { return localStorage.getItem(STORAGE_KEY) === '1' } catch (e) { return false }
}

export const privacyMode = ref(readStored())

export function setPrivacyMode(on) {
  privacyMode.value = !!on
  try { localStorage.setItem(STORAGE_KEY, on ? '1' : '0') } catch (e) { /* sin almacenamiento: solo dura la sesión */ }
}

export function togglePrivacyMode() {
  setPrivacyMode(!privacyMode.value)
}

export function userCurrency() {
  try {
    const user = JSON.parse(localStorage.getItem('user') || '{}')
    if (user && user.currency) return user.currency
  } catch (e) { /* usuario sin datos: moneda por defecto */ }
  return 'COP'
}

export function localeFor(currency) {
  if (currency === 'COP') return 'es-CO'
  if (currency === 'MXN') return 'es-MX'
  if (currency === 'USD') return 'en-US'
  return 'de-DE'
}

/**
 * Formatea un monto. Opciones:
 *  - currency: por defecto la del usuario.
 *  - signed: antepone "-" a los negativos (formato de Cuentas).
 *  - reveal: ignora el modo discreto (formularios donde el usuario escribe).
 */
export function formatMoney(value, opts = {}) {
  const currency = opts.currency || userCurrency()
  const decimals = currency === 'USD' || currency === 'EUR' ? 2 : 0
  const n = Number(value)
  const safe = Number.isFinite(n) ? n : 0
  if (privacyMode.value && !opts.reveal) {
    return (opts.signed && safe < 0 ? '-' : '') + '$ ' + MASK
  }
  const fmt = new Intl.NumberFormat(localeFor(currency), {
    style: 'currency',
    currency,
    minimumFractionDigits: decimals,
    maximumFractionDigits: decimals
  })
  if (opts.signed) {
    const s = fmt.format(Math.abs(safe))
    return safe < 0 ? `-${s}` : s
  }
  return fmt.format(safe)
}
