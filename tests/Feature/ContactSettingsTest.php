<?php

namespace Tests\Feature;

use App\Core\Models\Admin;
use App\Filament\Resources\SettingResource\Pages\ManageSettings;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/** Support contacts typed in the admin must reach the app. */
class ContactSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_contacts_saved_in_the_admin_are_served_to_the_app(): void
    {
        $admin = Admin::factory()->create();
        $admin->givePermissionTo(Permission::findOrCreate('manage_settings', 'admin'));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin, 'admin');

        $page = Livewire::test(ManageSettings::class);
        $page->fillForm(['alert_emails' => 'ops@example.com, nope'])->call('save')->assertHasErrors('data.alert_emails');
        $page->fillForm(['alert_emails' => 'ops@example.com, lead@example.com'])->call('save')->assertHasNoErrors();
        // The Save button, then Enter inside the form.
        foreach (['+20 100 000 0001' => 'callAction', '+20 100 000 0002' => 'call'] as $phone => $how) {
            $page->fillForm(['phone' => $phone, 'whatsapp' => $phone, 'email' => 'help@example.invalid'])
                ->{$how}('save')
                ->assertHasNoErrors();

            $this->getJson('/api/v1/settings/group/contact')->assertOk()
                ->assertExactJson(['success' => true, 'data' => [
                    'email' => 'help@example.invalid', 'phone' => $phone, 'whatsapp' => $phone,
                ]]);
        }
    }
}
