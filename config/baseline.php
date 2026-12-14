<?php

$production = env('APP_ENV', 'production') === 'production';
$path = base_path('.tg-release.json');

// Each Production release keeps its own identity through cache rebuilds and rollbacks.
if ($production && (file_exists($path) || is_link($path))) {
    $raw = !is_link($path) && is_file($path) ? @file_get_contents($path, false, null, 0, 1025) : false;
    $identity = is_string($raw) && strlen($raw) <= 1024 ? json_decode($raw, true, 4) : null;
    $revision = $identity['revision'] ?? null;
    // Neither permitted key nor either value contains a colon. Reject duplicate JSON keys.
    $valid = is_array($identity) && count($identity) === 2 && substr_count($raw, ':') === 2
        && ($identity['branch'] ?? null) === 'main'
        && is_string($revision) && preg_match('/\A(?!0{40})[a-f0-9]{40}\z/', $revision);

    return [
        'branch' => $valid ? 'main' : null,
        'revision' => $valid ? $revision : null,
        'preparation_id' => null,
    ];
}

return [
    'branch' => env('APP_BRANCH'),
    'revision' => env('APP_REVISION'),
    'preparation_id' => $production ? null : env('APP_PREPARATION_ID'),
];
