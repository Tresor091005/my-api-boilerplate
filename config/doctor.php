<?php

declare(strict_types=1);

use Laravel\Doctor\Diagnostics\QueueConnectionIsAsynchronous;
use Laravel\Doctor\Diagnostics\ScheduledTasksRequireScheduler;

return [

    /*
    |--------------------------------------------------------------------------
    | Diagnostic Selection
    |--------------------------------------------------------------------------
    |
    | These selectors use the same syntax as the --only and --except command
    | options: diagnostic class names, groups, Composer packages, or package
    | wildcards. Leave them empty to run every registered diagnostic.
    |
    */

    'only' => [
        // 'laravel/doctor',
        // 'vendor/*',
        // 'security',
    ],

    'except' => [
        QueueConnectionIsAsynchronous::class,
        ScheduledTasksRequireScheduler::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Environment Modes
    |--------------------------------------------------------------------------
    |
    | Group Laravel environment names by the Doctor mode whose expectations
    | should apply. Any environment not listed here is treated as
    | production, the strictest mode.
    |
    */

    'environments' => [
        'local'      => ['local', 'testing'],
        'production' => ['production', 'staging'],
    ],

];
