<?php

namespace Tests\Unit;

use App\Core\Services\FoodicsSyncService;
use PHPUnit\Framework\TestCase;

class FoodicsGroupAvailabilityTest extends TestCase
{
    private function product(array $groups): array
    {
        return ['id' => 'p1', 'groups' => $groups];
    }

    public function test_switched_off_in_menu_group_is_unavailable(): void
    {
        // Shape returned by Foodics for Candy Cane Hot Chocolate: active in
        // the product, active in the branch, off in the Smash menu group.
        $p = $this->product([
            ['id' => 'd5', 'pivot' => ['is_active' => true]],
            ['id' => 'smash', 'pivot' => ['is_active' => false]],
        ]);

        $this->assertFalse(FoodicsSyncService::isActiveInGroup($p, 'smash'));
        $this->assertTrue(FoodicsSyncService::isActiveInGroup($p, 'd5'));
    }

    public function test_missing_data_means_available(): void
    {
        $this->assertTrue(FoodicsSyncService::isActiveInGroup(['id' => 'p1'], 'smash'));
        $this->assertTrue(FoodicsSyncService::isActiveInGroup($this->product([]), null));
        $this->assertTrue(FoodicsSyncService::isActiveInGroup($this->product([['id' => 'other', 'pivot' => ['is_active' => false]]]), 'smash'));
    }
}
