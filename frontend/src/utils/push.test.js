import { describe, it, expect } from 'vitest'
import { urlBase64ToUint8Array, pushSupport } from './push.js'

describe('urlBase64ToUint8Array', () => {
  it('decodifica base64url sin relleno', () => {
    expect(Array.from(urlBase64ToUint8Array('AQID_-8'))).toEqual([1, 2, 3, 255, 239])
  })
  it('una clave VAPID P-256 tiene 65 bytes y empieza en 0x04', () => {
    const key = 'BP' + 'A'.repeat(85)
    const out = urlBase64ToUint8Array(key)
    expect(out.length).toBe(65)
    expect(out[0]).toBe(4)
  })
})

describe('pushSupport', () => {
  const winWith = (standalone) => ({ PushManager: 1, Notification: 1, matchMedia: () => ({ matches: standalone }) })
  it('navegador con push', () => {
    expect(pushSupport({ userAgent: 'Chrome', serviceWorker: {} }, winWith(false))).toEqual({ supported: true, ios: false, needsInstall: false })
  })
  it('iPhone en Safari sin instalar: hay que agregarla a inicio', () => {
    const s = pushSupport({ userAgent: 'iPhone OS 17', serviceWorker: {} }, { matchMedia: () => ({ matches: false }) })
    expect(s).toEqual({ supported: false, ios: true, needsInstall: true })
  })
  it('navegador sin push y no iOS', () => {
    expect(pushSupport({ userAgent: 'Viejo' }, {}).needsInstall).toBe(false)
  })
})
