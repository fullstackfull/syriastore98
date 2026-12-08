<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Contracts\Auth\CanResetPassword as CanResetPasswordContract;
use Illuminate\Auth\Passwords\CanResetPassword;
use App\Notifications\ResetPasswordNotification;
use Illuminate\Notifications\Messages\MailMessage;
use Laravel\Sanctum\HasApiTokens;
use Laravel\Paddle\Billable;
use GeneaLabs\LaravelModelCaching\Traits\Cachable;
use Illuminate\Database\Eloquent\SoftDeletes;  
use App\Models\Concerns\BelongsToStore;
use App\Support\Customers\CustomerOrderValue;
class Customer extends Authenticatable implements CanResetPasswordContract
{

    use Cachable, Notifiable, CanResetPassword,HasApiTokens,Billable,SoftDeletes, BelongsToStore;

    /**
     * `P05-04`. THE MEMO BEHIND `orderValue()`, AND IT IS A STATIC `WeakMap` RATHER THAN AN
     * INSTANCE PROPERTY FOR A REASON WORTH READING BEFORE SIMPLIFYING IT.
     *
     * `Customer` is `Cachable`. The caching package puts resolved MODEL INSTANCES in the cache
     * store, and production runs `CACHE_STORE=database`, so a cached instance is `serialize()`d --
     * which captures private properties. An instance property holding these figures would
     * therefore be persisted with the row and served to a LATER REQUEST, as a customer's order
     * count and lifetime value computed at some unknown earlier moment. That is the stale-read
     * hazard `CLAUDE.md` records for raw writes, arriving from the opposite direction: not a write
     * that fails to invalidate, but a derived figure that gets cached along for the ride.
     *
     * NOT MEASURED, AND IT DOES NOT NEED TO BE. A static property is not serialised with an
     * instance under any outcome, and a `WeakMap` entry dies with the object it is keyed on, so
     * this shape is correct whether or not the package would in fact have carried the property --
     * and it costs nothing over the instance property it replaces. The claim being made here is
     * about `serialize()` and about the package storing instances; the claim NOT being made is that
     * the stale read was observed.
     *
     * NOR A STATIC MAP KEYED BY ID, which was the first draft and is wrong in a way that only a
     * test would have shown: `RefreshDatabase` rolls back between cases, so customer id 1 in one
     * test and customer id 1 in the next are different people in one PHP process. Keying on the
     * OBJECT cannot collide.
     *
     * A fresh query gives fresh figures (`$customer->fresh()`), exactly like an eager-loaded
     * relation, which is why the tests for these figures re-read the customer after seeding.
     *
     * @var \WeakMap<self, CustomerOrderValue>|null
     */
    private static ?\WeakMap $orderValueMemos = null;

    protected $guard = 'customers';
    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'first_name',
        'last_name',
        'email',
        'password',
        'profile_image',
        'type',
        'email_verified_at',
        'mobile',
        'register_type',
        'regiester_date',
        'last_active',
        'status',
        'date_of_birth',
        'firebase_token',
        'device_type',
        'google_id',
        'apple_id',
        'facebook_id',
        'password_otp',
        'password_otp_datetime',
        
