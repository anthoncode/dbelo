<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Proof that a given person was sent a given campaign.
 *
 * Written BEFORE the email goes out, not after: the unique index then makes
 * a duplicate impossible even if the worker dies mid-send and the job is
 * retried.
 */
class CampaignSend extends Model
{
    use Prunable;

    protected $guarded = [];

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'sent_at' => 'datetime',
            'failed_at' => 'datetime',
        ];
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class);
    }

    public function subscriber(): BelongsTo
    {
        return $this->belongsTo(Subscriber::class);
    }

    /**
     * One row per email per campaign, kept for a year.
     *
     * The totals that matter — sent, opened, clicked — are counters on the
     * campaign itself, so a year-old campaign keeps its numbers after every
     * one of its rows is gone. What disappears is the per-recipient detail,
     * which is only ever read in the days after a send.
     *
     * It is also the one table here holding an address alongside a behaviour,
     * so not keeping it forever is the privacy-respecting default as well as
     * the tidy one.
     *
     * ── NOT created_at: THIS TABLE HAS NO TIMESTAMPS ─────────────────────
     *
     * $timestamps is false eleven lines above, and the migration creates
     * campaign_sends with sent_at, failed_at and error — no created_at, no
     * updated_at. Filtering on created_at was therefore a column that never
     * existed, and `model:prune` died on it every night at 03:50 with
     * "Unknown column 'created_at' in 'WHERE'".
     *
     * It ran for two months before anybody looked. Two details made it
     * invisible: the failure was a scheduled task, which nobody watches,
     * and CampaignSend is LAST of the five models in that one command — so
     * NotFound, SearchDaily, ErrorDaily and WebhookEvent all pruned
     * normally first and only this table silently kept everything. Worth
     * knowing if a model is ever added to that list: anything placed after
     * a model that throws stops being pruned too, and nothing says so.
     *
     * ── WHY BOTH COLUMNS, AND WHY A NULL ROW SURVIVES ────────────────────
     *
     * A row is written BEFORE the email goes out, so both columns are null
     * for the moment between the record and the attempt. One of them is set
     * the instant either outcome happens, which makes them together the
     * date of the row.
     *
     * A row with NEITHER set a year later is not old data, it is a send
     * that was recorded and then never happened — the only kind of row on
     * this table anybody could still need to act on. Keeping it is the same
     * rule WebhookEvent follows for pending and failed events, for the same
     * reason: a cleanup must never be what removes the evidence that
     * something was left undone.
     */
    public function prunable(): Builder
    {
        $cutoff = now()->subYear();

        return static::query()->where(fn (Builder $row) => $row
            ->where('sent_at', '<', $cutoff)
            ->orWhere('failed_at', '<', $cutoff));
    }
}
