<?php
// tests/bootstrap.php
// Carga solo las piezas de lógica pura del backend (sin ejecutar los
// endpoints, que hacen authenticate()/exit() al incluirse). Ninguna de
// estas dependencias abre una conexión real a MySQL al incluirse.

require_once __DIR__ . '/../backend/config/jwt.php';
require_once __DIR__ . '/../backend/config/database.php';
require_once __DIR__ . '/../backend/config/migrations.php';
require_once __DIR__ . '/../backend/api/auth_helper.php';
require_once __DIR__ . '/../backend/lib/import_insert_row.php';
require_once __DIR__ . '/../backend/lib/savings_logic.php';
require_once __DIR__ . '/../backend/lib/budgets_logic.php';
require_once __DIR__ . '/../backend/lib/gemini_response.php';
require_once __DIR__ . '/../backend/lib/session_refresh.php';
require_once __DIR__ . '/../backend/lib/ai_prompts.php';
require_once __DIR__ . '/../backend/lib/ai_providers.php';
require_once __DIR__ . '/../backend/lib/workspace_data.php';
require_once __DIR__ . '/../backend/lib/backup_logic.php';
require_once __DIR__ . '/../backend/lib/finance_analytics.php';
require_once __DIR__ . '/../backend/lib/loans_cash.php';
require_once __DIR__ . '/../backend/lib/recurrences_logic.php';
require_once __DIR__ . '/../backend/lib/achievements.php';
require_once __DIR__ . '/../backend/lib/vacas.php';
require_once __DIR__ . '/../backend/lib/client_refs.php';
require_once __DIR__ . '/../backend/lib/local_sync.php';
require_once __DIR__ . '/../backend/lib/shopping.php';
require_once __DIR__ . '/../backend/lib/push.php';
