<?php
require_once __DIR__ . '/BookingWorkDays.php';
require_once __DIR__ . '/../numeric_validation.php';

final class BookingPricing {
    public static function formatQuoteAmount(mixed $value): string {
        // Older quotations can include centavos.
        $amount = number_format((float)$value, 2);
        return str_ends_with($amount, '.00') ? substr($amount, 0, -3) : $amount;
    }

    public static function estimatedDuration(mixed $value): int {
        return validatedInteger($value, 'Estimated duration', 1, 8);
    }

    public static function minimumDuration(mixed $value): float {
        $hours = validatedDecimal($value, 'Minimum billable duration', 1, 8);
        if (abs($hours * 2 - round($hours * 2)) > 0.000001) {
            throw new InvalidArgumentException('Minimum billable duration must use half-hour increments.');
        }
        return $hours;
    }

    public static function laborCost(mixed $rate, float $hours, float $minimum): float {
        $rate = validatedDecimal($rate, 'Hourly rate', 0, 99999999.99);
        $cents = (int)round($rate * 100);
        $amountCents = (int)round($cents * max($hours, $minimum), 0, PHP_ROUND_HALF_UP);
        if ($amountCents > 9999999999) {
            throw new InvalidArgumentException('Labor amount exceeds the supported monetary limit.');
        }
        return $amountCents / 100;
    }

    public static function assertLegacyPriceWithinCatalog(PDO $pdo, int $categoryId, mixed $hourlyRate, mixed $estimatedLaborCost): void {
        if ($categoryId < 1) throw new InvalidArgumentException('A service category is required for price validation.');

        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            $catalogExists = (int)$pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='service_catalog'")->fetchColumn() === 1;
        } else {
            $catalogExists = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='service_catalog'")->fetchColumn() === 1;
        }
        if (!$catalogExists) return;

        $query = $pdo->prepare("
            SELECT reference_price_lower,reference_price_upper,reference_price_unit
            FROM service_catalog
            WHERE category_id=? AND is_active=1
              AND reference_price_lower IS NOT NULL AND reference_price_upper IS NOT NULL
        ");
        $query->execute([$categoryId]);
        $rows = $query->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) return;

        $units = [];
        foreach ($rows as $row) {
            $unit = mb_strtolower(trim((string)$row['reference_price_unit']));
            if ($unit === '') throw new DomainException('The administrator-configured service price range is incomplete.', 503);
            $units[$unit] = true;
        }
        if (count($units) !== 1) {
            throw new DomainException('This category has service price ranges in different units, so a category-only hourly booking cannot be priced safely. Use specific-service discovery.', 422);
        }

        $unit = (string)array_key_first($units);
        if (in_array($unit, ['hour', 'hourly'], true)) {
            $price = validatedDecimal($hourlyRate, 'Hourly rate', 0, 99999999.99);
        } elseif (in_array($unit, ['job', 'visit'], true)) {
            $price = validatedDecimal($estimatedLaborCost, 'Estimated labor cost', 0, 9999999999.99);
        } else {
            throw new DomainException('This category uses a service-specific price unit that cannot be compared to a legacy hourly booking. Use specific-service discovery.', 422);
        }

