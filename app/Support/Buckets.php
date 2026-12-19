<?php

namespace App\Support;

use App\Models\Setting;
use App\Support\Concerns\SettingFields;
use Throwable;

/**
 * The R2 connection, editable from the panel.
 *
 * ── WHY THESE KEYS ARE IN THE PANEL AND THE PAYPAL ONES ARE NOT ───────────
 *
 * The same two tests Suggestions applies. Blast radius: a leaked R2 token can
 * read and overwrite the bucket, which is bad — but it is revoked from the
 * Cloudflare console in seconds, it moves no money and it acts in nobody's
 * name. Payment credentials are a different category and stay in the file.
 *
 * How often it is touched: setting up object storage means creating buckets,
 * getting the custom domain wrong once, re-issuing a token because the first
 * was scoped read-only, and testing after each. Asking somebody to edit a
 * file over FTP and clear a cache between every attempt is the friction that
 * means it never gets finished.
 *
 * ── PRECEDENCE, AND WHY THE SCREEN HAS TO SAY WHICH ───────────────────────
 *
 * Stored setting first, .env second. The panel is what gets used; the file is
 * the escape hatch for a server.
 *
 * That is also the trap this class exists to close. With values in both
 * places, a key left in .env months ago and a key typed into the panel five
 * minutes ago look identical from the outside — and the one actually in
 * effect is a guess. That is the afternoon where a token is revoked at
 * Cloudflare and the site keeps working, or replaced in the panel and nothing
 * changes. source() answers it, and the screen prints the answer next to
 * every field.
 *
 * ── WHAT apply() DOES AND WHY IT IS NOT IN config/filesystems.php ─────────
 *
 * Configuration files are read once at boot and are cached by config:cache,
 * which runs in a console with no guarantee of a database. A config file that
 * queried the settings table would make `php artisan config:cache` fail on a
 * fresh install — the command you run to fix things.
 *
 * So the file keeps declaring the .env shape, and this overlays the stored
 * values on top at boot. Only non-empty values are written, so a blank field
 * in the panel does not erase a working .env.
 */
class Buckets
{
    use SettingFields;

    public const LOCATIONS = [
        'server' => 'This server',
        'r2' => 'Cloudflare R2',
    ];

    /**
     * Which disk each kind of file goes to in each location.
     *
     * The whole point of the switch on the screen: one choice, rather than
     * five disk names somebody has to get right individually. Masters and
     * downloads go to the private bucket, everything a browser fetches goes
     * to the public one — and that split is not a preference, it is the
     * access model.
     */
    public const PLACEMENT = [
        'server' => [
            'master' => 'sounds_private',
            'download' => 'sounds_private',
            'preview' => 'public',
            'media' => 'public',
            'avatars' => 'public',
        ],
        'r2' => [
            'master' => 'r2',
            'download' => 'r2',
            'preview' => 'r2_public',
            'media' => 'r2_public',
            'avatars' => 'r2_public',
        ],
    ];

