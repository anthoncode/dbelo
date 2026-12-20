<?php

namespace App\Models;

use App\Support\ObjectStorage;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

class SoundFile extends Model
{
    protected $guarded = [];

    public function sound(): BelongsTo
    {
        return $this->belongsTo(Sound::class);
    }

    /**
     * Can a browser fetch this file directly?
     *
     * This used to read `disk === 'public'`, which was true by accident: the
     * local public disk happened to be the only addressable one. The moment
     * previews move to a bucket that test answers false, url() returns null,
     * and the player loses its source on every page of the site — with
     * nothing logged, because nothing threw.
     *
     * The real question is whether the disk has a URL at all, and that is
     * what ObjectStorage answers.
     */
    public function isPublic(): bool
    {
        return ObjectStorage::isPubliclyAddressable($this->disk);
    }

    /** Does this file live somewhere other than this machine? */
    public function isRemote(): bool
    {
        return ObjectStorage::isRemote($this->disk);
    }

    /**
     * Only publicly addressable files have a direct URL. Downloadable files
     * live on a disk with no address and are served through a controller that
     * checks the plan and the quota first.
     */
    public function url(): ?string
    {
        /*
         * isUsable() as well as isPublic(), and the second check is the one
         * that keeps the catalogue standing.
         *
         * This method is called once per sound on every listing page — more
         * than twenty times on /sounds alone. If the disk is configured but
         * cannot be built (credentials that went missing while the settings
         * table was unreachable), Storage::disk() throws from inside the AWS
         * SDK, and one unplayable preview takes the whole page down with it.
         *
         * Returning null costs that one player its source. Throwing costs
         * every visitor the page.
         */
        if (! $this->isPublic() || ! ObjectStorage::isUsable($this->disk)) {
            return null;
        }

        return Storage::disk($this->disk)->url($this->path);
    }

    public function sizeForHumans(): string
    {
        $mb = $this->size_bytes / 1_048_576;

        return $mb < 1
            ? number_format($this->size_bytes / 1024, 0).' KB'
            : number_format($mb, 1).' MB';
    }
}
