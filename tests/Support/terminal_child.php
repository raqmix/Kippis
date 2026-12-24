<?php

/**
 * One kiosk request in its own PHP process, for KioskTerminalConcurrencyTest.
 * argv: path under /api/v1/kiosk, JSON body, store id, kiosk key, start time, log file.
 * Foodics is a stand-in: it logs the call, then takes half a second to answer.
 */

use App\Events\OrderCreated;
use App\Integrations\Foodics\Services\FoodicsAuthService;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

[, $path, $body, $storeId, $key, $startAt, $log] = $argv;

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->instance('request', Request::create('/'));
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

config(['foodics.mode' => 'live']);
$app->instance(FoodicsAuthService::class, new class extends FoodicsAuthService {
    public function __construct()
    {
    }

    public function getAccessToken(...$args): string
    {
        return 'test-token';
    }
});
Http::fake(function () use ($log) {
    file_put_contents($log, "push\n", FILE_APPEND | LOCK_EX);
    usleep(500000);

    return Http::response(['data' => ['id' => 'fd-order-1', 'check_number' => 4242]], 200);
});
Event::listen(OrderCreated::class, fn () => file_put_contents($log, "created\n", FILE_APPEND | LOCK_EX));

$request = Request::create('/api/v1/kiosk' . $path, 'POST', json_decode($body, true), server: [
    'HTTP_ACCEPT' => 'application/json', 'HTTP_X_STORE_ID' => $storeId, 'HTTP_X_KIOSK_API_KEY' => $key,
]);

time_sleep_until((float) $startAt);
$response = $kernel->handle($request);
echo $response->getStatusCode(), ' ', $response->getContent();
