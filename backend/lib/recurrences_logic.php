<?php
// backend/lib/recurrences_logic.php
// Gastos e ingresos fijos (renta, internet, salario...) que se registran
// solos cuando llega su fecha. No hay cron en el hosting: cada vez que el
// usuario abre sus movimientos se registran los vencidos (rec_post_due).
//
// Cada cobro "reclama" su fecha con un UPDATE condicionado al valor
// anterior de next_due_date: si dos peticiones llegan a la vez, solo una
// avanza la fecha y solo esa inserta el movimiento. Así no se duplican.

require_once __DIR__ . '/workspace_data.php';

const REC_FREQUENCIES = ['diario', 'semanal', 'quincenal', 'mensual', 'anual'];

/**
 * Próxima fecha a partir de $date. Para mensual y anual se respeta el día
 * de $anchorDay (el día en que empezó): 31 de enero -> 28/29 de febrero ->
 * 31 de marzo, sin ir corriéndose al 28 para siempre.
 */
function rec_next_date($date, $frequency, $anchorDay = null) {
    $d = new DateTimeImmutable($date);
    switch ($frequency) {
        case 'diario':
            return $d->modify('+1 day')->format('Y-m-d');
        case 'semanal':
            return $d->modify('+7 days')->format('Y-m-d');
        case 'quincenal':
            return $d->modify('+14 days')->format('Y-m-d');
        case 'anual':
        case 'mensual':
        default:
            $months = $frequency === 'anual' ? 12 : 1;
            $anchor = $anchorDay ? (int) $anchorDay : (int) $d->format('j');
            $first = $d->modify('first day of this month')->modify("+{$months} months");
            $lastDay = (int) $first->format('t');
            $day = min($anchor, $lastDay);
            return $first->setDate((int) $first->format('Y'), (int) $first->format('n'), $day)->format('Y-m-d');
    }
}

/**
 * Fechas vencidas (<= $today) desde $nextDue, como máximo $max para que una
 * recurrencia olvidada años atrás no inunde la cuenta de movimientos.
 */
function rec_due_dates($nextDue, $frequency, $today, $anchorDay = null, $max = 12) {
    $dates = [];
    $current = $nextDue;
    while ($current <= $today && count($dates) < $max) {
        $dates[] = $current;
        $current = rec_next_date($current, $frequency, $anchorDay);
    }
    return $dates;
}

function rec_validate(array $in) {
    $type = ($in['type'] ?? 'egreso') === 'ingreso' ? 'ingreso' : 'egreso';
    $amount = round(floatval($in['amount'] ?? 0), 2);
    $frequency = in_array($in['frequency'] ?? '', REC_FREQUENCIES, true) ? $in['frequency'] : null;
    $start = trim((string) ($in['start_date'] ?? ''));
    $accountId = intval($in['account_id'] ?? 0);
    $categoryId = intval($in['category_id'] ?? 0);
    $description = mb_substr(trim((string) ($in['description'] ?? '')), 0, 255);

    if ($amount <= 0) throw new InvalidArgumentException('El monto debe ser mayor a cero.');
    if (!$frequency) throw new InvalidArgumentException('La frecuencia no es válida.');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $start)) throw new InvalidArgumentException('La fecha de inicio no es válida.');
    if ($accountId <= 0) throw new InvalidArgumentException('Elige la cuenta del pago.');
    if ($categoryId <= 0) throw new InvalidArgumentException('Elige la categoría.');
    if ($description === '') throw new InvalidArgumentException('Ponle un nombre (ej. Renta, Internet).');

    return [
        'type' => $type,
        'amount' => $amount,
        'frequency' => $frequency,
        'start_date' => $start,
        'account_id' => $accountId,
        'category_id' => $categoryId,
        'description' => $description,
        'auto_post' => !isset($in['auto_post']) || !empty($in['auto_post']) ? 1 : 0,
    ];
}

