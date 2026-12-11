import { describe, it, expect } from 'vitest'
import { installmentsBilled, installmentPlan } from './installments.js'

describe('installmentsBilled', () => {
  it('cuenta una cuota por cada corte después de la compra', () => {
    // Compra el 10 de enero, corte el día 15: cortes 15 ene, 15 feb, 15 mar
    expect(installmentsBilled('2026-01-10', 12, new Date(2026, 2, 20), 15)).toBe(3)
    // Compra el mismo día del corte: entra al corte siguiente
    expect(installmentsBilled('2026-01-15', 12, new Date(2026, 1, 15), 15)).toBe(1)
  })
  it('corte el 31 en meses cortos', () => {
    expect(installmentsBilled('2026-01-31', 6, new Date(2026, 2, 1), 31)).toBe(1) // 28 feb
  })
  it('sin día de corte usa meses cumplidos', () => {
    expect(installmentsBilled('2026-01-20', 12, new Date(2026, 3, 19))).toBe(2)
    expect(installmentsBilled('2026-01-20', 12, new Date(2026, 3, 20))).toBe(3)
  })
  it('nunca pasa del total ni es negativo', () => {
    expect(installmentsBilled('2020-01-01', 6, new Date(2026, 0, 1), 5)).toBe(6)
    expect(installmentsBilled('2027-01-01', 6, new Date(2026, 0, 1))).toBe(0)
  })
})

describe('installmentPlan', () => {
  it('la pantalla en 12 meses', () => {
    const p = installmentPlan({ amount: 1200000, installments_total: 12, date: '2026-01-10' }, new Date(2026, 4, 20), 15)
    expect(p.monthly).toBe(100000)
    expect(p.billed).toBe(5)
    expect(p.remainingCount).toBe(7)
    expect(p.remainingAmount).toBe(700000)
    expect(p.progress).toBe(42)
    expect(p.done).toBe(false)
  })
  it('terminada queda en cero', () => {
    const p = installmentPlan({ amount: 1000, installments_total: 3, date: '2025-01-01' }, new Date(2026, 0, 1))
    expect(p.done).toBe(true)
    expect(p.remainingAmount).toBe(0)
  })
})
