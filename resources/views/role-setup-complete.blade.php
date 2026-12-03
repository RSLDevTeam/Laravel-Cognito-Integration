<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Cognito setup complete</title>
    <style>
        * { box-sizing: border-box; }
        body { display: grid; min-height: 100vh; min-height: 100dvh; place-items: center; margin: 0; padding: 1rem; background: #f3f5fa; color: #172039; font: 1rem/1.55 system-ui, sans-serif; }
        main { width: min(100%, 32rem); padding: clamp(1.5rem, 6vw, 3rem); text-align: center; background: white; border: 1px solid #dce3ef; border-radius: 20px; box-shadow: 0 14px 40px #17203912; }
        .success-mark { display: grid; place-items: center; width: 3.5rem; height: 3.5rem; margin: 0 auto 1.25rem; border-radius: 50%; background: #e7f6ee; color: #21644b; font-size: 1.7rem; font-weight: 700; }
        h1 { margin: 0; font-size: clamp(1.5rem, 4.5vw, 2rem); line-height: 1.2; letter-spacing: -.03em; }
        p { margin: .8rem 0; color: #52617a; overflow-wrap: anywhere; }
        .status { margin-top: 1.25rem; padding: .75rem; border-radius: 8px; background: #f3f5fa; font-size: .9rem; }
        .sign-in { display: inline-block; margin-top: .8rem; padding: .65rem 1.2rem; border-radius: 8px; background: #304dc0; color: white; text-decoration: none; font-weight: 650; }
        .sign-in:focus-visible { outline: 3px solid #526df1; outline-offset: 3px; }
    </style>
</head>
<body>
    <main aria-labelledby="confirmation-title">
        <div class="success-mark" aria-hidden="true">✓</div>
        <h1 id="confirmation-title">Cognito role mapping saved</h1>
        <p>Setup settings for {{ config('app.name') }} are saved. Role mappings apply on future sign-ins.</p>
        <p class="status">
            @if ($publicSetup ?? false)
                Public access is now closed.
            @else
                Your temporary setup link has expired.
            @endif
        </p>
        <a class="sign-in" href="{{ route(config('cognito.routes.name_prefix').'login') }}">Go to sign-in</a>
    </main>
</body>
</html>
