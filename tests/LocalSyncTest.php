<?php
use PHPUnit\Framework\TestCase;

class LocalSyncTest extends TestCase
{
    private $db;

    protected function setUp(): void
    {
        $this->db = new PDO('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->exec('CREATE TABLE accounts (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, name TEXT, type TEXT, balance REAL, workspace TEXT)');
        $this->db->exec('CREATE TABLE categories (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NULL, name TEXT, type TEXT, workspace TEXT)');
        $this->db->exec('CREATE TABLE transactions (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, account_id INTEGER, category_id INTEGER NULL, type TEXT, amount REAL, description TEXT, date TEXT, workspace TEXT, created_at TEXT, updated_at TEXT NULL)');
        $this->db->exec("INSERT INTO accounts (user_id, name, type, balance, workspace) VALUES (1, 'Nequi', 'banco', 1000, 'personal'), (1, 'Caja', 'efectivo', 50, 'business'), (2, 'Ajena', 'banco', 9, 'personal')");
        $this->db->exec("INSERT INTO categories (user_id, name, type, workspace) VALUES (NULL, 'Comida', 'egreso', 'personal'), (1, 'Mía', 'egreso', NULL), (2, 'De otro', 'egreso', 'personal')");
    }

    private function tx($user, $ws, $updated, $desc = 'x')
    {
        $this->db->prepare("INSERT INTO transactions (user_id, account_id, type, amount, description, date, workspace, created_at, updated_at) VALUES (?, 1, 'egreso', '1500.50', ?, '2026-12-10', ?, ?, ?)")
            ->execute([$user, $desc, $ws, $updated, $updated]);
        return (int)$this->db->lastInsertId();
    }

    public function testSinFechaMandaCopiaCompletaDelEspacioYDelUsuario()
    {
        $a = $this->tx(1, 'personal', '2026-12-01 10:00:00');
        $this->tx(1, 'business', '2026-12-01 10:00:00');
        $this->tx(2, 'personal', '2026-12-01 10:00:00');
        $b = $this->tx(1, null, '2026-12-01 10:00:00'); // sin espacio = personal

        $s = sync_snapshot($this->db, 1, 'personal', null);
        $this->assertTrue($s['full']);
        $this->assertSame([$a, $b], $s['transaction_ids']);
        $this->assertSame([$a, $b], array_column($s['transactions'], 'id'));
        $this->assertSame(['Nequi'], array_column($s['accounts'], 'name'));
        $this->assertSame(['Comida', 'Mía'], array_column($s['categories'], 'name'));
        // Tipos numéricos y sin user_id
        $this->assertSame(1500.5, $s['transactions'][0]['amount']);
        $this->assertArrayNotHasKey('user_id', $s['transactions'][0]);
    }

    public function testConFechaSoloLoCambiadoPeroTodosLosIds()
    {
        $viejo = $this->tx(1, 'personal', '2026-12-01 10:00:00');
        $nuevo = $this->tx(1, 'personal', '2026-12-10 09:00:00');
        // Cambiado 3 s antes del "desde": entra por el margen de seguridad.
        $justo = $this->tx(1, 'personal', '2026-12-10 07:59:57');

        $s = sync_snapshot($this->db, 1, 'personal', '2026-12-10 08:00:00');
        $this->assertFalse($s['full']);
        $this->assertSame([$nuevo, $justo], array_column($s['transactions'], 'id'));
        // Con todos los ids el cliente detecta lo que se borró en el servidor.
        $this->assertSame([$viejo, $nuevo, $justo], $s['transaction_ids']);
    }

    public function testUnDesdeInvalidoPideCopiaCompleta()
    {
        $this->tx(1, 'personal', '2026-12-01 10:00:00');
        $this->assertNull(sync_parse_since("2026-12-01' OR 1=1"));
        $s = sync_snapshot($this->db, 1, 'personal', 'ayer');
        $this->assertTrue($s['full']);
        $this->assertCount(1, $s['transactions']);
    }

    public function testSinColumnaUpdatedAtCaeACopiaCompleta()
    {
        $this->db->exec('DROP TABLE transactions');
        $this->db->exec('CREATE TABLE transactions (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, account_id INTEGER, type TEXT, amount REAL, date TEXT, workspace TEXT, created_at TEXT)');
        $this->db->exec("INSERT INTO transactions (user_id, account_id, type, amount, date, workspace, created_at) VALUES (1, 1, 'egreso', 10, '2026-12-10', 'personal', '2026-12-10 10:00:00')");
        $s = sync_snapshot($this->db, 1, 'personal', '2026-12-10 08:00:00');
        $this->assertTrue($s['full']);
        $this->assertCount(1, $s['transactions']);
    }
}
