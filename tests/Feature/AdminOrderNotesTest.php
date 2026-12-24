<?php

namespace Tests\Feature;

use App\Core\Models\Admin;
use App\Core\Models\Customer;
use App\Core\Models\Order;
use App\Core\Models\Store;
use App\Filament\Resources\OrderResource\Pages\ViewOrder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/** Staff must see what the customer typed under "Special instructions". */
class AdminOrderNotesTest extends TestCase
{
    use RefreshDatabase;

    public function test_item_note_is_shown_and_escaped(): void
    {
        $admin = Admin::factory()->create();
        $admin->givePermissionTo(Permission::findOrCreate('manage_orders', 'admin'));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin, 'admin');
        $line = ['item_type' => 'product', 'quantity' => 1, 'price' => 50, 'modifiers' => []];
        $order = Order::factory()->create([
            'customer_id' => Customer::factory()->create()->id,
            'store_id' => Store::factory()->create()->id,
            'items_snapshot' => [
                $line + ['name' => 'Latte', 'note' => "Nut allergy <script>alert('x')</script>"],
                $line + ['name' => 'Mocha', 'note' => '  '],
                $line + ['name' => 'Tea'],
            ],
        ]);

        $html = Livewire::test(ViewOrder::class, ['record' => $order->id])->assertOk()
            ->assertSee('Nut allergy')->assertSee('Tea')
            ->html();

        $this->assertStringNotContainsString('<script>alert(', $html);
        $this->assertSame(1, substr_count($html, __('system.special_instructions') . ':'));
    }
}
