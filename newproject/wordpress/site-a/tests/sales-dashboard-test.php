<?php
require __DIR__.'/../mu-plugins/oz-sales-dashboard/domain.php';
use function OzStore\SalesDashboard\window;
use function OzStore\SalesDashboard\change;
function check($ok,$msg) { if (!$ok) throw new RuntimeException($msg); }
$tz=new DateTimeZone('Australia/Sydney');$now=new DateTimeImmutable('2026-11-13 15:24:00',$tz);
$w=window([], $now);check($w['start']->format('c')==='2026-11-13T00:00:00+11:00','today midnight');check($w['previous_end']->format('Y-m-d H:i')==='2026-11-12 15:24','same time yesterday');
$w=window(['period'=>'yesterday'],$now);check($w['end']->format('Y-m-d H:i')==='2026-11-13 00:00','historical exclusive end');check($w['previous_start']->format('Y-m-d')==='2026-11-11','prior day');
$w=window(['period'=>'7d'],$now);check($w['start']->format('Y-m-d')==='2026-11-07','7 days inclusive');check($w['previous_end']->format('Y-m-d H:i')==='2026-11-06 15:24','prior seven day cutoff');
$w=window(['period'=>'custom','start'=>'2026-10-01','end'=>'2026-10-03'],$now);check($w['previous_start']->format('Y-m-d')==='2026-09-28','custom prior range');check($w['previous_end']->format('Y-m-d H:i')==='2026-10-01 00:00','custom exclusive comparison');
$w=window([],new DateTimeImmutable('2026-10-04 15:00:00',$tz));check($w['end']->getTimestamp()-$w['start']->getTimestamp()===14*3600,'DST day length');check($w['previous_end']->format('H:i')==='15:00','DST compare wall clock');
foreach ([['period'=>'custom','start'=>'2026-02-30','end'=>'2026-03-01'],['period'=>'custom','start'=>'2026-11-14','end'=>'2026-11-15'],['period'=>'custom','start'=>'2024-01-01','end'=>'2026-01-01'],['period'=>'custom','start'=>['bad'],'end'=>'2026-01-01'],['period'=>'bad']] as $input) {
 try {window($input,$now);throw new RuntimeException('invalid input accepted');}catch(InvalidArgumentException $e){}
}
check(change(10,0)['text']==='新增','zero previous');check(change(0,0)['text']==='持平','both zero');check(change(5,10)['text']==='下降 50.0%','fall');check(change(15,10)['text']==='增长 50.0%','rise');
echo "PASS date windows, DST, invalid inputs and comparison\n";
