<?php

namespace Tests\Feature;

use App\Models\Plan;
use App\Models\Sound;
use App\Models\SoundFile;
use App\Models\User;
use App\Services\StorageHealth;
use App\Support\Downloads;
use App\Support\ObjectStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Moving the catalogue off this machine, and the three ways that goes wrong.
 *
 * Every assertion here is about a failure that produces NO error: a master
 * deleted after a silent upload failure, a paid file sitting at a public URL,
 * a player with no source. None of them throw, none of them appear in a log,
 * and all three look perfectly healthy on the admin screen that is supposed
 * to be watching for them.
 */
class StorageMigrationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * The free plan has to exist before anybody can download anything.
     *
     * Not test scaffolding — it is the application's actual rule, and it is
     * written down in the deployment notes as the step that is easiest to
     * forget: with no plan row, currentPlan() is null, canDownload() is
     * false, and every signed-in download is refused with a redirect to the
     * limit screen. These tests were failing on exactly that and reading like
     * the storage layer was broken.
     */
    protected function setUp(): void
    {
        parent::setUp();

        Plan::create([
            'name' => 'Free',
            'slug' => 'free',
            'price_cents' => 0,
            'daily_download_limit' => 3,
            'allows_premium' => false,
            'is_active' => true,
        ]);
    }

    /**
     * A remote disk that is both faked AND configured.
     *
     * ── WHY THE CONFIGURATION IS WRITTEN OUT HERE ────────────────────────
     *
     * Storage::fake() swaps the disk INSTANCE and leaves config alone. That
     * is precisely what lets these tests exercise the remote path — the
     * driver still reads 's3', so ObjectStorage still treats it as remote —
     * but it also means the disk's credentials were whatever happened to be
     * in the developer's .env.
     *
     * On a machine that had been set up for R2 the bucket was there and the
     * tests passed. On a clean checkout it was null, ObjectStorage refused
     * to serve from a disk it could not build, and the test failed with a
     * 503 it had every right to return.
     *
     * Green on one laptop and red on the runner, for a reason that had
     * nothing to do with the code under test. A test that reads the
     * environment is a test that cannot be trusted either way.
     */
    protected function fakeRemoteDisk(string $disk): void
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

    protected function soundOnDisk(string $disk, string $purpose = 'download'): Sound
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

        Storage::disk($disk)->put($path, 'audio-bytes');

        SoundFile::create([
            'sound_id' => $sound->id,
            'purpose' => $purpose,
            'format' => 'mp3',
            'disk' => $disk,
            'path' => $path,
            'size_bytes' => 11,
        ]);

        return $sound;
    }

    /* ═════════════════ What "public" means ═════════════════ */

    /**
     * The line that would have broken the player.
     *
     * SoundFile::isPublic() read `disk === 'public'` — true by accident, not
     * by definition, because the local public disk happened to be the only
     * addressable one. On the day previews move to a bucket that test answers
     * false, url() returns null, and every player on the site renders with no
     * source. Nothing throws. Nothing is logged.
     */
    public function test_a_file_is_public_when_its_disk_has_an_address_whatever_the_disk_is_called(): void
    {
        config(['filesystems.disks.bucket_with_url' => [
            'driver' => 'local',
            'root' => storage_path('framework/testing/disks/bucket_with_url'),
            'url' => 'https://files.example.com',
            'throw' => false,
        ]]);

        config(['filesystems.disks.bucket_without_url' => [
            'driver' => 'local',
            'root' => storage_path('framework/testing/disks/bucket_without_url'),
            'throw' => false,
        ]]);

        $this->assertTrue(ObjectStorage::isPubliclyAddressable('bucket_with_url'));
        $this->assertFalse(ObjectStorage::isPubliclyAddressable('bucket_without_url'));

        $public = new SoundFile(['disk' => 'bucket_with_url', 'path' => 'a.mp3']);
        $private = new SoundFile(['disk' => 'bucket_without_url', 'path' => 'a.mp3']);

        $this->assertTrue($public->isPublic());
        $this->assertNotNull($public->url());

        $this->assertFalse($private->isPublic());
        $this->assertNull($private->url());
    }

    /**
     * The worst state this project can reach, and the only one worth a red
     * banner: the quota is still checked, the licence row is still written,
     * and both have become decoration because the file is also sitting at an
     * address that passes through neither.
     */
    public function test_the_storage_screen_shouts_when_paid_files_go_to_a_public_disk(): void
    {
        config(['dbelo.storage.download' => 'public']);

        $messages = array_column(app(StorageHealth::class)->warnings(), 'message');
        $levels = array_column(app(StorageHealth::class)->warnings(), 'level');

        $this->assertContains('danger', $levels);
        $this->assertNotEmpty(array_filter(
            $messages,
            fn (string $m) => str_contains($m, 'Downloads') && str_contains($m, 'public address'),
        ));
    }

    /** The development endpoint Cloudflare rate-limits and does not cache. */
    public function test_an_r2_dev_address_is_reported_as_development_only(): void
    {
        config(['filesystems.disks.r2_public.url' => 'https://pub-abc123.r2.dev']);

        $this->assertTrue(ObjectStorage::isDevelopmentUrl('r2_public'));

        $this->assertNotEmpty(array_filter(
            app(StorageHealth::class)->warnings(),
            fn (array $w) => str_contains($w['message'], 'r2.dev'),
        ));

        config(['filesystems.disks.r2_public.url' => 'https://files.dbelo.com']);

        $this->assertFalse(ObjectStorage::isDevelopmentUrl('r2_public'));
    }

    /* ═════════════════ Handing the file over ═════════════════ */

    /**
     * A file in a bucket leaves as a redirect, and the gate still ran.
     *
     * Both halves matter. The redirect is what stops PHP downloading the
     * object and re-sending it — the whole point of moving the audio off the
     * web server. The incremented counter is what proves the redirect is the
     * LAST thing that happens and not a way around the first ones: the
     * licence row and the download count are written before the browser is
     * ever told where the file is.
     */
    public function test_a_file_in_a_bucket_is_handed_over_as_a_redirect_after_the_gate_has_run(): void
    {
        $this->fakeRemoteDisk('r2');

        $this->assertTrue(ObjectStorage::isRemote('r2'));

        $user = User::factory()->create();
        $sound = $this->soundOnDisk('r2');

        $response = $this->actingAs($user)->get(Downloads::url($sound));
        $location = (string) $response->headers->get('Location');

        $response->assertRedirect();

        /*
         * The destination has to name the stored object.
         *
         * Asserting only "it redirected somewhere that is not the sound page"
         * is worthless, and this test proved it: a refusal redirects to the
         * LIMIT screen, which is also not the sound page, so the assertion
         * passed while the file was never served. What distinguishes delivery
         * from refusal is that the delivery points at the file.
         */
        $this->assertStringContainsString(
            $sound->files()->first()->path,
            $location,
            "The redirect went to {$location}, which does not name the file — that is a refusal, not a hand-over.",
        );

        $this->assertSame(1, $sound->fresh()->downloads_count);
        $this->assertSame(1, $user->fresh()->downloadsToday());
    }

    /** A local file is still streamed, unchanged. */
    public function test_a_local_file_is_still_streamed_in_the_response(): void
    {
        Storage::fake('sounds_private');

        $sound = $this->soundOnDisk('sounds_private');

        $this->actingAs(User::factory()->create())
            ->get(Downloads::url($sound))
            ->assertOk();
    }

    /* ═════════════════ The move itself ═════════════════ */

    public function test_a_verified_copy_repoints_the_row_and_removes_the_original(): void
    {
        Storage::fake('sounds_private');
        $this->fakeRemoteDisk('r2');

        $sound = $this->soundOnDisk('sounds_private');
        $file = $sound->files()->first();

        $exit = Artisan::call('sounds:migrate-storage', [
            'from' => 'sounds_private',
            'to' => 'r2',
        ]);

        $this->assertSame(0, $exit);
        $this->assertSame('r2', $file->fresh()->disk);

        Storage::disk('r2')->assertExists($file->path);
        Storage::disk('sounds_private')->assertMissing($file->path);
    }

    /** --keep is what makes the first run safe to get wrong. */
    public function test_keep_leaves_the_original_in_place(): void
    {
        Storage::fake('sounds_private');
        $this->fakeRemoteDisk('r2');

        $sound = $this->soundOnDisk('sounds_private');
        $file = $sound->files()->first();

        Artisan::call('sounds:migrate-storage', [
            'from' => 'sounds_private',
            'to' => 'r2',
            '--keep' => true,
        ]);

        $this->assertSame('r2', $file->fresh()->disk);
        Storage::disk('r2')->assertExists($file->path);
        Storage::disk('sounds_private')->assertExists($file->path);
    }

    /**
     * ── THE ONE THAT MATTERS ─────────────────────────────────────────────
     *
     * Every disk in this project sets throw => false, which is right for
     * normal running and means a FAILED UPLOAD IS SILENT: flysystem's
     * exception is swallowed and writeStream() returns false. The original
     * command did not look at that return value. It marked the row as moved
     * and deleted the source — so one dropped connection in the middle of a
     * catalogue destroyed masters, the only file on this site that cannot be
     * regenerated from anything else, and reported success while doing it.
     *
     * The failure is produced here with a plain file sitting where the
     * destination needs to create a directory, which makes the write fail for
     * real rather than through a mock. What is asserted is not the error
     * message — it is that the source file and its row are untouched.
     */
    public function test_a_write_that_fails_silently_does_not_delete_the_master(): void
    {
        Storage::fake('sounds_private');

        $root = storage_path('framework/testing/disks/unwritable');
        File::deleteDirectory($root);
        File::ensureDirectoryExists($root);

        // "downloads" has to be a directory for the copy to land. A regular
        // file of that name makes the write fail the way a network failure
        // would: no exception reaches the command, writeStream returns false.
        File::put($root.'/downloads', 'not a directory');

        config(['filesystems.disks.unwritable' => [
            'driver' => 'local',
            'root' => $root,
            'throw' => false,
            'report' => false,
        ]]);

        $sound = $this->soundOnDisk('sounds_private');
        $file = $sound->files()->first();

        $exit = Artisan::call('sounds:migrate-storage', [
            'from' => 'sounds_private',
            'to' => 'unwritable',
        ]);

        $this->assertSame(1, $exit, 'A failed copy must fail the command, not pass quietly.');
        $this->assertSame('sounds_private', $file->fresh()->disk);
        Storage::disk('sounds_private')->assertExists($file->path);
    }

    /* ═════════════════ When the store cannot be reached ═════════════════ */

    /**
     * A disk whose credentials went missing is not usable, and saying so is
     * the whole fix.
     *
     * The credentials can live in the settings table or in .env. When they
     * live only in the table and the database stops answering, the overlay
     * at boot leaves the disk HALF BUILT: endpoint present, bucket null.
     * Nothing about that state looks wrong until something tries to use it.
     */
    public function test_a_disk_missing_its_bucket_is_not_usable(): void
    {
        config(['filesystems.disks.half_built' => [
            'driver' => 's3',
            'key' => 'a-key',
            'secret' => 'a-secret',
            'bucket' => null,
            'endpoint' => 'https://example.r2.cloudflarestorage.com',
            'throw' => false,
        ]]);

        $this->assertFalse(ObjectStorage::isUsable('half_built'));

        config(['filesystems.disks.half_built.bucket' => 'a-bucket']);

        $this->assertTrue(ObjectStorage::isUsable('half_built'));
    }

    /**
     * ── THE REGRESSION ───────────────────────────────────────────────────
     *
     * This exact state put 357 TypeErrors into production in 21 hours and
     * answered 500 to people who were trying to download a file:
     *
     *   AwsS3V3Adapter::__construct(): Argument #2 ($bucket) must be of
     *   type string, null given
     *
     * Three things were wrong at once. The error came from inside the SDK,
     * so it named a constructor argument instead of the cause. It reached
     * the visitor as a 500. And the "fallback" ran through the SAME
     * unbuildable disk, so plan B threw the identical exception — which is
     * not a fallback, it is the same crash written twice.
     *
     * 503, because the file exists and this person may have it: we are the
     * ones who cannot reach the store.
     */
    public function test_a_download_from_an_unreachable_store_answers_503_and_not_500(): void
    {
        config(['filesystems.disks.half_built' => [
            'driver' => 's3',
            'key' => 'a-key',
            'secret' => 'a-secret',
            'bucket' => null,
            'endpoint' => 'https://example.r2.cloudflarestorage.com',
            'throw' => false,
        ]]);

        $sound = Sound::create([
            'user_id' => User::factory()->create()->id,
            'title' => 'Unreachable Sound',
            'slug' => 'unreachable-'.uniqid(),
            'status' => 'published',
            'published_at' => now(),
            'duration_ms' => 2000,
        ]);

        SoundFile::create([
            'sound_id' => $sound->id,
            'purpose' => 'download',
            'format' => 'mp3',
            'disk' => 'half_built',
            'path' => 'downloads/nowhere.mp3',
            'size_bytes' => 11,
        ]);

        $this->actingAs(User::factory()->create())
            ->get(Downloads::url($sound))
            ->assertStatus(503);
    }

    /**
     * One unplayable preview must not take the page down with it.
     *
     * url() is called once per sound on every listing page — more than
     * twenty times on /sounds alone. If a broken disk threw there, the whole
     * catalogue would 500 because one player could not find its source.
     */
    public function test_a_preview_on_an_unreachable_disk_loses_its_url_rather_than_throwing(): void
    {
        config(['filesystems.disks.half_built' => [
            'driver' => 's3',
            'key' => 'a-key',
            'secret' => 'a-secret',
            'bucket' => null,
            'endpoint' => 'https://example.r2.cloudflarestorage.com',
            'url' => 'https://files.example.com',
            'throw' => false,
        ]]);

        $file = new SoundFile(['disk' => 'half_built', 'path' => 'sounds/previews/a.mp3']);

        // Publicly addressable — it has a url — but not usable.
        $this->assertTrue($file->isPublic());
        $this->assertNull($file->url());
    }

    /** A move to the disk the files are already on is a mistake, not a no-op. */
    public function test_moving_a_disk_onto_itself_is_refused(): void
    {
        $this->assertSame(1, Artisan::call('sounds:migrate-storage', [
            'from' => 'sounds_private',
            'to' => 'sounds_private',
        ]));
    }
}
