<?php
// backend/api/achievements.php
// Racha, insignias y retos del mes del espacio activo (lib/achievements.php).
require_once __DIR__ . '/cors.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/auth_helper.php';
require_once __DIR__ . '/../lib/achievements.php';

$userData = authenticate();
$db = Database::getConnection();

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(["error" => "Método HTTP no permitido."]);
    exit();
}

try {
    echo json_encode(ach_summary($db, $userData['user_id'], get_active_workspace(), date('Y-m-d')), JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    error_log("achievements.php: " . $e->getMessage());
    http_response_code(500);
    echo json_encode(["error" => "No se pudieron calcular tus logros."], JSON_UNESCAPED_UNICODE);
}
