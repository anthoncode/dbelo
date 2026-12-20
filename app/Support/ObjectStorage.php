<?php

namespace App\Support;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * How a stored file reaches the person who asked for it.
 *
 * The application deliberately knows nothing about providers: every file
 * remembers its own `disk`, and config/filesystems.php maps that name onto a
 * driver. This class is the one place that cares about the difference, and it
 * exists because moving audio to object storage breaks three assumptions that
 * were invisible while everything was on the same machine.
 *
 * ── 1. SERVING. ───────────────────────────────────────────────────────────
 *
 * Storage::disk($disk)->download() is correct on a local disk and quietly
 * terrible on a remote one: PHP fetches the whole object from the bucket and
 * re-sends it to the browser. The file crosses the network twice, a PHP
 * worker is held for the whole download, and on shared hosting that is the
 * scarcest resource there is. Moving the audio off the web server to save
 * bandwidth and then paying the bandwidth anyway is the one outcome worth
 * designing against.
 *
 * So a remote file is handed over as a REDIRECT to a link the bucket itself
 * signs, valid for minutes. Nothing about who may download changes: every
 * check — the signature, the claim, the plan, the quota, the licence row —
 * already ran in the controller before this is called. The redirect is the
 * last line, not a shortcut past the first ones.
 *
 * What that costs, stated plainly: for the few minutes it lives, that link
 * works for anybody holding it. It is the same trade the site already makes
 * with Downloads::url(), which is good for twelve hours — this one is 144
 * times shorter and points at one object instead of a route.
 *
 * ── 2. ADDRESSING. ────────────────────────────────────────────────────────
 *
 * "Is this file public?" used to be answerable as `disk === 'public'`. That
 * was true by accident, not by definition, and it is the line that silently
 * breaks the player the day previews move: the real question is whether the
 * disk has a URL at all.
 *
 * ── 3. ffmpeg. ────────────────────────────────────────────────────────────
 *
 * ffmpeg and ffprobe take a path on a filesystem, not a stream. Storage's
 * ->path() only exists on the local driver and throws on S3 — so the moment a
 * master lives in a bucket, re-processing a sound stops working. localCopy()
 * is the bridge: already-local files are used in place, remote ones are
 * fetched to a scratch file that the caller releases afterwards.
 */
final class ObjectStorage
{
    /**
     * How long a bucket-signed download link lives.
     *
     * Five minutes. Short enough that a harvested link is worth almost
     * nothing, long enough that a slow connection or a browser that takes a
     * moment to start the transfer still gets the file — and a transfer that
     * has already begun is not cut off when the link expires, because the
     * signature is checked when the request is made, not while it runs.
     *
     * One minute was considered and rejected: the failure it produces is a
     * dead link at the single highest-intent moment on the site, which is
     * exactly the mistake abort(429) and the 403 signature wall each made
     * before being replaced.
     */
    public const SIGNED_URL_MINUTES = 5;

    /**
     * Scratch files this class created, so releaseLocalCopy() can tell them
     * apart from a real file on a local disk. Deleting by path alone would
     * eventually delete a master.
     *
     * @var array<string, true>
     */
    private static array $scratch = [];

    /* ═══════════════════════════ What a disk is ═══════════════════════════ */

    /**
     * Does this disk live somewhere other than this machine?
     *
     * Defined as "not the local driver" rather than "is the s3 driver",
     * because the thing every caller actually needs to know is whether a path
     * on this filesystem exists — Storage's ->path() is a local-only method
     * and throws everywhere else. Answering that question by listing the
     * drivers that are remote means the list has to be maintained, and the
     * day it is not, the failure is a fatal error in a queue worker.
     */
    public static function isRemote(string $disk): bool
    {
        return config("filesystems.disks.{$disk}.driver") !== 'local';
    }

