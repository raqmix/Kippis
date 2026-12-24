<?php

use App\Http\Controllers\Api\V1\CustomerAuthController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "api" middleware group. Make something great!
|
*/

Route::middleware('api.locale')->group(function () {

    // ==================== AUTHENTICATION APIs ====================
    Route::prefix('v1/auth')->group(function () {
        // Public routes
        Route::post('/register', [CustomerAuthController::class, 'register']);
        Route::post('/verify', [CustomerAuthController::class, 'verify']);
        Route::post('/login', [CustomerAuthController::class, 'login']);
        Route::post('/forgot-password', [CustomerAuthController::class, 'forgotPassword']);
        Route::post('/reset-password', [CustomerAuthController::class, 'resetPassword']);
        Route::post('/resend-otp', [CustomerAuthController::class, 'resendOtp'])->name('resend-otp');

        // Social authentication routes
        Route::post('/social/google', [CustomerAuthController::class, 'socialLoginGoogle']);
        Route::post('/social/apple', [CustomerAuthController::class, 'socialLoginApple']);

        // Authenticated routes
        Route::middleware('auth:api')->group(function () {
            Route::get('/me', [CustomerAuthController::class, 'me']);
            Route::put('/me', [CustomerAuthController::class, 'update']);
            Route::patch('/me', [CustomerAuthController::class, 'update']);
            Route::post('/logout', [CustomerAuthController::class, 'logout']);
            Route::post('/refresh-token', [CustomerAuthController::class, 'refreshToken']);
            Route::post('/me/partner-code', [CustomerAuthController::class, 'setPartnerCode']);
            Route::post('/fcm-token', [CustomerAuthController::class, 'registerFcmToken']);
            Route::patch('/me/push-preferences', [CustomerAuthController::class, 'updatePushPreferences']);
            Route::delete('/account', [CustomerAuthController::class, 'deleteAccount']);
            // Recovery path for the bug #2 fix: when social-login refuses
            // to auto-link by client email, the user signs in normally
            // and links the provider from profile settings via this
            // authenticated endpoint.
            Route::post('/link-social', [CustomerAuthController::class, 'linkSocial']);
        });
    });

    // ==================== APP CONFIG (public) ====================
    // Small bag of switches the mobile app reads on launch (app offer
    // banner; order streak is added later).
    Route::get('v1/app-config', [\App\Http\Controllers\Api\V1\AppConfigController::class, 'show']);

    // ==================== STORES APIs ====================
    Route::prefix('v1/stores')->group(function () {
        Route::get('/', [\App\Http\Controllers\Api\V1\StoreController::class, 'index']);
        Route::get('/{id}', [\App\Http\Controllers\Api\V1\StoreController::class, 'show']);
    });

    // ==================== HOME & CATALOG APIs ====================
    Route::prefix('v1/catalog')->group(function () {
        // Home API
        Route::get('/home', [\App\Http\Controllers\Api\V1\HomeController::class, 'index']);

        // Categories
        Route::get('/categories', [\App\Http\Controllers\Api\V1\CategoryController::class, 'index']);

        // Products
        Route::get('/products', [\App\Http\Controllers\Api\V1\ProductController::class, 'index']);
        Route::get('/products/{id}', [\App\Http\Controllers\Api\V1\ProductController::class, 'show']);
    });

    // ==================== MIX BUILDER APIs ====================
    Route::prefix('v1/mix')->group(function () {
        Route::get('/options', [\App\Http\Controllers\Api\V1\MixController::class, 'options']);
        Route::post('/preview', [\App\Http\Controllers\Api\V1\MixController::class, 'preview']);
    });

    // ==================== FRAMES APIs ====================
    Route::prefix('v1/frames')->group(function () {
        Route::get('/', [\App\Http\Controllers\Api\V1\FrameController::class, 'index']);
        Route::post('/render', [\App\Http\Controllers\Api\V1\FrameController::class, 'render']);
    });

    // ==================== CART APIs ====================
    Route::middleware('auth:api')->prefix('v1/cart')->group(function () {
        Route::post('/init', [\App\Http\Controllers\Api\V1\CartController::class, 'init']);
        Route::get('/', [\App\Http\Controllers\Api\V1\CartController::class, 'index']);
        Route::post('/items', [\App\Http\Controllers\Api\V1\CartController::class, 'addItem']);
        Route::patch('/items/{id}', [\App\Http\Controllers\Api\V1\CartController::class, 'updateItem']);
        Route::delete('/items/{id}', [\App\Http\Controllers\Api\V1\CartController::class, 'removeItem']);
        // Bulk replace the user's server cart with the client's local
        // cart. Used by the local-first mobile app immediately before
        // promo-apply / checkout so the server is in sync with what
        // the customer sees on-device.
        Route::post('/sync', [\App\Http\Controllers\Api\V1\CartController::class, 'sync']);
        Route::post('/apply-promo', [\App\Http\Controllers\Api\V1\CartController::class, 'applyPromo']);
        Route::post('/remove-promo', [\App\Http\Controllers\Api\V1\CartController::class, 'removePromo']);
        // Loyalty-as-discount: wallet item picker + raw points slider.
        Route::post('/apply-wallet-item',     [\App\Http\Controllers\Api\V1\CartController::class, 'applyWalletItem']);
        Route::post('/remove-wallet-item',    [\App\Http\Controllers\Api\V1\CartController::class, 'removeWalletItem']);
        Route::post('/apply-points-discount', [\App\Http\Controllers\Api\V1\CartController::class, 'applyPointsDiscount']);
        Route::post('/remove-points-discount',[\App\Http\Controllers\Api\V1\CartController::class, 'removePointsDiscount']);
        Route::post('/abandon', [\App\Http\Controllers\Api\V1\CartController::class, 'abandon']);
    });

    // ==================== WALLET PASS (Loyalty membership) ============
    // Mobile-app facing endpoints (auth'd) for fetching the signed
    // .pkpass file (iOS) and the Google Wallet save URL (Android).
    Route::middleware('auth:api')->prefix('v1/wallet')->group(function () {
        Route::get('/state', [\App\Http\Controllers\Api\V1\WalletPassController::class, 'state']);
        Route::get('/apple/pass', [\App\Http\Controllers\Api\V1\WalletPassController::class, 'applePass']);
        Route::get('/google/save-url', [\App\Http\Controllers\Api\V1\WalletPassController::class, 'googleSaveUrl']);
    });

    // Apple PassKit web service. Path shape is fixed by Apple — DO NOT
    // rename. Auth is the Authorization: ApplePass <token> header,
    // validated inside each handler.
    Route::post('/v1/devices/{deviceLib}/registrations/{passType}/{serial}',
        [\App\Http\Controllers\Api\V1\WalletPassController::class, 'registerDevice']);
    Route::delete('/v1/devices/{deviceLib}/registrations/{passType}/{serial}',
        [\App\Http\Controllers\Api\V1\WalletPassController::class, 'unregisterDevice']);
    Route::get('/v1/devices/{deviceLib}/registrations/{passType}',
        [\App\Http\Controllers\Api\V1\WalletPassController::class, 'listUpdates']);
    Route::get('/v1/passes/{passType}/{serial}',
        [\App\Http\Controllers\Api\V1\WalletPassController::class, 'getPass']);
    Route::post('/v1/log',
        [\App\Http\Controllers\Api\V1\WalletPassController::class, 'log']);

    // ==================== PAYMENT METHODS APIs ====================
    Route::prefix('v1/payment-methods')->group(function () {
        Route::get('/', [\App\Http\Controllers\Api\V1\PaymentMethodController::class, 'index']);
        Route::get('/{id}', [\App\Http\Controllers\Api\V1\PaymentMethodController::class, 'show']);
    });

    Route::middleware('auth:api')->prefix('v1/payment')->group(function () {
        Route::post('/mastercard/session', [\App\Http\Controllers\Api\V1\MastercardHostedSessionController::class, 'createSession']);
        Route::post('/apple-pay/merchant-session', [\App\Http\Controllers\Api\V1\ApplePayController::class, 'merchantSession']);
        Route::post('/apple-pay/process', [\App\Http\Controllers\Api\V1\ApplePayController::class, 'process']);
    });

    // 3DS return — no auth, the browser is redirected here by the card issuer
    Route::match(['get', 'post'], 'v1/payment/mastercard/3ds-return/{ref}', [
        \App\Http\Controllers\Api\V1\OrderController::class, 'handle3dsReturn',
    ]);
    Route::match(['get', 'post'], 'v1/payment/mastercard/squad-3ds-return/{ref}', [
        \App\Http\Controllers\Api\V1\SquadController::class, 'handle3dsReturn',
    ]);

    // ==================== ORDERS APIs ====================
    Route::middleware('auth:api')->prefix('v1/orders')->group(function () {
        Route::post('/checkout', [\App\Http\Controllers\Api\V1\OrderController::class, 'checkout']);
        Route::get('/active', [\App\Http\Controllers\Api\V1\OrderController::class, 'activeOrder']);
        Route::get('/last', [\App\Http\Controllers\Api\V1\OrderController::class, 'lastOrder']);
        Route::get('/', [\App\Http\Controllers\Api\V1\OrderController::class, 'index']);
        Route::get('/{id}/pdf', [\App\Http\Controllers\Api\V1\OrderController::class, 'downloadPdf']);
        Route::get('/{id}/tracking', [\App\Http\Controllers\Api\V1\OrderController::class, 'tracking']);
        Route::get('/{id}/status', [\App\Http\Controllers\Api\V1\OrderController::class, 'statusPoll']);
        Route::get('/{id}/labels', [\App\Http\Controllers\Api\V1\LabelController::class, 'index']);
        Route::get('/{id}/labels/{item}', [\App\Http\Controllers\Api\V1\LabelController::class, 'show']);
        Route::post('/{id}/frame-image', [\App\Http\Controllers\Api\V1\OrderController::class, 'attachFrameImage']);
        Route::post('/{order}/rating', [\App\Http\Controllers\Api\V1\OrderRatingController::class, 'store']);
        Route::get('/{order}/rating', [\App\Http\Controllers\Api\V1\OrderRatingController::class, 'show']);
        Route::get('/{id}', [\App\Http\Controllers\Api\V1\OrderController::class, 'show']);
        Route::post('/{id}/reorder', [\App\Http\Controllers\Api\V1\OrderController::class, 'reorder']);
    });
    Route::get('/download-receipt/{order}', [\App\Http\Controllers\Api\V1\OrderController::class, 'receipt'])
        ->middleware('signed')->name('download.receipt');

    // ==================== LOYALTY APIs ====================
    Route::middleware('auth:api')->prefix('v1/loyalty')->group(function () {
        Route::get('/', [\App\Http\Controllers\Api\V1\LoyaltyController::class, 'index']);
        // Redeem rewards system. items lists available rewards for the
        // current branch; claim spends points → wallet entry; wallet
        // returns the customer's claimed-but-unused freebies.
        Route::get('/redeem-items',           [\App\Http\Controllers\Api\V1\RedeemController::class, 'items']);
        Route::post('/redeem-items/claim',    [\App\Http\Controllers\Api\V1\RedeemController::class, 'claim']);
        Route::get('/wallet-items',           [\App\Http\Controllers\Api\V1\RedeemController::class, 'wallet']);
    });

    // ==================== REWARDS WALLET ====================
    Route::middleware('auth:api')->prefix('v1/rewards')->group(function () {
        Route::get('/', [\App\Http\Controllers\Api\V1\RewardsController::class, 'index']);
    });

    // ==================== QR CODES APIs ====================
    Route::middleware('auth:api')->prefix('v1/qr-receipts')->group(function () {
        Route::post('/scan', [\App\Http\Controllers\Api\V1\QrReceiptController::class, 'scan']);
    });

    // ==================== CMS PAGES APIs ====================
    Route::prefix('v1/pages')->group(function () {
        Route::get('/', [\App\Http\Controllers\Api\V1\PageController::class, 'index']);
        Route::get('/type/{type}', [\App\Http\Controllers\Api\V1\PageController::class, 'getByType']);
        Route::get('/slug/{slug}', [\App\Http\Controllers\Api\V1\PageController::class, 'showBySlug']);
        Route::get('/{id}', [\App\Http\Controllers\Api\V1\PageController::class, 'show']);
    });

    // ==================== SETTINGS APIs ====================
    Route::prefix('v1/settings')->group(function () {
        Route::get('/', [\App\Http\Controllers\Api\V1\SettingController::class, 'index']);
        Route::get('/list', [\App\Http\Controllers\Api\V1\SettingController::class, 'list']);
        Route::get('/group/{group}', [\App\Http\Controllers\Api\V1\SettingController::class, 'getByGroup']);
        Route::get('/key/{key}', [\App\Http\Controllers\Api\V1\SettingController::class, 'getByKey']);
        Route::post('/keys', [\App\Http\Controllers\Api\V1\SettingController::class, 'getByKeys']);
    });

    // ==================== APP LINKS ====================
    // Public — the website + any other surface renders "download the app"
    // CTAs off this. All fields editable from Filament without a deploy.
    Route::get('v1/app-links', [\App\Http\Controllers\Api\V1\AppLinksController::class, 'index']);

    // ==================== OFFERS ====================
    // Public — customer-facing list of active promos that ops has
    // toggled `visible_to_customer=true` on. Distinct from
    // /v1/promotions (image banners) — this returns actionable discount
    // details (percentage/fixed/free-item/etc.) with terms.
    Route::get('v1/offers', [\App\Http\Controllers\Api\V1\OfferController::class, 'index']);

    // ==================== SPEND REWARDS ====================
    // Customer-facing spend-milestone rewards. Auth-only — a customer's
    // progress toward each active tier + their held vouchers, plus the
    // pick endpoint that locks in which products they want for a
    // voucher's choice groups. v1 stops at "picked" — staff fulfill at
    // pickup; auto-inject-to-cart is a v2 iteration.
    Route::middleware('auth:api')->prefix('v1/spend-rewards')->group(function () {
        Route::get('/', [\App\Http\Controllers\Api\V1\SpendRewardController::class, 'index']);
        Route::post('/{id}/pick', [\App\Http\Controllers\Api\V1\SpendRewardController::class, 'pick']);
    });

    // ==================== PROMOTIONS APIs ====================
    Route::prefix('v1/promotions')->group(function () {
        Route::get('/', [\App\Http\Controllers\Api\V1\PromotionController::class, 'index']);
        Route::get('/{id}', [\App\Http\Controllers\Api\V1\PromotionController::class, 'show']);
    });

    // ==================== EVENT REQUESTS APIs ====================
    Route::middleware('auth:api')->prefix('v1/event-requests')->group(function () {
        Route::post('/', [\App\Http\Controllers\Api\V1\EventRequestController::class, 'store']);
    });

    // ==================== SUPPORT TICKETS APIs ====================
    Route::prefix('v1/support')->group(function () {
        Route::post('/tickets', [\App\Http\Controllers\Api\V1\SupportTicketController::class, 'store']);
        Route::get('/tickets', [\App\Http\Controllers\Api\V1\SupportTicketController::class, 'index']);
        Route::get('/tickets/{id}', [\App\Http\Controllers\Api\V1\SupportTicketController::class, 'show']);
    });

    // ==================== KIOSK APIs ====================
    // StartSession is required for the session-keyed kiosk cart to persist across
    // requests; the default `api` group does not start sessions.
    Route::middleware([\Illuminate\Session\Middleware\StartSession::class, 'kiosk.auth'])->prefix('v1/kiosk')->group(function () {
        // Catalog
        Route::get('/home', [\App\Http\Controllers\Api\V1\Kiosk\KioskCatalogController::class, 'home']);
        Route::get('/categories', [\App\Http\Controllers\Api\V1\Kiosk\KioskCatalogController::class, 'categories']);
        Route::get('/products', [\App\Http\Controllers\Api\V1\Kiosk\KioskCatalogController::class, 'products']);
        Route::get('/products/{id}', [\App\Http\Controllers\Api\V1\Kiosk\KioskCatalogController::class, 'product']);

        // Cart
        Route::post('/cart/init', [\App\Http\Controllers\Api\V1\Kiosk\KioskCartController::class, 'init']);
        Route::get('/cart', [\App\Http\Controllers\Api\V1\Kiosk\KioskCartController::class, 'index']);
        Route::post('/cart/items', [\App\Http\Controllers\Api\V1\Kiosk\KioskCartController::class, 'addItem']);
        Route::patch('/cart/items/{id}', [\App\Http\Controllers\Api\V1\Kiosk\KioskCartController::class, 'updateItem']);
        Route::delete('/cart/items/{id}', [\App\Http\Controllers\Api\V1\Kiosk\KioskCartController::class, 'removeItem']);
        Route::post('/cart/apply-promo', [\App\Http\Controllers\Api\V1\Kiosk\KioskCartController::class, 'applyPromo']);
        Route::post('/cart/remove-promo', [\App\Http\Controllers\Api\V1\Kiosk\KioskCartController::class, 'removePromo']);
        Route::post('/cart/abandon', [\App\Http\Controllers\Api\V1\Kiosk\KioskCartController::class, 'abandon']);

        // Orders
        Route::post('/orders/checkout', [\App\Http\Controllers\Api\V1\Kiosk\KioskOrderController::class, 'checkout']);

        // Card terminal next to the kiosk (KIP-43)
        Route::get('/terminal', [\App\Http\Controllers\Api\V1\Kiosk\KioskTerminalPaymentController::class, 'config']);
        Route::prefix('/orders/{id}')->whereNumber('id')->controller(\App\Http\Controllers\Api\V1\Kiosk\KioskTerminalPaymentController::class)->group(function () {
            Route::post('/terminal-attempts', 'start');
            // KioskAuth lets these through for a store that was switched off.
            Route::name('kiosk.open-payment.')->group(function () {
                Route::post('/terminal-attempts/{attemptId}/result', 'result')->name('result');
                Route::get('/payment', 'show')->name('show');
                Route::post('/payment/pay-at-cashier', 'payAtCashier')->name('pay-at-cashier');
                Route::post('/payment/cancel', 'cancel')->name('cancel');
            });
        });

        // Payment Methods
        Route::get('/payment-methods', [\App\Http\Controllers\Api\V1\Kiosk\KioskPaymentMethodController::class, 'index']);
        Route::get('/payment-methods/{id}', [\App\Http\Controllers\Api\V1\Kiosk\KioskPaymentMethodController::class, 'show']);

        // Reorder (Scan Wallet)
        Route::get('/reorder/scan',    [\App\Http\Controllers\Api\V1\Kiosk\KioskReorderController::class, 'scan']);
        Route::post('/reorder/confirm', [\App\Http\Controllers\Api\V1\Kiosk\KioskReorderController::class, 'confirm']);

        // Top Picks
        Route::get('/top-picks', [\App\Http\Controllers\Api\V1\Kiosk\KioskTopPicksController::class, 'index']);

        // Creator Drops
        Route::get('/drops', [\App\Http\Controllers\Api\V1\Kiosk\KioskDropController::class, 'index']);
    });

    // ==================== ADMIN API ====================
    Route::middleware('auth:admin')->prefix('admin')->group(function () {
        // Refunds & Voids
        Route::prefix('orders/{order}')->group(function () {
            Route::post('/void',    [\App\Http\Controllers\Api\Admin\RefundController::class, 'void']);
            Route::post('/refund',  [\App\Http\Controllers\Api\Admin\RefundController::class, 'refund']);
            Route::get('/refunds',  [\App\Http\Controllers\Api\Admin\RefundController::class, 'history']);
        });

        // Payment Reconciliation
        Route::prefix('reconciliation')->group(function () {
            Route::get('/',                   [\App\Http\Controllers\Api\Admin\ReconciliationController::class, 'report']);
            Route::post('/mark-reconciled',   [\App\Http\Controllers\Api\Admin\ReconciliationController::class, 'markReconciled']);
            Route::get('/export',             [\App\Http\Controllers\Api\Admin\ReconciliationController::class, 'export']);
        });

        // Queue Screen
        Route::get('stores/{store}/queue',             [\App\Http\Controllers\Api\Admin\QueueController::class, 'index']);
        Route::post('orders/{order}/transition',       [\App\Http\Controllers\Api\Admin\QueueController::class, 'transition']);

        // Analytics
        Route::prefix('analytics')->group(function () {
            Route::get('/export',  [\App\Http\Controllers\Api\Admin\AnalyticsController::class, 'export']);
            Route::get('/summary', [\App\Http\Controllers\Api\Admin\AnalyticsController::class, 'summary']);
        });
    });

    // Content Slots
    Route::get('/v1/content-slots', [\App\Http\Controllers\Api\V1\ContentSlotController::class, 'index']);

    // Creator Drops & Creators (public)
    Route::get('/v1/drops', [\App\Http\Controllers\Api\V1\DropController::class, 'index']);
    Route::get('/v1/drops/{drop}', [\App\Http\Controllers\Api\V1\DropController::class, 'show']);
    Route::get('/v1/creators', [\App\Http\Controllers\Api\V1\CreatorController::class, 'index']);
    Route::get('/v1/creators/{creator}', [\App\Http\Controllers\Api\V1\CreatorController::class, 'show']);

    // Widgets & Live Activity data (auth:api optional)
    Route::get('/v1/widgets/data', [\App\Http\Controllers\Api\V1\WidgetDataController::class, 'index']);

    // Referral
    Route::middleware('auth:api')->prefix('v1/referral')->group(function () {
        Route::get('/code', [\App\Http\Controllers\Api\V1\ReferralController::class, 'code']);
        Route::post('/apply', [\App\Http\Controllers\Api\V1\ReferralController::class, 'apply']);
    });

    // Squad Order
    Route::middleware('auth:api')->prefix('v1')->group(function () {
        Route::get('/squad',                                    [\App\Http\Controllers\Api\V1\SquadController::class, 'index']);
        Route::post('/squad',                                   [\App\Http\Controllers\Api\V1\SquadController::class, 'create']);
        Route::post('/squad/join',                              [\App\Http\Controllers\Api\V1\SquadController::class, 'join']);
        Route::get('/squad/{session}',                          [\App\Http\Controllers\Api\V1\SquadController::class, 'show']);
        Route::delete('/squad/{session}',                       [\App\Http\Controllers\Api\V1\SquadController::class, 'cancel']);
        Route::post('/squad/{session}/leave',                   [\App\Http\Controllers\Api\V1\SquadController::class, 'leave']);
        Route::post('/squad/{session}/lock',                    [\App\Http\Controllers\Api\V1\SquadController::class, 'lock']);
        Route::post('/squad/{session}/checkout',                [\App\Http\Controllers\Api\V1\SquadController::class, 'checkout']);
        Route::post('/squad/{session}/pay',                     [\App\Http\Controllers\Api\V1\SquadController::class, 'startPayment']);
        Route::post('/squad/{session}/pay/verify',              [\App\Http\Controllers\Api\V1\SquadController::class, 'verifyPayment']);
        Route::post('/squad/{session}/push-now',                [\App\Http\Controllers\Api\V1\SquadController::class, 'pushNow']);
        Route::post('/squad/{session}/skip-member',             [\App\Http\Controllers\Api\V1\SquadController::class, 'skipMember']);
        Route::post('/squad/{session}/items',                   [\App\Http\Controllers\Api\V1\SquadItemController::class, 'store']);
        Route::put('/squad/{session}/items/{item}',             [\App\Http\Controllers\Api\V1\SquadItemController::class, 'update']);
        Route::delete('/squad/{session}/items/{item}',          [\App\Http\Controllers\Api\V1\SquadItemController::class, 'destroy']);
        Route::get('/squad/{session}/cart',                     [\App\Http\Controllers\Api\V1\SquadCartController::class, 'show']);
    });

    // Order streak (app orders on consecutive days; separate from check-in)
    Route::middleware('auth:api')->get('v1/order-streak', [\App\Http\Controllers\Api\V1\OrderStreakController::class, 'show']);

    // Cup card (KIP-36)
    Route::middleware('auth:api')->get('v1/cup-card', [\App\Http\Controllers\Api\V1\CupCardController::class, 'show']);

    // Daily Check-In Rewards
    Route::middleware('auth:api')->prefix('v1/check-in')->group(function () {
        Route::post('/', [\App\Http\Controllers\Api\V1\CheckInController::class, 'store']);
        Route::get('/status', [\App\Http\Controllers\Api\V1\CheckInController::class, 'status']);
    });

    // Foodics webhooks — authenticated via HMAC signature, not auth:api.
    Route::prefix('v1/webhooks/foodics')->group(function () {
        Route::post('/order-status', [\App\Http\Controllers\Api\V1\FoodicsWebhookController::class, 'orderStatus']);
    });

    // ==================== LEGACY ROUTES (for backward compatibility) ====================
    // Keep old routes working but redirect to new structure
    Route::get('/v1/home', [\App\Http\Controllers\Api\V1\HomeController::class, 'index']);
    Route::prefix('v1/categories')->group(function () {
        Route::get('/', [\App\Http\Controllers\Api\V1\CategoryController::class, 'index']);
    });
    Route::prefix('v1/products')->group(function () {
        Route::get('/', [\App\Http\Controllers\Api\V1\ProductController::class, 'index']);
        Route::get('/{id}', [\App\Http\Controllers\Api\V1\ProductController::class, 'show']);
    });
    Route::prefix('v1/qr')->group(function () {
        Route::post('/scan', [\App\Http\Controllers\Api\V1\QrReceiptController::class, 'scan']);
    });
    Route::prefix('v1/support-tickets')->group(function () {
        Route::post('/', [\App\Http\Controllers\Api\V1\SupportTicketController::class, 'store']);
        Route::get('/', [\App\Http\Controllers\Api\V1\SupportTicketController::class, 'index']);
        Route::get('/{id}', [\App\Http\Controllers\Api\V1\SupportTicketController::class, 'show']);
    });
});
