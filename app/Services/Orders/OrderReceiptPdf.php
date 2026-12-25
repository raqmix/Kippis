<?php

namespace App\Services\Orders;

use App\Core\Models\FoodicsModifierOption;
use App\Core\Models\Order;
use App\Core\Models\Product;
use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as PdfDocument;

/**
 * The receipt a customer opens in the app and staff download in the admin.
 *
 * Always in English: dompdf can't join Arabic letters or run them right to
 * left, so Arabic text would print as loose, reversed letters.
 */
class OrderReceiptPdf
{
    public function make(Order $order): PdfDocument
    {
        return Pdf::loadView('orders.receipt', $this->data($order))
            ->setPaper('a5', 'portrait')
            // Embed only the letters used, not whole fonts (about 0.9 MB).
            ->setOption('isFontSubsettingEnabled', true);
    }

    /** @return array<string, mixed> */
    public function data(Order $order): array
    {
        $order->loadMissing(['store', 'customer', 'promoCode', 'paymentMethod']);

        return [
            'order' => $order,
            'storeName' => $this->printable($order->store?->name) ?? 'Kippis',
            'storeAddress' => $this->printable($order->store?->address),
            'customerName' => $this->printable($order->customer?->name),
            'placedAt' => $order->created_at->copy()
                ->setTimezone(config('core.business_timezone', 'Africa/Cairo'))
                ->format('j M Y, g:i A'),
            'paidWith' => $order->paymentMethod?->name ?? ucfirst((string) $order->payment_method),
            'lines' => $this->lines($order),
            'logo' => 'data:image/svg+xml;base64,'.base64_encode(
                file_get_contents(resource_path('views/orders/logo.svg'))
            ),
        ];
    }

    /** @return array<int, array{name: string, extras: string[], quantity: int, total: float}> */
    private function lines(Order $order): array
    {
        $items = collect($order->items_snapshot ?? []);
        $optionIds = fn (array $item) => array_filter(
            (array) ($item['configuration']['foodics_option_ids'] ?? []),
            'is_numeric'
        );
        $options = FoodicsModifierOption::whereIn('id', $items->flatMap($optionIds)->unique()->values())
            ->get()->keyBy('id');
        // For lines ordered in Arabic, whose saved name is Arabic.
        $products = Product::whereIn('id', $items->pluck('product_id')->filter()->unique())->get()->keyBy('id');

        return $items->map(function (array $item) use ($optionIds, $options, $products) {
            $extras = [];
            foreach ((array) ($item['modifiers'] ?? []) as $modifier) {
                $extras[] = is_array($modifier) ? ($modifier['name'] ?? null) : null;
            }
            foreach ($optionIds($item) as $id) {
                $extras[] = $options->get((int) $id)?->getName('en');
            }
            $quantity = (int) ($item['quantity'] ?? 1);

            return [
                'name' => $this->printable($item['name'] ?? $item['product_name'] ?? null)
                    ?? $this->printable($products->get($item['product_id'] ?? null)?->getName('en'))
                    ?? 'Item',
                'extras' => array_values(array_filter(array_map(
                    fn ($name) => is_string($name) ? $this->printable($name) : null,
                    $extras
                ))),
                'quantity' => $quantity,
                'total' => (float) ($item['price'] ?? 0) * $quantity,
            ];
        })->all();
    }

    /** Null for empty text and for Arabic, which the PDF can't print properly. */
    private function printable(?string $text): ?string
    {
        $text = trim((string) $text);

        return $text === '' || preg_match('/\p{Arabic}/u', $text) ? null : $text;
    }
}
