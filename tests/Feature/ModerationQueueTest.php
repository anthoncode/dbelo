<?php

namespace Tests\Feature;

use App\Models\Sound;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Working through the queue: paging, the content filter and the search box.
 *
 * ── THE BUG THESE EXIST FOR ──────────────────────────────────────────────
 *
 * The row query ended in limit(40) and nothing paged past it. The Live tab
 * counter read 400 and the screen showed the newest 40, so 360 published
 * sounds could not be opened from this screen by any route at all. The tab
 * counter and the list disagreed, and the counter was the honest one.
 *
 * The other half is about typed text. $drafts is a public property, so an
 * edit survives a page change — but nothing said so, and paging away from a
 * textarea was indistinguishable from losing what you had written.
 */
class ModerationQueueTest extends TestCase
{
    use RefreshDatabase;

    protected function admin(): User
    {
        $user = User::factory()->create();
        $user->forceFill(['role' => User::ROLE_ADMIN])->save();

        return $user;
    }

    /** @param array<string, mixed> $attributes */
    protected function sound(string $title, array $attributes = [], int $minutesOld = 0): Sound
    {
        $sound = Sound::create(array_merge([
            'user_id' => User::factory()->create()->id,
            'title' => $title,
            'slug' => str($title)->slug()->toString(),
            'status' => 'published',
            'published_at' => now(),
            'duration_ms' => 1000,
        ], $attributes));

        /*
         * The order has to be decided, not left to chance.
         *
         * The rows come back latest('created_at'), and thirty rows written
         * in the same test all carry the same timestamp to the second — so
         * which one lands on page 2 would be up to the database. A test that
         * passes most of the time is worse than one that fails.
         *
         * created_at is not mass assignable, hence forceFill.
         */
        if ($minutesOld > 0) {
            $sound->forceFill(['created_at' => now()->subMinutes($minutesOld)])->save();
        }

        return $sound;
    }

    /** Thirty rows, oldest first, named so that no name contains another. */
    protected function aQueueOfThirty(): void
    {
        foreach (range(1, 30) as $n) {
            // Zero padded: "Item 1" is a substring of "Item 10", and
            // assertDontSee would quietly lie about it.
            $this->sound(sprintf('Queue Item %02d', $n), [], 30 - $n);
        }
    }

    public function test_the_second_page_is_reachable(): void
    {
        // One more than a page holds, which under limit(40) was the row that
        // existed and could not be opened.
        $this->aQueueOfThirty();

        Livewire::actingAs($this->admin())
            ->test('pages::moderate')
            ->set('tab', 'published')
            ->assertSee('Queue Item 30')
            ->assertDontSee('Queue Item 01')
            ->call('gotoPage', 2)
            ->assertSee('Queue Item 01');
    }

    public function test_the_no_description_filter_shows_only_those(): void
    {
        $this->sound('Written Up', ['description' => 'A real paragraph about this sound.']);
        $this->sound('Left Blank');
        $this->sound('Empty String', ['description' => '']);

        $component = Livewire::actingAs($this->admin())
            ->test('pages::moderate')
            ->set('tab', 'published')
            ->set('need', 'no-description');

        $component->assertSee('Left Blank')
            ->assertSee('Empty String')
            ->assertDontSee('Written Up');

        // An empty string and a NULL both read as "no description" to a
        // person, and writeDraft() can produce either.
        $this->assertSame(2, $component->instance()->needCounts['no-description']);
    }

    public function test_the_count_on_the_filter_matches_what_it_shows(): void
    {
        $this->sound('Has Text', ['description' => 'Something written here.']);
        $this->sound('No Text A');
        $this->sound('No Text B');

        $component = Livewire::actingAs($this->admin())
            ->test('pages::moderate')
            ->set('tab', 'published');

        $counts = $component->instance()->needCounts;

        $this->assertSame(3, $counts['all']);
        $this->assertSame(2, $counts['no-description']);
    }

    public function test_the_search_box_finds_a_sound_by_name(): void
    {
        $this->sound('Glass Shatter');
        $this->sound('Door Creak');

        Livewire::actingAs($this->admin())
            ->test('pages::moderate')
            ->set('tab', 'published')
            ->set('search', 'glass')
            ->assertSee('Glass Shatter')
            ->assertDontSee('Door Creak');
    }

    public function test_typed_text_is_not_lost_when_the_page_changes(): void
    {
        $this->aQueueOfThirty();

        $first = Sound::orderByDesc('created_at')->first();

        $component = Livewire::actingAs($this->admin())
            ->test('pages::moderate')
            ->set('tab', 'published')
            ->set("drafts.{$first->id}.description", 'Half a sentence I was still writing');

        $component->call('gotoPage', 2);

        // Off screen, still held, and said out loud.
        $this->assertSame(1, $component->instance()->dirtyCount);
        $component->assertSee('have not saved');

        $this->assertSame(
            'Half a sentence I was still writing',
            $component->instance()->drafts[$first->id]['description']
        );
    }

    public function test_saving_writes_the_rows_that_are_off_screen(): void
    {
        $this->aQueueOfThirty();

        $first = Sound::orderByDesc('created_at')->first();

        $component = Livewire::actingAs($this->admin())
            ->test('pages::moderate')
            ->set('tab', 'published')
            ->set("drafts.{$first->id}.description", 'Written from page two')
            ->call('gotoPage', 2)
            ->call('saveTouched');

        $this->assertSame('Written from page two', $first->fresh()->description);
        $this->assertSame(0, $component->instance()->dirtyCount);
    }

    public function test_nothing_is_saved_by_paging_alone(): void
    {
        $this->aQueueOfThirty();

        $first = Sound::orderByDesc('created_at')->first();

        Livewire::actingAs($this->admin())
            ->test('pages::moderate')
            ->set('tab', 'published')
            ->set("drafts.{$first->id}.description", 'Not ready to publish this')
            ->call('gotoPage', 2);

        // Paging is not consent. A screen that writes half-finished text by
        // itself is how half-finished text goes live.
        $this->assertNull($first->fresh()->description);
    }

    public function test_narrowing_the_list_clears_the_selection(): void
    {
        $a = $this->sound('Pick Me');
        $this->sound('Then Filter');

        $component = Livewire::actingAs($this->admin())
            ->test('pages::moderate')
            ->set('tab', 'published')
            ->set("selected.{$a->id}", true);

        $component->set('need', 'no-description');

        // A row ticked under one filter is invisible under the next, and a
        // batch button counting rows nobody can see is the errors screen's
        // old bug wearing a different hat.
        $this->assertSame([], $component->instance()->selected);
    }

    public function test_clearing_the_filters_restores_the_whole_tab(): void
    {
        $this->sound('Door Creak', ['description' => 'Something written here.']);

        $component = Livewire::actingAs($this->admin())
            ->test('pages::moderate')
            ->set('tab', 'published')
            ->set('search', 'nothing matches this')
            ->set('need', 'no-description');

        $component->assertDontSee('Door Creak')
            ->call('clearFilters')
            ->assertSee('Door Creak');

        $this->assertSame('', $component->instance()->search);
        $this->assertSame('all', $component->instance()->need);
    }
}
