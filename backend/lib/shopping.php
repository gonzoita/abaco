<?php
// Lista de compras y comparador de precios.
//
// - Listas e ítems se identifican con un uuid que genera el teléfono: así se
//   pueden crear y marcar sin conexión, y reenviar un cambio desde la cola no
//   duplica nada (todo es "crear o actualizar" por uuid).
// - Al pagar, el gasto se registra con el flujo normal de movimientos
//   (transactions.php) y aquí solo se guarda el precio de cada producto en
//   price_history y se quitan de la lista los comprados.
// - El historial de precios es por producto (nombre normalizado) y tienda,
//   para mostrar el último precio, el más barato y si subió o bajó.
// Todo filtrado por usuario y espacio de trabajo.

function shop_uuid_valid($uuid)
{
    return is_string($uuid) && preg_match('/^[A-Za-z0-9-]{8,64}$/', $uuid) === 1;
}

/** Clave del producto: sin tildes, minúsculas y espacios simples ("Leche  Alquería" = "leche alqueria"). */
function shop_product_key($name)
{
    $s = mb_strtolower(trim((string)$name), 'UTF-8');
    $s = strtr($s, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
    $s = preg_replace('/[^a-z0-9 ]+/', ' ', $s);
    return trim(preg_replace('/\s+/', ' ', $s));
}

function shop_clean_text($s, $max)
{
    $s = trim(preg_replace('/\s+/u', ' ', (string)$s));
    return mb_substr($s, 0, $max, 'UTF-8');
}

function shop_num($v, $min = 0)
{
    if ($v === null || $v === '') return null;
    $n = round((float)$v, 2);
    return $n < $min ? null : $n;
}

function shop_now()
{
    return date('Y-m-d H:i:s');
}

// ---------- Listas ----------

function shop_get_list(PDO $db, $userId, $ws, $uuid)
{
    $stmt = $db->prepare("SELECT * FROM shopping_lists WHERE user_id = ? AND workspace = ? AND uuid = ?");
    $stmt->execute([(int)$userId, ws_norm($ws), $uuid]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

function shop_upsert_list(PDO $db, $userId, $ws, array $in)
{
    $uuid = $in['uuid'] ?? '';
    if (!shop_uuid_valid($uuid)) throw new InvalidArgumentException('Lista inválida.');
    $name = shop_clean_text($in['name'] ?? '', 60);
    if ($name === '') throw new InvalidArgumentException('Ponle un nombre a la lista.');
    $ws = ws_norm($ws);
    if (shop_get_list($db, $userId, $ws, $uuid)) {
        $db->prepare("UPDATE shopping_lists SET name = ?, updated_at = ? WHERE user_id = ? AND workspace = ? AND uuid = ?")
            ->execute([$name, shop_now(), (int)$userId, $ws, $uuid]);
    } else {
        $db->prepare("INSERT INTO shopping_lists (uuid, user_id, workspace, name, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)")
            ->execute([$uuid, (int)$userId, $ws, $name, shop_now(), shop_now()]);
    }
    return shop_get_list($db, $userId, $ws, $uuid);
}

function shop_delete_list(PDO $db, $userId, $ws, $uuid)
{
    $ws = ws_norm($ws);
    $db->prepare("DELETE FROM shopping_items WHERE user_id = ? AND workspace = ? AND list_uuid = ?")->execute([(int)$userId, $ws, $uuid]);
    $db->prepare("DELETE FROM shopping_lists WHERE user_id = ? AND workspace = ? AND uuid = ?")->execute([(int)$userId, $ws, $uuid]);
}

// ---------- Ítems ----------

function shop_upsert_item(PDO $db, $userId, $ws, array $in)
{
    $uuid = $in['uuid'] ?? '';
    $listUuid = $in['list_uuid'] ?? '';
    if (!shop_uuid_valid($uuid) || !shop_uuid_valid($listUuid)) throw new InvalidArgumentException('Producto inválido.');
    $ws = ws_norm($ws);
    if (!shop_get_list($db, $userId, $ws, $listUuid)) {
        // Llegó el ítem antes que su lista (o la lista se borró en otro
        // dispositivo): se crea una lista para no perder lo anotado.
        shop_upsert_list($db, $userId, $ws, ['uuid' => $listUuid, 'name' => 'Mi lista']);
    }

    $stmt = $db->prepare("SELECT * FROM shopping_items WHERE user_id = ? AND workspace = ? AND uuid = ?");
    $stmt->execute([(int)$userId, $ws, $uuid]);
    $old = $stmt->fetch(PDO::FETCH_ASSOC);

    // Edición parcial: lo que no viene se conserva.
    $name = array_key_exists('name', $in) ? shop_clean_text($in['name'], 80) : ($old['name'] ?? '');
    if ($name === '') throw new InvalidArgumentException('Escribe qué vas a comprar.');
    $qty = array_key_exists('quantity', $in) ? (shop_num($in['quantity'], 0.01) ?? 1) : ($old['quantity'] ?? 1);
    $unit = array_key_exists('unit', $in) ? shop_clean_text($in['unit'], 12) : ($old['unit'] ?? '');
    $price = array_key_exists('price', $in) ? shop_num($in['price']) : ($old['price'] ?? null);
    $store = array_key_exists('store', $in) ? shop_clean_text($in['store'], 60) : ($old['store'] ?? '');
    $checked = array_key_exists('checked', $in) ? (!empty($in['checked']) ? 1 : 0) : (int)($old['checked'] ?? 0);
    $position = array_key_exists('position', $in) ? (int)$in['position'] : (int)($old['position'] ?? 0);

    if ($old) {
        $db->prepare("UPDATE shopping_items SET list_uuid = ?, name = ?, product_key = ?, quantity = ?, unit = ?, price = ?, store = ?, checked = ?, position = ?, updated_at = ?
                      WHERE user_id = ? AND workspace = ? AND uuid = ?")
            ->execute([$listUuid, $name, shop_product_key($name), $qty, $unit ?: null, $price, $store ?: null, $checked, $position, shop_now(), (int)$userId, $ws, $uuid]);
    } else {
        $db->prepare("INSERT INTO shopping_items (uuid, list_uuid, user_id, workspace, name, product_key, quantity, unit, price, store, checked, position, created_at, updated_at)
                      VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([$uuid, $listUuid, (int)$userId, $ws, $name, shop_product_key($name), $qty, $unit ?: null, $price, $store ?: null, $checked, $position, shop_now(), shop_now()]);
    }
    $db->prepare("UPDATE shopping_lists SET updated_at = ? WHERE user_id = ? AND workspace = ? AND uuid = ?")->execute([shop_now(), (int)$userId, $ws, $listUuid]);
    $stmt->execute([(int)$userId, $ws, $uuid]);
    return shop_cast_item($stmt->fetch(PDO::FETCH_ASSOC));
}

function shop_delete_item(PDO $db, $userId, $ws, $uuid)
{
    $db->prepare("DELETE FROM shopping_items WHERE user_id = ? AND workspace = ? AND uuid = ?")->execute([(int)$userId, ws_norm($ws), $uuid]);
}

function shop_cast_item($row)
{
    if (!$row) return null;
    return [
        'uuid' => $row['uuid'],
        'list_uuid' => $row['list_uuid'],
        'name' => $row['name'],
        'quantity' => (float)$row['quantity'],
        'unit' => $row['unit'] ?: '',
        'price' => $row['price'] === null ? null : (float)$row['price'],
        'store' => $row['store'] ?: '',
        'checked' => (bool)$row['checked'],
        'position' => (int)$row['position'],
    ];
}

// ---------- Compra y precios ----------

/**
 * Registra la compra de unos ítems: guarda su precio en el historial y los
 * quita de la lista. Debe llamarse con la referencia del envío ya reclamada
 * (client_refs), para que un reintento no duplique el historial.
 * $items: [{uuid?, name, quantity, unit, price}] tal como estaban al pagar.
 */
function shop_record_purchase(PDO $db, $userId, $ws, array $items, $store, $date)
{
    $ws = ws_norm($ws);
    $store = shop_clean_text($store, 60);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$date)) $date = date('Y-m-d');
    $ins = $db->prepare("INSERT INTO price_history (user_id, workspace, product_key, product_name, price, quantity, unit, store, date, created_at)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    $del = $db->prepare("DELETE FROM shopping_items WHERE user_id = ? AND workspace = ? AND uuid = ?");
    $saved = 0;
    foreach ($items as $it) {
        $name = shop_clean_text($it['name'] ?? '', 80);
        $key = shop_product_key($name);
        $price = shop_num($it['price'] ?? null);
        if ($key !== '' && $price !== null && $price > 0) {
            $ins->execute([(int)$userId, $ws, $key, $name, $price, shop_num($it['quantity'] ?? 1, 0.01) ?? 1, shop_clean_text($it['unit'] ?? '', 12) ?: null, $store ?: null, $date, shop_now()]);
            $saved++;
        }
        if (!empty($it['uuid']) && shop_uuid_valid($it['uuid'])) {
            $del->execute([(int)$userId, $ws, $it['uuid']]);
        }
    }
    return $saved;
}

/**
 * Resumen de precios por producto a partir de filas de price_history
 * ordenadas por fecha: último precio, el más barato (y dónde), promedio y
 * variación del último frente al anterior.
 */
function shop_price_summary(array $rows)
{
    $by = [];
    foreach ($rows as $r) {
        $by[$r['product_key']][] = $r;
    }
    $out = [];
    foreach ($by as $key => $list) {
        usort($list, function ($a, $b) {
            return strcmp($a['date'], $b['date']) ?: ((int)$a['id'] <=> (int)$b['id']);
        });
        $last = end($list);
        $prev = count($list) > 1 ? $list[count($list) - 2] : null;
        $min = $list[0];
        foreach ($list as $r) if ((float)$r['price'] < (float)$min['price']) $min = $r;
        $sum = array_sum(array_map(function ($r) { return (float)$r['price']; }, $list));
        // Mejor precio por tienda (lo más reciente de cada una).
        $stores = [];
        foreach ($list as $r) {
            if (!$r['store']) continue;
            $stores[$r['store']] = ['store' => $r['store'], 'price' => (float)$r['price'], 'date' => $r['date']];
        }
        usort($stores, function ($a, $b) { return $a['price'] <=> $b['price']; });
        $out[$key] = [
            'key' => $key,
            'name' => $last['product_name'],
            'last_price' => (float)$last['price'],
            'last_store' => $last['store'] ?: '',
            'last_date' => $last['date'],
            'min_price' => (float)$min['price'],
            'min_store' => $min['store'] ?: '',
            'min_date' => $min['date'],
            'avg_price' => round($sum / count($list), 2),
            'change_pct' => $prev && (float)$prev['price'] > 0
                ? round(((float)$last['price'] - (float)$prev['price']) / (float)$prev['price'] * 100, 1) : null,
            'times' => count($list),
            'stores' => array_values($stores),
        ];
    }
    uasort($out, function ($a, $b) { return $b['times'] <=> $a['times'] ?: strcmp($a['name'], $b['name']); });
    return $out;
}

function shop_prices(PDO $db, $userId, $ws)
{
    $stmt = $db->prepare("SELECT id, product_key, product_name, price, store, date FROM price_history
                          WHERE user_id = ? AND workspace = ? ORDER BY date, id");
    $stmt->execute([(int)$userId, ws_norm($ws)]);
    return shop_price_summary($stmt->fetchAll(PDO::FETCH_ASSOC));
}

/** Todo lo del espacio: listas con sus ítems y el resumen de precios. */
function shop_overview(PDO $db, $userId, $ws)
{
    $ws = ws_norm($ws);
    $stmt = $db->prepare("SELECT uuid, name, created_at, updated_at FROM shopping_lists WHERE user_id = ? AND workspace = ? ORDER BY created_at, id");
    $stmt->execute([(int)$userId, $ws]);
    $lists = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $stmt = $db->prepare("SELECT * FROM shopping_items WHERE user_id = ? AND workspace = ? ORDER BY position, id");
    $stmt->execute([(int)$userId, $ws]);
    $items = array_map('shop_cast_item', $stmt->fetchAll(PDO::FETCH_ASSOC));
    foreach ($lists as &$l) {
        $l['items'] = array_values(array_filter($items, function ($i) use ($l) { return $i['list_uuid'] === $l['uuid']; }));
    }
    unset($l);
    return ['lists' => $lists, 'prices' => array_values(shop_prices($db, $userId, $ws))];
}