/** La cuenta y la categoría tienen que ser del usuario y del espacio activo. */
function rec_check_owner(PDO $db, $userId, $workspace, $accountId, $categoryId) {
    $space = ws_norm($workspace);
    $stmt = $db->prepare("SELECT id FROM accounts WHERE id = ? AND user_id = ? AND " . ws_sql('workspace') . " = ?");
    $stmt->execute([$accountId, $userId, $space]);
    if (!$stmt->fetchColumn()) throw new InvalidArgumentException('La cuenta no es válida en este espacio.');

    $stmt = $db->prepare("SELECT id FROM categories WHERE id = ? AND (user_id IS NULL OR user_id = ?) AND " . ws_sql('workspace') . " = ?");
    $stmt->execute([$categoryId, $userId, $space]);
    if (!$stmt->fetchColumn()) throw new InvalidArgumentException('La categoría no es válida en este espacio.');
}

function rec_list(PDO $db, $userId, $workspace) {
    $stmt = $db->prepare("
        SELECT r.*, a.name AS account_name, c.name AS category_name, c.color AS category_color
        FROM recurrences r
        LEFT JOIN accounts a ON a.id = r.account_id
        LEFT JOIN categories c ON c.id = r.category_id
        WHERE r.user_id = ? AND " . ws_sql('r.workspace') . " = ?
        ORDER BY r.active DESC, r.next_due_date ASC, r.id ASC
    ");
    $stmt->execute([$userId, ws_norm($workspace)]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) {
        $r['id'] = (int) $r['id'];
        $r['amount'] = (float) $r['amount'];
        $r['account_id'] = (int) $r['account_id'];
        $r['category_id'] = (int) $r['category_id'];
        $r['active'] = (int) $r['active'];
        $r['auto_post'] = (int) ($r['auto_post'] ?? 1);
        $r['type'] = $r['type'] ?? 'egreso';
    }
    return $rows;
}

function rec_create(PDO $db, $userId, $workspace, array $in) {
    $v = rec_validate($in);
    rec_check_owner($db, $userId, $workspace, $v['account_id'], $v['category_id']);
    $stmt = $db->prepare("INSERT INTO recurrences
        (user_id, account_id, category_id, type, amount, description, frequency, start_date, next_due_date, active, auto_post, workspace)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?)");
    $stmt->execute([$userId, $v['account_id'], $v['category_id'], $v['type'], $v['amount'], $v['description'],
        $v['frequency'], $v['start_date'], $v['start_date'], $v['auto_post'], ws_norm($workspace)]);
    return (int) $db->lastInsertId();
}

function rec_find(PDO $db, $userId, $workspace, $id) {
    $stmt = $db->prepare("SELECT * FROM recurrences WHERE id = ? AND user_id = ? AND " . ws_sql('workspace') . " = ?");
    $stmt->execute([$id, $userId, ws_norm($workspace)]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) throw new InvalidArgumentException('Gasto fijo no encontrado.');
    return $row;
}

function rec_update(PDO $db, $userId, $workspace, $id, array $in) {
    $old = rec_find($db, $userId, $workspace, $id);

    // Solo pausar / reanudar
    if (array_keys($in) === ['active']) {
        $stmt = $db->prepare("UPDATE recurrences SET active = ? WHERE id = ?");
        $stmt->execute([!empty($in['active']) ? 1 : 0, $id]);
        return;
    }

    $v = rec_validate($in);
    rec_check_owner($db, $userId, $workspace, $v['account_id'], $v['category_id']);
    // Si cambia la fecha de inicio, el próximo cobro arranca desde ahí; si
    // no, se conserva el calendario que ya llevaba.
    $next = $v['start_date'] !== $old['start_date'] ? $v['start_date'] : $old['next_due_date'];
    $stmt = $db->prepare("UPDATE recurrences SET account_id = ?, category_id = ?, type = ?, amount = ?, description = ?,
        frequency = ?, start_date = ?, next_due_date = ?, auto_post = ? WHERE id = ?");
    $stmt->execute([$v['account_id'], $v['category_id'], $v['type'], $v['amount'], $v['description'],
        $v['frequency'], $v['start_date'], $next, $v['auto_post'], $id]);
}

function rec_delete(PDO $db, $userId, $workspace, $id) {
    rec_find($db, $userId, $workspace, $id);
    // Los movimientos ya registrados se quedan (son plata que sí se movió).
    $db->prepare("UPDATE transactions SET recurrence_id = NULL WHERE recurrence_id = ? AND user_id = ?")->execute([$id, $userId]);
    $db->prepare("DELETE FROM recurrences WHERE id = ? AND user_id = ?")->execute([$id, $userId]);
}

/**
 * Registra UN cobro de la recurrencia en la fecha $date y avanza el
 * calendario, solo si nadie más lo hizo antes (next_due_date sigue siendo
 * $expectedNext). Devuelve true si registró.
 */
function rec_post_one(PDO $db, array $rec, $date, $expectedNext) {
    $anchor = (int) substr($rec['start_date'], 8, 2);
    $newNext = rec_next_date($expectedNext, $rec['frequency'], $anchor);

    $ownTx = !$db->inTransaction();
    if ($ownTx) $db->beginTransaction();
    try {
        $claim = $db->prepare("UPDATE recurrences SET next_due_date = ? WHERE id = ? AND next_due_date = ?");
        $claim->execute([$newNext, $rec['id'], $expectedNext]);
        if ($claim->rowCount() === 0) {
            if ($ownTx) $db->rollBack();
            return false;
        }

        $acc = $db->prepare("SELECT id, tax_exempt FROM accounts WHERE id = ? AND user_id = ?");
        $acc->execute([$rec['account_id'], $rec['user_id']]);
        $account = $acc->fetch(PDO::FETCH_ASSOC);
        if (!$account) {
            // La cuenta ya no existe: se pausa en vez de fallar en cada carga.
            $db->prepare("UPDATE recurrences SET active = 0, next_due_date = ? WHERE id = ?")->execute([$expectedNext, $rec['id']]);
            if ($ownTx) $db->commit();
            return false;
        }

        $type = ($rec['type'] ?? 'egreso') === 'ingreso' ? 'ingreso' : 'egreso';
        $amount = (float) $rec['amount'];
        $ws = ws_norm($rec['workspace'] ?? 'personal');
        $desc = $rec['description'] ?: 'Pago fijo';

        $db->prepare("INSERT INTO transactions (user_id, account_id, category_id, type, amount, description, date, recurrence_id, workspace)
                      VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)")
           ->execute([$rec['user_id'], $rec['account_id'], $rec['category_id'], $type, $amount, $desc, $date, $rec['id'], $ws]);
        $sign = $type === 'ingreso' ? '+' : '-';
        $db->prepare("UPDATE accounts SET balance = balance {$sign} ? WHERE id = ?")->execute([$amount, $rec['account_id']]);

        // Mismo 4x1000 que un egreso registrado a mano (transactions.php).
        if ($type === 'egreso' && intval($account['tax_exempt'] ?? 0) === 0) {
            $tax = round($amount * 0.004, 2);
            if ($tax > 0) {
                $bankCat = ws_bank_fees_category_id($db, $rec['user_id'], $ws);
                $db->prepare("INSERT INTO transactions (user_id, account_id, category_id, type, amount, description, date, workspace)
                              VALUES (?, ?, ?, 'egreso', ?, ?, ?, ?)")
                   ->execute([$rec['user_id'], $rec['account_id'], $bankCat, $tax, "GMF 4x1000 - {$desc}", $date, $ws]);
                $db->prepare("UPDATE accounts SET balance = balance - ? WHERE id = ?")->execute([$tax, $rec['account_id']]);
            }
        }

        if ($ownTx) $db->commit();
        return true;
    } catch (Throwable $e) {
        if ($ownTx && $db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

/**
 * Registra todo lo vencido de las recurrencias automáticas del usuario en el
 * espacio activo. Devuelve cuántos movimientos creó.
 */
function rec_post_due(PDO $db, $userId, $workspace, $today) {
    $stmt = $db->prepare("SELECT * FROM recurrences
        WHERE user_id = ? AND active = 1 AND auto_post = 1 AND next_due_date <= ? AND " . ws_sql('workspace') . " = ?");
    $stmt->execute([$userId, $today, ws_norm($workspace)]);
    $posted = 0;
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $rec) {
        $anchor = (int) substr($rec['start_date'], 8, 2);
        $expected = $rec['next_due_date'];
        foreach (rec_due_dates($expected, $rec['frequency'], $today, $anchor) as $date) {
            if (!rec_post_one($db, $rec, $date, $expected)) break;
            $posted++;
            $expected = rec_next_date($expected, $rec['frequency'], $anchor);
        }
    }
    return $posted;
}
