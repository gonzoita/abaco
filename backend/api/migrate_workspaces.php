<?php
// C:\laragon\www\control-finanzas\backend\api\migrate_workspaces.php
// Solo deploy.php lo invoca (por CLI, vía run_cmd) justo después de cada
// despliegue. No necesita quedar accesible por HTTP sin autenticación, así
// que se bloquea cualquier ejecución que no venga de la línea de comandos.
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(["error" => "Este script solo puede ejecutarse desde el proceso de despliegue."]);
    exit();
}

require_once __DIR__ . '/cors.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/migrations.php';
require_once __DIR__ . '/../lib/workspace_data.php';

header('Content-Type: application/json; charset=utf-8');

try {
    $db = Database::getConnection();
    ensure_migrations_table($db);

    // Para agregar un nuevo cambio de esquema en el futuro: envolverlo en
    // "if (!migration_done($db, 'nombre_unico')) { ...; mark_migration_done($db, 'nombre_unico'); }"
    // así solo corre una vez contra la base de datos, sin importar cuántas
    // veces se vuelva a ejecutar este script en despliegues futuros.
    $tables = ['transactions', 'accounts', 'categories', 'loans', 'loan_clients', 'category_budgets', 'budgets', 'savings_goals', 'reminders'];
    $migrated = [];

    // Cada bloque se registra en schema_migrations la primera vez que corre
    // con éxito, así los despliegues siguientes lo saltan por completo en vez
    // de repetir SHOW COLUMNS por cada tabla en cada deploy.
    if (!migration_done($db, 'workspace_columns_v1')) {
        foreach ($tables as $table) {
            // Verificar si la tabla existe antes de alterar
            $stmtTable = $db->query("SHOW TABLES LIKE '{$table}'");
            if ($stmtTable->fetch()) {
                // Verificar si existe la columna 'workspace'
                $stmt = $db->prepare("SHOW COLUMNS FROM {$table} LIKE 'workspace'");
                $stmt->execute();
                $columnExists = $stmt->fetch();

                if (!$columnExists) {
                    $db->exec("ALTER TABLE {$table} ADD COLUMN workspace VARCHAR(20) NOT NULL DEFAULT 'personal'");
                    $migrated[] = $table;
                }

                // Normalizar registros nulos o vacíos a 'personal'
                $db->exec("UPDATE {$table} SET workspace = 'personal' WHERE workspace IS NULL OR workspace = ''");
            }
        }
        mark_migration_done($db, 'workspace_columns_v1');
    }

    // Definir columnas adicionales requeridas por cada tabla
    $extraColumns = [
        'transactions' => [
            'tags' => "VARCHAR(255) NULL",
            'receipt_url' => "VARCHAR(255) NULL",
            'installments_total' => "INT NOT NULL DEFAULT 1",
            'installments_current' => "INT NOT NULL DEFAULT 1",
            'transfer_to_account_id' => "INT NULL"
        ],
        'accounts' => [
            'bank_name' => "VARCHAR(100) NULL",
            'account_number' => "VARCHAR(50) NULL",
            'tax_exempt' => "TINYINT(1) NOT NULL DEFAULT 0",
            'credit_limit' => "DECIMAL(15,2) NOT NULL DEFAULT 0.00",
            'billing_day' => "INT NULL",
            'due_day' => "INT NULL",
            'interest_rate' => "VARCHAR(20) NULL",
            'term_months' => "INT NULL",
            'payment_conditions' => "TEXT NULL"
        ]
    ];

    if (!migration_done($db, 'extra_columns_v1')) {
        foreach ($extraColumns as $tbl => $cols) {
            $stmtTable = $db->query("SHOW TABLES LIKE '{$tbl}'");
            if ($stmtTable->fetch()) {
                foreach ($cols as $colName => $colDef) {
                    $stmtC = $db->prepare("SHOW COLUMNS FROM {$tbl} LIKE '{$colName}'");
                    $stmtC->execute();
                    if (!$stmtC->fetch()) {
                        $db->exec("ALTER TABLE {$tbl} ADD COLUMN {$colName} {$colDef}");
                        $migrated[] = "{$tbl} ({$colName})";
                    }
                }
            }
        }
        mark_migration_done($db, 'extra_columns_v1');
    }

    // Modificar category_id para que sea NULLable en transactions
    if (!migration_done($db, 'transactions_category_id_nullable')) {
        try {
            $db->exec("ALTER TABLE transactions MODIFY category_id INT NULL DEFAULT NULL");
            $migrated[] = "transactions (category_id NULLable)";
            mark_migration_done($db, 'transactions_category_id_nullable');
        } catch (Exception $e) {}
    }

    // Asegurar existencia de la categoría por defecto 'Gastos Bancarios'
    if (!migration_done($db, 'category_gastos_bancarios')) {
        try {
            $stmtCheckG = $db->query("SELECT id FROM categories WHERE name = 'Gastos Bancarios' LIMIT 1");
            if (!$stmtCheckG->fetch()) {
                $db->exec("INSERT INTO categories (name, icon, color, type, is_default) VALUES ('Gastos Bancarios', 'fa-building-columns', '#64748b', 'egreso', 1)");
                $migrated[] = "category (Gastos Bancarios)";
            }
            mark_migration_done($db, 'category_gastos_bancarios');
        } catch (Exception $e) {}
    }

    // Verificar si existe la columna business_name en users
    if (!migration_done($db, 'users_business_name')) {
        $stmtUser = $db->prepare("SHOW COLUMNS FROM users LIKE 'business_name'");
        $stmtUser->execute();
        if (!$stmtUser->fetch()) {
            $db->exec("ALTER TABLE users ADD COLUMN business_name VARCHAR(100) NULL DEFAULT 'Mi Negocio'");
            $migrated[] = 'users (business_name)';
        }
        mark_migration_done($db, 'users_business_name');
    }

    // Verificar si existe la columna reminder_days_before en users
    if (!migration_done($db, 'users_reminder_days_before')) {
        $stmtRem = $db->prepare("SHOW COLUMNS FROM users LIKE 'reminder_days_before'");
        $stmtRem->execute();
        if (!$stmtRem->fetch()) {
            $db->exec("ALTER TABLE users ADD COLUMN reminder_days_before INT NOT NULL DEFAULT 5");
            $migrated[] = 'users (reminder_days_before)';
        }
        mark_migration_done($db, 'users_reminder_days_before');
    }

    // Verificar si existe la columna items_json en budgets
    if (!migration_done($db, 'budgets_items_json')) {
        $stmtItems = $db->prepare("SHOW COLUMNS FROM budgets LIKE 'items_json'");
        $stmtItems->execute();
        if (!$stmtItems->fetch()) {
            $db->exec("ALTER TABLE budgets ADD COLUMN items_json TEXT NULL");
            $migrated[] = 'budgets (items_json)';
        }
        mark_migration_done($db, 'budgets_items_json');
    }

    // Verificar si existe la columna last_login_at en users (para ver
    // actividad real de uso, no solo si el correo está verificado)
    if (!migration_done($db, 'users_last_login_at')) {
        $stmtLogin = $db->prepare("SHOW COLUMNS FROM users LIKE 'last_login_at'");
        $stmtLogin->execute();
        if (!$stmtLogin->fetch()) {
            $db->exec("ALTER TABLE users ADD COLUMN last_login_at DATETIME NULL");
            $migrated[] = 'users (last_login_at)';
        }
        mark_migration_done($db, 'users_last_login_at');
    }

    // Tabla de control de intentos de login fallidos (protección contra
    // fuerza bruta): 5 intentos fallidos en 15 minutos bloquea el correo
    // por 15 minutos.
    if (!migration_done($db, 'login_attempts_table')) {
        $db->exec("CREATE TABLE IF NOT EXISTS login_attempts (
            id INT AUTO_INCREMENT PRIMARY KEY,
            identifier VARCHAR(191) NOT NULL,
            attempts INT NOT NULL DEFAULT 1,
            first_attempt_at DATETIME NOT NULL,
            locked_until DATETIME NULL,
            UNIQUE KEY identifier_unique (identifier)
        ) ENGINE=InnoDB");
        $migrated[] = 'login_attempts (tabla nueva)';
        mark_migration_done($db, 'login_attempts_table');
    }

    // Tabla de overrides de prompts de IA editables desde el panel de admin
    // (ver backend/lib/ai_prompts.php). Solo guarda las filas que el admin
    // personalizó; si un prompt_key no tiene fila aquí, ai_prompt_get() usa
    // el default hardcodeado en AI_PROMPT_DEFAULTS.
    if (!migration_done($db, 'ai_prompts_table')) {
        $db->exec("CREATE TABLE IF NOT EXISTS ai_prompts (
            id INT AUTO_INCREMENT PRIMARY KEY,
            prompt_key VARCHAR(64) NOT NULL,
            prompt_text LONGTEXT NOT NULL,
            updated_by INT NULL,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY prompt_key_unique (prompt_key)
        ) ENGINE=InnoDB");
        $migrated[] = 'ai_prompts (tabla nueva)';
        mark_migration_done($db, 'ai_prompts_table');
    }

    // ---- Independencia entre los espacios Personal y Negocio ----
    // Tablas de apoyo: la bitácora de cada dato que se reasigna (para poder
    // revertirlo a mano) y la marca de que a un usuario ya se le sembraron
    // las categorías base del negocio.
    if (!migration_done($db, 'workspace_fix_tables_v1')) {
        $db->exec("CREATE TABLE IF NOT EXISTS workspace_fix_log (
            id INT AUTO_INCREMENT PRIMARY KEY,
            table_name VARCHAR(64) NOT NULL,
            row_id INT NOT NULL,
            column_name VARCHAR(64) NOT NULL,
            old_value VARCHAR(255) NULL,
            new_value VARCHAR(255) NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB");
        $db->exec("CREATE TABLE IF NOT EXISTS user_workspace_seeds (
            user_id INT NOT NULL,
            workspace VARCHAR(20) NOT NULL,
            seeded_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (user_id, workspace)
        ) ENGINE=InnoDB");
        $migrated[] = 'workspace_fix_log y user_workspace_seeds (tablas nuevas)';
        mark_migration_done($db, 'workspace_fix_tables_v1');
    }

    // Movimientos y presupuestos de un espacio que apuntan a una categoría
    // del otro pasan a la categoría equivalente de su propio espacio.
    // Idempotente: cada cambio queda en workspace_fix_log.
    if (!migration_done($db, 'categories_cross_workspace_fix_v1')) {
        $db->beginTransaction();
        try {
            $moved = ws_fix_cross_workspace_categories($db);
            $db->commit();
        } catch (Exception $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
        $migrated[] = "categorías reasignadas a su espacio: {$moved} fila(s)";
        mark_migration_done($db, 'categories_cross_workspace_fix_v1');
    }

    // Los clientes de préstamos quedaron todos como 'personal': se infiere su
    // espacio de sus préstamos (ver ws_assign_client_workspaces).
    if (!migration_done($db, 'loan_clients_workspace_v1')) {
        $hasClients = $db->query("SHOW TABLES LIKE 'loan_clients'")->fetch() && $db->query("SHOW TABLES LIKE 'loans'")->fetch();
        if ($hasClients) {
            $db->beginTransaction();
            try {
                $clients = ws_assign_client_workspaces($db);
                $db->commit();
            } catch (Exception $e) {
                if ($db->inTransaction()) $db->rollBack();
                throw $e;
            }
            $migrated[] = "clientes de préstamos: {$clients['moved']} pasaron de espacio, {$clients['split']} se dividieron";
        }
        mark_migration_done($db, 'loan_clients_workspace_v1');
    }

    // Cada préstamo recuerda de qué cuenta salió el dinero, para que los
    // cobros vuelvan a esa misma cuenta. Los préstamos anteriores quedan sin
    // cuenta (NULL): se registraron sin mover saldos y así se quedan.
    if (!migration_done($db, 'loans_account_id_v1')) {
        if ($db->query("SHOW TABLES LIKE 'loans'")->fetch()) {
            $hasCol = $db->query("SHOW COLUMNS FROM loans LIKE 'account_id'")->fetch();
            if (!$hasCol) {
                $db->exec("ALTER TABLE loans ADD COLUMN account_id INT NULL");
                $migrated[] = "loans: columna account_id";
            }
        }
        mark_migration_done($db, 'loans_account_id_v1');
    }

    // Índices compuestos para las consultas que más se repiten (todas filtran
    // por usuario + espacio y casi siempre por fecha). Sin ellos MySQL recorre
    // todos los movimientos del usuario en cada pantalla, y se nota más cuanto
    // más historial hay. Idempotente: salta lo que ya existe o no aplica, y un
    // fallo en un índice no frena el despliegue.
    if (!migration_done($db, 'performance_indexes_v1')) {
        $wanted = [
            'transactions' => ['idx_tx_user_ws_date' => ['user_id', 'workspace', 'date']],
            'accounts'     => ['idx_acc_user_ws' => ['user_id', 'workspace']],
            'categories'   => ['idx_cat_user_ws' => ['user_id', 'workspace']],
            'budgets'      => ['idx_bud_user_ws' => ['user_id', 'workspace']],
            'reminders'    => ['idx_rem_user_ws' => ['user_id', 'workspace']],
        ];
        $created = 0;
        foreach ($wanted as $table => $indexes) {
            try {
                if (!$db->query("SHOW TABLES LIKE '{$table}'")->fetch()) continue;
                $cols = array_map('strtolower', $db->query("SHOW COLUMNS FROM {$table}")->fetchAll(PDO::FETCH_COLUMN));
                $existing = array_column($db->query("SHOW INDEX FROM {$table}")->fetchAll(PDO::FETCH_ASSOC), 'Key_name');
                foreach ($indexes as $name => $indexCols) {
                    if (in_array($name, $existing, true)) continue;
                    if (array_diff($indexCols, $cols)) continue;
                    $db->exec("ALTER TABLE {$table} ADD INDEX {$name} (" . implode(', ', $indexCols) . ")");
                    $created++;
                }
            } catch (Exception $e) {
                error_log("performance_indexes_v1 ({$table}): " . $e->getMessage());
            }
        }
        $migrated[] = "índices de rendimiento: {$created} creados";
        mark_migration_done($db, 'performance_indexes_v1');
    }

    // Gastos e ingresos fijos que se registran solos (recurrences_logic.php).
    // La tabla existía sin uso: se le agrega su propio espacio (antes se
    // deducía de la categoría), el tipo y si se registra solo.
    if (!migration_done($db, 'recurrences_v2')) {
        $db->exec("CREATE TABLE IF NOT EXISTS recurrences (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            account_id INT NOT NULL,
            category_id INT NOT NULL,
            amount DECIMAL(15, 2) NOT NULL,
            description VARCHAR(255) NULL,
            frequency ENUM('diario', 'semanal', 'quincenal', 'mensual', 'anual') NOT NULL,
            start_date DATE NOT NULL,
            next_due_date DATE NOT NULL,
            active TINYINT(1) DEFAULT 1
        ) ENGINE=InnoDB");
        $recCols = array_map('strtolower', $db->query("SHOW COLUMNS FROM recurrences")->fetchAll(PDO::FETCH_COLUMN));
        $addRec = [
            'type' => "VARCHAR(10) NOT NULL DEFAULT 'egreso'",
            'auto_post' => "TINYINT(1) NOT NULL DEFAULT 1",
            'workspace' => "VARCHAR(20) NOT NULL DEFAULT 'personal'",
        ];
        foreach ($addRec as $col => $def) {
            if (!in_array($col, $recCols, true)) {
                $db->exec("ALTER TABLE recurrences ADD COLUMN {$col} {$def}");
                $migrated[] = "recurrences ({$col})";
            }
        }
        if (!in_array('workspace', $recCols, true)) {
            $db->exec("UPDATE recurrences r JOIN categories c ON c.id = r.category_id SET r.workspace = COALESCE(NULLIF(c.workspace, ''), 'personal')");
        }
        $txCols = array_map('strtolower', $db->query("SHOW COLUMNS FROM transactions")->fetchAll(PDO::FETCH_COLUMN));
        if (!in_array('recurrence_id', $txCols, true)) {
            $db->exec("ALTER TABLE transactions ADD COLUMN recurrence_id INT NULL");
            $migrated[] = "transactions (recurrence_id)";
        }
        mark_migration_done($db, 'recurrences_v2');
    }

    // Insignias ganadas (achievements.php): una vez ganada no se pierde.
    if (!migration_done($db, 'user_badges_v1')) {
        $db->exec("CREATE TABLE IF NOT EXISTS user_badges (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            workspace VARCHAR(20) NOT NULL DEFAULT 'personal',
            badge_id VARCHAR(40) NOT NULL,
            earned_at DATE NOT NULL,
            UNIQUE KEY uq_user_badge (user_id, workspace, badge_id)
        ) ENGINE=InnoDB");
        $migrated[] = "user_badges (tabla nueva)";
        mark_migration_done($db, 'user_badges_v1');
    }

    // Vacas entre amigos (lib/vacas.php): grupos compartidos entre cuentas.
    if (!migration_done($db, 'vacas_v1')) {
        $db->exec("CREATE TABLE IF NOT EXISTS vacas (
            id INT AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(80) NOT NULL,
            code VARCHAR(12) NOT NULL,
            created_by INT NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_vaca_code (code)
        ) ENGINE=InnoDB");
        $db->exec("CREATE TABLE IF NOT EXISTS vaca_members (
            id INT AUTO_INCREMENT PRIMARY KEY,
            vaca_id INT NOT NULL,
            user_id INT NULL,
            display_name VARCHAR(60) NOT NULL,
            joined_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_vaca_user (vaca_id, user_id),
            KEY idx_vaca_member_user (user_id)
        ) ENGINE=InnoDB");
        $db->exec("CREATE TABLE IF NOT EXISTS vaca_expenses (
            id INT AUTO_INCREMENT PRIMARY KEY,
            vaca_id INT NOT NULL,
            paid_by_member_id INT NOT NULL,
            amount DECIMAL(15, 2) NOT NULL,
            description VARCHAR(120) NOT NULL,
            date DATE NOT NULL,
            created_by INT NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            KEY idx_vaca_exp (vaca_id, date)
        ) ENGINE=InnoDB");
        $db->exec("CREATE TABLE IF NOT EXISTS vaca_expense_shares (
            id INT AUTO_INCREMENT PRIMARY KEY,
            expense_id INT NOT NULL,
            member_id INT NOT NULL,
            amount DECIMAL(15, 2) NOT NULL,
            KEY idx_vaca_share_exp (expense_id)
        ) ENGINE=InnoDB");
        $db->exec("CREATE TABLE IF NOT EXISTS vaca_settlements (
            id INT AUTO_INCREMENT PRIMARY KEY,
            vaca_id INT NOT NULL,
            from_member_id INT NOT NULL,
            to_member_id INT NOT NULL,
            amount DECIMAL(15, 2) NOT NULL,
            date DATE NOT NULL,
            created_by INT NOT NULL,
            KEY idx_vaca_settle (vaca_id)
        ) ENGINE=InnoDB");
        $migrated[] = "vacas (tablas nuevas)";
        mark_migration_done($db, 'vacas_v1');
    }

    // Referencias de los envíos hechos sin conexión (idempotencia: un
    // reintento no crea el movimiento dos veces). Ver lib/client_refs.php.
    if (!migration_done($db, 'client_refs_v1')) {
        $db->exec("CREATE TABLE IF NOT EXISTS client_refs (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            client_ref VARCHAR(64) NOT NULL,
            record_id INT NULL,
            created_at DATETIME NOT NULL,
            UNIQUE KEY uq_client_ref (user_id, client_ref)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        mark_migration_done($db, 'client_refs_v1');
    }

    // Fecha de última modificación de cada movimiento: la base de datos local
    // del navegador baja solo lo que cambió (lib/local_sync.php).
    if (!migration_done($db, 'transactions_updated_at_v1')) {
        $cols = $db->query("SHOW COLUMNS FROM transactions LIKE 'updated_at'")->fetchAll();
        if (empty($cols)) {
            $db->exec("ALTER TABLE transactions ADD COLUMN updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP");
            $db->exec("UPDATE transactions SET updated_at = created_at");
        }
        mark_migration_done($db, 'transactions_updated_at_v1');
    }

    // Lista de compras y comparador de precios (lib/shopping.php). Listas e
    // ítems llevan un uuid generado en el teléfono para funcionar sin red.
    if (!migration_done($db, 'shopping_v1')) {
        $db->exec("CREATE TABLE IF NOT EXISTS shopping_lists (
            id INT AUTO_INCREMENT PRIMARY KEY,
            uuid VARCHAR(64) NOT NULL,
            user_id INT NOT NULL,
            workspace VARCHAR(20) NOT NULL DEFAULT 'personal',
            name VARCHAR(60) NOT NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            UNIQUE KEY uq_shop_list (user_id, workspace, uuid)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $db->exec("CREATE TABLE IF NOT EXISTS shopping_items (
            id INT AUTO_INCREMENT PRIMARY KEY,
            uuid VARCHAR(64) NOT NULL,
            list_uuid VARCHAR(64) NOT NULL,
            user_id INT NOT NULL,
            workspace VARCHAR(20) NOT NULL DEFAULT 'personal',
            name VARCHAR(80) NOT NULL,
            product_key VARCHAR(80) NOT NULL,
            quantity DECIMAL(10,2) NOT NULL DEFAULT 1,
            unit VARCHAR(12) NULL,
            price DECIMAL(15,2) NULL,
            store VARCHAR(60) NULL,
            checked TINYINT(1) NOT NULL DEFAULT 0,
            position INT NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            UNIQUE KEY uq_shop_item (user_id, workspace, uuid),
            KEY idx_shop_item_list (user_id, workspace, list_uuid)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $db->exec("CREATE TABLE IF NOT EXISTS price_history (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            workspace VARCHAR(20) NOT NULL DEFAULT 'personal',
            product_key VARCHAR(80) NOT NULL,
            product_name VARCHAR(80) NOT NULL,
            price DECIMAL(15,2) NOT NULL,
            quantity DECIMAL(10,2) NOT NULL DEFAULT 1,
            unit VARCHAR(12) NULL,
            store VARCHAR(60) NULL,
            date DATE NOT NULL,
            created_at DATETIME NOT NULL,
            KEY idx_price_product (user_id, workspace, product_key, date)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        mark_migration_done($db, 'shopping_v1');
    }

    // Notificaciones push (lib/push.php): claves VAPID, dispositivos
    // suscritos, qué avisos quiere cada persona y registro anti-repetición.
    if (!migration_done($db, 'push_v1')) {
        $db->exec("CREATE TABLE IF NOT EXISTS push_config (
            name VARCHAR(60) PRIMARY KEY,
            value TEXT NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $db->exec("CREATE TABLE IF NOT EXISTS push_subscriptions (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            endpoint TEXT NOT NULL,
            endpoint_hash CHAR(64) NOT NULL,
            p256dh VARCHAR(120) NOT NULL,
            auth VARCHAR(60) NOT NULL,
            user_agent VARCHAR(200) NULL,
            created_at DATETIME NOT NULL,
            last_used_at DATETIME NULL,
            fail_count INT NOT NULL DEFAULT 0,
            UNIQUE KEY uq_push_endpoint (endpoint_hash),
            KEY idx_push_user (user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $db->exec("CREATE TABLE IF NOT EXISTS push_prefs (
            user_id INT PRIMARY KEY,
            prefs TEXT NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $db->exec("CREATE TABLE IF NOT EXISTS push_log (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            log_key VARCHAR(120) NOT NULL,
            sent_at DATETIME NOT NULL,
            UNIQUE KEY uq_push_log (user_id, log_key)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        mark_migration_done($db, 'push_v1');
    }

    echo json_encode([
        "success" => true,
        "message" => "Migración de espacios de trabajo (workspaces) completada con éxito.",
        "tables_updated" => $migrated
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode([
        "success" => false,
        "error" => "Error al migrar tablas para workspaces: " . $e->getMessage()
    ]);
}
