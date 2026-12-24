{{--
    The Bynder utility: whether the connection is configured, and which
    environment variables are set. It is given each variable's name and
    whether it is set, never a value, so it cannot print a secret.
--}}
<div class="aether-bynder-utility">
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

    <p><a href="{{ $browseUrl }}" data-browse-link>{{ __('Open the Bynder asset browser') }}</a></p>
</div>
