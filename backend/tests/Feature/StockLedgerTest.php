<?php

namespace Tests\Feature;

use App\Enums\StockMovementType;
use App\Models\Customer;
use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\PurchaseOrderService;
use App\Services\StockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class StockLedgerTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $owner;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organization::create(['name' => 'Toko Kue', 'slug' => 'toko-kue']);
        $this->owner = User::factory()->create(['current_org_id' => $this->org->id]);
        OrganizationMember::create([
            'organization_id' => $this->org->id,
            'user_id' => $this->owner->id,
            'role' => 'owner',
            'joined_at' => now(),
        ]);
        $this->customer = Customer::create([
            'organization_id' => $this->org->id,
            'name' => 'Budi',
            'phone' => '081234567890',
        ]);
    }

    private function product(array $overrides = []): Product
    {
        return Product::create(array_merge([
            'organization_id' => $this->org->id,
            'name' => 'Brownies',
            'price' => 50000,
            'stock_qty' => 10,
            'track_stock' => true,
            'is_active' => true,
            'show_in_catalog' => true,
        ], $overrides));
    }

    private function setStockMode(string $mode, bool $allowNegative = false): void
    {
        $this->org->update(['settings' => ['stock' => ['deduction_mode' => $mode, 'allow_negative' => $allowNegative]]]);
    }

    private function checkout(Product $product, float $qty)
    {
        return $this->postJson("/api/catalog/{$this->org->slug}/checkout", [
            'customer_name' => 'Budi',
            'customer_phone' => '081234567890',
            'items' => [['product_id' => $product->id, 'quantity' => $qty]],
        ]);
    }

    private function poPayload(Product $product, float $qty): array
    {
        return [
            'customer_id' => $this->customer->id,
            'delivery_date' => now()->toDateString(),
            'items' => [[
                'product_id' => $product->id,
                'product_name' => $product->name,
                'quantity' => $qty,
                'unit_price' => 50000,
            ]],
        ];
    }

    private function createInternalPo(Product $product, float $qty)
    {
        return $this->actingAs($this->owner)->postJson('/api/purchase-orders', $this->poPayload($product, $qty));
    }

    private function assertLedgerMatches(Product $product): void
    {
        $sum = (float) StockMovement::withoutGlobalScope('organization')->where('product_id', $product->id)->sum('quantity');
        $this->assertEqualsWithDelta((float) $product->refresh()->stock_qty, $sum, 0.001, 'SUM ledger harus sama dengan stock_qty');
    }

    // --- Katalog ---

    public function test_checkout_records_reserve_movement(): void
    {
        $product = $this->product(['stock_qty' => 10]);
        $this->checkout($product, 3)->assertCreated();

        $po = PurchaseOrder::firstOrFail();
        $this->assertSame('on_create', $po->stock_policy);

        $movement = StockMovement::withoutGlobalScope('organization')->where('po_id', $po->id)->firstOrFail();
        $this->assertSame(StockMovementType::RESERVE, $movement->type);
        $this->assertEquals(-3, (float) $movement->quantity);
        $this->assertEquals(7, (float) $movement->balance_after);
        $this->assertSame($this->org->id, $movement->organization_id);
        $this->assertNull($movement->created_by);
    }

    public function test_editing_catalog_order_adjusts_stock_and_cancel_restores_exactly(): void
    {
        $product = $this->product(['stock_qty' => 10]);
        $product->update(['stock_qty' => 10]); // tanpa opname: simulasikan saldo awal lewat recordInitial
        app(StockService::class)->recordInitial($product);

        $this->checkout($product, 3)->assertCreated();
        $po = PurchaseOrder::firstOrFail();

        // 3 → 5: stok berkurang 2 lagi.
        $this->actingAs($this->owner)->putJson("/api/purchase-orders/{$po->id}", $this->poPayload($product, 5))->assertOk();
        $this->assertEquals(5, $product->refresh()->stock_qty);

        // 5 → 1: stok kembali 4.
        $this->putJson("/api/purchase-orders/{$po->id}", $this->poPayload($product, 1))->assertOk();
        $this->assertEquals(9, $product->refresh()->stock_qty);

        // Batal: kembali tepat ke 10 (bukan 10 + qty lama).
        app(PurchaseOrderService::class)->cancel($po->refresh(), 'batal');
        $this->assertEquals(10, $product->refresh()->stock_qty);
        $this->assertLedgerMatches($product);
    }

    public function test_editing_catalog_order_beyond_stock_is_rejected(): void
    {
        $product = $this->product(['stock_qty' => 5]);
        $this->checkout($product, 3)->assertCreated();
        $po = PurchaseOrder::firstOrFail();

        $this->actingAs($this->owner)
            ->putJson("/api/purchase-orders/{$po->id}", $this->poPayload($product, 6))
            ->assertStatus(422)
            ->assertJsonValidationErrors('items');

        $this->assertEquals(2, $product->refresh()->stock_qty);
        $this->assertEquals(3, (float) $po->items()->first()->quantity);
    }

    // --- PO internal ---

    public function test_internal_order_does_not_touch_stock_by_default(): void
    {
        $product = $this->product(['stock_qty' => 0]);

        $this->createInternalPo($product, 4)->assertCreated();

        $this->assertNull(PurchaseOrder::firstOrFail()->stock_policy);
        $this->assertEquals(0, $product->refresh()->stock_qty);
        $this->assertEquals(0, StockMovement::count());
    }

    public function test_internal_order_on_create_mode_reserves_and_cancel_releases(): void
    {
        $this->setStockMode('on_create');
        $product = $this->product(['stock_qty' => 10]);

        $this->createInternalPo($product, 4)->assertCreated();
        $po = PurchaseOrder::firstOrFail();
        $this->assertSame('on_create', $po->stock_policy);
        $this->assertEquals(6, $product->refresh()->stock_qty);

        $this->postJson("/api/purchase-orders/{$po->id}/cancel", ['reason' => 'batal'])->assertOk();
        $this->assertEquals(10, $product->refresh()->stock_qty);
    }

    public function test_internal_order_on_create_mode_rejects_insufficient_stock(): void
    {
        $this->setStockMode('on_create');
        $product = $this->product(['stock_qty' => 2]);

        $this->createInternalPo($product, 3)
            ->assertStatus(422)
            ->assertJsonValidationErrors('items');

        $this->assertEquals(0, PurchaseOrder::count());
        $this->assertEquals(2, $product->refresh()->stock_qty);
    }

    public function test_internal_order_allow_negative_stock(): void
    {
        $this->setStockMode('on_create', allowNegative: true);
        $product = $this->product(['stock_qty' => 2]);

        $this->createInternalPo($product, 3)->assertCreated();

        $this->assertEquals(-1, $product->refresh()->stock_qty);
    }

    public function test_on_complete_mode_deducts_only_when_completed(): void
    {
        $this->setStockMode('on_complete');
        $product = $this->product(['stock_qty' => 2]);

        // Melebihi stok tetap boleh: dipotong saat selesai, mencatat kenyataan.
        $this->createInternalPo($product, 3)->assertCreated();
        $po = PurchaseOrder::firstOrFail();
        $this->assertEquals(2, $product->refresh()->stock_qty);

        $this->patchJson("/api/purchase-orders/{$po->id}/status", ['status' => 'in_progress'])->assertOk();
        $this->assertEquals(2, $product->refresh()->stock_qty);

        $this->patchJson("/api/purchase-orders/{$po->id}/status", ['status' => 'completed'])->assertOk();
        $this->assertEquals(-1, $product->refresh()->stock_qty);

        // Hapus PO selesai: barang sudah keluar, stok tidak dikembalikan.
        $this->deleteJson("/api/purchase-orders/{$po->id}")->assertOk();
        $this->assertEquals(-1, $product->refresh()->stock_qty);
    }

    public function test_changing_mode_does_not_affect_existing_orders(): void
    {
        $product = $this->product(['stock_qty' => 10]);
        $this->createInternalPo($product, 4)->assertCreated(); // mode default: off
        $po = PurchaseOrder::firstOrFail();

        $this->setStockMode('on_create');
        $this->putJson("/api/purchase-orders/{$po->id}", $this->poPayload($product, 5))->assertOk();
        app(PurchaseOrderService::class)->cancel($po->refresh(), 'batal');

        $this->assertEquals(10, $product->refresh()->stock_qty);
        $this->assertEquals(0, StockMovement::count());
    }

    public function test_untracked_product_is_never_moved(): void
    {
        $this->setStockMode('on_create');
        $product = $this->product(['stock_qty' => 0, 'track_stock' => false]);

        $this->createInternalPo($product, 3)->assertCreated();

        $this->assertEquals(0, $product->refresh()->stock_qty);
        $this->assertEquals(0, StockMovement::count());
    }

    public function test_decimal_quantities(): void
    {
        $this->setStockMode('on_create');
        $product = $this->product(['stock_qty' => 5.5, 'unit' => 'kg']);

        $this->createInternalPo($product, 1.25)->assertCreated();

        $this->assertEqualsWithDelta(4.25, $product->refresh()->stock_qty, 0.001);
    }

    // --- Produk ---

    public function test_product_create_records_initial_stock(): void
    {
        $this->actingAs($this->owner)->postJson('/api/products', [
            'name' => 'Nastar',
            'price' => 80000,
            'stock_qty' => 12,
        ])->assertCreated();

        $product = Product::where('name', 'Nastar')->firstOrFail();
        $movement = StockMovement::where('product_id', $product->id)->firstOrFail();

        $this->assertSame(StockMovementType::OPNAME, $movement->type);
        $this->assertEquals(12, (float) $movement->quantity);
        $this->assertSame($this->owner->id, $movement->created_by);
    }

    public function test_product_update_records_adjustment_only_when_stock_changes(): void
    {
        $product = $this->product(['stock_qty' => 10]);
        app(StockService::class)->recordInitial($product);

        // Nama saja: tidak ada movement baru.
        $this->actingAs($this->owner)->putJson("/api/products/{$product->id}", ['name' => 'Brownies Fudge'])->assertOk();
        // Nilai sama: tidak ada movement baru.
        $this->putJson("/api/products/{$product->id}", ['stock_qty' => 10])->assertOk();
        $this->assertEquals(1, StockMovement::count());

        $this->putJson("/api/products/{$product->id}", ['stock_qty' => 15])
            ->assertOk()
            ->assertJsonPath('data.stock_qty', 15);

        $movement = StockMovement::latest('created_at')->where('type', 'adjustment')->firstOrFail();
        $this->assertEquals(5, (float) $movement->quantity);
        $this->assertLedgerMatches($product);
    }

    // --- Migrasi ---

    public function test_backfill_builds_ledger_consistent_with_existing_stock(): void
    {
        $product = $this->product(['stock_qty' => 6]);

        // Data lama: PO katalog yang sudah memotong 4 tanpa ledger, plus PO batal.
        $active = PurchaseOrder::create([
            'organization_id' => $this->org->id, 'po_number' => 'PO-OLD-1', 'customer_id' => $this->customer->id,
            'order_date' => now(), 'delivery_date' => now(), 'status' => 'draft', 'source' => 'catalog',
            'subtotal' => 0, 'total' => 0,
        ]);
        $active->items()->create(['product_id' => $product->id, 'product_name' => 'Brownies', 'quantity' => 4, 'unit_price' => 1, 'subtotal' => 4, 'sort_order' => 0]);
        $cancelled = PurchaseOrder::create([
            'organization_id' => $this->org->id, 'po_number' => 'PO-OLD-2', 'customer_id' => $this->customer->id,
            'order_date' => now(), 'delivery_date' => now(), 'status' => 'cancelled', 'source' => 'catalog',
            'subtotal' => 0, 'total' => 0,
        ]);
        $cancelled->items()->create(['product_id' => $product->id, 'product_name' => 'Brownies', 'quantity' => 2, 'unit_price' => 1, 'subtotal' => 2, 'sort_order' => 0]);

        $migration = require database_path('migrations/2026_12_15_000001_create_stock_movements_table.php');
        $migration->backfill();

        $this->assertEquals(6, $product->refresh()->stock_qty);
        $this->assertLedgerMatches($product);
        $this->assertEquals(10, (float) StockMovement::where('type', 'opname')->value('quantity'));
        $this->assertSame('on_create', $active->refresh()->stock_policy);

        // Pembatalan PO lama setelah migrasi mengembalikan stok dengan benar.
        $this->actingAs($this->owner);
        app(PurchaseOrderService::class)->cancel($active, 'batal');
        $this->assertEquals(10, $product->refresh()->stock_qty);
        $this->assertLedgerMatches($product);
        $this->assertEquals(0, DB::table('stock_movements')->where('po_id', $cancelled->id)->count());
    }
}
