<?php

namespace Tests\Feature;

use App\Core\Models\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * App versions up to 1.0.9 ask for sort=newest when the customer has not
 * shared a location. A 422 there leaves them without any store to pick.
 */
class StoreListSortTest extends TestCase
{
    use RefreshDatabase;

    public function test_app_without_location_gets_the_store_list(): void
    {
        Store::factory()->create(['name' => 'Smash']);
        Store::factory()->create(['name' => 'Almaza']);

        foreach (['newest', 'popular', 'name'] as $sort) {
            $names = $this->getJson("/api/v1/stores?sort={$sort}&page=1&per_page=15")->assertOk()->json('data.*.name');
            $this->assertSame(['Almaza', 'Smash'], $names, $sort);
        }
    }

    public function test_other_rules_stay(): void
    {
        $this->getJson('/api/v1/stores?sort=nearest')->assertStatus(422)->assertJsonPath('error.code', 'MISSING_COORDINATES');
        $this->getJson('/api/v1/stores?sort=distance')->assertStatus(422);
    }
}
