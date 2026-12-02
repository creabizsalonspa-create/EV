<?php

namespace App\Services\Ocpi;

/** Platform connector names and their equivalent OCPI 2.2.1 standards. */
final class ConnectorStandards
{
    public const BY_PLATFORM_TYPE = [
        'CCS1' => 'IEC_62196_T1_COMBO',
        'CCS2' => 'IEC_62196_T2_COMBO',
        'Type1' => 'IEC_62196_T1',
        'Type2' => 'IEC_62196_T2',
        'CHAdeMO' => 'CHADEMO',
    ];
}
