import { describe, it, expect } from 'vitest'
import { parseItemText, itemCost, listTotals, findPrice, priceVerdict, productKey, mergePurchaseIntoPrices } from './shopping.js'

describe('parseItemText', () => {
  it('entiende lo básico', () => {
    expect(parseItemText('leche')).toEqual({ name: 'Leche', quantity: 1, unit: '', price: null })
    expect(parseItemText('2 leche')).toEqual({ name: 'Leche', quantity: 2, unit: '', price: null })
  })
  it('cantidad, unidad y precio', () => {
    expect(parseItemText('2 kg papa 3500')).toEqual({ name: 'Papa', quantity: 2, unit: 'kg', price: 3500 })
    expect(parseItemText('2kg de tomate 4.200')).toEqual({ name: 'Tomate', quantity: 2, unit: 'kg', price: 4200 })
    expect(parseItemText('1,5 litros leche')).toEqual({ name: 'Leche', quantity: 1.5, unit: 'L', price: null })
  })
  it('x3, $ y unidad al final', () => {
    expect(parseItemText('arroz x3 $4.200')).toEqual({ name: 'Arroz', quantity: 3, unit: '', price: 4200 })
    expect(parseItemText('huevos 30 und')).toEqual({ name: 'Huevos', quantity: 30, unit: 'und', price: null })
  })
  it('un número pequeño al final es parte del nombre, no un precio', () => {
    expect(parseItemText('pilas aa 4')).toEqual({ name: 'Pilas aa 4', quantity: 1, unit: '', price: null })
    expect(parseItemText('7up')).toEqual({ name: '7up', quantity: 1, unit: '', price: null })
  })
})

describe('totales', () => {
  const items = [
    { name: 'Leche', quantity: 2, price: 4500, checked: true },
    { name: 'Pan', quantity: 1, price: null, checked: true },
    { name: 'Arroz', quantity: 1, price: 3000, checked: false }
  ]
  it('itemCost multiplica cantidad por precio', () => {
    expect(itemCost(items[0])).toBe(9000)
    expect(itemCost(items[1])).toBeNull()
  })
  it('listTotals', () => {
    expect(listTotals(items)).toEqual({ estimated: 12000, inCart: 9000, inCartCount: 2, unpricedInCart: 1, pending: 1 })
  })
})

describe('precios', () => {
  const prices = [{ key: 'leche alqueria', name: 'Leche Alquería', last_price: 4620, last_store: 'Éxito', min_price: 4200, min_store: 'D1', avg_price: 4500, times: 3, stores: [] }]
  it('productKey coincide con el backend', () => {
    expect(productKey('  Leche   Alquería ')).toBe('leche alqueria')
    expect(productKey('Pan tajado (500g)')).toBe('pan tajado 500g')
  })
  it('findPrice busca por clave normalizada', () => {
    expect(findPrice(prices, 'LECHE alqueria').min_store).toBe('D1')
    expect(findPrice(prices, 'Café')).toBeNull()
  })
  it('priceVerdict', () => {
    expect(priceVerdict(prices[0], 4100)).toBe('best')
    expect(priceVerdict(prices[0], 4200)).toBe('best')
    expect(priceVerdict(prices[0], 4250)).toBeNull() // dentro del 2 %
    expect(priceVerdict(prices[0], 4620)).toBe('above')
    expect(priceVerdict(prices[0], null)).toBeNull()
  })
  it('mergePurchaseIntoPrices actualiza sin esperar al servidor', () => {
    const out = mergePurchaseIntoPrices(prices, [{ name: 'Leche Alquería', price: 4000 }, { name: 'Café', price: 12000 }, { name: 'Sal', price: null }], 'Ara', '2026-12-14')
    const leche = out.find(p => p.key === 'leche alqueria')
    expect(leche).toMatchObject({ last_price: 4000, last_store: 'Ara', min_price: 4000, min_store: 'Ara', times: 4, change_pct: -13.4 })
    expect(leche.stores).toEqual([{ store: 'Ara', price: 4000, date: '2026-12-14' }])
    expect(out.find(p => p.key === 'cafe')).toMatchObject({ last_price: 12000, times: 1 })
    expect(out.find(p => p.key === 'sal')).toBeUndefined()
    expect(prices[0].last_price).toBe(4620) // no muta la original
  })
})
