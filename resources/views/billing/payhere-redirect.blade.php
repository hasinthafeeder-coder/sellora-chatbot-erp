<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <title>Redirecting to PayHere…</title>
</head>
<body style="font-family: system-ui, sans-serif; max-width: 32rem; margin: 3rem auto; padding: 0 1rem; color: #111827;">
    {{-- Server-rendered hidden fields only: the request hash is never exposed to JavaScript variables or logs. --}}
    <form id="payhere-checkout" method="post" action="{{ $actionUrl }}">
        @foreach ($fields as $name => $value)
            <input type="hidden" name="{{ $name }}" value="{{ $value }}">
        @endforeach
        <p>Redirecting you to PayHere's secure payment page{{ $sandbox ? ' (sandbox)' : '' }}…</p>
        <noscript><p>JavaScript is disabled. Press the button to continue.</p></noscript>
        <button type="submit">Continue to PayHere</button>
    </form>
    <script>document.getElementById('payhere-checkout').submit();</script>
</body>
</html>
