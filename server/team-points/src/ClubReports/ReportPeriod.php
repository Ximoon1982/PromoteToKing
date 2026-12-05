<?php
declare(strict_types=1);
namespace P2K\TeamPoints\ClubReports;

final class ReportPeriod {
    public static function make(string $type,int $year,int $number): array {
        if($year<2007||$year>(int)gmdate('Y')||!in_array($type,['monthly','quarterly','annual'],true)) throw new \InvalidArgumentException('Invalid report period.');
        $limit=['monthly'=>12,'quarterly'=>4,'annual'=>1][$type];
        if($number<1||$number>$limit)throw new \InvalidArgumentException('Invalid period number.');
        $month=$type==='monthly'?$number:($type==='quarterly'?3*$number-2:1);
        $months=['monthly'=>1,'quarterly'=>3,'annual'=>12][$type];
        $start=new \DateTimeImmutable(sprintf('%04d-%02d-01',$year,$month),new \DateTimeZone('UTC'));
        $end=$start->modify("+{$months} months")->modify('-1 day');
        if($start->format('Y-m-d')>gmdate('Y-m-d'))throw new \InvalidArgumentException('Future periods cannot be reported.');
        $label=$type==='monthly'?$start->format('F Y'):($type==='quarterly'?"Q{$number} {$year}":(string)$year);
        return ['type'=>$type,'year'=>$year,'number'=>$number,'label'=>$label,'start'=>$start->format('Y-m-d'),'end'=>$end->format('Y-m-d'),'cutoff'=>min($end->format('Y-m-d'),gmdate('Y-m-d'))];
    }
    public static function previous(array $p):?array {
        $year=(int)$p['year'];$number=(int)$p['number']-1;
        if($number<1){$year--;$number=['monthly'=>12,'quarterly'=>4,'annual'=>1][$p['type']];}
        if($year<2007)return null;
        return self::make($p['type'],$year,$number);
    }
    public static function contains(array $p,string $date): bool {
        $date=substr($date,0,10);
        return preg_match('/^\d{4}-\d{2}-\d{2}$/D',$date)===1&&$date>=$p['start']&&$date<=$p['cutoff'];
    }
    public static function exclusive(array $p): string {
        return (new \DateTimeImmutable($p['cutoff'],new \DateTimeZone('UTC')))->modify('+1 day')->format('Y-m-d H:i:s');
    }
}
