<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\ErrorGroup;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Resolving several problems at once.
 *
 * The screen deliberately has no "clear everything": an open group is one
 * nobody has looked at, and deleting an unexamined error decides on the
 * operator's behalf that it did not matter. Resolving is the sanctioned
 * route — it means "tell me if this happens again", and a recurrence
 * reopens the group by itself.
 *
 * That makes doing it to twenty rows at once safe, but only while two
 * properties hold, and both are tested here because both are easy to break
 * by accident later:
 *
 *   1. It acts on what is ON SCREEN. A person can only consent to what they
 *      can read, so a stale tick must not reach a row they cannot see.
 *   2. It leaves alone what is already in the target state, so the moment
 *      somebody first decided is not overwritten by a later button press.
 */
class ErrorBulkActionTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $user = User::factory()->create();
        $user->forceFill(['role' => User::ROLE_ADMIN])->save();

        return $user;
    }

    private function group(string $message, string $status = 'open'): ErrorGroup
    {
        return ErrorGroup::create([
            'fingerprint' => sha1($message),
            'class' => 'RuntimeException',
            'message' => $message,
            'file' => 'app/Nowhere.php',
            'line' => 1,
            'count' => 1,
            'status' => $status,
            'first_seen_at' => now()->subDay(),
            'last_seen_at' => now()->subMinutes(5),
            'resolved_at' => $status === 'resolved' ? now()->subMonth() : null,
        ]);
    }

    public function test_resolving_several_touches_exactly_the_ones_ticked(): void
    {
        $a = $this->group('the first');
        $b = $this->group('the second');
        $untouched = $this->group('the third');

        Livewire::actingAs($this->admin())
            ->test('pages::admin.errors')
            ->set('selected', [(string) $a->id, (string) $b->id])
            ->call('resolveSelected');

        $this->assertSame('resolved', $a->fresh()->status);
        $this->assertSame('resolved', $b->fresh()->status);
        $this->assertSame('open', $untouched->fresh()->status, 'A group nobody ticked was resolved anyway.');
    }

    public function test_a_group_that_is_not_on_screen_cannot_be_resolved_by_ticking_it(): void
    {
        $onScreen = $this->group('visible in the open tab');
        $offScreen = $this->group('already muted, so the open tab hides it', 'muted');

        // The default tab is Open, so the muted one is not in the list. A tick
        // carried over from another filter must not reach it.
        Livewire::actingAs($this->admin())
            ->test('pages::admin.errors')
            ->set('selected', [(string) $onScreen->id, (string) $offScreen->id])
            ->call('resolveSelected');

        $this->assertSame('resolved', $onScreen->fresh()->status);
        $this->assertSame(
            'muted',
            $offScreen->fresh()->status,
            'A row the person could not see was changed, which is the one thing a bulk action must never do.',
        );
    }

    public function test_a_group_that_was_already_resolved_keeps_the_moment_it_was_decided(): void
    {
        $old = $this->group('settled long ago', 'resolved');
        $decidedAt = $old->resolved_at;

        Livewire::actingAs($this->admin())
            ->test('pages::admin.errors')
            ->set('status', 'all')
            ->set('selected', [(string) $old->id])
            ->call('resolveSelected');

        $this->assertTrue(
            $decidedAt->equalTo($old->fresh()->resolved_at),
            'Re-resolving rewrote the timestamp, losing when somebody actually decided.',
        );
    }

    public function test_changing_the_filter_clears_the_selection(): void
    {
        $group = $this->group('ticked, then the list changed underneath');

        Livewire::actingAs($this->admin())
            ->test('pages::admin.errors')
            ->set('selected', [(string) $group->id])
            ->set('status', 'muted')
            ->assertSet('selected', []);
    }

    public function test_the_note_reports_what_happened_rather_than_claiming_success(): void
    {
        $fresh = $this->group('not yet resolved');
        $already = $this->group('resolved last month', 'resolved');

        Livewire::actingAs($this->admin())
            ->test('pages::admin.errors')
            ->set('status', 'all')
            ->set('selected', [(string) $fresh->id, (string) $already->id])
            ->call('resolveSelected')
            ->assertSet('bulkNote', '1 group resolved. 1 already were.');
    }

    /* ═══════════ The trail, so this is never a mystery again ═══════════ */

    /**
     * Written because it was not.
     *
     * On 22 December 2026 twenty groups were reopened in the same second,
     * and nothing anywhere recorded who did it or how. The only way to tell
     * it had happened at all was that resolved_at had been emptied.
     */
    public function test_reopening_leaves_a_trail(): void
    {
        $group = $this->group('closed, then reopened', 'resolved');

        $group->reopen();

        $this->assertSame(
            1,
            ActivityLog::where('action', 'error.reopened')->where('subject_id', $group->id)->count(),
        );
    }

    /**
     * A sweep is one decision, so it leaves one line.
     *
     * Fourteen hundred entries would bury the twenty a year worth reading,
     * which is the activity log's own stated way of failing.
     */
    public function test_clearing_the_whole_log_writes_one_entry_not_one_per_group(): void
    {
        $this->group('one');
        $this->group('two');
        $this->group('three');

        Livewire::actingAs($this->admin())
            ->test('pages::admin.errors')
            ->call('resolveAllOpen');

        $this->assertSame(1, ActivityLog::where('action', 'error.bulk.resolved')->count());

        $this->assertSame(
            0,
            ActivityLog::where('action', 'error.resolved')->count(),
            'The sweep wrote a line per group as well, which is how a trail stops being read.',
        );
    }
}
