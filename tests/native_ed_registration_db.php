<?php

/**
 * MariaDB integration regression for ED registration. Uses real module
 * table definitions and SQL transactions, with a minimal core service fixture.
 * Requires a fresh disposable database; never run against a clinical database.
 *
 * @author Alex Moir
 * @license GNU General Public License 3
 */
declare(strict_types=1);

namespace OpenEMR\Common\Acl {
    final class AclMain
    {
        public static function aclCheckForm(...$args): bool { return true; }
        public static function aclCheckCore(...$args): bool { return true; }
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
        public static \PDO $db;
        public static function inTransaction(callable $action): mixed
        {
            self::$db->beginTransaction();
            try {
                $result = $action();
                self::$db->commit();
                return $result;
            } catch (\Throwable $e) {
                if (self::$db->inTransaction()) {
                    self::$db->rollBack();
                }
                throw $e;
            }
        }
        public static function sqlStatementThrowException(string $sql, array $params = []): \PDOStatement
        {
            $stmt = self::$db->prepare($sql);
            $stmt->execute($params);
            return $stmt;
        }
        public static function querySingleRow(string $sql, array $params = []): array
        {
            return self::sqlStatementThrowException($sql, $params)->fetch(\PDO::FETCH_ASSOC) ?: [];
        }
        public static function sqlInsert(string $sql, array $params = []): int
        {
            self::sqlStatementThrowException($sql, $params);
            return (int)self::$db->lastInsertId();
        }
    }
}
namespace OpenEMR\Services {
    use OpenEMR\Common\Database\QueryUtils;

    final class EncounterService
    {
        public function insertEncounter(string $uuid, array $data): object
        {
            if (!QueryUtils::$db->inTransaction()) {
                throw new \LogicException('Native encounter creation outside transaction');
            }
            $patient = QueryUtils::querySingleRow('SELECT pid FROM patient_data WHERE uuid = ?', [$uuid]);
            $pid = (int)$patient['pid'];
            $eid = (int)QueryUtils::querySingleRow('SELECT COALESCE(MAX(encounter), 1000) + 1 AS eid FROM form_encounter')['eid'];
            $id = QueryUtils::sqlInsert('INSERT INTO form_encounter (pid, encounter, facility_id, class_code, reason) VALUES (?, ?, ?, ?, ?)',
                [$pid, $eid, $data['facility_id'], $data['class_code'], $data['reason']]);
            QueryUtils::sqlInsert("INSERT INTO forms (pid, encounter, form_id, formdir) VALUES (?, ?, ?, 'newpatient')", [$pid, $eid, $id]);
            // Allow a competing worker to reach the patient lock.
            usleep(150000);
            return new class ($eid) {
                public function __construct(private int $eid) {}
                public function isValid(): bool { return true; }
                public function hasInternalErrors(): bool { return false; }
                public function hasData(): bool { return true; }
                public function getFirstDataResult(): array { return ['encounter' => $this->eid]; }
            };
        }
    }
}
namespace {
    use OpenEMR\Common\Database\QueryUtils;
    use OpenEMR\Modules\Institutional\Core\Repository\EpisodeRepository;
    use OpenEMR\Modules\Institutional\Shared\Submodule\Intake\Repository\EpisodeIntakeRepository;

