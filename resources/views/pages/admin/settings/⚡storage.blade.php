<?php

use App\Models\ActivityLog;
use App\Models\Setting;
use App\Services\StorageHealth;
use App\Support\Buckets;
use App\Support\ObjectStorage;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/*
 * NO `use Throwable;` HERE. A single-file Livewire component compiles into
 * the GLOBAL namespace, and importing a non-compound name there imports a
 * class onto itself — PHP warns, Laravel turns the warning into an
 * ErrorException, and the screen dies before it renders. Root-namespace
 * classes are written with a leading backslash instead.
 */

new #[Layout('layouts.admin')] #[Title('Storage')] class extends Component {
    /** @var array<string, string> */
    public array $values = [];

    /** The last round trip per disk. Never holds a credential. @var array<string, array<string, mixed>> */
    public array $tests = [];

    public function mount(): void
    {
        abort_unless(auth()->user()?->isAdmin(), 403);

        $stored = Setting::cached();

        foreach (Buckets::FIELDS as $field => $meta) {
            /*
             * A SECRET IS NEVER LOADED. Not even to be re-saved unchanged.
             *
             * A Livewire public property is serialised into the page: the
             * snapshot sits in the HTML, readable in view-source and present
             * in any screenshot of this screen. A secret that reaches $values
             * has left the server, and no amount of type="password" on the
             * input takes it back.
             *
             * The box always starts empty and means "the new one". Empty on
             * save means "leave what is stored alone".
             */
            if ($meta['type'] === 'secret') {
                $this->values[$field] = '';

                continue;
            }

            $this->values[$field] = (string) ($stored[$meta['key']] ?? '');
        }
    }

    /** @return array<string, mixed> */
    protected function rules(): array
    {
        return [
            'values.location' => ['required', 'in:'.implode(',', array_keys(Buckets::LOCATIONS))],
            'values.account_id' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9]+$/'],
            'values.bucket' => ['nullable', 'string', 'max:64'],
            'values.public_bucket' => ['nullable', 'string', 'max:64'],
            'values.access_key_id' => ['nullable', 'string', 'max:128'],
            'values.secret_access_key' => ['nullable', 'string', 'max:255'],
            'values.public_url' => ['nullable', 'url', 'max:255'],
            'values.ceiling_gb' => ['nullable', 'integer', 'min:0', 'max:100000'],
        ];
    }

    /** @return array<string, string> */
    protected function messages(): array
    {
        return [
            'values.account_id.regex' => 'The account ID is the identifier on its own, not the whole endpoint URL.',
            'values.public_url.url' => 'The public address has to be a full address, including https://',
        ];
    }

    public function save(): void
    {
        $this->validate();

        $before = Setting::cached();
        $changed = 0;

        foreach (Buckets::FIELDS as $field => $meta) {
            $new = trim((string) ($this->values[$field] ?? ''));

            if ($meta['type'] === 'secret') {
                if ($new === '') {
                    continue;   // nothing typed: keep what is stored
                }

                Setting::put($meta['key'], $new, 'storage', encrypted: true);

                // The VALUE is never logged.
                ActivityLog::record('settings.updated', null,
                    'Storage — '.$meta['label'].' replaced',
                    ['setting' => $meta['key']]);

                $this->values[$field] = '';
                $changed++;

                continue;
            }

            $old = (string) ($before[$meta['key']] ?? '');

            if ($new === $old) {
                continue;
            }

            Setting::put($meta['key'], $new === '' ? null : $new, 'storage');

            ActivityLog::record('settings.updated', null,
                'Storage — '.$meta['label'].($new === '' ? ' reset to the default' : ' changed'),
                ['setting' => $meta['key'], 'from' => $old ?: null, 'to' => $new ?: null]);

            $changed++;
        }

        /*
         * The overlay ran at boot, with the OLD values. Without this, pressing
         * Test immediately after Save would test what was there before — the
         * single most misleading thing this screen could do.
         */
        Buckets::apply();

        unset($this->sources, $this->usage, $this->distribution);

        session()->flash('ok', match ($changed) {
            0 => 'Nothing had changed.',
            1 => 'Saved.',
            default => "Saved — {$changed} changes.",
        });
    }

    /** Delete a stored value outright, falling back to whatever .env says. */
    public function forget(string $field): void
    {
        $meta = Buckets::FIELDS[$field] ?? null;

        if ($meta === null) {
            return;
        }

        Setting::put($meta['key'], null, 'storage');

        ActivityLog::record('settings.updated', null,
            'Storage — '.$meta['label'].' removed',
            ['setting' => $meta['key']]);

        Buckets::apply();

        unset($this->sources);

        session()->flash('ok', $meta['label'].' removed.');
    }

    /**
     * Write a file, read it back, compare it, delete it.
     *
     * The only proof that works. A filled-in set of credentials that has
     * never moved a byte is worth nothing, and the round trip catches what a
     * credentials check cannot: a bucket that does not exist, a token scoped
     * read-only, a wrong endpoint, an account that is not yours. Every one of
     * those looks perfectly configured from the outside.
     */
    public function test(): void
    {
        Buckets::apply();

        foreach (['r2', 'r2_public'] as $disk) {
            $this->tests[$disk] = app(StorageHealth::class)->check($disk);
        }
    }

    /** @return array<string, string> */
    #[Computed]
    public function sources(): array
    {
        $out = [];

        foreach (array_keys(Buckets::FIELDS) as $field) {
            $out[$field] = Buckets::source($field);
        }

        return $out;
    }

    /** @return array<string, mixed> */
    #[Computed]
    public function usage(): array
    {
        return app(StorageHealth::class)->usage();
    }

    /** @return array<string, int> */
    #[Computed]
    public function distribution(): array
    {
        return app(StorageHealth::class)->distribution($this->usage['rows']);
    }

    #[Computed]
    public function ceilingBytes(): ?int
    {
        return Buckets::ceilingBytes();
    }
}; ?>

