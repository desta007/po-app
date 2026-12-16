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
use App\Services\StockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StockApiTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        [$this->org, $this->owner] = $this->makeOrg('toko-kue');
    }

    private function makeOrg(string $slug): array
    {
        $org = Organization::create(['name' => ucfirst($slug), 'slug' => $slug]);
        $owner = $this->member($org, 'owner');

        return [$org, $owner];
    }

    private function member(Organization $org, string $role): User
    {
        $user = User::factory()->create(['current_org_id' => $org->id]);
        OrganizationMember::create([
            'organization_id' => $org->id,
            'user_id' => $user->id,
            'role' => $role,
            'joined_at' => now(),
        ]);

        return $user;
    }

    private function product(array $overrides = [], ?Organization $org = null): Product
    {
        $product = Product::create(array_merge([
            'organization_id' => ($org ?? $this->org)->id,
            'name' => 'Brownies',
            'price' => 50000,
            'cost' => 20000,
            'stock_qty' => 10,
            'track_stock' => true,
            'is_active' => true,
        ], $overrides));
        app(StockService::class)->recordInitial($product);

        return $product;
    }

    // --- Stok masuk ---

    public function test_staff_can_receive_stock(): void
    {
        $product = $this->product(['stock_qty' => 10]);
        $staff = $this->member($this->org, 'staff');

        $this->actingAs($staff)
            ->postJson("/api/products/{$product->id}/stock/receive", ['quantity' => 5.5, 'reason' => 'Produksi pagi'])
            ->assertCreated()
            ->assertJsonPath('data.product.stock_qty', 15.5)
            ->assertJsonPath('data.movement.type', 'in')
            ->assertJsonPath('data.movement.quantity', 5.5)
            ->assertJsonPath('data.movement.created_by_name', $staff->name);

        $this->assertEquals(15.5, $product->refresh()->stock_qty);
    }

    public function test_viewer_cannot_receive_stock(): void
    {
        $product = $this->product();
        $viewer = $this->member($this->org, 'viewer');

        $this->actingAs($viewer)
            ->postJson("/api/products/{$product->id}/stock/receive", ['quantity' => 5])
            ->assertForbidden();

        $this->assertEquals(10, $product->refresh()->stock_qty);
    }

    public function test_receive_validates_quantity_and_tracking(): void
    {
        $product = $this->product();
        $untracked = $this->product(['name' => 'Kue Custom', 'track_stock' => false, 'stock_qty' => 0]);

        $this->actingAs($this->owner)
            ->postJson("/api/products/{$product->id}/stock/receive", ['quantity' => 0])
            ->assertStatus(422)->assertJsonValidationErrors('quantity');

        $this->postJson("/api/products/{$untracked->id}/stock/receive", ['quantity' => 3])
            ->assertStatus(422);
        $this->assertEquals(0, $untracked->refresh()->stock_qty);
    }

    public function test_cannot_touch_stock_of_another_organization(): void
    {
        [$otherOrg] = $this->makeOrg('toko-lain');
        $foreign = $this->product(['stock_qty' => 10], $otherOrg);

        $this->actingAs($this->owner)
            ->postJson("/api/products/{$foreign->id}/stock/receive", ['quantity' => 5])
            ->assertNotFound();
        $this->postJson("/api/products/{$foreign->id}/stock/adjust", ['new_quantity' => 0, 'reason' => 'x'])
            ->assertNotFound();

        $this->assertEquals(10, Product::withoutGlobalScope('organization')->find($foreign->id)->stock_qty);
    }

    // --- Penyesuaian ---

    public function test_admin_can_adjust_stock_with_reason(): void
    {
        $product = $this->product(['stock_qty' => 10]);
        $admin = $this->member($this->org, 'admin');

        $this->actingAs($admin)
            ->postJson("/api/products/{$product->id}/stock/adjust", ['new_quantity' => 7, 'reason' => 'Rusak 3', 'is_opname' => true])
            ->assertOk()
            ->assertJsonPath('data.product.stock_qty', 7)
            ->assertJsonPath('data.movement.type', 'opname')
            ->assertJsonPath('data.movement.quantity', -3)
            ->assertJsonPath('data.movement.reason', 'Rusak 3');
    }

    public function test_adjust_requires_reason_and_reports_no_change(): void
    {
        $product = $this->product(['stock_qty' => 10]);

        $this->actingAs($this->owner)
            ->postJson("/api/products/{$product->id}/stock/adjust", ['new_quantity' => 7])
            ->assertStatus(422)->assertJsonValidationErrors('reason');

        $this->postJson("/api/products/{$product->id}/stock/adjust", ['new_quantity' => 10, 'reason' => 'cek'])
            ->assertOk()
            ->assertJsonPath('data.movement', null)
            ->assertJsonPath('message', 'Stok tidak berubah.');

        $this->assertEquals(1, StockMovement::count()); // hanya opname awal
    }

    public function test_staff_cannot_adjust_stock(): void
    {
        $product = $this->product();
        $staff = $this->member($this->org, 'staff');

        $this->actingAs($staff)
            ->postJson("/api/products/{$product->id}/stock/adjust", ['new_quantity' => 0, 'reason' => 'x'])
            ->assertForbidden();
    }

    // --- Riwayat ---

    public function test_movements_are_listed_with_filters_and_scoped_to_organization(): void
    {
        $brownies = $this->product(['name' => 'Brownies', 'stock_qty' => 10]);
        $nastar = $this->product(['name' => 'Nastar', 'stock_qty' => 4]);
        [$otherOrg] = $this->makeOrg('toko-lain');
        $this->product(['name' => 'Milik Toko Lain'], $otherOrg);

        // Movement ber-PO dari checkout katalog.
        $this->postJson("/api/catalog/{$this->org->slug}/checkout", [
            'customer_name' => 'Budi',
            'customer_phone' => '081234567890',
            'items' => [['product_id' => $brownies->id, 'quantity' => 2]],
        ])->assertCreated();
        $po = PurchaseOrder::firstOrFail();

        $viewer = $this->member($this->org, 'viewer');
        $this->actingAs($viewer)->getJson('/api/stock/movements')
            ->assertOk()
            ->assertJsonCount(3, 'data') // 2 opname + 1 reserve; toko lain tidak terlihat
            ->assertJsonMissing(['product_name' => 'Milik Toko Lain']);

        $this->getJson("/api/stock/movements?product_id={$brownies->id}&type=reserve")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.product_name', 'Brownies')
            ->assertJsonPath('data.0.po_number', $po->po_number)
            ->assertJsonPath('data.0.type_label', StockMovementType::RESERVE->label())
            ->assertJsonPath('data.0.quantity', -2)
            ->assertJsonPath('data.0.balance_after', 8);

        $this->getJson("/api/stock/movements?product_id={$nastar->id}")
            ->assertJsonCount(1, 'data');

        $this->getJson('/api/stock/movements?type=bogus')->assertStatus(422);
    }

    public function test_movement_date_filter_uses_store_timezone(): void
    {
        $product = $this->product(['stock_qty' => 10]);
        // 15 Des 23:30 UTC = 16 Des 06:30 WIB → harus masuk filter tanggal 16 Des.
        StockMovement::query()->update(['created_at' => '2026-12-15 23:30:00']);

        $this->actingAs($this->owner)
            ->getJson('/api/stock/movements?from=2026-12-16&to=2026-12-16')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->getJson('/api/stock/movements?from=2026-12-15&to=2026-12-15')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->getJson('/api/stock/movements?to=2026-12-16')->assertOk()->assertJsonCount(1, 'data');
    }

    // --- Ringkasan & stok menipis ---

    public function test_summary_and_low_stock(): void
    {
        $this->product(['name' => 'Aman', 'stock_qty' => 20, 'cost' => 1000]);
        $this->product(['name' => 'Menipis Default', 'stock_qty' => 5, 'cost' => 2000]);
        $this->product(['name' => 'Menipis Custom', 'stock_qty' => 8, 'low_stock_threshold' => 10, 'cost' => null]);
        $this->product(['name' => 'Habis', 'stock_qty' => 0]);
        $this->product(['name' => 'Tak Dilacak', 'stock_qty' => 0, 'track_stock' => false]);
        $this->product(['name' => 'Nonaktif', 'stock_qty' => 0, 'is_active' => false]);

        $this->actingAs($this->owner)->getJson('/api/stock/summary')
            ->assertOk()
            ->assertJsonPath('data.tracked_products', 4)
            ->assertJsonPath('data.out_of_stock', 1)
            ->assertJsonPath('data.low_stock', 2)
            ->assertJsonPath('data.inventory_value', 30000) // 20×1000 + 5×2000
            ->assertJsonPath('data.products_without_cost', 1);

        $names = collect($this->getJson('/api/stock/low')->assertOk()->json('data'))->pluck('name')->all();
        $this->assertSame(['Habis', 'Menipis Default', 'Menipis Custom'], $names);
    }

    // --- Pengaturan ---

    public function test_stock_settings_default_and_update(): void
    {
        $this->actingAs($this->owner)->getJson('/api/settings/stock')
            ->assertOk()
            ->assertJsonPath('data.deduction_mode', 'off')
            ->assertJsonPath('data.allow_negative', false);

        $this->putJson('/api/settings/stock', ['deduction_mode' => 'on_create', 'allow_negative' => true])
            ->assertOk()
            ->assertJsonPath('data.deduction_mode', 'on_create');

        $this->putJson('/api/settings/stock', ['deduction_mode' => 'sometimes', 'allow_negative' => false])
            ->assertStatus(422);

        // Berlaku untuk PO baru.
        $product = $this->product(['stock_qty' => 1]);
        $customer = Customer::create(['organization_id' => $this->org->id, 'name' => 'Budi', 'phone' => '0811']);
        $this->postJson('/api/purchase-orders', [
            'customer_id' => $customer->id,
            'delivery_date' => now()->toDateString(),
            'items' => [['product_id' => $product->id, 'product_name' => 'Brownies', 'quantity' => 3, 'unit_price' => 1]],
        ])->assertCreated();

        $this->assertEquals(-2, $product->refresh()->stock_qty); // allow_negative aktif
    }

    public function test_staff_cannot_change_stock_settings(): void
    {
        $staff = $this->member($this->org, 'staff');

        $this->actingAs($staff)
            ->putJson('/api/settings/stock', ['deduction_mode' => 'on_create', 'allow_negative' => false])
            ->assertForbidden();
        $this->getJson('/api/settings/stock')->assertOk();
    }
}