    if (PHP_SAPI !== 'cli') {
        http_response_code(404);
        exit;
    }
    function xlt(string $value): string { return $value; }
    function sqlStatement(string $sql, array $params = []): \PDOStatement { return QueryUtils::sqlStatementThrowException($sql, $params); }
    function sqlQuery(string $sql, array $params = []): array { return QueryUtils::querySingleRow($sql, $params); }
    function check(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new \LogicException($message);
        }
        echo "PASS: $message\n";
    }
    function countRows(string $table): int
    {
        return (int)QueryUtils::$db->query("SELECT COUNT(*) FROM " . $table)->fetchColumn();
    }
    function counts(): array
    {
        return array_map('countRows', ['form_encounter', 'forms', 'oei_episode', 'oei_episode_status_history']);
    }

    require __DIR__ . '/../src/Core/Service/NativeEncounterService.php';
    require __DIR__ . '/../src/Core/Repository/EpisodeRepository.php';
    require __DIR__ . '/../src/Shared/Submodule/Intake/Repository/EpisodeIntakeRepository.php';

    $dsn = getenv('INSTITUTIONAL_TEST_DB_DSN');
    if (!$dsn || !str_ends_with($dsn, 'dbname=institutional_ci')) {
        throw new \RuntimeException('Explicit disposable institutional_ci database required');
    }
    QueryUtils::$db = new \PDO($dsn, getenv('INSTITUTIONAL_TEST_DB_USER') ?: 'institutional_ci',
        getenv('INSTITUTIONAL_TEST_DB_PASSWORD') ?: '', [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    $db = QueryUtils::$db;
    $episodes = new EpisodeRepository();
    $intake = new EpisodeIntakeRepository($episodes);
    if (($argv[1] ?? '') === 'worker') {
        try {
            $episodes->createArrival(3, 3, 'Concurrent registration', 3, 9);
            exit(0);
        } catch (\RuntimeException $e) {
            if (str_contains($e->getMessage(), 'already exists')) {
                exit(10);
            }
            throw $e;
        }
    }
    if ($db->query('SHOW TABLES')->fetchColumn() !== false) {
        throw new \RuntimeException('Refusing to use a nonempty test database');
    }
    $schema = file_get_contents(__DIR__ . '/../table.sql');
    foreach (['oei_episode', 'oei_episode_status_history'] as $table) {
        if (!preg_match('/CREATE TABLE IF NOT EXISTS `' . $table . '`\\s*\\(.*?;/s', $schema, $match)) {
            throw new \RuntimeException('Missing module table: ' . $table);
        }
        $db->exec($match[0]);
    }
    foreach ([
        "CREATE TABLE patient_data (pid BIGINT PRIMARY KEY, uuid VARCHAR(64) NOT NULL, squad VARCHAR(32)) ENGINE=InnoDB",
        "CREATE TABLE facility (id INT PRIMARY KEY, name VARCHAR(255), pos_code INT, inactive TINYINT) ENGINE=InnoDB",
        "CREATE TABLE users (id INT PRIMARY KEY, active TINYINT, authorized TINYINT) ENGINE=InnoDB",
        "CREATE TABLE openemr_postcalendar_categories (pc_catid INT PRIMARY KEY, pc_constant_id VARCHAR(64), pc_active TINYINT) ENGINE=InnoDB",
        "CREATE TABLE form_encounter (id BIGINT AUTO_INCREMENT PRIMARY KEY, pid BIGINT, encounter BIGINT UNIQUE, facility_id INT, class_code VARCHAR(10), reason TEXT) ENGINE=InnoDB",
        "CREATE TABLE forms (id BIGINT AUTO_INCREMENT PRIMARY KEY, pid BIGINT, encounter BIGINT, form_id BIGINT, formdir VARCHAR(32), deleted TINYINT DEFAULT 0) ENGINE=InnoDB",
        "INSERT INTO patient_data VALUES (1,'p1',''),(2,'p2',''),(3,'p3',''),(4,'p4','')",
        "INSERT INTO facility VALUES (3,'Test facility',23,0)",
        "INSERT INTO users VALUES (9,1,0)",
        "INSERT INTO openemr_postcalendar_categories VALUES (5,'office_visit',1)",
    ] as $sql) {
        $db->exec($sql);
    }
    $first = $episodes->createArrival(1, 3, 'Quick arrival', 3, 9);
    $second = $intake->create(2, 3, 'EMS', 2, 'Intake', 'Triage note', 9);
    check(counts() === [2,2,2,2], 'Both registration paths write one encounter, form, episode and history each');
    $row = sqlQuery("SELECT e.eid, fe.id AS native_id, fe.class_code, e.arrival_mode, e.triage_note
        FROM oei_episode e JOIN form_encounter fe ON fe.pid=e.pid AND fe.encounter=e.eid
        JOIN forms f ON f.pid=e.pid AND f.encounter=e.eid AND f.form_id=fe.id
        WHERE e.id=?", [$second]);
    check((int)$row['eid'] !== (int)$row['native_id'] && $row['class_code'] === 'EMER' &&
        $row['arrival_mode'] === 'EMS' && $row['triage_note'] === 'Triage note', 'Real join uses encounter number and retains intake fields');
    $eid = (int)sqlQuery('SELECT eid FROM oei_episode WHERE id=?', [$first])['eid'];
    $episodes->setType($first, 'OBS', '2026-01-01 12:00:00');
    check((int)sqlQuery('SELECT eid FROM oei_episode WHERE id=?', [$first])['eid'] === $eid, 'Observation transition preserves encounter link');
    $db->exec("CREATE TRIGGER reject_test_history BEFORE INSERT ON oei_episode_status_history
        FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Forced history failure'");
    try {
        $episodes->createArrival(4, 3, 'Rollback test', 3, 9);
        throw new \LogicException('Expected history failure');
    } catch (\PDOException $e) {
        check(counts() === [2,2,2,2], 'Real MariaDB rollback removes partial native and institutional records');
    } finally {
        $db->exec('DROP TRIGGER reject_test_history');
    }
    $workers = [];
    for ($i = 0; $i < 2; $i++) {
        $process = proc_open([PHP_BINARY, __FILE__, 'worker'], [0=>['pipe','r'], 1=>['pipe','w'], 2=>['pipe','w']], $pipes);
        if (!is_resource($process)) {
            throw new \RuntimeException('Could not start concurrent worker');
        }
        fclose($pipes[0]);
        $workers[] = [$process, $pipes];
    }
    $codes = [];
    foreach ($workers as [$process, $pipes]) {
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);
        if (!in_array($code, [0,10], true)) {
            throw new \RuntimeException('Worker failed: ' . $output);
        }
        $codes[] = $code;
    }
    sort($codes);
    check($codes === [0,10] && counts() === [3,3,3,3], 'Concurrent registration allows exactly one committed encounter and episode');
    $episodes->closeWithDisposition($first, 'HOME', '2026-01-01 13:00:00');
    $later = $episodes->createArrival(1, 3, 'Later visit', 3, 9);
    check((int)sqlQuery('SELECT eid FROM oei_episode WHERE id=?', [$later])['eid'] !== $eid &&
        counts() === [4,4,4,4], 'A subsequent visit after closure creates a distinct encounter');
}
