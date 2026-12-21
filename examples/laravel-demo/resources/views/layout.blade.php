<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Sahmati demo</title>
    <style>
        :root { --ink: #1c2430; --muted: #5d6b7a; --line: #dde3ea; --accent: #0b6e4f; --warn: #a4462a; --bg: #f7f8fa; }
        * { box-sizing: border-box; }
        body { margin: 0; font: 15px/1.55 system-ui, -apple-system, "Segoe UI", sans-serif; color: var(--ink); background: var(--bg); }
        header { background: #fff; border-bottom: 1px solid var(--line); padding: 12px 24px; display: flex; flex-wrap: wrap; gap: 8px 20px; align-items: center; }
        header strong { font-size: 17px; }
        header a { color: var(--muted); text-decoration: none; }
        main { max-width: 860px; margin: 24px auto; padding: 0 16px; }
        .card { background: #fff; border: 1px solid var(--line); border-radius: 8px; padding: 18px 20px; margin-bottom: 16px; }
        h1 { font-size: 22px; margin: 0 0 12px; } h2 { font-size: 17px; margin: 0 0 10px; }
        label { display: block; margin: 8px 0 4px; font-weight: 600; font-size: 14px; }
        input[type=text], input[type=email], textarea, select { width: 100%; padding: 8px; border: 1px solid var(--line); border-radius: 6px; font: inherit; }
        button { background: var(--accent); color: #fff; border: 0; border-radius: 6px; padding: 7px 14px; font: inherit; cursor: pointer; }
        button.secondary { background: #fff; color: var(--ink); border: 1px solid var(--line); }
        button.danger { background: var(--warn); }
        table { width: 100%; border-collapse: collapse; font-size: 14px; }
        th, td { text-align: left; padding: 6px 8px; border-bottom: 1px solid var(--line); vertical-align: top; }
        .muted { color: var(--muted); font-size: 13px; }
        .pill { display: inline-block; padding: 1px 8px; border-radius: 10px; font-size: 12px; background: #eef1f4; }
        .ok { background: #e3f3ec; color: var(--accent); } .no { background: #f8e9e4; color: var(--warn); }
        .flash { padding: 10px 14px; border-radius: 6px; margin-bottom: 16px; background: #e3f3ec; }
        .flash.error { background: #f8e9e4; }
        .notice { background: #fbfcfd; border-left: 3px solid var(--accent); padding: 10px 14px; white-space: pre-line; font-size: 14px; }
        .row { display: flex; gap: 10px; align-items: center; flex-wrap: wrap; }
        form.inline { display: inline; }
    </style>
</head>
<body>
<header>
    <strong>Sahmati demo</strong>
    <a href="/">Sign up</a>
    <a href="/privacy">My privacy</a>
    <a href="/newsletter">Newsletter</a>
    <a href="/widgets">Widgets</a>
    <a href="/privacy-admin">Staff</a>
    <a href="/privacy/notice">Notice</a>
    <span class="muted" style="margin-left:auto">@auth Signed in as {{ auth()->user()->name }} @endauth</span>
</header>
<main>
    @yield('content')
    <p class="muted">Demo of <code>sahmati/laravel</code>. Not legal advice.</p>
</main>
@unless(request()->is('widgets'))
    <x-sahmati::banner />
@endunless
</body>
</html>
