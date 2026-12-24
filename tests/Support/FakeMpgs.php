<?php

namespace Tests\Support;

use App\Services\MastercardPaymentService;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;

/**
 * A small in-memory MPGS: it keeps the money per order, repeats of the same
 * transaction id are idempotent, and answers can be lost before or after
 * the money moved. The real MastercardPaymentService runs on top of it.
 */
class FakeMpgs extends MastercardPaymentService
{
    /** Next cards: frictionless | challenge | not_supported | rejected | resubmit | lost */
    public array $auth = [];
    /** Next PAYs: ok | decline | blocked | lost_before | lost_after | error_500 */
    public array $pay = [];
    /** Next refunds: ok | decline | lost_after */
    public array $refund = [];
    public bool $lookupDown = false;

    /** Runs once while the next PAY / authentication is at the gateway. */
    public ?\Closure $duringPay = null;
    public ?\Closure $duringAuth = null;

    /** @var list<array{op: string, order: string, tx: ?string, body: array}> */
    public array $calls = [];
    /** @var array<string, array{captured: float, refunded: float, status: string, tx: array}> */
    public array $orders = [];

    protected function makeClient(): Client
    {
        return new Client(['handler' => HandlerStack::create(fn (RequestInterface $r) => $this->answer($r))]);
    }

    /** Money the merchant holds over all orders, in EGP. */
    public function balance(): float
    {
        return round(array_sum(array_map(fn ($o) => $o['captured'] - $o['refunded'], $this->orders)), 2);
    }

    public function count(string $op): int
    {
        return count($this->callsTo($op));
    }

    public function callsTo(string $op): array
    {
        return array_values(array_filter($this->calls, fn ($c) => $c['op'] === $op));
    }

    private function answer(RequestInterface $request)
    {
        preg_match('#/order/([^/]+)(?:/transaction/([^/]+))?$#', $request->getUri()->getPath(), $m);
        $order = $m[1];
        $tx    = $m[2] ?? null;
        $body  = json_decode((string) $request->getBody(), true) ?? [];
        $op    = $request->getMethod() === 'GET' ? 'RETRIEVE_ORDER' : $body['apiOperation'];
        $this->calls[] = compact('op', 'order', 'tx', 'body');

        return match ($op) {
            'INITIATE_AUTHENTICATION' => $this->initiate($order, $request),
            'AUTHENTICATE_PAYER'      => $this->authenticate($order),
            'PAY'                     => $this->payOrder($order, $tx, $body, $request),
            'REFUND'                  => $this->refundOrder($order, $tx, $body, $request),
            'RETRIEVE_ORDER'          => $this->retrieve($order, $request),
        };
    }

    private function initiate(string $order, RequestInterface $request)
    {
        $mode = $this->auth[0] ?? 'frictionless';
        $this->orders[$order] ??= ['captured' => 0.0, 'refunded' => 0.0, 'status' => 'AUTHENTICATION_INITIATED', 'tx' => []];
        if (! in_array($mode, ['frictionless', 'challenge', 'rejected'], true)) {
            array_shift($this->auth);
        }

        return match ($mode) {
            'lost'          => $this->lost($request),
            'resubmit'      => $this->json(['response' => ['gatewayRecommendation' => 'RESUBMIT_WITH_ALTERNATIVE_PAYMENT_DETAILS'], 'transaction' => ['authenticationStatus' => 'AUTHENTICATION_UNAVAILABLE']]),
            'not_supported' => $this->json(['response' => ['gatewayRecommendation' => 'PROCEED'], 'transaction' => ['authenticationStatus' => 'AUTHENTICATION_NOT_SUPPORTED']]),
            default         => $this->json(['response' => ['gatewayRecommendation' => 'PROCEED'], 'transaction' => ['authenticationStatus' => 'AUTHENTICATION_AVAILABLE']]),
        };
    }

