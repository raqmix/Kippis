<?php

/**
 * One customer request in its own PHP process, for CartPaymentConcurrencyTest.
 * argv: flow (cash|apple_pay|3ds), customer id, start time, charge log file.
 * The gateway is a stand-in: it logs the charge, then takes a second to answer.
 */

use App\Core\Models\Customer;
use App\Core\Models\PaymentMethod;
use App\Services\MastercardPaymentService;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;

[, $flow, $customerId, $startAt, $log] = $argv;

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->instance('request', Request::create('/'));
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

$app->instance(MastercardPaymentService::class, new class($log) extends MastercardPaymentService {
    public function __construct(private string $log)
    {
    }

    public function pay(string $gatewayOrderId, string $transactionId, string $amount, string $currency, string $sessionId, ?string $authenticationTransactionId = null): array
    {
        file_put_contents($this->log, $gatewayOrderId . "\n", FILE_APPEND | LOCK_EX);
        sleep(1);

        return ['success' => true];
    }
});

if ($flow === '3ds') {
    $request = Request::create('/api/v1/payment/mastercard/3ds-return/ord_race', 'POST');
} else {
    $request = Request::create('/api/v1/orders/checkout', 'POST', [
        'payment_method_id' => PaymentMethod::where('code', $flow)->value('id'),
        'mastercard_session_id' => 'S',
    ], server: ['HTTP_ACCEPT' => 'application/json']);
    auth('api')->setUser(Customer::findOrFail($customerId));
}

time_sleep_until((float) $startAt);
$response = $kernel->handle($request);
echo $response->getStatusCode(), ' ', $response->getContent();
