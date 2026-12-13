<?php
declare(strict_types=1);
require_once __DIR__.'/BookingPricing.php';
require_once __DIR__.'/AppointmentValidator.php';

final class AdminReports
{
    public const TYPES = [
        'all'=>'All operations', 'booking'=>'Bookings', 'complaint'=>'Complaints',
        'report'=>'Review reports', 'dispute'=>'Disputes', 'cancellation'=>'Cancellations',
        'completion'=>'Completion disputes', 'incident'=>'Accountability incidents', 'settlement'=>'Settlements', 'audit'=>'System audit'
    ];
    public const PAGE_SIZE = 25;
    public readonly array $filters;
    private string $source;
    private array $params = [];

    public function __construct(private PDO $db, array $input)
    {
        $f = [];
        foreach (['type'=>'all','status'=>'','from'=>'','to'=>'','q'=>'','attention'=>''] as $key=>$default) {
            $value = $input[$key] ?? $default;
            if (!is_string($value)) throw new DomainException('Invalid report filter.');
            $f[$key] = trim($value);
        }
        if (!isset(self::TYPES[$f['type']]) || !in_array($f['attention'],['','1'],true)
            || mb_strlen($f['q'])>120 || !preg_match('/^[a-z_]{0,48}$/D',$f['status'])) {
            throw new DomainException('Check the report type, status and search filters.');
        }
        foreach (['from','to'] as $key) {
            if ($f[$key]==='') continue;
            $date = DateTimeImmutable::createFromFormat('!Y-m-d',$f[$key],new DateTimeZone('Asia/Manila'));
            if (!$date || $date->format('Y-m-d')!==$f[$key] || $f[$key]<'1000-01-01')
                throw new DomainException('Choose valid calendar dates.');
        }
        if ($f['from'] && $f['to'] && $f['from']>$f['to']) throw new DomainException('Start date must be on or before end date.');
        $this->filters = $f;

        $sources = $this->sources();
        $selected = match ($f['type']) {
            'all'=>array_diff_key($sources,['audit'=>true,'direct'=>true]),
            'dispute'=>array_intersect_key($sources,array_flip(['complaint','payment','completion','incident','settlement'])),
            'cancellation'=>array_intersect_key($sources,array_flip(['cancellation','direct'])),
            default=>[$f['type']=>$sources[$f['type']]]
        };
        $where = [];
        if ($f['type']==='dispute') $where[]='r.is_dispute=1';
        if ($f['attention']) $where[]='r.needs_action=1';
        if ($f['status']!=='') {
            $where[]='r.state=?';
            $this->params[]=$f['status'];
        }
        if ($f['from']) {
            $where[]='r.recorded_at>=?';
            $this->params[]=$f['from'].' 00:00:00';
        }
        if ($f['to']) {
            $where[]='r.recorded_at<=?';
            $this->params[]=$f['to'].' 23:59:59.999999';
        }
        if ($f['q']!=='') {
            $where[]="(r.record_id=? OR r.booking_id=? OR LOCATE(?,CONCAT_WS(' ',r.subject,r.parties))>0)";
            $term=ltrim($f['q'],'#');
            $id=ctype_digit($term) ? $term : -1;
            array_push($this->params,$id,$id,$f['q']);
        }
        $this->source = ' FROM ('.implode(' UNION ALL ',$selected).') r'.($where?' WHERE '.implode(' AND ',$where):'');
    }

