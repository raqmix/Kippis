<?php

namespace App\Http\Controllers\Concerns;

use App\Services\Kiosk\KioskMemberService;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\Rule;

/** The items of a kiosk cart, checked the same way by checkout and member quote. */
trait HandlesKioskItems
{
    protected function kioskItemRules(): array
    {
        // items.*.price is accepted for backward compatibility but ignored —
        // prices are recomputed server-side.
        return [
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'nullable|integer|exists:products,id',
            'items.*.item_type' => 'required|string|in:product,mix,creator_mix',
            'items.*.name' => 'required|string|max:255',
            'items.*.quantity' => 'required|integer|min:1',
            'items.*.price' => 'sometimes|nullable|numeric|min:0',
            'items.*.modifiers' => 'nullable|array',
            'items.*.configuration' => 'nullable|array',
            'items.*.note' => 'nullable|string|max:1000',
        ];
    }

    /** @param  string  $prefix  '' for the quote body, 'member.' inside a checkout */
    protected function kioskMemberRules(string $prefix = ''): array
    {
        $gift = "{$prefix}gift";

        return [
            "{$prefix}points" => 'nullable|integer|min:0',
            $gift => 'nullable|array|required_array_keys:kind,id',
            "{$gift}.kind" => ["required_with:{$gift}", 'string', Rule::in(KioskMemberService::GIFT_KINDS)],
            "{$gift}.id" => ["required_with:{$gift}", 'integer', 'min:1'],
        ];
    }

    /** @return array{kind: string, id: int}|null */
    protected function kioskGift(mixed $gift): ?array
    {
        return $gift ? ['kind' => (string) $gift['kind'], 'id' => (int) $gift['id']] : null;
    }

    /**
     * The kiosk caches its catalog, so an item switched off at this
     * branch after the last refresh can still be in the cart.
     * Inactive products keep their existing 400 from the repository.
     */
    protected function guardKioskItems(array $items, int $storeId): ?JsonResponse
    {
        return $this->guardItemsAvailableAtStore(
            collect($items)
                ->map(fn ($item) => $this->availabilityLine(
                    $item['item_type'] ?? null,
                    $item['product_id'] ?? null,
                    $item['configuration'] ?? null,
                    $item['name'] ?? null
                ))
                ->values(),
            $storeId,
            requireActive: false
        );
    }
}
