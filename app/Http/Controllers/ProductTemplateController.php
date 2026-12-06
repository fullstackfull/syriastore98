<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\ProductBrand;
use App\Models\ProductLabel;
use App\Models\Shipping;
use App\Models\Tag;
use App\Models\Tax;
use App\Services\Catalogue\ProductTemplates;
use App\Support\Catalogue\BusinessTypeRegistry;
use App\Support\Catalogue\ProductTemplate;
use App\Support\Tenancy\OperatorStoreSelection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * MASTER PLAN `PRD-002` (`GAP-183`) — THE MERCHANT'S SCREEN FOR REUSABLE PRODUCT TEMPLATES.
 * =================================================================================================
 *
 * «خصائص وقوالب حسب نوع النشاط.» — *attributes and templates by business type*, the recovered plan
 * §04-A, with §02-E's «تُجهّز الواجهة لاستيعاب قوالب المنتجات» / *the interface is prepared to
 * accommodate product templates*.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT WAS THERE BEFORE THIS, AND IT IS NOT "NOTHING" — IT IS THE SHAPE NO CENSUS CAN SEE
 * -------------------------------------------------------------------------------------------------
 *
 * The owner's `J61` authorised *"a configurable business-type allowlist and associated
 * product-template architecture"* and {@see BusinessTypeRegistry} delivered it: types, templates,
 * field names, labels, a per-store choice re-validated on every read, and a writer that refuses
 * anything off the list. It then had **no caller in `app/` at all** — the traceability row records
 * that its only three call sites were in its own test — so every merchant in the product had the
 * architecture and no door, which is the same shape `J62`'s bundle engine was in before its
 * composer and the shape `DeliveredScreenReachabilityTest` cannot ask about, because a service
 * layer with no routes has no routes to census.
 *
 * This controller is the door, and it is the FIRST application caller of the registry
 * ({@see \App\Services\Catalogue\ProductTemplates::suggestedNamesFor()}, reached from
 * {@see index()}, and {@see businessType()} for the write).
 *
 * -------------------------------------------------------------------------------------------------
 * THE TWO HALVES OF `PRD-002` HAVE DIFFERENT OWNERS, AND THIS SCREEN KEEPS THEM APART
 * -------------------------------------------------------------------------------------------------
 *
 * **The business type is the OWNER's**, and nothing here invents one. `J61`'s words are *"Do not
 * invent an authoritative market taxonomy"*; `config/business_types.php` is empty by decision, so
 * {@see businessType()} refuses every value today and the screen says why in the merchant's own
 * language — distinguishing *"the platform has configured no business types"* from *"that is not one
 * of them"*, which are the registry's own two reasons and the only two a merchant can act on
 * differently.
 *
 * **The templates are the MERCHANT's**, and they need no taxonomy. A shop repeats the same category,
 * taxes, brand, label and shipping method on every product it adds; the merchant says so once and
 * spawns products from it. When the owner later populates the allowlist, the type's template NAMES
 * appear on this same screen as starting points and nothing here changes.
 *
 * -------------------------------------------------------------------------------------------------
 * WHICH REQUEST KEY EACH HANDLER READS, STATED RATHER THAN IMPLIED
 * -------------------------------------------------------------------------------------------------
 *
 * `Request::__get` reads `all()` BEFORE route parameters, so `$request->key` would resolve to a
 * POSTED BODY KEY when both exist — and a guard that authorises one row while the handler mutates
 * another is not a guard. {@see destroy()} therefore takes the template key as a METHOD ARGUMENT,
 * which is the route parameter and which no body key can change.
 *
 * {@see store()} reads the body, because the body IS the template. Every id it carries is then
 * checked against the store's own rows by
 * {@see \App\Services\Catalogue\ProductTemplates::remember()} — asking about the ROWS and not
 * comparing two caller-supplied values, which is the difference between a tenant check and an
 * arithmetic identity.
 *
 * -------------------------------------------------------------------------------------------------
 * TENANCY AND THE GATE
 * -------------------------------------------------------------------------------------------------
 *
 * The permissions are `Manage Products` (read) and `Edit Products` (write) — EXISTING seeded names
 * from `Utility::addNewData()`, checked by `CataloguePermissionNamesExistTest`. Laratrust runs with
 * `permissions_as_gates => false`, so `@can()` and `$user->can()` are ALWAYS false here and the
 * check is `isAbleTo()`; and a permission no row exists for can be held by no role, so gating on a
 * new name would be a permanent 403.
 *
 * THERE IS NO OPERATOR LIMB, for the reason `ProductBundleDefinitionController` and
 * `ProductComplementController` both record: `getCurrentStore()` answers a literal `1` for a
 * `super admin` with no `current_store`, and store 1 is a real merchant's store — so an operator
 * limb here would be a door into one tenant's catalogue rather than a bypass of a permission. A
 * WRITE door refuses instead of narrowing: `OperatorStoreSelection::NO_STORE` is right for a report,
 * which reads zero rows and keeps its shape, but here it would store a template against a store
 * that does not exist.
 *
 * THE OPERATOR WHO **HAS** CHOSEN A STORE IS A RECORDED RESIDUAL, identical to those two
 * controllers: a `super admin` who has switched `users.current_store` into a merchant's store
 * (audited as `operator_store_switched`) and who also holds `Edit Products` would write templates
 * into that merchant's catalogue. Inherited platform behaviour, and the operator holds neither
 * product permission by default. Stated so that it is not later mistaken for something this slice
 * opened, and so the next reader does not add an operator limb believing it to be the gap.
 */
