@extends('manual::layouts.max-ui', [
    'page' => 'tests',
    'title' => 'Тесты',
    'props' => [
        'csrfToken' => csrf_token(),
        'routes' => [
            'direct' => route('test-app.tests.direct', absolute: false),
            'middleware' => route('test-app.tests.middleware', absolute: false),
            'formRequest' => route('test-app.tests.form-request', absolute: false),
            'middlewareRequest' => route('test-app.tests.middleware-request', absolute: false),
            'middlewareMaxRequest' => route('test-app.tests.middleware-max-request', absolute: false),
            'defaultBot' => route('test-app.tests.default-bot', absolute: false),
            'phone' => route('test-app.tests.phone', absolute: false),
        ],
    ],
])
