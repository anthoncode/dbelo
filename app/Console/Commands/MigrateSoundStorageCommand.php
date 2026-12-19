<?php

namespace App\Console\Commands;

use App\Models\SoundFile;
use App\Support\ObjectStorage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Console\Helper\ProgressBar;
use Throwable;

/**
 * Moves stored audio from one disk to another and repoints the database.
 *
 *   php artisan sounds:migrate-storage sounds_private r2 --dry-run
 *   php artisan sounds:migrate-storage sounds_private r2 --keep
 *   php artisan sounds:migrate-storage public r2_public --purpose=preview
 *
 * This is what the `disk` column on sound_files was for: the move is a data
 * change, not a code change. A half-finished run is not a broken site, it is
 * a catalogue living on two disks — a state the application already handles,
 * because every file is served according to its own row.
 *
 * ── WHY EVERY COPY IS VERIFIED BEFORE THE ORIGINAL IS DELETED ─────────────
 *
 * The first version of this command trusted writeStream(). It must not, and
 * the reason is a detail of this project's own configuration: every disk in
 * config/filesystems.php sets `throw => false`, which is right for normal
 * running — a failed write during a request returns false instead of taking
 * the page down. Here it means a FAILED UPLOAD IS SILENT. Flysystem's
 * exception is swallowed, writeStream() returns false, and the old code went
 * on to mark the row as moved and delete the local file.
 *
 * A dropped connection in the middle of a catalogue would therefore have
 * destroyed masters — the one kind of file on this site that cannot be
 * regenerated from anything else — and reported success while doing it.
 *
 * So the order is: copy, confirm the write returned true, compare the size
 * at the destination against the size at the source, and only then update
 * the row and remove the original. A mismatch deletes the partial object at
 * the destination and leaves the source exactly where it was. The worst case
 * this command can now produce is a file that is still where it started.
 */
class MigrateSoundStorageCommand extends Command
{
    protected $signature = 'sounds:migrate-storage
                            {from : Disk the files are on now}
                            {to : Disk to move them to}
                            {--purpose= : Only original, preview or download}
                            {--dry-run : Report what would move, change nothing}
                            {--keep : Do not delete the source file after copying}';

    protected $description = 'Move audio files between storage disks';

    public function handle(): int
    {
        $from = $this->argument('from');
        $to = $this->argument('to');
        $dry = (bool) $this->option('dry-run');

        foreach ([$from, $to] as $disk) {
            if (! config("filesystems.disks.{$disk}")) {
                $this->error("Disk not configured: {$disk}");

                return self::FAILURE;
            }
        }

        if ($from === $to) {
            $this->error('Source and destination are the same disk.');

            return self::FAILURE;
        }

        $query = SoundFile::where('disk', $from)
            ->when($this->option('purpose'), fn ($q, $p) => $q->where('purpose', $p));

        $total = $query->count();

        if ($total === 0) {
            $this->warn("Nothing stored on disk “{$from}”.");

            return self::SUCCESS;
        }

        $this->info(($dry ? '[dry run] ' : '')."Moving {$total} file(s): {$from} → {$to}");

        if (! $dry && ! $this->option('keep')) {
            $this->warn('Source files will be DELETED after each verified copy. Use --keep for the first run.');
        }

        $bar = $this->output->createProgressBar($total);
        $moved = 0;
        $failed = 0;
        $bytes = 0;

        /*
         * chunkById and not chunk(). The loop changes the very column the
         * query filters on, so an offset-paginated chunk would skip a page
         * every time: rows leave the result set as they are updated, and
         * everything behind them shifts up. Keyed chunking is immune.
         */
        $query->chunkById(100, function ($files) use ($from, $to, $dry, $bar, &$moved, &$failed, &$bytes) {
            foreach ($files as $file) {
                try {
                    if (! Storage::disk($from)->exists($file->path)) {
                        $this->note($bar, 'warn', "Missing on source, skipped: {$file->path}");
                        $failed++;

                        continue;
                    }

                    $sourceSize = Storage::disk($from)->size($file->path);

                    if ($dry) {
                        $moved++;
                        $bytes += $sourceSize;
                        $bar->advance();

                        continue;
                    }

                    $stream = Storage::disk($from)->readStream($file->path);

                    if (! is_resource($stream)) {
                        $this->note($bar, 'error', "Could not read from source: {$file->path}");
                        $failed++;

                        continue;
                    }

                    // Streamed, not read into memory: a 200 MB master would
                    // otherwise blow the PHP memory limit.
                    $written = Storage::disk($to)->writeStream($file->path, $stream);

                    // Flysystem closes the handle on success. On the failure
                    // path it may not have, and a leaked handle per file adds
                    // up over a catalogue.
                    ObjectStorage::closeIfOpen($stream);

                    if ($written === false) {
                        // With throw => false this is the ONLY sign that the
                        // upload failed. Everything below it would have
                        // deleted a master on the strength of nothing.
                        $this->note($bar, 'error', "Write refused by “{$to}”: {$file->path}");
                        $failed++;

                        continue;
                    }

                    $targetSize = Storage::disk($to)->size($file->path);

                    if ($targetSize !== $sourceSize) {
                        /*
                         * A truncated upload. The partial object is removed
                         * so a re-run starts clean, and the row is NOT
                         * touched — which leaves the file exactly where it
                         * was and the site serving it from there.
                         */
                        Storage::disk($to)->delete($file->path);

                        $this->note($bar, 'error', sprintf(
                            'Size mismatch, copy discarded: %s (%d → %d bytes)',
                            $file->path,
                            $sourceSize,
                            $targetSize,
                        ));
                        $failed++;

                        continue;
                    }

                    /*
                     * The database only changes once a VERIFIED copy exists.
                     * Fail between here and the delete and the file is
                     * duplicated, which is recoverable and costs pennies. The
                     * other order loses it.
                     */
                    $file->update(['disk' => $to]);

                    if (! $this->option('keep')) {
                        Storage::disk($from)->delete($file->path);
                    }

                    $moved++;
                    $bytes += $sourceSize;
                } catch (Throwable $e) {
                    $this->note($bar, 'error', "Failed on {$file->path}: {$e->getMessage()}");
                    $failed++;

                    continue;
                }

                $bar->advance();
            }
        });

        $bar->finish();
        $this->newLine(2);

        $this->info(sprintf(
            'Moved: %d (%s)%s',
            $moved,
            $this->humanBytes($bytes),
            $failed > 0 ? " · Failed: {$failed}" : '',
        ));

        if ($dry) {
            $this->comment('Dry run: nothing was changed.');
        } elseif ($this->option('keep')) {
            $this->comment("Source files kept on “{$from}”. Re-run without --keep, or delete them once you have checked the site.");
        }

        if ($failed > 0) {
            $this->comment('Every failure above left its file where it was. Nothing was deleted without a verified copy.');
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * A line about one file, without breaking the progress bar.
     *
     * Each failure also advances the bar, because the bar counts rows
     * examined — a run that ends short of its total looks like a crash.
     */
    private function note(ProgressBar $bar, string $level, string $message): void
    {
        $this->newLine();

        match ($level) {
            'warn' => $this->warn($message),
            default => $this->error($message),
        };

        $bar->advance();
    }

    private function humanBytes(int $bytes): string
    {
        if ($bytes <= 0) {
            return '0 B';
        }

        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $power = min((int) floor(log($bytes, 1024)), count($units) - 1);

        return round($bytes / (1024 ** $power), $power >= 2 ? 1 : 0).' '.$units[$power];
    }
}
