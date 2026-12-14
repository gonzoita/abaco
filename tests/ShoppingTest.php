<?php
use PHPUnit\Framework\TestCase;

class ShoppingTest extends TestCase
{
    private $db;

    protected function setUp(): void
    {
        $this->db = new PDO('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->exec("CREATE TABLE shopping_lists (id INTEGER PRIMARY KEY AUTOINCREMENT, uuid TEXT, user_id INTEGER, workspace TEXT, name TEXT, created_at TEXT, updated_at TEXT, UNIQUE (user_id, workspace, uuid))");
        $this->db->exec("CREATE TABLE shopping_items (id INTEGER PRIMARY KEY AUTOINCREMENT, uuid TEXT, list_uuid TEXT, user_id INTEGER, workspace TEXT, name TEXT, product_key TEXT, quantity REAL, unit TEXT NULL, price REAL NULL, store TEXT NULL, checked INTEGER, position INTEGER, created_at TEXT, updated_at TEXT, UNIQUE (user_id, workspace, uuid))");
        $this->db->exec("CREATE TABLE price_history (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, workspace TEXT, product_key TEXT, product_name TEXT, price REAL, quantity REAL, unit TEXT NULL, store TEXT NULL, date TEXT, created_at TEXT)");
    }

    public function testClaveDeProductoIgnoraTildesMayusculasYEspacios()
    {
        $this->assertSame('leche alqueria', shop_product_key('  Leche   Alquería '));
        $this->assertSame('pan tajado 500g', shop_product_key('Pan tajado (500g)'));
        $this->assertSame(shop_product_key('Ñame'), shop_product_key('name'));
    }

    public function testCrearItemEsIdempotenteYLaEdicionEsParcial()
    {
        shop_upsert_list($this->db, 1, 'personal', ['uuid' => 'lista-0001', 'name' => 'Mercado']);
        shop_upsert_item($this->db, 1, 'personal', ['uuid' => 'item-00001', 'list_uuid' => 'lista-0001', 'name' => 'Leche', 'quantity' => 2, 'price' => 4500]);
        // El mismo envío repetido (cola sin conexión) no duplica.
        shop_upsert_item($this->db, 1, 'personal', ['uuid' => 'item-00001', 'list_uuid' => 'lista-0001', 'name' => 'Leche', 'quantity' => 2, 'price' => 4500]);
        // Marcarlo solo cambia "checked".
        $it = shop_upsert_item($this->db, 1, 'personal', ['uuid' => 'item-00001', 'list_uuid' => 'lista-0001', 'checked' => true]);
        $this->assertTrue($it['checked']);
        $this->assertSame(2.0, $it['quantity']);
        $this->assertSame(4500.0, $it['price']);

        $o = shop_overview($this->db, 1, 'personal');
        $this->assertCount(1, $o['lists']);
        $this->assertCount(1, $o['lists'][0]['items']);
    }

    public function testItemSinListaCreaUnaParaNoPerderlo()
    {
        shop_upsert_item($this->db, 1, 'personal', ['uuid' => 'item-00002', 'list_uuid' => 'lista-perdida', 'name' => 'Arroz']);
        $o = shop_overview($this->db, 1, 'personal');
        $this->assertSame('Mi lista', $o['lists'][0]['name']);
    }

    public function testValidaDatos()
    {
        $this->expectException(InvalidArgumentException::class);
        shop_upsert_item($this->db, 1, 'personal', ['uuid' => 'item-00003', 'list_uuid' => 'lista-0001', 'name' => '  ']);
    }

    public function testLosEspaciosYUsuariosNoSeMezclan()
    {
        shop_upsert_list($this->db, 1, 'personal', ['uuid' => 'lista-0001', 'name' => 'Casa']);
        shop_upsert_list($this->db, 1, 'business', ['uuid' => 'lista-0002', 'name' => 'Insumos']);
        shop_upsert_list($this->db, 2, 'personal', ['uuid' => 'lista-0003', 'name' => 'Ajena']);
        $this->assertSame(['Casa'], array_column(shop_overview($this->db, 1, 'personal')['lists'], 'name'));
        $this->assertSame(['Insumos'], array_column(shop_overview($this->db, 1, 'business')['lists'], 'name'));
        // Borrar con el uuid de otro usuario no hace nada.
        shop_delete_list($this->db, 2, 'personal', 'lista-0001');
        $this->assertCount(1, shop_overview($this->db, 1, 'personal')['lists']);
    }

    public function testCompraGuardaPreciosYQuitaLoComprado()
    {
        shop_upsert_list($this->db, 1, 'personal', ['uuid' => 'lista-0001', 'name' => 'Mercado']);
        shop_upsert_item($this->db, 1, 'personal', ['uuid' => 'item-00001', 'list_uuid' => 'lista-0001', 'name' => 'Leche', 'price' => 4500, 'checked' => true]);
        shop_upsert_item($this->db, 1, 'personal', ['uuid' => 'item-00002', 'list_uuid' => 'lista-0001', 'name' => 'Huevos']);
        shop_upsert_item($this->db, 1, 'personal', ['uuid' => 'item-00003', 'list_uuid' => 'lista-0001', 'name' => 'Pan', 'checked' => true]);

        $saved = shop_record_purchase($this->db, 1, 'personal', [
            ['uuid' => 'item-00001', 'name' => 'Leche', 'quantity' => 1, 'price' => 4500],
            ['uuid' => 'item-00003', 'name' => 'Pan', 'quantity' => 1, 'price' => null], // sin precio: no entra al historial
        ], 'D1', '2026-12-14');
        $this->assertSame(1, $saved);
        $items = shop_overview($this->db, 1, 'personal')['lists'][0]['items'];
        $this->assertSame(['Huevos'], array_column($items, 'name'));
    }

    public function testResumenDePrecios()
    {
        $rows = [
            ['id' => 1, 'product_key' => 'leche', 'product_name' => 'Leche', 'price' => 4800, 'store' => 'Éxito', 'date' => '2026-11-01'],
            ['id' => 2, 'product_key' => 'leche', 'product_name' => 'Leche', 'price' => 4200, 'store' => 'D1', 'date' => '2026-11-15'],
            ['id' => 3, 'product_key' => 'leche', 'product_name' => 'leche', 'price' => 4620, 'store' => 'Éxito', 'date' => '2026-12-01'],
            ['id' => 4, 'product_key' => 'arroz', 'product_name' => 'Arroz', 'price' => 3000, 'store' => null, 'date' => '2026-12-01'],
        ];
        $s = shop_price_summary($rows);
        $this->assertSame(['leche', 'arroz'], array_keys($s)); // lo más comprado primero
        $l = $s['leche'];
        $this->assertSame(4620.0, $l['last_price']);
        $this->assertSame('Éxito', $l['last_store']);
        $this->assertSame(4200.0, $l['min_price']);
        $this->assertSame('D1', $l['min_store']);
        $this->assertSame(10.0, $l['change_pct']); // 4200 -> 4620
        $this->assertSame(3, $l['times']);
        // Por tienda, el precio más reciente de cada una, del más barato al más caro.
        $this->assertSame([['store' => 'D1', 'price' => 4200.0, 'date' => '2026-11-15'], ['store' => 'Éxito', 'price' => 4620.0, 'date' => '2026-12-01']], $l['stores']);
        $this->assertNull($s['arroz']['change_pct']);
        $this->assertSame([], $s['arroz']['stores']);
    }
}
