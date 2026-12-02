<?php

namespace Tests\Feature;

use App\Http\Controllers\PrintController;
use App\Models\Customer;
use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * Alur cetak PDF untuk iOS/Bluefy: mint URL bertanda-tangan lalu render inline.
 *
 * @see PrintController
 */
class PrintSignedUrlTest extends TestCase
{
    use RefreshDatabase;

    private function makeStore(): array
    {
        $org = Organization::create(['name' => 'Toko Kue', 'slug' => 'toko-kue']);

        $owner = User::factory()->create(['current_org_id' => $org->id]);
        OrganizationMember::create([
            'organization_id' => $org->id,
            'user_id' => $owner->id,
            'role' => 'owner',
            'joined_at' => now(),
        ]);

        return [$org, $owner];
    }

    private function makePo(Organization $org): PurchaseOrder
    {
        $customer = Customer::create([
            'organization_id' => $org->id,
            'name' => 'Budi',
            'phone' => '081234567890',
        ]);

        $po = PurchaseOrder::create([
            'organization_id' => $org->id,
            'customer_id' => $customer->id,
            'po_number' => 'PO-20260101-001',
            'status' => 'draft',
            'order_date' => now(),
            'delivery_date' => now()->addDay(),
            'total_amount' => 50000,
        ]);

        $po->items()->create([
            'product_name' => 'Brownies',
            'quantity' => 1,
            'unit_price' => 50000,
            'subtotal' => 50000,
        ]);

        return $po;
    }

    /** URL mode=raw (turunan) untuk menguji streaming PDF langsung. */
    private function rawUrl(array $params): string
    {
        return URL::temporarySignedRoute(
            'print.render',
            now()->addMinutes(10),
            array_merge($params, ['mode' => 'raw']),
        );
    }

    public function test_sign_returns_viewer_url_and_raw_streams_catalog_pdf(): void
    {
        [$org, $owner] = $this->makeStore();
        Product::create([
            'organization_id' => $org->id,
            'name' => 'Brownies',
            'price' => 50000,
            'is_active' => true,
            'show_in_catalog' => true,
        ]);

        $url = $this->actingAs($owner, 'sanctum')
            ->postJson('/api/print/sign', ['type' => 'catalog'])
            ->assertOk()
            ->json('url');
        $this->assertNotEmpty($url);

        // mode=view → dokumen HTML dengan tombol Print + skrip auto-print.
        $this->get($url)
            ->assertOk()
            ->assertHeader('content-type', 'text/html; charset=UTF-8')
            ->assertSee('id="__pbtn"', false)
            ->assertSee('/js/print-auto.js', false)
            ->assertSee('Brownies');

        // mode=raw → PDF asli.
        $this->get($this->rawUrl(['type' => 'catalog', 'org' => $org->id]))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');
    }

    public function test_sign_viewer_and_raw_corporate_invoice(): void
    {
        [$org, $owner] = $this->makeStore();
        $po = $this->makePo($org);

        $url = $this->actingAs($owner, 'sanctum')
            ->postJson('/api/print/sign', ['type' => 'po-corporate', 'id' => $po->id])
            ->assertOk()
            ->json('url');

        $this->get($url)
            ->assertOk()
            ->assertHeader('content-type', 'text/html; charset=UTF-8')
            ->assertSee('id="__pbtn"', false)
            ->assertSee('INVOICE');

        $this->get($this->rawUrl(['type' => 'po-corporate', 'org' => $org->id, 'ids' => [$po->id]]))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');
    }

    public function test_corporate_invoice_v2_viewer_raw_download_and_bulk(): void
    {
        [$org, $owner] = $this->makeStore();
        $po = $this->makePo($org);
        $po->update(['created_by' => $owner->id]);

        $url = $this->actingAs($owner, 'sanctum')
            ->postJson('/api/print/sign', ['type' => 'po-corporate-v2', 'id' => $po->id])
            ->assertOk()
            ->json('url');

        $this->get($url)
            ->assertOk()
            ->assertSee('id="__pbtn"', false)
            ->assertSee('INVOICE')
            ->assertSee('Ditagihkan Kepada')
            ->assertSee('Dibuat Oleh')
            ->assertSee('Brownies');

        $this->get($this->rawUrl(['type' => 'po-corporate-v2', 'org' => $org->id, 'ids' => [$po->id]]))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        $this->actingAs($owner, 'sanctum')
            ->get("/api/purchase-orders/{$po->id}/export-corporate-pdf-v2")
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        $this->actingAs($owner, 'sanctum')
            ->postJson('/api/purchase-orders/bulk-export-pdf', ['ids' => [$po->id], 'format' => 'corporate_v2'])
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');
    }

    public function test_view_renders_html_for_labels_and_bulk(): void
    {
        [$org, $owner] = $this->makeStore();
        $po = $this->makePo($org);

        foreach (['po-labels', 'po-address-labels', 'po-bulk'] as $type) {
            $payload = ['type' => $type, 'ids' => [$po->id]];
            if ($type === 'po-labels') {
                $payload['size'] = '30x20';
            } elseif ($type === 'po-address-labels') {
                $payload['size'] = '100x150';
            } else {
                $payload['format'] = 'receipt';
            }

            $url = $this->actingAs($owner, 'sanctum')
                ->postJson('/api/print/sign', $payload)
                ->assertOk()
                ->json('url');

            $this->get($url)
                ->assertOk()
                ->assertHeader('content-type', 'text/html; charset=UTF-8')
                ->assertSee('id="__pbtn"', false);
        }
    }

    public function test_render_rejects_unsigned_request(): void
    {
        [$org] = $this->makeStore();

        // URL tanpa tanda tangan → 403 dari middleware `signed`.
        $this->get('/api/print/render?type=catalog&org='.$org->id)
            ->assertForbidden();
    }

    public function test_render_rejects_tampered_signature(): void
    {
        [$org, $owner] = $this->makeStore();
        $po = $this->makePo($org);

        $url = $this->actingAs($owner, 'sanctum')
            ->postJson('/api/print/sign', ['type' => 'po-corporate', 'id' => $po->id])
            ->assertOk()
            ->json('url');

        // Ubah salah satu parameter setelah ditandatangani → signature invalid.
        $tampered = str_replace('po-corporate', 'po-invoice', $url);
        $this->get($tampered)->assertForbidden();
    }

    public function test_sign_rejects_po_from_other_org(): void
    {
        [, $ownerA] = $this->makeStore();
        // Org B dengan PO sendiri.
        $orgB = Organization::create(['name' => 'Toko Lain', 'slug' => 'toko-lain']);
        $poB = $this->makePo($orgB);

        // User org A minta tanda tangan untuk PO org B → 404 (global scope menyaring).
        $this->actingAs($ownerA, 'sanctum')
            ->postJson('/api/print/sign', ['type' => 'po-corporate', 'id' => $poB->id])
            ->assertNotFound();
    }

    public function test_sign_requires_authentication(): void
    {
        $this->postJson('/api/print/sign', ['type' => 'catalog'])
            ->assertUnauthorized();
    }
}
