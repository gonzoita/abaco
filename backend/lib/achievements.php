<?php
// backend/lib/achievements.php
// Logros para mantener el hábito: racha de días registrando, insignias y
// retos del mes. Las cifras salen de finance_analytics.php (la fuente única);
// aquí solo se decide qué cuenta como logro.
//
// Las insignias ganadas se guardan en user_badges: una vez ganada no se
// pierde aunque después se borre la meta o el movimiento que la dio.

require_once __DIR__ . '/finance_analytics.php';

/**
 * Racha de días seguidos con algún movimiento registrado. La racha actual
 * sigue viva si el último registro fue hoy o ayer (hoy todavía hay tiempo).
 * $dates: fechas 'Y-m-d' (pueden venir repetidas y en cualquier orden).
 */
function ach_daily_streak(array $dates, $today) {
    $days = array_values(array_unique(array_filter($dates)));
    sort($days);
    if (!$days) {
        return ['current' => 0, 'best' => 0, 'logged_today' => false, 'last_date' => null];
    }

    $best = 1;
    $run = 1;
    for ($i = 1; $i < count($days); $i++) {
        $gap = (strtotime($days[$i]) - strtotime($days[$i - 1])) / 86400;
        $run = ((int) round($gap) === 1) ? $run + 1 : 1;
        $best = max($best, $run);
    }

    // Racha actual: contar hacia atrás desde el último día registrado, solo
    // si ese día es hoy o ayer.
    $last = end($days);
    $yesterday = date('Y-m-d', strtotime($today . ' -1 day'));
    $current = 0;
    if ($last === $today || $last === $yesterday) {
        $current = 1;
        for ($i = count($days) - 1; $i > 0; $i--) {
            $gap = (strtotime($days[$i]) - strtotime($days[$i - 1])) / 86400;
            if ((int) round($gap) !== 1) break;
            $current++;
        }
    }
    return ['current' => $current, 'best' => $best, 'logged_today' => $last === $today, 'last_date' => $last];
}

/** Meses seguidos ahorrando (el mejor tramo) sobre los meses cerrados, en orden cronológico. */
function ach_best_saving_run(array $months) {
    $best = 0;
    $run = 0;
    foreach ($months as $m) {
        $run = ($m['income'] > 0 && $m['income'] > $m['expense']) ? $run + 1 : 0;
        $best = max($best, $run);
    }
    return $best;
}

/**
 * Catálogo de insignias evaluado contra las estadísticas del usuario.
 * Cada una trae progress (0..1) para mostrar cuánto le falta.
 */
function ach_badges(array $s) {
    $ratio = fn($value, $goal) => $goal > 0 ? min(1, max(0, $value / $goal)) : 0;
    $defs = [
        ['id' => 'primer_paso', 'name' => 'Primer paso', 'icon' => 'fa-shoe-prints',
         'description' => 'Registraste tu primer movimiento.', 'progress' => $ratio($s['tx_count'], 1)],
        ['id' => 'constante', 'name' => 'Constante', 'icon' => 'fa-fire',
         'description' => '7 días seguidos registrando tus movimientos.', 'progress' => $ratio($s['best_streak'], 7)],
        ['id' => 'imparable', 'name' => 'Imparable', 'icon' => 'fa-fire-flame-curved',
         'description' => '30 días seguidos registrando tus movimientos.', 'progress' => $ratio($s['best_streak'], 30)],
        ['id' => 'centenario', 'name' => 'Centenario', 'icon' => 'fa-list-check',
         'description' => '100 movimientos registrados.', 'progress' => $ratio($s['tx_count'], 100)],
        ['id' => 'ahorrador', 'name' => 'Ahorrador', 'icon' => 'fa-piggy-bank',
         'description' => 'Cerraste un mes ahorrando al menos el 20% de tus ingresos.', 'progress' => $ratio($s['best_savings_rate'], 0.2)],
        ['id' => 'tres_seguidos', 'name' => 'Tres de tres', 'icon' => 'fa-chart-line',
         'description' => '3 meses seguidos gastando menos de lo que ganas.', 'progress' => $ratio($s['best_saving_run'], 3)],
        ['id' => 'disciplinado', 'name' => 'Disciplinado', 'icon' => 'fa-scale-balanced',
         'description' => 'Cerraste un mes dentro de tu presupuesto.', 'progress' => $ratio($s['months_in_budget'], 1)],
        ['id' => 'meta_cumplida', 'name' => 'Meta cumplida', 'icon' => 'fa-trophy',
         'description' => 'Llegaste al 100% de una meta de ahorro.', 'progress' => $s['best_goal_progress']],
        ['id' => 'piloto_automatico', 'name' => 'Piloto automático', 'icon' => 'fa-calendar-check',
         'description' => 'Configuraste tus gastos o ingresos fijos.', 'progress' => $ratio($s['recurrences'], 1)],
        ['id' => 'vaquero', 'name' => 'Vaquero', 'icon' => 'fa-people-group',
         'description' => 'Hiciste una vaca con tus amigos.', 'progress' => $ratio($s['vacas'] ?? 0, 1)],
    ];
    foreach ($defs as &$d) {
        $d['progress'] = round($d['progress'], 3);
        $d['earned'] = $d['progress'] >= 1;
    }
    return $defs;
}

