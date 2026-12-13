<?php
declare(strict_types=1);

require_once __DIR__ . '/phasec_migration_authorization.php';

function flexibleSchedulingDdl(): array {
    return [
        'worker_schedule_exceptions' => <<<'SQL'
CREATE TABLE IF NOT EXISTS worker_schedule_exceptions (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  worker_id INT NOT NULL,
  unavailable_from DATETIME NOT NULL,
  unavailable_until DATETIME NOT NULL,
  reason VARCHAR(200) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_worker_schedule_exception_interval (worker_id, unavailable_from, unavailable_until),
  CONSTRAINT fk_worker_schedule_exception_profile FOREIGN KEY (worker_id) REFERENCES worker_profiles (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL,
        'booking_scheduling_preferences' => <<<'SQL'
CREATE TABLE IF NOT EXISTS booking_scheduling_preferences (
  booking_id INT NOT NULL,
  scheduling_mode ENUM('specific','preferred_period','next_available','urgent') NOT NULL,
  preferred_date DATE NULL,
  preferred_period ENUM('morning','afternoon','anytime','evening') NULL,
  requested_at DATETIME NULL,
  selected_suggestion_at DATETIME NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (booking_id),
  CONSTRAINT fk_booking_schedule_preference_booking FOREIGN KEY (booking_id) REFERENCES bookings (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL,
    ];
}

function flexibleSchedulingColumnsMatch(PDO $pdo, string $table, array $expected): bool {
    $q = $pdo->prepare("SELECT COLUMN_NAME,LOWER(COLUMN_TYPE) AS column_type,IS_NULLABLE,EXTRA
        FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?");
    $q->execute([$table]);
    $actual = [];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $actual[(string)$row['COLUMN_NAME']] = [
            (string)$row['column_type'],
            (string)$row['IS_NULLABLE'],
            strtolower((string)$row['EXTRA']),
        ];
    }
    foreach ($expected as $name => $definition) {
        if (($actual[$name] ?? null) !== $definition) {
            return false;
        }
    }
    return true;
}

function flexibleSchedulingIndexMatches(PDO $pdo, string $table, string $index, bool $unique, array $columns): bool {
    $q = $pdo->prepare("SELECT COLUMN_NAME,NON_UNIQUE FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND INDEX_NAME=? ORDER BY SEQ_IN_INDEX");
    $q->execute([$table, $index]);
    $rows = $q->fetchAll(PDO::FETCH_ASSOC);
    if (array_column($rows, 'COLUMN_NAME') !== $columns || $rows === []) {
        return false;
    }
    foreach ($rows as $row) {
        if ((int)$row['NON_UNIQUE'] !== ($unique ? 0 : 1)) {
            return false;
        }
    }
    return true;
}

function flexibleSchedulingForeignKeyMatches(PDO $pdo, string $table, string $constraint, string $column, string $referencedTable, string $referencedColumn): bool {
    $q = $pdo->prepare("SELECT kcu.COLUMN_NAME,kcu.REFERENCED_TABLE_NAME,kcu.REFERENCED_COLUMN_NAME,rc.DELETE_RULE
        FROM information_schema.KEY_COLUMN_USAGE kcu
        JOIN information_schema.REFERENTIAL_CONSTRAINTS rc
          ON rc.CONSTRAINT_SCHEMA=kcu.CONSTRAINT_SCHEMA AND rc.CONSTRAINT_NAME=kcu.CONSTRAINT_NAME
        WHERE kcu.TABLE_SCHEMA=DATABASE() AND kcu.TABLE_NAME=? AND kcu.CONSTRAINT_NAME=?
          AND kcu.REFERENCED_TABLE_NAME IS NOT NULL");
    $q->execute([$table, $constraint]);
    $row = $q->fetch(PDO::FETCH_ASSOC);
    return $row !== false
        && $row['COLUMN_NAME'] === $column
        && $row['REFERENCED_TABLE_NAME'] === $referencedTable
        && $row['REFERENCED_COLUMN_NAME'] === $referencedColumn
        && strtoupper((string)$row['DELETE_RULE']) === 'CASCADE';
}

function flexibleSchedulingSchemaMatches(PDO $pdo): bool {
    return flexibleSchedulingColumnsMatch($pdo, 'bookings', [
            'reschedule_requested_by' => ["enum('customer','worker')", 'YES', ''],
        ])
        && flexibleSchedulingColumnsMatch($pdo, 'worker_schedule_exceptions', [
            'id' => ['bigint(20) unsigned', 'NO', 'auto_increment'],
            'worker_id' => ['int(11)', 'NO', ''],
            'unavailable_from' => ['datetime', 'NO', ''],
            'unavailable_until' => ['datetime', 'NO', ''],
            'reason' => ['varchar(200)', 'NO', ''],
            'created_at' => ['timestamp', 'NO', ''],
        ])
        && flexibleSchedulingColumnsMatch($pdo, 'booking_scheduling_preferences', [
            'booking_id' => ['int(11)', 'NO', ''],
            'scheduling_mode' => ["enum('specific','preferred_period','next_available','urgent')", 'NO', ''],
            'preferred_date' => ['date', 'YES', ''],
            'preferred_period' => ["enum('morning','afternoon','anytime','evening')", 'YES', ''],
            'requested_at' => ['datetime', 'YES', ''],
            'selected_suggestion_at' => ['datetime', 'NO', ''],
            'created_at' => ['timestamp', 'NO', ''],
        ])
        && flexibleSchedulingIndexMatches($pdo, 'worker_schedule_exceptions', 'PRIMARY', true, ['id'])
        && flexibleSchedulingIndexMatches($pdo, 'worker_schedule_exceptions', 'idx_worker_schedule_exception_interval', false, ['worker_id', 'unavailable_from', 'unavailable_until'])
        && flexibleSchedulingIndexMatches($pdo, 'booking_scheduling_preferences', 'PRIMARY', true, ['booking_id'])
        && flexibleSchedulingForeignKeyMatches($pdo, 'worker_schedule_exceptions', 'fk_worker_schedule_exception_profile', 'worker_id', 'worker_profiles', 'id')
        && flexibleSchedulingForeignKeyMatches($pdo, 'booking_scheduling_preferences', 'fk_booking_schedule_preference_booking', 'booking_id', 'bookings', 'id');
}

function flexibleSchedulingRequirePrerequisites(PDO $pdo): void {
    $expected = [
        '20261204_01_approved_service_catalog' => '0ae4e65385769a3ac83683084dae75ceef039b9966575d0197f74020b272aa4d',
        '20261204_02_general_cleaning_qualification_mapping' => 'f4f6c3e2180742028eeba9aee588c5ff653dc3c5cda186288ce98f1aaa5c952e',
        '20261204_03_hybrid_quotation_model' => 'e9e3cf1e771483f09bf9d953931f555618d6031f7f1dbfd291bfd5f5ebf86f83',
    ];
    foreach ($expected as $version => $previousChecksum) {
        $q = $pdo->prepare('SELECT checksum,state FROM schema_migrations WHERE version=?');
        $q->execute([$version]);
        $record = $q->fetch(PDO::FETCH_ASSOC);
        $file = __DIR__ . '/migration_' . substr($version, 0, 8) . '_' . substr($version, 9) . '.php';
        $currentChecksum = is_file($file) ? hash_file('sha256', $file) : false;
        if (!$record || $record['state'] !== 'applied'
            || (!hash_equals((string)$record['checksum'], (string)$currentChecksum)
                && !hash_equals((string)$record['checksum'], $previousChecksum))) {
            throw new RuntimeException('Verified catalog, qualification, and hybrid quotation migrations must precede flexible scheduling.');
        }
    }
}

function migrateFlexibleScheduling(PDO $pdo, string $target): void {
    if (!phaseCMigrationTargetAuthorized($pdo, $target, ['skilledworker_backupdb_test', 'fixitpro_phasec_migration_rehearsal_test', 'fixitpro_phasec_legacy_rehearsal_test', 'fixitpro_phasec_legacy_final_test'])) {
        throw new RuntimeException('Unauthorized flexible-scheduling migration target.');
    }
    flexibleSchedulingRequirePrerequisites($pdo);

    $version = '20261205_01_flexible_scheduling';
    $checksum = hash_file('sha256', __FILE__);
    $previousChecksum = 'afbe530b67b8be2576435e0bafe655afc6d48f8a9766fa351b648b2b96024f17';
    $lockName = 'phaseC_flexible_scheduling_test';
    $lock = $pdo->prepare('SELECT GET_LOCK(?,0)');
    $lock->execute([$lockName]);
    if ((int)$lock->fetchColumn() !== 1) {
        throw new RuntimeException('Flexible-scheduling migration is already running.');
    }

    $tracked = false;
    try {
        $ledger = $pdo->prepare('SELECT * FROM schema_migrations WHERE version=?');
        $ledger->execute([$version]);
        $record = $ledger->fetch(PDO::FETCH_ASSOC);
        if ($record && !hash_equals((string)$record['checksum'], $checksum)
            && !hash_equals((string)$record['checksum'], $previousChecksum)) {
            throw new RuntimeException('Flexible-scheduling migration checksum mismatch.');
        }

        $column = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='bookings' AND COLUMN_NAME='reschedule_requested_by'");
        $column->execute();
        $columnPresent = (int)$column->fetchColumn() === 1;
        $tables = [];
        foreach (array_keys(flexibleSchedulingDdl()) as $table) {
            $query = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
            $query->execute([$table]);
            $tables[$table] = (int)$query->fetchColumn() === 1;
        }
        $anyPresent = $columnPresent || in_array(true, $tables, true);
        $schemaMatches = flexibleSchedulingSchemaMatches($pdo);
        if (!$record && $anyPresent && !$schemaMatches) {
            throw new RuntimeException('Untracked flexible-scheduling objects are partial or inconsistent; manual reconciliation is required.');
        }
        if ($record && $record['state'] === 'applied' && !$schemaMatches) {
            throw new RuntimeException('Applied flexible-scheduling schema is incomplete.');
        }

        if (!$record) {
            $pdo->prepare("INSERT INTO schema_migrations(version,checksum,state,completed_steps,started_at) VALUES (?,?,'running','{}',NOW())")
                ->execute([$version, $checksum]);
            $tracked = true;
        } else {
            $tracked = true;
        }

        if (!$columnPresent) {
            $pdo->exec("ALTER TABLE bookings ADD COLUMN reschedule_requested_by ENUM('customer','worker') NULL AFTER proposal_expires_at");
        }
        foreach (flexibleSchedulingDdl() as $ddl) {
            $pdo->exec($ddl);
        }
        if (!flexibleSchedulingSchemaMatches($pdo)) {
            throw new RuntimeException('Flexible-scheduling schema failed column, index, or foreign-key verification.');
        }

        $steps = ['booking_column' => 'bookings.reschedule_requested_by'];
        foreach (array_keys(flexibleSchedulingDdl()) as $table) {
            $create = $pdo->query("SHOW CREATE TABLE `$table`")->fetch(PDO::FETCH_NUM);
            if (!$create || !isset($create[1])) {
                throw new RuntimeException("Flexible-scheduling table $table was not created.");
            }
            $steps[$table] = hash('sha256', preg_replace('/ AUTO_INCREMENT=\d+/', '', $create[1]));
        }
        if ($record && $record['state'] === 'applied') {
            $previous = json_decode((string)$record['completed_steps'], true, 512, JSON_THROW_ON_ERROR);
            if ($previous !== $steps) {
                throw new RuntimeException('Applied flexible-scheduling table definitions changed.');
            }
        }
        $pdo->prepare("UPDATE schema_migrations SET state='applied',completed_steps=?,applied_at=COALESCE(applied_at,NOW()),last_error=NULL WHERE version=?")
            ->execute([json_encode($steps, JSON_THROW_ON_ERROR), $version]);
    } catch (Throwable $e) {
        if ($tracked) {
            $pdo->prepare("UPDATE schema_migrations SET state='failed',last_error=? WHERE version=? AND checksum=?")
                ->execute([substr($e->getMessage(), 0, 1500), $version, $checksum]);
        }
        throw $e;
    } finally {
        $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]);
    }
}
