<?php
use PHPUnit\Framework\TestCase;

class ClientRefsTest extends TestCase
{
    private $db;

    protected function setUp(): void
    {
        $this->db = new PDO('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->exec("CREATE TABLE client_refs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            client_ref TEXT NOT NULL,
            record_id INTEGER NULL,
            created_at TEXT NOT NULL,
            UNIQUE (user_id, client_ref)
        )");
    }

    public function testValidaFormatoDeLaReferencia()
    {
        $this->assertTrue(client_ref_valid('off-1a2b3c4d5e'));
        $this->assertFalse(client_ref_valid('corta'));
        $this->assertFalse(client_ref_valid("x'; DROP TABLE--"));
        $this->assertFalse(client_ref_valid(null));
        $this->assertFalse(client_ref_valid(str_repeat('a', 65)));
    }

    public function testSoloElPrimerEnvioReclamaLaReferencia()
    {
        $this->assertTrue(client_ref_claim($this->db, 1, 'off-abcdef12'));
        client_ref_attach($this->db, 1, 'off-abcdef12', 77);

        // El reintento no la consigue y recupera el movimiento ya creado.
        $this->assertFalse(client_ref_claim($this->db, 1, 'off-abcdef12'));
        $this->assertSame(77, client_ref_record_id($this->db, 1, 'off-abcdef12'));
    }

    public function testLaReferenciaEsPorUsuario()
    {
        $this->assertTrue(client_ref_claim($this->db, 1, 'off-abcdef12'));
        $this->assertTrue(client_ref_claim($this->db, 2, 'off-abcdef12'));
        $this->assertNull(client_ref_record_id($this->db, 3, 'off-abcdef12'));
    }

    public function testUnReclamoDeshechoConRollbackSePuedeRepetir()
    {
        // Si el INSERT del movimiento falla, la transacción se revierte y la
        // referencia queda libre para el siguiente intento.
        $this->db->beginTransaction();
        $this->assertTrue(client_ref_claim($this->db, 1, 'off-rollback1'));
        $this->db->rollBack();
        $this->assertTrue(client_ref_claim($this->db, 1, 'off-rollback1'));
    }
}
