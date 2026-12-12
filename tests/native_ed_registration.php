<?php

/**
 * Isolated regression checks for the shared ED registration path.
 * Run: php tests/native_ed_registration.php
 * Core services are doubles; database and real OpenEMR integration require
 * the separate acceptance tests in docs/ED_ENCOUNTER_VALIDATION.md.
 *
 * @author Alex Moir
 * @license GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Acl {
    final class AclMain
    {
        public static bool $allowForm = true;
        public static bool $allowSquad = true;
        public static function aclCheckForm(...$args): bool { return self::$allowForm; }
        public static function aclCheckCore(...$args): bool { return self::$allowSquad; }
    }
}

namespace OpenEMR\Common\Session {
    final class SessionWrapperFactory
    {
        public static function getInstance(): self { return new self(); }
        public function getActiveSession(): self { return $this; }
        public function get(string $key): mixed
        {
            return ['authUserID' => 9, 'authUser' => 'registrar', 'authProvider' => 'Default'][$key] ?? null;
        }
    }
}

namespace OpenEMR\Common\Uuid {
    final class UuidRegistry
    {
        public static function uuidToString(string $value): string { return $value; }
    }
}

namespace OpenEMR\Common\Database {
    final class QueryUtils
    {
        public static array $encounters = [];
        public static array $episodes = [];
        public static array $history = [];
        public static bool $failHistory = false;
        public static bool $facilityActive = true;
        public static bool $chartForm = true;
        public static bool $inTransaction = false;

        public static function inTransaction(callable $action): mixed
        {
            $before = [self::$encounters, self::$episodes, self::$history];
            self::$inTransaction = true;
            try {
                return $action();
            } catch (\Throwable $e) {
                [self::$encounters, self::$episodes, self::$history] = $before;
                throw $e;
            } finally {
                self::$inTransaction = false;
            }
        }

        public static function querySingleRow(string $sql, array $params = []): array
        {
            if (str_contains($sql, 'FROM patient_data')) {
                if (!self::$inTransaction || !str_contains($sql, 'FOR UPDATE')) {
                    throw new \LogicException('Patient row must be locked in transaction');
                }
                return $params[0] === 99 ? [] : ['pid' => $params[0], 'uuid' => 'patient-uuid', 'squad' => 'test'];
            }
            if (str_contains($sql, 'FROM oei_episode')) {
                foreach (self::$episodes as $episode) {
                    if ($episode[0] === $params[0] && $episode[2] === $params[1]) {
                        return ['id' => 1];
                    }
                }
                return [];
            }
            if (str_contains($sql, 'FROM facility')) {
                return self::$facilityActive ? ['id' => $params[0], 'name' => 'Test Facility', 'pos_code' => 23] : [];
            }
            if (str_contains($sql, 'openemr_postcalendar_categories')) {
                return ['pc_catid' => 5];
            }
            if (str_contains($sql, 'FROM users')) {
                return ['authorized' => 0];
            }
            if (str_contains($sql, 'FROM form_encounter')) {
                return self::$chartForm && isset(self::$encounters[$params[1]]) ? ['encounter' => $params[1]] : [];
            }
            throw new \LogicException('Unexpected query');
        }

        public static function sqlInsert(string $sql, array $params): int
        {
            if (!self::$inTransaction || !str_contains($sql, 'INSERT INTO oei_episode') ||
                !isset(self::$encounters[$params[1]])) {
                throw new \LogicException('Episode must reference native encounter within transaction');
            }
            self::$episodes[] = $params;
            return count(self::$episodes);
        }

        public static function sqlStatementThrowException(string $sql, array $params): void
        {
            if (!self::$inTransaction || !str_contains($sql, 'WAITING')) {
                throw new \LogicException('Initial status must be in transaction');
            }
            if (self::$failHistory) {
                throw new \RuntimeException('Synthetic history failure');
            }
            self::$history[] = $params;
        }
    }
}

namespace OpenEMR\Services {
    use OpenEMR\Common\Database\QueryUtils;

    class EncounterService
    {
        public function insertEncounter(string $uuid, array $data): object
        {
            if (!QueryUtils::$inTransaction || $data['class_code'] !== 'EMER' ||
                $data['provider_id'] !== 0 || $data['user'] !== 'registrar') {
                throw new \LogicException('Unexpected encounter data');
            }
            $eid = 100 + count(QueryUtils::$encounters);
            QueryUtils::$encounters[$eid] = $data;
            return new class ($eid) {
                public function __construct(private int $eid) {}
                public function isValid(): bool { return true; }
                public function hasInternalErrors(): bool { return false; }
                public function hasData(): bool { return true; }
                public function getFirstDataResult(): array { return ['id' => 500, 'encounter' => $this->eid]; }
            };
        }
    }
}

namespace {
    use OpenEMR\Common\Acl\AclMain;
    use OpenEMR\Common\Database\QueryUtils;
    use OpenEMR\Modules\Institutional\Core\Repository\EpisodeRepository;
    use OpenEMR\Modules\Institutional\Shared\Submodule\Intake\Repository\EpisodeIntakeRepository;

    if (PHP_SAPI !== 'cli') {
        http_response_code(404);
        exit;
    }

    function xlt(string $value): string { return $value; }

    require __DIR__ . '/../src/Core/Service/NativeEncounterService.php';
    require __DIR__ . '/../src/Core/Repository/EpisodeRepository.php';
    require __DIR__ . '/../src/Shared/Submodule/Intake/Repository/EpisodeIntakeRepository.php';

    function check(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new \LogicException($message);
        }
        echo "PASS: $message\n";
    }

    function reject(callable $action, string $message): void
    {
        $before = [QueryUtils::$encounters, QueryUtils::$episodes, QueryUtils::$history];
        try {
            $action();
        } catch (\RuntimeException $e) {
            check($before === [QueryUtils::$encounters, QueryUtils::$episodes, QueryUtils::$history], $message);
            return;
        }
        throw new \LogicException('Expected rejection: ' . $message);
    }

    $episodes = new EpisodeRepository();
    $intake = new EpisodeIntakeRepository($episodes);
    check($episodes->createArrival(1, 3, 'Test reason', 3, 9) === 1, 'Quick Arrival succeeds');
    check(QueryUtils::$episodes[0][1] === 100, 'Episode stores encounter number, not native row ID');
    check($intake->create(2, 3, 'EMS', 2, 'Test reason', 'Test note', 9) === 2, 'Episode Intake succeeds');
    check(QueryUtils::$episodes[1][1] === 101 && QueryUtils::$episodes[1][6] === 'EMS' &&
        QueryUtils::$episodes[1][7] === 'Test note', 'Intake fields and native link retained');
    reject(fn() => $intake->create(1, 3, 'EMS', 2, null, null, 9), 'Duplicate arrival does not create a second encounter');
    reject(fn() => $episodes->createArrival(99, 3, null, null, 9), 'Unknown patient rejected');
    reject(fn() => $episodes->createArrival(3, 3, null, null, 8), 'Wrong session user rejected');
    AclMain::$allowForm = false;
    reject(fn() => $episodes->createArrival(3, 3, null, null, 9), 'Form ACL enforced');
    AclMain::$allowForm = true;
    AclMain::$allowSquad = false;
    reject(fn() => $episodes->createArrival(3, 3, null, null, 9), 'Patient squad ACL enforced');
    AclMain::$allowSquad = true;
    QueryUtils::$facilityActive = false;
    reject(fn() => $episodes->createArrival(3, 3, null, null, 9), 'Inactive facility rejected');
    QueryUtils::$facilityActive = true;
    QueryUtils::$chartForm = false;
    reject(fn() => $episodes->createArrival(3, 3, null, null, 9), 'Missing chart form rolls back native encounter');
    QueryUtils::$chartForm = true;
    QueryUtils::$failHistory = true;
    reject(fn() => $episodes->createArrival(3, 3, null, null, 9), 'History failure rolls back both encounter and episode');
}
