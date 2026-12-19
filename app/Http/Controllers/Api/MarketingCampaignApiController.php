<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Policies\UserPolicy;
use App\Support\Api\AdminApiStore;
use App\Support\Api\StockHoldPayload;
use App\Support\Marketing\CampaignStatus;
use App\Support\Marketing\Campaigns;
use App\Traits\ApiResponser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `MKT-camp(a)` — THE MERCHANT'S MARKETING CAMPAIGNS ON A PHONE, READ-ONLY.
 * =================================================================================================
 *
 * The merchant web panel has had the campaigns screen since `MKT` campaigns shipped
 * ({@see \App\Http\Controllers\MarketingCampaignController::index()}): the store's email campaigns
 * with their status (draft / scheduled / sending / sent / cancelled) and the counts each send
 * decided (eligible, sent, excluded, failed). The admin API had NO door and the admin app NO screen,
 * so a merchant away from a desk could not SEE which campaigns exist or how a send went. This is that
 * door — the sibling of {@see LoyaltyProgrammeApiController} and {@see ReferralProgrammeApiController},
 * built the same way.
 *
 * It computes NOTHING of its own. The list is {@see Campaigns::page()}, the SAME authority the web
 * screen reads, and the status vocabulary is {@see CampaignStatus} — so the app and the web screen
 * cannot disagree.
 *
 * -------------------------------------------------------------------------------------------------
 * READ ONLY, AND THAT IS LOAD-BEARING — THE APP DOES NOT SEND
 * -------------------------------------------------------------------------------------------------
 *
 * This door CANNOT compose, preview, schedule, send or cancel a campaign. Sending is consent-gated
 * and its enforcement is an owner decision (`D8`); a phone that could trigger a send would route
 * around the review the web composer/preview/send flow carries. So the app LISTS and the web SENDS.
 * NO message BODY travels either — only the campaign's name, subject, status and counts, which is
 * what a status screen needs; the body is the composer's, on the web.
 *
 * It takes NO id of any kind from the request. The only inputs are `store_id` (which selects among
 * the PRINCIPAL's own stores only, {@see AdminApiStore::forPrincipal()}), `page` and `lang`.
 *
 * -------------------------------------------------------------------------------------------------
 * THE AUTHORIZATION MIRRORS THE WEB TWIN — `Manage Campaigns`, NO TENANT-OWNER PASS
 * -------------------------------------------------------------------------------------------------
 *
 * The web door gates on {@see \App\Services\MarketingScreenAccess::refusal()} with `Manage
 * Campaigns`, operator-first and with **no** `creatorId() === id` tenant-owner pass — the same owner
 * decision the loyalty and referral doors record. So this door carries NO owner limb either.
 *
 *   1. **OPERATOR FIRST.** `isAbleTo()` ALONE refuses the platform operator; {@see UserPolicy::isOperator()}
 *      decides them by the `users.type` string. An operator who NAMED no store gets `no_store`.
 *   2. **THEN `Manage Campaigns`**, the web twin's permission and nothing broader.
 *
 * **`custom.auth` IS NOT THE GATE** (a Customer's and a DeliveryBoy's token both pass it while
 * `auth('web')` stays null). **NEVER A 401 ON ANY PATH** — every refusal is HTTP 200 + `status: 0`
 * keyed on `data.outcome`, translated through {@see StockHoldPayload::phraseFor()}.
 *
 * @see \App\Http\Controllers\MarketingCampaignController::index()  the web twin this mirrors
 * @see \App\Support\Marketing\Campaigns                            the one authority for the list
 */
class MarketingCampaignApiController extends Controller
{
    use ApiResponser;

    /** The permission the web twin requires. No tenant-owner pass — see the class docblock. */
    public const PERMISSION = 'Manage Campaigns';

    private const OUTCOME_NOT_AUTHORISED = 'not_authorised';
    private const OUTCOME_NO_STORE = 'no_store';

    private const REFUSED_NOT_AUTHORISED = 'You do not have permission to view campaigns.';
    private const REFUSED_NO_STORE = 'Choose a store first.';

    /**
     * `GET api/admin/marketing-campaigns` — the store's campaigns, newest first.
     *
     *     store_id   optional; selects among the PRINCIPAL's own stores only {@see AdminApiStore}.
     *     page       optional; Laravel's own paginator resolver reads it and coerces a bad value to 1.
     *     lang       optional; the language the refusal sentences come back in.
     *
     * READ ONLY. Reuses the web screen's authority; computes nothing of its own.
     */
    public function index(Request $request): JsonResponse
    {
        $principal = auth('web')->user();

        if (! $principal instanceof User) {
            return $this->refuse($request, null, self::OUTCOME_NOT_AUTHORISED, self::REFUSED_NOT_AUTHORISED);
        }

        $isOperator = UserPolicy::isOperator($principal);

        if (! $isOperator && ! $principal->isAbleTo(self::PERMISSION)) {
            return $this->refuse($request, $principal, self::OUTCOME_NOT_AUTHORISED, self::REFUSED_NOT_AUTHORISED);
        }

        $storeId = AdminApiStore::forPrincipal($request, $principal);

        if ($storeId === null) {
            return $this->refuse($request, $principal, self::OUTCOME_NO_STORE, self::REFUSED_NO_STORE);
        }

        /* The whole feature stands down where its tables are absent, and says so in words rather than
           answering an empty list the merchant reads as "no campaigns". */
        if (! Campaigns::available()) {
            return $this->success([
                'store_id' => $storeId,
                'available' => false,
                'campaigns' => [],
                'pagination' => $this->emptyPagination(),
            ], 'marketing campaigns');
        }

        $page = Campaigns::page($storeId);

        $rows = [];

        foreach ($page as $campaign) {
            $status = CampaignStatus::tryFromStored($campaign->status ?? null);

            $rows[] = [
                'id' => (int) $campaign->id,
                'name' => (string) ($campaign->name ?? ''),
                'subject' => (string) ($campaign->subject ?? ''),
                'channel' => (string) ($campaign->channel ?? 'email'),
                /* The machine status key AND the server's English label — the app owns its own
                   translated label from the key, and the label is the fallback. NO message body. */
                'status' => $status->value,
                'status_label' => $status->label(),
                'status_tone' => $status->tone(),
                /* The segment's display name AS AT SEND, or null for a draft — never a customer id. */
                'segment_name' => $campaign->segment_name_at_send === null
                    ? null
                    : (string) $campaign->segment_name_at_send,
                'scheduled_at' => $campaign->scheduled_at === null ? null : (string) $campaign->scheduled_at,
                'finished_at' => $campaign->finished_at === null ? null : (string) $campaign->finished_at,
                /* The counts each send decided — integers, not money. */
                'eligible_count' => (int) ($campaign->eligible_count ?? 0),
                'sent_count' => (int) ($campaign->sent_count ?? 0),
                'excluded_count' => (int) ($campaign->excluded_count ?? 0),
                'failed_count' => (int) ($campaign->failed_count ?? 0),
            ];
        }

        return $this->success([
            'store_id' => $storeId,
            'available' => true,
            'campaigns' => $rows,
            /* The pagination shape `Api\DashboardController::CustomerList()` already publishes. */
            'pagination' => [
                'total' => $page->total(),
                'per_page' => $page->perPage(),
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'has_more' => $page->hasMorePages(),
            ],
        ], 'marketing campaigns');
    }

    /** @return array<string, int|bool> */
    private function emptyPagination(): array
    {
        return [
            'total' => 0,
            'per_page' => 20,
            'current_page' => 1,
            'last_page' => 1,
            'has_more' => false,
        ];
    }

    private function refuse(Request $request, ?User $principal, string $outcome, string $phrase): JsonResponse
    {
        return $this->error(
            ['outcome' => $outcome],
            StockHoldPayload::phraseFor($phrase, AdminApiStore::locale($request, $principal))
        );
    }
}
