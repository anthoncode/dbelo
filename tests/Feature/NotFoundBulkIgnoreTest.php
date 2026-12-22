<?php

namespace Tests\Feature;

use App\Models\NotFound;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Clearing a thousand broken URLs that were never broken links.
 *
 * The screen keeps an open 404 for ever on purpose — open means nobody
 * decided, and deleting an undecided one decides on the operator's behalf.
 * The rule is right for a real dead link and useless against a swarm of
 * bots asking for another site's URLs, which is what the list actually
 * fills with. Doing it one row at a time is not a workflow, it is a reason
 * nobody ever does it.
 *
 * Two properties make the bulk version safe, and both are held here
 * because both are easy to lose later: it only touches rows that are on
 * screen, and it never deletes.
 */
class NotFoundBulkIgnoreTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $user = User::factory()->create();
        $user->forceFill(['role' => User::ROLE_ADMIN])->save();

        return $user;
    }

    private function miss(string $path, string $status = 'open', int $hits = 3): NotFound
    {
        return NotFound::create([
            'path' => $path,
            'hits' => $hits,
            'status' => $status,
            'first_seen_at' => now()->subDay(),
            'last_seen_at' => now()->subHour(),
        ]);
    }

    public function test_ignoring_several_touches_exactly_the_ones_ticked(): void
    {
        $a = $this->miss('items/something/1016');
        $b = $this->miss('items/other/1019');
        $untouched = $this->miss('a-real-page-that-moved');

        Livewire::actingAs($this->admin())
            ->test('pages::admin.redirects')
            ->set('tab', 'not-found')
            ->set('selectedMisses', [(string) $a->id, (string) $b->id])
            ->call('ignoreSelected');

        $this->assertSame('ignored', $a->fresh()->status);
        $this->assertSame('ignored', $b->fresh()->status);
        $this->assertSame('open', $untouched->fresh()->status, 'A row nobody ticked was changed anyway.');
    }

    public function test_nothing_is_deleted(): void
    {
        $miss = $this->miss('items/something/1016');

        Livewire::actingAs($this->admin())
            ->test('pages::admin.redirects')
            ->set('tab', 'not-found')
            ->set('selectedMisses', [(string) $miss->id])
            ->call('ignoreSelected');

        $this->assertSame(1, NotFound::count(), 'Ignoring is a status, not a delete.');
    }

    /**
     * The guard that matters.
     *
     * The list shows open rows only, so a tick carried over from the
     * scanner-probe view must not reach a row the person cannot see.
     */
    public function test_a_row_that_is_not_on_screen_cannot_be_ignored_by_ticking_it(): void
    {
        $onScreen = $this->miss('items/something/1016');
        $offScreen = $this->miss('wp-login.php', 'noise');

        Livewire::actingAs($this->admin())
            ->test('pages::admin.redirects')
            ->set('tab', 'not-found')
            ->set('selectedMisses', [(string) $onScreen->id, (string) $offScreen->id])
            ->call('ignoreSelected');

        $this->assertSame('ignored', $onScreen->fresh()->status);
        $this->assertSame(
            'noise',
            $offScreen->fresh()->status,
            'A row the person could not see was changed, which is the one thing a bulk action must never do.',
        );
    }

    public function test_changing_the_filter_clears_the_selection(): void
    {
        $miss = $this->miss('items/something/1016');

        Livewire::actingAs($this->admin())
            ->test('pages::admin.redirects')
            ->set('tab', 'not-found')
            ->set('selectedMisses', [(string) $miss->id])
            ->set('showNoise', true)
            ->assertSet('selectedMisses', []);
    }

    public function test_ignore_all_files_every_open_url_and_leaves_the_rest(): void
    {
        $a = $this->miss('items/something/1016');
        $b = $this->miss('items/other/1019');
        $probe = $this->miss('wp-login.php', 'noise');

        Livewire::actingAs($this->admin())
            ->test('pages::admin.redirects')
            ->set('tab', 'not-found')
            ->call('ignoreAllOpen');

        $this->assertSame('ignored', $a->fresh()->status);
        $this->assertSame('ignored', $b->fresh()->status);
        $this->assertSame('noise', $probe->fresh()->status, 'Scanner probes are filed separately and stay that way.');
        $this->assertSame(3, NotFound::count(), 'Filing is a status, not a delete.');
    }

    public function test_the_note_says_how_many_were_actually_ignored(): void
    {
        $open = $this->miss('items/something/1016');
        $already = $this->miss('items/other/1019', 'ignored');

        Livewire::actingAs($this->admin())
            ->test('pages::admin.redirects')
            ->set('tab', 'not-found')
            ->set('selectedMisses', [(string) $open->id, (string) $already->id])
            ->call('ignoreSelected')
            ->assertSet('missNote', '1 broken URL ignored.');
    }
}
