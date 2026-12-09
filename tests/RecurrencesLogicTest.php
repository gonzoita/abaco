<?php

use PHPUnit\Framework\TestCase;

/**
 * Cubre backend/lib/recurrences_logic.php: gastos/ingresos fijos que se
 * registran solos al llegar su fecha, sin duplicarse ni salirse del espacio.
 */
final class RecurrencesLogicTest extends TestCase
{
    private PDO $db;

    protected function setUp(): void
    {
        $this->db = new PDO('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->exec("CREATE TABLE accounts (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, name TEXT, type TEXT, balance REAL DEFAULT 0, tax_exempt INTEGER DEFAULT 0, workspace TEXT DEFAULT 'personal')");
        $this->db->exec("CREATE TABLE categories (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NULL, name TEXT, icon TEXT, color TEXT, type TEXT, is_default INTEGER DEFAULT 0, workspace TEXT DEFAULT 'personal')");
        $this->db->exec("CREATE TABLE transactions (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, account_id INTEGER, category_id INTEGER, type TEXT, amount REAL, description TEXT, date TEXT, recurrence_id INTEGER NULL, workspace TEXT DEFAULT 'personal')");
        $this->db->exec("CREATE TABLE recurrences (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, account_id INTEGER, category_id INTEGER, type TEXT DEFAULT 'egreso', amount REAL, description TEXT, frequency TEXT, start_date TEXT, next_due_date TEXT, active INTEGER DEFAULT 1, auto_post INTEGER DEFAULT 1, workspace TEXT DEFAULT 'personal')");
        $this->db->exec("INSERT INTO accounts (id, user_id, name, type, balance, tax_exempt, workspace) VALUES
            (1, 7, 'Banco', 'banco', 1000000, 1, 'personal'),
            (2, 7, 'Caja negocio', 'banco', 500000, 1, 'business'),
            (3, 7, 'Con GMF', 'banco', 100000, 0, 'personal'),
            (4, 8, 'Ajena', 'banco', 0, 1, 'personal')");
        $this->db->exec("INSERT INTO categories (id, user_id, name, type, workspace) VALUES
            (1, NULL, 'Vivienda', 'egreso', 'personal'),
            (2, NULL, 'Salario', 'ingreso', 'personal'),
            (3, NULL, 'Gastos Bancarios', 'egreso', 'personal'),
            (4, 7, 'Arriendo local', 'egreso', 'business')");
    }

    private function balance(int $id): float
    {
        return (float) $this->db->query("SELECT balance FROM accounts WHERE id = {$id}")->fetchColumn();
    }

    private function rent(array $over = []): array
    {
        return array_merge([
            'description' => 'Renta', 'amount' => 800000, 'frequency' => 'mensual',
            'start_date' => '2026-01-31', 'account_id' => 1, 'category_id' => 1,
        ], $over);
    }

    public function testMonthlyKeepsTheOriginalDayAfterAShortMonth(): void
    {
        $this->assertSame('2026-02-28', rec_next_date('2026-01-31', 'mensual', 31));
        $this->assertSame('2026-03-31', rec_next_date('2026-02-28', 'mensual', 31));
        $this->assertSame('2028-02-29', rec_next_date('2027-02-28', 'anual', 29));
        $this->assertSame('2026-01-15', rec_next_date('2026-01-01', 'quincenal'));
        $this->assertSame('2026-01-08', rec_next_date('2026-01-01', 'semanal'));
    }

    public function testDueDatesStopAtTodayAndAtTheCap(): void
    {
        $this->assertSame(['2026-01-31', '2026-02-28', '2026-03-31'], rec_due_dates('2026-01-31', 'mensual', '2026-04-15', 31));
        $this->assertCount(12, rec_due_dates('2020-01-01', 'mensual', '2026-01-01'));
        $this->assertSame([], rec_due_dates('2026-05-01', 'mensual', '2026-04-30'));
    }

    public function testPostsEveryDueMonthOnceAndMovesTheBalance(): void
    {
        rec_create($this->db, 7, 'personal', $this->rent());

        $this->assertSame(3, rec_post_due($this->db, 7, 'personal', '2026-04-15'));
        $this->assertSame(1000000 - 3 * 800000.0, $this->balance(1));

        // Volver a abrir la app el mismo día no repite nada
        $this->assertSame(0, rec_post_due($this->db, 7, 'personal', '2026-04-15'));
        $dates = $this->db->query("SELECT date FROM transactions ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame(['2026-01-31', '2026-02-28', '2026-03-31'], $dates);

        $next = $this->db->query("SELECT next_due_date FROM recurrences")->fetchColumn();
        $this->assertSame('2026-04-30', $next);
    }

    public function testIncomeAddsToTheAccount(): void
    {
        rec_create($this->db, 7, 'personal', $this->rent(['type' => 'ingreso', 'description' => 'Salario', 'category_id' => 2, 'amount' => 2000000, 'start_date' => '2026-04-01']));
        rec_post_due($this->db, 7, 'personal', '2026-04-01');
        $this->assertSame(3000000.0, $this->balance(1));
    }

    public function testAppliesTheFourPerThousandLikeAManualExpense(): void
    {
        rec_create($this->db, 7, 'personal', $this->rent(['account_id' => 3, 'amount' => 50000, 'start_date' => '2026-04-01']));
        rec_post_due($this->db, 7, 'personal', '2026-04-01');
        $this->assertSame(100000 - 50000 - 200.0, $this->balance(3));
        $tax = $this->db->query("SELECT category_id, description FROM transactions WHERE amount = 200")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(3, (int) $tax['category_id']);
        $this->assertSame('GMF 4x1000 - Renta', $tax['description']);
    }

    public function testAClaimedDateIsNotPostedTwice(): void
    {
        $id = rec_create($this->db, 7, 'personal', $this->rent(['start_date' => '2026-04-01']));
        $rec = rec_find($this->db, 7, 'personal', $id);
        $this->assertTrue(rec_post_one($this->db, $rec, '2026-04-01', '2026-04-01'));
        // Una segunda petición con la foto vieja de la recurrencia no inserta
        $this->assertFalse(rec_post_one($this->db, $rec, '2026-04-01', '2026-04-01'));
        $this->assertSame(1, (int) $this->db->query("SELECT COUNT(*) FROM transactions")->fetchColumn());
    }

    public function testPausedAndManualOnesAreNotPosted(): void
    {
        $paused = rec_create($this->db, 7, 'personal', $this->rent(['start_date' => '2026-04-01']));
        rec_update($this->db, 7, 'personal', $paused, ['active' => 0]);
        rec_create($this->db, 7, 'personal', $this->rent(['start_date' => '2026-04-01', 'auto_post' => 0]));
        $this->assertSame(0, rec_post_due($this->db, 7, 'personal', '2026-06-01'));
    }

    public function testWorkspacesStaySeparate(): void
    {
        rec_create($this->db, 7, 'business', $this->rent(['account_id' => 2, 'category_id' => 4, 'start_date' => '2026-04-01']));
        $this->assertSame(0, rec_post_due($this->db, 7, 'personal', '2026-04-01'));
        $this->assertCount(0, rec_list($this->db, 7, 'personal'));
        $this->assertSame(1, rec_post_due($this->db, 7, 'business', '2026-04-01'));
        $this->assertSame('business', $this->db->query("SELECT workspace FROM transactions")->fetchColumn());
    }

    public function testRejectsAccountsAndCategoriesFromElsewhere(): void
    {
        foreach ([['account_id' => 2], ['account_id' => 4], ['category_id' => 4]] as $bad) {
            try {
                rec_create($this->db, 7, 'personal', $this->rent($bad));
                $this->fail('Debió rechazar ' . json_encode($bad));
            } catch (InvalidArgumentException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }
    }

    public function testDeleteKeepsThePostedMovements(): void
    {
        $id = rec_create($this->db, 7, 'personal', $this->rent(['start_date' => '2026-04-01']));
        rec_post_due($this->db, 7, 'personal', '2026-04-01');
        rec_delete($this->db, 7, 'personal', $id);
        $this->assertSame(1, (int) $this->db->query("SELECT COUNT(*) FROM transactions WHERE recurrence_id IS NULL")->fetchColumn());
        $this->assertSame(0, (int) $this->db->query("SELECT COUNT(*) FROM recurrences")->fetchColumn());
    }
}
