import { describe, it, expect } from 'vitest'
import { monthlyEquivalent } from './recurring.js'

describe('monthlyEquivalent', () => {
  it('convierte cada frecuencia a su peso mensual', () => {
    expect(monthlyEquivalent(1000, 'mensual')).toBe(1000)
    expect(monthlyEquivalent(1200, 'anual')).toBe(100)
    expect(monthlyEquivalent(1200, 'semanal')).toBe(5200)
    expect(monthlyEquivalent(1200, 'quincenal')).toBe(2600)
    expect(monthlyEquivalent(10, 'diario')).toBe(304)
  })
  it('tolera montos vacíos y frecuencias raras', () => {
    expect(monthlyEquivalent('', 'mensual')).toBe(0)
    expect(monthlyEquivalent(500, 'otra')).toBe(500)
  })
})
