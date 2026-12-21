<?php
namespace OzStore\SalesDashboard;

function window(array $input, \DateTimeImmutable $now): array {
    $tz=$now->getTimezone(); $today=$now->setTime(0,0); $period=$input['period']??'today';
    if (!is_string($period) || !in_array($period,['today','yesterday','7d','30d','custom'],true)) throw new \InvalidArgumentException('请选择有效日期范围。');
    $parse=static function($value) use($tz) {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D',$value)) throw new \InvalidArgumentException('日期格式应为 YYYY-MM-DD。');
        $d=\DateTimeImmutable::createFromFormat('!Y-m-d',$value,$tz);
        if (!$d || $d->format('Y-m-d')!==$value) throw new \InvalidArgumentException('日期无效。');
        return $d;
    };
    $last=$today;
    if ($period==='custom') {$start=$parse($input['start']??'');$last=$parse($input['end']??'');}
    elseif ($period==='yesterday') {$start=$today->modify('-1 day');$last=$start;}
    else {$start=$today->modify('-'.(['today'=>0,'7d'=>6,'30d'=>29][$period]).' days');}
    if ($start>$last || $last>$today) throw new \InvalidArgumentException('开始日期不能晚于结束日期，且不能选择未来日期。');
    $days=(int)$start->diff($last)->days+1;
    if ($days>366) throw new \InvalidArgumentException('一次最多查询 366 天，请缩小范围。');
    $partial=$last==$today; $end=$partial?$now:$last->modify('+1 day');
    return ['period'=>$period,'start'=>$start,'end'=>$end,'last'=>$last,'days'=>$days,'partial'=>$partial,
        'previous_start'=>$start->modify("-$days days"),'previous_end'=>$end->modify("-$days days")];
}

function change(float $current,float $previous): array {
    if (abs($current-$previous)<0.000001) return ['direction'=>'flat','text'=>'持平'];
    if (abs($previous)<0.000001) return ['direction'=>$current>0?'up':'down','text'=>$current>0?'新增':'减少'];
    $percent=abs(($current-$previous)/$previous)*100;
    return ['direction'=>$current>$previous?'up':'down','text'=>($current>$previous?'增长 ':'下降 ').number_format($percent,1).'%'];
}

function utc(\DateTimeImmutable $date): string {return $date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');}

function buckets(array $w): array {
    $out=[];$at=$w['start'];$step=$w['days']===1?'PT1H':($w['days']<=31?'P1D':'P7D');
    while ($at<$w['end']) {
        $next=$at->add(new \DateInterval($step));if($next>$w['end'])$next=$w['end'];
        $out[]=['start'=>$at,'end'=>$next,'label'=>$at->format($w['days']===1?'H:i':'m/d'),'amount'=>0.0,'orders'=>0];$at=$next;
    }
    return $out;
}
