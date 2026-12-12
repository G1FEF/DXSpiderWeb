<?php

declare(strict_types=1);

return [
    'N0OBS' => [
        'configuration' => <<<'TEXT'
            Node        Callsigns
            N0OBS       (0 users)
            N1OBS       (2 users)
            N2DX
            N3DX
            N4DX
            N5DX        (7 users)
            TEXT,
        'version' => 'DXSpider v1.57 (build 540)',
        'links' => 'N3DX       CCCL',
        'webnodes' => <<<'TEXT'
            DXSPIDER-NODE-SOFTWARE 1
            N2DX DXSP 1.57 540
            N3DX AR-C 6.6 5499
            N4DX DXSP 1.57 540
            N5DX DXSP 1.57 540
            END DXSPIDER-NODE-SOFTWARE
            DXSPIDER-NODE-USERS 1
            N0OBS 5 1735689500
            N2DX 8 1735689500
            N3DX 20 1735680000
            N4DX 30 1735691000
            END DXSPIDER-NODE-USERS
            TEXT,
    ],
    'N1OBS' => [
        'configuration' => <<<'TEXT'
            Node        Callsigns
            N0OBS       (6 users)
            N1OBS       (2 users)
            N2DX
            N3DX
            TEXT,
        'version' => 'DXSpider v1.57 (build 541)',
        'links' => '',
        'webnodes' => <<<'TEXT'
            DXSPIDER-NODE-SOFTWARE 1
            N2DX DXSP 6.6 5499
            N3DX DXSP 1.57 541
            END DXSPIDER-NODE-SOFTWARE
            DXSPIDER-NODE-USERS 1
            N2DX 0 1735689550
            END DXSPIDER-NODE-USERS
            TEXT,
    ],
];