/**
 * Retos del mes en curso. status: 'logrado' | 'en_curso' | 'fallido'.
 * on_track dice si, al ritmo actual, se va a lograr.
 */
function ach_challenges(array $s) {
    $out = [];
    $daysLeft = $s['days_in_month'] - $s['day'];

    // 1. Registrar 20 días del mes
    $goalDays = min(20, $s['days_in_month']);
    $logged = $s['days_logged_month'];
    $out[] = [
        'id' => 'registra_20',
        'title' => "Registra tus movimientos {$goalDays} días este mes",
        'icon' => 'fa-pen-to-square',
        'progress' => round(min(1, $logged / $goalDays), 3),
        'detail' => "Llevas {$logged} de {$goalDays} días.",
        'status' => $logged >= $goalDays ? 'logrado' : ($logged + $daysLeft + ($s['logged_today'] ? 0 : 1) < $goalDays ? 'fallido' : 'en_curso'),
        'on_track' => $logged >= round($goalDays * $s['day'] / $s['days_in_month']) - 1,
    ];

    // 2. Gastar menos que el mes pasado
    if ($s['prev_expense'] > 0) {
        $spent = $s['expense'];
        $out[] = [
            'id' => 'menos_que_antes',
            'title' => 'Gasta menos que el mes pasado',
            'icon' => 'fa-arrow-trend-down',
            'progress' => round(min(1, $spent / $s['prev_expense']), 3),
            'detail' => 'Vas en ' . fa_money($spent) . ' de ' . fa_money($s['prev_expense']) . ' que gastaste el mes pasado.',
            'status' => $spent > $s['prev_expense'] ? 'fallido' : ($daysLeft === 0 ? 'logrado' : 'en_curso'),
            'on_track' => $s['projected_expense'] <= $s['prev_expense'],
            'lower_is_better' => true,
        ];
    }

    // 3. Ahorrar al menos el 10% de lo que entra
    if ($s['income'] > 0) {
        $rate = ($s['income'] - $s['projected_expense']) / $s['income'];
        $out[] = [
            'id' => 'ahorra_10',
            'title' => 'Ahorra al menos el 10% de tus ingresos',
            'icon' => 'fa-sack-dollar',
            'progress' => round(max(0, min(1, $rate / 0.1)), 3),
            'detail' => 'Al ritmo de este mes ahorrarías el ' . max(0, round($rate * 100)) . '%.',
            'status' => ($daysLeft === 0 && $rate >= 0.1) ? 'logrado' : 'en_curso',
            'on_track' => $rate >= 0.1,
        ];
    }

    // 4. Abonar a una meta
    $out[] = [
        'id' => 'abona_meta',
        'title' => $s['active_goals'] > 0 ? 'Abona a una de tus metas de ahorro' : 'Crea una meta de ahorro y abónale',
        'icon' => 'fa-bullseye',
        'progress' => $s['goal_contributions'] > 0 ? 1 : 0,
        'detail' => $s['goal_contributions'] > 0 ? 'Abonaste ' . fa_money($s['goal_contributions']) . ' este mes.' : 'Aún no has abonado este mes.',
        'status' => $s['goal_contributions'] > 0 ? 'logrado' : 'en_curso',
        'on_track' => $s['goal_contributions'] > 0,
        'binary' => true, // se cumple o no: no hay "ir atrasado"
    ];

    // 5. Ningún presupuesto en rojo
    if ($s['budget_categories'] > 0) {
        $over = $s['budget_categories_over'];
        $out[] = [
            'id' => 'sin_rojos',
            'title' => 'Que ninguna categoría pase su presupuesto',
            'icon' => 'fa-shield-halved',
            'progress' => round(1 - $over / $s['budget_categories'], 3),
            'detail' => $over === 0 ? 'Todas tus categorías van dentro del límite.' : "{$over} categoría(s) ya pasaron su límite.",
            'status' => $over > 0 ? 'fallido' : ($daysLeft === 0 ? 'logrado' : 'en_curso'),
            'on_track' => $over === 0,
        ];
    }
    return $out;
}

