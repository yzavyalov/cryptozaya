<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <title>Merchant API token</title>
    <style>
        body { font: 16px system-ui, sans-serif; background: #f3f6fb; color: #17283e; margin: 0; padding: 24px; }
        main { max-width: 720px; margin: 8vh auto; background: white; border-radius: 16px; padding: 28px; box-shadow: 0 10px 40px #19314d12; }
        input { width: 100%; box-sizing: border-box; padding: 12px; font: 14px monospace; border: 1px solid #b6c4d6; border-radius: 8px; }
        button { cursor: pointer; color: white; background: #155fcf; border: 0; border-radius: 8px; padding: 12px 20px; font: inherit; margin: 12px 12px 12px 0; }
        a { color: #155fcf; }
        p { line-height: 1.5; color: #42536a; }
    </style>
</head>
<body>
<main>
    <h1>API token</h1>
    <p>{{ $owner->name }} · Merchant #{{ $owner->id }}</p>
    <p>Keep this token secret. It authorizes API requests for this merchant.</p>
    <label for="token">Your token</label>
    <input id="token" readonly value="{{ $token }}" autocomplete="off" spellcheck="false">
    <button id="copy" type="button">Copy token</button>
    <a href="{{ route('merchant.integration',$owner->id) }}">Back to merchant</a>
    <p id="result" aria-live="polite"></p>
</main>
<script nonce="{{ $nonce }}">
    document.getElementById('copy').addEventListener('click', async () => {
        const input = document.getElementById('token');
        const result = document.getElementById('result');
        try {
            await navigator.clipboard.writeText(input.value);
            result.textContent = 'Copied.';
        } catch {
            input.focus();
            input.select();
            result.textContent = 'Select and copy the token manually.';
        }
    });
</script>
</body>
</html>
