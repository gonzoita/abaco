<?php
// Notificaciones push (Web Push) en PHP puro, sin Composer: el hosting no
// tiene las dependencias de vendor/ (solo se usan para las pruebas).
//
// - Claves VAPID (RFC 8292): un par P-256 del servidor. Se leen de las
//   variables VAPID_PUBLIC_KEY / VAPID_PRIVATE_KEY o, si no existen, se
//   generan una vez y se guardan en push_config.
// - Cifrado del mensaje (RFC 8291, "aes128gcm"): ECDH con la clave del
//   navegador + HKDF + AES-128-GCM, con OpenSSL.
// - Solo se envía a servicios push conocidos (FCM, Mozilla, Apple, Windows):
//   el endpoint lo manda el navegador y no se debe poder usar el servidor para
//   hacer peticiones a cualquier URL.
// - Qué se avisa: gastos en vacas, presupuesto al 80 % y al 100 %, pagos que
//   vencen mañana u hoy, y la racha a punto de perderse. Cada persona elige
//   cuáles (push_prefs). push_log evita repetir el mismo aviso.

const PUSH_KINDS = ['vacas', 'presupuesto', 'pagos', 'racha'];
const PUSH_RECORD_SIZE = 4096;

function push_b64u_encode($bin)
{
    return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
}

function push_b64u_decode($s)
{
    $s = strtr((string)$s, '-_', '+/');
    $pad = strlen($s) % 4;
    if ($pad) $s .= str_repeat('=', 4 - $pad);
    return base64_decode($s, true);
}

function push_timezone()
{
    return getenv('APP_TIMEZONE') ?: 'America/Bogota';
}

// ---------- Claves ----------

/** Clave pública EC P-256 en bruto (0x04 || X || Y) a partir de los detalles de OpenSSL. */
function push_raw_public_from_details(array $details)
{
    $x = str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT);
    $y = str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT);
    return "\x04" . $x . $y;
}

/** Clave pública en bruto (65 bytes) a recurso de OpenSSL (vía DER SubjectPublicKeyInfo). */
function push_public_key_from_raw($raw)
{
    if (strlen($raw) !== 65 || $raw[0] !== "\x04") return false;
    $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . $raw;
    $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
    return openssl_pkey_get_public($pem);
}

function push_new_ec_key()
{
    return openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
}

function push_config_get(PDO $db, $key)
{
    $stmt = $db->prepare("SELECT value FROM push_config WHERE name = ?");
    $stmt->execute([$key]);
    $v = $stmt->fetchColumn();
    return $v === false ? null : $v;
}

function push_config_set(PDO $db, $key, $value)
{
    $db->prepare("DELETE FROM push_config WHERE name = ?")->execute([$key]);
    $db->prepare("INSERT INTO push_config (name, value) VALUES (?, ?)")->execute([$key, $value]);
}

/**
 * Claves VAPID: ['public' => base64url de 65 bytes, 'private_pem' => PEM].
 */
function push_vapid_keys(PDO $db)
{
    $envPub = getenv('VAPID_PUBLIC_KEY');
    $envPriv = getenv('VAPID_PRIVATE_KEY');
    if ($envPub && $envPriv) {
        return ['public' => $envPub, 'private_pem' => str_replace('\n', "\n", $envPriv)];
    }
    $pem = push_config_get($db, 'vapid_private_pem');
    $pub = push_config_get($db, 'vapid_public');
    if (!$pem || !$pub) {
        $key = push_new_ec_key();
        openssl_pkey_export($key, $pem);
        $pub = push_b64u_encode(push_raw_public_from_details(openssl_pkey_get_details($key)));
        // Si dos peticiones las generan a la vez, gana la que quede guardada.
        if (!push_config_get($db, 'vapid_private_pem')) {
            push_config_set($db, 'vapid_private_pem', $pem);
            push_config_set($db, 'vapid_public', $pub);
        }
        $pem = push_config_get($db, 'vapid_private_pem');
        $pub = push_config_get($db, 'vapid_public');
    }
    return ['public' => $pub, 'private_pem' => $pem];
}

// ---------- Endpoints permitidos ----------

