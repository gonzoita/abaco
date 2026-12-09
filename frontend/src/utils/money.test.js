import { describe, it, expect, beforeEach } from 'vitest'
import { formatMoney, setPrivacyMode, privacyMode, MASK } from './money.js'

const strip = (s) => s.replace(/\s/g, ' ')

describe('formatMoney', () => {
  beforeEach(() => setPrivacyMode(false))

  it('formatea pesos sin decimales y dólares con dos', () => {
    expect(strip(formatMoney(1500000, { currency: 'COP' }))).toBe('$ 1.500.000')
    expect(formatMoney(12.5, { currency: 'USD' })).toBe('$12.50')
  })

  it('signed antepone el signo a los negativos', () => {
    expect(strip(formatMoney(-2000, { currency: 'COP', signed: true }))).toBe('-$ 2.000')
  })

  it('valores inválidos cuentan como cero', () => {
    expect(strip(formatMoney(undefined, { currency: 'COP' }))).toBe('$ 0')
    expect(strip(formatMoney('abc', { currency: 'COP' }))).toBe('$ 0')
  })

  it('el modo discreto oculta los montos salvo reveal', () => {
    setPrivacyMode(true)
    expect(privacyMode.value).toBe(true)
    expect(formatMoney(1500000, { currency: 'COP' })).toBe('$ ' + MASK)
    expect(formatMoney(-5, { currency: 'COP', signed: true })).toBe('-$ ' + MASK)
    expect(strip(formatMoney(1000, { currency: 'COP', reveal: true }))).toBe('$ 1.000')
  })
})
