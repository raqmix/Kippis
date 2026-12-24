<?php

namespace Tests\Feature;

use App\Core\Models\FoodicsModifier;
use App\Core\Models\FoodicsModifierOption;
use App\Core\Services\FoodicsSyncService;
use App\Integrations\Foodics\DTOs\FoodicsResponseDTO;
use App\Integrations\Foodics\Services\FoodicsClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

/** Foodics still lists deleted extras as active, then refuses orders that contain them. */
class FoodicsDeletedOptionsTest extends TestCase
{
    use RefreshDatabase;

    private function sync(array $groups): void
    {
        $client = Mockery::mock(FoodicsClient::class);
        $client->shouldReceive('get')->andReturn(FoodicsResponseDTO::success(['data' => $groups]));
        $this->app->instance(FoodicsClient::class, $client);

        $result = $this->app->make(FoodicsSyncService::class)->syncModifiers('live');
        $this->assertSame([], $result['errors']);
    }

    private function option(string $id, array $extra = []): array
    {
        return $extra + ['id' => $id, 'name' => $id, 'price' => 30, 'is_active' => true, 'deleted_at' => null];
    }

    private function active(string $id): bool
    {
        return FoodicsModifierOption::where('foodics_id', $id)->sole()->is_active;
    }

    public function test_deleted_options_leave_the_menu_and_come_back_when_restored(): void
    {
        $gone = ['deleted_at' => '2026-03-21 17:02:25'];
        $group = fn (array $decaf) => [['id' => 'shots', 'name' => 'Shots', 'deleted_at' => null, 'options' => [
            $this->option('decaf', $decaf), $this->option('double'), $this->option('off', ['is_active' => false]),
        ]]];

        $this->sync($group([]));
        $this->assertTrue($this->active('decaf'));

        $this->sync($group($gone));
        $this->assertFalse($this->active('decaf'));
        $this->assertTrue($this->active('double'));
        $this->assertFalse($this->active('off'));
        $this->assertSame(['double'], FoodicsModifier::sole()->activeOptions->pluck('foodics_id')->all());

        $this->sync($group([]));
        $this->assertTrue($this->active('decaf'));
    }

    public function test_options_of_a_deleted_group_are_off(): void
    {
        $this->sync([['id' => 'old', 'name' => 'Old', 'deleted_at' => '2026-03-21 17:02:25', 'options' => [$this->option('x')]]]);

        $this->assertFalse($this->active('x'));
    }
}
