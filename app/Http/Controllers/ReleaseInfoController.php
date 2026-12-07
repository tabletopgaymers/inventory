<?php

namespace App\Http\Controllers;

use App\Support\ReleaseMetadata;
use Illuminate\Http\JsonResponse;

class ReleaseInfoController
{
    /**
     * Report the running checkout using the same release metadata as the footer.
     */
    public function __invoke(ReleaseMetadata $metadata): JsonResponse
    {
        $release = $metadata->current();
        $branch = trim($release['branch']);
        $commit = strtolower(trim($release['revision']));

        if ($branch === '' || ! preg_match('/\A(?:[0-9a-f]{40}|[0-9a-f]{64})\z/', $commit)) {
            return response()->json(['error' => 'release_info_unavailable'], 503)
                ->header('Cache-Control', 'no-store');
        }

        $environment = app()->environment();

        return response()->json([
            'schema_version' => 1,
            'app' => 'inventory',
            'environment' => $environment === 'staging' ? 'stage' : $environment,
            'branch' => $branch,
            'commit' => $commit,
        ])->header('Cache-Control', 'no-store');
    }
}
