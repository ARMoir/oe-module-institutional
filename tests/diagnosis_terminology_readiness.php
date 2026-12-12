<?php

/**
 * ICD-10-CM onboarding readiness regression tests.
 *
 * @author Alex Moir
 * @license GNU General Public License 3
 */

declare(strict_types=1);

require_once __DIR__ . '/../src/Core/Service/DiagnosisTerminologyReadiness.php';

use OpenEMR\Modules\Institutional\Core\Service\DiagnosisTerminologyReadiness as Readiness;

$present = [[1]];
$enabled = [['ct_active' => '1', 'ct_diag' => '1', 'ct_external' => '1']];
$cases = [
    'missing diagnosis table' => [Readiness::MISSING_TABLE, [[]]],
    'missing code types table' => [Readiness::MISSING_TABLE, [$present, []]],
    'no active codable diagnoses' => [Readiness::NO_CODES, [$present, $present, []]],
    'missing code type' => [Readiness::DISABLED, [$present, $present, $present, []]],
    'disabled code type' => [Readiness::DISABLED, [$present, $present, $present, [['ct_active' => 0, 'ct_diag' => 1, 'ct_external' => 1]]]],
    'local code type' => [Readiness::MISCONFIGURED, [$present, $present, $present, [['ct_active' => 1, 'ct_diag' => 1, 'ct_external' => 0]]]],
    'not a diagnosis type' => [Readiness::MISCONFIGURED, [$present, $present, $present, [['ct_active' => 1, 'ct_diag' => 0, 'ct_external' => 1]]]],
    'configured terminology' => [Readiness::READY, [$present, $present, $present, $enabled]],
];

$expectedQueries = [
    ['SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ? LIMIT 1', ['icd10_dx_order_code']],
    ['SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ? LIMIT 1', ['code_types']],
    ["SELECT 1 FROM icd10_dx_order_code WHERE active = 1 AND valid_for_coding = '1' AND formatted_dx_code <> '' LIMIT 1", []],
    ['SELECT ct_active, ct_diag, ct_external FROM code_types WHERE ct_key = ? LIMIT 1', ['ICD10']],
];

foreach ($cases as $label => [$expected, $responses]) {
    $calls = 0;
    $unexpected = false;
    $actual = Readiness::check(static function (string $sql, array $params) use (&$calls, &$unexpected, $responses, $expectedQueries): array {
        $index = $calls++;
        if (($expectedQueries[$index] ?? null) !== [$sql, $params] || !array_key_exists($index, $responses)) {
            $unexpected = true;
            throw new RuntimeException('Unexpected query');
        }
        return $responses[$index];
    });
    if ($actual !== $expected || $unexpected || $calls !== count($responses)) {
        throw new RuntimeException("Failed: {$label}; expected {$expected}, got {$actual}");
    }
    echo "PASS: {$label}\n";
}

foreach ([0, 1, 2, 3] as $failureIndex) {
    $calls = 0;
    $actual = Readiness::check(static function (string $sql, array $params) use (&$calls, $failureIndex, $present): array {
        if ($calls++ === $failureIndex) {
            throw new RuntimeException('Simulated database failure');
        }
        return $present;
    });
    if ($actual !== Readiness::UNAVAILABLE || $calls !== $failureIndex + 1) {
        throw new RuntimeException('Database failure did not produce an unavailable result');
    }
}
echo "PASS: database errors are non-blocking\n";
