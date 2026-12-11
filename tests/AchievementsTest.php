<?php

use PHPUnit\Framework\TestCase;

/**
 * Cubre backend/lib/achievements.php: racha diaria, insignias (que no se
 * pierden una vez ganadas) y retos del mes.
 */
final class AchievementsTest extends TestCase
{
    private PDO $db;

    protected function setUp(): void
    {
        $this->db = new PDO('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->exec('CREATE TABLE categories (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT)');
        $this->db->exec('CREATE TABLE transactions (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, account_id INTEGER, category_id INTEGER, type TEXT, amount REAL, description TEXT, date TEXT, recurrence_id INTEGER NULL, workspace TEXT)');
        $this->db->exec('CREATE TABLE budgets (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, category_id INTEGER, amount REAL, month INTEGER, year INTEGER, workspace TEXT)');
        $this->db->exec('CREATE TABLE savings_goals (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, name TEXT, target_amount REAL, current_amount REAL, target_date TEXT, workspace TEXT)');
        $this->db->exec('CREATE TABLE user_badges (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, workspace TEXT, badge_id TEXT, earned_at TEXT)');
    }

    private function tx(string $date, string $type = 'egreso', float $amount = 1000, string $desc = 'x', ?int $rec = null, string $ws = 'personal'): void
    {
        $this->db->prepare('INSERT INTO transactions (user_id, account_id, type, amount, description, date, recurrence_id, workspace) VALUES (7, 1, ?, ?, ?, ?, ?, ?)')
            ->execute([$type, $amount, $desc, $date, $rec, $ws]);
    }

    public function testStreakCountsConsecutiveDaysEndingTodayOrYesterday(): void
    {
        $dates = ['2026-12-05', '2026-12-06', '2026-12-07', '2026-12-09', '2026-12-10', '2026-12-10'];
        $s = ach_daily_streak($dates, '2026-12-10');
        $this->assertSame(2, $s['current']);
        $this->assertSame(3, $s['best']);
        $this->assertTrue($s['logged_today']);

        // Ayer cuenta: hoy aún hay tiempo de registrar
        $this->assertSame(2, ach_daily_streak($dates, '2026-12-11')['current']);
        // Dos días sin registrar: la racha se rompió
        $this->assertSame(0, ach_daily_streak($dates, '2026-12-12')['current']);
        $this->assertSame(0, ach_daily_streak([], '2026-12-12')['best']);
    }

    public function testStreakCrossesMonthBoundaries(): void
    {
        $s = ach_daily_streak(['2026-11-29', '2026-11-30', '2026-12-01'], '2026-12-01');
        $this->assertSame(3, $s['current']);
    }

    public function testAutomaticMovementsDoNotBuildTheHabit(): void
    {
        $this->tx('2026-12-09');
        $this->tx('2026-12-10', 'egreso', 1500000, 'Renta', 3);   // fijo automático
        $this->tx('2026-12-10', 'egreso', 6000, 'GMF 4x1000 - Renta'); // impuesto automático
        $s = ach_collect_stats($this->db, 7, 'personal', '2026-12-10');
        $this->assertSame(1, $s['tx_count']);
        $this->assertSame(1, $s['current_streak'], 'Ayer sí registró, hoy solo hubo automáticos.');
    }

    public function testBadgesAreEarnedOnceAndKept(): void
    {
        for ($d = 1; $d <= 7; $d++) {
            $this->tx(sprintf('2026-12-%02d', $d));
        }
        $first = ach_summary($this->db, 7, 'personal', '2026-12-07');
        $byId = array_column($first['badges'], null, 'id');
        $this->assertTrue($byId['primer_paso']['earned']);
        $this->assertTrue($byId['constante']['earned']);
        $this->assertFalse($byId['imparable']['earned']);
        $this->assertEqualsWithDelta(7 / 30, $byId['imparable']['progress'], 0.001);
        $this->assertContains('constante', $first['new_badges']);

        // Aunque se borren los movimientos, la insignia ganada se queda
        $this->db->exec('DELETE FROM transactions');
        $again = ach_summary($this->db, 7, 'personal', '2026-12-20');
        $byId = array_column($again['badges'], null, 'id');
        $this->assertTrue($byId['constante']['earned']);
        $this->assertSame('2026-12-07', $byId['constante']['earned_at']);
        $this->assertSame([], $again['new_badges']);
    }

    public function testBadgesBelongToTheirWorkspace(): void
    {
        $this->tx('2026-12-07', 'egreso', 1000, 'x', null, 'business');
        ach_summary($this->db, 7, 'business', '2026-12-07');
        $personal = ach_summary($this->db, 7, 'personal', '2026-12-07');
        $this->assertSame(0, $personal['earned_count']);
    }

    public function testChallenges(): void
    {
        $base = [
            'day' => 10, 'days_in_month' => 31, 'days_logged_month' => 8, 'logged_today' => true,
            'income' => 3000000, 'expense' => 900000, 'projected_expense' => 2500000, 'prev_expense' => 2800000,
            'goal_contributions' => 0, 'active_goals' => 1, 'budget_categories' => 3, 'budget_categories_over' => 1,
        ];
        $c = array_column(ach_challenges($base), null, 'id');

        $this->assertSame('en_curso', $c['registra_20']['status']);
        $this->assertTrue($c['registra_20']['on_track']);
        $this->assertSame('en_curso', $c['menos_que_antes']['status']);
        $this->assertTrue($c['menos_que_antes']['on_track']);
        $this->assertTrue($c['ahorra_10']['on_track']); // (3.0 - 2.5) / 3.0 = 16%
        $this->assertSame('en_curso', $c['abona_meta']['status']);
        $this->assertSame('fallido', $c['sin_rojos']['status']);

        // Ya no le alcanzan los días para registrar 20
        $late = array_column(ach_challenges(array_merge($base, ['day' => 28, 'days_logged_month' => 10])), null, 'id');
        $this->assertSame('fallido', $late['registra_20']['status']);

        // Gastó más que el mes pasado: reto perdido
        $over = array_column(ach_challenges(array_merge($base, ['expense' => 3000000])), null, 'id');
        $this->assertSame('fallido', $over['menos_que_antes']['status']);

        // Sin mes anterior ni ingresos ni presupuesto, esos retos no aparecen
        $bare = array_column(ach_challenges(array_merge($base, ['prev_expense' => 0, 'income' => 0, 'budget_categories' => 0])), null, 'id');
        $this->assertSame(['registra_20', 'abona_meta'], array_keys($bare));
    }
}
