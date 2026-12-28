<?php

namespace App\Http\Controllers\Api\V1\Kiosk;

use App\Exceptions\AppOnlyProductException;
use App\Http\Controllers\Concerns\HandlesKioskItems;
use App\Http\Controllers\Controller;
use App\Http\Exceptions\ApiException;
use App\Services\Kiosk\KioskMemberService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * KIP-51: a customer scans their app QR at the kiosk. The QR token is a
 * bearer secret, so both routes are POST and nothing here logs the request.
 *
 * @group Kiosk Member APIs
 */
class KioskMemberController extends Controller
{
    use HandlesKioskItems;

    /** Per minute, per store and IP. One scan per customer; the quote runs on every cart change. */
    private const SCANS_PER_MINUTE = 30;

    private const QUOTES_PER_MINUTE = 120;

    public function __construct(private KioskMemberService $members) {}

    /**
     * Who is this, how many points, and which gifts can this kiosk apply?
     *
     * @bodyParam qr string required The customer's wallet QR token.
     */
    public function scan(Request $request): JsonResponse
    {
        if ($limited = $this->throttle($request, 'scan', self::SCANS_PER_MINUTE)) {
            return $limited;
        }

        $data = $request->validate(['qr' => 'required|string|max:255']);

        return $this->answer(fn () => $this->members->scan(
            $this->members->walletForQr($data['qr']),
            $request->attributes->get('kiosk_store'),
        ));
    }

    /**
     * Price the cart with the customer's points and gift. Writes nothing.
     *
     * @bodyParam qr string required The customer's wallet QR token.
     * @bodyParam items array required Same shape as the checkout.
     * @bodyParam promo_code string optional
     * @bodyParam points int optional Points to spend; lowered to max_points when higher.
     * @bodyParam gift object optional {kind: redeem_item|wallet, id}
     */
    public function quote(Request $request): JsonResponse
    {
        if ($limited = $this->throttle($request, 'quote', self::QUOTES_PER_MINUTE)) {
            return $limited;
        }

        $request->validate([
            'qr' => 'required|string|max:255',
            'promo_code' => 'nullable|string|max:50',
        ] + $this->kioskItemRules() + $this->kioskMemberRules());

        $store = $request->attributes->get('kiosk_store');
        $items = $request->input('items');
        if ($unavailable = $this->guardKioskItems($items, (int) $store->id)) {
            return $unavailable;
        }

        return $this->answer(fn () => $this->members->quote(
            $this->members->walletForQr($request->input('qr')),
            $store,
            $items,
            $request->input('promo_code'),
            (int) $request->input('points', 0),
            $this->kioskGift($request->input('gift')),
        ));
    }

    /**
     * Not the `throttle` middleware: Laravel sorts that one before
     * kiosk.auth, where the store is not known yet.
     */
    private function throttle(Request $request, string $name, int $perMinute): ?JsonResponse
    {
        $key = "kiosk-member-{$name}|" . $request->attributes->get('kiosk_store')->id . '|' . $request->ip();
        if (RateLimiter::tooManyAttempts($key, $perMinute)) {
            return apiError('TOO_MANY_REQUESTS', 'too_many_requests', 429)
                ->header('Retry-After', (string) RateLimiter::availableIn($key));
        }
        RateLimiter::hit($key);

        return null;
    }

    private function answer(callable $data): JsonResponse
    {
        try {
            return apiSuccess($data());
        } catch (ApiException $e) {
            return apiError($e->getErrorCode(), $e->getMessage(), $e->getStatusCode());
        } catch (AppOnlyProductException) {
            return apiError('APP_ONLY_PRODUCT', 'app_only_product', 422);
        } catch (\InvalidArgumentException $e) {
            return apiError('INVALID_DATA', $e->getMessage(), 400);
        } catch (\Throwable $e) {
            // Class and place only: a database message carries customer data.
            Log::error('KIOSK_MEMBER_FAILED', [
                'error_class' => $e::class,
                'at' => basename($e->getFile()) . ':' . $e->getLine(),
            ]);

            return apiError('ERROR', 'kiosk_member_failed', 500);
        }
    }
}
