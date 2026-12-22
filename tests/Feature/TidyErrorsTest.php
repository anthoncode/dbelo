<?php

namespace Tests\Feature;

use App\Models\ErrorGroup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * Closing the problems that stopped happening.
 *
 * The screen refuses to throw away an open group at any age, and it is
 * right to: nobody looked at it. This command does not throw anything away
 * either — it resolves, which means "tell me if this happens again", and a
 * recurrence reopens the group by itself.
 *
 * What the tests hold still is the boundary: quiet means quiet, something
 * that happened yesterday is not over, and nothing is ever deleted.
 */
class TidyErrorsTest extends TestCase
{
    use RefreshDatabase;

    private function group(string $message, ?string $lastSeen, string $status = 'open'): ErrorGroup
    {
        return ErrorGroup::create([
            'fingerprint' => sha1($message),
            'class' => 'RuntimeException',
            'message' => $message,
            'file' => 'app/Nowhere.php',
            'line' => 1,
            'count' => 3,
            'status' => $status,
            'first_seen_at' => now()->subYear(),
            'last_seen_at' => $lastSeen ? now()->sub($lastSeen) : null,
        ]);
    }

    public function test_it_closes_what_has_been_quiet_and_leaves_what_has_not(): void
    {
        $over = $this->group('stopped in the spring', '60 days');
        $current = $this->group('happened yesterday', '1 day');

        Artisan::call('errors:tidy', ['--resolve' => true]);

        $this->assertSame('resolved', $over->fresh()->status);
        $this->assertSame('open', $current->fresh()->status, 'A problem from yesterday is not over.');
    }

    public function test_it_changes_nothing_without_the_resolve_flag(): void
    {
        $over = $this->group('stopped in the spring', '60 days');

        Artisan::call('errors:tidy');

        $this->assertSame('open', $over->fresh()->status);
        $this->assertStringContainsString('Nothing was closed', Artisan::output());
    }

    /**
     * A row older than the column that records when it was last seen.
     *
     * Treating null as "recent" would pin exactly the oldest rows open for
     * ever, which is the opposite of the point.
     */
    public function test_a_group_with_no_last_seen_date_counts_as_over(): void
    {
        $ancient = $this->group('from before the column existed', null);

        Artisan::call('errors:tidy', ['--resolve' => true]);

        $this->assertSame('resolved', $ancient->fresh()->status);
    }

    public function test_it_never_deletes_anything(): void
    {
        $this->group('stopped in the spring', '60 days');
        $this->group('happened yesterday', '1 day');

        Artisan::call('errors:tidy', ['--resolve' => true]);

        $this->assertSame(2, ErrorGroup::count(), 'Tidying is resolving, never deleting.');
    }

    public function test_it_leaves_muted_groups_alone(): void
    {
        $muted = $this->group('silenced on purpose', '60 days', 'muted');

        Artisan::call('errors:tidy', ['--resolve' => true]);

        $this->assertSame(
            'muted',
            $muted->fresh()->status,
            'Muting is a decision somebody already made; tidying must not quietly overwrite it.',
        );
    }
}
