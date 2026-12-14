<?php
// backend/api/shopping.php
// Lista de compras y comparador de precios (lib/shopping.php).
// GET                                  listas con sus ítems + resumen de precios
// POST action=list       {uuid, name}  crear o renombrar una lista
// POST action=item       {uuid, list_uuid, name, quantity, unit, price, store, checked, position}
// POST action=purchased  {items[], store, date}  guarda precios y quita lo comprado
// DELETE ?list=uuid | ?item=uuid
// Todo es idempotente (por uuid o por X-Client-Ref): se puede reenviar desde
// la cola sin conexión sin duplicar nada.
require_once __DIR__ . '/cors.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/auth_helper.php';
require_once __DIR__ . '/../lib/workspace_data.php';
require_once __DIR__ . '/../lib/client_refs.php';
require_once __DIR__ . '/../lib/shopping.php';

$userData = authenticate();
$userId = $userData['user_id'];
$db = Database::getConnection();
$ws = get_active_workspace();
$method = $_SERVER['REQUEST_METHOD'];
$input = json_decode(file_get_contents('php://input'), true) ?: [];

try {
    if ($method === 'GET') {
        echo json_encode(shop_overview($db, $userId, $ws), JSON_UNESCAPED_UNICODE);
        exit();
    }

    if ($method === 'POST') {
        $action = $_GET['action'] ?? '';
        if ($action === 'list') {
            echo json_encode(shop_upsert_list($db, $userId, $ws, $input), JSON_UNESCAPED_UNICODE);
        } elseif ($action === 'item') {
            echo json_encode(shop_upsert_item($db, $userId, $ws, $input), JSON_UNESCAPED_UNICODE);
        } elseif ($action === 'purchased') {
            $ref = client_ref_from_request();
            $db->beginTransaction();
            if ($ref !== null && !client_ref_claim($db, $userId, $ref)) {
                $db->rollBack();
                echo json_encode(['message' => 'Esta compra ya estaba registrada.', 'duplicate' => true]);
                exit();
            }
            $saved = shop_record_purchase($db, $userId, $ws, (array)($input['items'] ?? []), $input['store'] ?? '', $input['date'] ?? '');
            $db->commit();
            echo json_encode(['message' => 'Compra registrada.', 'prices_saved' => $saved]);
        } else {
            http_response_code(400);
            echo json_encode(['error' => 'Acción no válida.']);
        }
        exit();
    }

    if ($method === 'DELETE') {
        if (!empty($_GET['item'])) shop_delete_item($db, $userId, $ws, $_GET['item']);
        elseif (!empty($_GET['list'])) shop_delete_list($db, $userId, $ws, $_GET['list']);
        echo json_encode(['message' => 'Eliminado.']);
        exit();
    }

    http_response_code(405);
    echo json_encode(['error' => 'Método HTTP no permitido.']);
} catch (InvalidArgumentException $e) {
    if ($db->inTransaction()) $db->rollBack();
    http_response_code(400);
    echo json_encode(['error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    error_log('shopping.php: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'No se pudo guardar la lista de compras.']);
}