function push_endpoint_allowed($endpoint)
{
    if (!is_string($endpoint) || strlen($endpoint) > 1000) return false;
    $p = parse_url($endpoint);
    if (!$p || ($p['scheme'] ?? '') !== 'https' || empty($p['host']) || isset($p['user']) || isset($p['port'])) return false;
    $host = strtolower($p['host']);
    $exact = ['fcm.googleapis.com', 'android.googleapis.com', 'updates.push.services.mozilla.com', 'push.services.mozilla.com', 'web.push.apple.com'];
    if (in_array($host, $exact, true)) return true;
    foreach (['.push.apple.com', '.notify.windows.com'] as $suffix) {
        if (substr($host, -strlen($suffix)) === $suffix) return true;
    }
    return false;
}

// ---------- Cifrado (RFC 8291) ----------

function push_hkdf($salt, $ikm, $info, $length)
{
    $prk = hash_hmac('sha256', $ikm, $salt, true);
    return substr(hash_hmac('sha256', $info . "\x01", $prk, true), 0, $length);
}

/**
 * Cifra un mensaje para una suscripción. Devuelve el cuerpo binario listo
 * para enviar con Content-Encoding: aes128gcm.
 * $ephemeral y $salt solo se pasan en las pruebas.
 */
function push_encrypt($payload, $p256dhB64, $authB64, $ephemeral = null, $salt = null)
{
    $uaPublic = push_b64u_decode($p256dhB64);
    $authSecret = push_b64u_decode($authB64);
    if ($uaPublic === false || strlen($uaPublic) !== 65 || $authSecret === false || strlen($authSecret) < 16) {
        throw new InvalidArgumentException('Suscripción push inválida.');
    }
    $uaKey = push_public_key_from_raw($uaPublic);
    if (!$uaKey) throw new InvalidArgumentException('Clave del navegador inválida.');

    $asKey = $ephemeral ?: push_new_ec_key();
    $asPublic = push_raw_public_from_details(openssl_pkey_get_details($asKey));
    $ecdh = openssl_pkey_derive($uaKey, $asKey, 32);
    if ($ecdh === false || strlen($ecdh) !== 32) throw new RuntimeException('Falló el acuerdo de claves.');

    $ikm = push_hkdf($authSecret, $ecdh, "WebPush: info\x00" . $uaPublic . $asPublic, 32);
    $salt = $salt ?: random_bytes(16);
    $cek = push_hkdf($salt, $ikm, "Content-Encoding: aes128gcm\x00", 16);
    $nonce = push_hkdf($salt, $ikm, "Content-Encoding: nonce\x00", 12);

    // Un solo registro: el mensaje + el delimitador de último registro (0x02).
    $plain = $payload . "\x02";
    if (strlen($plain) + 16 > PUSH_RECORD_SIZE) throw new InvalidArgumentException('Mensaje demasiado largo.');
    $tag = '';
    $cipher = openssl_encrypt($plain, 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
    if ($cipher === false) throw new RuntimeException('Falló el cifrado.');

    return $salt . pack('N', PUSH_RECORD_SIZE) . chr(strlen($asPublic)) . $asPublic . $cipher . $tag;
}

// ---------- VAPID (RFC 8292) ----------

/** Firma ECDSA de OpenSSL (DER) al formato JWS ES256 (R || S, 64 bytes). */
function push_der_to_jose($der)
{
    $pos = 2;
    if (ord($der[1]) & 0x80) $pos += ord($der[1]) & 0x7f;
    $out = '';
    for ($i = 0; $i < 2; $i++) {
        $len = ord($der[$pos + 1]);
        $int = substr($der, $pos + 2, $len);
        $int = ltrim($int, "\0");
        $out .= str_pad($int, 32, "\0", STR_PAD_LEFT);
        $pos += 2 + $len;
    }
    return $out;
}

function push_vapid_subject()
{
    return getenv('VAPID_SUBJECT') ?: 'https://abaco.briela.app';
}

function push_vapid_headers($endpoint, array $keys, $now = null)
{
    $p = parse_url($endpoint);
    $aud = $p['scheme'] . '://' . $p['host'];
    $now = $now ?: time();
    $header = push_b64u_encode(json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
    $claims = push_b64u_encode(json_encode(['aud' => $aud, 'exp' => $now + 12 * 3600, 'sub' => push_vapid_subject()], JSON_UNESCAPED_SLASHES));
    $data = $header . '.' . $claims;
    $sig = '';
    if (!openssl_sign($data, $sig, $keys['private_pem'], OPENSSL_ALGO_SHA256)) {
        throw new RuntimeException('No se pudo firmar VAPID.');
    }
    $jwt = $data . '.' . push_b64u_encode(push_der_to_jose($sig));
    return ['Authorization: vapid t=' . $jwt . ', k=' . $keys['public']];
}

// ---------- Envío ----------

/**
 * Envía un mensaje a una suscripción. Devuelve el código HTTP (0 si no hubo
 * respuesta). 201 = entregado; 404/410 = la suscripción ya no existe.
 */
function push_send_one(array $sub, array $message, array $keys, $ttl = 86400)
{
    if (!push_endpoint_allowed($sub['endpoint'])) return 0;
    $body = push_encrypt(json_encode($message, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $sub['p256dh'], $sub['auth']);
    $headers = array_merge(push_vapid_headers($sub['endpoint'], $keys), [
        'Content-Type: application/octet-stream',
        'Content-Encoding: aes128gcm',
        'TTL: ' . (int)$ttl,
        'Urgency: normal',
        'Content-Length: ' . strlen($body),
    ]);
    if (function_exists('curl_init')) {
        $ch = curl_init($sub['endpoint']);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return $code;
    }
    $ctx = stream_context_create(['http' => [
        'method' => 'POST', 'header' => implode("\r\n", $headers), 'content' => $body,
        'timeout' => 8, 'ignore_errors' => true, 'follow_location' => 0,
    ]]);
    @file_get_contents($sub['endpoint'], false, $ctx);
    $code = 0;
    foreach ($http_response_header ?? [] as $h) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) $code = (int)$m[1];
    }
    return $code;
}

// ---------- Suscripciones y preferencias ----------

function push_subscribe(PDO $db, $userId, array $in, $userAgent = '')
{
    $endpoint = $in['endpoint'] ?? '';
    $p256dh = $in['keys']['p256dh'] ?? '';
    $auth = $in['keys']['auth'] ?? '';
    if (!push_endpoint_allowed($endpoint)) throw new InvalidArgumentException('Servicio de notificaciones no reconocido.');
    $raw = push_b64u_decode($p256dh);
    $rawAuth = push_b64u_decode($auth);
    if ($raw === false || strlen($raw) !== 65 || $rawAuth === false || strlen($rawAuth) < 16) {
        throw new InvalidArgumentException('Suscripción inválida.');
    }
    $hash = hash('sha256', $endpoint);
    // El mismo navegador pasa a ser de quien tenga la sesión abierta ahora.
    $db->prepare("DELETE FROM push_subscriptions WHERE endpoint_hash = ?")->execute([$hash]);
    $db->prepare("INSERT INTO push_subscriptions (user_id, endpoint, endpoint_hash, p256dh, auth, user_agent, created_at, fail_count) VALUES (?, ?, ?, ?, ?, ?, ?, 0)")
        ->execute([(int)$userId, $endpoint, $hash, $p256dh, $auth, mb_substr((string)$userAgent, 0, 200), date('Y-m-d H:i:s')]);
}

function push_unsubscribe(PDO $db, $userId, $endpoint)
{
    $db->prepare("DELETE FROM push_subscriptions WHERE user_id = ? AND endpoint_hash = ?")->execute([(int)$userId, hash('sha256', (string)$endpoint)]);
}

function push_is_subscribed(PDO $db, $userId, $endpoint)
{
    $stmt = $db->prepare("SELECT COUNT(*) FROM push_subscriptions WHERE user_id = ? AND endpoint_hash = ?");
    $stmt->execute([(int)$userId, hash('sha256', (string)$endpoint)]);
    return (int)$stmt->fetchColumn() > 0;
}

function push_get_prefs(PDO $db, $userId)
{
    $defaults = array_fill_keys(PUSH_KINDS, true);
    $stmt = $db->prepare("SELECT prefs FROM push_prefs WHERE user_id = ?");
    $stmt->execute([(int)$userId]);
    $saved = json_decode((string)$stmt->fetchColumn(), true);
    if (!is_array($saved)) return $defaults;
    foreach (PUSH_KINDS as $k) {
        if (array_key_exists($k, $saved)) $defaults[$k] = (bool)$saved[$k];
    }
    return $defaults;
}

function push_set_prefs(PDO $db, $userId, array $in)
{
    $prefs = push_get_prefs($db, $userId);
    foreach (PUSH_KINDS as $k) {
        if (array_key_exists($k, $in)) $prefs[$k] = (bool)$in[$k];
    }
    $db->prepare("DELETE FROM push_prefs WHERE user_id = ?")->execute([(int)$userId]);
    $db->prepare("INSERT INTO push_prefs (user_id, prefs) VALUES (?, ?)")->execute([(int)$userId, json_encode($prefs)]);
    return $prefs;
}

/**
 * Marca un aviso como enviado. Devuelve false si ya se había enviado (la
 * clave única de push_log evita repetirlo aunque dos procesos coincidan).
 */
function push_log_once(PDO $db, $userId, $key)
{
    try {
        $db->prepare("INSERT INTO push_log (user_id, log_key, sent_at) VALUES (?, ?, ?)")
            ->execute([(int)$userId, substr($key, 0, 120), date('Y-m-d H:i:s')]);
        return true;
    } catch (PDOException $e) {
        return false;
    }
}

/**
 * Envía un aviso a todos los dispositivos de una persona, si tiene activado
 * ese tipo. $sender se puede reemplazar en las pruebas. Devuelve cuántos
 * dispositivos lo recibieron.
 */
function push_notify_user(PDO $db, $userId, $kind, $title, $body, $url = '/', $tag = null, $sender = 'push_send_one')
{
    if ($kind !== 'prueba' && empty(push_get_prefs($db, $userId)[$kind])) return 0;
    $stmt = $db->prepare("SELECT * FROM push_subscriptions WHERE user_id = ?");
    $stmt->execute([(int)$userId]);
    $subs = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if (!$subs) return 0;
    $keys = push_vapid_keys($db);
    $message = ['title' => $title, 'body' => $body, 'url' => $url, 'tag' => $tag ?: $kind];
    $ok = 0;
    foreach ($subs as $sub) {
        try {
            $code = $sender($sub, $message, $keys);
        } catch (Throwable $e) {
            error_log('push: ' . $e->getMessage());
            $code = 0;
        }
        if ($code >= 200 && $code < 300) {
            $ok++;
            $db->prepare("UPDATE push_subscriptions SET fail_count = 0, last_used_at = ? WHERE id = ?")->execute([date('Y-m-d H:i:s'), $sub['id']]);
        } elseif ($code === 404 || $code === 410) {
            // El navegador ya no tiene esta suscripción.
            $db->prepare("DELETE FROM push_subscriptions WHERE id = ?")->execute([$sub['id']]);
        } else {
            $db->prepare("UPDATE push_subscriptions SET fail_count = fail_count + 1 WHERE id = ?")->execute([$sub['id']]);
            $db->prepare("DELETE FROM push_subscriptions WHERE id = ? AND fail_count >= 20")->execute([$sub['id']]);
        }
    }
    return $ok;
}

/**
 * Ejecuta algo después de responderle al navegador, para que enviar avisos
 * no haga esperar al usuario. Si el servidor no lo permite, corre al final.
 */
function push_defer(callable $fn)
{
    static $queue = null;
    if ($queue === null) {
        $queue = [];
        register_shutdown_function(function () use (&$queue) {
            if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
            elseif (function_exists('litespeed_finish_request')) litespeed_finish_request();
            ignore_user_abort(true);
            foreach ($queue as $job) {
                try { $job(); } catch (Throwable $e) { error_log('push_defer: ' . $e->getMessage()); }
            }
        });
    }
    $queue[] = $fn;
}

// ---------- Avisos por evento ----------

/**
 * Presupuestos que un gasto nuevo acaba de hacer cruzar el 80 % o el 100 %.
 * $execution es la salida de fa_budget_execution() DESPUÉS del gasto.
 */
function push_budget_crossings(array $execution, $categoryId, $amount)
{
    $out = [];
    if (empty($execution['has_budget']) || $amount <= 0) return $out;
    $check = function ($name, $limit, $after) use ($amount, &$out) {
        if ($limit <= 0) return;
        $before = $after - $amount;
        foreach ([100, 80] as $pct) {
            $line = $limit * $pct / 100;
            if ($before < $line && $after >= $line) {
                $out[] = ['name' => $name, 'pct' => $pct, 'limit' => $limit, 'spent' => $after];
                return; // si cruzó el 100 no avisa también el 80
            }
        }
    };
    foreach ($execution['categories'] as $c) {
        if ((int)$c['category_id'] === (int)$categoryId) $check($c['name'], (float)$c['limit'], (float)$c['spent']);
    }
    // Total del mes (global o suma de categorías)
    $inScope = empty($execution['categories']) || in_array((int)$categoryId, array_map('intval', array_column($execution['categories'], 'category_id')), true);
    if ($inScope) $check('total del mes', (float)$execution['limit'], (float)$execution['spent']);
    return $out;
}

function push_has_devices(PDO $db, $userId)
{
    $stmt = $db->prepare("SELECT COUNT(*) FROM push_subscriptions WHERE user_id = ?");
    $stmt->execute([(int)$userId]);
    return (int)$stmt->fetchColumn() > 0;
}

function push_budget_after_expense(PDO $db, $userId, $workspace, $categoryId, $amount, $date)
{
    if (!push_has_devices($db, $userId) || empty(push_get_prefs($db, $userId)['presupuesto'])) return;
    $ts = strtotime($date) ?: time();
    $year = (int)date('Y', $ts);
    $month = (int)date('n', $ts);
    $activity = fa_month_activity($db, $userId, $workspace, $year, $month);
    $exec = fa_budget_execution(fa_budget_rows($db, $userId, $workspace, $year, $month), $activity);
    $wsLabel = ws_norm($workspace) === 'business' ? ' (Mi Negocio)' : '';
    foreach (push_budget_crossings($exec, $categoryId, (float)$amount) as $c) {
        $key = sprintf('budget|%s|%04d-%02d|%s|%d', ws_norm($workspace), $year, $month, $c['name'], $c['pct']);
        if (!push_log_once($db, $userId, $key)) continue;
        $title = $c['pct'] >= 100 ? "Te pasaste del presupuesto{$wsLabel}" : "Vas en el 80 % del presupuesto{$wsLabel}";
        $body = sprintf('%s: llevas %s de %s.', ucfirst($c['name']), fa_money($c['spent']), fa_money($c['limit']));
        push_notify_user($db, $userId, 'presupuesto', $title, $body, '/budgets', 'presupuesto-' . $c['name']);
    }
}

/** Avisa a los demás miembros de una vaca (los que tienen cuenta). */
function push_vaca_event(PDO $db, $vacaId, $actorUserId, $title, $body)
{
    $stmt = $db->prepare("SELECT DISTINCT user_id FROM vaca_members WHERE vaca_id = ? AND user_id IS NOT NULL AND user_id <> ?");
    $stmt->execute([(int)$vacaId, (int)$actorUserId]);
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $uid) {
        push_notify_user($db, (int)$uid, 'vacas', $title, $body, '/vacas/' . (int)$vacaId, 'vaca-' . (int)$vacaId);
    }
}

