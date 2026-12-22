<?php

namespace Tests\Feature;

use App\Models\NotFound;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * Clearing a list that was never going to clear itself.
 *
 * The screen keeps an open 404 for ever, which is right for a dead link
 * and useless against bots asking this site for another site's URLs — and
 * that is what 1,400 of the 1,407 rows turned out to be.
 *
 * Two conditions have to hold together before anything is filed, and these
 * tests exist because each one alone would eventually eat a real link:
 * nothing points at it, AND hardly anybody asked. The third test is the
 * one that matters most — a path a lot of people hit is the single most
 * valuable row on the screen, and a tidy-up that swept it away would be
 * destroying the only thing the screen is for.
 */
class TidyNotFoundsTest extends TestCase
{
    use RefreshDatabase;

    private function miss(string $path, int $hits = 3, ?string $referrer = null, string $status = 'open'): NotFound
    {
        return NotFound::create([
            'path' => $path,
            'hits' => $hits,
            'referrer' => $referrer,
            'status' => $status,
            'first_seen_at' => now()->subDays(2),
            'last_seen_at' => now()->subHour(),
        ]);
    }

    public function test_it_files_what_nothing_links_to_and_nobody_asks_for(): void
    {
        $guessed = $this->miss('items/something/1016', 4);

        Artisan::call('redirects:tidy', ['--ignore' => true]);

        $this->assertSame('ignored', $guessed->fresh()->status);
    }

    public function test_it_keeps_anything_something_still_links_to(): void
    {
        $linked = $this->miss('a-page-that-moved', 4, 'https://somewhere.example/post');

        Artisan::call('redirects:tidy', ['--ignore' => true]);

        $this->assertSame(
            'open',
            $linked->fresh()->status,
            'A referrer means a link, and a link keeps sending people until somebody fixes it.',
        );
    }

    public function test_it_keeps_what_a_lot_of_people_ask_for(): void
    {
        $popular = $this->miss('a-page-everybody-wants', 5_000);

        Artisan::call('redirects:tidy', ['--ignore' => true]);

        $this->assertSame(
            'open',
            $popular->fresh()->status,
            'The busiest dead URL is the one most worth a redirect, whatever links to it.',
        );
    }

    public function test_it_changes_nothing_without_the_flag(): void
    {
        $guessed = $this->miss('items/something/1016', 4);

        Artisan::call('redirects:tidy');

        $this->assertSame('open', $guessed->fresh()->status);
        $this->assertStringContainsString('Nothing was filed', Artisan::output());
    }

    public function test_it_never_deletes(): void
    {
        $this->miss('items/something/1016', 4);
        $this->miss('items/other/1019', 4);

        Artisan::call('redirects:tidy', ['--ignore' => true]);

        $this->assertSame(2, NotFound::count(), 'Filing is a status, not a delete.');
    }

    /* ════════════ Ageing out, so it never refills ════════════ */

    /**
     * The change to the model's own rule, which said an open 404 is never
     * pruned at any age. It still is not — unless nothing points at it and
     * nobody has asked in three months, which is the state that made the
     * list grow for ever.
     */
    public function test_an_unlinked_url_nobody_has_asked_for_in_months_ages_out(): void
    {
        $stale = $this->miss('items/forgotten/1031', 2);
        $stale->update(['last_seen_at' => now()->subDays(100)]);

        $this->assertTrue(
            NotFound::whereKey($stale->id)->whereIn('id', (new NotFound)->prunable()->select('id'))->exists(),
        );
    }

    public function test_a_url_something_links_to_never_ages_out_however_old(): void
    {
        $linked = $this->miss('an-old-link', 2, 'https://somewhere.example/post');
        $linked->update(['last_seen_at' => now()->subYears(3)]);

        $this->assertFalse(
            NotFound::whereKey($linked->id)->whereIn('id', (new NotFound)->prunable()->select('id'))->exists(),
            'Something still points at it, so it is still a broken link.',
        );
    }

    public function test_a_url_asked_for_recently_never_ages_out(): void
    {
        $recent = $this->miss('asked-for-yesterday', 2);

        $this->assertFalse(
            NotFound::whereKey($recent->id)->whereIn('id', (new NotFound)->prunable()->select('id'))->exists(),
        );
    }
}