/** Junta las cifras que necesitan las insignias y los retos. */
function ach_collect_stats(PDO $db, $userId, $workspace, $today) {
    $ws = fa_ws_clause('workspace', $workspace);
    // Solo cuenta lo que el usuario registró él mismo: ni los fijos que se
    // registran solos ni el 4x1000 automático hacen hábito.
    $own = "recurrence_id IS NULL AND COALESCE(description, '') NOT LIKE 'GMF 4x1000%'";

    $hasRecCol = true;
    try {
        $db->query("SELECT recurrence_id FROM transactions LIMIT 1");
    } catch (Exception $e) {
        $hasRecCol = false;
        $own = "COALESCE(description, '') NOT LIKE 'GMF 4x1000%'";
    }

    $stmt = $db->prepare("SELECT COUNT(*) FROM transactions WHERE user_id = ? AND {$ws} AND {$own}");
    $stmt->execute([$userId]);
    $txCount = (int) $stmt->fetchColumn();

    $since = date('Y-m-d', strtotime($today . ' -400 days'));
    $stmt = $db->prepare("SELECT DISTINCT date FROM transactions WHERE user_id = ? AND {$ws} AND {$own} AND date >= ? AND date <= ?");
    $stmt->execute([$userId, $since, $today]);
    $dates = array_map(fn($d) => substr($d, 0, 10), $stmt->fetchAll(PDO::FETCH_COLUMN));
    $streak = ach_daily_streak($dates, $today);

    $monthStart = substr($today, 0, 8) . '01';
    $daysLoggedMonth = count(array_filter(array_unique($dates), fn($d) => $d >= $monthStart && $d <= $today));

    $points = fa_points_summary($db, $userId, $workspace, $today);
    $closed = array_reverse($points['months']); // cronológico
    $bestRate = 0.0;
    $monthsInBudget = 0;
    foreach ($closed as $m) {
        $rate = fa_savings_rate($m['income'], $m['expense']);
        if ($rate !== null) $bestRate = max($bestRate, $rate);
        foreach ($m['breakdown'] as $b) {
            if ($b['label'] === 'Cerraste dentro del presupuesto') $monthsInBudget++;
        }
    }

    $year = (int) substr($today, 0, 4);
    $month = (int) substr($today, 5, 2);
    $day = (int) substr($today, 8, 2);
    $daysInMonth = (int) date('t', strtotime($today));
    $cur = fa_month_activity($db, $userId, $workspace, $year, $month);
    [$py, $pm] = fa_shift_month($year, $month, -1);
    $prev = fa_month_activity($db, $userId, $workspace, $py, $pm);
    $budget = fa_budget_execution(fa_budget_rows($db, $userId, $workspace, $year, $month), $cur);

    $goalWs = fa_ws_clause('workspace', $workspace);
    $stmt = $db->prepare("SELECT target_amount, current_amount FROM savings_goals WHERE user_id = ? AND {$goalWs}");
    $stmt->execute([$userId]);
    $bestGoal = 0.0;
    $activeGoals = 0;
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $g) {
        $target = floatval($g['target_amount']);
        if ($target <= 0) continue;
        $p = floatval($g['current_amount']) / $target;
        $bestGoal = max($bestGoal, min(1, $p));
        if ($p < 1) $activeGoals++;
    }

    $recurrences = 0;
    try {
        $stmt = $db->prepare("SELECT COUNT(*) FROM recurrences WHERE user_id = ? AND " . fa_ws_clause('workspace', $workspace));
        $stmt->execute([$userId]);
        $recurrences = (int) $stmt->fetchColumn();
    } catch (Exception $e) { /* tabla aún sin migrar */ }

    $vacas = 0;
    try {
        $stmt = $db->prepare("SELECT COUNT(*) FROM vaca_members WHERE user_id = ?");
        $stmt->execute([$userId]);
        $vacas = (int) $stmt->fetchColumn();
    } catch (Exception $e) { /* vacas aún sin migrar */ }

    return [
        'tx_count' => $txCount,
        'current_streak' => $streak['current'],
        'best_streak' => $streak['best'],
        'logged_today' => $streak['logged_today'],
        'days_logged_month' => $daysLoggedMonth,
        'best_savings_rate' => $bestRate,
        'best_saving_run' => ach_best_saving_run($closed),
        'months_in_budget' => $monthsInBudget,
        'best_goal_progress' => $bestGoal,
        'active_goals' => $activeGoals,
        'recurrences' => $recurrences,
        'vacas' => $vacas,
        'day' => $day,
        'days_in_month' => $daysInMonth,
        'income' => $cur['income'],
        'expense' => $cur['expense'],
        'projected_expense' => fa_project_month_expense($cur['expense'], $day, $daysInMonth, $prev['expense']),
        'prev_expense' => $prev['expense'],
        'goal_contributions' => $cur['goal_contributions'],
        'budget_categories' => count($budget['categories'] ?? []),
        'budget_categories_over' => (int) ($budget['categories_over'] ?? 0),
    ];
}

