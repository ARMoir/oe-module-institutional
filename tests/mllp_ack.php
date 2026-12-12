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
    ["MSA|AA|OTHER\r", null, true],
    ["MSA|AA|\r", null, true],
    ["MSA|AA\r", null, true],
    ["MSA|AE|ABC\r", null, false],
    ["MSA|AR|\r", null, false],
    ["ERR|MSA|AA|ABC\r", null, false],
    ["MSA|AA|\r", '', false],
    ['', null, false],
];
foreach ($cases as [$ack, $expected, $accepted]) {
    if (MllpTransport::isAcknowledged($ack, $expected) !== $accepted) {
        throw new RuntimeException('Unexpected ACK classification');
    }
}
echo "PASS: strict and compatibility ACK modes preserve AA requirement\n";

$positiveCodes = ['AA', 'CA'];
foreach (['AA', 'CA', 'AE', 'AR', 'CE', 'CR', 'ZZ'] as $code) {
    foreach ([['AA'], ['CA'], $positiveCodes] as $allowed) {
        $expected = in_array($code, $allowed, true);
        if (MllpTransport::isAcknowledged("MSA|{$code}|ABC\r", 'ABC', $allowed) !== $expected ||
            MllpTransport::isAcknowledged("MSA|{$code}|OTHER\r", null, $allowed) !== $expected ||
            MllpTransport::isAcknowledged("MSA|{$code}|OTHER\r", 'ABC', $allowed)) {
            throw new RuntimeException('Unexpected ACK allowlist classification');
        }
    }
}
if (MllpTransport::isAcknowledged("MSA|CE|ABC\r", 'ABC', ['CE'])) {
    throw new RuntimeException('Negative ACK must not be accepted');
}
echo "PASS: configurable positive ACK allowlist and control ID modes\n";
