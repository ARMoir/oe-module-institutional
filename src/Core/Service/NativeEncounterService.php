<?php

/**
 * Native OpenEMR encounter creation for institutional ED registration.
 *
 * @package Institutional
 * @author Alex Moir
 * @license GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Institutional\Core\Service;

use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\Services\EncounterService;

/**
 * Use the same core service as the native New Encounter form. The caller owns
 * the transaction and the patient row lock; do not set the active chart session.
 */
final class NativeEncounterService
{
    public function checkPermission(?int $userId): void
    {
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        if (!$userId || (int)$session->get('authUserID') !== $userId) {
            throw new \RuntimeException(xlt('An active user session is required.'));
        }
        if (!AclMain::aclCheckForm('newpatient', '', ['write', 'addonly'])) {
            throw new \RuntimeException(xlt('New encounters not authorized.'));
        }
    }

    public function create(
        EncounterService $encounters, array $patient, int $facilityId, string $now,
        ?string $chiefComplaint, int $userId
    ): int {
        $squad = (string)($patient['squad'] ?? '');
        if ($squad !== '' && !AclMain::aclCheckCore('squads', $squad)) {
            throw new \RuntimeException(xlt('New encounters not authorized.'));
        }
        $facility = QueryUtils::querySingleRow(
            'SELECT id, name, pos_code FROM facility WHERE id = ? AND inactive = 0',
            [$facilityId]
        );
        if (!$facility) {
            throw new \RuntimeException(xlt('Select an active facility.'));
        }
        // The core default encounter category is Office Visit. Use its stable
        // constant, not a hard-coded numeric ID. EMER is the clinical class.
        $category = QueryUtils::querySingleRow(
            "SELECT pc_catid FROM openemr_postcalendar_categories WHERE pc_constant_id = 'office_visit' AND pc_active = 1"
        );
        if (!$category) {
            throw new \RuntimeException(xlt('The default encounter category is not configured.'));
        }
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $user = QueryUtils::querySingleRow('SELECT authorized FROM users WHERE id = ? AND active = 1', [$userId]);
        if (!$user || !$session->get('authUser') || !$session->get('authProvider')) {
            throw new \RuntimeException(xlt('An active user session is required.'));
        }
        // Registration is not a provider assignment. Only use the core
        // logged-in provider default for users authorized as providers.
        $provider = !empty($user['authorized']) ? $userId : 0;
        $result = $encounters->insertEncounter(UuidRegistry::uuidToString($patient['uuid']), [
            'date' => $now,
            'reason' => $chiefComplaint ?? '',
            'facility_id' => $facilityId,
            'facility' => $facility['name'],
            'pc_catid' => (int)$category['pc_catid'],
            'class_code' => 'EMER',
            'pos_code' => $facility['pos_code'],
            'provider_id' => $provider,
            'user' => $session->get('authUser'),
            'group' => $session->get('authProvider'),
        ]);
        if (!$result->isValid() || $result->hasInternalErrors() || !$result->hasData()) {
            throw new \RuntimeException(xlt('Unable to create the native encounter.'));
        }
        $record = $result->getFirstDataResult();
        $eid = (int)($record['encounter'] ?? $record['eid'] ?? 0);
        // Verify both the native encounter and its undeleted chart form.
        if ($eid <= 0 || !QueryUtils::querySingleRow(
            "SELECT e.encounter FROM form_encounter e JOIN forms f
              ON f.pid = e.pid AND f.encounter = e.encounter AND f.form_id = e.id
             WHERE e.pid = ? AND e.encounter = ? AND e.facility_id = ?
               AND f.formdir = 'newpatient' AND f.deleted = 0 LIMIT 1",
            [(int)$patient['pid'], $eid, $facilityId]
        )) {
            throw new \RuntimeException(xlt('Unable to verify the native encounter.'));
        }
        return $eid;
    }
}