/**
 * Guarda las insignias recién ganadas y devuelve el catálogo con la fecha en
 * que se ganó cada una. Las guardadas siguen ganadas aunque hoy no se cumplan.
 */
function ach_sync_badges(PDO $db, $userId, $workspace, array $badges, $today) {
    $space = $workspace === 'business' ? 'business' : 'personal';
    $stmt = $db->prepare("SELECT badge_id, earned_at FROM user_badges WHERE user_id = ? AND workspace = ?");
    $stmt->execute([$userId, $space]);
    $saved = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $saved[$r['badge_id']] = substr($r['earned_at'], 0, 10);
    }

    $insert = $db->prepare("INSERT INTO user_badges (user_id, workspace, badge_id, earned_at) VALUES (?, ?, ?, ?)");
    $new = [];
    foreach ($badges as &$b) {
        if (isset($saved[$b['id']])) {
            $b['earned'] = true;
            $b['progress'] = 1;
            $b['earned_at'] = $saved[$b['id']];
        } elseif ($b['earned']) {
            $insert->execute([$userId, $space, $b['id'], $today]);
            $b['earned_at'] = $today;
            $new[] = $b['id'];
        } else {
            $b['earned_at'] = null;
        }
    }
    unset($b);
    return ['badges' => $badges, 'new' => $new];
}

function ach_summary(PDO $db, $userId, $workspace, $today) {
    $s = ach_collect_stats($db, $userId, $workspace, $today);
    $synced = ach_sync_badges($db, $userId, $workspace, ach_badges($s), $today);
    $challenges = ach_challenges($s);
    return [
        'streak' => [
            'current' => $s['current_streak'],
            'best' => $s['best_streak'],
            'logged_today' => $s['logged_today'],
        ],
        'badges' => $synced['badges'],
        'new_badges' => $synced['new'],
        'earned_count' => count(array_filter($synced['badges'], fn($b) => $b['earned'])),
        'challenges' => $challenges,
        'challenges_done' => count(array_filter($challenges, fn($c) => $c['status'] === 'logrado')),
    ];
}
