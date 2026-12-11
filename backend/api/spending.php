<?php
// backend/api/spending.php
// Análisis de gastos del mes para Reportes: por cuenta/tarjeta, por
// categoría contra el mes anterior y gastos hormiga. El cálculo vive en
// finance_analytics.php (fa_spending_breakdown), la fuente única de cifras.
require_once __DIR__ . '/cors.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/auth_helper.php';
require_once __DIR__ . '/../lib/finance_analytics.php';

$userData = authenticate();
$userId = $userData['user_id'];
$db = Database::getConnection();

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(["error" => "Método HTTP no permitido."]);
    exit();
}

$month = isset($_GET['month']) ? intval($_GET['month']) : intval(date('n'));
$year = isset($_GET['year']) ? intval($_GET['year']) : intval(date('Y'));
if ($month < 1 || $month > 12 || $year < 2000 || $year > 2100) {
    http_response_code(400);
    echo json_encode(["error" => "Período no válido."]);
    exit();
}

try {
    echo json_encode(fa_spending_breakdown($db, $userId, get_active_workspace(), $year, $month), JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    error_log("spending.php: " . $e->getMessage());
    http_response_code(500);
    echo json_encode(["error" => "No se pudo calcular el análisis de gastos."], JSON_UNESCAPED_UNICODE);
}