    private function authenticate(string $order)
    {
        $this->fire('duringAuth');

        return $this->json(match (array_shift($this->auth) ?? 'frictionless') {
            'challenge' => ['transaction' => ['authenticationStatus' => 'AUTHENTICATION_PENDING'], 'authentication' => ['redirect' => ['html' => "<form>challenge {$order}</form>"]]],
            'rejected'  => ['transaction' => ['authenticationStatus' => 'AUTHENTICATION_REJECTED'], 'response' => ['gatewayRecommendation' => 'DO_NOT_PROCEED']],
            default     => ['transaction' => ['authenticationStatus' => 'AUTHENTICATION_SUCCESSFUL'], 'response' => ['gatewayRecommendation' => 'PROCEED']],
        });
    }

    private function payOrder(string $order, string $tx, array $body, RequestInterface $request)
    {
        $this->fire('duringPay');
        if (isset($this->orders[$order]['tx'][$tx])) {
            return $this->json($this->orders[$order]['tx'][$tx]);
        }

        $mode = array_shift($this->pay) ?? 'ok';
        $this->orders[$order] ??= ['captured' => 0.0, 'refunded' => 0.0, 'status' => 'INITIATED', 'tx' => []];

        if ($mode === 'lost_before') {
            return $this->lost($request);
        }
        if ($mode === 'error_500') {
            return $this->json(['error' => ['cause' => 'SERVER_BUSY']], 500);
        }
        if ($mode === 'decline' || $mode === 'blocked') {
            $this->orders[$order]['status'] = 'FAILED';

            return $this->json($this->orders[$order]['tx'][$tx] = [
                'result' => 'FAILURE', 'transaction' => ['type' => 'PAYMENT'],
                'response' => ['gatewayCode' => $mode === 'blocked' ? 'BLOCKED' : 'DECLINED'],
            ]);
        }

        $this->orders[$order]['captured'] += (float) $body['order']['amount'];
        $this->orders[$order]['status'] = 'CAPTURED';
        $this->orders[$order]['tx'][$tx] = ['result' => 'SUCCESS', 'transaction' => ['type' => 'PAYMENT'], 'response' => ['gatewayCode' => 'APPROVED']];

        return $mode === 'lost_after' ? $this->lost($request) : $this->json($this->orders[$order]['tx'][$tx]);
    }

    private function refundOrder(string $order, string $tx, array $body, RequestInterface $request)
    {
        if (isset($this->orders[$order]['tx'][$tx])) {
            return $this->json($this->orders[$order]['tx'][$tx]);
        }

        $mode = array_shift($this->refund) ?? 'ok';
        if ($mode === 'decline') {
            return $this->json($this->orders[$order]['tx'][$tx] = [
                'result' => 'FAILURE', 'transaction' => ['type' => 'REFUND', 'id' => $tx], 'response' => ['gatewayCode' => 'DECLINED'],
            ]);
        }

        $this->orders[$order]['refunded'] += (float) $body['transaction']['amount'];
        $this->orders[$order]['status'] = 'REFUNDED';
        $this->orders[$order]['tx'][$tx] = ['result' => 'SUCCESS', 'transaction' => ['type' => 'REFUND', 'id' => $tx], 'response' => ['gatewayCode' => 'APPROVED']];

        return $mode === 'lost_after' ? $this->lost($request) : $this->json($this->orders[$order]['tx'][$tx]);
    }

    private function retrieve(string $order, RequestInterface $request)
    {
        if ($this->lookupDown) {
            return $this->lost($request);
        }
        $known = $this->orders[$order] ?? null;
        if (! $known) {
            return $this->json(['error' => ['cause' => 'INVALID_REQUEST', 'explanation' => "Unable to find order '{$order}'"], 'result' => 'ERROR'], 400);
        }

        return $this->json([
            'result'              => 'SUCCESS',
            'status'              => $known['status'],
            'totalCapturedAmount' => $known['captured'],
            'totalRefundedAmount' => $known['refunded'],
            'transaction'         => array_values($known['tx']),
        ]);
    }

    private function fire(string $hook): void
    {
        $fn = $this->{$hook};
        $this->{$hook} = null;
        $fn && $fn();
    }

    private function json(array $body, int $status = 200)
    {
        return Create::promiseFor(new Response($status, ['Content-Type' => 'application/json'], json_encode($body)));
    }

    private function lost(RequestInterface $request)
    {
        return Create::rejectionFor(new ConnectException('Operation timed out', $request));
    }
}
