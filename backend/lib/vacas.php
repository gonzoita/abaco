<?php
// backend/lib/vacas.php
// "Vacas" entre amigos: un grupo (un viaje, el apartamento, una salida) donde
// cada gasto dice quién pagó y entre quiénes se divide, y la app dice quién le
// debe a quién con el mínimo de pagos.
//
// A diferencia del resto de la app, una vaca NO pertenece a un espacio
// (Personal / Negocio) ni a un solo usuario: la comparten varias cuentas. El
// acceso se decide por pertenencia (vaca_members.user_id), y todas las
// funciones que leen o escriben una vaca pasan por vaca_require_member().
//
// Los miembros pueden ser usuarios de Ábaco (entraron con el código) o
// invitados sin cuenta (solo un nombre). Un invitado puede "reclamarse"
// después, al unirse con el código, y conserva sus gastos.
//
// Todo el cálculo se hace en centavos (enteros) para que las divisiones
// cuadren exacto: 100 entre 3 son 33,34 + 33,33 + 33,33.

/** Pesos -> centavos enteros. */
function vaca_cents($amount) {
    return (int) round(floatval($amount) * 100);
}

function vaca_money($cents) {
    return round($cents / 100, 2);
}

/**
 * Divide $cents en partes iguales entre $memberIds. Los centavos que sobran
 * se reparten uno a uno desde el primero, así la suma siempre da el total.
 * Devuelve [memberId => centavos].
 */
function vaca_split_equal($cents, array $memberIds) {
    $ids = array_values(array_unique(array_map('intval', $memberIds)));
    $n = count($ids);
    if ($n === 0) {
        throw new InvalidArgumentException('Elige al menos una persona para dividir el gasto.');
    }
    $base = intdiv($cents, $n);
    $rest = $cents - $base * $n;
    $shares = [];
    foreach ($ids as $i => $id) {
        $shares[$id] = $base + ($i < $rest ? 1 : 0);
    }
    return $shares;
}

/**
 * Saldo neto de cada miembro en centavos: positivo = le deben, negativo =
 * debe. $expenses: [['paid_by' => id, 'shares' => [id => cents]]].
 * $settlements: [['from' => id, 'to' => id, 'cents' => n]] (from le pagó a to).
 */
function vaca_balances(array $memberIds, array $expenses, array $settlements) {
    $bal = array_fill_keys(array_map('intval', $memberIds), 0);
    foreach ($expenses as $e) {
        $total = array_sum($e['shares']);
        $bal[(int) $e['paid_by']] = ($bal[(int) $e['paid_by']] ?? 0) + $total;
        foreach ($e['shares'] as $id => $cents) {
            $bal[(int) $id] = ($bal[(int) $id] ?? 0) - $cents;
        }
    }
    foreach ($settlements as $s) {
        $bal[(int) $s['from']] = ($bal[(int) $s['from']] ?? 0) + $s['cents'];
        $bal[(int) $s['to']] = ($bal[(int) $s['to']] ?? 0) - $s['cents'];
    }
    return $bal;
}

/**
 * Quién le paga a quién para quedar a paz y salvo, con pocos pagos: el que
 * más debe le paga al que más le deben, y se repite. Devuelve
 * [['from' => id, 'to' => id, 'cents' => n]].
 */
function vaca_settle_plan(array $balances) {
    $debtors = [];
    $creditors = [];
    foreach ($balances as $id => $c) {
        if ($c < 0) $debtors[$id] = -$c;
        elseif ($c > 0) $creditors[$id] = $c;
    }
    $plan = [];
    while ($debtors && $creditors) {
        arsort($debtors);
        arsort($creditors);
        $d = array_key_first($debtors);
        $c = array_key_first($creditors);
        $pay = min($debtors[$d], $creditors[$c]);
        $plan[] = ['from' => (int) $d, 'to' => (int) $c, 'cents' => $pay];
        $debtors[$d] -= $pay;
        $creditors[$c] -= $pay;
        if ($debtors[$d] === 0) unset($debtors[$d]);
        if ($creditors[$c] === 0) unset($creditors[$c]);
    }
    return $plan;
}

