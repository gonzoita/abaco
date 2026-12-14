<?php
// Sincronización de la base de datos local del navegador (IndexedDB).
//
// El teléfono guarda una copia de las cuentas, categorías y movimientos de
// cada espacio para funcionar sin conexión. Para no bajar todo cada vez:
// - Cuentas y categorías son pocas: se mandan completas.
// - Movimientos: solo los creados o modificados desde la última
//   sincronización (columna updated_at), más la lista de ids vigentes para
//   que el teléfono borre los que se eliminaron en el servidor (sin tener
//   que llevar una bitácora de borrados en cada endpoint que borra).
//
// La marca de tiempo es la de la base de datos (no la de PHP) y se resta un
// margen, para no perder un cambio hecho en el mismo segundo de la consulta.

const SYNC_OVERLAP_SECONDS = 5;

function sync_db_now(PDO $db)
{
    $now = $db->query("SELECT CURRENT_TIMESTAMP")->fetchColumn();
    return $now ?: date('Y-m-d H:i:s');
}

/** Normaliza el "desde" que manda el cliente; null = sincronización completa. */
function sync_parse_since($since)
{
    if (!is_string($since) || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $since)) {
        return null;
    }
    $ts = strtotime($since);
    return $ts === false ? null : date('Y-m-d H:i:s', $ts - SYNC_OVERLAP_SECONDS);
}

function sync_cast_tx(array $row)
{
    foreach (['id', 'account_id', 'category_id', 'recurrence_id', 'installments_total', 'installments_current', 'transfer_to_account_id'] as $k) {
        if (array_key_exists($k, $row) && $row[$k] !== null) $row[$k] = (int)$row[$k];
    }
    if (isset($row['amount'])) $row['amount'] = (float)$row['amount'];
    unset($row['user_id']);
    return $row;
}

/**
 * Devuelve lo necesario para poner al día la copia local de un espacio.
 */
function sync_snapshot(PDO $db, $userId, $workspace, $since = null)
{
    $ws = ws_norm($workspace);
    $userId = (int)$userId;
    $serverTime = sync_db_now($db);
    $from = sync_parse_since($since);

    $stmt = $db->prepare("SELECT * FROM accounts WHERE user_id = ? AND " . ws_sql('workspace') . " = ? ORDER BY id DESC");
    $stmt->execute([$userId, $ws]);
    $accounts = array_map(function ($a) {
        unset($a['user_id']);
        $a['id'] = (int)$a['id'];
        $a['balance'] = (float)$a['balance'];
        return $a;
    }, $stmt->fetchAll(PDO::FETCH_ASSOC));

    $stmt = $db->prepare("SELECT * FROM categories WHERE (user_id IS NULL OR user_id = ?) AND " . ws_sql('workspace') . " = ? ORDER BY user_id ASC, name ASC");
    $stmt->execute([$userId, $ws]);
    $categories = array_map(function ($c) {
        $c['id'] = (int)$c['id'];
        return $c;
    }, $stmt->fetchAll(PDO::FETCH_ASSOC));

    $base = "FROM transactions WHERE user_id = ? AND " . ws_sql('workspace') . " = ?";
    $full = $from === null;
    $rows = null;
    if (!$full) {
        try {
            $stmt = $db->prepare("SELECT * $base AND COALESCE(updated_at, created_at) >= ? ORDER BY id");
            $stmt->execute([$userId, $ws, $from]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            // Sin la columna updated_at (migración pendiente): se manda todo.
            $full = true;
        }
    }
    if ($full) {
        $stmt = $db->prepare("SELECT * $base ORDER BY id");
        $stmt->execute([$userId, $ws]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    $stmt = $db->prepare("SELECT id $base ORDER BY id");
    $stmt->execute([$userId, $ws]);
    $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

    return [
        'workspace' => $ws,
        'server_time' => $serverTime,
        'full' => $full,
        'accounts' => $accounts,
        'categories' => $categories,
        'transactions' => array_map('sync_cast_tx', $rows),
        'transaction_ids' => $ids,
    ];
}
