<?php

namespace Tests\Feature;

use App\Models\Sound;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The addresses this catalogue had before.
 *
 * /items/<slug>/<id> is still in Google's index and still shown to people —
 * Search Console records impressions on those URLs — and every one of them
 * was landing on a 404. A search ranking spent on an error page is the most
 * expensive kind of broken link there is, because somebody chose to come.
 *
 * What these tests hold still is the mapping and, more importantly, the
 * difference between the two answers: a match is permanent, a guess is not.
 */
class LegacyItemUrlTest extends TestCase
{
    use RefreshDatabase;

    private function sound(string $slug): Sound
    {
        return Sound::create([
            'user_id' => User::factory()->create()->id,
            'title' => str_replace('-', ' ', $slug),
            'slug' => $slug,
            'status' => 'published',
            'published_at' => now(),
            'duration_ms' => 2000,
        ]);
    }

    public function test_an_old_address_lands_on_the_sound_it_names(): void
    {
        $sound = $this->sound('chan-chan');

        $this->get('/items/chan-chan/1043')
            ->assertRedirect(route('sounds.show', $sound->slug))
            ->assertStatus(301);
    }

    /**
     * The case that made this worth writing.
     *
     * The slugs came from stock libraries and the current ones carry the
     * library's name on the end, so the old address is a prefix of the new
     * one and nothing matches exactly.
     */
    public function test_an_old_address_finds_the_sound_that_grew_a_suffix(): void
    {
        $sound = $this->sound('build-up-sounds-sound-effects-motion-array');

        $this->get('/items/build-up-sounds-sound-effects/1043')
            ->assertRedirect(route('sounds.show', $sound->slug))
            ->assertStatus(301);
    }

    /**
     * A guess is not a move.
     *
     * Sending an unmatched URL to a search is useful to the person, but it
     * is a different page — calling that permanent would tell Google to
     * consolidate two unrelated things.
     */
    public function test_an_address_that_matches_nothing_offers_a_search_and_does_not_claim_to_be_permanent(): void
    {
        $this->get('/items/a-sound-that-never-existed-here/999')
            ->assertRedirect(route('sounds.index', ['q' => 'a sound that never existed here']))
            ->assertStatus(302);
    }

    public function test_the_id_is_ignored_because_it_belongs_to_another_system(): void
    {
        $sound = $this->sound('cricket-250777');

        // The same slug with a wildly different id must still arrive.
        $this->get('/items/cricket-250777/1')->assertRedirect(route('sounds.show', $sound->slug));
        $this->get('/items/cricket-250777')->assertRedirect(route('sounds.show', $sound->slug));
    }

    public function test_an_unpublished_sound_is_not_offered(): void
    {
        $sound = $this->sound('a-draft-sound');
        $sound->update(['status' => 'draft']);

        $this->get('/items/a-draft-sound/1043')
            ->assertRedirect(route('sounds.index', ['q' => 'a draft sound']));
    }
}