class ProductTemplateController extends Controller
{
    public function __construct(private ?ProductTemplates $templates = null)
    {
        $this->templates = $templates ?: new ProductTemplates();
    }

    /** @return array{0: ?RedirectResponse, 1: ?int} the refusal (if any) and the caller's store */
    private function gate(string $permission): array
    {
        $user = auth()->user();

        if (! $user || ! $user->isAbleTo($permission)) {
            return [redirect()->back()->with('error', __('Permission denied.')), null];
        }

        if (OperatorStoreSelection::unchosen()) {
            OperatorStoreSelection::logRefusal('ProductTemplateController::' . $permission);

            return [redirect()->back()->with('error', __('Select a store before editing product templates.')), null];
        }

        $id = getCurrentStore();

        return [null, $id === null || $id === '' ? null : (int) $id];
    }

    public function index()
    {
        [$refusal, $storeId] = $this->gate('Manage Products');

        if ($refusal) {
            return $refusal;
        }

        if ($storeId === null) {
            return redirect()->back()->with('error', __('No store is selected.'));
        }

        return view('product_template.index', [
            'templates' => $this->templates->forStore($storeId),
            'choices' => $this->choices($storeId),
            'businessTypes' => BusinessTypeRegistry::types(),
            'businessType' => BusinessTypeRegistry::forStore($storeId),
            'suggested' => $this->templates->suggestedNamesFor($storeId),
        ]);
    }

    /**
     * EVERY CATALOGUE ROW THE MERCHANT MAY PUT ON A TEMPLATE, each read with an explicit
     * `store_id` predicate.
     *
     * Six queries and six predicates rather than one helper, because a helper taking a table name
     * is a helper that can be handed a table with no `store_id` and answer the whole platform's
     * rows. These are the same reads `ProductController::create()` performs for the form this
     * screen feeds, and the brand and label lists carry its `status` filter too, so a template
     * cannot name a brand the form would not offer.
     *
     * @return array<string, \Illuminate\Support\Collection<int, \Illuminate\Database\Eloquent\Model>>
     */
    private function choices(int $storeId): array
    {
        return [
            'categories' => Category::query()->where('categories.store_id', $storeId)
                ->orderBy('name')->get(['id', 'name']),
            'tags' => Tag::query()->where('tags.store_id', $storeId)
                ->orderBy('name')->get(['id', 'name']),
            'taxes' => Tax::query()->where('taxes.store_id', $storeId)
                ->orderBy('name')->get(['id', 'name']),
            'brands' => ProductBrand::query()->where('product_brands.store_id', $storeId)
                ->where('product_brands.status', 1)->orderBy('name')->get(['id', 'name']),
            'labels' => ProductLabel::query()->where('product_labels.store_id', $storeId)
                ->where('product_labels.status', 1)->orderBy('name')->get(['id', 'name']),
            'shippings' => Shipping::query()->where('shippings.store_id', $storeId)
                ->orderBy('name')->get(['id', 'name']),
        ];
    }

    public function store(Request $request): RedirectResponse
    {
        [$refusal, $storeId] = $this->gate('Edit Products');

        if ($refusal) {
            return $refusal;
        }

        if ($storeId === null) {
            return redirect()->back()->with('error', __('No store is selected.'));
        }

        $definition = $this->definitionFrom($request);

        /*
         * THE KEY COMES FROM THE SERVICE AND NOT FROM THE REQUEST, for an EDIT as well as a
         * creation, and the difference is which one the merchant asked for.
         *
         * An edit posts the key it is editing, so that key is honoured — but only after it is
         * checked to be a key this store already holds. A posted key that this store does not hold
         * is NOT created under the caller's name: it would let a crafted form seed a key of the
         * attacker's choosing, and more practically it would let two browser tabs silently
         * overwrite each other. Anything else is a creation and gets a free key derived from the
         * label.
         */
        $posted = $request->input('key');
        $key = is_string($posted) && $this->templates->forKey($storeId, $posted) !== null
            ? $posted
            : $this->templates->freeKeyFor($storeId, $request->input('label'));

        return $this->answer(
            $this->templates->remember($storeId, $key, $definition, auth()->id())
        );
    }

