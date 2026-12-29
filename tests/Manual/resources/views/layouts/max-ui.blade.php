<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }}</title>
    <link rel="stylesheet" href="{{ route('test-app.assets', ['asset' => 'app.css'], absolute: false) }}">
    <script defer src="https://st.max.ru/js/max-web-app.js"></script>
    <script type="module" src="{{ route('test-app.assets', ['asset' => $page . '.js'], absolute: false) }}"></script>
</head>
<body>
    <div id="manual-app" data-title="{{ $title }}"
        data-props="{{ json_encode($props ?? [], JSON_THROW_ON_ERROR) }}"></div>
</body>
</html>
