<?php

declare(strict_types=1);

return [
    // Use a dedicated read-only login, distinct from any operator or peer link.
    'login' => 'G1FEF-89',
    'observers' => [
        'G1FEF-2' => [
            'host' => 'dxc.hamserve.uk', 'port' => 7300,
            // 'collect_node_versions' => true, // Enable show/webnodes for versions and advertised user counts.
        ],
        // 'OTHER-NODE-CALL' => ['host' => 'cluster.example.net', 'port' => 7300, 'login' => 'YOUR-CALL-90', 'collect_node_versions' => true],
    ],
    // Optional direct DXSpider user endpoints, keyed by the node callsign.
    // Probes run when an observer misses the route. Enable collect_version or collect_users to fill gaps for visible nodes.
    'direct_checks' => [
        // 'OTHER-NODE-CALL' => ['host' => 'cluster.example.net', 'port' => 7300, 'collect_version' => true, 'collect_users' => true],
    ],
    // Operator-confirmed software by exact callsign. Null ignores a bundled reference for that callsign.
    'software_overrides' => [
        // 'OTHER-NODE-CALL' => 'GOCL',
    ],
    // Set the DXWeb URL and use a dedicated login in the private network-config.php.
    'live_spots' => [
        'title' => '', // Optional public label before the source node callsign.
        'callsign' => 'G1FEF-2', 'websocket_url' => '', 'login' => 'G1FEF-98', 'password' => '',
    ],
    'retention_days' => 30,
];
