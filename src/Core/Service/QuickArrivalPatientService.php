<?php
/**
 * Exact public patient identifier lookup and confirmation for Quick Arrival.
 * @author Alex Moir
 * @license GNU General Public License 3
 */
declare(strict_types=1);

namespace OpenEMR\Modules\Institutional\Core\Service;

use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Session\SessionUtil;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Common\Session\Storage\ReadAndCloseNativeSessionStorage;

final class QuickArrivalPatientService
{
    private const KEY = 'oei_quick_arrival_confirmation';

    public function lookup(string $mrn, int $facilityId, ?int $userId): array
    {
        SessionUtil::unsetSession(self::KEY);
        (new NativeEncounterService())->checkPermission($userId);
        $patient = self::resolve($mrn);
        $token = bin2hex(random_bytes(32));
        SessionUtil::setSession(self::KEY, [
            'token'=>$token, 'facility'=>$facilityId, 'user'=>$userId,
            'expires'=>time()+300, 'patient'=>$patient
        ]);
        return ['patient'=>$patient,'token'=>$token];
    }

    public function consume(string $token, int $facilityId, ?int $userId): array
    {
        (new NativeEncounterService())->checkPermission($userId);
        $factory = SessionWrapperFactory::getInstance();
        $session = $factory->getActiveSession();
        $storage = $factory->getActiveStorage();
        $close = $storage instanceof ReadAndCloseNativeSessionStorage && $storage->isClosedByReadAndClose();
        if ($close) {
            $storage->reopenForWriting();
        }
        try {
            $record = $session->get(self::KEY);
            if (!is_array($record) || $token === '' ||
                !hash_equals($record['token'], $token) ||
                $record['facility'] !== $facilityId || $record['user'] !== $userId ||
                $record['expires'] < time()) {
                throw new \RuntimeException(xlt('Patient confirmation expired or invalid. Find the patient again.'));
            }
            $session->remove(self::KEY);
            return $record['patient'];
        } finally {
            if ($close) {
                $session->save();
            }
        }
    }

    // Use the database collation to detect ambiguous identifiers, then require
    // an exact string match. Never cast an MRN to a number or fall back to PID.
    public static function resolve(string $mrn, bool $lock = false): array
    {
        if ($mrn === '' || strlen($mrn) > 255 || trim($mrn) !== $mrn) {
            throw new \RuntimeException(xlt('Enter a valid exact MRN.'));
        }
        $rows = QueryUtils::fetchRecordsNoLog(
            'SELECT pid, pubpid, fname, lname, DOB, squad FROM patient_data WHERE pubpid = ? LIMIT 2'
            . ($lock ? ' FOR UPDATE' : ''), [$mrn]
        );
        if (count($rows) !== 1 || (string)$rows[0]['pubpid'] !== $mrn) {
            throw new \RuntimeException(xlt('No unique exact MRN match. Verify the identifier or use Episode Intake.'));
        }
        $row = $rows[0];
        if (!empty($row['squad']) && !AclMain::aclCheckCore('squads',(string)$row['squad'])) {
            throw new \RuntimeException(xlt('No accessible matching patient.'));
        }
        return [
            'pid'=>(int)$row['pid'],'pubpid'=>(string)$row['pubpid'],
            'fname'=>(string)$row['fname'],'lname'=>(string)$row['lname'],'DOB'=>(string)$row['DOB']
        ];
    }

    public static function verify(array $confirmed, int $pid): void
    {
        $current = self::resolve((string)$confirmed['pubpid'], true);
        if ($current !== $confirmed || $current['pid'] !== $pid) {
            throw new \RuntimeException(xlt('Patient identity changed. Find and confirm the patient again.'));
        }
    }
}
