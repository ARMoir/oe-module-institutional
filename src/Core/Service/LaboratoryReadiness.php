<?php

/**
 * Read-only readiness checks for the native OpenEMR laboratory catalog.
 *
 * @author Alex Moir
 * @license GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Institutional\Core\Service;

final class LaboratoryReadiness
{
    /**
     * Count native, site-wide laboratory configuration. A lab service address
     * book entry identifies a laboratory, not necessarily an internal one.
     * A legacy order without an order test type is accepted only when
     * explicitly associated with such a lab provider.
     *
     * @param callable(string, array): array $query
     * @return array{providers:int,orders:int,withResults:int}|null
     */
    public static function check(callable $query): ?array
    {
        try {
            $providers = $query(
                "SELECT COUNT(*) AS total FROM procedure_providers p
                 JOIN users u ON u.id = p.lab_director
                 WHERE p.active = 1 AND u.active = 1 AND u.abook_type = 'ord_lab'",
                []
            );
            $catalog = $query(
                "SELECT COUNT(*) AS total,
                        COALESCE(SUM(CASE WHEN EXISTS (
                            SELECT 1 FROM procedure_type r
                            WHERE r.parent = o.procedure_type_id
                              AND r.procedure_type = 'res' AND r.activity = 1
                              AND r.procedure_code <> ''
                              AND r.lab_id IN (0, o.lab_id)
                        ) THEN 1 ELSE 0 END), 0) AS with_results
                 FROM procedure_type o
                 JOIN procedure_providers p ON p.ppid = o.lab_id
                 JOIN users u ON u.id = p.lab_director
                 WHERE p.active = 1 AND u.active = 1 AND u.abook_type = 'ord_lab'
                   AND o.activity = 1 AND o.procedure_type = 'ord'
                   AND o.procedure_code <> ''
                   AND COALESCE(o.procedure_type_name, '') IN ('', 'laboratory_test')",
                []
            );
            return [
                'providers' => (int)$providers[0]['total'],
                'orders' => (int)$catalog[0]['total'],
                'withResults' => (int)$catalog[0]['with_results'],
            ];
        } catch (\Throwable) {
            return null;
        }
    }
}
