<?php
// C:\laragon\www\control-finanzas\backend\api\transactions.php
require_once __DIR__ . '/cors.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/auth_helper.php';
require_once __DIR__ . '/../lib/workspace_data.php';
require_once __DIR__ . '/../lib/recurrences_logic.php';
require_once __DIR__ . '/../lib/client_refs.php';
require_once __DIR__ . '/../lib/finance_analytics.php';
require_once __DIR__ . '/../lib/push.php';

function get_db_columns($db, $tableName) {
    static $colsCache = [];
    if (!isset($colsCache[$tableName])) {
        try {
            $stmt = $db->query("SHOW COLUMNS FROM {$tableName}");
            $cols = $stmt->fetchAll(PDO::FETCH_COLUMN);
            $colsCache[$tableName] = array_map('strtolower', $cols);
        } catch (Exception $e) {
            $colsCache[$tableName] = [];
        }
    }
    return $colsCache[$tableName];
}

function insert_tax_transaction($db, $userId, $accountId, $bankCatId, $taxAmount, $taxDesc, $date, $workspace) {
    $dataToInsert = [
        'user_id' => $userId,
        'account_id' => $accountId,
        'category_id' => $bankCatId,
        'type' => 'egreso',
        'amount' => $taxAmount,
        'description' => $taxDesc,
        'date' => $date,
        'installments_total' => 1,
        'installments_current' => 1,
        'workspace' => $workspace
    ];

    $dbCols = get_db_columns($db, 'transactions');
    $fields = [];
    $values = [];
    $placeholders = [];

    foreach ($dataToInsert as $colName => $colValue) {
        if (empty($dbCols) || in_array(strtolower($colName), $dbCols)) {
            $fields[] = $colName;
            $values[] = $colValue;
            $placeholders[] = '?';
        }
    }

    $sqlInsert = "INSERT INTO transactions (" . implode(', ', $fields) . ") VALUES (" . implode(', ', $placeholders) . ")";
    $stmtInsert = $db->prepare($sqlInsert);
    $stmtInsert->execute($values);
}

$userData = authenticate();
$userId = $userData['user_id'];
$db = Database::getConnection();

$method = $_SERVER['REQUEST_METHOD'];
$id = isset($_GET['id']) ? intval($_GET['id']) : null;

$input = json_decode(file_get_contents('php://input'), true);
if (!$input) {
    $input = $_POST;
}

$workspace = get_active_workspace();

