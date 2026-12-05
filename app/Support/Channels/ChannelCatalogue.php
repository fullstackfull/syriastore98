<?php

namespace App\Support\Channels;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;

/**
 * `P04-CH-01` OBLIGATION 1 — «كتالوج مركزي مع قواعد ظهور ونشر وتسعير حسب القناة.»
 * =================================================================================================
 *
 * *A central catalogue, with rules of VISIBILITY, PUBLICATION and PRICING per channel.* The first
 * of §04-G's five obligations, verbatim from `docs/development/master-plan/
 * MASTER-PRODUCT-PLAN-v1.0-BASE.md` and `DECISION-ID-REGISTER.md`. `CHAN-001`…`CHAN-004` map to
 * that section at family level only (five bullets, four ids — the register says so itself), and the
 * owner closed the pairing question on 2026-12-02: *"No new definition is needed — adopt the
 * recovered plan's §04-G."*
 *
 * **THE OWNER REFUSED THE REDUCTION THAT WOULD HAVE LEFT THIS UNBUILT.** `J55`'s recommendation was
 * obligations 3 and 5 only, because this one *"changes what a merchant is charged"*. The ruling:
 * *"Preserve ALL applicable original section 04-G channel obligations. Do not reduce scope to only
 * obligations 3 and 5. Complete central catalogue governance, per-channel visibility and pricing
 * … Separate credential-dependent verification from missing code."*
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * WHAT THIS CHANGES ABOUT WHAT A SHOPPER IS CHARGED: NOTHING, AND IT IS MEASURED
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * The concern behind the recommended deferral was real, so it is answered with an instrument rather
 * than with a sentence. A per-channel price answers ONE question — *what would this product cost on
 * that channel* — and no storefront, cart, checkout or API price path consults this class:
 *
 *   - `ChannelCatalogueLeavesTheStorefrontPriceAloneTest` drives `Product::ProductPrice()` on a real
 *     store, with and without a per-channel override present, and asserts the shopper's price is
 *     identical to the cent.
 *   - `ChannelCataloguePerChannelRulesTest::test_no_storefront_price_path_reads_the_channel_catalogue`
 *     asserts that `Product`, `Cart`, `ApiController` and `PriceExplanation` do not so much as name
 *     this class, so a later edit cannot wire an override into a shopper's basket unnoticed.
 *
 * A channel price can therefore only ever leave the platform through `ChannelOutboundSync`, which
 * is obligation 2's door and refuses today for a stated, credential-shaped reason.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * THE GOVERNANCE ASYMMETRY — «مركزي» IS THE LOAD-BEARING WORD
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 *     a channel rule MAY withhold a product the central catalogue publishes;
 *     a channel rule MAY NOT publish a product the central catalogue does not sell.
 *
 * `products` stays the single authoritative catalogue, so a rule here is a RESTRICTION on top of
 * it and never a second source. `ARCH-002` («عدم تكرار محركات المنتجات والمخزون والطلبات
 * والتسعير.» / no duplicate product, inventory, order or pricing engines) and `EX-002` are the
 * reason: a table that could publish what the catalogue does not sell would be a second catalogue,
 * and something would then have to reconcile the two. {@see publicationFor()} enforces it and the
 * test that pins it is the designated mutation target.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * TENANCY — NO SCOPE HELPS HERE, SO EVERY STATEMENT ASKS
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `Product` and `Category` are **NOT** in `config/tenancy.php`'s `scoped_models`, so
 * `StoreScope::isActiveFor()` short-circuits and NO predicate is added for any principal — which is
 * how `Product::find($id)` reached every tenant's catalogue in the S19 stock drain. And
 * `null_tenant => 'open'` means nothing is added when no tenant resolves. So:
 *
 *   - every statement below names `store_id`, and `ChannelCataloguePerChannelRulesTest::
 *     test_every_statement_in_the_catalogue_names_the_tenant` enumerates them from this file's
 *     source (comments stripped with `token_get_all()`) and fails on one that does not;
 *   - `$storeId` is a parameter the CALLER derives from an authenticated principal. A channel
 *     **code** is the one value a request would naturally carry, and {@see channelIdFor()} uses it
 *     only as a needle inside the caller's own store — never as the predicate. CLAUDE.md: *"a
 *     tenant predicate built from caller-supplied input is not a tenant check"*, four defects.
 *   - `channel_product_rules.store_id` is denormalised for exactly this reason: a predicate that
 *     had to be reached through a join is a predicate a future reader forgets.
 *
 * **AND THERE IS NO PERMISSION CHECK HERE, WHICH A FUTURE DOOR MUST SUPPLY.** This is a service, not
 * a handler: it answers "does this store own that channel and that product", which is an OWNERSHIP
 * question, and says nothing about whether the principal may edit a channel's pricing. Nothing calls
 * it over HTTP today. When a merchant surface is built, its gate goes in the handler and must put
 * the OPERATOR LIMB FIRST — `isAbleTo()` alone refuses the platform operator, and reversing the two
 * is a lockout rather than a tightening (`App\Http\Middleware\FinancePermission` records it
 * happening once already).
 *
 * **THIS CLASS IS NOT OPERATOR-ONLY, AND THAT IS A REAL DIFFERENCE FROM ITS SIBLING.**
 * `ChannelOrderConflicts` must stay operator-only because `zid_orders.store_id` is Zid's own
 * identifier and no column ties a Zid store to a tenant. These two tables name `stores.id`
 * directly, so a merchant surface over them is possible — when a UI phase builds one.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * WHY AN INJECTED CONNECTION AND NO ELOQUENT MODEL
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * Three reasons that agree:
 *
 *   1. **The same shape as its sibling.** `ChannelOrderConflicts` takes a `ConnectionInterface` so
 *      a test can assert write-freeness by listening to the connection. Two classes in one
 *      namespace with two different data-access shapes is the sort of split that produces a second
 *      copy of a rule.
 *   2. **A model is not available.** `tests/Unit/Tenancy/ClaudeMdCachableModelClaimTest` asserts
 *      CLAUDE.md's model census against `glob('app/Models/*.php')`, so ANY new file there turns a
 *      required CI test red, and this lane may not edit CLAUDE.md. Hiding a model in a
 *      subdirectory is the one thing this project forbids doing to a ratchet.
 *   3. **On the merits, the same answer.** Most models in `app/Models` are `Cachable` (CLAUDE.md
 *      carries the measured figure; it is deliberately not restated here). A per-channel price read
 *      immediately after a merchant edits it must not be served from a stale cache.
 *
 * **WHAT THE `DB::`-KEYED CENSUSES DO AND DO NOT SEE, STATED RATHER THAN LEFT TO BE DISCOVERED.**
 * `RawQueryTenancyInventoryTest` and `ServiceLayerRawQueryInventoryTest` both key on the literal
 * `DB::`, so `$this->db->…` here is invisible to their COUNTS — as it already is for
 * `ChannelOrderConflicts`. That is not a way of avoiding the question: the question those censuses
 * ask ("does this statement name `store_id`, and if not, why not") is asked of this file directly,
 * in both directions, by the test named above. A count that moves is weaker evidence than an
 * assertion that reads every statement.
 *
 * Every SQL string below is STATIC — constant text joined only by `.`, with values bound. GAP-338 /
 * GAP-341 found a live cross-tenant injection among fifteen dynamic raw-SQL sites that a
 * dangerous-spellings census had reported as one.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * FAILURE POSTURE
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * The migration is DEVELOPMENT AND TEST ONLY, so in production neither table exists.
 * {@see available()} answers false there and every door answers its empty answer — a withheld
 * publication, an invisible product, a null price, an empty list, a `refused_unavailable` write.
 * Nothing raises, and nothing may infer from a false answer anything except "no per-channel rule is
 * recorded". That is obligation 5 («عزل التكاملات غير الجاهزة حتى لا توقف المتجر») applied to this
 * table: an unbuilt channel surface cannot stop a store.
 */
