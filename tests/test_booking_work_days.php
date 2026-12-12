<?php
declare(strict_types=1);
require_once __DIR__.'/../includes/classes/BookingWorkDays.php';

function checkDays(bool $ok): void {
    if (!$ok) throw new RuntimeException('Unexpected workday result');
}
function rejectDays(array $days, bool $limit=false): void {
    try {
        BookingWorkDays::parse(json_encode($days));
    } catch (DomainException $error) {
        checkDays(!$limit || $error->getMessage()===BookingWorkDays::LIMIT);
        return;
    }
    throw new RuntimeException('Accepted invalid workdays');
}

date_default_timezone_set('America/New_York');
$day = static fn(string $date,int $minutes=480,string $time='09:00') =>
    ['scheduled_at'=>"$date $time:00",'duration_minutes'=>$minutes];
checkDays(BookingWorkDays::parse('')===[]);
foreach (['2026-12-14','2026-12-30','2028-02-27','2027-04-29'] as $date) {
    $first = new DateTimeImmutable($date,new DateTimeZone('Asia/Manila'));
    $rows = [$day($date)];
    for ($i=1; $i<=6; ++$i) {
        $rows[] = $day($first->modify("+$i days")->format('Y-m-d'));
        $parsed = BookingWorkDays::parse(json_encode(array_reverse($rows)));
        checkDays($parsed===$rows && array_sum(array_column($parsed,'duration_minutes'))===480*($i+1));
    }
    checkDays(count(BookingWorkDays::parse(json_encode([$rows[0],$rows[6]])))===2);
    $rows[] = $day($first->modify('+7 days')->format('Y-m-d'));
    rejectDays($rows,true);
    rejectDays([$rows[0],$rows[7]],true);
}
$a=$day('2026-12-14');
rejectDays([$a]);
rejectDays([$a,$a]);
rejectDays([$a,$day('2026-12-15',481)]);
rejectDays([$a,$day('2026-12-15',0)]);
rejectDays([$a,$day('2026-12-15',120,'23:30')]);
rejectDays([$a,$day('2026-12-15',60,'08:15')]);
rejectDays([$day('2027-02-29'),$day('2027-03-01')]);
echo "Workday limits and Manila calendar boundaries passed.\n";
