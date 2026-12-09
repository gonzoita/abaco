<?php

use PHPUnit\Framework\TestCase;

/**
 * Cubre fa_spending_breakdown() y fa_small_expenses() (finance_analytics.php):
 * gastos por cuenta/tarjeta, comparación con el mes anterior y gastos hormiga.
 */
final class SpendingBreakdownTest extends TestCase
{
    private PDO $db;

    protected function setUp(): void
    {
        $this->db = new PDO('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->exec('CREATE TABLE categories (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT)');
        $this->db->exec('CREATE TABLE accounts (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, name TEXT, type TEXT, workspace TEXT)');
        $this->db->exec('CREATE TABLE transactions (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, account_id INTEGER, category_id INTEGER, type TEXT, amount REAL, description TEXT, date TEXT, workspace TEXT)');
        $this->db->exec("INSERT INTO categories (id, name) VALUES (1, 'Alimentación'), (2, 'Transporte')");
        $this->db->exec("INSERT INTO accounts (id, user_id, name, type, workspace) VALUES
            (1, 7, 'Visa', 'tarjeta_credito', 'personal'),
            (2, 7, 'Efectivo', 'efectivo', 'personal'),
            (3, 7, 'Caja', 'banco', 'business')");
    }

    private function tx(int $account, string $type, float $amount, string $date, ?int $cat = null, string $desc = 'x', string $ws = 'personal'): void
    {
        $this->db->prepare('INSERT INTO transactions (user_id, account_id, category_id, type, amount, description, date, workspace) VALUES (7, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$account, $cat, $type, $amount, $desc, $date, $ws]);
    }

    public function testGroupsByAccountAndComparesWithLastMonth(): void
    {
        $this->tx(1, 'egreso', 300000, '2026-11-03', 1, 'Mercado');
        $this->tx(2, 'egreso', 100000, '2026-11-04', 2, 'Taxi');
        $this->tx(1, 'egreso', 200000, '2026-10-03', 1, 'Mercado');
        $this->tx(2, 'ingreso', 2000000, '2026-11-01', null, 'Salario');
        // Ni el ahorro, ni los préstamos, ni el otro espacio cuentan
        $this->tx(2, 'egreso', 500000, '2026-11-05', null, 'Abono a meta de ahorro: Viaje');
        $this->tx(2, 'egreso', 800000, '2026-11-06', null, 'Desembolso de préstamo: Pipe');
        $this->tx(3, 'egreso', 999999, '2026-11-06', 1, 'Negocio', 'business');

        $r = fa_spending_breakdown($this->db, 7, 'personal', 2026, 11);

        $this->assertEqualsWithDelta(400000, $r['totals']['expense'], 0.01);
        $this->assertEqualsWithDelta(200000, $r['totals']['previous_expense'], 0.01);
        $this->assertSame(100.0, (float) $r['totals']['expense_change_pct']);
        $this->assertSame('octubre 2026', $r['previous_period']['label']);

        $this->assertCount(2, $r['by_account']);
        $this->assertSame('Visa', $r['by_account'][0]['name']);
        $this->assertEqualsWithDelta(300000, $r['by_account'][0]['total'], 0.01);
        $this->assertSame('tarjeta_credito', $r['by_account_type'][0]['type']);

        $food = $r['by_category'][0];
        $this->assertSame('Alimentación', $food['name']);
        $this->assertEqualsWithDelta(100000, $food['diff'], 0.01);
        $this->assertSame(50.0, (float) $food['change_pct']);
        $transport = $r['by_category'][1];
        $this->assertNull($transport['change_pct'], 'Sin gasto el mes anterior no hay porcentaje.');
    }

    public function testSmallRepeatedExpensesAreAnts(): void
    {
        $rows = [];
        for ($i = 0; $i < 10; $i++) {
            $rows[] = ['amount' => 8000, 'description' => 'Café'];
        }
        $rows[] = ['amount' => 8000, 'description' => 'Chicle'];
        $rows[] = ['amount' => 8000, 'description' => 'chicle'];
        $rows[] = ['amount' => 1500000, 'description' => 'Renta'];
        $rows[] = ['amount' => 6000, 'description' => 'GMF 4x1000 - Renta'];
        $rows[] = ['amount' => 6000, 'description' => 'GMF 4x1000 - Renta'];
        $rows[] = ['amount' => 6000, 'description' => 'GMF 4x1000 - Renta'];

        $r = fa_small_expenses($rows, 2000000);

        $this->assertSame(40000.0, $r['threshold']);
        $this->assertCount(1, $r['items'], 'Dos chicles no son hormiga y el 4x1000 no se cuenta.');
        $this->assertSame('Café', $r['items'][0]['name']);
        $this->assertSame(10, $r['items'][0]['count']);
        $this->assertSame(80000.0, $r['total']);
        $this->assertSame(4, $r['share']);
    }
}
