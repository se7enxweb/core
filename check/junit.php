<?php // junit.php A B : compares two result files test by test
function r($f){ $o=[]; if(!is_file($f)||!filesize($f)) return $o; $x=new XMLReader; $x->open($f,null,LIBXML_PARSEHUGE); $k=null;
 while(@$x->read()){ if($x->nodeType!==XMLReader::ELEMENT) continue; if($x->name==='testcase'){ $k=$x->getAttribute('class').'::'.$x->getAttribute('name'); while(isset($o[$k])) $k.='+'; $o[$k]='ok'; } elseif($k&&in_array($x->name,['failure','error','skipped'])) $o[$k]=$x->name; } return $o; }
$a=r($argv[1]); $b=r($argv[2]); foreach(['a'=>$a,'b'=>$b] as $n=>$r){ $c=array_count_values($r); ksort($c); echo "  $n: ",count($r),' tests ',json_encode($c),"\n"; }
$d=0; foreach($a+$b as $k=>$_) if(($a[$k]??'missing')!==($b[$k]??'missing')){ if(++$d<=60) echo "  $k: a ",$a[$k]??'missing',', b ',$b[$k]??'missing',"\n"; }
if(!$a||!$b){ echo "  FAIL no results\n"; exit(1); } echo $d?"  DIFFERENT $d tests\n":"  PASS the same result for every test\n"; exit($d?1:0);