if ($method === 'GET') {
    // Sin cron en el hosting: al abrir los movimientos se registran los
    // gastos/ingresos fijos que ya vencieron. Un fallo aquí no tumba la lista.
    if (!$id) {
        try {
            rec_post_due($db, $userId, $workspace, date('Y-m-d'));
        } catch (Throwable $e) {
            error_log("rec_post_due: " . $e->getMessage());
        }
    }
    $tWsCond = get_workspace_sql_clause('t.workspace');
    if ($id) {
        $stmt = $db->prepare("SELECT t.*, COALESCE(a.name, 'Cuenta') as account_name, c.name as category_name, c.color as category_color 
                              FROM transactions t 
                              LEFT JOIN accounts a ON t.account_id = a.id 
                              LEFT JOIN categories c ON t.category_id = c.id 
                              WHERE t.id = ? AND t.user_id = ? AND {$tWsCond}");
        $stmt->execute([$id, $userId]);
        $transaction = $stmt->fetch();
        if (!$transaction) {
            http_response_code(404);
            echo json_encode(["error" => "Transacción no encontrada."]);
            exit();
        }
        echo json_encode($transaction);
    } else {
        // Filtros opcionales
        $accountId = isset($_GET['account_id']) ? intval($_GET['account_id']) : null;
        $categoryId = isset($_GET['category_id']) ? intval($_GET['category_id']) : null;
        $type = isset($_GET['type']) ? trim($_GET['type']) : null;
        $startDate = isset($_GET['start_date']) ? trim($_GET['start_date']) : null;
        $endDate = isset($_GET['end_date']) ? trim($_GET['end_date']) : null;
        $limit = isset($_GET['limit']) ? intval($_GET['limit']) : 50;
        // Un limit de 0 o negativo generaba "LIMIT 0" (cero resultados) o un
        // error de SQL. Y sin techo, un limit enorme podía tumbar la petición.
        if ($limit <= 0) $limit = 50;
        if ($limit > 2000) $limit = 2000;
        // Los movimientos sin categoría no se pueden pedir con category_id
        // (es NULL en la base de datos), así que llevan su propia bandera.
        $uncategorized = isset($_GET['uncategorized']) && $_GET['uncategorized'] === '1';
        // Compras diferidas a cuotas (pantalla "Compras a cuotas").
        $onlyInstallments = isset($_GET['installments']) && $_GET['installments'] === '1';

        $sql = "SELECT t.*, COALESCE(a.name, 'Cuenta') as account_name, c.name as category_name, c.color as category_color, c.icon as category_icon
                FROM transactions t 
                LEFT JOIN accounts a ON t.account_id = a.id 
                LEFT JOIN categories c ON t.category_id = c.id 
                WHERE t.user_id = :user_id AND {$tWsCond}";
        
        $params = [':user_id' => $userId];

        if ($accountId) {
            $sql .= " AND t.account_id = :account_id";
            $params[':account_id'] = $accountId;
        }
        if ($uncategorized) {
            $sql .= " AND t.category_id IS NULL";
        } elseif ($categoryId) {
            $sql .= " AND t.category_id = :category_id";
            $params[':category_id'] = $categoryId;
        }
        if ($onlyInstallments) {
            $sql .= " AND t.installments_total > 1 AND t.type = 'egreso'";
        }
        if ($type) {
            $sql .= " AND t.type = :type";
            $params[':type'] = $type;
        }
        if ($startDate) {
            $sql .= " AND t.date >= :start_date";
            $params[':start_date'] = $startDate;
        }
        if ($endDate) {
            $sql .= " AND t.date <= :end_date";
            $params[':end_date'] = $endDate;
        }

        $sql .= " ORDER BY t.date DESC, t.id DESC LIMIT :limit";
        
        $stmt = $db->prepare($sql);
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        if ($accountId) $stmt->bindValue(':account_id', $accountId, PDO::PARAM_INT);
        if (!$uncategorized && $categoryId) $stmt->bindValue(':category_id', $categoryId, PDO::PARAM_INT);
        if ($type) $stmt->bindValue(':type', $type, PDO::PARAM_STR);
        if ($startDate) $stmt->bindValue(':start_date', $startDate, PDO::PARAM_STR);
        if ($endDate) $stmt->bindValue(':end_date', $endDate, PDO::PARAM_STR);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);

        $stmt->execute();
        $transactions = $stmt->fetchAll();
        echo json_encode($transactions);
    }
    exit();
}

