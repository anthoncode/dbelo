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

    /* ════════ Coming back, which is what makes filing safe ════════ */

    /**
     * The test this feature could not ship without.
     *
     * Filing used to be permanent: status was absent from the upsert in
     * bump(), so an ignored URL stayed ignored however many requests
     * arrived afterwards. One row at a time, with somebody reading it
     * first, that was survivable. With a button that files fourteen
     * hundred at once it is not — the one real broken link among them
     * would be hidden silently and for ever.
     */
    public function test_a_filed_url_comes_back_as_soon_as_something_links_to_it(): void
    {
        $miss = $this->miss('a-page-that-moved', 'ignored');

        NotFound::bump('a-page-that-moved', 'https://somewhere.example/post', 'Mozilla/5.0');

        $back = $miss->fresh();

        $this->assertSame('open', $back->status, 'Something links to it, so it is a broken link again.');
        $this->assertSame(4, $back->hits, 'And the hit was counted.');
    }

    public function test_a_filed_url_nothing_links_to_stays_filed_however_often_it_is_asked_for(): void
    {
        $miss = $this->miss('items/guessed/1016', 'ignored');

        for ($i = 0; $i < 5; $i++) {
            NotFound::bump('items/guessed/1016', null, 'Mozilla/5.0');
        }

        $after = $miss->fresh();

        $this->assertSame(
            'ignored',
            $after->status,
            'Volume alone is a machine asking repeatedly, which is the case filing is for.',
        );
        $this->assertSame(8, $after->hits, 'The requests are still counted, they just do not reopen it.');
    }

    public function test_a_scanner_probe_stays_filed_even_with_a_referrer(): void
    {
        $probe = $this->miss('wp-login.php', 'noise');

        NotFound::bump('wp-login.php', 'https://somewhere.example/post', 'Mozilla/5.0');

        $this->assertSame(
            'noise',
            $probe->fresh()->status,
            'A scanner probe with a referrer is a scanner probe with a spoofed referrer.',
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
