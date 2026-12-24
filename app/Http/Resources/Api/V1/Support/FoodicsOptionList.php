<?php

namespace App\Http\Resources\Api\V1\Support;

use App\Core\Models\FoodicsModifierOption;
use Illuminate\Http\Request;

/**
 * `foodics_options` [{id, name, price}] for cart and order lines, so clients
 * can show what was chosen. Options are cached on the request: prime() with
 * every line first and the whole response costs one query.
 */
class FoodicsOptionList
{
    private const KEY = 'foodics_option_list';

    /** @param iterable<mixed> $configurations each line's `configuration` */
    public static function prime(Request $request, iterable $configurations): void
    {
        $cache = $request->attributes->get(self::KEY, []);

        $missing = [];
        foreach ($configurations as $configuration) {
            foreach (self::ids($configuration) as $id) {
                if (! array_key_exists($id, $cache)) {
                    $missing[$id] = $id;
                }
            }
        }
        if (! $missing) {
            return;
        }

        $found = FoodicsModifierOption::whereIn('id', array_values($missing))->get()->keyBy('id');
        foreach ($missing as $id) {
            $cache[$id] = $found->get($id); // null = deleted option
        }
        $request->attributes->set(self::KEY, $cache);
    }

    /**
     * The line's options in the order chosen. Deleted options are left out;
     * switched-off ones stay, they were part of what was chosen.
     *
     * @return array<int, array{id: int, name: string, price: float}>
     */
    public static function for(Request $request, mixed $configuration): array
    {
        self::prime($request, [$configuration]);
        $cache = $request->attributes->get(self::KEY, []);

        $options = [];
        foreach (self::ids($configuration) as $id) {
            if ($option = $cache[$id] ?? null) {
                $options[] = [
                    'id' => $option->id,
                    'name' => $option->getName(app()->getLocale()),
                    'price' => (float) $option->price,
                ];
            }
        }

        return $options;
    }

    /** @return int[] */
    private static function ids(mixed $configuration): array
    {
        $ids = is_array($configuration) ? ($configuration['foodics_option_ids'] ?? null) : null;

        return is_array($ids) ? array_map('intval', array_values(array_filter($ids, 'is_numeric'))) : [];
    }
}
