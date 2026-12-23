<?php

namespace Tests\Feature;

use App\Core\Models\Admin;
use App\Core\Models\Customer;
use App\Core\Models\SupportReply;
use App\Core\Models\SupportTicket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SupportTicketAccessTest extends TestCase
{
    use RefreshDatabase;

    public static function routes(): array
    {
        return [['/api/v1/support/tickets'], ['/api/v1/support-tickets']];
    }

    private function ticket(?Customer $customer, string $email = 'a@example.test'): SupportTicket
    {
        return SupportTicket::create([
            'name' => 'Test', 'email' => $email, 'subject' => 'S', 'message' => 'M',
            'status' => 'open', 'priority' => 'medium', 'customer_id' => $customer?->id,
        ]);
    }

    #[DataProvider('routes')]
    public function test_reading_requires_login(string $url): void
    {
        $ticket = $this->ticket(null);

        foreach ([$url, "{$url}?email=a@example.test", "{$url}/{$ticket->id}"] as $path) {
            $this->getJson($path)
                ->assertStatus(401)
                ->assertJsonPath('error.code', 'AUTHENTICATION_REQUIRED');
        }
    }

    #[DataProvider('routes')]
    public function test_customer_sees_only_own_tickets(string $url): void
    {
        $me = Customer::factory()->create();
        $mine = $this->ticket($me);
        $other = $this->ticket(Customer::factory()->create(), 'other@example.test');
        $guest = $this->ticket(null, 'other@example.test');

        $this->actingAs($me, 'api');
        $this->getJson("{$url}?email=other@example.test")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $mine->id);
        $this->getJson("{$url}/{$mine->id}")->assertOk()->assertJsonPath('data.id', $mine->id);
        $this->getJson("{$url}/{$other->id}")->assertStatus(404);
        $this->getJson("{$url}/{$guest->id}")->assertStatus(404);
    }

    #[DataProvider('routes')]
    public function test_internal_replies_are_not_returned(string $url): void
    {
        $me = Customer::factory()->create();
        $ticket = $this->ticket($me);
        $admin = Admin::factory()->create();
        SupportReply::create(['ticket_id' => $ticket->id, 'admin_id' => $admin->id, 'message' => 'staff only', 'is_internal' => true]);
        SupportReply::create(['ticket_id' => $ticket->id, 'admin_id' => $admin->id, 'message' => 'hello', 'is_internal' => false]);

        $res = $this->actingAs($me, 'api')->getJson("{$url}/{$ticket->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data.replies')
            ->assertJsonPath('data.replies.0.message', 'hello');
        $this->assertStringNotContainsString('staff only', $res->getContent());
    }

    #[DataProvider('routes')]
    public function test_guest_can_still_create_a_ticket(string $url): void
    {
        $this->postJson($url, ['name' => 'G', 'email' => 'g@example.test', 'subject' => 'S', 'message' => 'M'])
            ->assertStatus(201);
    }
}
