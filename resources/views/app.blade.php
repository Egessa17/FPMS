<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#193b70">
    <meta name="referrer" content="no-referrer">
    <meta name="pfms-artifacts-enabled" content="{{ config('hosting.artifacts_enabled') ? 'true' : 'false' }}">
    <link rel="icon" type="image/png" href="{{ asset('pmc-logo.png') }}?v=1">
    <link rel="apple-touch-icon" href="{{ asset('pmc-logo.png') }}">
    <title>Palace Medical Centre | Financial Management</title>
    @viteReactRefresh
    @vite(['resources/css/app.css', 'resources/js/app.jsx'])
</head>
<body>
    <div id="root"></div>
    <noscript>Enable JavaScript to use Palace Financial Management System.</noscript>
</body>
</html>
