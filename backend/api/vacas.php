<?php
// backend/api/vacas.php
// Vacas entre amigos. Una vaca no es de un espacio (Personal / Negocio) sino
// de las personas que están en ella: el acceso lo decide lib/vacas.php
// (vaca_require_member), no get_workspace_sql_clause().
//
// GET                         -> mis vacas con mi saldo
// GET  ?id=N                  -> detalle (miembros, gastos, pagos, plan)
// GET  ?code=XXXX             -> vista previa de una invitación
// POST action=create          {name, guests[]}
// POST action=join            {code, claim_member_id?}
// POST action=guest   ?id=N   {name}
// POST action=expense ?id=N   {description, amount, paid_by, split_among[], date}
// POST action=settle  ?id=N   {from, to, amount}
// DELETE ?id=N[&expense_id=M|&settlement_id=M]
require_once __DIR__ . '/cors.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/auth_helper.php';
require_once __DIR__ . '/../lib/vacas.php';
require_once __DIR__ . '/../lib/finance_analytics.php';
require_once __DIR__ . '/../lib/push.php';

// Avisa a los demás miembros de la vaca, después de responder.
// Avisa a los demás miembros con cuenta. Todo (consultas incluidas) corre
// después de responder: un fallo aquí nunca afecta la respuesta.
// $makeBody recibe una función $name(memberId) y el nombre de quien actúa.
function vacas_push($db, $vacaId, $actorId, callable $makeBody)
{
    push_defer(function () use ($db, $vacaId, $actorId, $makeBody) {
        $name = function ($memberId) use ($db, $vacaId) {
            $stmt = $db->prepare("SELECT display_name FROM vaca_members WHERE id = ? AND vaca_id = ?");
            $stmt->execute([(int)$memberId, (int)$vacaId]);
            return (string)$stmt->fetchColumn();
        };
        $stmt = $db->prepare("SELECT display_name FROM vaca_members WHERE vaca_id = ? AND user_id = ?");
        $stmt->execute([(int)$vacaId, (int)$actorId]);
        $actor = (string)$stmt->fetchColumn() ?: 'Alguien';
        $stmt = $db->prepare("SELECT name FROM vacas WHERE id = ?");
        $stmt->execute([(int)$vacaId]);
        push_vaca_event($db, $vacaId, $actorId, 'Vaca: ' . (string)$stmt->fetchColumn(), $makeBody($name, $actor));
    });
}

$userData = authenticate();
$userId = (int) $userData['user_id'];
$userName = (string) ($userData['name'] ?? '');
$db = Database::getConnection();

$method = $_SERVER['REQUEST_METHOD'];
$id = isset($_GET['id']) ? intval($_GET['id']) : 0;
$action = $_GET['action'] ?? '';
$input = json_decode(file_get_contents('php://input'), true);
if (!is_array($input)) $input = [];

try {
    if ($method === 'GET') {
        if (!empty($_GET['code'])) {
            echo json_encode(vaca_preview($db, $_GET['code'], $userId), JSON_UNESCAPED_UNICODE);
        } elseif ($id) {
            echo json_encode(vaca_detail($db, $id, $userId), JSON_UNESCAPED_UNICODE);
        } else {
            echo json_encode(vaca_list($db, $userId), JSON_UNESCAPED_UNICODE);
        }
    } elseif ($method === 'POST') {
        switch ($action) {
            case 'create':
                $res = vaca_create($db, $userId, $userName, $input['name'] ?? '', (array) ($input['guests'] ?? []));
                echo json_encode(["message" => "Vaca creada.", "id" => $res['id'], "code" => $res['code']]);
                break;
            case 'join':
                $claim = !empty($input['claim_member_id']) ? intval($input['claim_member_id']) : null;
                $vacaId = vaca_join($db, $input['code'] ?? '', $userId, $userName, $claim);
                echo json_encode(["message" => "¡Te uniste a la vaca!", "id" => $vacaId], JSON_UNESCAPED_UNICODE);
                vacas_push($db, $vacaId, $userId, fn($name, $actor) => "{$actor} se unió a la vaca.");
                break;
            case 'guest':
                vaca_require_member($db, $id, $userId);
                vaca_add_guest($db, $id, $input['name'] ?? '');
                vaca_touch($db, $id);
                echo json_encode(["message" => "Amigo agregado."]);
                break;
            case 'expense':
                $expenseId = vaca_add_expense($db, $id, $userId, $input);
                echo json_encode(["message" => "Gasto agregado.", "id" => $expenseId]);
                vacas_push($db, $id, $userId, function ($name, $actor) use ($input) {
                    $payer = $name(intval($input['paid_by'] ?? 0));
                    return sprintf('%s anotó "%s" por %s%s.', $actor,
                        mb_substr(trim((string)($input['description'] ?? '')) ?: 'un gasto', 0, 60), fa_money(floatval($input['amount'] ?? 0)),
                        $payer && $payer !== $actor ? " (pagó {$payer})" : '');
                });
                break;
            case 'settle':
                vaca_add_settlement($db, $id, $userId, intval($input['from'] ?? 0), intval($input['to'] ?? 0), $input['amount'] ?? 0);
                echo json_encode(["message" => "Pago registrado."]);
                vacas_push($db, $id, $userId, fn($name, $actor) => sprintf('%s le pagó %s a %s.', $name(intval($input['from'] ?? 0)),
                    fa_money(floatval($input['amount'] ?? 0)), $name(intval($input['to'] ?? 0))));
                break;
            default:
                http_response_code(400);
                echo json_encode(["error" => "Acción no válida."]);
        }
    } elseif ($method === 'DELETE' && $id) {
        if (!empty($_GET['expense_id'])) {
            vaca_delete_expense($db, $id, $userId, intval($_GET['expense_id']));
            echo json_encode(["message" => "Gasto eliminado."]);
        } elseif (!empty($_GET['settlement_id'])) {
            vaca_delete_settlement($db, $id, $userId, intval($_GET['settlement_id']));
            echo json_encode(["message" => "Pago eliminado."]);
        } else {
            vaca_delete($db, $id, $userId);
            echo json_encode(["message" => "Vaca eliminada."]);
        }
    } else {
        http_response_code(405);
        echo json_encode(["error" => "Método HTTP no permitido."]);
    }
} catch (InvalidArgumentException $e) {
    http_response_code(400);
    echo json_encode(["error" => $e->getMessage()], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    error_log("vacas.php: " . $e->getMessage());
    http_response_code(500);
    echo json_encode(["error" => "No se pudo procesar la vaca."], JSON_UNESCAPED_UNICODE);
}
