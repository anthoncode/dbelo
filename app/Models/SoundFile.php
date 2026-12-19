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
        return $this->isPublic()
            ? Storage::disk($this->disk)->url($this->path)
            : null;
    }

    public function sizeForHumans(): string
    {
        $mb = $this->size_bytes / 1_048_576;

        return $mb < 1
            ? number_format($this->size_bytes / 1024, 0).' KB'
            : number_format($mb, 1).' MB';
    }
}
