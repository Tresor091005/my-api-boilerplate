<?php

declare(strict_types=1);

return [
    'url' => env('FRONTEND_URL', 'http://localhost:28421'),
    // Where browsers reach Reverb; the app itself publishes through broadcasting.connections.reverb.
    'reverb' => [
        'host'   => env('VITE_REVERB_HOST'),
        'port'   => env('VITE_REVERB_PORT', 443),
        'scheme' => env('VITE_REVERB_SCHEME', 'https'),
    ],
    'organization_registration_path' => '/register/organization',
    'invitation_acceptance_path'     => '/accept-invitation',
];
