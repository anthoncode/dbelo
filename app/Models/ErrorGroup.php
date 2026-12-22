<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * One distinct problem, however many times it happened.
 */
class ErrorGroup extends Model
{
    use Prunable;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'last_context' => 'array',
            'first_seen_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'resolved_at' => 'datetime',
            'regressed_at' => 'datetime',
        ];
    }

    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    public function daily(): HasMany
    {
        return $this->hasMany(ErrorDaily::class);
    }

    /* ─────────────────────────── State ─────────────────────────── */

    public function isOpen(): bool
    {
        return $this->status === 'open';
    }

    /**
     * New enough that somebody should look now.
     *
     * The alarm in an error tracker is not the count, it is the age of the
     * FIRST occurrence. Something seen for the first time an hour ago is a
     * thing you just broke; the same message at 40,000 occurrences since
     * March is scenery you have already decided to live with.
     */
    public function isNew(): bool
    {
        return $this->first_seen_at?->gt(now()->subDay()) ?? false;
    }

    /** Came back after somebody said it was fixed. */
    public function hasRegressed(): bool
    {
        return $this->regressed_at !== null && $this->isOpen();
    }

    /**
     * ── WHY THE AUDIT LIVES HERE AND NOT AT THE BUTTONS ──────────────────
     *
     * Because there are four ways into each of these now — the row button,
     * the bulk bar, the clear-everything button and an artisan command —
     * and a trail that is written at the call site is a trail with however
     * many holes in it as somebody forgot. Written where the state actually
     * changes, a route added next year is audited without anybody
     * remembering to.
     *
     * $audit exists for exactly one case: an action over many rows at once,
     * which writes ONE row saying so instead of fourteen hundred. The
     * activity log's own rule is that burying the twenty entries a year
     * that matter is the way it stops being read.
     *
     * This was added on 22 December 2026, after twenty groups were reopened
     * in the same second by something nobody could identify afterwards —
     * because none of this was recorded anywhere.
     */
    public function resolve(bool $audit = true): void
    {
        $this->update([
            'status' => 'resolved',
            'resolved_at' => now(),
            'resolved_by' => auth()->id(),
            // Cleared on purpose: the next regression should be about THIS
            // fix, not still flagged for the one before it.
            'regressed_at' => null,
        ]);

        if ($audit) {
            ActivityLog::record('error.resolved', $this, $this->shortClass().' — '.$this->shortMessage());
        }
    }

    public function mute(bool $audit = true): void
    {
        $this->update(['status' => 'muted', 'resolved_at' => null, 'regressed_at' => null]);

        if ($audit) {
            ActivityLog::record('error.muted', $this, $this->shortClass().' — '.$this->shortMessage());
        }
    }

    public function reopen(bool $audit = true): void
    {
        $this->update(['status' => 'open', 'resolved_at' => null, 'resolved_by' => null]);

        if ($audit) {
            ActivityLog::record('error.reopened', $this, $this->shortClass().' — '.$this->shortMessage());
        }
    }

    /* ────────────────────────── Presentation ────────────────────────── */

    /** The message, short enough for a list row. */
    public function shortMessage(): string
    {
        return Str::limit(preg_replace('/\s+/', ' ', trim($this->message)), 160);
    }

    public function shortClass(): string
    {
        return class_basename($this->class);
    }

    /**
     * Where in the code, as "file:line".
     *
     * NOT called where(). Eloquent forwards unknown static calls to the
     * query builder through __callStatic, but a real public method wins that
     * race — so defining where() on a model silently turns every
     * ErrorGroup::where(...) in the application into a fatal
     * "cannot be called statically". Model methods must never take a name
     * the query builder already owns.
     */
    public function location(): ?string
    {
        return $this->file ? $this->file.':'.$this->line : null;
    }

    /**
     * Counts for the last N days, oldest first, with gaps filled.
     *
     * Zero-filled deliberately: a sparkline drawn only from the days that
     * have rows compresses a quiet fortnight into nothing and makes a single
     * old spike look like a current one.
     *
     * @return array<int, array{date: string, count: int}>
     */
    public function trend(int $days = 30): array
    {
        $rows = $this->daily()
            ->where('date', '>=', now()->subDays($days - 1)->toDateString())
            ->pluck('count', 'date');

        $series = [];

        for ($i = $days - 1; $i >= 0; $i--) {
            $date = now()->subDays($i)->toDateString();
            $series[] = ['date' => $date, 'count' => (int) ($rows[$date] ?? 0)];
        }

        return $series;
    }

    /* ─────────────────────────── Scopes ─────────────────────────── */

    public function scopeSearch(Builder $query, ?string $term): Builder
    {
        if (blank($term)) {
            return $query;
        }

        $like = '%'.str_replace(['%', '_'], ['\%', '\_'], trim($term)).'%';

        return $query->where(fn (Builder $q) => $q
            ->where('message', 'like', $like)
            ->orWhere('class', 'like', $like)
            ->orWhere('file', 'like', $like));
    }

    /**
     * Groups nobody has cared about for a long time.
     *
     * Only ever prunes what a person has already dispositioned — resolved or
     * muted — and only once it has been quiet for six months. An OPEN group
     * is never pruned however old it is: nobody looked at it, and deleting
     * an unexamined error is deciding it did not matter on the operator's
     * behalf.
     */
    public function prunable(): Builder
    {
        /*
         * THIRTY DAYS, lowered from a hundred and eighty on 22 December
         * 2026.
         *
         * A resolved group is kept for one reason: so that a recurrence can
         * be recognised as a RETURN rather than arriving as a brand new
         * problem with no history. That memory only has to outlast the
         * window in which the fault could plausibly come back — and a fault
         * that has been silent for a month is one the fix held for.
         *
         * Six months bought a little more certainty and cost the screen its
         * legibility: the resolved tab reached 221 rows, which is a wall
         * rather than a record, and a wall is not read. The thing being
         * protected was the operator's ability to notice something, so
         * trading that for a longer memory had it backwards.
         *
         * An OPEN group is still never pruned at any age. Nobody looked at
         * it, and deleting an unexamined error decides on the operator's
         * behalf that it did not matter.
         */
        return static::query()
            ->whereIn('status', ['resolved', 'muted'])
            ->where('last_seen_at', '<', now()->subDays(30));
    }
}
