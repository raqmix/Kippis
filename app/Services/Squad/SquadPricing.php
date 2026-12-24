<?php

namespace App\Services\Squad;

use App\Core\Models\FoodicsModifierOption;
use App\Core\Models\Modifier;
use App\Core\Models\Product;
use App\Core\Models\SquadCartItem;
use App\Services\CartService;
use App\Support\Money;
use Illuminate\Support\Collection;

/**
 * Prices squad cart lines on the server with the same code as the normal
 * cart (CartService), and turns stored lines into order snapshot lines and
 * readable extras. Client prices are never used.
 */
class SquadPricing
{
    private const MIX_TYPES = ['mix', 'creator_mix'];

    public function __construct(private CartService $cartService) {}

    /**
     * Price a line as sent by the app. Extras are accepted where any app
     * version puts them: top-level `addons` / `foodics_option_ids`, inside
     * `configuration`, or inside `modifiers`.
     *
     * @return array columns for squad_cart_items (no quantity / note)
     * @throws \InvalidArgumentException when a part of the line is not sellable
     */
    public function price(array $dto): array
    {
        $itemType = $dto['item_type'] ?? (($dto['product_kind'] ?? null) === 'mix' ? 'mix' : 'product');
        $modifiers = (array) ($dto['modifiers'] ?? []);
        $configuration = (array) ($dto['configuration'] ?? $modifiers['configuration'] ?? []);

        $optionIds = $this->optionIds($dto, $configuration, $modifiers);
        $this->assertOptionsSellable($optionIds);

        $line = in_array($itemType, self::MIX_TYPES, true)
            ? $this->mixLine($itemType, $dto, $configuration ?: $modifiers, $optionIds)
            : $this->productLine($dto, $configuration, $modifiers, $optionIds);

        return [
            'product_id'    => $line['product_id'],
            'product_kind'  => $line['item_type'] === 'product' ? 'standard' : 'mix',
            'item_type'     => $line['item_type'],
            'ref_id'        => $line['ref_id'] ?? null,
            'name'          => $line['name'],
            'configuration' => $line['configuration'],
            'unit_price'    => Money::toPiasters($line['price']),
        ];
    }

    /** Price a stored line again with today's menu. */
    public function reprice(SquadCartItem $item): array
    {
        return $this->price([
            'product_id'    => $item->product_id,
            'product_kind'  => $item->product_kind,
            'item_type'     => $item->item_type,
            'ref_id'        => $item->ref_id,
            'name'          => $item->name,
            'configuration' => $item->configuration,
            // Lines saved before KIP-42 only have `modifiers`.
            'modifiers'     => $item->configuration === null ? $item->modifiers : null,
        ]);
    }

    /** Same keys as OrderRepository::createFromCart, plus who ordered it. */
    public function snapshotLine(SquadCartItem $item): array
    {
        $image = $item->product?->image;

        return [
            'product_id'      => $item->product_id,
            'item_type'       => $item->item_type ?? 'product',
            'name'            => $item->name ?? $item->product?->getName(app()->getLocale()) ?? 'Unknown',
            'image'           => $image ? (str_starts_with($image, 'http') ? $image : asset('storage/' . $image)) : null,
            'quantity'        => $item->quantity,
            'price'           => Money::piastersToDecimalString($item->unit_price),
            'modifiers'       => null,
            'configuration'   => $item->configuration,
            'note'            => $item->note,
            'squad_member_id' => $item->squad_member_id,
        ];
    }

    /**
     * Readable extras per line id: [{type, id, name_en, name_ar, level, price}].
     * `price` is in piasters, per unit, for the chosen level.
     *
     * @param Collection<int, SquadCartItem> $items
     */
    public function extras(Collection $items): array
    {
        $config = $items->mapWithKeys(fn (SquadCartItem $i) => [$i->id => (array) ($i->configuration ?? [])]);

        $optionIds = $config->flatMap(fn ($c) => (array) ($c['foodics_option_ids'] ?? []))->unique();
        $modifierIds = $config->flatMap(fn ($c) => array_merge(
            array_column($this->modifierRows($c), 'id'),
            (array) ($c['extras'] ?? [])
        ))->unique();
        $productIds = $config->flatMap(fn ($c) => (array) ($c['extras'] ?? []))->unique();

        $options = $optionIds->isEmpty() ? collect() : FoodicsModifierOption::whereIn('id', $optionIds)->get()->keyBy('id');
        $modifiers = $modifierIds->isEmpty() ? collect() : Modifier::withTrashed()->whereIn('id', $modifierIds)->get()->keyBy('id');
        $products = $productIds->isEmpty() ? collect() : Product::withTrashed()->whereIn('id', $productIds)->get()->keyBy('id');

        return $config->map(function (array $c) use ($options, $modifiers, $products) {
            $rows = [];
            foreach ($this->modifierRows($c) as $row) {
                if ($m = $modifiers->get($row['id'])) {
                    $rows[] = $this->extraRow('addon', $m, (float) $m->price, $row['level']);
                }
            }
            foreach ((array) ($c['foodics_option_ids'] ?? []) as $id) {
                if ($o = $options->get($id)) {
                    $rows[] = $this->extraRow('option', $o, (float) $o->price, 1);
                }
            }
            foreach ((array) ($c['extras'] ?? []) as $id) {
                if ($p = $products->get($id)) {
                    $rows[] = $this->extraRow('extra', $p, (float) $p->base_price, 1);
                } elseif ($m = $modifiers->get($id)) {
                    $rows[] = $this->extraRow('extra', $m, (float) $m->price, 1);
                }
            }

            return $rows;
        })->all();
    }