    /**
     * @var array<string, array<string, mixed>>
     */
    public const FIELDS = [
        'location' => [
            'key' => 'storage.location',
            'type' => 'select',
            'label' => 'Where audio files are kept',
            'help' => 'Only decides where NEW files go. Nothing already stored moves on its own — each file remembers its own disk, which is what lets the catalogue live on both while it is being moved.',
            'options' => self::LOCATIONS,
        ],

        'account_id' => [
            'key' => 'storage.r2.account',
            'type' => 'text',
            'label' => 'Account ID',
            'help' => 'Cloudflare dashboard → R2. The endpoint is built from it: https://ACCOUNT.r2.cloudflarestorage.com',
        ],
        'bucket' => [
            'key' => 'storage.r2.bucket',
            'type' => 'text',
            'label' => 'Bucket (private)',
            'help' => 'Masters and paid downloads. Public access must be DISABLED on this one — it is served by links that expire, after the plan and the quota have been checked.',
        ],
        'public_bucket' => [
            'key' => 'storage.r2.public_bucket',
            'type' => 'text',
            'label' => 'Bucket (public)',
            'help' => 'Previews, waveforms and editor images. Public read access enabled. A second bucket and not a folder, because in R2 public access belongs to the bucket — a prefix is a naming convention, not a boundary.',
        ],
        'access_key_id' => [
            'key' => 'storage.r2.key',
            'type' => 'text',
            'label' => 'Access Key ID',
            'help' => 'R2 → Manage API tokens → Object Read & Write, scoped to the two buckets above.',
        ],
        'secret_access_key' => [
            'key' => 'storage.r2.secret',
            'type' => 'secret',
            'label' => 'Secret Access Key',
            'help' => 'Shown by Cloudflare once, when the token is created. Encrypted here and never sent back to this screen.',
        ],
        'public_url' => [
            'key' => 'storage.r2.public_url',
            'type' => 'url',
            'label' => 'Public address of the bucket',
            'help' => 'Bucket → Settings → Custom Domains. A domain of yours, e.g. https://files.dbelo.com. The pub-….r2.dev address is rate-limited and not cached by the CDN — Cloudflare calls it development-only, and it fails under load rather than on the day you set it.',
        ],

        'ceiling_gb' => [
            'key' => 'storage.r2.ceiling_gb',
            'type' => 'number',
            'label' => 'Stop using R2 at',
            'help' => 'The free plan includes 10 GB. At this size new files stay on this server and the screen says so. Files already in R2 keep working. Zero means no ceiling.',
        ],
    ];

    /**
     * @var array<string, array{label: string, note: string, fields: array<int, string>}>
     */
    public const SECTIONS = [
        'where' => [
            'label' => 'Where files are kept',
            'note' => 'The destination for the next upload.',
            'fields' => ['location'],
        ],
        'connection' => [
            'label' => 'Cloudflare R2 connection',
            'note' => 'Two buckets on one account. Filling these in does not move anything — test first, then move the catalogue from a terminal.',
            'fields' => ['account_id', 'bucket', 'public_bucket', 'access_key_id', 'secret_access_key', 'public_url'],
        ],
        'limits' => [
            'label' => 'Spending ceiling',
            'note' => 'A brake, not a budget. Cloudflare bills storage; this stops the catalogue growing into a surprise.',
            'fields' => ['ceiling_gb'],
        ],
    ];

    /** Where the .env values are stashed before anything overwrites them. */
    private const ENV_SNAPSHOT = 'dbelo.storage.from_env';

    /* ═══════════════════════════ Reading ═══════════════════════════ */

    /** 'server' or 'r2'. Never anything else. */
    public static function location(): string
    {
        $chosen = self::choice('location');

        return array_key_exists($chosen, self::LOCATIONS) ? $chosen : 'server';
    }

    public static function usingR2(): bool
    {
        return self::location() === 'r2';
    }

    /**
     * The value in effect for one field: stored first, .env second.
     *
     * Null rather than an empty string, so "nothing anywhere" is one answer
     * and not two that have to be checked for separately at each call site.
     */
    public static function value(string $field): ?string
    {
        $stored = self::stored($field);

        if ($stored !== null) {
            return $stored;
        }

        $fromEnv = trim((string) (config(self::ENV_SNAPSHOT.'.'.$field) ?? ''));

        return $fromEnv !== '' ? $fromEnv : null;
    }

    /**
     * Where that value came from: 'settings', 'env' or 'none'.
     *
     * Printed beside every field. See the note at the top of this class for
     * why a settings screen that will not say this is a trap.
     */
    public static function source(string $field): string
    {
        if (self::stored($field) !== null) {
            return 'settings';
        }

        return trim((string) (config(self::ENV_SNAPSHOT.'.'.$field) ?? '')) !== '' ? 'env' : 'none';
    }

    /** Built from the account id, because an endpoint typed by hand is a typo waiting. */
    public static function endpoint(): ?string
    {
        $account = self::value('account_id');

        if ($account !== null) {
            return 'https://'.$account.'.r2.cloudflarestorage.com';
        }

        return self::value('endpoint');
    }

