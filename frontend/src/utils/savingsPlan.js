// frontend/src/utils/savingsPlan.js
// Cuánto hay que ahorrar por día / semana / mes para llegar a una meta a
// tiempo, y si el ritmo actual alcanza.

function parse(dateStr) {
  const [y, m, d] = String(dateStr).slice(0, 10).split('-').map(Number)
  return new Date(y, m - 1, d)
}

const DAY = 24 * 60 * 60 * 1000

/**
 * goal: { target_amount, current_amount, target_date, created_at? }
 * Devuelve null si la meta no tiene fecha. Si ya se cumplió, done = true.
 */
export function savingsPlan(goal, today = new Date()) {
  const target = Number(goal.target_amount) || 0
  const current = Number(goal.current_amount) || 0
  const remaining = Math.max(0, target - current)
  if (remaining <= 0) return { done: true, remaining: 0 }
  if (!goal.target_date) return null

  const now = new Date(today.getFullYear(), today.getMonth(), today.getDate())
  const end = parse(goal.target_date)
  // Se cuenta el día de hoy y el de la meta: faltando 0 días aún queda hoy.
  const daysLeft = Math.round((end - now) / DAY) + 1
  if (daysLeft <= 0) return { done: false, overdue: true, remaining, daysLeft: 0 }

  const perDay = remaining / daysLeft
  return {
    done: false,
    overdue: false,
    remaining,
    daysLeft,
    perDay: Math.ceil(perDay),
    perWeek: Math.ceil(perDay * 7),
    perMonth: Math.ceil(perDay * 30.4)
  }
}
