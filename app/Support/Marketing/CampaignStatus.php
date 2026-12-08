<?php

namespace App\Support\Marketing;

/**
 * `P05-09` — THE FIVE STATES A CAMPAIGN CAN BE IN, AND WHICH TRANSITIONS EXIST.
 *
 * An enum rather than five string literals spread over a controller, a command and three views,
 * because this project has paid repeatedly for a figure or a name restated in several places with
 * nothing checking them (CLAUDE.md §4.1). The transition table is here too, for the same reason:
 * "may this campaign be sent now?" is one question with one answer, and a second copy of it in the
 * controller would be the copy that drifts.
 *
 * THERE IS NO `paused`. A send that is running is a loop inside one request or one command run; a
 * pause would need a resumable cursor, and the unique index on (`campaign_id`, `contact_hash`)
 * already makes a re-run skip what was sent rather than repeat it. Cancelling a draft or a schedule
 * is the control a merchant actually needs, and it exists.
 *
 * `Sending` IS WRITTEN BEFORE THE FIRST MESSAGE AND IS A LOCK, NOT A LABEL. {@see
 * \App\Support\Marketing\Campaigns::claimForSending()} moves a row into it with a conditional
 * `UPDATE ... WHERE status = ?` and sends only if that statement changed a row, so two concurrent
 * runs — the scheduler firing while a merchant clicks Send — cannot both proceed. A row left in
 * `Sending` by a crashed run is visible on the screen as such rather than silently retried.
 */
enum CampaignStatus: string
{
    case Draft = 'draft';
    case Scheduled = 'scheduled';
    case Sending = 'sending';
    case Sent = 'sent';
    case Cancelled = 'cancelled';

    public static function tryFromStored(?string $value): self
    {
        return self::tryFrom((string) $value) ?? self::Draft;
    }

    /** May a merchant still change the message, the audience or the schedule? */
    public function isEditable(): bool
    {
        return $this === self::Draft || $this === self::Scheduled;
    }

    /** May this campaign be handed to the sender now? */
    public function isSendable(): bool
    {
        return $this === self::Draft || $this === self::Scheduled;
    }

    public function isCancellable(): bool
    {
        return $this === self::Draft || $this === self::Scheduled;
    }

    /**
     * The design-system badge tone. Named here and not in the Blade so that the three screens
     * cannot disagree about what `sent` looks like.
     */
    public function tone(): string
    {
        return match ($this) {
            self::Draft => 'neutral',
            self::Scheduled => 'info',
            self::Sending => 'warning',
            self::Sent => 'success',
            self::Cancelled => 'neutral',
        };
    }

    /** The merchant-facing word. Translated at the point of print, never here. */
    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::Scheduled => 'Scheduled',
            self::Sending => 'Sending',
            self::Sent => 'Sent',
            self::Cancelled => 'Cancelled',
        };
    }
}
