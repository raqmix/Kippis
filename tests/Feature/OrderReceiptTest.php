<?php

namespace Tests\Feature;

use App\Core\Models\Customer;
use App\Core\Models\FoodicsModifier;
use App\Core\Models\FoodicsModifierOption;
use App\Core\Models\Order;
use App\Core\Models\Product;
use App\Core\Models\Store;
use App\Services\Orders\OrderReceiptPdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class OrderReceiptTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;
    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();
        $group = FoodicsModifier::create(['foodics_id' => 'g', 'name_json' => ['en' => 'G'], 'is_active' => true]);
        $milk = FoodicsModifierOption::create([
            'foodics_id' => 'm', 'foodics_modifier_id' => $group->id,
            'name_json' => ['en' => 'Full Cream Milk', 'ar' => 'لبن'], 'price' => 0, 'is_active' => true,
        ]);
        $this->customer = Customer::factory()->create(['name' => "Mo O'Neil & Co"]);
        $this->order = Order::factory()->create([
            'customer_id' => $this->customer->id,
            'store_id' => Store::factory()->create(['name' => 'Smash'])->id,
            'subtotal' => 200, 'discount' => 60, 'total' => 140,
            'items_snapshot' => [[
                'product_id' => null, 'name' => 'Latte', 'quantity' => 2, 'price' => '100.00',
                'modifiers' => [['name' => 'Oat']],
                'configuration' => ['foodics_option_ids' => [$milk->id, 999999]],
            ]],
        ]);
        $this->order->forceFill(['created_at' => '2026-12-23 23:12:00'])->save();
    }

    private function html(): string
    {
        return view('orders.receipt', app(OrderReceiptPdf::class)->data($this->order->fresh()))->render();
    }

    public function test_it_shows_options_cairo_time_and_amounts(): void
    {
        $html = $this->html();

        $this->assertStringContainsString('Oat · Full Cream Milk', $html);
        $this->assertStringContainsString('24 Dec 2026, 1:12 AM', $html);
        $this->assertStringContainsString('EGP 200.00', $html);
        $this->assertStringContainsString('-EGP 60.00', $html);
        $this->assertStringContainsString('EGP 140.00', $html);
        // Escaped once, not twice.
        $this->assertStringContainsString('Mo O&#039;Neil &amp; Co', $html);
        $this->assertStringNotContainsString('&amp;amp;', $html);
    }

    public function test_arabic_text_is_left_out_or_shown_in_english(): void
    {
        $product = Product::factory()->create(['name_json' => ['en' => 'Iced Latte', 'ar' => 'آيس لاتيه']]);
        $this->customer->update(['name' => 'مريم']);
        $this->order->update(['items_snapshot' => [
            ['product_id' => $product->id, 'name' => 'آيس لاتيه', 'quantity' => 1, 'price' => '100.00'],
        ]]);

        $html = $this->html();

        $this->assertStringContainsString('Iced Latte', $html);
        $this->assertDoesNotMatchRegularExpression('/\p{Arabic}/u', $html);
    }

    public function test_the_link_serves_the_pdf_and_stores_nothing(): void
    {
        Storage::fake('public');

        $url = $this->actingAs($this->customer, 'api')
            ->getJson("/api/v1/orders/{$this->order->id}/pdf")
            ->assertOk()->json('data.download_url');
        $this->app['auth']->forgetGuards();

        $response = $this->get($url)->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $response->getContent());
        $this->assertLessThan(150_000, strlen($response->getContent()), 'whole fonts are embedded');
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_the_link_can_not_be_changed_or_used_late(): void
    {
        $url = $this->actingAs($this->customer, 'api')
            ->getJson("/api/v1/orders/{$this->order->id}/pdf")->json('data.download_url');
        $other = Order::factory()->create(['store_id' => $this->order->store_id]);

        $this->get(str_replace("/{$this->order->id}?", "/{$other->id}?", $url))->assertForbidden();
        $this->get(strtok($url, '?'))->assertForbidden();
        $this->travel(11)->minutes();
        $this->get($url)->assertForbidden();
    }

    public function test_someone_elses_order_gives_no_link(): void
    {
        $this->actingAs(Customer::factory()->create(), 'api')
            ->getJson("/api/v1/orders/{$this->order->id}/pdf")->assertNotFound();
    }
}
