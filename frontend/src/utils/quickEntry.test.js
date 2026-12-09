import { describe, it, expect } from 'vitest'
import { parseQuickEntry, parseAmountTokens } from './quickEntry.js'

const accounts = [
  { id: 1, name: 'Tarjeta BBVA', type: 'tarjeta_credito' },
  { id: 2, name: 'Efectivo', type: 'efectivo' },
  { id: 3, name: 'Ahorros', bank_name: 'Bancolombia', type: 'banco' },
  { id: 4, name: 'Visa Oro', bank_name: 'Davivienda', type: 'tarjeta_credito' }
]
const categories = [
  { id: 10, name: 'Alimentación', type: 'egreso' },
  { id: 11, name: 'Transporte', type: 'egreso' },
  { id: 12, name: 'Salud', type: 'egreso' },
  { id: 13, name: 'Salario', type: 'ingreso' },
  { id: 14, name: 'Servicios Públicos', type: 'egreso' }
]
const ctx = { accounts, categories, today: new Date(2026, 11, 9) }

describe('parseAmountTokens', () => {
  const amt = (s) => parseAmountTokens(s.split(' '), 0)?.amount
  it('entiende miles, decimales y sufijos', () => {
    expect(amt('150')).toBe(150)
    expect(amt('$20.000')).toBe(20000)
    expect(amt('1.500.000')).toBe(1500000)
    expect(amt('25,50')).toBe(25.5)
    expect(amt('150k')).toBe(150000)
    expect(amt('150 mil')).toBe(150000)
    expect(amt('1,5m')).toBe(1500000)
    expect(amt('2 millones')).toBe(2000000)
  })
  it('rechaza lo que no es monto', () => {
    expect(amt('tacos')).toBeUndefined()
    expect(amt('0')).toBeUndefined()
  })
})

describe('parseQuickEntry', () => {
  it('el ejemplo clásico: monto, concepto, tarjeta y categoría', () => {
    const r = parseQuickEntry('150 tacos tarjeta bbva', ctx)
    expect(r.amount).toBe(150)
    expect(r.type).toBe('egreso')
    expect(r.description).toBe('Tacos')
    expect(r.account_id).toBe(1)
    expect(r.category_id).toBe(10)
    expect(r.date).toBe('2026-12-09')
  })

  it('el monto puede ir al final y la cuenta por banco', () => {
    const r = parseQuickEntry('uber al aeropuerto bancolombia 32 mil', ctx)
    expect(r.amount).toBe(32000)
    expect(r.account_id).toBe(3)
    expect(r.category_id).toBe(11)
    expect(r.description).toBe('Uber al aeropuerto')
  })

  it('efectivo y ayer', () => {
    const r = parseQuickEntry('ayer 12.000 farmacia en efectivo', ctx)
    expect(r.amount).toBe(12000)
    expect(r.account_id).toBe(2)
    expect(r.category_id).toBe(12)
    expect(r.date).toBe('2026-12-08')
    expect(r.description).toBe('Farmacia')
  })

  it('reconoce ingresos', () => {
    const r = parseQuickEntry('+2.500.000 salario ahorros', ctx)
    expect(r.type).toBe('ingreso')
    expect(r.amount).toBe(2500000)
    expect(r.category_id).toBe(13)
    expect(r.account_id).toBe(3)
  })

  it('"tarjeta" sola con varias tarjetas no adivina', () => {
    const r = parseQuickEntry('80 cine tarjeta', ctx)
    expect(r.account_id).toBeNull()
    expect(r.description).toBe('Cine tarjeta')
  })

  it('sin monto devuelve null para que el usuario lo escriba', () => {
    const r = parseQuickEntry('internet', ctx)
    expect(r.amount).toBeNull()
    expect(r.category_id).toBe(14)
  })

  it('texto vacío', () => {
    expect(parseQuickEntry('', ctx).amount).toBeNull()
  })
})