    /**
     * Is there enough here to even attempt a connection?
     *
     * Deliberately NOT "does it work" — that question has one honest answer
     * and it is the round trip in StorageHealth. This only reports whether
     * the four things an S3 client cannot be built without are present.
     */
    public static function configured(): bool
    {
        foreach (['access_key_id', 'secret_access_key', 'bucket'] as $field) {
            if (self::value($field) === null) {
                return false;
            }
        }

        return self::endpoint() !== null;
    }

    /** Bytes, or null when no ceiling is set. */
    public static function ceilingBytes(): ?int
    {
        $gb = self::number('ceiling_gb');

        return $gb > 0 ? $gb * 1_073_741_824 : null;
    }

    /* ═══════════════════════════ Applying ═══════════════════════════ */

    /**
     * Lay the stored values over config/filesystems.php, once, at boot.
     *
     * Wrapped whole. A settings table that cannot be read — before the first
     * migration, or with the database down — must leave the application on
     * its .env configuration rather than take it down. Setting::cached()
     * already returns an empty array in both cases; this is the belt to that
     * brace, because being wrong here breaks every page at once.
     */
    public static function apply(): void
    {
        try {
            self::snapshotEnv();

            $disk = [
                'key' => self::value('access_key_id'),
                'secret' => self::value('secret_access_key'),
                'endpoint' => self::endpoint(),
            ];

            foreach ($disk as $name => $value) {
                if ($value === null) {
                    continue;
                }

                config([
                    "filesystems.disks.r2.{$name}" => $value,
                    "filesystems.disks.r2_public.{$name}" => $value,
                ]);
            }

            if (($bucket = self::value('bucket')) !== null) {
                config(['filesystems.disks.r2.bucket' => $bucket]);
            }

            if (($publicBucket = self::value('public_bucket')) !== null) {
                config(['filesystems.disks.r2_public.bucket' => $publicBucket]);
            }

            if (($publicUrl = self::value('public_url')) !== null) {
                config(['filesystems.disks.r2_public.url' => rtrim($publicUrl, '/')]);
            }

            self::placeNewFiles();
        } catch (Throwable) {
            // Left on .env, which is a working state.
        }
    }

    /**
     * Point the five kinds of new file at the chosen location.
     *
     * Only ever moves the pointer when the connection is actually complete.
     * Choosing "Cloudflare R2" with half the credentials filled in would
     * otherwise send every upload at a disk that cannot be built, and the
     * failure would arrive on a visitor's upload rather than on this screen.
     */
    private static function placeNewFiles(): void
    {
        if (! self::usingR2() || ! self::configured()) {
            return;
        }

        foreach (self::PLACEMENT['r2'] as $purpose => $disk) {
            config(["dbelo.storage.{$purpose}" => $disk]);
        }
    }

    /**
     * Remember what .env said, before the overlay hides it.
     *
     * Without this, source() could not tell "typed into the panel" from
     * "inherited from the file" a moment after apply() has run — the config
     * it would read is the one apply() just wrote.
     */
    private static function snapshotEnv(): void
    {
        if (config(self::ENV_SNAPSHOT) !== null) {
            return;
        }

        config([self::ENV_SNAPSHOT => [
            'access_key_id' => config('filesystems.disks.r2.key'),
            'secret_access_key' => config('filesystems.disks.r2.secret'),
            'bucket' => config('filesystems.disks.r2.bucket'),
            'public_bucket' => config('filesystems.disks.r2_public.bucket'),
            'public_url' => config('filesystems.disks.r2_public.url'),
            'endpoint' => config('filesystems.disks.r2.endpoint'),
            'account_id' => null,
        ]]);
    }

    /**
     * The stored value, decrypted, or null.
     *
     * Setting::cached() and not raw(): raw() falls back to config/dbelo.php,
     * and this has to answer "is there a row" rather than "is there a value
     * from anywhere". That distinction is the whole of source().
     */
    private static function stored(string $field): ?string
    {
        $key = self::FIELDS[$field]['key'] ?? null;

        if ($key === null) {
            return null;
        }

        $value = trim((string) (Setting::cached()[$key] ?? ''));

        return $value === '' ? null : $value;
    }
}
