<?php

namespace App\Console\Commands;

use App\Models\SoundFile;
use App\Support\ObjectStorage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Removes local copies of files that now live in a bucket.
 *
 *   php artisan sounds:prune-local                 # report only
 *   php artisan sounds:prune-local --delete        # actually reclaim
 *   php artisan sounds:prune-local --purpose=preview
 *
 * ── WHY THIS COMMAND HAD TO EXIST AT ALL ─────────────────────────────────
 *
 * sounds:migrate-storage was run with --keep, which is the right way to move
 * a catalogue: copy everything, check the site, and only then throw the
 * originals away. But once the rows point at the bucket, running the same
 * command again without --keep reports "Nothing stored on disk" — correctly,
 * because it works from the DATABASE, and the database no longer says those
 * files are local. The files are still on the machine; nothing in the
 * application knows about them any more.
 *
 * That is the whole job here: find files on disk that no row claims, and
 * take them away. On this host it matters twice over, because shared cPanel
 * accounts are capped on inodes as well as bytes — a thousand files nobody
 * reads is a thousand files you cannot create elsewhere.
 *
 * ── THE RULE THAT MAKES IT SAFE ──────────────────────────────────────────
 *
 * A local copy is deleted only when the remote copy has been CONFIRMED to
 * exist and to be the same size. Not when the row says it is remote — when
 * the bucket has been asked, in this run, and answered.
 *
 * The distinction is the whole command. A row saying 'r2' is a record of an
 * intention that was carried out at some point by some process; the only
 * thing that justifies destroying the last other copy of a master is the
 * bucket itself confirming, now, that it still holds one. Anything that
 * cannot be confirmed is left exactly where it is and reported, because a
 * file that turns out to exist ONLY locally is the most valuable file on the
 * machine and the one this command would otherwise be most likely to erase.
 *
 * So the worst case this command can produce is wasted disk space.
 *
 * ── AND WHY IT REPORTS BY DEFAULT ────────────────────────────────────────
 *
 * Deleting is opt-in via --delete. Dry runs on this project have twice shown
 * something nobody expected, and a destructive default would have spent that
 * information instead of handing it over.
 */
class PruneLocalCopiesCommand extends Command
{
    protected $signature = 'sounds:prune-local
                            {--purpose= : Only original, preview or download}
                            {--delete : Actually remove the confirmed copies}';

    protected $description = 'Delete local files whose rows now point at a bucket';

    /**
     * Reasons a file was left alone, counted.
     *
     * Keyed by the reason itself so the summary stays one line per KIND of
     * refusal rather than one per file — a thousand copies kept for the same
     * reason is one fact, and printing it a thousand times buries the one
     * that only happened twice.
     *
     * @var array<string, int>
     */
    private array $kept = [];

    public function handle(): int
    {
        $delete = (bool) $this->option('delete');
        $purpose = $this->option('purpose');

        $localDisks = $this->localDisks();

        if ($localDisks === []) {
            $this->components->error('No local disks are configured, so there is nothing to sweep.');

            return self::FAILURE;
        }

        $rows = SoundFile::query()
            ->when($purpose, fn ($q) => $q->where('purpose', $purpose))
            ->get()
            ->filter(fn (SoundFile $file) => ObjectStorage::isRemote($file->disk));

        if ($rows->isEmpty()) {
            $this->components->info('No file points at a bucket yet, so no local copy is redundant.');

            return self::SUCCESS;
        }

        $this->components->info(sprintf(
            '%d %s point at a bucket. Sweeping %s for copies left behind.',
            $rows->count(),
            $rows->count() === 1 ? 'file' : 'files',
            implode(' and ', $localDisks),
        ));

        $bar = $this->output->createProgressBar($rows->count());
        $bar->start();

        $removed = 0;
        $bytes = 0;

        foreach ($rows as $file) {
            foreach ($localDisks as $local) {
                $result = $this->sweep($file, $local, $delete);

                if ($result !== null) {
                    $removed++;
                    $bytes += $result;
                }
            }

            $bar->advance();
        }

        $bar->finish();
        $this->newLine(2);

        return $this->report($removed, $bytes, $delete);
    }

    /**
     * Returns the size reclaimed for one file on one disk, or null.
     */
    private function sweep(SoundFile $file, string $local, bool $delete): ?int
    {
        try {
            if (! Storage::disk($local)->exists($file->path)) {
                return null;   // nothing left behind here; the common case
            }

            $localSize = Storage::disk($local)->size($file->path);

            // ── the confirmation, asked of the bucket itself ──
            if (! ObjectStorage::isUsable($file->disk)) {
                return $this->keep('the bucket has no usable credentials');
            }

            if (! Storage::disk($file->disk)->exists($file->path)) {
                return $this->keep('NO COPY IN THE BUCKET — this machine holds the only one');
            }

            $remoteSize = Storage::disk($file->disk)->size($file->path);

            if ($remoteSize !== $localSize) {
                return $this->keep("sizes differ (local {$localSize}, bucket {$remoteSize})");
            }

            if (! $delete) {
                return $localSize;   // counted as reclaimable, not reclaimed
            }

            return Storage::disk($local)->delete($file->path)
                ? $localSize
                : $this->keep('the delete was refused by the disk');
        } catch (Throwable $e) {
            report($e);

            return $this->keep('an error while checking: '.$e->getMessage());
        }
    }

    private function keep(string $reason): null
    {
        $this->kept[$reason] = ($this->kept[$reason] ?? 0) + 1;

        return null;
    }

    private function report(int $count, int $bytes, bool $delete): int
    {
        $size = number_format($bytes / 1_048_576, 1).' MB';

        if ($count === 0) {
            $this->components->info('Nothing left behind. Every bucket file is gone from this machine.');
        } elseif ($delete) {
            $this->components->info("Removed {$count} local files, reclaiming {$size} and as many inodes.");
        } else {
            $this->components->warn("{$count} local files could be removed, reclaiming {$size}.");
            $this->components->warn('Nothing was deleted. Run again with --delete to reclaim it.');
        }

        foreach ($this->kept as $reason => $n) {
            $this->components->warn("Left alone: {$n} × {$reason}");
        }

        return self::SUCCESS;
    }

    /**
     * Every configured disk that stores files on this machine.
     *
     * Read from the configuration rather than hard-coded, so a disk added
     * later is swept without anybody remembering to come back here.
     *
     * @return list<string>
     */
    private function localDisks(): array
    {
        $disks = array_keys((array) config('filesystems.disks', []));

        return array_values(array_filter(
            $disks,
            fn (string $disk) => ! ObjectStorage::isRemote($disk),
        ));
    }
}
