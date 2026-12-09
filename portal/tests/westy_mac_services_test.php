<?php
declare(strict_types=1);
require_once __DIR__.'/../lib/westy_mac_services.php';

function mac_check(bool $ok,string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

$mixed="PID\tStatus\tLabel\r\n-\t-9\tsynthetic.z\n234 1 synthetic.a@1\n- 3 com.apple.example\n4 0 synthetic.healthy";
$parsed=westy_mac_services_parse($mixed);
mac_check($parsed===['other'=>['synthetic.a@1','synthetic.z'],'apple'=>['com.apple.example'],'truncated'=>false],
    'only non-zero exits count and both groups sort by label');
$summary=westy_mac_services_summary($mixed);
foreach (['3 services','synthetic.a@1, synthetic.z','1 Apple service','changed nothing','technician'] as $text)
    mac_check(str_contains($summary,$text),'missing summary detail '.$text);
mac_check(!str_contains($summary,'com.apple.example') && !str_contains($summary,'PID'),'omit Apple examples in a mixed list');
$labels=array_map(static fn(int $i):string=>sprintf('synthetic.%02d',$i),range(1,19));
$many=implode("\n",array_map(static fn(string $label):string=>'- 1 '.$label,array_reverse($labels)));
$summary=westy_mac_services_summary($many);
mac_check(str_contains($summary,implode(', ',array_slice($labels,0,15))) && str_contains($summary,'and 4 more')
    && !str_contains($summary,'synthetic.16'),'show the first fifteen sorted labels and exact remainder');
$apple=westy_mac_services_summary(str_replace('synthetic.','com.apple.',$many));
mac_check(str_contains($apple,'19 Apple services') && str_contains($apple,'com.apple.05') && !str_contains($apple,'com.apple.06'),'five Apple examples only');
$none=westy_mac_services_summary("- 0 synthetic.a\r\n- -0 synthetic.b\n...[truncated]");
mac_check(str_contains($none,'no failed service at this moment') && str_contains($none,'alert may clear by itself')
    && str_contains($none,'truncated'),'healthy and truncated are both explicit');
$garbage="PID Status Label\nnot-pid 2 bad\n- - synthetic.unknown\n- 2 <tag>\n- 2 extra field\n- 2 .starts.bad\n- +2 plus\n- 2 end\0\n- 2 ".str_repeat('x',129);
mac_check(westy_mac_services_summary($garbage."\n...[truncated]")===null,'garbage and marker alone cannot establish health');
mac_check(westy_mac_services_parse($garbage."\n- -1 good-label")['other']===['good-label'],'invalid rows cannot supply labels');
$long=[];
foreach (range(1,17) as $i) $long[]=sprintf('%03d',$i).str_repeat('x',125);
$summary=westy_mac_services_summary(implode("\n",array_map(static fn(string $label):string=>'1 -1 '.$label,$long)));
preg_match('/and (\d+) more/',$summary,$omitted);
mac_check(strlen($summary)<=2000 && count(array_filter($long,static fn($label)=>str_contains($summary,$label)))+(int)$omitted[1]===17
    && str_contains($summary,'technician'),'long labels leave room for the complete handoff and omission count');
$end="\n- 1 edge.service\n- 7 synthetic.cut\n...[truncated]";
$limit=str_repeat('x',65536-strlen($end)).$end;
$edge=westy_mac_services_summary($limit);
mac_check(str_contains($edge,'edge.service') && str_contains($edge,'truncated') && !str_contains($edge,'synthetic.cut')
    && str_contains($edge,'1 service with'),'at 64 KiB a valid-looking partial label before the marker is neither counted nor named');
mac_check(westy_mac_services_summary("- 2 synthetic.partial\n...[truncated]")===null,'a truncated row alone cannot establish a result');
mac_check(westy_mac_services_summary($limit.'x')===null,'refuse output outside the native contract');
echo "Mac service parser and handoff checks passed.\n";
