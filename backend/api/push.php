<?php
// backend/api/push.php
// Notificaciones push del usuario (lib/push.php).
// GET  ?endpoint=...                 clave pública VAPID, si este navegador está suscrito y preferencias
// POST action=subscribe   {endpoint, keys:{p256dh, auth}}
// POST action=unsubscribe {endpoint}
// POST action=prefs       {vacas, presupuesto, pagos, racha}
// POST action=test                   envía un aviso de prueba a mis dispositivos
require_once __DIR__ . '/cors.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/auth_helper.php';
require_once __DIR__ . '/../lib/push.php';

$userData = authenticate();
$userId = $userData['user_id'];
$db = Database::getConnection();
$method = $_SERVER['REQUEST_METHOD'];
$input = json_decode(file_get_contents('php://input'), true) ?: [];

try {
    if ($method === 'GET') {
        echo json_encode([
            'public_key' => push_vapid_keys($db)['public'],
            'subscribed' => !empty($_GET['endpoint']) && push_is_subscribed($db, $userId, $_GET['endpoint']),
            'prefs' => push_get_prefs($db, $userId),
        ]);
        exit();
    }
    if ($method === 'POST') {
        $action = $_GET['action'] ?? '';
        if ($action === 'subscribe') {
            push_subscribe($db, $userId, $input, $_SERVER['HTTP_USER_AGENT'] ?? '');
            echo json_encode(['message' => 'Notificaciones activadas.']);
        } elseif ($action === 'unsubscribe') {
            push_unsubscribe($db, $userId, $input['endpoint'] ?? '');
            echo json_encode(['message' => 'Notificaciones desactivadas en este dispositivo.']);
        } elseif ($action === 'prefs') {
            echo json_encode(['prefs' => push_set_prefs($db, $userId, $input)]);
        } elseif ($action === 'test') {
            $n = push_notify_user($db, $userId, 'prueba', '¡Listo! 🔔', 'Así te llegarán los avisos de Ábaco.', '/settings', 'prueba');
            if ($n === 0) {
                http_response_code(502);
                echo json_encode(['error' => 'No se pudo entregar el aviso de prueba. Vuelve a activar las notificaciones en este dispositivo.']);
            } else {
                echo json_encode(['message' => 'Aviso enviado.', 'devices' => $n]);
            }
        } else {
            http_response_code(400);
            echo json_encode(['error' => 'Acción no válida.']);
        }
        exit();
    }
    http_response_code(405);
    echo json_encode(['error' => 'Método HTTP no permitido.']);
} catch (InvalidArgumentException $e) {
    http_response_code(400);
    echo json_encode(['error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    error_log('push.php: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'No se pudo configurar las notificaciones.']);
}
