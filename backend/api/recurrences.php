<?php
// backend/api/recurrences.php
// Gastos e ingresos fijos (renta, internet, salario). La lógica está en
// backend/lib/recurrences_logic.php; aquí solo se enruta.
require_once __DIR__ . '/cors.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/auth_helper.php';
require_once __DIR__ . '/../lib/recurrences_logic.php';

$userData = authenticate();
$userId = $userData['user_id'];
$db = Database::getConnection();
$workspace = get_active_workspace();

$method = $_SERVER['REQUEST_METHOD'];
$id = isset($_GET['id']) ? intval($_GET['id']) : null;
$input = json_decode(file_get_contents('php://input'), true);
if (!is_array($input)) $input = [];

try {
    if ($method === 'GET') {
        // Abrir la lista también registra lo que ya venció.
        rec_post_due($db, $userId, $workspace, date('Y-m-d'));
        echo json_encode(rec_list($db, $userId, $workspace));
    } elseif ($method === 'POST') {
        $newId = rec_create($db, $userId, $workspace, $input);
        $posted = rec_post_due($db, $userId, $workspace, date('Y-m-d'));
        echo json_encode(["message" => "Gasto fijo guardado.", "id" => $newId, "posted" => $posted]);
    } elseif ($method === 'PUT' && $id) {
        rec_update($db, $userId, $workspace, $id, $input);
        $posted = rec_post_due($db, $userId, $workspace, date('Y-m-d'));
        echo json_encode(["message" => "Gasto fijo actualizado.", "posted" => $posted]);
    } elseif ($method === 'DELETE' && $id) {
        rec_delete($db, $userId, $workspace, $id);
        echo json_encode(["message" => "Gasto fijo eliminado. Los movimientos ya registrados se conservan."]);
    } else {
        http_response_code(405);
        echo json_encode(["error" => "Método HTTP no permitido."]);
    }
} catch (InvalidArgumentException $e) {
    http_response_code(400);
    echo json_encode(["error" => $e->getMessage()], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    error_log("recurrences.php: " . $e->getMessage());
    http_response_code(500);
    echo json_encode(["error" => "No se pudieron procesar los gastos fijos."], JSON_UNESCAPED_UNICODE);
}