    /**
     * Can this disk actually be built and talked to?
     *
     * ── WHY THIS EXISTS, WHICH IS AN OUTAGE I CAUSED ─────────────────────
     *
     * The credentials for R2 can live in two places: the settings table,
     * edited from the panel, and the .env. Buckets::apply() lays the first
     * over the second at boot, and it swallows its own failures on purpose —
     * a settings table that cannot be read must not take every page down.
     *
     * What that missed: when the credentials live ONLY in the table, a
     * database that will not answer leaves the disk HALF BUILT — endpoint
     * set, bucket null. And a half-built disk does not fail politely. The
     * AWS adapter throws
     *
     *   AwsS3V3Adapter::__construct(): Argument #2 ($bucket) must be of
     *   type string, null given
     *
     * from inside the SDK, which reaches the visitor as a 500 and reaches
     * the log as a TypeError that names a constructor argument instead of
     * naming the cause. It did that 357 times in 21 hours, and alongside it
     * the SDK spent a second per request asking an EC2 metadata service that
     * does not exist for credentials it was never going to find.
     *
     * So: ask before building. One check, one honest answer, no storm.
     */
    public static function isUsable(string $disk): bool
    {
        $config = config("filesystems.disks.{$disk}");

        if (! is_array($config)) {
            return false;
        }

        if (($config['driver'] ?? null) !== 's3') {
            return true;
        }

        foreach (['key', 'secret', 'bucket', 'endpoint'] as $required) {
            if (blank($config[$required] ?? null)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Can a browser fetch a file on this disk directly, by URL?
     *
     * The presence of a configured `url` IS the definition — a disk without
     * one cannot produce an address, whatever its driver. This is what makes
     * previews movable: a public R2 bucket behind a custom domain answers
     * true for the same reason storage/app/public does, and nothing that
     * renders a player has to know which of the two it got.
     */
    public static function isPubliclyAddressable(string $disk): bool
    {
        return filled(config("filesystems.disks.{$disk}.url"));
    }

    /**
     * A public bucket address that will not survive contact with real
     * traffic.
     *
     * Cloudflare's own documentation says the pub-*.r2.dev endpoint "is
     * rate-limited and should only be used for development purposes": it is
     * not cached by the CDN and it is throttled. A library of sound effects
     * whose previews are served from it works perfectly on the day it is
     * configured and fails on the day it is needed, which is the worst
     * possible shape for a fault. The screen says so rather than discovering
     * it in production.
     */
    public static function isDevelopmentUrl(string $disk): bool
    {
        $url = (string) config("filesystems.disks.{$disk}.url");

        return $url !== '' && str_contains($url, '.r2.dev');
    }

    /* ═══════════════════════════ Handing it over ═══════════════════════════ */

    /**
     * The response that gives somebody this file.
     *
     * Callers do no branching: a local disk streams, a bucket redirects, and
     * both answer with something a controller can return. The entitlement
     * checks are the caller's job and have already happened.
     */
    public static function download(
        string $disk,
        string $path,
        string $filename,
        ?string $contentType = null,
    ): Response {
        /*
         * ── REFUSE BEFORE TRYING, AND SAY WHY ────────────────────────────
         *
         * Without this the next two lines each throw from inside the AWS
         * SDK, and the one after them throws the SAME exception again —
         * because the fallback goes through the same unbuildable disk. A
         * plan B that shares plan A's failure is not a fallback; it is the
         * same crash written twice.
         *
         * 503 and not 500: the file exists and the person may have it, we
         * are the ones who cannot reach the store. And it is deliberate, so
         * the log gets one sentence naming the cause instead of a storm of
         * TypeErrors about a constructor argument.
         */
        if (! self::isUsable($disk)) {
            report(new RuntimeException(
                "Storage disk “{$disk}” has no usable credentials, so {$path} cannot be served. ".
                'Check Admin → Settings → Storage, and the R2_* lines in .env.'
            ));

            abort(503, 'The file store cannot be reached right now. Please try again in a minute.');
        }

        if (self::isRemote($disk)) {
            $url = self::signedUrl($disk, $path, $filename, $contentType);

            if ($url !== null) {
                return redirect()->away($url);
            }

            /*
             * Falling through on purpose.
             *
             * If the bucket cannot sign a link — a clock skew, an endpoint
             * change, a driver that does not implement it — streaming the
             * object through PHP is slow and expensive and WORKS. Degrading
             * to the expensive path beats answering 500 to somebody who was
             * about to get a file; the exception is reported, so the cost
             * shows up where costs belong instead of as a dead download.
             */
        }

        return Storage::disk($disk)->download($path, $filename);
    }

    /**
     * A link the bucket signs itself, or null if it cannot.
     *
     * The filename and content type are carried as response overrides on the
     * presigned request rather than being properties of the object: the same
     * stored file is served under a human filename built from the sound's
     * title, and that title can change without re-uploading anything.
     */
    public static function signedUrl(
        string $disk,
        string $path,
        ?string $filename = null,
        ?string $contentType = null,
    ): ?string {
        try {
            $options = [];

            if ($filename !== null) {
                // Downloads::filename() slugs both halves, so there is
                // nothing here that needs escaping inside the quotes. Said
                // out loud because the day that changes, this is the line
                // that becomes a header-injection question.
                $options['ResponseContentDisposition'] = 'attachment; filename="'.$filename.'"';
            }

            if ($contentType !== null) {
                $options['ResponseContentType'] = $contentType;
            }

            return Storage::disk($disk)->temporaryUrl(
                $path,
                now()->addMinutes(self::SIGNED_URL_MINUTES),
                $options,
            );
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /* ═══════════════════════════ For ffmpeg ═══════════════════════════ */

    /**
     * An absolute path on this machine for a file that may be in a bucket.
     *
     * Remote files are streamed to a scratch file rather than read into a
     * variable: a WAV master is measured in hundreds of megabytes and
     * file_get_contents() on one is a fatal memory error, not a slow one.
     *
     * The extension is preserved because ffprobe uses it as a hint when a
     * container is ambiguous, and a nameless temp file is the kind of thing
     * that works on every test fixture and fails on somebody's real upload.
     */
    public static function localCopy(string $disk, string $path): string
    {
        if (! self::isRemote($disk)) {
            return Storage::disk($disk)->path($path);
        }

        // Same reason as in download(): a half-built disk fails from inside
        // the SDK with a message about a constructor argument. A conversion
        // that cannot reach the master should say exactly that, because the
        // sentence ends up in processing_error, under the uploader's eyes.
        if (! self::isUsable($disk)) {
            throw new RuntimeException(
                "Storage disk “{$disk}” has no usable credentials, so the master {$path} cannot be read."
            );
        }

        $extension = pathinfo($path, PATHINFO_EXTENSION);
        $scratch = rtrim(sys_get_temp_dir(), '/')
            .'/dbelo-'.Str::random(20)
            .($extension !== '' ? '.'.$extension : '');

        $source = Storage::disk($disk)->readStream($path);

        if (! is_resource($source)) {
            throw new RuntimeException("Could not read {$path} from disk “{$disk}”.");
        }

        $target = fopen($scratch, 'wb');

        if ($target === false) {
            fclose($source);

            throw new RuntimeException("Could not open a scratch file at {$scratch}.");
        }

        try {
            stream_copy_to_stream($source, $target);
        } finally {
            self::closeIfOpen($target);
            self::closeIfOpen($source);
        }

        self::$scratch[$scratch] = true;

        return $scratch;
    }

    /**
     * Throw away a scratch file, and only a scratch file.
     *
     * Checked against the register rather than against the path, so calling
     * this with the absolute path of a master on the local disk — which is
     * exactly what localCopy() returns in that case — deletes nothing.
     */
    public static function releaseLocalCopy(string $absolutePath): void
    {
        if (! isset(self::$scratch[$absolutePath])) {
            return;
        }

        unset(self::$scratch[$absolutePath]);

        if (is_file($absolutePath)) {
            @unlink($absolutePath);
        }
    }

    /**
     * Copy a local scratch file onto a disk without loading it into memory.
     *
     * The counterpart of localCopy(), for the transcoded files ffmpeg writes.
     */
    public static function putFile(string $disk, string $path, string $absolutePath): bool
    {
        $handle = fopen($absolutePath, 'rb');

        if ($handle === false) {
            return false;
        }

        try {
            return Storage::disk($disk)->writeStream($path, $handle);
        } finally {
            self::closeIfOpen($handle);
        }
    }

    /**
     * Close a stream handle, if it is still open.
     *
     * Flysystem closes the handle it is given on a successful write and does
     * not always close it on a failed one, so the caller cannot know which
     * state it is in. A CLOSED RESOURCE REPORTS FALSE FROM is_resource(),
     * which is what makes this safe to call either way, and leaking one
     * handle per file adds up over a catalogue.
     *
     * It lives here, behind a `mixed` parameter, for a static-analysis
     * reason rather than a stylistic one: at the call site the variable has
     * already been narrowed to an open resource, so PHPStan reports the check
     * as always true and fails the build. It is not always true at runtime —
     * PHPStan simply does not model a handle being closed by someone else.
     * Narrowing from mixed inside this method is a check it accepts and a
     * check that is genuinely doing something.
     */
    public static function closeIfOpen(mixed $handle): void
    {
        if (is_resource($handle)) {
            fclose($handle);
        }
    }
}
