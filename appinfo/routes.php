<?php

declare(strict_types=1);

return [
    'routes' => [
        ['name' => 'page#index',    'url' => '/',              'verb' => 'GET'],

        ['name' => 'api#enqueue',   'url' => '/api/jobs',      'verb' => 'POST'],
        ['name' => 'api#getJobs',   'url' => '/api/jobs',      'verb' => 'GET'],
        ['name' => 'api#getJob',    'url' => '/api/jobs/{id}', 'verb' => 'GET'],
        ['name' => 'api#cancel',    'url' => '/api/jobs/{id}', 'verb' => 'DELETE'],
        ['name' => 'api#clearDone', 'url' => '/api/jobs',      'verb' => 'DELETE'],
        ['name' => 'api#browse',    'url' => '/api/browse',    'verb' => 'GET'],
    ],
];
