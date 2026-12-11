<?php
// Idempotencia para lo que se registra sin conexión.
//
// El frontend guarda en cola los movimientos creados sin red y los reenvía
// al volver la conexión. Si un envío sí llegó al servidor pero la respuesta
// se perdió (la red se cayó a mitad), el reintento crearía el movimiento dos
// veces y descuadraría los saldos. Cada envío en cola lleva una referencia
// única (cabecera X-Client-Ref) y aquí se "reclama" dentro de la misma
// transacción del INSERT: la clave única de la tabla garantiza que solo un
// envío la consiga, incluso si dos llegan a la vez.

function client_ref_valid($ref)
{
    return is_string($ref) && preg_match('/^[A-Za-z0-9_-]{8,64}$/', $ref) === 1;
}

/**
 * Lee la referencia de la petición, o null si no viene o no es válida.
 */
function client_ref_from_request()
{
    $ref = $_SERVER['HTTP_X_CLIENT_REF'] ?? null;
    return client_ref_valid($ref) ? $ref : null;
}

/**
 * Intenta reclamar la referencia. Debe llamarse dentro de la transacción que
 * crea el registro. Devuelve true si es la primera vez que se ve; false si ya
 * se había usado (el registro ya existe y no hay que crearlo de nuevo).
 */
function client_ref_claim(PDO $db, $userId, $ref)
{
    try {
        $stmt = $db->prepare("INSERT INTO client_refs (user_id, client_ref, created_at) VALUES (?, ?, ?)");
        $stmt->execute([(int)$userId, $ref, date('Y-m-d H:i:s')]);
        return true;
    } catch (PDOException $e) {
        // 23000 = violación de la clave única, igual en MySQL y en SQLite.
        if ($e->getCode() === '23000' || strpos($e->getMessage(), 'UNIQUE') !== false) {
            return false;
        }
        throw $e;
    }
}

/**
 * Asocia la referencia con el registro creado, para devolverlo en un reintento.
 */
function client_ref_attach(PDO $db, $userId, $ref, $recordId)
{
    $stmt = $db->prepare("UPDATE client_refs SET record_id = ? WHERE user_id = ? AND client_ref = ?");
    $stmt->execute([(int)$recordId, (int)$userId, $ref]);
}

function client_ref_record_id(PDO $db, $userId, $ref)
{
    $stmt = $db->prepare("SELECT record_id FROM client_refs WHERE user_id = ? AND client_ref = ?");
    $stmt->execute([(int)$userId, $ref]);
    $id = $stmt->fetchColumn();
    return $id === false || $id === null ? null : (int)$id;
}
