<?php
declare(strict_types=1);

final class BookingWorkDays {
    public const LIMIT = 'A booking can span a maximum of 7 calendar days. For longer projects, please create another booking.';

    public static function ready(PDO $db): bool {
        static $ready;
        $ready ??= new WeakMap();
        if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') return false;
        return $ready[$db] ??= (int)$db->query("SELECT COUNT(*) FROM information_schema.columns
            WHERE table_schema=DATABASE() AND table_name='booking_work_days'
            AND column_name IN ('id','booking_id','quotation_id','scheduled_at','duration_minutes','completed_at','travel_id','progress_notes')")->fetchColumn() === 8;
    }

    public static function parse(mixed $raw): array {
        if ($raw === null || $raw === '') return [];
        if (!is_string($raw) || strlen($raw)>2048) throw new DomainException('Invalid workday list.');
        $rows = json_decode($raw,true);
        if (!is_array($rows) || !array_is_list($rows) || count($rows)<2)
            throw new DomainException('Choose at least two workdays.');
        if (count($rows)>7) throw new DomainException(self::LIMIT);
        $zone = new DateTimeZone('Asia/Manila');
        $days = [];
        foreach ($rows as $row) {
            $at = $row['scheduled_at'] ?? null;
            $minutes = $row['duration_minutes'] ?? null;
            if (!is_string($at) || !preg_match('/^\d{4}-\d\d-\d\d \d\d:(00|30):00$/D',$at))
                throw new DomainException('Choose a start time on the half hour.');
            $start = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$at,$zone);
            if (!$start || $start->format('Y-m-d H:i:s')!==$at || !is_int($minutes) || $minutes<1 || $minutes>480
                || $start->modify("+$minutes minutes")->format('Y-m-d')!==$start->format('Y-m-d'))
                throw new DomainException('Choose valid workdays of up to 8 hours each, ending the same day.');
            $date = $start->format('Y-m-d');
            if (isset($days[$date])) throw new DomainException('Use one work period per date.');
            $days[$date] = ['scheduled_at'=>$at,'duration_minutes'=>$minutes];
        }
        ksort($days);
        $first = new DateTimeImmutable(array_key_first($days),$zone);
        if ($first->diff(new DateTimeImmutable(array_key_last($days),$zone))->days>6) throw new DomainException(self::LIMIT);
        return array_values($days);
    }

    public static function rows(PDO $db,int $bid,?int $qid=null): array {
        if (!self::ready($db)) return [];
        $query=$db->prepare('SELECT * FROM booking_work_days WHERE booking_id=? AND quotation_id <=> ? ORDER BY scheduled_at');
        $query->execute([$bid,$qid]);
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function save(PDO $db,int $bid,?int $qid,array $days): void {
        if (!$days) return;
        if (!self::ready($db)) throw new DomainException('Workday scheduling requires a database upgrade.');
        $insert=$db->prepare('INSERT INTO booking_work_days(booking_id,quotation_id,scheduled_at,duration_minutes) VALUES (?,?,?,?)');
        foreach ($days as $day) $insert->execute([$bid,$qid,$day['scheduled_at'],$day['duration_minutes']]);
    }

    // Called with the parent locked, both when proposing and accepting a replacement.
    public static function replacement(PDO $db,array $booking,string $at): ?array {
        $rows=self::rows($db,(int)$booking['id'],(int)$booking['accepted_quotation_id']);
        if (!$rows) return null;
        $schedule=[];
        $current=null;
        foreach ($rows as $row) {
            $start=$row['scheduled_at'];
            if (!$row['completed_at'] && !$current) {
                if ($start!==$booking['scheduled_at'] || $row['travel_id'])
                    throw new DomainException('Refresh the current workday before rescheduling.');
                $current=$row;
                $start=$at;
            }
            $schedule[]=['scheduled_at'=>$start,'duration_minutes'=>(int)$row['duration_minutes']];
        }
        if (!$current || self::parse(json_encode($schedule,JSON_THROW_ON_ERROR))!==$schedule)
            throw new DomainException('Keep the current visit between the preceding and following workdays.');
        return $current;
    }

    public static function pending(PDO $db,array $booking): array {
        if (empty($booking['accepted_quotation_id'])) return [];
        $days=self::rows($db,(int)$booking['id'],(int)$booking['accepted_quotation_id']);
        return array_values(array_filter($days,static fn($row)=>!$row['completed_at']));
    }

    // Joining only the accepted version reserves all its days in the same transaction.
    public static function intervals(PDO $db,string $sql,string $alias,bool $history=false): string {
        $start = "$alias.scheduled_at";
        $minutes = 'q.estimated_duration_minutes';
        $status = "$alias.status";
        $join = '';
        if (self::ready($db)) {
            $join = "LEFT JOIN booking_work_days wd ON wd.booking_id=$alias.id AND wd.quotation_id=$alias.accepted_quotation_id";
            if (!$history) $join .= ' AND wd.completed_at IS NULL';
            $start = "COALESCE(wd.scheduled_at,$start)";
            $minutes = "COALESCE(wd.duration_minutes,$minutes)";
            if ($history) $status = "CASE WHEN wd.completed_at IS NOT NULL THEN 'completed' WHEN wd.scheduled_at>$alias.scheduled_at THEN 'accepted' ELSE $status END";
        }
        return strtr($sql,[
            '{workday_join}'=>$join,
            '{workday_start}'=>$start,
            '{workday_minutes}'=>$minutes,
            '{workday_status}'=>$status,
        ]);
    }
}