    private function sources(): array
    {
        // One row per source record. A linked cash discrepancy is already a complaint.
        $parties="CONCAT_WS(' / ',cu.name,wu.name)";
        $people=' LEFT JOIN users cu ON cu.id=b.customer_id LEFT JOIN users wu ON wu.id=b.worker_id';
        $service=BookingPricing::serviceScopeSql('b','cat');
        $workJoin='';
        $workInfo="''";
        if (BookingWorkDays::ready($this->db)) {
            $workJoin=" LEFT JOIN (SELECT booking_id,quotation_id,COUNT(*) days_count,COUNT(completed_at) finished,
                SUM(duration_minutes) minutes_total,MIN(scheduled_at) first_day,MAX(scheduled_at) last_day
                FROM booking_work_days GROUP BY booking_id,quotation_id) wd
                ON wd.booking_id=b.id AND wd.quotation_id <=> b.accepted_quotation_id";
            $workInfo="IF(wd.days_count IS NULL,'',CONCAT(' · ',DATE(wd.first_day),' to ',DATE(wd.last_day),
                ' · ',wd.finished,'/',wd.days_count,' days completed · ',ROUND(wd.minutes_total/60,2),' hours'))";
        }
        if (AppointmentValidator::schedulingPreferencesEnabled($this->db)) {
            $workJoin.=" LEFT JOIN booking_scheduling_preferences pref ON pref.booking_id=b.id";
            $workInfo="CONCAT($workInfo, CASE
                WHEN pref.scheduling_mode='urgent' THEN ' · Urgent (same day)'
                WHEN pref.scheduling_mode='preferred_period' THEN CONCAT(' · Preferred ',COALESCE(pref.preferred_period,'anytime'))
                ELSE '' END)";
        }
        $queries=[];
        $add = static function(string $type,string $id,string $booking,string $date,string $state,string $subject,
            string $names,string $action,string $dispute,string $from) use (&$queries): void {
            $queries[$type]="SELECT '$type' kind,$id record_id,$booking booking_id,$date recorded_at,
                CONVERT($state USING utf8mb4) COLLATE utf8mb4_unicode_ci state,
                CONVERT($subject USING utf8mb4) COLLATE utf8mb4_unicode_ci subject,
                CONVERT($names USING utf8mb4) COLLATE utf8mb4_unicode_ci parties,
                ($action) needs_action,($dispute) is_dispute FROM $from";
        };
        $add('booking','b.id','b.id','b.created_at','b.status',"CONCAT($service,$workInfo)",$parties,'0','0',
            "bookings b LEFT JOIN categories cat ON cat.id=b.category_id $people $workJoin");
        $add('complaint','c.id','c.booking_id','c.created_at','c.status',"CONCAT_WS(' · ',REPLACE(c.complaint_type,'_',' '),c.subject)",
            "CONCAT_WS(' / ',u.name,v.name)","c.status IN ('open','under_review')",
            "c.dispute_scope='cash_discrepancy' OR c.complaint_type='cash_discrepancy'",
            'complaints c LEFT JOIN users u ON u.id=c.complainant_id LEFT JOIN users v ON v.id=c.against_id');
        $add('report','rr.id','rv.booking_id','rr.created_at','rr.status',"CONCAT('Review #',rr.review_id,' · ',rr.reason)",
            "CONCAT_WS(' / ',u.name,cu.name,wu.name)","rr.status='pending'",'0',
            'review_reports rr LEFT JOIN reviews rv ON rv.id=rr.review_id LEFT JOIN users u ON u.id=rr.reported_by
             LEFT JOIN users cu ON cu.id=rv.customer_id LEFT JOIN users wu ON wu.id=rv.worker_id');
        // Cancellation case clocks are UTC. Other operational timestamps use Manila time.
        $add('cancellation','cc.id','cc.booking_id','DATE_ADD(cc.opened_at,INTERVAL 8 HOUR)','cc.state',
            "CONCAT_WS(' · ',REPLACE(cc.case_type,'_',' '),cc.initiator_role,cc.resolution,cc.reason)",$parties,
            "cc.state='pending_admin'",'0',"booking_cancellation_cases cc JOIN bookings b ON b.id=cc.booking_id $people");
        $add('direct','b.id','b.id',"COALESCE((SELECT MAX(h.created_at) FROM booking_status_history h
            WHERE h.booking_id=b.id AND h.to_status='cancelled'),b.updated_at,b.created_at)",'b.status',
            "CONCAT_WS(' · ','Cancelled booking',b.cancelled_by,$service)",$parties,'0','0',
            "bookings b LEFT JOIN categories cat ON cat.id=b.category_id $people WHERE b.status='cancelled'
             AND NOT EXISTS(SELECT 1 FROM booking_cancellation_cases cc WHERE cc.booking_id=b.id AND cc.state='resolved')");
        $add('incident','i.id','i.booking_id','i.created_at','i.status',"CONCAT_WS(' · ',REPLACE(i.incident_type,'_',' '),i.reason)",
            "CONCAT_WS(' / ',u.name,v.name)","i.status IN ('reported','disputed')","i.status='disputed' OR i.disputed_at IS NOT NULL",
            'booking_accountability_incidents i LEFT JOIN users u ON u.id=i.user_id LEFT JOIN users v ON v.id=i.reported_by_id');
        $add('settlement','s.id','s.booking_id','s.created_at','s.status',
            "CONCAT_WS(' · ',REPLACE(s.settlement_type,'_',' '),CONCAT('PHP ',COALESCE(s.approved_settlement_amount,s.proposed_settlement_amount)),s.dispute_reason)",
            $parties,"s.status IN ('proposed','disputed')","s.status='disputed' OR s.disputed_at IS NOT NULL",
            "booking_settlements s JOIN bookings b ON b.id=s.booking_id $people");
        $add('completion','t.id','t.booking_id','t.customer_completion_disputed_at',
            "IF(b.requires_admin_review=1,'disputed','reviewed')","CONCAT_WS(' · ','Completion',t.customer_completion_dispute_reason)",
            $parties,"b.requires_admin_review=1 AND b.status='in_progress'",'1',
            "booking_travel_authorizations t JOIN bookings b ON b.id=t.booking_id $people WHERE t.completion_status='disputed'");
        $add('payment','p.id','p.booking_id','COALESCE(p.customer_responded_at,p.updated_at)','p.status',
            "CONCAT('Cash payment · PHP ',p.reported_amount)",$parties,'1','1',
            "booking_payment_acknowledgments p JOIN bookings b ON b.id=p.booking_id $people WHERE p.status='disputed'
             AND NOT EXISTS(SELECT 1 FROM complaints c WHERE c.id=p.complaint_id OR c.payment_acknowledgment_id=p.id)");
        $add('audit','a.id',"IF(a.target_type='booking',a.target_id,NULL)",'a.created_at',"'recorded'",
            "CONCAT_WS(' · ',a.action,CONCAT(a.target_type,' #',a.target_id),a.reason)",'u.name','0','0',
            'admin_audit_log a LEFT JOIN users u ON u.id=a.admin_id');
        return $queries;
    }

    private function query(string $sql): PDOStatement
    {
        $stmt=$this->db->prepare($sql);
        $stmt->execute($this->params);
        return $stmt;
    }

    public function summary(): array
    {
        return $this->query("SELECT COUNT(*) total, COUNT(DISTINCT booking_id) bookings,
            COUNT(IF(needs_action=1,1,NULL)) actionable, COUNT(IF(is_dispute=1,1,NULL)) disputes,
            COUNT(IF(state='completed',1,NULL)) completed, COUNT(IF(state IN ('pending','quotation_pending'),1,NULL)) pending,
            COUNT(IF(state IN ('arrived','in_progress'),1,NULL)) active, COUNT(IF(state='cancelled',1,NULL)) cancelled"
            .$this->source)->fetch(PDO::FETCH_ASSOC);
    }

    public function rows(?int $page=null): PDOStatement
    {
        $limit = $page===null ? '' : ' LIMIT '.self::PAGE_SIZE.' OFFSET '.(max(0,$page-1)*self::PAGE_SIZE);
        return $this->query('SELECT r.*'.$this->source.' ORDER BY recorded_at DESC,kind,record_id DESC'.$limit);
    }

    public function writeCsv($out, PDOStatement $records): void
    {
        fwrite($out,"\xEF\xBB\xBF");
        fputcsv($out,['Recorded (Manila)','Type','Record ID','Booking ID','People','Details','Status','Needs admin action','Dispute'],',','"','');
        $safe=static fn($v)=>preg_match('/^[\s\x00-\x1f]*[=+@-]/u',(string)$v) ? "'".$v : $v;
        while ($row=$records->fetch(PDO::FETCH_ASSOC)) {
            fputcsv($out,[$row['recorded_at'],AdminReports::label($row['kind']),$row['record_id'],$row['booking_id'],
                $safe($row['parties']),$safe($row['subject']),$row['state'],$row['needs_action']?'Yes':'No',
                $row['is_dispute']?'Yes':'No'],',','"','');
        }
    }

    public function breakdown(string $by): array
    {
        $column=match($by) {
            'month'=>"DATE_FORMAT(recorded_at,'%Y-%m')", 'status'=>'state', 'type'=>'kind'
        };
        return $this->query("SELECT $column bucket,COUNT(*) total".$this->source.' GROUP BY bucket ORDER BY '.
            ($by==='month'?'bucket DESC':'total DESC,bucket'))->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    public function services(): array
    {
        $matching = "SELECT DISTINCT booking_id AS record_id".$this->source;
        return $this->query("SELECT COALESCE(q.service_name_snapshot,c.name,'Unclassified') service_name,COUNT(DISTINCT b.id) total
            FROM bookings b JOIN ($matching) filtered ON filtered.record_id=b.id
            LEFT JOIN categories c ON c.id=b.category_id
            LEFT JOIN booking_quotation_services q ON q.quotation_id=b.accepted_quotation_id
            WHERE b.status='completed' GROUP BY service_name ORDER BY total DESC,service_name")->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    public static function label(string $key): string
    {
        return ['booking'=>'Booking','report'=>'Review report','direct'=>'Cancelled booking','completion'=>'Completion dispute',
            'payment'=>'Payment dispute','audit'=>'Audit entry'][$key] ?? ucfirst(str_replace('_',' ',$key));
    }

    public static function action(array $row): array
    {
        $id=(int)$row['record_id'];
        $bid=(int)$row['booking_id'];
        $verb=$row['needs_action']?'Review':'View';
        return match($row['kind']) {
            'complaint'=>["$verb complaint","complaints.php?tab=complaints&edit=$id#complaint-editor"],
            'report'=>["$verb report",'complaints.php?tab=reports&status='.urlencode($row['state'])."#report-$id"],
            'cancellation'=>["$verb case","complaints.php?tab=cancellations&case=$id"],
            'incident'=>["$verb incident","accountability.php?incident=$id#incident-$id"],
            'settlement'=>["$verb settlement","accountability.php?settlement=$id#settlement-$id"],
            'audit'=>['View entry',"#entry-$id"],
            default=>["$verb booking","bookings.php?booking_id=$bid#booking-$bid"]
        };
    }
}