    private function productLine(array $dto, array $configuration, array $modifiers, array $optionIds): array
    {
        $product = Product::find($dto['product_id'] ?? 0);
        if (! $product || ! $product->is_active) {
            throw new \InvalidArgumentException('This product is not available right now.');
        }

        $addons = $dto['addons'] ?? $configuration['addons'] ?? $modifiers['addons'] ?? null;
        if ($addons === null && $modifiers !== [] && array_is_list($modifiers)) {
            $addons = $modifiers;
        }
        $addons = array_values(array_map(static function ($addon) {
            $id = is_array($addon) ? ($addon['modifier_id'] ?? $addon['id'] ?? null) : null;
            if (! is_numeric($id)) {
                throw new \InvalidArgumentException('Each addon needs a modifier id.');
            }

            return ['modifier_id' => (int) $id, 'level' => (int) ($addon['level'] ?? 1)];
        }, (array) ($addons ?? [])));

        if (count(array_unique(array_column($addons, 'modifier_id'))) !== count($addons)) {
            throw new \InvalidArgumentException('An addon can only be listed once per item.');
        }

        // Anything else in `modifiers` cannot be priced: refuse it rather
        // than hand out an extra for free.
        $known = ['addons', 'foodics_option_ids', 'configuration'];
        if ($modifiers !== [] && ! array_is_list($modifiers) && array_diff(array_keys($modifiers), $known) !== []) {
            throw new \InvalidArgumentException('These item options are not supported. Please update the app.');
        }

        return $this->cartService->buildProductLine($product, 1, $addons, null, $optionIds);
    }

    private function mixLine(string $itemType, array $dto, array $configuration, array $optionIds): array
    {
        // base_price is a client price kept for old carts; never accept it here.
        unset($configuration['base_price'], $configuration['configuration']);

        if ($optionIds !== []) {
            $configuration = ['foodics_option_ids' => $optionIds];
        } else {
            unset($configuration['foodics_option_ids']);
            $configuration['base_id'] ??= $dto['product_id'] ?? null;
        }

        $name = isset($dto['name']) ? mb_substr((string) $dto['name'], 0, 100) : null;
        $line = $this->cartService->buildMixLine(
            $itemType,
            $configuration,
            1,
            isset($dto['ref_id']) ? (int) $dto['ref_id'] : null,
            $name
        );
        // A mix built from a base has no product of its own in the normal
        // cart; the squad line needs one, so it points at the base.
        $line['product_id'] ??= (int) $configuration['base_id'];

        return $line;
    }

    /** @return int[] unique option ids from every place an app may put them */
    private function optionIds(array $dto, array $configuration, array $modifiers): array
    {
        $ids = array_merge(
            (array) ($dto['foodics_option_ids'] ?? []),
            (array) ($configuration['foodics_option_ids'] ?? []),
            (array) ($modifiers['foodics_option_ids'] ?? []),
        );

        foreach ($ids as $id) {
            if (! is_numeric($id)) {
                throw new \InvalidArgumentException('Option ids must be numbers.');
            }
        }

        return array_values(array_unique(array_map('intval', $ids)));
    }

    private function assertOptionsSellable(array $optionIds): void
    {
        if ($optionIds !== []
            && FoodicsModifierOption::whereIn('id', $optionIds)->where('is_active', true)->count() !== count($optionIds)) {
            throw new \InvalidArgumentException('One of the chosen options is no longer available.');
        }
    }

    /** @return list<array{id:int, level:int}> addons of a product or modifiers of a mix */
    private function modifierRows(array $configuration): array
    {
        $rows = [];
        foreach (array_merge((array) ($configuration['addons'] ?? []), (array) ($configuration['modifiers'] ?? [])) as $row) {
            $id = is_array($row) ? ($row['modifier_id'] ?? $row['id'] ?? null) : null;
            if ($id !== null) {
                $rows[] = ['id' => (int) $id, 'level' => (int) ($row['level'] ?? 1)];
            }
        }

        return $rows;
    }

    private function extraRow(string $type, Modifier|FoodicsModifierOption|Product $model, float $price, int $level): array
    {
        return [
            'type'    => $type,
            'id'      => $model->id,
            'name_en' => $model->getName('en'),
            'name_ar' => $model->getName('ar'),
            'level'   => $level,
            'price'   => Money::toPiasters($price * $level),
        ];
    }
}
