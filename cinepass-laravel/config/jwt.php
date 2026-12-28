<?php

return [
    /*
    | JWT HS256 untuk API CinePass Laravel.
    | Secret disimpan di .env (JWT_SECRET); TTL default 12 jam.
    */
    'secret' => env('JWT_SECRET', 'cinepass-laravel-jwt-secret-ganti-di-prod'),
    'ttl' => (int) env('JWT_TTL', 43200),
];
