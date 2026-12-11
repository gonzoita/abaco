// frontend/src/utils/installments.js
// Avance de una compra diferida a cuotas en tarjeta de crédito ("meses sin
// intereses"): cuánto se paga al mes, cuántas cuotas van y cuánto falta.
// La compra completa ya sumó a la deuda de la tarjeta al registrarse; esto
// solo dice en qué va el plan de pagos.

function parse(dateStr) {
  const [y, m, d] = String(dateStr).slice(0, 10).split('-').map(Number)
  return new Date(y, m - 1, d)
}

/**
 * Cuotas que ya se facturaron: una por cada fecha de corte (billingDay)
 * posterior a la compra y no posterior a hoy. Sin día de corte, una por
 * cada mes cumplido desde la compra.
 */
export function installmentsBilled(purchaseDate, total, today = new Date(), billingDay = null) {
  const start = parse(purchaseDate)
  const now = new Date(today.getFullYear(), today.getMonth(), today.getDate())
  if (!(start instanceof Date) || isNaN(start) || now < start) return 0
  let count = 0
  if (billingDay) {
    const day = Number(billingDay)
    // Primer corte después de la compra
    let y = start.getFullYear()
    let m = start.getMonth()
    const cutOf = (yy, mm) => new Date(yy, mm, Math.min(day, new Date(yy, mm + 1, 0).getDate()))
    let cut = cutOf(y, m)
    if (cut <= start) { m += 1; cut = cutOf(y, m) }
    while (cut <= now && count < total) {
      count++
      m += 1
      cut = cutOf(y, m)
    }
  } else {
    let months = (now.getFullYear() - start.getFullYear()) * 12 + (now.getMonth() - start.getMonth())
    if (now.getDate() < start.getDate()) months--
    count = Math.max(0, months)
  }
  return Math.min(count, total)
}

export function installmentPlan(tx, today = new Date(), billingDay = null) {
  const total = Math.max(1, Number(tx.installments_total) || 1)
  const amount = Math.abs(Number(tx.amount) || 0)
  const monthly = Math.round((amount / total) * 100) / 100
  const billed = installmentsBilled(tx.date, total, today, billingDay)
  const remainingCount = total - billed
  const remainingAmount = billed >= total ? 0 : Math.round((amount - monthly * billed) * 100) / 100
  return {
    total,
    amount,
    monthly,
    billed,
    remainingCount,
    remainingAmount,
    progress: Math.round((billed / total) * 100),
    done: billed >= total
  }
}