/** Código de invitación legible (sin 0/O ni 1/I para no confundir). */
function vaca_new_code() {
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $code = '';
    for ($i = 0; $i < 8; $i++) {
        $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
    }
    return $code;
}

function vaca_clean_name($name, $max = 60) {
    $name = trim(preg_replace('/\s+/u', ' ', (string) $name));
    return mb_substr($name, 0, $max);
}

// ---------------------------------------------------------------------------
// Base de datos
// ---------------------------------------------------------------------------

/** El miembro que representa a $userId en la vaca, o excepción si no pertenece. */
function vaca_require_member(PDO $db, $vacaId, $userId) {
    $stmt = $db->prepare("SELECT id, display_name FROM vaca_members WHERE vaca_id = ? AND user_id = ?");
    $stmt->execute([$vacaId, $userId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        throw new InvalidArgumentException('Esta vaca no existe o no eres parte de ella.');
    }
    return ['id' => (int) $row['id'], 'name' => $row['display_name']];
}

function vaca_member_ids(PDO $db, $vacaId) {
    $stmt = $db->prepare("SELECT id FROM vaca_members WHERE vaca_id = ?");
    $stmt->execute([$vacaId]);
    return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

/** Crea la vaca con su creador como primer miembro y los invitados por nombre. */
function vaca_create(PDO $db, $userId, $userName, $name, array $guestNames = []) {
    $name = vaca_clean_name($name, 80);
    if ($name === '') throw new InvalidArgumentException('Ponle un nombre a la vaca (ej. Viaje a Cartagena).');

    $db->beginTransaction();
    try {
        $code = null;
        for ($i = 0; $i < 5 && !$code; $i++) {
            $try = vaca_new_code();
            $stmt = $db->prepare("SELECT 1 FROM vacas WHERE code = ?");
            $stmt->execute([$try]);
            if (!$stmt->fetchColumn()) $code = $try;
        }
        if (!$code) throw new RuntimeException('No se pudo generar el código de invitación.');

        $db->prepare("INSERT INTO vacas (name, code, created_by) VALUES (?, ?, ?)")->execute([$name, $code, $userId]);
        $vacaId = (int) $db->lastInsertId();
        $db->prepare("INSERT INTO vaca_members (vaca_id, user_id, display_name) VALUES (?, ?, ?)")
           ->execute([$vacaId, $userId, vaca_clean_name($userName) ?: 'Yo']);
        foreach ($guestNames as $g) {
            $g = vaca_clean_name($g);
            if ($g !== '') vaca_add_guest($db, $vacaId, $g);
        }
        $db->commit();
        return ['id' => $vacaId, 'code' => $code];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

function vaca_add_guest(PDO $db, $vacaId, $name) {
    $name = vaca_clean_name($name);
    if ($name === '') throw new InvalidArgumentException('Escribe el nombre de tu amigo.');
    $stmt = $db->prepare("SELECT COUNT(*) FROM vaca_members WHERE vaca_id = ? AND LOWER(display_name) = LOWER(?)");
    $stmt->execute([$vacaId, $name]);
    if ($stmt->fetchColumn() > 0) throw new InvalidArgumentException("Ya hay alguien llamado {$name} en esta vaca.");
    $db->prepare("INSERT INTO vaca_members (vaca_id, user_id, display_name) VALUES (?, NULL, ?)")->execute([$vacaId, $name]);
    return (int) $db->lastInsertId();
}

/** Lo que ve alguien que abre el enlace de invitación, antes de unirse. */
function vaca_preview(PDO $db, $code, $userId) {
    $stmt = $db->prepare("SELECT id, name FROM vacas WHERE code = ?");
    $stmt->execute([strtoupper(trim((string) $code))]);
    $vaca = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$vaca) throw new InvalidArgumentException('El código no corresponde a ninguna vaca. Revísalo con quien te lo envió.');
    $stmt = $db->prepare("SELECT id, display_name, user_id FROM vaca_members WHERE vaca_id = ? ORDER BY id");
    $stmt->execute([$vaca['id']]);
    $members = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $already = false;
    foreach ($members as $m) {
        if ((int) $m['user_id'] === (int) $userId) $already = true;
    }
    return [
        'id' => (int) $vaca['id'],
        'name' => $vaca['name'],
        'already_member' => $already,
        'members' => array_map(fn($m) => ['id' => (int) $m['id'], 'name' => $m['display_name'], 'is_guest' => $m['user_id'] === null], $members),
    ];
}

/**
 * Se une con el código. Si $claimMemberId apunta a un invitado sin cuenta,
 * el usuario pasa a ser ese invitado (y hereda sus gastos).
 */
function vaca_join(PDO $db, $code, $userId, $userName, $claimMemberId = null) {
    $p = vaca_preview($db, $code, $userId);
    if ($p['already_member']) return $p['id'];

    if ($claimMemberId) {
        $stmt = $db->prepare("UPDATE vaca_members SET user_id = ? WHERE id = ? AND vaca_id = ? AND user_id IS NULL");
        $stmt->execute([$userId, $claimMemberId, $p['id']]);
        if ($stmt->rowCount() === 0) throw new InvalidArgumentException('Esa persona ya se unió con su cuenta. Elige otra o únete con tu nombre.');
        return $p['id'];
    }

    $name = vaca_clean_name($userName) ?: 'Amigo';
    $base = $name;
    $n = 2;
    // Si ya hay otro "Juan", queda "Juan 2" para no confundirlos.
    while (true) {
        $stmt = $db->prepare("SELECT COUNT(*) FROM vaca_members WHERE vaca_id = ? AND LOWER(display_name) = LOWER(?)");
        $stmt->execute([$p['id'], $name]);
        if ((int) $stmt->fetchColumn() === 0) break;
        $name = $base . ' ' . $n++;
    }
    $db->prepare("INSERT INTO vaca_members (vaca_id, user_id, display_name) VALUES (?, ?, ?)")->execute([$p['id'], $userId, $name]);
    return $p['id'];
}

function vaca_add_expense(PDO $db, $vacaId, $userId, array $in) {
    vaca_require_member($db, $vacaId, $userId);
    $members = vaca_member_ids($db, $vacaId);
    $cents = vaca_cents($in['amount'] ?? 0);
    $desc = vaca_clean_name($in['description'] ?? '', 120);
    $paidBy = (int) ($in['paid_by'] ?? 0);
    $among = array_map('intval', (array) ($in['split_among'] ?? []));
    $date = trim((string) ($in['date'] ?? date('Y-m-d')));

    if ($cents <= 0) throw new InvalidArgumentException('El monto debe ser mayor a cero.');
    if ($desc === '') throw new InvalidArgumentException('¿En qué se gastó? (ej. Gasolina, Hotel)');
    if (!in_array($paidBy, $members, true)) throw new InvalidArgumentException('Elige quién pagó.');
    if (array_diff($among, $members)) throw new InvalidArgumentException('Hay personas que no son de esta vaca.');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) $date = date('Y-m-d');

    $shares = vaca_split_equal($cents, $among);

    $db->beginTransaction();
    try {
        $db->prepare("INSERT INTO vaca_expenses (vaca_id, paid_by_member_id, amount, description, date, created_by) VALUES (?, ?, ?, ?, ?, ?)")
           ->execute([$vacaId, $paidBy, vaca_money($cents), $desc, $date, $userId]);
        $expenseId = (int) $db->lastInsertId();
        $ins = $db->prepare("INSERT INTO vaca_expense_shares (expense_id, member_id, amount) VALUES (?, ?, ?)");
        foreach ($shares as $memberId => $c) {
            $ins->execute([$expenseId, $memberId, vaca_money($c)]);
        }
        vaca_touch($db, $vacaId);
        $db->commit();
        return $expenseId;
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

function vaca_delete_expense(PDO $db, $vacaId, $userId, $expenseId) {
    vaca_require_member($db, $vacaId, $userId);
    $stmt = $db->prepare("SELECT id FROM vaca_expenses WHERE id = ? AND vaca_id = ?");
    $stmt->execute([$expenseId, $vacaId]);
    if (!$stmt->fetchColumn()) throw new InvalidArgumentException('Ese gasto no existe.');
    $db->prepare("DELETE FROM vaca_expense_shares WHERE expense_id = ?")->execute([$expenseId]);
    $db->prepare("DELETE FROM vaca_expenses WHERE id = ?")->execute([$expenseId]);
    vaca_touch($db, $vacaId);
}

/** Registra que $from le pagó a $to (para saldar). */
function vaca_add_settlement(PDO $db, $vacaId, $userId, $from, $to, $amount) {
    vaca_require_member($db, $vacaId, $userId);
    $members = vaca_member_ids($db, $vacaId);
    $cents = vaca_cents($amount);
    if ($cents <= 0) throw new InvalidArgumentException('El monto del pago debe ser mayor a cero.');
    if (!in_array((int) $from, $members, true) || !in_array((int) $to, $members, true) || (int) $from === (int) $to) {
        throw new InvalidArgumentException('Elige quién pagó y a quién.');
    }
    $db->prepare("INSERT INTO vaca_settlements (vaca_id, from_member_id, to_member_id, amount, date, created_by) VALUES (?, ?, ?, ?, ?, ?)")
       ->execute([$vacaId, $from, $to, vaca_money($cents), date('Y-m-d'), $userId]);
    vaca_touch($db, $vacaId);
    return (int) $db->lastInsertId();
}

function vaca_delete_settlement(PDO $db, $vacaId, $userId, $settlementId) {
    vaca_require_member($db, $vacaId, $userId);
    $db->prepare("DELETE FROM vaca_settlements WHERE id = ? AND vaca_id = ?")->execute([$settlementId, $vacaId]);
    vaca_touch($db, $vacaId);
}

/** Marca la vaca como cambiada, para que los demás teléfonos se enteren. */
function vaca_touch(PDO $db, $vacaId) {
    $db->prepare("UPDATE vacas SET updated_at = CURRENT_TIMESTAMP WHERE id = ?")->execute([$vacaId]);
}

/** Todo lo de una vaca: miembros, gastos, pagos, saldos y plan para saldar. */
function vaca_detail(PDO $db, $vacaId, $userId) {
    $me = vaca_require_member($db, $vacaId, $userId);

    $stmt = $db->prepare("SELECT id, name, code, created_by, updated_at FROM vacas WHERE id = ?");
    $stmt->execute([$vacaId]);
    $vaca = $stmt->fetch(PDO::FETCH_ASSOC);

    $stmt = $db->prepare("SELECT id, display_name, user_id FROM vaca_members WHERE vaca_id = ? ORDER BY id");
    $stmt->execute([$vacaId]);
    $members = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $m) {
        $members[(int) $m['id']] = ['id' => (int) $m['id'], 'name' => $m['display_name'], 'is_guest' => $m['user_id'] === null, 'is_me' => (int) $m['id'] === $me['id']];
    }

    $stmt = $db->prepare("SELECT id, paid_by_member_id, amount, description, date FROM vaca_expenses WHERE vaca_id = ? ORDER BY date DESC, id DESC");
    $stmt->execute([$vacaId]);
    $expenseRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $shares = [];
    if ($expenseRows) {
        $ids = implode(',', array_map(fn($e) => (int) $e['id'], $expenseRows));
        foreach ($db->query("SELECT expense_id, member_id, amount FROM vaca_expense_shares WHERE expense_id IN ({$ids})")->fetchAll(PDO::FETCH_ASSOC) as $s) {
            $shares[(int) $s['expense_id']][(int) $s['member_id']] = vaca_cents($s['amount']);
        }
    }

    $expenses = [];
    $forBalance = [];
    $total = 0;
    foreach ($expenseRows as $e) {
        $eid = (int) $e['id'];
        $sh = $shares[$eid] ?? [];
        $forBalance[] = ['paid_by' => (int) $e['paid_by_member_id'], 'shares' => $sh];
        $total += vaca_cents($e['amount']);
        $expenses[] = [
            'id' => $eid,
            'description' => $e['description'],
            'amount' => (float) $e['amount'],
            'date' => $e['date'],
            'paid_by' => (int) $e['paid_by_member_id'],
            'split_among' => array_keys($sh),
            'my_share' => vaca_money($sh[$me['id']] ?? 0),
        ];
    }

    $stmt = $db->prepare("SELECT id, from_member_id, to_member_id, amount, date FROM vaca_settlements WHERE vaca_id = ? ORDER BY date DESC, id DESC");
    $stmt->execute([$vacaId]);
    $settlements = [];
    $setForBalance = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $s) {
        $settlements[] = ['id' => (int) $s['id'], 'from' => (int) $s['from_member_id'], 'to' => (int) $s['to_member_id'], 'amount' => (float) $s['amount'], 'date' => $s['date']];
        $setForBalance[] = ['from' => (int) $s['from_member_id'], 'to' => (int) $s['to_member_id'], 'cents' => vaca_cents($s['amount'])];
    }

    $balances = vaca_balances(array_keys($members), $forBalance, $setForBalance);
    foreach ($members as $id => &$m) {
        $m['balance'] = vaca_money($balances[$id] ?? 0);
    }
    unset($m);

    return [
        'id' => (int) $vaca['id'],
        'name' => $vaca['name'],
        'code' => $vaca['code'],
        'is_owner' => (int) $vaca['created_by'] === (int) $userId,
        'updated_at' => $vaca['updated_at'],
        'me' => $me['id'],
        'total' => vaca_money($total),
        'members' => array_values($members),
        'expenses' => $expenses,
        'settlements' => $settlements,
        'plan' => array_map(fn($p) => ['from' => $p['from'], 'to' => $p['to'], 'amount' => vaca_money($p['cents'])], vaca_settle_plan($balances)),
    ];
}

/** Las vacas del usuario con su saldo en cada una. */
function vaca_list(PDO $db, $userId) {
    $stmt = $db->prepare("SELECT v.id FROM vacas v JOIN vaca_members m ON m.vaca_id = v.id WHERE m.user_id = ? ORDER BY v.updated_at DESC, v.id DESC");
    $stmt->execute([$userId]);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $d = vaca_detail($db, (int) $id, $userId);
        $mine = 0.0;
        foreach ($d['members'] as $m) {
            if ($m['is_me']) $mine = $m['balance'];
        }
        $out[] = [
            'id' => $d['id'],
            'name' => $d['name'],
            'members' => count($d['members']),
            'total' => $d['total'],
            'my_balance' => $mine,
            'updated_at' => $d['updated_at'],
        ];
    }
    return $out;
}

/** Solo quien la creó puede borrarla (con todos sus gastos y pagos). */
function vaca_delete(PDO $db, $vacaId, $userId) {
    vaca_require_member($db, $vacaId, $userId);
    $stmt = $db->prepare("SELECT created_by FROM vacas WHERE id = ?");
    $stmt->execute([$vacaId]);
    if ((int) $stmt->fetchColumn() !== (int) $userId) {
        throw new InvalidArgumentException('Solo quien creó la vaca puede borrarla.');
    }
    $db->beginTransaction();
    try {
        $db->prepare("DELETE FROM vaca_expense_shares WHERE expense_id IN (SELECT id FROM vaca_expenses WHERE vaca_id = ?)")->execute([$vacaId]);
        foreach (['vaca_expenses', 'vaca_settlements', 'vaca_members'] as $t) {
            $db->prepare("DELETE FROM {$t} WHERE vaca_id = ?")->execute([$vacaId]);
        }
        $db->prepare("DELETE FROM vacas WHERE id = ?")->execute([$vacaId]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}
