import { describe, it, expect } from 'vitest'
import { planSnapshot, txOpFromQueueItem, overlayTransactions, overlayBalances, queryTransactions, normWs } from './localData.js'

const API = 'https://abaco.briela.app/backend/api'
const accounts = [
  { id: 1, name: 'Nequi', balance: 100000, tax_exempt: 1 },
  { id: 2, name: 'Bancolombia', balance: 500000, tax_exempt: 0 }
]
const categories = [{ id: 10, name: 'Comida', color: '#f00', icon: 'utensils' }]
const rows = [
  { id: 5, account_id: 1, category_id: 10, type: 'egreso', amount: 2000, description: 'Pan', date: '2026-12-10', installments_total: 1 },
  { id: 6, account_id: 2, category_id: null, type: 'ingreso', amount: 900000, description: 'Sueldo', date: '2026-12-01', installments_total: 1 },
  { id: 7, account_id: 2, category_id: 10, type: 'egreso', amount: 1200000, description: 'Nevera', date: '2026-11-20', installments_total: 12 }
]

describe('normWs', () => {
  it('normaliza como el backend', () => {
    expect(normWs('BUSINESS')).toBe('business')
    expect(normWs(null)).toBe('personal')
    expect(normWs('')).toBe('personal')
  })
})

describe('planSnapshot', () => {
  it('incremental: guarda lo cambiado y borra lo que ya no está en el servidor', () => {
    const plan = planSnapshot([5, 6, 7], { full: false, transactions: [{ id: 8 }], transaction_ids: [5, 7, 8] })
    expect(plan.put.map(t => t.id)).toEqual([8])
    expect(plan.remove).toEqual([6])
  })
  it('completa: borra todo lo que no vino', () => {
    const plan = planSnapshot([5, 6], { full: true, transactions: [{ id: 6 }], transaction_ids: [6] })
    expect(plan.remove).toEqual([5])
  })
})

describe('txOpFromQueueItem', () => {
  it('reconoce crear, editar y borrar', () => {
    const body = JSON.stringify({ account_id: 1, type: 'egreso', amount: 500 })
    expect(txOpFromQueueItem({ url: `${API}/transactions.php?workspace=personal`, method: 'POST', body, localId: -9, ref: 'r1' }))
      .toMatchObject({ kind: 'create', id: -9, data: { amount: 500 } })
    expect(txOpFromQueueItem({ url: `${API}/transactions.php?id=5&workspace=personal`, method: 'PUT', body, prev: rows[0] }))
      .toMatchObject({ kind: 'update', id: 5, prev: rows[0] })
    expect(txOpFromQueueItem({ url: `${API}/transactions.php?id=5`, method: 'DELETE' })).toMatchObject({ kind: 'delete', id: 5 })
    expect(txOpFromQueueItem({ url: `${API}/shopping.php`, method: 'POST', body: '{}' })).toBeNull()
  })
})

describe('overlayTransactions', () => {
  it('agrega lo creado, reemplaza lo editado y quita lo borrado', () => {
    const ops = [
      { kind: 'create', id: -1, data: { account_id: 1, category_id: 10, type: 'egreso', amount: 3000, description: 'Tinto', date: '2026-12-10' } },
      { kind: 'update', id: 5, data: { amount: 2500 }, prev: rows[0] },
      { kind: 'delete', id: 6, prev: rows[1] }
    ]
    const out = overlayTransactions(rows, ops, accounts, categories)
    expect(out.map(r => r.id).sort()).toEqual([-1, 5, 7].sort())
    const tinto = out.find(r => r.id === -1)
    expect(tinto).toMatchObject({ pending: true, account_name: 'Nequi', category_name: 'Comida', amount: 3000 })
    expect(out.find(r => r.id === 5)).toMatchObject({ amount: 2500, description: 'Pan', pending: true })
  })
})

describe('overlayBalances', () => {
  it('aplica lo pendiente a los saldos, con 4x1000 en cuentas no exentas', () => {
    const ops = [
      { kind: 'create', id: -1, data: { account_id: 1, type: 'egreso', amount: 3000 } },     // exenta
      { kind: 'create', id: -2, data: { account_id: 2, type: 'egreso', amount: 10000 } },    // 4x1000 = 40
      { kind: 'create', id: -3, data: { account_id: 2, type: 'transferencia', amount: 1000, transfer_to_account_id: 1 } }
    ]
    const out = overlayBalances(accounts, ops)
    expect(out.find(a => a.id === 1).balance).toBe(100000 - 3000 + 1000)
    expect(out.find(a => a.id === 2).balance).toBe(500000 - 10040 - 1004)
    expect(out.find(a => a.id === 1).pending).toBe(true)
  })
  it('editar revierte lo anterior y aplica lo nuevo; borrar lo revierte', () => {
    const ops = [
      { kind: 'update', id: 5, data: { amount: 2500 }, prev: rows[0] },
      { kind: 'delete', id: 6, prev: rows[1] }
    ]
    const out = overlayBalances(accounts, ops)
    expect(out.find(a => a.id === 1).balance).toBe(100000 + 2000 - 2500)
    expect(out.find(a => a.id === 2).balance).toBe(500000 - 900000)
  })
  it('sin pendientes no cambia nada', () => {
    expect(overlayBalances(accounts, [])).toEqual(accounts)
  })
})

describe('queryTransactions', () => {
  it('ordena por fecha y aplica el límite', () => {
    const out = queryTransactions(rows, 'limit=2', accounts, categories)
    expect(out.map(r => r.id)).toEqual([5, 6])
    expect(out[0]).toMatchObject({ account_name: 'Nequi', category_name: 'Comida', category_icon: 'utensils' })
  })
  it('filtra como el servidor', () => {
    expect(queryTransactions(rows, 'type=ingreso').map(r => r.id)).toEqual([6])
    expect(queryTransactions(rows, 'account_id=2').map(r => r.id)).toEqual([6, 7])
    expect(queryTransactions(rows, 'uncategorized=1').map(r => r.id)).toEqual([6])
    expect(queryTransactions(rows, 'category_id=10').map(r => r.id)).toEqual([5, 7])
    expect(queryTransactions(rows, 'installments=1').map(r => r.id)).toEqual([7])
    expect(queryTransactions(rows, 'start_date=2026-12-01&end_date=2026-12-09').map(r => r.id)).toEqual([6])
  })
  it('lo anotado sin conexión va primero en su día', () => {
    const withPending = [...rows, { id: -5, account_id: 1, type: 'egreso', amount: 1, date: '2026-12-10', pending: true }]
    expect(queryTransactions(withPending, '').map(r => r.id).slice(0, 2)).toEqual([-5, 5])
  })
})
