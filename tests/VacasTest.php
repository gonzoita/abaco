<?php

use PHPUnit\Framework\TestCase;

/**
 * Cubre backend/lib/vacas.php: división exacta, saldos, plan mínimo de pagos
 * y que nadie vea ni toque una vaca de la que no es parte.
 */
final class VacasTest extends TestCase
{
    private PDO $db;

    protected function setUp(): void
    {
        $this->db = new PDO('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->exec("CREATE TABLE vacas (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, code TEXT UNIQUE, created_by INTEGER, created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP)");
        $this->db->exec("CREATE TABLE vaca_members (id INTEGER PRIMARY KEY AUTOINCREMENT, vaca_id INTEGER, user_id INTEGER NULL, display_name TEXT, UNIQUE (vaca_id, user_id))");
        $this->db->exec("CREATE TABLE vaca_expenses (id INTEGER PRIMARY KEY AUTOINCREMENT, vaca_id INTEGER, paid_by_member_id INTEGER, amount REAL, description TEXT, date TEXT, created_by INTEGER)");
        $this->db->exec("CREATE TABLE vaca_expense_shares (id INTEGER PRIMARY KEY AUTOINCREMENT, expense_id INTEGER, member_id INTEGER, amount REAL)");
        $this->db->exec("CREATE TABLE vaca_settlements (id INTEGER PRIMARY KEY AUTOINCREMENT, vaca_id INTEGER, from_member_id INTEGER, to_member_id INTEGER, amount REAL, date TEXT, created_by INTEGER)");
    }

    public function testSplitIsExactToTheCent(): void
    {
        $this->assertSame([1 => 3334, 2 => 3333, 3 => 3333], vaca_split_equal(10000, [1, 2, 3]));
        $this->assertSame([5 => 500], vaca_split_equal(500, [5, 5]));
        $this->expectException(InvalidArgumentException::class);
        vaca_split_equal(500, []);
    }

    public function testBalancesAndMinimalPlanForTheRoadTrip(): void
    {
        // Viaje de 4: A paga gasolina 200, B la comida 120, C el hotel 400, D nada.
        $expenses = [
            ['paid_by' => 1, 'shares' => vaca_split_equal(20000, [1, 2, 3, 4])],
            ['paid_by' => 2, 'shares' => vaca_split_equal(12000, [1, 2, 3, 4])],
            ['paid_by' => 3, 'shares' => vaca_split_equal(40000, [1, 2, 3, 4])],
        ];
        $bal = vaca_balances([1, 2, 3, 4], $expenses, []);
        // Cada uno debía 180
        $this->assertSame([1 => 2000, 2 => -6000, 3 => 22000, 4 => -18000], $bal);
        $this->assertSame(0, array_sum($bal));

        $plan = vaca_settle_plan($bal);
        $this->assertLessThanOrEqual(3, count($plan));
        // Aplicar el plan deja a todos en cero
        $after = vaca_balances([1, 2, 3, 4], $expenses, $plan);
        $this->assertSame([1 => 0, 2 => 0, 3 => 0, 4 => 0], $after);
        $this->assertSame(['from' => 4, 'to' => 3, 'cents' => 18000], $plan[0]);
    }

    public function testFullFlowWithGuestsJoinAndClaim(): void
    {
        $v = vaca_create($this->db, 10, 'Ana', 'Viaje a Cartagena', ['Beto', 'Caro']);
        $this->assertMatchesRegularExpression('/^[A-Z2-9]{8}$/', $v['code']);

        $preview = vaca_preview($this->db, strtolower($v['code']), 20);
        $this->assertSame('Viaje a Cartagena', $preview['name']);
        $this->assertFalse($preview['already_member']);
        $beto = array_values(array_filter($preview['members'], fn($m) => $m['name'] === 'Beto'))[0];

        // Beto (usuario 20) se une reclamando su lugar de invitado
        vaca_join($this->db, $v['code'], 20, 'Alberto', $beto['id']);
        // Nadie más puede reclamar a Beto
        try {
            vaca_join($this->db, $v['code'], 30, 'Otro', $beto['id']);
            $this->fail('No debía poder reclamar a alguien que ya se unió.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('ya se unió', $e->getMessage());
        }
        // Un tercero que se llama igual que alguien queda con número
        vaca_join($this->db, $v['code'], 40, 'Ana');

        $d = vaca_detail($this->db, $v['id'], 10);
        $names = array_column($d['members'], 'name');
        $this->assertSame(['Ana', 'Beto', 'Caro', 'Ana 2'], $names, 'El que no pudo reclamar no quedó adentro.');
        $ids = array_column($d['members'], 'id', 'name');

        vaca_add_expense($this->db, $v['id'], 20, [
            'description' => 'Hotel', 'amount' => 300000, 'paid_by' => $ids['Ana'],
            'split_among' => [$ids['Ana'], $ids['Beto'], $ids['Caro']],
        ]);
        $d = vaca_detail($this->db, $v['id'], 20);
        $bal = array_column($d['members'], 'balance', 'name');
        $this->assertEqualsWithDelta(200000, $bal['Ana'], 0.001);
        $this->assertEqualsWithDelta(-100000, $bal['Beto'], 0.001);
        $this->assertEqualsWithDelta(0, $bal['Ana 2'], 0.001);
        $this->assertEqualsWithDelta(300000, $d['total'], 0.001);
        $this->assertEqualsWithDelta(100000, $d['expenses'][0]['my_share'], 0.001);
        $this->assertCount(2, $d['plan']);

        // Beto le paga a Ana: queda a paz y salvo
        vaca_add_settlement($this->db, $v['id'], 20, $ids['Beto'], $ids['Ana'], 100000);
        $d = vaca_detail($this->db, $v['id'], 10);
        $bal = array_column($d['members'], 'balance', 'name');
        $this->assertEqualsWithDelta(0, $bal['Beto'], 0.001);
        $this->assertCount(1, $d['plan']);

        $list = vaca_list($this->db, 20);
        $this->assertCount(1, $list);
        $this->assertEqualsWithDelta(0, $list[0]['my_balance'], 0.001);
    }

    public function testOutsidersCannotSeeOrTouchAVaca(): void
    {
        $v = vaca_create($this->db, 10, 'Ana', 'Apartamento', ['Beto']);
        $calls = [
            fn() => vaca_detail($this->db, $v['id'], 99),
            fn() => vaca_add_expense($this->db, $v['id'], 99, ['description' => 'x', 'amount' => 1, 'paid_by' => 1, 'split_among' => [1]]),
            fn() => vaca_add_settlement($this->db, $v['id'], 99, 1, 2, 10),
            fn() => vaca_delete($this->db, $v['id'], 99),
        ];
        foreach ($calls as $call) {
            try {
                $call();
                $this->fail('Un extraño no debía poder entrar.');
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('no eres parte', $e->getMessage());
            }
        }
        $this->assertSame([], vaca_list($this->db, 99));
    }

    public function testExpenseValidation(): void
    {
        $v = vaca_create($this->db, 10, 'Ana', 'Salida', []);
        $other = vaca_create($this->db, 11, 'Zoe', 'Otra', []);
        $otherMember = vaca_detail($this->db, $other['id'], 11)['members'][0]['id'];
        $me = vaca_detail($this->db, $v['id'], 10)['members'][0]['id'];

        foreach ([
            ['description' => 'Pizza', 'amount' => 0, 'paid_by' => $me, 'split_among' => [$me]],
            ['description' => '', 'amount' => 10, 'paid_by' => $me, 'split_among' => [$me]],
            ['description' => 'Pizza', 'amount' => 10, 'paid_by' => $otherMember, 'split_among' => [$me]],
            ['description' => 'Pizza', 'amount' => 10, 'paid_by' => $me, 'split_among' => [$me, $otherMember]],
            ['description' => 'Pizza', 'amount' => 10, 'paid_by' => $me, 'split_among' => []],
        ] as $bad) {
            try {
                vaca_add_expense($this->db, $v['id'], 10, $bad);
                $this->fail('Debió rechazar ' . json_encode($bad));
            } catch (InvalidArgumentException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }
    }

    public function testOnlyTheCreatorDeletes(): void
    {
        $v = vaca_create($this->db, 10, 'Ana', 'Salida', []);
        vaca_join($this->db, $v['code'], 20, 'Beto');
        try {
            vaca_delete($this->db, $v['id'], 20);
            $this->fail('Solo la creadora borra.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('Solo quien creó', $e->getMessage());
        }
        vaca_delete($this->db, $v['id'], 10);
        $this->assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM vaca_members')->fetchColumn());
    }
}
