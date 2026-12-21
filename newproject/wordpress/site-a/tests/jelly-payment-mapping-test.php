<?php
require __DIR__.'/../scripts/jelly-mapping-plan.php';
function check_jelly($ok,$message){if(!$ok)throw new RuntimeException($message);echo 'PASS '.$message.PHP_EOL;}
$base=[10=>[101,102],11=>[103,104],12=>[105,106]];$existing=['10:0'=>338,'11:0'=>320,'12:0'=>314,'other'=>999];
$mapped=oz_jelly_mapping_plan($base,$existing);check_jelly(count($mapped)===6 && $mapped['101:0']===338 && $mapped['104:0']===320 && $mapped['106:0']===314,'new SKUs map to same receiver products');
foreach([['11:0'=>320],$existing+['101:0'=>999]] as $bad){try{oz_jelly_mapping_plan($base,$bad);throw new RuntimeException('should reject');}catch(RuntimeException $e){check_jelly($e->getMessage()!=='should reject','reject missing or conflicting mapping');}}
