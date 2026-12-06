<?php

return [
    'artifacts_enabled' => env('HOSTED_ARTIFACTS_ENABLED', true),
    'revision' => env('RENDER_GIT_COMMIT', ''),
];
