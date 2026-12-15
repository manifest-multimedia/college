<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Examination temporarily unavailable</title>
    <style>
        *{box-sizing:border-box}body{margin:0;min-height:100vh;display:grid;place-items:center;padding:24px;background:#f1f5f9;color:#172033;font:16px/1.65 system-ui,sans-serif}main{width:100%;max-width:540px;background:#fff;border:1px solid #dce4ed;border-radius:24px;padding:clamp(24px,6vw,48px);text-align:center;box-shadow:0 16px 50px #1720330d}.symbol{display:grid;place-items:center;width:68px;height:68px;margin:0 auto 24px;border-radius:50%;background:#eaf0f7;color:#40566f}.brand{font-size:12px;font-weight:700;letter-spacing:.12em;text-transform:uppercase;color:#53647b}h1{font-size:clamp(24px,5vw,30px);line-height:1.25;margin:16px 0}p{color:#526176}.instruction{border-top:1px solid #e2e8f0;padding-top:20px;font-size:14px}a{display:block;background:#253b53;color:white;text-decoration:none;border-radius:10px;padding:12px 16px;font-weight:600;margin:24px 0}a:focus-visible{outline:3px solid #527cb1;outline-offset:4px}footer{font-size:12px;color:#53647b}
    </style>
</head>
<body>
<main>
    <div class="symbol" aria-hidden="true"><svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg></div>
    <div class="brand">{{ config('branding.institution.name') ?: config('app.name', 'College360') }} · Examination Centre</div>
    <h1>Your examination is temporarily unavailable</h1>
    <p>We are unable to open your examination at this moment. Please notify your invigilator and wait for further instructions.</p>
    <p class="instruction">Please avoid repeated sign-in attempts. Return to the examination login only when instructed by your invigilator.</p>
    <a href="{{ route('take-exam') }}">Return to Examination Login</a>
    <footer><p>Error: 409 Conflict encountered</p>Examination Support · College360</footer>
</main>
</body>
</html>
