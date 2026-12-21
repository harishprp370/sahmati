<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', 'Privacy') · {{ config('app.name') }}</title>
    <style>body{margin:0;background:#f7f8fa}</style>
</head>
<body>
    @yield('content')
</body>
</html>