    /**
     * Remove one template.
     *
     * `$key` IS THE ROUTE PARAMETER — see the class docblock. The products already created from the
     * template are not touched, which the confirmation on the screen says in so many words: a
     * template is a starting point, not a link.
     */
    public function destroy($key): RedirectResponse
    {
        [$refusal, $storeId] = $this->gate('Edit Products');

        if ($refusal) {
            return $refusal;
        }

        if ($storeId === null) {
            return redirect()->back()->with('error', __('No store is selected.'));
        }

        $outcome = $this->templates->forget($storeId, is_string($key) ? $key : null);

        return $outcome === ''
            ? redirect()->back()->with('success', __('Product template removed.'))
            : $this->answer($outcome);
    }

    /**
     * THE STORE'S BUSINESS TYPE — the owner's half of `PRD-002`, written through the allowlist.
     *
     * The value is checked against {@see BusinessTypeRegistry}'s list and nowhere else, and the two
     * refusal reasons are reported separately because they are opposite facts: `NONE_CONFIGURED` is
     * the platform owner's withheld decision and the merchant can do nothing about it, while
     * `NOT_ON_THE_LIST` is a value to correct. A single "could not save" would tell a merchant to
     * fix something they cannot.
     *
     * With the allowlist empty every value is refused, which is `J61`'s posture exactly: the door is
     * built, gated and closed.
     */
    public function businessType(Request $request): RedirectResponse
    {
        [$refusal, $storeId] = $this->gate('Edit Products');

        if ($refusal) {
            return $refusal;
        }

        if ($storeId === null) {
            return redirect()->back()->with('error', __('No store is selected.'));
        }

        $outcome = BusinessTypeRegistry::rememberForStore(
            $storeId,
            $request->input('business_type'),
            auth()->id()
        );

        return match ($outcome) {
            '' => redirect()->back()->with('success', __('Business type saved.')),
            BusinessTypeRegistry::NONE_CONFIGURED => redirect()->back()
                ->with('error', __('No business types are configured on this platform yet.')),
            default => redirect()->back()
                ->with('error', __('That is not one of the configured business types.')),
        };
    }

    /**
     * THE POSTED FORM, COPIED AND NOT COMPLETED.
     *
     * A key appears in the returned definition only if the request carried it. `has()` is
     * key-existence and not truthiness, which is the distinction {@see ProductTemplate::fromArray()}
     * was written to preserve: a template that *helpfully* supplied a brand the merchant never chose
     * would put that brand on every product spawned from it, and every test would stay green
     * because the template stored would be valid — just not the merchant's.
     *
     * AN EMPTY SELECT IS AN UNSTATED DEFAULT AND NOT A REFUSAL, which is the one place this method
     * does more than copy. The shipped selects carry a `<option value="">Select …` placeholder, so
     * an untouched control posts `''` — and `ProductTemplate` refuses `''` for an id on purpose,
     * because there is no row `0` and no row `''`. Dropping an empty single select here is
     * therefore how "I did not choose a brand" reaches the parser as the absent key it really is.
     * A BLANK the merchant typed into a text field is a different matter and does not arise: every
     * field on this form is a select or a checkbox.
     */
    private function definitionFrom(Request $request): array
    {
        $definition = ['label' => $request->input('label')];

        foreach (ProductTemplate::SINGLE_IDS as $field) {
            if ($request->has($field) && $request->input($field) !== '' && $request->input($field) !== null) {
                $definition[$field] = $request->input($field);
            }
        }

        foreach (ProductTemplate::ID_LISTS as $field) {
            if ($request->has($field)) {
                $definition[$field] = $request->input($field);
            }
        }

        /*
         * THE FLAGS ARE READ WITH `has()` AND NOT COERCED. The create form posts each as a hidden
         * `0` followed by a checkbox `1`, so an unticked box really does arrive as `'0'` — a stated
         * false, not an absent key. A template that omits the pair entirely says nothing about
         * publishing or stock tracking and the form's own default stands.
         */
        foreach (ProductTemplate::FLAGS as $field) {
            if ($request->has($field)) {
                $definition[$field] = $request->input($field);
            }
        }

        if ($request->has('tax_status') && $request->input('tax_status') !== '') {
            $definition['tax_status'] = $request->input('tax_status');
        }

        return $definition;
    }

    /**
     * ONE SENTENCE PER REFUSAL REASON, because the reasons are different facts.
     *
     * `CLAUDE.md` §1: a refusal assertion must be keyed on the REASON — a gateless handler's own
     * "not found" branch is also a 302, so a 302 from a missing row and a 302 from a gate are the
     * same status and opposite facts. The same applies to the merchant reading the screen.
     */
    private function answer(string $outcome): RedirectResponse
    {
        return match ($outcome) {
            '' => redirect()->back()->with('success', __('Product template saved.')),
            ProductTemplates::FOREIGN_ROW => redirect()->back()
                ->with('error', __('One of those defaults is not in your store.')),
            ProductTemplates::UNKNOWN_ROW => redirect()->back()
                ->with('error', __('One of those defaults no longer exists.')),
            ProductTemplates::TOO_MANY => redirect()->back()
                ->with('error', __('You already have the most templates a store may keep. Remove one first.')),
            default => redirect()->back()
                ->with('error', __('Give the template a name, and choose only defaults from your own catalogue.')),
        };
    }
}
