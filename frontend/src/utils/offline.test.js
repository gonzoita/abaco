import { describe, it, expect } from 'vitest'
import { isCacheableGet, isQueueableWrite, cacheKeyFor, classifySyncResult, newClientRef } from './offline.js'

const API = 'https://abaco.briela.app/backend/api'

describe('isCacheableGet', () => {
  it('guarda las lecturas de datos del usuario', () => {
    expect(isCacheableGet(`${API}/accounts.php?workspace=personal`)).toBe(true)
    expect(isCacheableGet(`${API}/transactions.php?limit=20&workspace=business`)).toBe(true)
  })
  it('no guarda IA, sesión, administración ni respaldos', () => {
    expect(isCacheableGet(`${API}/ai.php?workspace=personal`)).toBe(false)
    expect(isCacheableGet(`${API}/auth.php`)).toBe(false)
    expect(isCacheableGet(`${API}/admin.php?x=1`)).toBe(false)
    expect(isCacheableGet(`${API}/backup.php`)).toBe(false)
    expect(isCacheableGet(`${API}/sync.php?since=x`)).toBe(false)
  })
  it('solo GET y solo nuestro backend', () => {
    expect(isCacheableGet(`${API}/accounts.php`, 'POST')).toBe(false)
    expect(isCacheableGet('https://www.googleapis.com/drive/v3/files')).toBe(false)
  })
})

describe('isQueueableWrite', () => {
  const body = JSON.stringify({ amount: 1000 })
  it('pone en cola crear, editar y borrar movimientos', () => {
    expect(isQueueableWrite(`${API}/transactions.php?workspace=personal`, 'POST', body)).toBe(true)
    expect(isQueueableWrite(`${API}/transactions.php?id=4&workspace=personal`, 'PUT', body)).toBe(true)
    expect(isQueueableWrite(`${API}/transactions.php?id=4&workspace=personal`, 'DELETE')).toBe(true)
    expect(isQueueableWrite(`${API}/transactions.php?id=-171000&workspace=personal`, 'DELETE')).toBe(true)
  })
  it('pone en cola la lista de compras', () => {
    expect(isQueueableWrite(`${API}/shopping.php?workspace=personal`, 'POST', body)).toBe(true)
    expect(isQueueableWrite(`${API}/shopping.php?item=abc`, 'DELETE')).toBe(true)
  })
  it('no pone en cola otros recursos ni casos raros', () => {
    expect(isQueueableWrite(`${API}/transactions.php?id=4`, 'POST', body)).toBe(false)
    expect(isQueueableWrite(`${API}/transactions.php`, 'PUT', body)).toBe(false)
    expect(isQueueableWrite(`${API}/transactions.php`, 'DELETE')).toBe(false)
    expect(isQueueableWrite(`${API}/transactions.php?action=import`, 'POST', body)).toBe(false)
    expect(isQueueableWrite(`${API}/accounts.php`, 'POST', body)).toBe(false)
    expect(isQueueableWrite(`${API}/recurring_transactions.php`, 'POST', body)).toBe(false)
  })
  it('no pone en cola subidas de archivos (FormData)', () => {
    expect(isQueueableWrite(`${API}/transactions.php`, 'POST', {})).toBe(false)
  })
})

describe('cacheKeyFor', () => {
  it('ignora el origen y el orden de los parámetros', () => {
    expect(cacheKeyFor(`${API}/accounts.php?workspace=personal&a=1`))
      .toBe(cacheKeyFor('http://localhost:8080/control-finanzas/backend/api/accounts.php?a=1&workspace=personal'))
  })
  it('separa los espacios de trabajo', () => {
    expect(cacheKeyFor(`${API}/accounts.php?workspace=personal`))
      .not.toBe(cacheKeyFor(`${API}/accounts.php?workspace=business`))
  })
})

describe('classifySyncResult', () => {
  it('decide qué hacer con cada respuesta', () => {
    expect(classifySyncResult(200)).toBe('done')
    expect(classifySyncResult(401)).toBe('stop')
    expect(classifySyncResult(400)).toBe('reject')
    expect(classifySyncResult(500)).toBe('retry')
    expect(classifySyncResult(503)).toBe('retry')
    // Borrar algo que ya no existe es haberlo logrado; editarlo, no.
    expect(classifySyncResult(404, 'DELETE')).toBe('done')
    expect(classifySyncResult(404, 'PUT')).toBe('reject')
  })
})

describe('newClientRef', () => {
  it('genera referencias únicas con el formato que acepta el servidor', () => {
    const a = newClientRef()
    expect(a).toMatch(/^[A-Za-z0-9_-]{8,64}$/)
    expect(newClientRef()).not.toBe(a)
  })
})
