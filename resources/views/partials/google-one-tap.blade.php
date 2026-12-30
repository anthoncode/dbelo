{{-- ══════════════════════════════════════════════════════════════════════
     GOOGLE ONE TAP

     A panel offering the visitor their own Google account, without sending
     them anywhere. It exists only for people who are not signed in, and only
     once somebody has switched it on in Settings → Security.

     ── WHY BOTH CONDITIONS, AND IN THIS ORDER ────────────────────────────

     @guest first, because this is a script from Google on every page: a
     signed-in visitor loading it gains nothing and is tracked for the
     privilege. oneTapReady() second, which is the switch AND the credentials
     — a prompt shown without a client id fails after the person has already
     said yes, and they blame the site rather than the setting.

     Nothing below runs when either is false. Not hidden, not a prompt that
     closes itself: absent, along with the request to accounts.google.com.
     ══════════════════════════════════════════════════════════════════════ --}}
@guest
    @if (\App\Support\Security::oneTapReady())
        <div id="g_id_onload"
             data-client_id="{{ \App\Support\Security::text('google_client_id') }}"
             data-callback="dbeloOneTap"
             data-context="signin"
             {{-- Tapping away closes it. A prompt that will not go away is
                  the reason people learn to dismiss these without reading. --}}
             data-cancel_on_tap_outside="true"
             data-itp_support="true"></div>

        {{-- data-navigate-once: wire:navigate keeps the document alive
             between pages, so without it this tag would be re-evaluated on
             every visit and Google's library loaded more than once. --}}
        <script src="https://accounts.google.com/gsi/client" async defer data-navigate-once></script>

        <script data-navigate-once>
            /**
             * One Tap hands the credential to this function, and this
             * function posts it to us.
             *
             * Deliberately not Google's server flow, which posts straight to
             * our URL from accounts.google.com and therefore arrives with no
             * CSRF token of ours. Going through the page means the ordinary
             * token on the ordinary middleware, with nothing exempted.
             *
             * The token is read nowhere and verified nowhere here. The
             * browser cannot be trusted to check a signature on its own
             * behalf — every claim in it is checked on the server, and this
             * function's only job is delivery.
             */
            window.dbeloOneTap = async (response) => {
                try {
                    const reply = await fetch(@json(route('auth.google.one-tap')), {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                            'X-CSRF-TOKEN': @json(csrf_token()),
                        },
                        body: JSON.stringify({ credential: response.credential }),
                    });

                    if (! reply.ok) {
                        // Nothing shown. A failure here is a misconfiguration
                        // or a token that was not what it claimed, and the
                        // visitor can act on neither — the sign-in page they
                        // already have is the answer.
                        return;
                    }

                    const result = await reply.json();

                    // Two-factor sends them to the challenge; a plain success
                    // sends them where the redirect flow would have.
                    if (result.to) {
                        window.location.assign(result.to);
                    }
                } catch (error) {
                    // A dropped connection mid-sign-in leaves the page
                    // exactly as it was, which is a working page.
                }
            };
        </script>
    @endif
@endguest