        $minimum = min(array_map(static fn(array $row): float => (float)$row['reference_price_lower'], $rows));
        $maximum = max(array_map(static fn(array $row): float => (float)$row['reference_price_upper'], $rows));
        if ($price < $minimum || $price > $maximum) {
            throw new DomainException(
                'The legacy booking price must be within the administrator-configured ' . $unit .
                ' range of PHP ' . number_format($minimum, 2) . '–' . number_format($maximum, 2) . '.',
                422
            );
        }
    }

    public static function reservationMinutes(array $booking): int {
        if (isset($booking['estimated_duration_minutes']) && (int)$booking['estimated_duration_minutes'] > 0) {
            return (int)$booking['estimated_duration_minutes'];
        }
        if (isset($booking['estimated_duration_hours']) && (float)$booking['estimated_duration_hours'] > 0) {
            return max(1, (int)round((float)$booking['estimated_duration_hours'] * 60));
        }
        return defined('BOOKING_ESTIMATED_DURATION_MINUTES') ? max(1, (int)BOOKING_ESTIMATED_DURATION_MINUTES) : 120;
    }

    public static function reservationHours(array $booking): float {
        return self::reservationMinutes($booking) / 60;
    }

    public static function travelBufferMinutes(?array $booking = null): int {
        if ($booking !== null && isset($booking['travel_buffer_minutes']) && $booking['travel_buffer_minutes'] !== null) {
            return max(0, (int)$booking['travel_buffer_minutes']);
        }
        $env = getenv('FIXITPRO_TRAVEL_BUFFER_MINUTES');
        if (is_string($env) && $env !== '' && ctype_digit($env)) {
            return max(0, (int)$env);
        }
        return defined('BOOKING_TRAVEL_BUFFER_MINUTES') ? max(0, (int)BOOKING_TRAVEL_BUFFER_MINUTES) : 0;
    }

    public static function quotationSchemaReady(PDO $pdo): bool {
        static $ready;
        $ready ??= new WeakMap();
        if (isset($ready[$pdo])) {
            return true;
        }
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $exists = (int)$pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='booking_quotations'")->fetchColumn() === 1;
        } else {
            $exists = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='booking_quotations'")->fetchColumn() === 1;
        }
        if ($exists) {
            $ready[$pdo] = true;
        }
        return $exists;
    }

    public static function isAuthorizedWorkspaceRoot(?string $rootDir = null): bool {
        $resolved = realpath($rootDir ?? (__DIR__ . '/../..'));
        if ($resolved === false) {
            return false;
        }
        $normalize = static function (string $path): string {
            $path = rtrim(str_replace('\\', '/', $path), '/');
            return PHP_OS_FAMILY === 'Windows' ? strtolower($path) : $path;
        };
        $expectedRaw = 'C:\\xampp\\htdocs\\Skilledworkers2-backup-20261122';
        $expectedReal = realpath($expectedRaw);
        $expected = $normalize($expectedReal !== false ? $expectedReal : $expectedRaw);
        return $normalize($resolved) === $expected;
    }

    public static function specificQuoteEnabled(PDO $pdo): bool {
        if (PHP_SAPI === 'cli' && getenv('FIXITPRO_PHASE3B_TEST') === '0') {
            return false;
        }
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            return false;
        }
        $dbName = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
        $dbPort = (int)$pdo->query('SELECT @@port')->fetchColumn();
        $explicitCutover = defined('SPECIFIC_QUOTE_CUTOVER_ENABLED') && SPECIFIC_QUOTE_CUTOVER_ENABLED === true;
        $localDemo = defined('FIXITPRO_LOCAL_QUOTATIONS') && FIXITPRO_LOCAL_QUOTATIONS === true
            && defined('APP_ENV') && APP_ENV === 'development'
            && getenv('FIXITPRO_DEMO_MODE') === 'true'
            && defined('DB_HOST') && DB_HOST === '127.0.0.1'
            && defined('DB_PORT') && $dbPort === (int)DB_PORT
            && defined('DB_NAME') && $dbName === DB_NAME
            && in_array($dbName, ['skilledworker_backupdb','skilledworker_backupdb_test'],true)
            && (PHP_SAPI === 'cli' || in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1','::1'],true))
            && BookingWorkDays::ready($pdo);
        if ($explicitCutover && !$localDemo) {
            $isAuthorizedWorkspace = self::isAuthorizedWorkspaceRoot();
            $isNonProd = !defined('APP_ENV') || APP_ENV !== 'production';
            if (!$isAuthorizedWorkspace
                || !$isNonProd
                || !in_array($dbName, ['skilledworker_backupdb', 'skilledworker_backupdb_test'], true)
                || $dbPort !== 3307) {
                return false;
            }
        } elseif (!$explicitCutover) {
            if (getenv('FIXITPRO_PHASE3B_TEST') !== '1') {
                return false;
            }
            if ($dbName !== 'skilledworker_backupdb_test' || $dbPort !== 3307) {
                return false;
            }
            if (PHP_SAPI !== 'cli') {
                $path = realpath(session_save_path());
                $temp = realpath(sys_get_temp_dir());
                if (!in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)
                    || !$path || !$temp
                    || !str_starts_with(strtolower(str_replace('\\', '/', $path)), strtolower(str_replace('\\', '/', $temp)) . '/')) {
                    return false;
                }
            }
        }
        return self::quotationSchemaReady($pdo)
            && (int)$pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='booking_quotation_items' AND COLUMN_NAME IN ('unit_label','supplied_by','pricing_method')")->fetchColumn() === 3
            && (int)$pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='booking_quotation_services' AND COLUMN_NAME IN ('requested_quantity','included_work_snapshot','scope_limitations_snapshot','scope_note')")->fetchColumn() === 4;
    }

    public static function serviceScopeSql(string $bookingAlias = 'b', string $catAlias = 'c'): string {
        return "COALESCE({$catAlias}.name, (SELECT GROUP_CONCAT(qs.service_name_snapshot ORDER BY qs.service_id SEPARATOR ', ') FROM booking_quotation_services qs WHERE qs.quotation_id = {$bookingAlias}.accepted_quotation_id), (SELECT GROUP_CONCAT(rs.service_name_snapshot ORDER BY rs.service_id SEPARATOR ', ') FROM booking_requested_services rs WHERE rs.booking_id = {$bookingAlias}.id AND rs.progress_status NOT IN ('staged','cancelled')), 'Specific-Service Request')";
    }

    public static function displayTotalSql(string $bookingAlias = 'b'): string {
        return "CASE WHEN {$bookingAlias}.booking_model = 'specific_quote' THEN COALESCE((SELECT bq.total_amount FROM booking_quotations bq WHERE bq.id = {$bookingAlias}.accepted_quotation_id), (SELECT bq2.total_amount FROM booking_quotations bq2 WHERE bq2.booking_id = {$bookingAlias}.id AND bq2.status = 'offered' ORDER BY bq2.version DESC LIMIT 1), 0.00) ELSE COALESCE({$bookingAlias}.total_price, {$bookingAlias}.estimated_labor_cost, 0.00) END";
    }

    public static function hasSnapshot(array $booking): bool {
        return ($booking['pricing_method'] ?? null) === 'hourly'
            && isset($booking['hourly_rate_snapshot'], $booking['minimum_billable_hours_snapshot'], $booking['estimated_duration_hours']);
    }

}
