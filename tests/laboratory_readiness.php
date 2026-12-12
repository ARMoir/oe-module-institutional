<?php

/**
 * Laboratory readiness regression tests.
 *
 * @author Alex Moir
 * @license GNU General Public License 3
 */

declare(strict_types=1);

require_once __DIR__ . '/../src/Core/Service/LaboratoryReadiness.php';

use OpenEMR\Modules\Institutional\Core\Service\LaboratoryReadiness;

foreach ([[0,0,0], [1,0,0], [1,2,0], [1,2,1], [2,3,3]] as [$providers,$orders,$results]) {
    $calls = 0;
    $actual = LaboratoryReadiness::check(static function (string $sql, array $params) use (&$calls,$providers,$orders,$results): array {
        if ($params !== [] || !str_starts_with(trim($sql), 'SELECT')) {
            throw new RuntimeException('Readiness must only query native data');
        }
        if ($calls++ === 0) {
            return [['total' => (string)$providers]];
        }
        return [['total' => (string)$orders, 'with_results' => (string)$results]];
    });
    if ($calls !== 2 || $actual !== ['providers'=>$providers,'orders'=>$orders,'withResults'=>$results]) {
        throw new RuntimeException('Incorrect laboratory readiness counts');
    }
    echo "PASS: {$providers} providers, {$orders} orders, {$results} with discrete results\n";
}
if (LaboratoryReadiness::check(static function (): array {
    throw new RuntimeException('Simulated database failure');
}) !== null) {
    throw new RuntimeException('Database failure must be reported as unavailable');
}
echo "PASS: database failure is non-blocking\n";
