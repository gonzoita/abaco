<?php
use PHPUnit\Framework\TestCase;

class PushTest extends TestCase
{
    private $db;

    protected function setUp(): void
    {
        $this->db = new PDO('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->exec("CREATE TABLE push_config (name TEXT PRIMARY KEY, value TEXT)");
        $this->db->exec("CREATE TABLE push_subscriptions (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, endpoint TEXT, endpoint_hash TEXT UNIQUE, p256dh TEXT, auth TEXT, user_agent TEXT, created_at TEXT, last_used_at TEXT, fail_count INTEGER DEFAULT 0)");
        $this->db->exec("CREATE TABLE push_prefs (user_id INTEGER PRIMARY KEY, prefs TEXT)");
        $this->db->exec("CREATE TABLE push_log (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, log_key TEXT, sent_at TEXT, UNIQUE (user_id, log_key))");
    }

    /** Un "navegador" de prueba: par de claves y secreto de autenticación. */
    private function browserKeys()
    {
        $key = push_new_ec_key();
        $raw = push_raw_public_from_details(openssl_pkey_get_details($key));
        return [$key, push_b64u_encode($raw), push_b64u_encode(random_bytes(16))];
    }

    /** Descifra como lo haría el navegador (RFC 8291). */
    private function decrypt($body, $uaKey, $uaPubB64, $authB64)
    {
        $salt = substr($body, 0, 16);
        $idlen = ord($body[20]);
        $asPublic = substr($body, 21, $idlen);
        $cipher = substr($body, 21 + $idlen);
        $ecdh = openssl_pkey_derive(push_public_key_from_raw($asPublic), $uaKey, 32);
        $ikm = push_hkdf(push_b64u_decode($authB64), $ecdh, "WebPush: info\x00" . push_b64u_decode($uaPubB64) . $asPublic, 32);
        $cek = push_hkdf($salt, $ikm, "Content-Encoding: aes128gcm\x00", 16);
        $nonce = push_hkdf($salt, $ikm, "Content-Encoding: nonce\x00", 12);
        $plain = openssl_decrypt(substr($cipher, 0, -16), 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, substr($cipher, -16));
        return substr($plain, 0, -1); // sin el delimitador 0x02
    }

    public function testCifradoQueElNavegadorPuedeLeer()
    {
        [$key, $pub, $auth] = $this->browserKeys();
        $msg = json_encode(['title' => 'Vaca: Paseo', 'body' => 'Caro anotó "Gasolina" por $ 120.000']);
        $body = push_encrypt($msg, $pub, $auth);
        $this->assertSame(4096, unpack('N', substr($body, 16, 4))[1]);
        $this->assertSame(65, ord($body[20]));
        $this->assertSame($msg, $this->decrypt($body, $key, $pub, $auth));
    }

    public function testRechazaSuscripcionesMalFormadas()
    {
        $this->expectException(InvalidArgumentException::class);
        push_encrypt('x', push_b64u_encode('corta'), push_b64u_encode(random_bytes(16)));
    }

    public function testFirmaDerAJose()
    {
        // r con un 0x00 inicial (33 bytes) y s corto (31 bytes)
        $r = "\x00" . str_repeat("\x81", 32);
        $s = str_repeat("\x11", 31);
        $der = "\x30" . chr(4 + strlen($r) + strlen($s)) . "\x02" . chr(strlen($r)) . $r . "\x02" . chr(strlen($s)) . $s;
        $jose = push_der_to_jose($der);
        $this->assertSame(64, strlen($jose));
        $this->assertSame(str_repeat("\x81", 32), substr($jose, 0, 32));
        $this->assertSame("\x00" . str_repeat("\x11", 31), substr($jose, 32));
    }

    public function testVapidFirmaVerificable()
    {
        $keys = push_vapid_keys($this->db);
        // Se generan una vez y se reutilizan.
        $this->assertSame($keys, push_vapid_keys($this->db));
        $h = push_vapid_headers('https://fcm.googleapis.com/fcm/send/abc', $keys, 1800000000)[0];
        $this->assertMatchesRegularExpression('/^Authorization: vapid t=[\w-]+\.[\w-]+\.[\w-]+, k=[\w-]+$/', $h);
        preg_match('/t=([\w-]+)\.([\w-]+)\.([\w-]+)/', $h, $m);
        $claims = json_decode(push_b64u_decode($m[2]), true);
        $this->assertSame('https://fcm.googleapis.com', $claims['aud']);
        $this->assertSame(1800000000 + 43200, $claims['exp']);
        // Volver la firma a DER y verificarla con la clave pública.
        $sig = push_b64u_decode($m[3]);
        $int = function ($b) { $b = ltrim($b, "\0"); if (ord($b[0]) & 0x80) $b = "\0" . $b; return "\x02" . chr(strlen($b)) . $b; };
        $seq = $int(substr($sig, 0, 32)) . $int(substr($sig, 32));
        $der = "\x30" . chr(strlen($seq)) . $seq;
        $pub = push_public_key_from_raw(push_b64u_decode($keys['public']));
        $this->assertSame(1, openssl_verify($m[1] . '.' . $m[2], $der, $pub, OPENSSL_ALGO_SHA256));
    }

    public function testSoloServiciosPushConocidos()
    {
        $this->assertTrue(push_endpoint_allowed('https://fcm.googleapis.com/fcm/send/abc'));
        $this->assertTrue(push_endpoint_allowed('https://updates.push.services.mozilla.com/wpush/v2/x'));
        $this->assertTrue(push_endpoint_allowed('https://web.push.apple.com/QGx'));
        $this->assertTrue(push_endpoint_allowed('https://wns2-bn3p.notify.windows.com/w/?token=x'));
        $this->assertFalse(push_endpoint_allowed('http://fcm.googleapis.com/fcm/send/abc'));
        $this->assertFalse(push_endpoint_allowed('https://169.254.169.254/latest'));
        $this->assertFalse(push_endpoint_allowed('https://fcm.googleapis.com.evil.com/x'));
        $this->assertFalse(push_endpoint_allowed('https://evil.com/?h=fcm.googleapis.com'));
        $this->assertFalse(push_endpoint_allowed('https://fcm.googleapis.com:8443/x'));
    }

    private function subscribe($userId, $endpoint = 'https://fcm.googleapis.com/fcm/send/dev1')
    {
        [, $pub, $auth] = $this->browserKeys();
        push_subscribe($this->db, $userId, ['endpoint' => $endpoint, 'keys' => ['p256dh' => $pub, 'auth' => $auth]]);
    }

    public function testElMismoNavegadorPasaAQuienTengaLaSesion()
    {
        $this->subscribe(1);
        $this->subscribe(2); // mismo endpoint, otra cuenta
        $this->assertFalse(push_is_subscribed($this->db, 1, 'https://fcm.googleapis.com/fcm/send/dev1'));
        $this->assertTrue(push_is_subscribed($this->db, 2, 'https://fcm.googleapis.com/fcm/send/dev1'));
    }

    public function testEnvioRespetaPreferenciasYLimpiaSuscripcionesMuertas()
    {
        $this->subscribe(1, 'https://fcm.googleapis.com/fcm/send/vivo');
        $this->subscribe(1, 'https://fcm.googleapis.com/fcm/send/muerto');
        $sent = [];
        $sender = function ($sub, $msg) use (&$sent) {
            $sent[] = $msg;
            return strpos($sub['endpoint'], 'muerto') !== false ? 410 : 201;
        };
        $this->assertSame(1, push_notify_user($this->db, 1, 'vacas', 'Hola', 'Cuerpo', '/vacas/3', null, $sender));
        $this->assertSame(['title' => 'Hola', 'body' => 'Cuerpo', 'url' => '/vacas/3', 'tag' => 'vacas'], $sent[0]);
        $this->assertFalse(push_is_subscribed($this->db, 1, 'https://fcm.googleapis.com/fcm/send/muerto'));

        push_set_prefs($this->db, 1, ['vacas' => false]);
        $this->assertSame(0, push_notify_user($this->db, 1, 'vacas', 'Hola', 'x', '/', null, $sender));
        $this->assertSame(1, push_notify_user($this->db, 1, 'pagos', 'Hola', 'x', '/', null, $sender));
        $this->assertSame(['vacas' => false, 'presupuesto' => true, 'pagos' => true, 'racha' => true], push_get_prefs($this->db, 1));
    }

    public function testNoRepiteElMismoAviso()
    {
        $this->assertTrue(push_log_once($this->db, 1, 'racha|2026-12-14'));
        $this->assertFalse(push_log_once($this->db, 1, 'racha|2026-12-14'));
        $this->assertTrue(push_log_once($this->db, 2, 'racha|2026-12-14'));
    }

    public function testCrucesDePresupuesto()
    {
        $exec = ['has_budget' => true, 'limit' => 500000, 'spent' => 410000, 'categories' => [
            ['category_id' => 7, 'name' => 'Mercado', 'limit' => 300000, 'spent' => 250000],
            ['category_id' => 8, 'name' => 'Salidas', 'limit' => 200000, 'spent' => 160000],
        ]];
        // Mercado pasa de 230.000 a 250.000: cruza el 80 % (240.000); el total pasa de 390.000 a 410.000: cruza el 80 % (400.000)
        $c = push_budget_crossings($exec, 7, 20000);
        $this->assertSame([['Mercado', 80], ['total del mes', 80]], array_map(fn($x) => [$x['name'], $x['pct']], $c));
        // Un gasto que salta del 70 % al 105 % solo avisa el 100 %
        $exec['categories'][1]['spent'] = 210000;
        $c = push_budget_crossings($exec, 8, 70000);
        $this->assertSame([['Salidas', 100]], array_map(fn($x) => [$x['name'], $x['pct']], array_slice($c, 0, 1)));
        // Ya estaba pasado: no vuelve a avisar
        $this->assertSame([], array_filter(push_budget_crossings($exec, 8, 5000), fn($x) => $x['name'] === 'Salidas'));
        // Categoría sin presupuesto, con límites por categoría: nada
        $this->assertSame([], push_budget_crossings($exec, 99, 50000));
        $this->assertSame([], push_budget_crossings(['has_budget' => false], 7, 1000));
    }

    public function testRachaEnRiesgo()
    {
        $this->assertTrue(push_streak_at_risk(['current' => 5, 'logged_today' => false], 20));
        $this->assertFalse(push_streak_at_risk(['current' => 5, 'logged_today' => true], 20));
        $this->assertFalse(push_streak_at_risk(['current' => 1, 'logged_today' => false], 20));
        $this->assertFalse(push_streak_at_risk(['current' => 5, 'logged_today' => false], 15));
    }

    public function testPagosQueVencenHoyOManana()
    {
        $this->db->exec("CREATE TABLE reminders (id INTEGER PRIMARY KEY, user_id INTEGER, title TEXT, due_date TEXT, status TEXT, workspace TEXT)");
        $this->db->exec("CREATE TABLE accounts (id INTEGER PRIMARY KEY, user_id INTEGER, name TEXT, type TEXT, due_day INTEGER, balance REAL)");
        $this->db->exec("CREATE TABLE recurrences (id INTEGER PRIMARY KEY, user_id INTEGER, description TEXT, amount REAL, next_due_date TEXT, active INTEGER, auto_post INTEGER)");
        $this->db->exec("INSERT INTO reminders VALUES (1, 1, 'Arriendo', '2026-12-15', 'pendiente', 'personal'), (2, 1, 'Pasado', '2026-12-10', 'pendiente', 'personal'), (3, 1, 'Pagado', '2026-12-14', 'pagado', 'personal')");
        $this->db->exec("INSERT INTO accounts VALUES (1, 1, 'Visa', 'tarjeta_credito', 14, -350000), (2, 1, 'Sin deuda', 'tarjeta_credito', 14, 0), (3, 1, 'Fin de mes', 'tarjeta_credito', 31, -1000)");
        $this->db->exec("INSERT INTO recurrences VALUES (1, 1, 'Gimnasio', 90000, '2026-12-15', 1, 0), (2, 1, 'Netflix', 30000, '2026-12-15', 1, 1)");
        $keys = array_column(push_due_payments($this->db, 1, '2026-12-14'), 'key');
        sort($keys);
        $this->assertSame(['card-1', 'rec-1', 'rem-1'], $keys);
        // El día 31 en un mes de 30 días se cobra el 30.
        $this->assertSame(['card-3'], array_column(push_due_payments($this->db, 1, '2026-11-29'), 'key'));
    }

    public function testProgramadosCorrenComoMuchoCada30Minutos()
    {
        $t = 1800000000;
        $this->assertSame(0, push_run_scheduled($this->db, false, $t));
        $this->assertSame((string)$t, push_config_get($this->db, 'scheduled_last_run'));
        // 10 minutos después no se vuelve a reclamar la marca
        push_run_scheduled($this->db, false, $t + 600);
        $this->assertSame((string)$t, push_config_get($this->db, 'scheduled_last_run'));
        push_run_scheduled($this->db, false, $t + 1900);
        $this->assertSame((string)($t + 1900), push_config_get($this->db, 'scheduled_last_run'));
    }
}
