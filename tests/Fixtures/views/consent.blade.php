<form method="post" action="{{ $approveUrl }}" data-client="{{ $clientName }}" data-host="{{ $redirectHost }}">
    <input type="hidden" name="auth_token" value="{{ $authToken }}">
    @foreach ($levels as $level)
        <input type="radio" name="level" value="{{ $level->value }}">
    @endforeach
</form>