final class ChannelCatalogue
{
    public const CHANNELS = 'sales_channels';

    public const RULES = 'channel_product_rules';

    /** This codebase's own spelling for "the product itself, not a variant". */
    public const NO_VARIANT = 0;

    /** «نشر» — the closed publication vocabulary. A `string(20)` column, not a MySQL enum. */
    public const PUBLISHED = 'published';

    public const WITHHELD = 'withheld';

    public const PUBLICATION_STATES = [self::PUBLISHED, self::WITHHELD];

    /** {@see setRule()} outcomes. A refusal names its REASON, never a boolean. */
    public const SAVED = 'saved';

    public const REFUSED_UNAVAILABLE = 'refused_unavailable';

    public const REFUSED_FOREIGN_CHANNEL = 'refused_foreign_channel';

    public const REFUSED_FOREIGN_PRODUCT = 'refused_foreign_product';

    public const REFUSED_NEGATIVE_PRICE = 'refused_negative_price';

    public const REFUSED_UNKNOWN_PUBLICATION = 'refused_unknown_publication';

    public const REFUSED_UNKNOWN_AUTHORITY = 'refused_unknown_authority';

    public function __construct(private readonly ConnectionInterface $db)
    {
    }

    /**
     * Are both tables installed?
     *
     * Deliberately not memoised, matching `WarehouseInventory::available()`: a static memo outlives
     * a `RefreshDatabase` boundary and would answer for the previous test's schema.
     */
    public function available(): bool
    {
        $schema = $this->db->getSchemaBuilder();

        return $schema->hasTable(self::CHANNELS) && $schema->hasTable(self::RULES);
    }

