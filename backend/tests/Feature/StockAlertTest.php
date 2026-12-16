<?php

namespace Tests\Feature;

use App\Exports\StockCardExport;
use App\Jobs\SendWhatsAppNotification;
use App\Models\Notification;
use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\Product;
use App\Models\User;
use App\Services\StockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Maatwebsite\Excel\Facades\Excel;
use Tests\TestCase;

class StockAlertTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $owner;

    private User $admin;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();

        $this->org = Organization::create(['name' => 'Toko Kue', 'slug' => 'toko-kue', 'phone' => '081111111111']);
        $this->owner = $this->member('owner');
        $this->admin = $this->member('admin');
        $this->staff = $this->member('staff');
    }

    private function member(string $role): User
    {
        $user = User::factory()->create(['current_org_id' => $this->org->id]);
        OrganizationMember::create(['organization_id' => $this->org->id, 'user_id' => $user->id, 'role' => $role, 'joined_at' => now()]);

        return $user;
    }

    private function product(array $overrides = []): Product
    {
        return Product::create(array_merge([
            'organization_id' => $this->org->id,
            'name' => 'Brownies',
            'price' => 50000,
            'cost' => 20000,
            'stock_qty' => 10,
            'track_stock' => true,
            'is_active' => true,
            'show_in_catalog' => true,
        ], $overrides));
    }

    private function checkout(Product $product, float $qty)
    {
        return $this->postJson("/api/catalog/{$this->org->slug}/checkout", [
            'customer_name' => 'Budi',
            'customer_phone' => '081234567890',
            'items' => [['product_id' => $product->id, 'quantity' => $qty]],
        ]);
    }

    private function stockNotifications()
    {
        return Notification::where('title', 'like', 'Stok %');
    }

    private function enableWhatsapp(bool $premium = true): void
    {
        $this->org->update([
            'plan' => $premium ? 'premium' : 'free',
            'settings' => ['stock' => ['deduction_mode' => 'off', 'notify_whatsapp' => true]],
        ]);
    }

    // --- Pemicu ---

    public function test_crossing_threshold_notifies_owner_and_admin_only(): void
    {
        $product = $this->product(['stock_qty' => 10]);

        $this->checkout($product, 6)->assertCreated(); // 10 → 4 (batas default 5)

        $this->assertEquals(2, $this->stockNotifications()->count());
        $this->assertEqualsCanonicalizing(
            [$this->owner->id, $this->admin->id],
            $this->stockNotifications()->pluck('user_id')->all(),
        );
        $notification = $this->stockNotifications()->first();
        $this->assertSame('Stok menipis: Brownies', $notification->title);
        $this->assertStringContainsString('tinggal 4 pcs', $notification->message);
        $this->assertSame($this->org->id, $notification->organization_id);
    }

    public function test_no_alert_when_not_crossing(): void
    {
        $product = $this->product(['stock_qty' => 20]);
        $this->checkout($product, 3)->assertCreated(); // 20 → 17: masih aman

        $low = $this->product(['name' => 'Nastar', 'stock_qty' => 4]);
        $this->checkout($low, 1)->assertCreated(); // 4 → 3: sudah di bawah batas sebelumnya

        $this->actingAs($this->owner);
        app(StockService::class)->receive($low->refresh(), 1); // kenaikan tidak pernah memicu

        $this->assertEquals(0, $this->stockNotifications()->count());
    }

    public function test_custom_threshold_and_out_of_stock(): void
    {
        $product = $this->product(['stock_qty' => 12, 'low_stock_threshold' => 10]);

        $this->checkout($product, 3)->assertCreated(); // 12 → 9: menipis (batas 10)
        $this->checkout($product, 9)->assertCreated(); // 9 → 0: habis

        $titles = $this->stockNotifications()->where('user_id', $this->owner->id)->orderBy('created_at')->pluck('title')->all();
        $this->assertSame(['Stok menipis: Brownies', 'Stok habis: Brownies'], $titles);
    }

    public function test_dropping_straight_to_zero_sends_only_out_of_stock(): void
    {
        $product = $this->product(['stock_qty' => 8]);
        $this->checkout($product, 8)->assertCreated();

        $this->assertSame(['Stok habis: Brownies'], $this->stockNotifications()->where('user_id', $this->owner->id)->pluck('title')->all());
    }

    public function test_alerts_are_deduplicated(): void
    {
        $product = $this->product(['stock_qty' => 6]);
        $this->actingAs($this->owner);
        $service = app(StockService::class);

        $service->adjust($product, 4, 'x');   // menipis
        $service->adjust($product, 6, 'x');   // naik lagi
        $service->adjust($product, 3, 'x');   // menipis lagi — dalam jendela dedupe

        $this->assertEquals(1, $this->stockNotifications()->where('user_id', $this->owner->id)->count());
    }

    public function test_no_alert_when_transaction_rolls_back(): void
    {
        $product = $this->product(['stock_qty' => 10]);
        $this->actingAs($this->owner);

        try {
            DB::transaction(function () use ($product) {
                app(StockService::class)->adjust($product, 2, 'x');
                throw new \RuntimeException('batal');
            });
        } catch (\RuntimeException) {
        }

        $this->assertEquals(10, $product->refresh()->stock_qty);
        $this->assertEquals(0, $this->stockNotifications()->count());
    }

    public function test_untracked_product_never_alerts(): void
    {
        $product = $this->product(['stock_qty' => 10, 'track_stock' => false]);
        $this->checkout($product, 10)->assertCreated();

        $this->assertEquals(0, $this->stockNotifications()->count());
    }

    // --- WhatsApp ---

    public function test_whatsapp_sent_for_premium_with_setting_enabled(): void
    {
        $this->enableWhatsapp(premium: true);
        $product = $this->product(['stock_qty' => 10]);

        $this->checkout($product, 6)->assertCreated();

        Queue::assertPushed(SendWhatsAppNotification::class, fn ($job) => $job->phone === '081111111111'
            && str_contains($job->message, 'Stok menipis: Brownies'));
    }

    public function test_whatsapp_not_sent_for_free_plan_or_when_disabled(): void
    {
        $this->enableWhatsapp(premium: false);
        $product = $this->product(['stock_qty' => 10]);
        $this->checkout($product, 6)->assertCreated();

        $this->org->update(['plan' => 'premium', 'settings' => ['stock' => ['notify_whatsapp' => false]]]);
        $other = $this->product(['name' => 'Nastar', 'stock_qty' => 10]);
        $this->checkout($other, 6)->assertCreated();

        Queue::assertNotPushed(SendWhatsAppNotification::class, fn ($job) => str_contains($job->message, 'Stok'));
        $this->assertGreaterThan(0, $this->stockNotifications()->count()); // in-app tetap jalan
    }

    public function test_enabling_whatsapp_alert_requires_premium(): void
    {
        $this->actingAs($this->owner)
            ->putJson('/api/settings/stock', ['deduction_mode' => 'off', 'allow_negative' => false, 'notify_whatsapp' => true])
            ->assertForbidden()
            ->assertJsonPath('upgrade_required', true);

        $this->org->update(['plan' => 'premium']);
        $this->actingAs($this->owner->fresh())->putJson('/api/settings/stock', ['deduction_mode' => 'off', 'allow_negative' => false, 'notify_whatsapp' => true])
            ->assertOk()
            ->assertJsonPath('data.notify_whatsapp', true);

        // Downgrade ke Free: mematikan tetap boleh, menyimpan pengaturan lain tidak terblokir.
        $this->org->update(['plan' => 'free']);
        $this->actingAs($this->owner->fresh())->putJson('/api/settings/stock', ['deduction_mode' => 'on_create', 'allow_negative' => false])
            ->assertOk()
            ->assertJsonPath('data.notify_whatsapp', true);
        $this->putJson('/api/settings/stock', ['deduction_mode' => 'on_create', 'allow_negative' => false, 'notify_whatsapp' => false])
            ->assertOk()
            ->assertJsonPath('data.notify_whatsapp', false);
    }

    // --- Ekspor ---

    public function test_export_requires_premium(): void
    {
        $this->actingAs($this->owner)
            ->get('/api/stock/export')
            ->assertForbidden()
            ->assertJsonPath('upgrade_required', true);
    }

    public function test_export_downloads_stock_card_for_premium(): void
    {
        Excel::fake();
        $this->org->update(['plan' => 'premium']);
        $product = $this->product(['stock_qty' => 10]);
        $this->product(['name' => 'Tak Dilacak', 'track_stock' => false]);
        $this->actingAs($this->owner);
        app(StockService::class)->receive($product, 5, 'Produksi');
        app(StockService::class)->adjust($product->refresh(), 12, 'Rusak');

        $viewer = $this->member('viewer');
        $from = now()->subDays(29)->format('Ymd');
        $to = now()->format('Ymd');

        $this->actingAs($viewer)->get('/api/stock/export')->assertOk();

        Excel::assertDownloaded("Kartu-Stok-{$from}-{$to}.xlsx", function (StockCardExport $export) {
            [$summary, $movements] = $export->sheets();

            return $summary->collection()->pluck('name')->all() === ['Brownies']
                && $movements->collection()->count() === 2
                && $movements->map($movements->collection()->last())[5] == 3; // keluar 3 (15 → 12)
        });
    }
}
