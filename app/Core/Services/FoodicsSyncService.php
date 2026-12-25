<?php

namespace App\Core\Services;

use App\Core\Models\Category;
use App\Core\Models\Product;
use App\Core\Models\FoodicsModifier;
use App\Core\Models\FoodicsModifierOption;
use App\Core\Models\Store;
use App\Integrations\Foodics\Services\FoodicsClient;
use Illuminate\Support\Facades\Log;

class FoodicsSyncService
{
    /**
     * Upper bound on pages any single paginated sweep will fetch. At 100
     * per page this is far above any real catalog, so it never truncates
     * legitimate data — it exists so a malformed pagination response
     * cannot turn a loop into an unbounded request source.
     */
    private const MAX_PAGES_PER_SWEEP = 50;

    public function __construct(
        private FoodicsClient $foodicsClient
    ) {
    }

    /**
     * Sync categories from Foodics.
     *
     * @param string|null $mode 'sandbox' or 'live', null to use config default
     */
    public function syncCategories(?string $mode = null): array
    {
        $synced = 0;
        $updated = 0;
        $errors = [];

        // Default to sandbox for testing
        $mode = $mode ?? config('foodics.mode', 'sandbox');

        // Build the allow-list of category foodics_ids that appear in at
        // least one of OUR Kippis-app menu groups. Categories outside this
        // set never get pulled, mirroring the per-branch group-scoped
        // catalog model — Foodics carries empty/seasonal/back-office
        // categories that we don't want surfacing in the customer app.
        // Falls back to "no filter" (legacy behavior) when no Kippis stores
        // have a menu group configured yet, so first-time installs still
        // bootstrap fine.
        $allowedCategoryIds = $this->collectCategoryIdsFromKippisGroups($mode);
        Log::info('Foodics categories sync allow-list', [
            'allowed_count' => $allowedCategoryIds === null ? 'unfiltered' : count($allowedCategoryIds),
        ]);

        try {
            $page = 1;
            $hasMore = true;

            while ($hasMore && $page <= self::MAX_PAGES_PER_SWEEP) {
                $response = $this->foodicsClient->get('v5/categories', \App\Integrations\Foodics\DTOs\FoodicsQueryParamsDTO::fromArray([
                    'page' => $page,
                    'per_page' => 50,
                ]), $mode);

                if (!$response->ok) {
                    $errorMessage = "Failed to fetch categories page {$page}";
                    if ($response->error) {
                        $errorMessage .= ": " . ($response->error->message ?? 'Unknown error');
                    }
                    $errors[] = $errorMessage;
                    Log::error('Foodics categories sync failed', [
                        'page' => $page,
                        'status_code' => $response->status_code,
                        'error' => $response->error,
                        'response_data' => $response->data,
                    ]);
                    break;
                }

                $data = $response->data ?? [];
                $categories = $data['data'] ?? [];

                Log::info('Foodics categories sync page', [
                    'page' => $page,
                    'categories_count' => count($categories),
                    'has_data' => !empty($data),
                    'data_keys' => array_keys($data),
                ]);

                foreach ($categories as $categoryItem) {
                    try {
                        $foodicsId = (string) $categoryItem['id'];

                        // Skip categories that aren't referenced by any
                        // product in any of our Kippis-app menu groups.
                        // Defensively soft-delete the local row too, in
                        // case this category was previously pulled before
                        // it dropped out of our groups.
                        if ($allowedCategoryIds !== null && !isset($allowedCategoryIds[$foodicsId])) {
                            $stale = Category::where('foodics_id', $foodicsId)->first();
                            if ($stale) {
                                $stale->delete();
                            }
                            continue;
                        }

                        // Hard-deleted upstream — soft-delete locally so history
                        // and any pending order references still resolve.
                        if (isset($categoryItem['deleted_at'])) {
                            $existingDeleted = Category::withTrashed()->where('foodics_id', $foodicsId)->first();
                            if ($existingDeleted && ! $existingDeleted->trashed()) {
                                $existingDeleted->delete();
                            }
                            continue;
                        }
                        // Inactive upstream (soft toggle in Foodics) — mirror
                        // that as is_active=false locally, do NOT soft-delete.
                        // The customer app filters by Category::scopeActive so
                        // the row stays visible in Filament (operator can see
                        // it exists and is hidden) while dropping off the app.
                        if (! ($categoryItem['is_active'] ?? true)) {
                            $existingInactive = Category::withTrashed()->where('foodics_id', $foodicsId)->first();
                            if ($existingInactive) {
                                if ($existingInactive->trashed()) {
                                    $existingInactive->restore();
                                }
                                $existingInactive->update([
                                    'is_active' => false,
                                    'last_synced_at' => now(),
                                ]);
                            }
                            continue;
                        }
                        // withTrashed so a category we soft-deleted as
                        // "empty" earlier gets restored if Foodics brings
                        // products back, rather than orphaning the row.
                        $existing = Category::withTrashed()->where('foodics_id', $foodicsId)->first();

                        $categoryData = [
                            'name_json' => [
                                'en' => $categoryItem['name']['en'] ?? $categoryItem['name'] ?? '',
                                'ar' => $categoryItem['name']['ar'] ?? $categoryItem['name'] ?? '',
                            ],
                            'description_json' => [
                                'en' => $categoryItem['description']['en'] ?? $categoryItem['description'] ?? null,
                                'ar' => $categoryItem['description']['ar'] ?? $categoryItem['description'] ?? null,
                            ],
                            'image' => $categoryItem['image'] ?? null,
                            'is_active' => $categoryItem['is_active'] ?? true,
                            'external_source' => 'foodics',
                            'foodics_id' => $foodicsId,
                            'last_synced_at' => now(),
                        ];

                        if ($existing) {
                            if ($existing->trashed()) {
                                $existing->restore();
                            }
                            // sort_order is intentionally absent from
                            // $categoryData so admin reordering survives
                            // every sync.
                            $existing->update($categoryData);
                            $updated++;
                        } else {
                            // New categories land at the bottom of the
                            // list; admin can drag them up if wanted.
                            $categoryData['sort_order'] = ((int) Category::max('sort_order')) + 1;
                            Category::create($categoryData);
                            $synced++;
                        }
                    } catch (\Exception $e) {
                        $errors[] = "Error syncing category {$categoryItem['id']}: " . $e->getMessage();
                        Log::error('Foodics category sync error', [
                            'category_id' => $categoryItem['id'] ?? null,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }

                // Check if there are more pages
                $pagination = $response->pagination;
                if ($pagination && $pagination->meta) {
                    $currentPage = $pagination->meta->current_page ?? $page;
                    $lastPage = $pagination->meta->last_page ?? $page;
                    $hasMore = $currentPage < $lastPage;
                    $page++;
                } else {
                    // If no pagination data and no categories found, stop
                    if (empty($categories)) {
                        Log::info('Foodics categories sync: No more categories and no pagination data', [
                            'page' => $page,
                            'total_synced' => $synced,
                            'total_updated' => $updated,
                        ]);
                    }
                    $hasMore = false;
                }
            }
        } catch (\Exception $e) {
            $errors[] = "Fatal error syncing categories: " . $e->getMessage();
            Log::error('Foodics categories sync fatal error', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
        }

        return [
            'synced' => $synced,
            'updated' => $updated,
            'errors' => $errors,
        ];
    }

    /**
     * Build the set of Foodics category IDs that appear in any of the
     * Kippis-app menu groups configured on our Store rows.
     *
     * Returns a map keyed by Foodics category id (for O(1) lookup) so the
     * caller can `isset()` to test membership. Returns null when no Kippis
     * store has a menu group configured — the caller should treat that as
     * "don't filter" (legacy bootstrap behavior).
     *
     * Note on cost: ~one paginated GET per Kippis store (each currently
     * ~399 products = ~4 pages of 100). With 4 active stores that's ~16
     * HTTP calls during a full sync — negligible vs the per-product upsert
     * work that follows.
     *
     * @return array<string,true>|null
     */
    private function collectCategoryIdsFromKippisGroups(?string $mode = null): ?array
    {
        $groupIds = Store::whereNotNull('foodics_menu_group_id')
            ->pluck('foodics_menu_group_id')
            ->unique()
            ->values()
            ->all();

        if (empty($groupIds)) {
            return null;
        }

        $allowed = [];

        foreach ($groupIds as $groupId) {
            $page = 1;
            // Hard page cap. The loop's real exit is `current_page >=
            // last_page`, but that trusts the API's meta to advance; if it
            // ever pins current_page this would spin, issuing a request
            // per iteration until the budget is gone.
            while ($page <= self::MAX_PAGES_PER_SWEEP) {
                try {
                    $response = $this->foodicsClient->get(
                        'v5/products',
                        \App\Integrations\Foodics\DTOs\FoodicsQueryParamsDTO::fromArray([
                            'page'     => $page,
                            'per_page' => 100,
                            // Match how syncProducts requests `category` via
                            // the include relation — without this, Foodics
                            // omits category fields entirely and the
                            // allow-list would always come back empty.
                            'include'  => ['category'],
                            'filters'  => ['groups.id' => $groupId],
                        ]),
                        $mode
                    );
                } catch (\Throwable $e) {
                    Log::warning('Foodics group product fetch failed during category allow-list build', [
                        'group_id' => $groupId,
                        'page'     => $page,
                        'error'    => $e->getMessage(),
                    ]);
                    break;
                }

                if (! $response->ok) {
                    break;
                }

                foreach ($response->data['data'] ?? [] as $product) {
                    $catId = $product['category_id']
                        ?? ($product['category']['id'] ?? null);
                    if ($catId) {
                        $allowed[(string) $catId] = true;
                    }
                }

                $meta = $response->pagination?->meta ?? null;
                $currentPage = $meta?->current_page ?? $page;
                $lastPage    = $meta?->last_page ?? $page;
                if ($currentPage >= $lastPage) {
                    break;
                }
                $page++;
            }
        }

        return $allowed;
    }

    /**
     * Sync products from Foodics.
     *
     * @param string|null $mode 'sandbox' or 'live', null to use config default
     * @param bool $skipCategoryPresync Set true when the caller has already
     *   run syncCategories() for this tick — avoids re-running the ~1-page
     *   categories fetch plus the ~N-store product-groups allow-list scan
     *   for every store in a multi-store loop. syncAllStoreMenus uses this.
     */
    public function syncProducts(?string $mode = null, array $filters = [], ?Store $attachTo = null, bool $skipCategoryPresync = false): array
    {
        $synced = 0;
        $updated = 0;
        $removedInactive = 0;
        // Track every active product foodics_id seen in this sync run so the
        // orchestrator can sweep orphans — products we still have locally
        // that Foodics no longer surfaces in any group.
        $seenFoodicsIds = [];
        $errors = [];

        // Default to sandbox for testing
        $mode = $mode ?? config('foodics.mode', 'sandbox');

        // Categories must exist before products can be linked — sync them first
        // unless the caller opted out (see $skipCategoryPresync).
        if (! $skipCategoryPresync) {
            $categoryResult = $this->syncCategories($mode);
            if (!empty($categoryResult['errors'])) {
                Log::warning('Foodics category pre-sync had errors', ['errors' => $categoryResult['errors']]);
            }
            Log::info('Foodics category pre-sync completed', [
                'synced' => $categoryResult['synced'],
                'updated' => $categoryResult['updated'],
            ]);
        }

        try {
            $page = 1;
            $hasMore = true;

            while ($hasMore && $page <= self::MAX_PAGES_PER_SWEEP) {
                // per_page 100 (the API max) rather than 50: halves the
                // number of round trips for the same data, which matters
                // against a 90-requests-per-minute budget shared with the
                // order poll and live order pushes.
                $response = $this->foodicsClient->get('v5/products', \App\Integrations\Foodics\DTOs\FoodicsQueryParamsDTO::fromArray([
                    'page' => $page,
                    'per_page' => 100,
                    // `branches` carries the per-branch pivot (is_active,
                    // is_in_stock, price) — needed only for a per-store sync
                    // so we can tell whether this branch switched the item off.
                    'include' => $attachTo
                        ? ['category', 'modifiers', 'modifiers.options', 'branches', 'groups']
                        : ['category', 'modifiers', 'modifiers.options'],
                    'filters' => $filters,
                ]), $mode);

                if (!$response->ok) {
                    $errors[] = "Failed to fetch products page {$page}";
                    break;
                }

                $data = $response->data ?? [];
                $products = $data['data'] ?? [];

                foreach ($products as $productItem) {
                    try {
                        $foodicsId = (string) $productItem['id'];
                        $isDeletedUpstream = isset($productItem['deleted_at']);
                        $isActiveUpstream = (bool) ($productItem['is_active'] ?? true);

                        // Hard-deleted in Foodics → soft-delete locally so
                        // history and any linked order rows keep resolving.
                        // Not counted as "seen" — the orphan sweep at the end
                        // won't need to re-touch it.
                        if ($isDeletedUpstream) {
                            $existing = Product::withTrashed()->where('foodics_id', $foodicsId)->first();
                            if ($existing && ! $existing->trashed()) {
                                $existing->delete();
                                $removedInactive++;
                            }
                            continue;
                        }

                        // Mark seen even if inactive — the product is still
                        // in a menu group we care about, so the orphan sweep
                        // must NOT trash it. We mirror the is_active flag
                        // below via $productData so the customer app hides
                        // it via scopeActive().
                        $seenFoodicsIds[] = $foodicsId;
                        // withTrashed so a product we soft-deleted (Foodics
                        // hard-delete or previous orphan sweep) can be
                        // restored on the very next sync tick if it comes
                        // back into a group.
                        $existing = Product::withTrashed()->where('foodics_id', $foodicsId)->first();

                        // Find or create category — API returns a nested 'category' object when included
                        $categoryId = null;
                        $foodicsCategoryId = $productItem['category']['id'] ?? $productItem['category_id'] ?? null;
                        if ($foodicsCategoryId) {
                            $category = Category::where('foodics_id', (string) $foodicsCategoryId)->first();
                            if ($category) {
                                $categoryId = $category->id;
                            }
                        }

                        // If no category found, skip or use default
                        if (!$categoryId) {
                            $errors[] = "Product {$foodicsId} has no valid category";
                            continue;
                        }

                        $productData = [
                            'category_id' => $categoryId,
                            'name_json' => [
                                'en' => $productItem['name']['en'] ?? $productItem['name'] ?? '',
                                'ar' => $productItem['name']['ar'] ?? $productItem['name'] ?? '',
                            ],
                            'description_json' => [
                                'en' => $productItem['description']['en'] ?? $productItem['description'] ?? null,
                                'ar' => $productItem['description']['ar'] ?? $productItem['description'] ?? null,
                            ],
                            'image' => $productItem['image'] ?? null,
                            'base_price' => $productItem['price'] ?? $productItem['base_price'] ?? 0,
                            'is_active' => $productItem['is_active'] ?? true,
                            // Full-mirror mode: everything Foodics actively surfaces
                            // in a store's menu group is visible in the app. Admins
                            // who want to pin a specific product out of the app can
                            // still do so by adding 'is_draft' to that product's
                            // locally_overridden_fields — the loop below strips
                            // overridden keys from $productData before the write,
                            // so a manually-drafted product survives every sync.
                            'is_draft' => false,
                            'external_source' => 'foodics',
                            'foodics_id' => $foodicsId,
                            'last_synced_at' => now(),
                        ];

                        if ($existing) {
                            // Foodics resurrected a product we'd previously
                            // trashed (hard-delete upstream that got undone,
                            // or the orphan sweep from a prior run when the
                            // product had temporarily fallen out of every
                            // group). Restore before we update — otherwise
                            // update() no-ops on trashed models via the
                            // default scope.
                            if ($existing->trashed()) {
                                $existing->restore();
                            }

                            // Honor admin overrides set on the Filament edit
                            // page so manual catalog tweaks (image, category,
                            // translations, etc.) survive subsequent syncs.
                            // foodics_id + last_synced_at always win — they're
                            // sync correlation metadata, not editable.
                            // is_draft can be overridden per-product too, so
                            // an admin can pin a specific Foodics item out
                            // of the app while everything else stays a full
                            // mirror.
                            $overrides = $existing->locally_overridden_fields ?? [];
                            if (is_array($overrides) && !empty($overrides)) {
                                foreach ($overrides as $field) {
                                    if ($field === 'foodics_id' || $field === 'last_synced_at') {
                                        continue;
                                    }
                                    unset($productData[$field]);
                                }
                            }
                            // sort_order is intentionally absent from
                            // $productData so an admin's reorder survives
                            // every sync (the Reorder Products page would
                            // be pointless if Foodics could clobber it).
                            $existing->update($productData);
                            $updated++;
                            $savedProduct = $existing;
                        } else {
                            // New products go to the bottom of their category
                            // so they never displace admin-curated ordering
                            // at the top. Admin moves them up when needed.
                            // is_draft comes from $productData (=false) — full
                            // mirror by default, see note above.
                            $productData['sort_order'] = ((int) Product::where('category_id', $categoryId)->max('sort_order')) + 1;
                            $savedProduct = Product::create($productData);
                            $synced++;
                        }

                        // Sync Foodics modifiers (option groups + options) attached to this product
                        if (!empty($productItem['modifiers'])) {
                            $this->syncProductModifiers($savedProduct, $productItem['modifiers']);
                        }

                        // Link to the originating store when this is a per-branch
                        // menu-group sync — idempotent so re-syncs don't fail.
                        // syncWithoutDetaching keeps any other branches the
                        // admin has already added via Filament.
                        //
                        // is_available mirrors the branch's own switch in
                        // Foodics (Products → branch → inactive / out of
                        // stock). Without it, an item a branch turned off
                        // stayed orderable in the app until the branch
                        // rejected the order at the counter.
                        if ($attachTo) {
                            $savedProduct->stores()->syncWithoutDetaching([
                                $attachTo->id => [
                                    'is_available' => self::isAvailableAtBranch($productItem, $attachTo->foodics_branch_id)
                                        && self::isActiveInGroup($productItem, $attachTo->foodics_menu_group_id),
                                ],
                            ]);
                        }
                    } catch (\Exception $e) {
                        $errors[] = "Error syncing product {$productItem['id']}: " . $e->getMessage();
                        Log::error('Foodics product sync error', [
                            'product_id' => $productItem['id'] ?? null,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }

                // Check if there are more pages
                $pagination = $response->pagination;
                if ($pagination && $pagination->meta) {
                    $currentPage = $pagination->meta->current_page ?? $page;
                    $lastPage = $pagination->meta->last_page ?? $page;
                    $hasMore = $currentPage < $lastPage;
                    $page++;
                } else {
                    $hasMore = false;
                }
            }
        } catch (\Exception $e) {
            $errors[] = "Fatal error syncing products: " . $e->getMessage();
            Log::error('Foodics products sync fatal error', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
        }

        return [
            'synced' => $synced,
            'updated' => $updated,
            'removed_inactive' => $removedInactive,
            'seen_foodics_ids' => array_values(array_unique($seenFoodicsIds)),
            'errors' => $errors,
        ];
    }

    /**
     * Whether Foodics lets this branch sell the product. Reads the per-branch
     * pivot from `include=branches`: a branch entry with is_active=false
     * (product disabled in that branch) or is_in_stock=false (marked out of
     * stock) means unavailable. No entry for the branch, or no branch id on
     * the store, means no branch-specific override → available.
     */
    public static function isAvailableAtBranch(array $productItem, ?string $foodicsBranchId): bool
    {
        if (! $foodicsBranchId || ! isset($productItem['branches']) || ! is_array($productItem['branches'])) {
            return true;
        }

        foreach ($productItem['branches'] as $branch) {
            if ((string) ($branch['id'] ?? '') !== (string) $foodicsBranchId) {
                continue;
            }
            $pivot = is_array($branch['pivot'] ?? null) ? $branch['pivot'] : [];
            if (in_array($pivot['is_active'] ?? true, [false, 0, '0'], true)
                || in_array($pivot['is_in_stock'] ?? true, [false, 0, '0'], true)) {
                return false;
            }
            return true;
        }

        return true;
    }

    /**
     * Whether the product is switched on inside the store's Foodics menu
     * group. Reads the per-group pivot from `include=groups`. Staff turn an
     * item off for one branch's app from the menu group's "Is active"
     * toggle; the product itself and its branch entry stay active, so
     * without this check the item stayed orderable in the app and the
     * branch had to decline the order and refund it. No entry for the group
     * (or no group on the store) means no override, so the product stays
     * available.
     */
    public static function isActiveInGroup(array $productItem, ?string $foodicsGroupId): bool
    {
        if (! $foodicsGroupId || ! isset($productItem['groups']) || ! is_array($productItem['groups'])) {
            return true;
        }

        foreach ($productItem['groups'] as $group) {
            if ((string) ($group['id'] ?? '') !== (string) $foodicsGroupId) {
                continue;
            }
            $pivot = is_array($group['pivot'] ?? null) ? $group['pivot'] : [];

            return ! in_array($pivot['is_active'] ?? true, [false, 0, '0'], true);
        }

        return true;
    }

    /**
     * Pull just the products in a single store's Foodics menu group.
     * The store must have `foodics_menu_group_id` set (configured per
     * branch on the Filament StoreResource). Newly-discovered products
     * land as drafts; existing products are updated honoring local
     * overrides — same rules as the global syncProducts() path.
     */
    public function syncProductsForStore(Store $store, ?string $mode = null, bool $skipCategoryPresync = false): array
    {
        if (! $store->foodics_menu_group_id) {
            return [
                'synced' => 0,
                'updated' => 0,
                'errors' => ["Store '{$store->name}' has no Foodics menu group configured."],
            ];
        }

        // Foodics v5 filters products by group via `filter[groups.id]`
        // (verified empirically against the live API — other variants
        // like `group_id` / `menu_group_id` 400 with no result).
        return $this->syncProducts(
            $mode,
            ['groups.id' => $store->foodics_menu_group_id],
            $store,
            $skipCategoryPresync,
        );
    }

    /**
     * Sync every store that has a Foodics menu group configured. Per-store
     * errors are namespaced with the store name so the operator can tell
     * which branch each error belongs to.
     */
    public function syncAllStoreMenus(?string $mode = null): array
    {
        $totals = ['synced' => 0, 'updated' => 0, 'removed_inactive' => 0, 'removed_orphans' => 0, 'errors' => []];
        $stores = Store::whereNotNull('foodics_menu_group_id')->get();

        if ($stores->isEmpty()) {
            $totals['errors'][] = 'No stores have a Foodics menu group configured.';
            return $totals;
        }

        // Run categories ONCE at the top instead of once per store — the
        // fetch is the same regardless of which store we're syncing next,
        // and repeating it 4× per tick blows through Foodics's rate limit
        // when the scheduler cadence is every 5 minutes.
        $categoryResult = $this->syncCategories($mode);
        if (! empty($categoryResult['errors'])) {
            foreach ($categoryResult['errors'] as $err) {
                $totals['errors'][] = "[categories] {$err}";
            }
        }

        $allSeenFoodicsIds = [];
        $anyStoreErrored = ! empty($categoryResult['errors']);

        foreach ($stores as $store) {
            $result = $this->syncProductsForStore($store, $mode, skipCategoryPresync: true);
            $totals['synced'] += $result['synced'];
            $totals['updated'] += $result['updated'];
            $totals['removed_inactive'] += $result['removed_inactive'] ?? 0;
            if (!empty($result['errors'])) {
                $anyStoreErrored = true;
            }
            foreach (($result['seen_foodics_ids'] ?? []) as $fid) {
                $allSeenFoodicsIds[$fid] = true;
            }
            foreach ($result['errors'] as $err) {
                $totals['errors'][] = "[{$store->name}] {$err}";
            }
        }

        // Sweep orphans: products we hold locally that no store's menu
        // group still surfaces. Skipped if any store sync errored (we
        // might have missed products that WOULD have been seen but for
        // the network blip) or if no group returned anything (treat as
        // an aborted sync, never sweep on empty input).
        if (!$anyStoreErrored && !empty($allSeenFoodicsIds)) {
            $orphans = Product::query()
                ->where('external_source', 'foodics')
                ->whereNotNull('foodics_id')
                ->whereNotIn('foodics_id', array_keys($allSeenFoodicsIds))
                ->whereNull('deleted_at')
                ->get();

            foreach ($orphans as $orphan) {
                $orphan->delete();
            }
            $totals['removed_orphans'] = $orphans->count();
        } else {
            $totals['removed_orphans'] = 0;
        }

        // Once the per-store products are in, retire any category that
        // ends up with no active products — Foodics often carries empty
        // categories (e.g. seasonal) that aren't in any branch's menu
        // group, and they'd otherwise litter the customer category list.
        $totals['emptied_categories'] = $this->softDeleteEmptyCategories();

        return $totals;
    }

    /**
     * Soft-delete categories with no active products attached. Idempotent —
     * a later sync that brings products back will restore the category by
     * upserting it via Category::updateOrCreate in syncCategories().
     */
    public function softDeleteEmptyCategories(): int
    {
        $emptyIds = Category::query()
            ->whereDoesntHave('products', function ($q) {
                $q->where('is_active', true);
            })
            ->pluck('id');

        foreach ($emptyIds as $id) {
            Category::where('id', $id)->delete();
        }

        return $emptyIds->count();
    }

    /**
     * Sync all Foodics modifiers and their options independently.
     * Use this to pre-populate modifier data before syncing products.
     *
     * Foodics terminology:
     *   modifier       → the group container  (e.g. "Milk Type", "Size")
     *   modifier_option → the selectable item (e.g. "Oat Milk +2.50")
     *
     * @param string|null $mode 'sandbox' or 'live', null to use config default
     */
    public function syncModifiers(?string $mode = null): array
    {
        $synced = 0;
        $updated = 0;
        $errors = [];

        $mode = $mode ?? config('foodics.mode', 'sandbox');

        try {
            $page = 1;
            $hasMore = true;

            while ($hasMore && $page <= self::MAX_PAGES_PER_SWEEP) {
                $response = $this->foodicsClient->get('v5/modifiers', \App\Integrations\Foodics\DTOs\FoodicsQueryParamsDTO::fromArray([
                    'page'    => $page,
                    'per_page' => 50,
                    'include' => ['options'],
                ]), $mode);

                if (!$response->ok) {
                    $errors[] = "Failed to fetch modifiers page {$page}";
                    break;
                }

                $data = $response->data ?? [];
                $modifiers = $data['data'] ?? [];

                foreach ($modifiers as $modifierItem) {
                    try {
                        $modifier = FoodicsModifier::updateOrCreate(
                            ['foodics_id' => (string) $modifierItem['id']],
                            [
                                'name_json'      => [
                                    'en' => $modifierItem['name'] ?? '',
                                    'ar' => $modifierItem['name_localized'] ?? $modifierItem['name'] ?? '',
                                ],
                                'last_synced_at' => now(),
                            ]
                        );

                        $modifier->wasRecentlyCreated ? $synced++ : $updated++;

                        foreach ($modifierItem['options'] ?? [] as $optionItem) {
                            $this->upsertModifierOption($modifier->id, $optionItem, ! empty($modifierItem['deleted_at']));
                        }
                    } catch (\Exception $e) {
                        $errors[] = "Error syncing modifier {$modifierItem['id']}: " . $e->getMessage();
                        Log::error('Foodics modifier sync error', [
                            'modifier_id' => $modifierItem['id'] ?? null,
                            'error'       => $e->getMessage(),
                        ]);
                    }
                }

                $pagination = $response->pagination;
                if ($pagination && $pagination->meta) {
                    $currentPage = $pagination->meta->current_page ?? $page;
                    $lastPage    = $pagination->meta->last_page ?? $page;
                    $hasMore     = $currentPage < $lastPage;
                    $page++;
                } else {
                    $hasMore = false;
                }
            }
        } catch (\Exception $e) {
            $errors[] = "Fatal error syncing modifiers: " . $e->getMessage();
            Log::error('Foodics modifiers sync fatal error', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
        }

        return [
            'synced'  => $synced,
            'updated' => $updated,
            'errors'  => $errors,
        ];
    }

    /**
     * Upsert the Foodics modifiers attached to a product.
     * Each modifier item includes nested options and pivot fields.
     */
    private function syncProductModifiers(Product $product, array $modifiers): void
    {
        $syncedModifierIds = [];

        foreach ($modifiers as $modifierItem) {
            try {
                $modifier = FoodicsModifier::updateOrCreate(
                    ['foodics_id' => (string) $modifierItem['id']],
                    [
                        'name_json'      => [
                            'en' => $modifierItem['name'] ?? '',
                            'ar' => $modifierItem['name_localized'] ?? $modifierItem['name'] ?? '',
                        ],
                        'last_synced_at' => now(),
                    ]
                );

                foreach ($modifierItem['options'] ?? [] as $optionItem) {
                    $this->upsertModifierOption($modifier->id, $optionItem, ! empty($modifierItem['deleted_at']));
                }

                // Foodics returns pivot fields directly on the modifier item
                // when the include is via a product relationship.
                $pivot = $modifierItem['pivot'] ?? $modifierItem;

                $product->foodicsModifiers()->syncWithoutDetaching([
                    $modifier->id => [
                        'minimum_options'     => $pivot['minimum_options'] ?? null,
                        'maximum_options'     => $pivot['maximum_options'] ?? null,
                        'free_options'        => $pivot['free_options'] ?? null,
                        'default_option_ids'  => isset($pivot['default_options_ids'])
                            ? json_encode($pivot['default_options_ids'])
                            : null,
                        'excluded_option_ids' => isset($pivot['excluded_options_ids'])
                            ? json_encode($pivot['excluded_options_ids'])
                            : null,
                        'unique_options'         => (bool) ($pivot['unique_options'] ?? false),
                        'is_splittable_in_half'  => (bool) ($pivot['is_splittable_in_half'] ?? false),
                        'sort_order'             => $pivot['index'] ?? null,
                    ],
                ]);

                $syncedModifierIds[] = $modifier->id;
            } catch (\Exception $e) {
                Log::error('Foodics product modifier sync error', [
                    'product_id'  => $product->id,
                    'modifier_id' => $modifierItem['id'] ?? null,
                    'error'       => $e->getMessage(),
                ]);
            }
        }

        // Detach modifiers that Foodics no longer returns for this product
        $existingIds = $product->foodicsModifiers()
            ->pluck('foodics_modifiers.id')
            ->diff($syncedModifierIds)
            ->values();

        if ($existingIds->isNotEmpty()) {
            $product->foodicsModifiers()->detach($existingIds);
        }
    }

    /**
     * Upsert a single Foodics modifier option.
     * Stores name, price, sku, calories, sort_order and is_active.
     */
    private function upsertModifierOption(int $modifierId, array $optionItem, bool $groupDeleted = false): void
    {
        FoodicsModifierOption::updateOrCreate(
            ['foodics_id' => (string) $optionItem['id']],
            [
                'foodics_modifier_id' => $modifierId,
                'name_json'           => [
                    'en' => $optionItem['name'] ?? '',
                    'ar' => $optionItem['name_localized'] ?? $optionItem['name'] ?? '',
                ],
                'price'          => $optionItem['price'] ?? 0,
                'sku'            => $optionItem['sku'] ?? null,
                'calories'       => $optionItem['calories'] ?? null,
                'sort_order'     => $optionItem['index'] ?? null,
                // Foodics keeps returning deleted options with is_active still
                // true, but refuses any order that contains one.
                'is_active'      => ! $groupDeleted
                    && empty($optionItem['deleted_at'])
                    && ($optionItem['is_active'] ?? true),
                'last_synced_at' => now(),
            ]
        );
    }
}

