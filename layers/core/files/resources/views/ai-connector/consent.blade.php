{{--
    The consent screen of the AI connector: the page the package shows after a person signed in and an assistant asked to connect.
    It is this application's page, outside any admin panel: change the wording in lang/cs and lang/en, the look here.

    Variables from the package: $clientName, $clientUrl (a metadata client's URL, null for a registered one), $redirectHost,
    $registration, $user, $requestedLevel and $levels (ESoul\LaravelAiConnector\AccessLevel), $resource, $authToken, $approveUrl, $denyUrl.
    The form posts `auth_token` and `level`; "Cancel" is the same form sent as DELETE to $denyUrl. The screen is never skipped.
--}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ __('ai-connector.consent.title') }} | {{ config('app.name') }}</title>
    <style>
        :root { color-scheme: light dark; --bg: #f4f4f5; --card: #fff; --text: #18181b; --muted: #52525b; --line: #e4e4e7; --accent: #b45309; --on-accent: #fff; }
        @media (prefers-color-scheme: dark) { :root { --bg: #18181b; --card: #27272a; --text: #fafafa; --muted: #a1a1aa; --line: #3f3f46; --accent: #f59e0b; --on-accent: #18181b; } }
        * { box-sizing: border-box; }
        body { margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 16px; background: var(--bg); color: var(--text); font: 16px/1.5 system-ui, -apple-system, "Segoe UI", sans-serif; }
        main { width: 100%; max-width: 36rem; background: var(--card); border: 1px solid var(--line); border-radius: 12px; padding: 24px; }
        h1 { margin: 0 0 8px; font-size: 1.35rem; line-height: 1.3; }
        h2 { margin: 20px 0 6px; font-size: 1rem; }
        p, li { margin: 0 0 8px; }
        ul { margin: 0; padding-left: 1.25rem; }
        fieldset { margin: 0; padding: 0; border: 0; }
        legend { padding: 0; margin: 20px 0 6px; font-weight: 600; }
        label.level { display: block; padding: 10px 12px; margin-bottom: 8px; border: 1px solid var(--line); border-radius: 8px; cursor: pointer; }
        label.level:has(input:checked) { border-color: var(--accent); }
        label.level strong { display: block; }
        .muted { color: var(--muted); font-size: .9rem; }
        .actions { display: flex; flex-wrap: wrap; gap: 12px; margin-top: 24px; }
        button { font: inherit; font-weight: 600; padding: 10px 20px; border-radius: 8px; border: 1px solid var(--line); background: transparent; color: var(--text); cursor: pointer; }
        button.primary { background: var(--accent); border-color: var(--accent); color: var(--on-accent); }
        button:focus-visible, input:focus-visible { outline: 3px solid var(--accent); outline-offset: 2px; }
        code { overflow-wrap: anywhere; }
    </style>
</head>
<body>
<main>
    <h1>{{ __('ai-connector.consent.heading', ['client' => $clientName, 'app' => config('app.name')]) }}</h1>
    <p class="muted">{{ __('ai-connector.consent.signed_in_as', ['user' => app(\App\Application\Contract\AiConnector\ConnectorPrincipalPolicy::class)->displayName($user)]) }}</p>
    @if ($clientUrl !== null)
        <p class="muted"><code>{{ __('ai-connector.consent.client_url', ['url' => $clientUrl]) }}</code></p>
    @endif
    @if ($redirectHost !== null)
        <p class="muted">{{ __('ai-connector.consent.returns_to', ['host' => $redirectHost]) }}</p>
    @endif
    <p>{{ __('ai-connector.consent.lead', ['app' => config('app.name')]) }}</p>

    <form method="post" action="{{ $approveUrl }}">
        @csrf
        <input type="hidden" name="auth_token" value="{{ $authToken }}">

        <fieldset>
            <legend>{{ __('ai-connector.consent.level_heading') }}</legend>
            @foreach ($levels as $level)
                <label class="level">
                    <input type="radio" name="level" value="{{ $level->value }}" @checked($level === \ESoul\LaravelAiConnector\AccessLevel::Read)>
                    <strong>{{ __('ai-connector.consent.level_' . $level->value) }}</strong>
                    <span class="muted">{{ __('ai-connector.consent.level_' . $level->value . '_description') }}</span>
                </label>
            @endforeach
        </fieldset>

        <h2>{{ __('ai-connector.consent.cannot_heading') }}</h2>
        <ul>
            @foreach (trans('ai-connector.consent.cannot') as $item)
                <li>{{ $item }}</li>
            @endforeach
        </ul>

        <p class="muted" style="margin-top: 20px">{{ __('ai-connector.consent.data_notice') }}</p>
        <p class="muted">{{ __('ai-connector.consent.revoke_notice') }}</p>

        <div class="actions">
            <button type="submit" class="primary">{{ __('ai-connector.consent.approve') }}</button>
            {{-- Same form, same URL: the method is what separates approving (POST) from cancelling (DELETE). --}}
            <button type="submit" name="_method" value="DELETE" formaction="{{ $denyUrl }}">{{ __('ai-connector.consent.cancel') }}</button>
        </div>
    </form>
</main>
</body>
</html>
