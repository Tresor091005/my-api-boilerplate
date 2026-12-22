<?php

declare(strict_types=1);

return [
    'fail_stalled' => [
        'completed'   => ':count runs failed: their job was lost.',
        'description' => 'Fail the imports and exports whose job was lost, so they can be resumed or purged.',
    ],
    'purge' => [
        'completed'   => 'Purged :imports imports and :exports exports.',
        'description' => 'Delete the files and rejected rows of old imports and exports.',
    ],
];
