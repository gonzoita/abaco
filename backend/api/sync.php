<?php
// backend/api/sync.php
// Cambios para la base de datos local del navegador (lib/local_sync.php).
// GET ?since=YYYY-MM-DD HH:MM:SS  (sin since = copia completa del espacio)
require_once __DIR__ . '/cors.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/auth_helper.php';
require_once __DIR__ . '/../lib/workspace_data.php';
require_once __DIR__ . '/../lib/recurrences_logic.php';
require_once __DIR__ . '/../lib/local_sync.php';
require_once __DIR__ . '/../lib/achievements.php';
require_once __DIR__ . '/../lib/push.php';

$userData = authenticate();
$userId = $userData['user_id'];
$db = Database::getConnection();

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(["error" => "Método HTTP no permitido."]);
    exit();
}

$workspace = get_active_workspace();

// Igual que al listar movimientos: primero se registran los fijos vencidos,
// para que la copia local no quede sin ellos.
try {
    rec_post_due($db, $userId, $workspace, date('Y-m-d'));
} catch (Throwable $e) {
    error_log("sync.php rec_post_due: " . $e->getMessage());
}

try {
    echo json_encode(sync_snapshot($db, $userId, $workspace, $_GET['since'] ?? null), JSON_UNESCAPED_UNICODE);
    // Sin cron en el hosting: las visitas a la app revisan (como mucho cada
    // 30 min y después de responder) los avisos de pagos y de racha de todos.
    push_defer(function () use ($db) { push_run_scheduled($db); });
} catch (Throwable $e) {
    error_log("sync.php: " . $e->getMessage());
    http_response_code(500);
    echo json_encode(["error" => "No se pudo sincronizar."]);
}