        'store_id',
        'affiliate_code',
        'used_affiliate_code',
        'commission_amount',
        'remember_token',
        'created_by',
        'social_id',
        'social_type'
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'password_otp',   // P1-SEC-16: the reset one-time code / hash rode toArray()/JSON
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
        'password' => 'hashed',
    ];

    // *********************************
    protected $appends = ["demo_field", "name", "address", "postcode"];

    public function getDemoFieldAttribute()
    {
        return 'demo_field';
    }

    public function getNameAttribute()
    {
        return $this->first_name.' '.$this->last_name;
    }

    public function getAddressAttribute()
    {
        $address  = '';
        if(!empty(auth('customers')->user())) {
            $DeliveryAddress = DeliveryAddress::where('customer_id', auth('customers')->user()->id)->where('default_address', 1)->first();
            if(!empty($DeliveryAddress)) {
                $address = $DeliveryAddress->address;
            } else {
                $DeliveryAddress = DeliveryAddress::where('customer_id', auth('customers')->user()->id)->where('title', 'main')->first();
                if(!empty($DeliveryAddress)) {
                    $address = $DeliveryAddress->address;
                }
            }
        }
        return $address;
    }

    public function getPostcodeAttribute()
    {
        $address = '';
        if(!empty(auth('customers')->user())) {
            $DeliveryAddress = DeliveryAddress::where('customer_id', auth('customers')->user()->id)->where('default_address', 1)->first();
            $address  = '';
            if(!empty($DeliveryAddress)) {
                $address = $DeliveryAddress->postcode;
            } else {
                $DeliveryAddress = DeliveryAddress::where('customer_id', auth('customers')->user()->id)->where('title',
                'main')->first();
                if(!empty($DeliveryAddress)) {
                    $address = $DeliveryAddress->postcode;
                }
            }
        }
        return $address;
    }

    // *********************************

    public function UserAdditionalDetail()
    {
        return $this->hasOne(UserAdditionalDetail::class, 'user_id',
        'id');
    }

    public static function dateFormat($date)
    {
        $settings = Utility::GetValueByName();

        return date($settings['site_date_format'], strtotime($date));
    }



    protected static function getRelatedSlugs($table, $slug, $id = 0)
    {
        return DB::table($table)->select()->where('slug', 'like', $slug . '%')->where('id', '<>', $id)->get();
    }

    public function creatorId()
    {
        if($this->type == 'admin' || $this->type == 'super admin')
        {
            return $this->id;
        }
        else
        {
            return $this->created_by;
        }
    }

    /**
     * P2.5-PKG-C (F-C-07). THE ORDERS THAT BELONG TO THIS CUSTOMER *IN THIS CUSTOMER'S OWN STORE*.
     *
     * ONE HELPER, BECAUSE THE DEFECT WAS THE DUPLICATION. `Ordercount()` and `total_spend()` were
     * the same five lines twice and BOTH were missing the same predicate, so fixing one would have
     * left the other leaking. They now share this query.
     *
     * WHAT WAS WRONG, MEASURED rather than argued (CustomerOrderAggregateTenancyTest):
     * none of the three queries carried a store predicate, and `Order` is absent from
     * `config/tenancy.php`'s `scoped_models`, so `StoreScope` adds none for any principal.
     *
     *     store A customer, one $100 guest order in A and one $900 guest order in B,
     *     both billed to the same email address:
     *         Ordercount()   -> 2     (should be 1)
     *         total_spend()  -> 1000  (should be 100)
     *
     * So store A's merchant was shown STORE B'S REVENUE attributed to their own customer. The
     * direct branch leaked the same way: `orders.customer_id` carries no composite key with
     * `store_id`, so the same id on an order in another store was counted too.
     *
     * THE GUEST BRANCH IS THE LIVE ONE, not an edge case. It runs whenever no order carries the
     * customer's own id -- the ordinary state for someone who checked out as a guest -- and it
     * matched `order_billing_details` BY EMAIL ACROSS EVERY STORE. That table has no `store_id`
     * column at all (measured), so the only route to a tenant is through `order_id` ->
     * `orders.store_id`, which is what the predicate below does.
     *
     * SERVER-DERIVED, never from request input: the store comes from this customer's own row, and
     * `Customer` is store-scoped, so the row itself was already resolved within a tenant.
     *
     * FAILS CLOSED on a customer with no store: such a row matches no store's orders, and
     * answering with every store's would be the defect inverted.
     *
     * Also no longer loads every matching row twice just to count them.
     */
    private function ownStoreOrders()
    {
        $storeId = (int) ($this->store_id ?? 0);

        if ($storeId <= 0) {
            return Order::whereRaw('1 = 0');
        }

        $direct = Order::where('store_id', $storeId)->where('customer_id', $this->id);

        /*
         * `DATA-007`. THE PROBE ASKS WHETHER ANY DIRECTLY-ATTRIBUTED ORDER WOULD ACTUALLY COUNT,
         * and the narrowing is on the QUESTION, not on the answer: `$direct` is returned
         * unnarrowed, so a future caller that wants every row still gets every row, and both of
         * this method's current callers apply `withoutReissues()` themselves.
         *
         * THE CASE IT FIXES. A reissue copies an order into a SECOND row, so the money is counted
         * on the ORIGINAL and the replacement is excluded. Usually both rows carry this customer's
         * id and the original survives the exclusion. But where the original was a GUEST order
         * (`customer_id = 0`, reachable only through the billing e-mail) and only the replacement
         * carries the id, the direct set contains nothing but replacements -- so an unnarrowed
         * probe would take the direct branch and then exclude every row in it, reporting 0.00 and
         * 0 orders for a customer who really has spending. Asking the narrowed question instead
         * lets the e-mail branch find the original, which is where that money actually is.
         *
         * DECIDED, not inherited: the alternative is to leave the probe wide and accept the
         * under-report. That was rejected because this method's own GAP-156 note argues a guard is
         * justified when "it can only ever REMOVE an over-attribution, never hide a real order" --
         * and the unnarrowed probe does exactly the thing that argument rules out. The e-mail
         * branch it falls through to is already guarded against the blank-address trap directly
         * below, so falling through cannot absorb the store's guest book.
         */
        if (Order::withoutReissues($direct->clone())->exists()) {
            return $direct;
        }

        /*
         * GAP-156: A BLANK E-MAIL MATCHES NOTHING, NOT EVERYTHING.
         *
         * `where('email', '')` matches every billing row whose e-mail is the empty string, and
         * those rows are produced routinely: `AuthorizeNetPaymnetController:1277`,
         * `CinetPayController::getProductStatus`, `EasebuzzController:1073` and
         * `Api\ApiController` all write
         * `!empty($billing['email']) ? $billing['email'] : ''`. (That one citation read
         * `CinetPayController:1137` and went stale on 2026-12-02 when the SaaS plan rail higher up
         * the same file took `GuardsPlanActivation`'s replay guard under `GAP-440`: +71 lines, same
         * write, same claim. It is converted to the METHOD per CLAUDE.md's convention rather than
         * re-pointed, because re-pointing keeps the key that rotted. Its three neighbours are left
         * alone -- converting a citation nobody has broken is wasted risk.) A NULL e-mail is worse -- Laravel
         * rewrites a two-argument `where` with a null value to `whereNull`, and
         * `order_billing_details.email` is nullable -- so it matched every billing row that has
         * no address at all.
         *
         * Either way ONE customer with a blank e-mail absorbed EVERY anonymous order in the
         * store, and their `total_spend()` and `Ordercount()` reported the store's whole guest
         * book as one person's history. That is not a rule anybody chose; it is what
         * `where <column> = ''` does, and it is the same shape as the `customer_id = 0` trap
         * `MetricCaveat::UNIDENTIFIED_CUSTOMERS_EXCLUDED` records -- an "identifier" that is
         * really the absence of one.
         *
         * Found while making the ledger figures follow this method's attribution (GAP-156): the
         * new resolver guarded the blank e-mail and this one did not, so the two covered
         * different order sets. One of them had to move, and a guard is the half that can be
         * justified -- it can only ever REMOVE an over-attribution, never hide a real order.
         *
         * The fallback is scoped through the order rather than the billing row, because that
         * table cannot be scoped on its own.
         */
        $email = trim((string) $this->email);

        if ($email === '') {
            return Order::whereRaw('1 = 0');
        }

        return Order::where('store_id', $storeId)
            ->where('customer_id', 0)
            ->whereIn('id', OrderBillingDetail::where('email', $email)->pluck('order_id'));
    }

    /**
     * `DATA-007`. THE DENOMINATOR OF THE SAME FIGURE `total_spend()` IS THE NUMERATOR OF, SO THE
     * TWO CARRY THE SAME PREDICATE OR THE DIVISION IS WRONG.
     *
     * THIS METHOD WAS THE HALF THE FIRST DATA-007 PASS MISSED, and missing it was worse than
     * leaving both alone -- it replaced one wrong figure with a different wrong one, which is the
     * error that pass's own comment in `HomeController::best_selling_brand_chart()` forbids.
     *
     * MEASURED, for a customer with one 60.00 order that was later reissued:
     *
     *   before DATA-007   spend 120.00 / count 2 = AOV 60.00   (right answer, both halves wrong)
     *   after the first pass   spend 60.00 / count 2 = AOV 30.00, and the row read "2 orders, 60.00"
     *   now               spend  60.00 / count 1 = AOV 60.00
     *
     * The three places that divide them are `CustomerDataTable`'s `aov` column,
     * `customer/filter.blade.php`, and `CustomerListFilter`, where it is a FILTER AXIS -- so a
     * halved AOV did not merely display wrongly, it selected a different set of customers for
     * "AOV between X and Y". `Api\DashboardController`'s two sites wrapped both halves from the
     * start, so for one release the Flutter app and the web panel disagreed about the same
     * customer; they agree again.
     *
     * `withoutReissues()` and NOT `onlyNewSales()`, for the reason `total_spend()` gives at
     * length: an imported historical order is a real order this customer placed, and hiding it
     * would make importing a backlog look like losing one. The two methods must make the same
     * choice, and they do.
     */
    public function Ordercount()
    {
        return $this->orderValue()->orders();
    }

    /**
     * `P05-04` (`D-L-AOV-1`..`3`) -- THE THREE FIGURES THAT ARE ONE QUESTION, RESOLVED TOGETHER.
     *
     * `CustomerOrderValue` holds the definitions and the reasons; this method holds the only thing
     * the MODEL decides, which is which orders are this customer's. That separation is the point:
     * `ownStoreOrders()` is named in exactly one place, so no surface can attribute differently,
     * and the admin API -- which used to count `customer_id` alone and report `0 orders` for a
     * guest-only customer the web panel showed three for -- now goes through here too.
     *
     * MEMOISED PER MODEL INSTANCE, which is a real reduction and not a micro-optimisation. The grid
     * calls `Ordercount()`, `total_spend()` and `aov()` on one row; before this each of those ran
     * `ownStoreOrders()` (a probe query plus the real one) and its own aggregate -- six queries a
     * row for three figures that share a predicate. It is now one probe and one grouped query.
     * The admin API asks four times per customer on a paginated endpoint, so without the memo this
     * change would have been a regression there rather than a reduction.
     *
     * Where the memo lives, and why it is not an instance property, is at `$orderValueMemos`: a
     * `Cachable` model's instances go into the cache store, and a derived money figure must not
     * ride along.
     */
    public function orderValue(): CustomerOrderValue
    {
        /*
         * `DATA-007` IS NAMED HERE **AND** INSIDE `forOrders()`, ON PURPOSE AND NOT BY OVERSIGHT.
         *
         * It is one `whereNull('orders.replaced_order_id')` applied twice, which is idempotent --
         * the same predicate on the same column selects the same rows -- so the only cost is a
         * duplicated clause in the SQL. What it buys is that the rule is VISIBLE at both places a
         * reader can land: `HistoricalOrderImportSalesExclusionTest` requires every statement that
         * names `ownStoreOrders()` and every statement that aggregates `final_price` to carry one
         * of the two sanctioned predicates, and those are two different statements in two
         * different files here. Satisfying the census at one of them and not the other would mean
         * one of the two sites reads as if the rule did not apply to it.
         *
         * The two are not the same claim, either. THIS one says what a customer's history is: a
         * reissue is one sale written twice, so it is not a second order of theirs. The one in
         * `forOrders()` is a guard against a FUTURE caller handing that class an un-narrowed set.
         */
        self::$orderValueMemos ??= new \WeakMap();

        if (! isset(self::$orderValueMemos[$this])) {
            self::$orderValueMemos[$this] = CustomerOrderValue::forOrders(
                Order::withoutReissues($this->ownStoreOrders()),
                (int) ($this->store_id ?? 0)
            );
        }

        return self::$orderValueMemos[$this];
    }

    /**
     * THE AVERAGE ORDER VALUE, or `null` WHEN THERE IS NO AVERAGE TO GIVE.
     *
     * `null` AND NOT `0`, and that is `D-L-AOV-2` rather than a style choice. The five copies of
     * this quotient this method replaces all answered `0` for a customer with no orders, for a
     * customer whose orders really come to 0.00, and (once the money was denominated) for a
     * customer who trades only in another currency -- three different facts printed as one number,
     * in a column a merchant SORTS and SEGMENTS on. `null` renders "Not available", the same words
     * the two ledger columns on the same row already print for an amount they cannot read.
     */
    public function aov(): ?float
    {
        return $this->orderValue()->averageOrderValue();
    }

    /**
     * THE KEY THIS ACCOUNT'S PASSWORD-RESET TOKENS ARE STORED UNDER, and it is deliberately NOT
     * an email address.
     *
     * THE DEFECT THIS CLOSES. config/auth.php declares two password brokers over the SAME table:
     *
     *     'users'     => ['provider' => 'users',     'table' => 'password_reset_tokens', ...]
     *     'customers' => ['provider' => 'customers', 'table' => 'password_reset_tokens', ...]
     *
     * Laravel's DatabaseTokenRepository keys every row on the value this method returns, and
     * exists() matches on that value plus the token hash alone -- nothing records which broker
     * minted the row. While this returned $this->email, a row minted for a CUSTOMER with address E
     * was therefore accepted, verbatim, by the `users` broker for the USER with address E:
     *
     *   mint   Customer\Auth\CustomerLoginController:845-853  Password::broker('customers')->sendResetLink()
     *   accept Auth\NewPasswordController:41                   Password::reset()  -- the DEFAULT broker,
     *                                                          config/auth.php:18 'passwords' => 'users'
     *                                                          on the guest route routes/auth.php:36
     *
     * And the customer reset mail leaves through PER-STORE SMTP that a merchant sets themselves
     * (CustomerLoginController:826-837 reads MAIL_HOST/USERNAME/PASSWORD from that store's Settings,
     * which SettingController writes). Customer registration only rejects a duplicate email WITHIN
     * one store and never consults `users` (CustomerLoginController:728-737). So a merchant could:
     * register a customer in their own store carrying the platform operator's address, request a
     * customer password reset for it, read the token off their own relay, and POST it to
     * /reset-password -- which resets the OPERATOR. A full platform takeover from a merchant
     * account.
     *
     * Three things are closed by namespacing the key rather than by a schema change:
     *   1. a customers-broker token can no longer be found by the users broker -- the dangerous
     *      direction, and the takeover above;
     *   2. nor the reverse, a users-broker token spending itself on a customer account;
     *   3. DatabaseTokenRepository::create() deletes by this same key, so a customer-side request
     *      no longer silently invalidates an operator's in-flight reset (and vice versa), and two
     *      customers who share an address across stores no longer share one token row.
     *
     * WHY IT IS SAFE FOR THE EXISTING FLOW. retrieveByCredentials() resolves the account from the
     * plain `email` in the request, so the reset form is unchanged; only the token LOOKUP uses this
     * key. The reset URL is built from $this->email below, not from here, so the link a customer
     * receives is byte-identical. App\Notifications\CustomResetPasswordNotification does call
     * getEmailForPasswordReset() when building its URL, but it is only ever sent to a User
     * (Auth\PasswordResetLinkController:87), which is untouched.
     *
     * ONE-TIME COST AT DEPLOY: customer reset links already in flight stop validating, because
     * their rows are stored under the old key. The window is the brokers' 60-minute expiry, and
     * the customer simply requests another link.
     */
    public function getEmailForPasswordReset()
    {
        // Never a parsable address, so it cannot collide with a `users` row. Keyed on the id so
        // the token is bound to this one account rather than to an address two accounts may share.
        return 'customer:' . ($this->getKey() ?? 'unsaved:' . $this->email);
    }

    public function sendPasswordResetNotification($token)
    {
        $url = url("/{$this->storeSlug}/reset-password?token={$token}&email={$this->email}");

        $this->notify(new ResetPasswordNotification($url));
    }

    public function getaddress()
    {
        return $this->hasOne(DeliveryAddress::class, 'customer_id', 'id');
    }

    /**
     * P2.5-PKG-C (F-C-07). See `ownStoreOrders()`. This SUMS money, so it was the sharper half of
     * that defect: another store's `final_price` appeared in this store's figure, and the average
     * order value built on it was computed from two wrong inputs.
     *
     * THE CITATIONS THAT WERE HERE ARE GONE RATHER THAN RE-POINTED (`P05-04`): they named
     * `CustomerDataTable:96,202` and `CustomerController:560`, all three stale, and the convention
     * is to cite a METHOD. There is now nothing to cite -- the quotient is `Customer::aov()`,
     * once, and `CustomerOrderValue` holds its definition.
     */
    public function total_spend(){
        /*
         * `DATA-007`. `withoutReissues()`, NOT `newSales()`, and the difference is the whole point.
         *
         * A REISSUE IS A DUPLICATE ROW AND IS NEVER SPENDING. `OrderReplacement::cancelAndReplace()`
         * cancels the original and writes a second row carrying the SAME `final_price`, so a
         * customer who once had an order replaced showed DOUBLE their lifetime spend here — and
         * the average order value was wrong on its numerator while the denominator counted both
         * rows too. The predicate now lives in `CustomerOrderValue::forOrders()`, so a caller
         * cannot ask for a figure that double-counts a replacement.
         *
         * AN IMPORTED HISTORICAL ORDER IS STILL SPENDING, which is why the sales predicate would
         * be wrong here. A merchant imports their history precisely so a customer's record is
         * complete; `newSales()` would hide it and make the migration look like it lost money.
         * The rule the owner approved is that history must not count as a NEW SALE — this figure
         * is not one.
         */
        /*
         * `P05-04` (`D-L-AOV-3`). DENOMINATED, through the shared resolver. This used to be
         * `SUM(final_price)` over whatever `orders.currency_code` the rows happened to carry, so a
         * store that changed currency -- or one that takes a second currency at checkout -- had
         * incommensurable units added together and shown as one total. §28 refuses that for the
         * ranking cards and §11 rule 3 forbids conversion inside a metric; this figure was older
         * than both. It now counts the store's own currency, folds in orders that recorded none
         * (`D-N34` leaves those rows alone) and says so, and lists what was earned in other
         * currencies without adding or converting it -- `orderValue()->note()`.
         */
        return $this->orderValue()->spend();
    }

    public function getTotal()
    {

        $total = $this->last_active;

        return $total;
    }

    public static function customer_field()
    {
        $fields = [
            'Name' => 'Name',
            'Email' => 'Email',
            'Last active' => 'Last active',
            /*
             * `P05-04`. THE KEY STAYS `AOV` AND THE LABEL IS SPELLED OUT, which is the whole reason
             * this map has separate keys and values: the KEY is the string the request carries and
             * `CustomerListFilter::apply()` matches on, and a merchant's saved segment carries it,
             * so renaming it would change which customers an existing segment returns. The VALUE is
             * only the option TEXT -- both views render it through `__()` -- so the dropdown now
             * reads the same words as the column header instead of a trade acronym a merchant has
             * to decode. The `AOV` translation row stays in both locale files and is still pinned
             * by `ArabicInventoryRatchetTest`; nothing is removed.
             */
            'AOV' => 'Average Order Value',
            'No. of Orders' => 'No. of Orders',
            'Total Spend' => 'Total Spend',
            /*
             * GAP-156. THE TWO LEDGER FIELDS, offered BESIDE `Total Spend` and never instead of
             * it. `Total Spend` sums `orders.final_price` with no payment predicate; these two
             * come from the financial record and are defined in
             * PHASE-05-METRIC-DEFINITIONS.md §15. Three fields rather than one repointed field is
             * the deliberate choice: repointing would have changed which customers an existing
             * saved segment returns without anyone being able to see that it had.
             *
             * The keys match `CustomerListFilter::LEDGER_FIELDS` EXACTLY. They are compared with
             * `in_array(..., true)`, so a difference of one character would send the field down
             * the text branch and silently match nothing -- which is how the `Last active` /
             * `Last Active` mismatch (P2.5-R-03) went unnoticed.
             * `CustomerMoneySurfacesTest::test_the_dropdown_offers_exactly_the_field_names_the_filter_compares`
             * pins the two lists together, and its sibling pins that the screen can actually
             * produce an operator for each -- which the first version of this change could not.
             */
            'Payments Collected' => 'Payments Collected',
            'Net Retained' => 'Net Retained',
        ];
        return $fields;
    }

    public static $fields_status = [
        'Includes',
        'Excludes',
    ];

    public static $fields_status1 = [
        'Before',
        'After',
        'Equal',
    ];

    public static $fields_status2 = [
        'Less Than',
        'More Than',
        'Equal',
    ];
}