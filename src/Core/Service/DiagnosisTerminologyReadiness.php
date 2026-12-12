<?php

/**
 * Read-only readiness check for OpenEMR's native ICD-10-CM terminology.
 *
 * @author Alex Moir
 * @license GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Institutional\Core\Service;

final class DiagnosisTerminologyReadiness
{
    public const READY = 'ready';
    public const MISSING_TABLE = 'missing_table';
    public const NO_CODES = 'no_codes';
    public const DISABLED = 'disabled';
    public const MISCONFIGURED = 'misconfigured';
    public const UNAVAILABLE = 'unavailable';

    /**
     * The query callable returns rows and throws on a database error.
     * No imports, schema changes or configuration writes are performed.
     *
     * @param callable(string, array): array $query
     */
    public static function check(callable $query): string
    {
        try {
            foreach (['icd10_dx_order_code', 'code_types'] as $table) {
                if (!$query(
                    'SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ? LIMIT 1',
                    [$table]
                )) {
                    return self::MISSING_TABLE;
                }
            }

            // An existence check avoids counting the entire terminology table.
            if (!$query(
                "SELECT 1 FROM icd10_dx_order_code WHERE active = 1 AND valid_for_coding = '1' AND formatted_dx_code <> '' LIMIT 1",
                []
            )) {
                return self::NO_CODES;
            }

            $types = $query('SELECT ct_active, ct_diag, ct_external FROM code_types WHERE ct_key = ? LIMIT 1', ['ICD10']);
            if (!$types || (int)$types[0]['ct_active'] !== 1) {
                return self::DISABLED;
            }

            // OpenEMR's native external code type 1 is ICD10 Diagnosis.
            if ((int)$types[0]['ct_diag'] !== 1 || (int)$types[0]['ct_external'] !== 1) {
                return self::MISCONFIGURED;
            }

            return self::READY;
        } catch (\Throwable) {
            return self::UNAVAILABLE;
        }
    }
}
