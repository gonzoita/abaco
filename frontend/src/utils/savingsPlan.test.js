import { describe, it, expect } from 'vitest'
import { savingsPlan } from './savingsPlan.js'

describe('savingsPlan', () => {
  const today = new Date(2026, 11, 9)
  it('reparte lo que falta entre los días que quedan (incluye hoy)', () => {
    const p = savingsPlan({ target_amount: 1000000, current_amount: 0, target_date: '2026-12-18' }, today)
    expect(p.daysLeft).toBe(10)
    expect(p.perDay).toBe(100000)
    expect(p.perWeek).toBe(700000)
  })
  it('descuenta lo ya ahorrado y redondea hacia arriba', () => {
    const p = savingsPlan({ target_amount: 1000, current_amount: 700, target_date: '2026-12-15' }, today)
    expect(p.remaining).toBe(300)
    expect(p.perDay).toBe(43) // 300 / 7 = 42.86
  })
  it('meta cumplida, sin fecha o vencida', () => {
    expect(savingsPlan({ target_amount: 100, current_amount: 100 }, today).done).toBe(true)
    expect(savingsPlan({ target_amount: 100, current_amount: 0 }, today)).toBeNull()
    const late = savingsPlan({ target_amount: 100, current_amount: 0, target_date: '2026-12-01' }, today)
    expect(late.overdue).toBe(true)
  })
})
