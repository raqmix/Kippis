<?php

namespace App\Http\Controllers;

use App\Core\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;

abstract class Controller
{
    /**
     * Block items a branch has switched off (Foodics per-branch inactive /
     * out of stock, mirrored into product_store.is_available by the
     * catalog sync), items not on its menu, and inactive/draft products.
     *
     * @param  Collection<int, array{product_id: int|null, name: string|null, is_mix?: bool}>  $lines
     * @param  bool  $requireActive  false leaves inactive/draft products to the caller's own check.
     * @return JsonResponse|null  422 ITEMS_UNAVAILABLE, or null when all are available.
     */
    protected function guardItemsAvailableAtStore(Collection $lines, int $storeId, bool $requireActive = true): ?JsonResponse
    {
        [$mixIds, $productIds] = $lines
            ->filter(fn ($line) => ! empty($line['product_id']))
            ->partition(fn ($line) => $line['is_mix'] ?? false)
            ->map(fn ($group) => $group->pluck('product_id')->map(fn ($id) => (int) $id)->unique()->values());
        if ($storeId <= 0 || ($productIds->isEmpty() && $mixIds->isEmpty())) {
            return null;
        }

        $availableIds = Product::query()
            ->whereIn('id', $productIds)
            ->when($requireActive, fn ($q) => $q->active())
            ->availableAtStore($storeId)
            ->pluck('id')
            ->map(fn ($id) => (int) $id);
        $unavailable = $productIds->diff($availableIds)
            ->merge($mixIds->filter(fn (int $id) => $this->isMixUnavailable($id, $storeId, $requireActive)))
            ->unique()
            ->values();

        if ($unavailable->isEmpty()) {
            return null;
        }

        $names = $lines
            ->whereIn('product_id', $unavailable->all())
            ->pluck('name')
            ->filter()
            ->unique()
            ->implode(', ');

        return response()->json([
            'success' => false,
            'error' => [
                'code' => 'ITEMS_UNAVAILABLE',
                'message' => app()->getLocale() === 'ar'
                    ? 'بعض المنتجات غير متاحة في هذا الفرع حالياً: ' . $names
                    : 'Some items are not available at this branch right now: ' . $names,
                'product_ids' => $unavailable->all(),
            ],
        ], 422);
    }

    /**
     * One cart/order line for guardItemsAvailableAtStore(). A mix is checked
     * by the product it is made from: the Foodics "Build Your Mix" product,
     * or its base for mixes built from Kippis ingredients.
     *
     * @return array{product_id: int|null, name: string|null, is_mix: bool}
     */
    protected function availabilityLine(?string $itemType, mixed $productId, mixed $configuration, ?string $name): array
    {
        $isMix = ($itemType ?? 'product') !== 'product';
        if ($isMix && ! $productId) {
            $productId = ! empty($configuration['foodics_option_ids'])
                ? config('mix.foodics_product_id')
                : ($configuration['base_id'] ?? null);
        }

        return [
            'product_id' => $productId ? (int) $productId : null,
            'name' => $name,
            'is_mix' => $isMix,
        ];
    }

    /**
     * Looser than for plain products, to match the mix screen: it also offers
     * the mix at branches with no row of their own, and a branch may have its
     * own product row for the same Foodics product. So a mix is unavailable
     * only when the branch switched it off (or, with $requireActive, when it
     * is inactive everywhere).
     */
    private function isMixUnavailable(int $productId, int $storeId, bool $requireActive): bool
    {
        $foodicsId = Product::whereKey($productId)->value('foodics_id');
        $rows = Product::query()
            ->when($foodicsId, fn ($q) => $q->where('foodics_id', $foodicsId), fn ($q) => $q->whereKey($productId))
            ->when($requireActive, fn ($q) => $q->where('is_active', true))
            ->with(['stores' => fn ($q) => $q->where('stores.id', $storeId)])
            ->get();
        if ($rows->isEmpty()) {
            return $requireActive;
        }

        $switches = $rows->flatMap->stores->map(fn ($store) => (bool) $store->pivot->is_available);

        return $switches->isNotEmpty() && ! $switches->contains(true);
    }
}
