<?php

namespace App\Http\Resources\Api\V1;

use App\Http\Resources\Api\V1\Support\FoodicsOptionList;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CartItemResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $itemType = $this->item_type ?? 'product';

        $base = [
            'id' => $this->id,
            'item_type' => $itemType,
            'name' => $this->name,
            'quantity' => $this->quantity,
            'price' => (float) $this->price,
            'note' => $this->note,
            'foodics_options' => FoodicsOptionList::for($request, $this->configuration),
        ];

        // Handle product items
        if ($itemType === 'product') {
            // Check if full product details should be included (when product.addonModifiers is loaded)
            $includeFullProduct = $this->relationLoaded('product') &&
                                  $this->product &&
                                  $this->product->relationLoaded('addonModifiers');

            if ($includeFullProduct) {
                // Include full product details with allowed_addons
                $base['product'] = [
                    'id' => $this->product->id,
                    'name' => $this->product->getName(app()->getLocale()),
                    'name_ar' => $this->product->getName('ar'),
                    'name_en' => $this->product->getName('en'),
                    'description' => $this->product->getDescription(app()->getLocale()),
                    'description_ar' => $this->product->getDescription('ar'),
                    'description_en' => $this->product->getDescription('en'),
                    'image' => $this->getImageUrl($this->product->image),
                    'base_price' => (float) $this->product->base_price,
                    'category' => $this->product->relationLoaded('category') && $this->product->category ? [
                        'id' => $this->product->category->id,
                        'name' => $this->product->category->getName(app()->getLocale()),
                    ] : null,
                    'external_source' => $this->product->external_source,
                    'allowed_addons' => $this->product->addonModifiers->map(function ($modifier) {
                        return [
                            'id' => $modifier->id,
                            'modifier_id' => $modifier->id,
                            'name' => $modifier->getName(app()->getLocale()),
                            'type' => $modifier->type,
                            'max_level' => $modifier->max_level,
                            'price' => (float) $modifier->price,
                            'is_required' => (bool) ($modifier->pivot->is_required ?? false),
                            'min_select' => $modifier->pivot->min_select ?? null,
                            'max_select' => $modifier->pivot->max_select ?? null,
                        ];
                    })->values(),
                ];
            } else {
                // Include minimal product info (backward compatible)
                $base['product'] = $this->whenLoaded('product', function () {
                    return [
                        'id' => $this->product->id,
                        'name' => $this->product->getName(app()->getLocale()),
                        'image' => $this->getImageUrl($this->product->image),
                    ];
                });
            }

            // Include addons if present in configuration
            if ($this->configuration && isset($this->configuration['addons'])) {
                $base['addons'] = $this->configuration['addons'];
            }

            // Include Foodics option IDs if present in configuration
            if ($this->configuration && !empty($this->configuration['foodics_option_ids'])) {
                $base['foodics_option_ids'] = $this->configuration['foodics_option_ids'];
            }

            // App versions up to 1.0.8 read a line's choices only from
            // `configuration`. Without it they drop the extras and send the
            // line back without them on the next sync.
            $choices = $this->productChoices();
            if ($choices !== null) {
                $base['configuration'] = $choices;
            }

            // Backward compatibility: include modifiers_snapshot if present
            if ($this->modifiers_snapshot) {
                $base['modifiers'] = $this->modifiers_snapshot;
            }
        } else {
            // Handle mix and creator_mix items
            $base['ref_id'] = $this->ref_id;

            if ($this->configuration) {
                $base['configuration'] = $this->configuration;
            }
        }

        return $base;
    }

    /**
     * A product line's choices in the shape mix lines use, or null when it has none.
     */
    private function productChoices(): ?array
    {
        $optionIds = array_map('intval', array_values($this->configuration['foodics_option_ids'] ?? []));
        $modifiers = [];
        foreach ($this->configuration['addons'] ?? [] as $addon) {
            $id = $addon['modifier_id'] ?? $addon['id'] ?? null;
            if ($id !== null) {
                $modifiers[] = ['id' => (int) $id, 'level' => (int) ($addon['level'] ?? 1)];
            }
        }

        if ($optionIds === [] && $modifiers === []) {
            return null;
        }

        return [
            'base_id' => null,
            'extras' => [],
            'modifiers' => $modifiers,
            'foodics_option_ids' => $optionIds,
        ];
    }

    /**
     * Get the image URL, handling both local and external (Foodics) images.
     *
     * @param string|null $image
     * @return string|null
     */
    private function getImageUrl(?string $image): ?string
    {
        if (!$image) {
            return null;
        }

        // If the image is already a full URL (starts with http:// or https://), return as is
        if (str_starts_with($image, 'http://') || str_starts_with($image, 'https://')) {
            return $image;
        }

        // Otherwise, it's a local image, prepend storage path
        return asset('storage/' . $image);
    }
}

