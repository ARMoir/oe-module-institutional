<?php
/** @author Alex Moir */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}
require_once __DIR__ . '/../src/Operations/Submodule/Hl7Adt/Transport/MllpTransport.php';

use OpenEMR\Modules\Institutional\Operations\Submodule\Hl7Adt\Transport\MllpTransport;

$cases = [
    ["MSH|^~\\&\rMSA|AA|ABC\r", 'ABC', true],
    ["MSA|AA|ABC", 'ABC', true],
    ["MSA|AA|OTHER\r", 'ABC', false],
    ["MSA|AA|ABC2\r", 'ABC', false],
    ["MSA|AE|ABC\r", 'ABC', false],
    ["MSA|AR|ABC\r", 'ABC', false],
    ["MSA|AA|\r", 'ABC', false],
    ["ERR|MSA|AA|ABC\r", 'ABC', false],
    ['', 'ABC', false],
];
foreach ($cases as [$ack, $expected, $accepted]) {
    if (MllpTransport::isAcknowledged($ack, $expected) !== $accepted) {
        throw new RuntimeException('Unexpected ACK classification');
    }
}
echo "PASS: ACK acceptance requires exact matching control ID and AA status\n";
