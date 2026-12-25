{{--
    The Bynder utility: whether the connection is configured, and which
    environment variables are set. It is given each variable's name and
    whether it is set, never a value, so it cannot print a secret. For an
    authorization-code portal it shows whether someone has signed in, with a
    link to sign in; it is never given a code or a token. It lists the
    imported assets whose alt text or credit needs review.
    It lists each imported asset's last sync with Bynder.
--}}
<div class="aether-bynder-utility">
    @if (is_array($signInResult) && is_string($signInResult['message'] ?? null))
        @if ($signInResult['succeeded'] ?? false)
            <p role="status" data-sign-in-result="succeeded">{{ $signInResult['message'] }}</p>
        @else
            <p role="alert" data-sign-in-result="failed">{{ $signInResult['message'] }}</p>
        @endif
    @endif

    @if ($configured)
        <p data-status="configured">{{ __('The Bynder connection is configured.') }}</p>
    @else
        <p data-status="not-configured">{{ __('The Bynder connection is not configured. Set the missing environment variables below; BYNDER_PERMANENT_TOKEN may stand in for BYNDER_CLIENT_ID and BYNDER_CLIENT_SECRET.') }}</p>
    @endif

    <table>
        <thead>
            <tr>
                <th scope="col">{{ __('Environment variable') }}</th>
                <th scope="col">{{ __('Status') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($settings as $setting)
                <tr>
                    <td><code>{{ $setting['variable'] }}</code></td>
                    <td>{{ $setting['set'] ? __('Set') : __('Not set') }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    @if ($signIn !== null)
        <section data-sign-in>
            <h2>{{ __('Sign-in') }}</h2>
            @if ($signIn['signedIn'])
                <p data-sign-in-status="signed-in">{{ __('Signed in to Bynder with an authorization code.') }}</p>
            @else
                <p data-sign-in-status="signed-out">{{ __('Nobody has signed in to Bynder yet. BYNDER_GRANT is authorization_code, so the add-on cannot reach Bynder until someone signs in.') }}</p>
            @endif
            <p>{{ __('The portal\'s app must list this redirect URI:') }} <code data-redirect-uri>{{ $signIn['redirectUri'] }}</code></p>
            <p><a href="{{ $signIn['url'] }}" data-sign-in-link>{{ $signIn['signedIn'] ? __('Sign in to Bynder again') : __('Sign in to Bynder') }}</a></p>
        </section>
    @endif

    <p><a href="{{ $browseUrl }}" data-browse-link>{{ __('Open the Bynder asset browser') }}</a></p>

    <section data-review>
        <h2>{{ __('Needs review') }}</h2>
        @if ($review === [])
            <p data-review-empty>{{ __('No imported asset needs its alt text or credit reviewed.') }}</p>
        @else
            <p>{{ __('These imported assets have alt text or credit that was filled from a fallback source, or left empty because Bynder had none. Saving the asset with your own text clears the flag.') }}</p>
            <table>
                <thead>
                    <tr>
                        <th scope="col">{{ __('Asset') }}</th>
                        <th scope="col">{{ __('Container') }}</th>
                        <th scope="col">{{ __('Needs review') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($review as $item)
                        <tr data-review-item>
                            <td><a href="{{ $item['url'] }}">{{ $item['path'] }}</a></td>
                            <td>{{ $item['container'] }}</td>
                            <td>{{ implode(', ', array_map(fn (string $kind): string => $kind === 'alt' ? __('Alt text') : __('Credit'), $item['review'])) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </section>

    <section data-sync>
        <h2>{{ __('Sync') }}</h2>
        @if ($synced === [])
            <p data-sync-empty>{{ __('No asset has been imported from Bynder yet.') }}</p>
        @else
            <p>{{ __('Each imported asset, with when it was last brought up to date with Bynder and how. A withdrawn or archived asset is kept; replace or remove it yourself.') }}</p>
            <table>
                <thead>
                    <tr>
                        <th scope="col">{{ __('Asset') }}</th>
                        <th scope="col">{{ __('Container') }}</th>
                        <th scope="col">{{ __('Last synced') }}</th>
                        <th scope="col">{{ __('Result') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($synced as $item)
                        <tr data-sync-item data-sync-result="{{ $item['result'] ?? 'never' }}">
                            <td><a href="{{ $item['url'] }}">{{ $item['path'] }}</a></td>
                            <td>{{ $item['container'] }}</td>
                            <td>{{ $item['synced_at'] ?? __('Never') }}</td>
                            <td>{{ match ($item['result']) {
                                'updated' => __('Updated'),
                                'replaced' => __('Updated, with the new file from Bynder'),
                                'unchanged' => __('Unchanged'),
                                'withdrawn' => __('Withdrawn in Bynder'),
                                'archived' => __('Archived in Bynder'),
                                'failed' => __('Failed; see the log'),
                                default => __('Not synced yet'),
                            } }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </section>
</div>
