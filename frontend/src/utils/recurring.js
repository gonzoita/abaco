// frontend/src/utils/recurring.js
// Cuánto pesa al mes un gasto o ingreso fijo según su frecuencia.
const PER_MONTH = {
  diario: 365 / 12,
  semanal: 52 / 12,
  quincenal: 26 / 12,
  mensual: 1,
  anual: 1 / 12
}

export function monthlyEquivalent(amount, frequency) {
  const n = Number(amount) || 0
  return Math.round(n * (PER_MONTH[frequency] ?? 1))
}