    // ---- THE REGISTRY ---------------------------------------------------------------------- //

    /**
     * Record a channel for one store. Returns its id, or null when nothing was written.
     *
     * `catalogue_authority` is deliberately NOT accepted here: who owns a channel's data is
     * obligation 2's subject and is written by {@see setCatalogueAuthority()}, so the
     * column keeps its `platform` default until that decision is made explicitly.
     *
     * @param  array{code?: string, name?: string, is_enabled?: bool, is_ready?: bool, default_publication?: string}  $attributes
     */
    public function registerChannel(int $storeId, array $attributes): ?int
    {
        if (! $this->available() || $storeId <= 0) {
            return null;
        }

        $code = trim((string) ($attributes['code'] ?? ''));
        $name = trim((string) ($attributes['name'] ?? ''));
        $default = (string) ($attributes['default_publication'] ?? self::WITHHELD);

        if ($code === '' || $name === '' || ! in_array($default, self::PUBLICATION_STATES, true)) {
            return null;
        }

        try {
            return (int) $this->db->table(self::CHANNELS)->insertGetId([
                'store_id' => $storeId,
                'code' => $code,
                'name' => $name,
                'is_enabled' => (bool) ($attributes['is_enabled'] ?? true),
                'is_ready' => (bool) ($attributes['is_ready'] ?? false),
                'default_publication' => $default,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (QueryException $e) {
            // The one expected cause is the (store_id, code) unique index: this store already has a
            // channel with that code. Reported rather than raised, because the caller's next move
            // is to look the existing one up.
            Log::warning('a sales channel was not registered', [
                'store_id' => $storeId,
                'code' => $code,
                'reason' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * OBLIGATION 2's DOOR — record who owns this channel's catalogue data.
     *
     * Separate from {@see registerChannel()} on purpose: who may overwrite a merchant's price is a
     * decision, not a field on a creation form, and a door of its own is a door a reviewer can
     * find. The vocabulary is `ChannelDataOwnership::AUTHORITIES` and is READ from there rather
     * than restated, so the pair cannot drift.
     *
     * The ownership check comes before the vocabulary check: a foreign caller is never told which
     * of its values was wrong.
     */
    public function setCatalogueAuthority(int $storeId, int $channelId, string $authority): string
    {
        if (! $this->available()) {
            return self::REFUSED_UNAVAILABLE;
        }

        if (! $this->channel($storeId, $channelId)) {
            return self::REFUSED_FOREIGN_CHANNEL;
        }

        if (! in_array($authority, ChannelDataOwnership::AUTHORITIES, true)) {
            return self::REFUSED_UNKNOWN_AUTHORITY;
        }

        $this->db->table(self::CHANNELS)
            ->where('store_id', $storeId)
            ->where('id', $channelId)
            ->update(['catalogue_authority' => $authority, 'updated_at' => now()]);

        return self::SAVED;
    }

    /**
     * The id of this STORE's channel with that code, or null.
     *
     * The predicate is the store; the code is the needle. A code from request input can therefore
     * only ever find a channel the caller already owns.
     */
    public function channelIdFor(int $storeId, string $code): ?int
    {
        if (! $this->available()) {
            return null;
        }

        $id = $this->db->table(self::CHANNELS)
            ->where('store_id', $storeId)
            ->where('code', trim($code))
            ->value('id');

        return $id === null ? null : (int) $id;
    }

    /**
     * EVERY channel this store has registered, ascending by name.
     *
     * The merchant-facing READ of obligations 2 and 5: `is_ready` is the isolation switch
     * («عزل التكاملات غير الجاهزة») and `catalogue_authority` is the data-ownership one
     * («ملكية واضحة للبيانات»), and until this method existed a merchant could not see either.
     *
     * HERE RATHER THAN IN A CONTROLLER, for the reason this file's header gives about
     * `channel_product_rules.store_id` being denormalised: *"so that EVERY statement in
     * `ChannelCatalogue` can name the tenant in its own WHERE clause … a predicate that had to be
     * reached through a join is a predicate a future reader can forget."* A list read in a
     * controller is exactly that forgettable predicate, one layer up.
     *
     * @return array<int, array<string, mixed>>
     */
    public function channelsForStore(int $storeId): array
    {
        if (! $this->available() || $storeId <= 0) {
            return [];
        }

        return $this->db->table(self::CHANNELS)
            ->where('store_id', $storeId)
            ->orderBy('name')
            ->orderBy('id')
            ->get()
            ->map(static fn ($row) => (array) $row)
            ->all();
    }

    /**
     * This store's rules for ONE of its channels, keyed `"<productId>:<variantId>"`.
     *
     * KEYED, not a list, because the caller is a screen that walks the store's PRODUCTS and asks
     * "what is the rule for this one" — and the alternative is a query per product. The key carries
     * the variant because `channel_product_rules`' unique index is
     * `(channel_id, product_id, variant_id)`: collapsing it to the product id would make two real
     * rows one array entry and silently show the merchant whichever came back last.
     *
     * The channel is checked for ownership FIRST, so a channel id from request input can answer for
     * no store but the one named here — the same ordering `setRule()` uses, for the same reason.
     *
     * @return array<string, array<string, mixed>>
     */
    public function rulesForChannel(int $storeId, int $channelId): array
    {
        if (! $this->available() || ! $this->channel($storeId, $channelId)) {
            return [];
        }

        $keyed = [];

        foreach (
            $this->db->table(self::RULES)
                ->where('store_id', $storeId)
                ->where('channel_id', $channelId)
                ->get() as $row
        ) {
            $keyed[((int) $row->product_id) . ':' . ((int) $row->variant_id)] = (array) $row;
        }

        return $keyed;
    }

    /**
     * The channel row, only if it belongs to this store — as an array, for a caller outside this
     * class. Null is "not yours or not there", and the two are deliberately one answer.
     *
     * @return array<string, mixed>|null
     */
    public function channelForStore(int $storeId, int $channelId): ?array
    {
        if (! $this->available()) {
            return null;
        }

        $row = $this->channel($storeId, $channelId);

        return $row === null ? null : (array) $row;
    }

    /**
     * Record the two switches a merchant owns on a channel: their own on/off (`is_enabled`) and the
     * integration's readiness (`is_ready`).
     *
     * OBLIGATION 5's MERCHANT-FACING DOOR. `registerChannel()` sets both at creation and nothing
     * could change them afterwards, so a merchant whose integration broke had no way to take it out
     * of publication — which is precisely what *«عزل التكاملات غير الجاهزة حتى لا توقف المتجر»*
     * asks for. The merchant's typed rules are KEPT either way; `channelAccepts()` is what reads
     * these two, and it publishes nothing when either is false.
     *
     * SEPARATE FROM `setCatalogueAuthority()` and from `registerChannel()`, for the reason that
     * method's own docblock gives: who may overwrite a merchant's price is a decision, not a field
     * on a form, and a door of its own is a door a reviewer can find.
     *
     * @param  array{is_enabled?: bool, is_ready?: bool, name?: string, default_publication?: string}  $attributes
     */
    public function setChannelState(int $storeId, int $channelId, array $attributes): string
    {
        if (! $this->available()) {
            return self::REFUSED_UNAVAILABLE;
        }

        if (! $this->channel($storeId, $channelId)) {
            return self::REFUSED_FOREIGN_CHANNEL;
        }

        $values = ['updated_at' => now()];

        if (array_key_exists('default_publication', $attributes)) {
            $default = (string) $attributes['default_publication'];

            if (! in_array($default, self::PUBLICATION_STATES, true)) {
                return self::REFUSED_UNKNOWN_PUBLICATION;
            }

            $values['default_publication'] = $default;
        }

        if (array_key_exists('is_enabled', $attributes)) {
            $values['is_enabled'] = (bool) $attributes['is_enabled'];
        }

        if (array_key_exists('is_ready', $attributes)) {
            $values['is_ready'] = (bool) $attributes['is_ready'];
        }

        // `code` is deliberately NOT accepted: it is the key a provider integration looks the
        // channel up by (`channelIdFor()`), so renaming it would orphan every rule the integration
        // writes. The display name is the merchant's to change; the code is not.
        if (array_key_exists('name', $attributes)) {
            $name = trim((string) $attributes['name']);

            if ($name !== '') {
                $values['name'] = $name;
            }
        }

        $this->db->table(self::CHANNELS)
            ->where('store_id', $storeId)
            ->where('id', $channelId)
            ->update($values);

        return self::SAVED;
    }

    /**
     * The channel row, only if it belongs to this store.
     *
     * @return object|null
     */
    private function channel(int $storeId, int $channelId)
    {
        return $this->db->table(self::CHANNELS)
            ->where('store_id', $storeId)
            ->where('id', $channelId)
            ->first();
    }

    /**
     * Is this channel one the platform will publish to at all?
     *
     * TWO SEPARATE SWITCHES, and the distinction is obligation 5's. `is_enabled` is the merchant's
     * — a channel they have turned off. `is_ready` is the INTEGRATION's: false until somebody
     * records that it works, so a half-finished connection cannot start publishing a catalogue by
     * being merely present. Either one false means nothing is published, and in both cases the
     * merchant's typed rules are kept.
     */
    private function channelAccepts(?object $channel): bool
    {
        return $channel !== null && (bool) $channel->is_enabled && (bool) $channel->is_ready;
    }

    // ---- THE RULES ------------------------------------------------------------------------- //

    /**
     * Record a per-channel rule. Answers {@see SAVED} or the REASON it refused.
     *
     * The order of the refusals is the order of the questions that matter: is there a table, is the
     * channel mine, is the product mine, is the vocabulary respected, is the money sane. Ownership
     * comes before validation so that a foreign target is never told which of its fields was wrong.
     *
     * `price_override` present and null CLEARS an override; present and non-positive is REFUSED,
     * because a stored zero is the ambiguity owner decision `J17` settled for `sale_price` and the
     * failure direction here is goods leaving at nothing.
     *
     * @param  array{is_visible?: bool, publication_state?: string, price_override?: float|int|string|null}  $attributes
     */
    public function setRule(
        int $storeId,
        int $channelId,
        int $productId,
        array $attributes,
        int $variantId = self::NO_VARIANT
    ): string {
        if (! $this->available()) {
            return self::REFUSED_UNAVAILABLE;
        }

        if (! $this->channel($storeId, $channelId)) {
            return self::REFUSED_FOREIGN_CHANNEL;
        }

        if (! $this->productBelongsToStore($storeId, $productId)) {
            return self::REFUSED_FOREIGN_PRODUCT;
        }

        $values = ['updated_at' => now()];

        if (array_key_exists('publication_state', $attributes)) {
            $state = (string) $attributes['publication_state'];

            if (! in_array($state, self::PUBLICATION_STATES, true)) {
                return self::REFUSED_UNKNOWN_PUBLICATION;
            }

            $values['publication_state'] = $state;
        }

        if (array_key_exists('is_visible', $attributes)) {
            $values['is_visible'] = (bool) $attributes['is_visible'];
        }

        if (array_key_exists('price_override', $attributes)) {
            $override = $attributes['price_override'];

            if ($override === null) {
                $values['price_override'] = null;
            } else {
                if (! is_numeric($override) || (float) $override <= 0) {
                    return self::REFUSED_NEGATIVE_PRICE;
                }

                $values['price_override'] = (float) $override;
            }
        }

        $existing = $this->db->table(self::RULES)
            ->where('store_id', $storeId)
            ->where('channel_id', $channelId)
            ->where('product_id', $productId)
            ->where('variant_id', $variantId)
            ->value('id');

        if ($existing !== null) {
            $this->db->table(self::RULES)
                ->where('store_id', $storeId)
                ->where('id', $existing)
                ->update($values);

            return self::SAVED;
        }

        $this->db->table(self::RULES)->insert($values + [
            'store_id' => $storeId,
            'channel_id' => $channelId,
            'product_id' => $productId,
            'variant_id' => $variantId,
            'created_at' => now(),
        ]);

        return self::SAVED;
    }

    /**
     * This store's rule for that target, or null. Never another store's row.
     *
     * @return array<string, mixed>|null
     */
    public function ruleFor(
        int $storeId,
        int $channelId,
        int $productId,
        int $variantId = self::NO_VARIANT
    ): ?array {
        if (! $this->available()) {
            return null;
        }

        $row = $this->db->table(self::RULES)
            ->where('store_id', $storeId)
            ->where('channel_id', $channelId)
            ->where('product_id', $productId)
            ->where('variant_id', $variantId)
            ->first();

        return $row === null ? null : (array) $row;
    }

    // ---- «نشر» PUBLICATION ----------------------------------------------------------------- //

    /**
     * What this channel publishes for that product — {@see PUBLISHED} or {@see WITHHELD}.
     *
     * THE ASYMMETRY LIVES HERE. The central catalogue is asked FIRST and can only subtract: a
     * product the catalogue does not sell is withheld whatever the rule says. Removing that limb is
     * the designated mutation, and only
     * `test_a_channel_rule_may_not_publish_a_product_the_central_catalogue_does_not_sell` notices.
     */
    public function publicationFor(
        int $storeId,
        int $channelId,
        int $productId,
        int $variantId = self::NO_VARIANT
    ): string {
        if (! $this->available()) {
            return self::WITHHELD;
        }

        $channel = $this->channel($storeId, $channelId);

        if (! $this->channelAccepts($channel)) {
            return self::WITHHELD;
        }

        if (! $this->centralCatalogueSells($storeId, $productId)) {
            return self::WITHHELD;
        }

        $rule = $this->ruleFor($storeId, $channelId, $productId, $variantId);

        $state = $rule === null
            ? (string) $channel->default_publication
            : (string) $rule['publication_state'];

        return in_array($state, self::PUBLICATION_STATES, true) ? $state : self::WITHHELD;
    }

    /**
     * «ظهور» — may the channel SHOW it. A separate rule from publication, because the plan names
     * them separately and one may not stand in for the other: a merchant may publish a product to
     * a channel's catalogue and still keep it out of that channel's listings.
     */
    public function isVisibleOn(
        int $storeId,
        int $channelId,
        int $productId,
        int $variantId = self::NO_VARIANT
    ): bool {
        if (! $this->available()) {
            return false;
        }

        if (! $this->channelAccepts($this->channel($storeId, $channelId))) {
            return false;
        }

        if (! $this->centralCatalogueSells($storeId, $productId)) {
            return false;
        }

        $rule = $this->ruleFor($storeId, $channelId, $productId, $variantId);

        return $rule === null ? true : (bool) $rule['is_visible'];
    }

    /**
     * The ids this channel would publish, ascending.
     *
     * Resolved per product through {@see publicationFor()} rather than in SQL, so the asymmetry and
     * the vocabulary are stated once. The candidate set is this store's own sellable products plus
     * the products it has a rule for, which is bounded by the store's catalogue.
     *
     * @return array<int, int>
     */
    public function publishableProductIds(int $storeId, int $channelId): array
    {
        if (! $this->available()) {
            return [];
        }

        $channel = $this->channel($storeId, $channelId);

        if (! $this->channelAccepts($channel)) {
            return [];
        }

        $candidates = $this->db->select(
            'SELECT id FROM products WHERE store_id = ? AND status = 1 ORDER BY id',
            [$storeId]
        );

        $published = [];

        foreach ($candidates as $candidate) {
            $productId = (int) $candidate->id;

            if ($this->publicationFor($storeId, $channelId, $productId) === self::PUBLISHED) {
                $published[] = $productId;
            }
        }

        return $published;
    }

    // ---- «تسعير» PRICING ------------------------------------------------------------------- //

    /**
     * What this product would cost ON THAT CHANNEL, or null when the question does not apply.
     *
     * Null means one of: no tables, the channel is not this store's, or the product is not this
     * store's. It is NOT "free" and no caller may read it as a number.
     */
    public function priceFor(
        int $storeId,
        int $channelId,
        int $productId,
        int $variantId = self::NO_VARIANT
    ): ?float {
        if (! $this->available()) {
            return null;
        }

        if (! $this->channel($storeId, $channelId)) {
            return null;
        }

        $central = $this->centralPriceFor($storeId, $productId, $variantId);

        if ($central === null) {
            return null;
        }

        $rule = $this->ruleFor($storeId, $channelId, $productId, $variantId);

        if ($rule === null || $rule['price_override'] === null) {
            return $central;
        }

        $override = (float) $rule['price_override'];

        /*
         * A NON-POSITIVE STORED OVERRIDE PRICES NOTHING. The write door refuses one, so this can
         * only be a row written before the door existed or past it — exactly the case owner
         * decision `J17` settled for `sale_price`, where two sites took a stored `0` as a price and
         * `GAP-310` was the result. The failure direction is goods leaving at zero, so the read
         * side refuses it too rather than trusting the writer.
         */
        return $override > 0 ? $override : $central;
    }

    /**
     * The CENTRAL catalogue's own price, which is the base a channel override replaces.
     *
     * OWNER DECISION `J17`: a stored `0` in `sale_price` means *no* sale price. This is the same
     * predicate `Product::ProductPrice()` applies (`! empty($product->sale_price) ? sale_price :
     * price`) and it is applied here rather than re-derived, because a channel price built off a
     * raw `sale_price` would read 0.00 for every product that has none.
     *
     * Tax, flash sales and coupons are deliberately NOT folded in. `Product::ProductPrice()` owns
     * that arithmetic for the storefront and `ARCH-002` forbids a second pricing engine; a channel
     * publishes a list price and the channel's own checkout applies its own rules.
     */
    public function centralPriceFor(int $storeId, int $productId, int $variantId = self::NO_VARIANT): ?float
    {
        $rows = $this->db->select(
            'SELECT price, sale_price FROM products WHERE id = ? AND store_id = ? LIMIT 1',
            [$productId, $storeId]
        );

        if ($rows === []) {
            return null;
        }

        $base = empty($rows[0]->sale_price) ? (float) $rows[0]->price : (float) $rows[0]->sale_price;

        if ($variantId === self::NO_VARIANT) {
            return $base;
        }

        $variant = $this->db->select(
            'SELECT price FROM product_variants WHERE id = ? AND product_id = ? AND store_id = ? LIMIT 1',
            [$variantId, $productId, $storeId]
        );

        if ($variant === [] || (float) $variant[0]->price <= 0) {
            // A variant with no price of its own sells at the product's price, and a variant that
            // is not this store's or not this product's is not a variant of it at all.
            return $base;
        }

        return (float) $variant[0]->price;
    }

    // ---- THE CENTRAL CATALOGUE'S OWN ANSWERS ----------------------------------------------- //

    /** Does this store own that product? The question no global scope answers. */
    private function productBelongsToStore(int $storeId, int $productId): bool
    {
        return $this->db->select(
            'SELECT id FROM products WHERE id = ? AND store_id = ? LIMIT 1',
            [$productId, $storeId]
        ) !== [];
    }

    /**
     * Does the central catalogue sell it?
     *
     * `status = 1` is this platform's own spelling for a sellable product, as
     * `ProductController` and the storefront listings use it.
     */
    private function centralCatalogueSells(int $storeId, int $productId): bool
    {
        return $this->db->select(
            'SELECT id FROM products WHERE id = ? AND store_id = ? AND status = 1 LIMIT 1',
            [$productId, $storeId]
        ) !== [];
    }
}
