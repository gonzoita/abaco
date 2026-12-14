<?php
// backend/api/push_cron.php
// Revisa y envía los avisos programados (pagos que vencen, racha).
// No hace falta para que funcionen: también se revisan, como mucho cada 30
// minutos, aprovechando las visitas a la app (sync.php). Sirve para que
// lleguen a la hora aunque nadie abra la app, desde un cron del hosting:
//   php backend/api/push_cron.php
// o por HTTP con la clave PUSH_CRON_SECRET del .env:
//   https://.../backend/api/push_cron.php?key=...
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../lib/workspace_data.php';
require_once __DIR__ . '/../lib/loans_cash.php';
require_once __DIR__ . '/../lib/finance_analytics.php';
require_once __DIR__ . '/../lib/achievements.php';
require_once __DIR__ . '/../lib/push.php';

if (PHP_SAPI !== 'cli') {
    header('Content-Type: application/json');
    $secret = getenv('PUSH_CRON_SECRET');
    if (!$secret || !hash_equals($secret, (string)($_GET['key'] ?? ''))) {
        http_response_code(403);
        echo json_encode(['error' => 'No autorizado.']);
        exit();
    }
}

$db = Database::getConnection();
$sent = push_run_scheduled($db, false);
echo json_encode(['sent' => $sent]) . "\n";
