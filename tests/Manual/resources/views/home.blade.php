@extends('manual::layouts.max-ui', [
    'page' => 'home',
    'title' => 'Тестовое мини-приложение',
    'props' => [
        'messagesUrl' => route('messages.index', absolute: false),
        'testsUrl' => route('test-app.tests', absolute: false),
    ],
])
