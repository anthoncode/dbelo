<?php

namespace Tests\Feature;

use App\Models\Sound;
use App\Models\SoundFile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Reclaiming the copies the migration deliberately left behind.
 *
 * sounds:migrate-storage was run with --keep, so every file exists twice:
 * once in the bucket, which the database points at, and once on this machine,
 * which nothing points at any more. This command removes the second.
 *
 * It is the only command in the project that deletes a file the application
 * cannot rebuild, so the tests here are not about whether it reclaims space
 * — they are about the four situations in which it must refuse to. Three of
 * them end with a master existing nowhere, and none of them would throw.
 */
class PruneLocalCopiesTest extends TestCase
{
    use RefreshDatabase;

    /** A remote disk that is faked AND configured — see StorageMigrationTest. */
    private function fakeRemoteDisk(string $disk): void
    {
        config(["filesystems.disks.{$disk}" => [
            'driver' => 's3',
            'key' => 'test-key',
            'secret' => 'test-secret',
            'bucket' => 'test-bucket',
            'endpoint' => 'https://example.r2.cloudflarestorage.com',
            'use_path_style_endpoint' => true,
            'throw' => false,
        ]]);

        Storage::fake($disk);
    }

    /**
     * A row pointing at $rowDisk, with bytes written to whichever disks are
     * named — which is how a half-migrated catalogue actually looks.
     */
    private function file(string $rowDisk, array $writeTo): SoundFile
    {
        $sound = Sound::create([
            'user_id' => User::factory()->create()->id,
            'title' => 'Test Sound',
            'slug' => 'test-sound-'.uniqid(),
            'status' => 'published',
            'published_at' => now(),
            'duration_ms' => 2000,
        ]);

        $path = "downloads/{$sound->uuid}.mp3";

        foreach ($writeTo as $disk => $content) {
            Storage::disk($disk)->put($path, $content);
        }

        return SoundFile::create([
            'sound_id' => $sound->id,
            'purpose' => 'download',
            'format' => 'mp3',
            'disk' => $rowDisk,
            'path' => $path,
            'size_bytes' => strlen((string) reset($writeTo)),
        ]);
    }

    public function test_a_local_copy_is_removed_once_the_bucket_is_confirmed_to_hold_it(): void
    {
        $this->fakeRemoteDisk('r2');
        Storage::fake('sounds_private');

        $file = $this->file('r2', ['r2' => 'audio-bytes', 'sounds_private' => 'audio-bytes']);

        Artisan::call('sounds:prune-local', ['--delete' => true]);

        Storage::disk('sounds_private')->assertMissing($file->path);
        Storage::disk('r2')->assertExists($file->path);
    }

    /**
     * The one that matters most.
     *
     * The row says the file is in the bucket. The bucket does not have it.
     * Believing the row here deletes the last copy of a master, reports
     * success, and nobody finds out until somebody tries to download it.
     */
    public function test_a_local_copy_is_kept_when_the_bucket_does_not_actually_have_it(): void
    {
        $this->fakeRemoteDisk('r2');
        Storage::fake('sounds_private');

        // Row says r2; only the local disk was ever written.
        $file = $this->file('r2', ['sounds_private' => 'audio-bytes']);

        Artisan::call('sounds:prune-local', ['--delete' => true]);

        Storage::disk('sounds_private')->assertExists($file->path);
    }

    public function test_a_local_copy_is_kept_when_the_two_sizes_disagree(): void
    {
        $this->fakeRemoteDisk('r2');
        Storage::fake('sounds_private');

        // A truncated upload: present in the bucket, but not all of it.
        $file = $this->file('r2', ['r2' => 'half', 'sounds_private' => 'audio-bytes']);

        Artisan::call('sounds:prune-local', ['--delete' => true]);

        Storage::disk('sounds_private')->assertExists($file->path);
        $this->assertSame('half', Storage::disk('r2')->get($file->path));
    }

    public function test_a_file_whose_row_still_points_at_this_machine_is_never_touched(): void
    {
        $this->fakeRemoteDisk('r2');
        Storage::fake('sounds_private');

        // Not migrated at all: the local copy IS the live one.
        $file = $this->file('sounds_private', ['sounds_private' => 'audio-bytes']);

        Artisan::call('sounds:prune-local', ['--delete' => true]);

        Storage::disk('sounds_private')->assertExists($file->path);
    }

    public function test_without_the_delete_flag_it_only_reports(): void
    {
        $this->fakeRemoteDisk('r2');
        Storage::fake('sounds_private');

        $file = $this->file('r2', ['r2' => 'audio-bytes', 'sounds_private' => 'audio-bytes']);

        Artisan::call('sounds:prune-local');

        Storage::disk('sounds_private')->assertExists($file->path);
        $this->assertStringContainsString('Nothing was deleted', Artisan::output());
    }
}