// ---------- Avisos programados (pagos y racha) ----------

/**
 * Pagos que vencen hoy o mañana para una persona, en ambos espacios:
 * recordatorios propios, tarjetas con deuda y gastos fijos que NO se
 * registran solos (los automáticos no necesitan acción).
 */
function push_due_payments(PDO $db, $userId, $today)
{
    $tomorrow = date('Y-m-d', strtotime($today . ' +1 day'));
    $out = [];
    $stmt = $db->prepare("SELECT id, title, due_date, workspace FROM reminders WHERE user_id = ? AND status = 'pendiente' AND due_date >= ? AND due_date <= ?");
    $stmt->execute([(int)$userId, $today, $tomorrow]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[] = ['key' => 'rem-' . $r['id'], 'title' => $r['title'], 'due' => $r['due_date'], 'amount' => null];
    }
    $stmt = $db->prepare("SELECT id, name, due_day, balance FROM accounts WHERE user_id = ? AND type = 'tarjeta_credito' AND due_day IS NOT NULL AND balance < 0");
    $stmt->execute([(int)$userId]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $c) {
        foreach ([$today, $tomorrow] as $d) {
            $day = min((int)$c['due_day'], (int)date('t', strtotime($d)));
            if ((int)date('j', strtotime($d)) === $day) {
                $out[] = ['key' => 'card-' . $c['id'], 'title' => 'Pago de ' . $c['name'], 'due' => $d, 'amount' => abs((float)$c['balance'])];
            }
        }
    }
    try {
        $stmt = $db->prepare("SELECT id, description, amount, next_due_date FROM recurrences WHERE user_id = ? AND active = 1 AND auto_post = 0 AND next_due_date >= ? AND next_due_date <= ?");
        $stmt->execute([(int)$userId, $today, $tomorrow]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[] = ['key' => 'rec-' . $r['id'], 'title' => $r['description'], 'due' => $r['next_due_date'], 'amount' => (float)$r['amount']];
        }
    } catch (PDOException $e) { /* sin tabla de gastos fijos */ }
    return $out;
}

