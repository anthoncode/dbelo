<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\Sound;
use App\Models\SoundFile;
use App\Models\User;
use App\Services\AI\SoundSuggester;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Letting the model hear the sound it is describing.
 *
 * ── WHY THIS IS TESTED THROUGH THE HTTP PAYLOAD ──────────────────────────
 *
 * The thing that matters is not that a method returned something. It is
 * that the recording and the prompt agree: a model told "listen to the
 * recording first" must actually have been sent a recording, and a model
 * sent nothing must be told it has heard nothing.
 *
 * Those two facts meet in exactly one place — the request body — so that is
 * where they are checked. Asserting them anywhere earlier would pass on the
 * day they stop agreeing.
 */
class SoundSuggesterAudioTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();

        Setting::put('ai.provider', 'gemini', 'ai');
        Setting::put('ai.gemini.key', 'a-test-key', 'ai', true);

        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'candidates' => [[
                'content' => ['parts' => [[
                    'text' => json_encode([
                        'tags' => ['door', 'close', 'wood', 'interior'],
                        'search_terms_es' => ['puerta', 'cerrar'],
                        'category' => '',
                        'meta_description' => str_repeat('Wood meets frame in one dull knock. ', 20),
                    ]),
                ]]],
            ]],
        ])]);
    }

    private function sound(bool $withPreview = true): Sound
    {
        $sound = Sound::create([
            'user_id' => User::factory()->create()->id,
            'title' => 'Wooden Door Close',
            'slug' => 'wooden-door-close',
            'status' => 'published',
            'published_at' => now(),
            'duration_ms' => 2000,
        ]);

        if ($withPreview) {
            Storage::fake('public');
            Storage::disk('public')->put('previews/door.mp3', 'ID3-pretend-mp3-bytes');

            SoundFile::create([
                'sound_id' => $sound->id,
                'purpose' => 'preview',
                'disk' => 'public',
                'path' => 'previews/door.mp3',
                'size_bytes' => 21,
                'format' => 'mp3',
            ]);
        }

        return $sound->fresh(['files']);
    }

    /** @return array<string, mixed> */
    private function sentBody(): array
    {
        $body = [];

        Http::assertSent(function (Request $request) use (&$body) {
            $body = $request->data();

            return true;
        });

        return $body;
    }

    public function test_the_recording_is_sent_and_the_prompt_says_to_listen(): void
    {
        app(SoundSuggester::class)->for($this->sound());

        $body = $this->sentBody();

        $parts = $body['contents'][0]['parts'];

        // The audio comes first: text first and the model has already decided
        // what the file is from its name before it reaches the sound.
        $this->assertArrayHasKey('inline_data', $parts[0]);
        $this->assertSame('audio/mpeg', $parts[0]['inline_data']['mime_type']);
        $this->assertSame(
            base64_encode('ID3-pretend-mp3-bytes'),
            $parts[0]['inline_data']['data']
        );

        $system = $body['systemInstruction']['parts'][0]['text'];

        /*
         * Not 'LISTEN TO THE RECORDING FIRST'.
         *
         * The prompt says exactly that, and the assertion still failed: the
         * heredoc wraps the phrase, so what the model receives is "LISTEN TO
         * THE\n RECORDING FIRST" and the words are never adjacent. Assert on
         * a phrase the formatting cannot split.
         */
        $this->assertStringContainsString('WHERE THE FILENAME AND THE AUDIO DISAGREE', $system);
        $this->assertStringNotContainsString('You have not heard', $system);
    }

    public function test_without_a_recording_the_prompt_says_it_has_not_heard_one(): void
    {
        app(SoundSuggester::class)->for($this->sound(withPreview: false));

        $body = $this->sentBody();

        $parts = $body['contents'][0]['parts'];

        // One part, and it is the text. Nothing pretends to be audio.
        $this->assertCount(1, $parts);
        $this->assertArrayHasKey('text', $parts[0]);

        $system = $body['systemInstruction']['parts'][0]['text'];

        /*
         * The pairing that must never come apart. A model asked to describe
         * what it heard, having heard nothing, does not refuse — it invents,
         * fluently, and the invention is stored as a description.
         */
        $this->assertStringContainsString('You have not heard', $system);
        $this->assertStringNotContainsString('WHERE THE FILENAME AND THE AUDIO DISAGREE', $system);
        $this->assertStringContainsString('EXACTLY THREE SENTENCES', $system);
    }

    public function test_a_missing_preview_file_falls_back_rather_than_failing(): void
    {
        $sound = $this->sound();

        // The row says there is a preview; the disk disagrees. That is a
        // broken player, not a reason to refuse to label the sound.
        Storage::disk('public')->delete('previews/door.mp3');

        $answer = app(SoundSuggester::class)->for($sound);

        $this->assertNotEmpty($answer['tags']);

        $system = $this->sentBody()['systemInstruction']['parts'][0]['text'];

        $this->assertStringContainsString('You have not heard', $system);
    }

    public function test_hearing_it_asks_for_a_longer_paragraph(): void
    {
        app(SoundSuggester::class)->for($this->sound());

        $heard = $this->sentBody()['systemInstruction']['parts'][0]['text'];

        $this->assertStringContainsString('FOUR OR FIVE SENTENCES', $heard);

        // The numbers in the prompt are the ones the answer is later measured
        // against, so they are named here rather than left to drift.
        $this->assertStringContainsString('420', $heard);
        $this->assertStringContainsString('700', $heard);
    }
}