<div class="grid gap-5 xl:grid-cols-[1.6fr_1fr] xl:items-start">

    <div class="space-y-5">

        @if (session('ok'))
            <div class="flex items-center gap-2.5 rounded-xl border border-success/30 bg-success/10 px-4 py-3">
                <x-icon name="circle-check" style="solid" class="text-[0.8rem] text-success" />
                <span class="text-[0.85rem] text-paper/75">{{ session('ok') }}</span>
            </div>
        @endif

        {{-- ══════════════════════════════════════════════════════════════
             WHERE FILES ARE KEPT

             One choice instead of five disk names. The split inside each
             option — private bucket for masters and downloads, public one
             for everything a browser fetches — is not a preference, it is
             the access model, so it is not offered separately.
             ══════════════════════════════════════════════════════════════ --}}
        <div class="rounded-2xl border border-hairline bg-panel">
            <div class="border-b border-hairline px-5 py-4">
                <h2 class="text-[0.95rem] font-medium">Where audio files are kept</h2>
                <p class="mt-0.5 text-[0.78rem] text-paper/40">
                    Only decides where new files go. Nothing already stored moves on its own.
                </p>
            </div>

            <div class="grid gap-3 px-5 py-5 sm:grid-cols-2">
                @foreach (Buckets::LOCATIONS as $key => $label)
                    <label @class([
                            'cursor-pointer rounded-xl border px-4 py-3.5 transition',
                            'border-brand bg-brand/10' => $values['location'] === $key,
                            'border-hairline hover:border-paper/20' => $values['location'] !== $key,
                        ])
                           wire:key="location-{{ $key }}">
                        <div class="flex items-center gap-2.5">
                            <input type="radio" value="{{ $key }}" wire:model.live="values.location"
                                   class="size-3.5 accent-[color:var(--color-brand)]" />
                            <span class="text-[0.9rem]">{{ $label }}</span>
                        </div>

                        <p class="mt-1.5 pl-6 text-[0.78rem] leading-relaxed text-paper/45">
                            @if ($key === 'server')
                                Masters and downloads in storage/app/sounds, previews in storage/app/public.
                                Every byte served uses the hosting disk and its traffic.
                            @else
                                Masters and downloads in the private bucket, served by links that expire.
                                Previews and images in the public bucket, behind your own domain. Downloads
                                do not use the hosting disk or its traffic.
                            @endif
                        </p>
                    </label>
                @endforeach
            </div>

            @if ($values['location'] === 'r2' && ! Buckets::configured())
                <div class="mx-5 mb-5 flex items-start gap-2.5 rounded-xl border border-warning/30 bg-warning/10 px-4 py-3">
                    <x-icon name="triangle-exclamation" style="solid" class="mt-0.5 shrink-0 text-[0.78rem] text-warning" />
                    <p class="text-[0.82rem] leading-relaxed text-paper/70">
                        The connection below is incomplete, so new files are still going to this server.
                        Nothing will move to R2 until the credentials, both buckets and the endpoint are all present —
                        a half-filled connection would send every upload at a disk that cannot be built, and the
                        failure would land on a visitor rather than here.
                    </p>
                </div>
            @endif
        </div>

        {{-- ══════════════════════════════════════════════════════════════
             CONNECTION
             ══════════════════════════════════════════════════════════════ --}}
        <div class="rounded-2xl border border-hairline bg-panel">
            <div class="border-b border-hairline px-5 py-4">
                <h2 class="text-[0.95rem] font-medium">Cloudflare R2 connection</h2>
                <p class="mt-0.5 text-[0.78rem] text-paper/40">
                    Two buckets on one account. Filling these in does not move anything.
                </p>
            </div>

            <div class="grid gap-x-5 gap-y-4 px-5 py-5 sm:grid-cols-2">
                @foreach (Buckets::SECTIONS['connection']['fields'] as $field)
                    @php
                        $meta = Buckets::FIELDS[$field];
                        $source = $this->sources[$field];
                        $wide = in_array($field, ['public_url'], true);
                    @endphp

                    <div @class(['min-w-0', 'sm:col-span-2' => $wide]) wire:key="field-{{ $field }}">
                        <div class="mb-1.5 flex flex-wrap items-center gap-2">
                            <label for="f-{{ $field }}" class="text-[0.82rem] text-paper/70">{{ $meta['label'] }}</label>

                            {{-- WHICH SOURCE IS IN EFFECT. The reason this
                                 screen is safe to have at all: with values in
                                 both the panel and .env, "which one is being
                                 used" is otherwise a guess. --}}
                            @if ($source === 'settings')
                                <span class="rounded-full bg-brand/15 px-2 py-0.5 text-[0.64rem] font-semibold uppercase tracking-[0.08em] text-brand">Panel</span>
                            @elseif ($source === 'env')
                                <span class="rounded-full bg-raised px-2 py-0.5 text-[0.64rem] font-semibold uppercase tracking-[0.08em] text-paper/50">.env</span>
                            @endif
                        </div>

                        @if ($meta['type'] === 'secret')
                            <input id="f-{{ $field }}" type="password" autocomplete="new-password"
                                   wire:model="values.{{ $field }}"
                                   placeholder="{{ $source === 'none' ? 'Paste the secret' : 'Saved — leave empty to keep it' }}"
                                   class="w-full rounded-lg border border-hairline bg-raised px-3 py-2 text-[0.85rem] outline-none transition focus:border-brand" />
                        @else
                            <input id="f-{{ $field }}" type="text" spellcheck="false"
                                   wire:model="values.{{ $field }}"
                                   class="w-full rounded-lg border border-hairline bg-raised px-3 py-2 font-mono text-[0.8rem] outline-none transition focus:border-brand" />
                        @endif

                        @error('values.'.$field)
                            <p class="mt-1 text-[0.75rem] text-danger">{{ $message }}</p>
                        @enderror

                        <p class="mt-1.5 text-[0.74rem] leading-relaxed text-paper/35">{{ $meta['help'] }}</p>

                        @if ($source === 'settings')
                            <button type="button" wire:click="forget('{{ $field }}')"
                                    class="mt-1 text-[0.74rem] text-paper/40 underline-offset-2 transition hover:text-danger hover:underline">
                                Remove and fall back to .env
                            </button>
                        @endif
                    </div>
                @endforeach

                {{-- The endpoint is shown, never typed: one built from the
                     account id cannot be a typo, and a hand-typed endpoint
                     that is almost right fails in ways that read like a
                     permissions problem. --}}
                <div class="min-w-0 sm:col-span-2">
                    <p class="text-[0.78rem] text-paper/40">
                        Endpoint —
                        <code class="rounded bg-raised px-1.5 py-0.5 font-mono text-[0.74rem] text-paper/60">{{ Buckets::endpoint() ?: 'waiting for the account ID' }}</code>
                    </p>
                </div>
            </div>

            <div class="flex flex-wrap items-center gap-2.5 border-t border-hairline px-5 py-4">
                <button type="button" wire:click="save" wire:loading.attr="disabled" wire:target="save"
                        class="flex items-center gap-2 rounded-lg bg-brand px-4 py-2 text-[0.82rem] text-white transition hover:opacity-90 disabled:opacity-50">
                    <x-icon name="check" style="solid" class="text-[0.75rem]" />
                    <span wire:loading.remove wire:target="save">Save storage settings</span>
                    <span wire:loading wire:target="save">Saving…</span>
                </button>

                <button type="button" wire:click="test" wire:loading.attr="disabled" wire:target="test"
                        @disabled(! Buckets::configured())
                        @class([
                            'flex items-center gap-2 rounded-lg px-4 py-2 text-[0.82rem] transition',
                            'bg-raised hover:bg-paper/10' => Buckets::configured(),
                            'cursor-not-allowed bg-raised/50 text-paper/25' => ! Buckets::configured(),
                        ])>
                    <x-icon name="rotate" style="solid" class="text-[0.75rem]" wire:loading.class="fa-spin" wire:target="test" />
                    <span wire:loading.remove wire:target="test">Test the saved connection</span>
                    <span wire:loading wire:target="test">Testing…</span>
                </button>
            </div>

            @if ($tests)
                <div class="space-y-2 border-t border-hairline px-5 py-4">
                    @foreach ($tests as $disk => $result)
                        <div class="flex items-start gap-2.5" wire:key="test-{{ $disk }}">
                            <span @class([
                                'mt-1.5 size-2 shrink-0 rounded-full',
                                'bg-success' => $result['state'] === 'ok',
                                'bg-danger' => $result['state'] !== 'ok',
                            ])></span>

                            <div class="min-w-0 flex-1">
                                <span class="text-[0.84rem]">
                                    {{ $disk === 'r2' ? 'Private bucket' : 'Public bucket' }} —
                                    <span class="{{ $result['state'] === 'ok' ? 'text-success' : 'text-danger' }}">
                                        {{ $result['state'] === 'ok' ? 'wrote, read back and deleted a file' : 'failed' }}
                                    </span>
                                    @if ($result['ms'] !== null)
                                        <span class="text-paper/30">· {{ $result['ms'] }} ms</span>
                                    @endif
                                </span>

                                {{-- The provider's own words. The single most
                                     useful thing on this screen when something
                                     is wrong, so it is not behind a tooltip. --}}
                                @if ($result['error'])
                                    <p class="mt-1 break-words text-[0.78rem] text-paper/60">{{ $result['error'] }}</p>
                                @endif
                            </div>
                        </div>
                    @endforeach
                </div>
            @endif
        </div>

        {{-- ══════════════════════════════════════════════════════════════
             SPACE AND THE CEILING
             ══════════════════════════════════════════════════════════════ --}}
        <div class="rounded-2xl border border-hairline bg-panel">
            <div class="flex flex-wrap items-center justify-between gap-3 border-b border-hairline px-5 py-4">
                <h2 class="text-[0.95rem] font-medium">Space used in R2</h2>
                <span class="text-[0.82rem] tabular-nums text-paper/50">
                    {{ App\Services\StorageHealth::bytesForHumans($this->distribution['remote']) }}
                    @if ($this->ceilingBytes)
                        of {{ App\Services\StorageHealth::bytesForHumans($this->ceilingBytes) }}
                    @endif
                </span>
            </div>

            <div class="space-y-4 px-5 py-5">
                @php
                    $percent = $this->ceilingBytes
                        ? min(100, (int) round($this->distribution['remote'] / $this->ceilingBytes * 100))
                        : 0;
                @endphp

                @if ($this->ceilingBytes)
                    <div>
                        <div class="h-1.5 overflow-hidden rounded-full bg-raised">
                            <div @class([
                                    'h-full rounded-full transition-[width] duration-700 ease-dbelo',
                                    'bg-success' => $percent < 80,
                                    'bg-warning' => $percent >= 80 && $percent < 100,
                                    'bg-danger' => $percent >= 100,
                                ])
                                 style="width: {{ max(1, $percent) }}%"></div>
                        </div>

                        <p class="mt-2 text-[0.78rem] text-paper/40">
                            {{ $percent }}% of the ceiling. Counted from what the application believes it stored,
                            not from the bucket — those two can disagree, and the disagreement is the interesting part.
                        </p>
                    </div>
                @endif

                <div class="max-w-xs">
                    <label for="f-ceiling" class="text-[0.82rem] text-paper/70">{{ Buckets::FIELDS['ceiling_gb']['label'] }}</label>

                    <div class="mt-1.5 flex items-center gap-2">
                        <input id="f-ceiling" type="number" min="0" wire:model="values.ceiling_gb"
                               class="w-28 rounded-lg border border-hairline bg-raised px-3 py-2 text-[0.85rem] tabular-nums outline-none transition focus:border-brand" />
                        <span class="text-[0.82rem] text-paper/45">GB</span>
                    </div>

                    @error('values.ceiling_gb')
                        <p class="mt-1 text-[0.75rem] text-danger">{{ $message }}</p>
                    @enderror

                    <p class="mt-1.5 text-[0.74rem] leading-relaxed text-paper/35">{{ Buckets::FIELDS['ceiling_gb']['help'] }}</p>
                </div>
            </div>
        </div>
    </div>

    {{-- ══════════════════════════════════════════════════════════════
         THE SIDEBAR
         ══════════════════════════════════════════════════════════════ --}}
    <div class="space-y-5">

        <div class="rounded-2xl border border-hairline bg-panel px-5 py-5">
            <h2 class="text-[0.95rem] font-medium">Set up R2 in six steps</h2>

            <ol class="mt-3 space-y-3 text-[0.82rem] leading-relaxed text-paper/60">
                <li class="flex gap-2.5">
                    <span class="shrink-0 font-semibold text-paper/30">1.</span>
                    <span>In the Cloudflare dashboard open <strong class="text-paper/80">R2 Object Storage</strong> and create
                    <strong class="text-paper/80">two</strong> buckets, for example <em>dbelo-files</em> and <em>dbelo-public</em>.</span>
                </li>
                <li class="flex gap-2.5">
                    <span class="shrink-0 font-semibold text-paper/30">2.</span>
                    <span>Leave public access <strong class="text-paper/80">off</strong> on the private one. It holds the masters
                    and the paid downloads, and a public address there would make the quota check decoration.</span>
                </li>
                <li class="flex gap-2.5">
                    <span class="shrink-0 font-semibold text-paper/30">3.</span>
                    <span>On the public bucket: <strong class="text-paper/80">Settings → Custom Domains</strong>, connect
                    <em>files.dbelo.com</em>, and confirm it answers before anything else.</span>
                </li>
                <li class="flex gap-2.5">
                    <span class="shrink-0 font-semibold text-paper/30">4.</span>
                    <span><strong class="text-paper/80">R2 → Manage API tokens</strong> → a token with Object Read &amp; Write
                    on those two buckets. Copy the Access Key ID and the Secret.</span>
                </li>
                <li class="flex gap-2.5">
                    <span class="shrink-0 font-semibold text-paper/30">5.</span>
                    <span>Fill the form here, press <strong class="text-paper/80">Save</strong>, then <strong class="text-paper/80">Test</strong>.
                    Both buckets have to come back green.</span>
                </li>
                <li class="flex gap-2.5">
                    <span class="shrink-0 font-semibold text-paper/30">6.</span>
                    <span>Only then switch "Where audio files are kept" to R2, and move the existing catalogue from a terminal —
                    see <a href="{{ route('admin.storage') }}" wire:navigate class="text-brand underline-offset-2 hover:underline">Tools → Storage</a>.</span>
                </li>
            </ol>
        </div>

        <div class="rounded-2xl border border-hairline bg-panel px-5 py-5">
            <h2 class="text-[0.95rem] font-medium">Good to know</h2>

            <ul class="mt-3 space-y-2.5 text-[0.82rem] leading-relaxed text-paper/55">
                <li class="flex gap-2.5">
                    <x-icon name="circle-small" style="solid" class="mt-1.5 shrink-0 text-[0.4rem] text-paper/30" />
                    <span>R2 does not charge for downloads. The free tier covers 10 GB stored, 1 million uploads
                    and 10 million reads a month. Storing audio is cheap everywhere — <em>serving</em> it is what
                    produces a bill, and R2 does not meter it.</span>
                </li>
                <li class="flex gap-2.5">
                    <x-icon name="circle-small" style="solid" class="mt-1.5 shrink-0 text-[0.4rem] text-paper/30" />
                    <span>Downloads are still counted here, and the quota is still checked here. The bucket only
                    hands over the file, after this site has said yes.</span>
                </li>
                <li class="flex gap-2.5">
                    <x-icon name="circle-small" style="solid" class="mt-1.5 shrink-0 text-[0.4rem] text-paper/30" />
                    <span>A download link to the bucket is signed and lives
                    {{ ObjectStorage::SIGNED_URL_MINUTES }} minutes. For those minutes it works for anyone holding it —
                    the same trade the site already makes with its own links, 144 times shorter.</span>
                </li>
                <li class="flex gap-2.5">
                    <x-icon name="circle-small" style="solid" class="mt-1.5 shrink-0 text-[0.4rem] text-paper/30" />
                    <span>For peace of mind add a <strong class="text-paper/75">Budget Alert</strong> in Cloudflare
                    (R2 → Billing), for example at $1. The ceiling here is a brake; that is the alarm.</span>
                </li>
                <li class="flex gap-2.5">
                    <x-icon name="circle-small" style="solid" class="mt-1.5 shrink-0 text-[0.4rem] text-paper/30" />
                    <span>Moving the catalogue is still a terminal job, on purpose. It takes as long as it takes,
                    and a web request is the one place that cannot survive.</span>
                </li>
            </ul>
        </div>
    </div>
</div>