/** ¿Hay que recordarle la racha? (tarde, racha de 2+ días y nada anotado hoy). */
function push_streak_at_risk(array $streak, $hour)
{
    return $hour >= 19 && $hour < 23 && !$streak['logged_today'] && $streak['current'] >= 2;
}

/**
 * Revisa a todas las personas con notificaciones y envía lo que toque.
 * Corre como mucho cada 30 minutos (la marca se reclama con un UPDATE
 * condicional, así que dos peticiones a la vez no la corren dos veces).
 * $force lo usan push_cron.php y las pruebas.
 */
function push_run_scheduled(PDO $db, $force = false, $now = null)
{
    $tz = new DateTimeZone(push_timezone());
    $dt = new DateTime('@' . ($now ?: time()));
    $dt->setTimezone($tz);
    $today = $dt->format('Y-m-d');
    $hour = (int)$dt->format('G');

    if (!$force) {
        $last = push_config_get($db, 'scheduled_last_run');
        if ($last === null) push_config_set($db, 'scheduled_last_run', '0');
        $nowTs = $now ?: time();
        $claim = $db->prepare("UPDATE push_config SET value = ? WHERE name = 'scheduled_last_run' AND CAST(value AS INTEGER) <= ?");
        try {
            $claim->execute([(string)$nowTs, $nowTs - 1800]);
        } catch (PDOException $e) {
            // MySQL no tiene CAST(... AS INTEGER): se usa SIGNED.
            $claim = $db->prepare("UPDATE push_config SET value = ? WHERE name = 'scheduled_last_run' AND CAST(value AS SIGNED) <= ?");
            $claim->execute([(string)$nowTs, $nowTs - 1800]);
        }
        if ($claim->rowCount() === 0) return 0;
    }

    $sent = 0;
    $users = $db->query("SELECT DISTINCT user_id FROM push_subscriptions")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($users as $uid) {
        $uid = (int)$uid;
        // Pagos: se avisa a partir de las 7 a. m.
        if ($hour >= 7) {
            foreach (push_due_payments($db, $uid, $today) as $p) {
                if (!push_log_once($db, $uid, "pago|{$p['key']}|{$p['due']}")) continue;
                $when = $p['due'] === $today ? 'hoy' : 'mañana';
                $body = 'Vence ' . $when . ($p['amount'] ? ' · ' . fa_money($p['amount']) : '');
                $sent += push_notify_user($db, $uid, 'pagos', $p['title'], $body, '/', 'pago-' . $p['key']);
            }
        }
        // Racha (en el espacio personal, que es donde vive el hábito).
        if (function_exists('ach_collect_stats') && $hour >= 19 && $hour < 23) {
            try {
                $stats = ach_collect_stats($db, $uid, 'personal', $today);
                $streak = ['current' => (int)$stats['current_streak'], 'logged_today' => (bool)$stats['logged_today']];
                if (push_streak_at_risk($streak, $hour) && push_log_once($db, $uid, "racha|{$today}")) {
                    $sent += push_notify_user($db, $uid, 'racha', "No pierdas tu racha de {$streak['current']} días",
                        'Anota lo que gastaste hoy (aunque sea un tinto) para mantenerla.', '/', 'racha');
                }
            } catch (Throwable $e) {
                error_log('push racha: ' . $e->getMessage());
            }
        }
    }
    return $sent;
}