if ($method === 'POST') {
    $accountId = intval($input['account_id'] ?? 0);
    $rawCatId = isset($input['category_id']) ? intval($input['category_id']) : 0;
    $categoryId = ($rawCatId > 0) ? $rawCatId : null;

    $type = trim((string)($input['type'] ?? '')); // ingreso, egreso, transferencia
    $amount = floatval($input['amount'] ?? 0.00);
    $description = trim((string)($input['description'] ?? ''));
    $date = trim((string)($input['date'] ?? date('Y-m-d')));
    $receiptUrl = trim((string)($input['receipt_url'] ?? ''));
    // tags puede venir como array o string
    $rawTags = $input['tags'] ?? '';
    $tags = is_array($rawTags) ? implode(', ', $rawTags) : trim((string)$rawTags);
    if (empty($tags) && !empty($description)) {
        if (preg_match_all('/#[\w\xC0-\xFF]+/u', $description, $matches)) {
            $tags = implode(', ', $matches[0]);
        }
    }
    
    // Específico para transferencias
    $rawTransDest = isset($input['transfer_to_account_id']) ? intval($input['transfer_to_account_id']) : 0;
    $transferToAccountId = ($rawTransDest > 0) ? $rawTransDest : null;
    
    // Específico para compras diferidas en cuotas (tarjetas)
    $installmentsTotal = intval($input['installments_total'] ?? 1);

    if ($accountId <= 0 || empty($type) || $amount <= 0) {
        http_response_code(400);
        echo json_encode(["error" => "Cuenta, tipo y monto mayor a cero son obligatorios."]);
        exit();
    }

    // Envío reintentado desde la cola sin conexión: si ya se registró, se
    // responde con el movimiento existente en vez de crearlo otra vez.
    $clientRef = client_ref_from_request();

    try {
        $db->beginTransaction();

        if ($clientRef !== null && !client_ref_claim($db, $userId, $clientRef)) {
            $db->rollBack();
            echo json_encode([
                "message" => "Este movimiento ya estaba registrado.",
                "transaction_id" => client_ref_record_id($db, $userId, $clientRef),
                "duplicate" => true
            ]);
            exit();
        }

        // Validar que la cuenta origen pertenezca al usuario
        // Usamos SELECT * para evitar fallos si tax_exempt aún no existe en la BD
        $stmtAcc = $db->prepare("SELECT * FROM accounts WHERE id = ? AND user_id = ?");
        $stmtAcc->execute([$accountId, $userId]);
        $accountSource = $stmtAcc->fetch();
        if (!$accountSource) {
            throw new Exception("Cuenta de origen no válida o inexistente.");
        }

        // Si es transferencia, validar la cuenta destino
        if ($type === 'transferencia') {
            if (!$transferToAccountId) {
                throw new Exception("Debe especificar la cuenta destino de la transferencia.");
            }
            $stmtDest = $db->prepare("SELECT balance FROM accounts WHERE id = ? AND user_id = ?");
            $stmtDest->execute([$transferToAccountId, $userId]);
            if (!$stmtDest->fetch()) {
                throw new Exception("Cuenta destino no válida o inexistente.");
            }
        }

        // Insertar dinámicamente según las columnas reales existentes en la base de datos
        $dataToInsert = [
            'user_id' => $userId,
            'account_id' => $accountId,
            'category_id' => $categoryId,
            'type' => $type,
            'amount' => $amount,
            'description' => $description,
            'tags' => $tags ?: null,
            'date' => $date,
            'receipt_url' => $receiptUrl ?: null,
            'installments_total' => $installmentsTotal,
            'installments_current' => 1,
            'transfer_to_account_id' => $transferToAccountId,
            'workspace' => $workspace
        ];

        $dbCols = get_db_columns($db, 'transactions');
        $fields = [];
        $values = [];
        $placeholders = [];

        foreach ($dataToInsert as $colName => $colValue) {
            if (empty($dbCols) || in_array(strtolower($colName), $dbCols)) {
                $fields[] = $colName;
                $values[] = $colValue;
                $placeholders[] = '?';
            }
        }

        $sqlInsert = "INSERT INTO transactions (" . implode(', ', $fields) . ") VALUES (" . implode(', ', $placeholders) . ")";
        $stmtInsert = $db->prepare($sqlInsert);
        $stmtInsert->execute($values);
        $newTransactionId = $db->lastInsertId();

        // Actualizar los saldos de las cuentas involucradas
        if ($type === 'ingreso') {
            $stmtUpdateBalance = $db->prepare("UPDATE accounts SET balance = balance + ? WHERE id = ?");
            $stmtUpdateBalance->execute([$amount, $accountId]);
        } elseif ($type === 'egreso') {
            $stmtUpdateBalance = $db->prepare("UPDATE accounts SET balance = balance - ? WHERE id = ?");
            $stmtUpdateBalance->execute([$amount, $accountId]);
        } elseif ($type === 'transferencia') {
            // Restar de origen
            $stmtUpdateBalanceSrc = $db->prepare("UPDATE accounts SET balance = balance - ? WHERE id = ?");
            $stmtUpdateBalanceSrc->execute([$amount, $accountId]);
            // Sumar a destino
            $stmtUpdateBalanceDst = $db->prepare("UPDATE accounts SET balance = balance + ? WHERE id = ?");
            $stmtUpdateBalanceDst->execute([$amount, $transferToAccountId]);
        }

        // --- CÁLCULO E INSERCIÓN DEL IMPUESTO 4x1000 (GMF) ---
        // Si no está exenta (tax_exempt = 0) y es un egreso o transferencia
        if (intval($accountSource['tax_exempt'] ?? 0) == 0 && ($type === 'egreso' || $type === 'transferencia')) {
            $taxAmount = $amount * 0.004; // 0.4%
            if ($taxAmount > 0) {
                // Buscar la categoría "Gastos Bancarios"
                $bankCatId = ws_bank_fees_category_id($db, $userId, $workspace);

                // Insertar transacción de impuesto de forma dinámica y segura
                $taxDesc = "GMF 4x1000 - " . (empty($description) ? "Impuesto Financiero" : $description);
                insert_tax_transaction($db, $userId, $accountId, $bankCatId, $taxAmount, $taxDesc, $date, $workspace);

                // Descontar de la cuenta
                $stmtUpdateTaxBalance = $db->prepare("UPDATE accounts SET balance = balance - ? WHERE id = ?");
                $stmtUpdateTaxBalance->execute([$taxAmount, $accountId]);
            }
        }

        if ($clientRef !== null) {
            client_ref_attach($db, $userId, $clientRef, $newTransactionId);
        }

        $db->commit();

        echo json_encode([
            "message" => "Transacción agregada y saldos actualizados.",
            "transaction_id" => $newTransactionId
        ]);

        // Aviso si este gasto hizo cruzar el 80 % o el 100 % del presupuesto
        // (después de responder, para no demorar el registro).
        if ($type === 'egreso') {
            push_defer(function () use ($db, $userId, $workspace, $categoryId, $amount, $date) {
                push_budget_after_expense($db, $userId, $workspace, $categoryId, $amount, $date);
            });
        }

    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        http_response_code(500);
        echo json_encode(["error" => "Error al agregar la transacción: " . $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit();
}

if ($method === 'PUT') {
    if (!$id) {
        http_response_code(400);
        echo json_encode(["error" => "Falta especificar el ID de la transacción."]);
        exit();
    }

    try {
        $db->beginTransaction();

        // 1. Obtener la transacción original
        $stmtOld = $db->prepare("SELECT * FROM transactions WHERE id = ? AND user_id = ?");
        $stmtOld->execute([$id, $userId]);
        $oldTx = $stmtOld->fetch();
        if (!$oldTx) {
            $db->rollBack();
            http_response_code(404);
            echo json_encode(["error" => "Transacción original no encontrada o sin permisos."], JSON_UNESCAPED_UNICODE);
            exit();
        }

        // Obtener datos de la cuenta origen original (SELECT * para tolerar columnas variables)
        $stmtOldAcc = $db->prepare("SELECT * FROM accounts WHERE id = ?");
        $stmtOldAcc->execute([$oldTx['account_id']]);
        $oldAcc = $stmtOldAcc->fetch();
        $oldTaxExempt = $oldAcc ? intval($oldAcc['tax_exempt'] ?? 0) : 0;

        // 2. REVERSIÓN: Deshacer impacto de saldo de la transacción original
        $oldAmount = floatval($oldTx['amount']);
        $oldAccountId = intval($oldTx['account_id']);
        $oldType = $oldTx['type'];
        $oldTransferToAccountId = $oldTx['transfer_to_account_id'];

        if ($oldType === 'ingreso') {
            $stmtRevert = $db->prepare("UPDATE accounts SET balance = balance - ? WHERE id = ?");
            $stmtRevert->execute([$oldAmount, $oldAccountId]);
        } elseif ($oldType === 'egreso') {
            $stmtRevert = $db->prepare("UPDATE accounts SET balance = balance + ? WHERE id = ?");
            $stmtRevert->execute([$oldAmount, $oldAccountId]);
        } elseif ($oldType === 'transferencia') {
            // Revertir origen (sumar)
            $stmtRevertSrc = $db->prepare("UPDATE accounts SET balance = balance + ? WHERE id = ?");
            $stmtRevertSrc->execute([$oldAmount, $oldAccountId]);
            // Revertir destino (restar)
            $stmtRevertDst = $db->prepare("UPDATE accounts SET balance = balance - ? WHERE id = ?");
            $stmtRevertDst->execute([$oldAmount, $oldTransferToAccountId]);
        }

        // Eliminar cobro del 4x1000 original si existió
        if ($oldTaxExempt == 0 && ($oldType === 'egreso' || $oldType === 'transferencia')) {
            $oldTaxAmount = $oldAmount * 0.004;
            if ($oldTaxAmount > 0) {
                $oldTaxDesc = "GMF 4x1000 - " . (empty($oldTx['description']) ? "Impuesto Financiero" : $oldTx['description']);
                // Eliminar la transacción de impuesto
                $stmtDelTax = $db->prepare("DELETE FROM transactions WHERE user_id = ? AND account_id = ? AND type = 'egreso' AND description = ? AND date = ?");
                $stmtDelTax->execute([$userId, $oldAccountId, $oldTaxDesc, $oldTx['date']]);
                
                // Devolver el valor del impuesto a la cuenta
                $stmtRefundTax = $db->prepare("UPDATE accounts SET balance = balance + ? WHERE id = ?");
                $stmtRefundTax->execute([$oldTaxAmount, $oldAccountId]);
            }
        }

        // 3. ACTUALIZACIÓN: Leer nuevos valores y actualizar la transacción
        $accountId = intval($input['account_id'] ?? 0);
        $rawCatId = isset($input['category_id']) ? intval($input['category_id']) : 0;
        $categoryId = ($rawCatId > 0) ? $rawCatId : null;

        $type = trim((string)($input['type'] ?? ''));
        $amount = floatval($input['amount'] ?? 0.00);
        $description = trim((string)($input['description'] ?? ''));
        $date = trim((string)($input['date'] ?? ''));
        $installmentsTotal = isset($input['installments_total']) ? intval($input['installments_total']) : 1;
        $rawTransDest = isset($input['transfer_to_account_id']) ? intval($input['transfer_to_account_id']) : 0;
        $transferToAccountId = ($rawTransDest > 0) ? $rawTransDest : null;
        $rawReceipt = $input['receipt_url'] ?? null;
        $receiptUrl = $rawReceipt !== null ? trim((string)$rawReceipt) : null;

        if ($accountId <= 0 || empty($type) || $amount <= 0 || empty($date)) {
            throw new Exception("Cuenta, tipo, fecha y monto mayor a cero son obligatorios.");
        }

        // Cargar datos de la nueva cuenta (SELECT * para tolerar columnas variables)
        $stmtNewAcc = $db->prepare("SELECT * FROM accounts WHERE id = ? AND user_id = ?");
        $stmtNewAcc->execute([$accountId, $userId]);
        $newAcc = $stmtNewAcc->fetch();
        if (!$newAcc) {
            throw new Exception("Cuenta de origen nueva no válida o inexistente.");
        }

        // Validar destino de transferencia si aplica
        if ($type === 'transferencia') {
            if (!$transferToAccountId) {
                throw new Exception("Debe especificar la cuenta destino de la transferencia.");
            }
            $stmtDest = $db->prepare("SELECT balance FROM accounts WHERE id = ? AND user_id = ?");
            $stmtDest->execute([$transferToAccountId, $userId]);
            if (!$stmtDest->fetch()) {
                throw new Exception("Cuenta destino no válida o inexistente.");
            }
        }

        // Actualizar registro original dinámicamente según las columnas reales
        $dataToUpdate = [
            'account_id' => $accountId,
            'category_id' => $categoryId,
            'type' => $type,
            'amount' => $amount,
            'description' => $description,
            'date' => $date,
            'receipt_url' => $receiptUrl ?: null,
            'installments_total' => $installmentsTotal,
            'transfer_to_account_id' => $transferToAccountId
        ];

        $dbCols = get_db_columns($db, 'transactions');
        $setClauses = [];
        $updateValues = [];

        foreach ($dataToUpdate as $colName => $colValue) {
            if (empty($dbCols) || in_array(strtolower($colName), $dbCols)) {
                $setClauses[] = "{$colName} = ?";
                $updateValues[] = $colValue;
            }
        }

        $updateValues[] = $id;
        $updateValues[] = $userId;

        $sqlUpdate = "UPDATE transactions SET " . implode(', ', $setClauses) . " WHERE id = ? AND user_id = ?";
        $stmtUpdate = $db->prepare($sqlUpdate);
        $stmtUpdate->execute($updateValues);

        // 4. APLICACIÓN: Aplicar nuevos impactos de saldo
        if ($type === 'ingreso') {
            $stmtUpdateBalance = $db->prepare("UPDATE accounts SET balance = balance + ? WHERE id = ?");
            $stmtUpdateBalance->execute([$amount, $accountId]);
        } elseif ($type === 'egreso') {
            $stmtUpdateBalance = $db->prepare("UPDATE accounts SET balance = balance - ? WHERE id = ?");
            $stmtUpdateBalance->execute([$amount, $accountId]);
        } elseif ($type === 'transferencia') {
            // Restar de origen
            $stmtUpdateBalanceSrc = $db->prepare("UPDATE accounts SET balance = balance - ? WHERE id = ?");
            $stmtUpdateBalanceSrc->execute([$amount, $accountId]);
            // Sumar a destino
            $stmtUpdateBalanceDst = $db->prepare("UPDATE accounts SET balance = balance + ? WHERE id = ?");
            $stmtUpdateBalanceDst->execute([$amount, $transferToAccountId]);
        }

        // Calcular e insertar nuevo impuesto 4x1000 si aplica
        if (intval($newAcc['tax_exempt'] ?? 0) == 0 && ($type === 'egreso' || $type === 'transferencia')) {
            $taxAmount = $amount * 0.004;
            if ($taxAmount > 0) {
                $bankCatId = ws_bank_fees_category_id($db, $userId, $workspace);

                $taxDesc = "GMF 4x1000 - " . (empty($description) ? "Impuesto Financiero" : $description);
                insert_tax_transaction($db, $userId, $accountId, $bankCatId, $taxAmount, $taxDesc, $date, $workspace);

                $stmtUpdateTaxBalance = $db->prepare("UPDATE accounts SET balance = balance - ? WHERE id = ?");
                $stmtUpdateTaxBalance->execute([$taxAmount, $accountId]);
            }
        }

        $db->commit();
        echo json_encode(["message" => "Transacción actualizada y saldos recalculados con éxito."]);

    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        http_response_code(500);
        echo json_encode(["error" => "Error al actualizar la transacción: " . $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit();
}

if ($method === 'DELETE') {
    if (!$id) {
        http_response_code(400);
        echo json_encode(["error" => "Falta especificar el ID de la transacción."]);
        exit();
    }

    try {
        $db->beginTransaction();

        // Obtener datos de la transacción antes de eliminarla para revertir saldos
        $stmtTx = $db->prepare("SELECT * FROM transactions WHERE id = ? AND user_id = ?");
        $stmtTx->execute([$id, $userId]);
        $tx = $stmtTx->fetch();

        if (!$tx) {
            // 404 y no 500: un borrado repetido (p. ej. desde la cola sin
            // conexión) sabe así que el movimiento ya no existe.
            $db->rollBack();
            http_response_code(404);
            echo json_encode(["error" => "Transacción no encontrada o sin permisos."], JSON_UNESCAPED_UNICODE);
            exit();
        }

        $amount = $tx['amount'];
        $accountId = $tx['account_id'];
        $type = $tx['type'];
        $transferToAccountId = $tx['transfer_to_account_id'];

        // Revertir saldos de cuentas
        if ($type === 'ingreso') {
            $stmtRevert = $db->prepare("UPDATE accounts SET balance = balance - ? WHERE id = ?");
            $stmtRevert->execute([$amount, $accountId]);
        } elseif ($type === 'egreso') {
            $stmtRevert = $db->prepare("UPDATE accounts SET balance = balance + ? WHERE id = ?");
            $stmtRevert->execute([$amount, $accountId]);
        } elseif ($type === 'transferencia') {
            // Revertir origen (sumarle lo restado)
            $stmtRevertSrc = $db->prepare("UPDATE accounts SET balance = balance + ? WHERE id = ?");
            $stmtRevertSrc->execute([$amount, $accountId]);
            // Revertir destino (restarle lo sumado)
            $stmtRevertDst = $db->prepare("UPDATE accounts SET balance = balance - ? WHERE id = ?");
            $stmtRevertDst->execute([$amount, $transferToAccountId]);
        }

        // Eliminar la transacción
        $stmtDel = $db->prepare("DELETE FROM transactions WHERE id = ?");
        $stmtDel->execute([$id]);

        $db->commit();
        echo json_encode(["message" => "Transacción eliminada y saldos revertidos con éxito."]);

    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        http_response_code(500);
        echo json_encode(["error" => "Error al eliminar la transacción: " . $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit();
}

http_response_code(405);
echo json_encode(["error" => "Método HTTP no permitido."]);
