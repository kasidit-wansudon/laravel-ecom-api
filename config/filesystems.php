<?php

// The framework would serve this disk below /storage. This API has no files.

return [
    'disks' => [
        'local' => ['driver' => 'local', 'root' => storage_path('app/private'), 'serve' => false],
    ],
];
