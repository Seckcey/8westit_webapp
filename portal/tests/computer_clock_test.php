<?php
declare(strict_types=1);
require_once __DIR__.'/../lib/computer_clock.php';
require_once __DIR__.'/../lib/inventory.php';
$checks=0;
function clock_check(bool $ok,string $label):void { global $checks; $checks++; if(!$ok)throw new RuntimeException($label); }
$now=strtotime('2026-07-01T12:00:00Z');
$raw=['schema'=>'milepost.computer_clock.v1','timezone_kind'=>'windows','timezone_id'=>'Pacific Standard Time',
    'utc_offset_seconds'=>-25200,'supports_dst'=>true,'observed_at'=>'2026-07-01T12:00:00Z'];
$project=static fn($value,$received='2026-07-01 12:00:00',$at=null)=>mp_computer_clock_projection($value,$received,$at??$now);
$pacific=$project($raw);
clock_check($pacific['timezone']==='America/Los_Angeles','Windows ID maps to endpoint zone');
clock_check($pacific['server_now']==='2026-07-01T12:00:00Z','UTC receipt preserved');
$zone=new DateTimeZone($pacific['timezone']);
clock_check((new DateTimeImmutable('2026-01-01T12:00:00Z'))->setTimezone($zone)->format('H:i P')==='04:00 -08:00','winter DST offset uses event instant');
clock_check((new DateTimeImmutable('2026-07-01T12:00:00Z'))->setTimezone($zone)->format('H:i P')==='05:00 -07:00','summer DST offset uses event instant');
clock_check((new DateTimeImmutable('2026-03-08T09:59:00Z'))->setTimezone($zone)->format('H:i P')==='01:59 -08:00','before spring transition');
clock_check((new DateTimeImmutable('2026-03-08T10:00:00Z'))->setTimezone($zone)->format('H:i P')==='03:00 -07:00','spring missing hour');
clock_check((new DateTimeImmutable('2026-11-01T08:30:00Z'))->setTimezone($zone)->format('H:i P')==='01:30 -07:00','first fall hour offset explicit');
clock_check((new DateTimeImmutable('2026-11-01T09:30:00Z'))->setTimezone($zone)->format('H:i P')==='01:30 -08:00','second fall hour offset explicit');
$eastern=$project(array_replace($raw,['timezone_id'=>'Eastern Standard Time','utc_offset_seconds'=>-14400]));
clock_check($eastern['timezone']==='America/New_York','different selected endpoint stays distinct');
$utc=$project(array_replace($raw,['timezone_id'=>'UTC','utc_offset_seconds'=>0,'supports_dst'=>false]));
clock_check($utc!==null && (new DateTimeZone($utc['timezone']))->getOffset(new DateTimeImmutable('@'.$now))===0,'actual UTC endpoint is valid');
$india=$project(array_replace($raw,['timezone_kind'=>'iana','timezone_id'=>'Asia/Kolkata','utc_offset_seconds'=>19800,'supports_dst'=>false]));
clock_check($india['timezone']==='Asia/Kolkata','IANA half-hour zone accepted without guessing');
foreach ([null,[],array_replace($raw,['timezone_id'=>'Made Up Zone']),array_replace($raw,['timezone_id'=>['UTC']]),
    array_replace($raw,['observed_at'=>'2026-02-30T12:00:00Z']),array_replace($raw,['utc_offset_seconds'=>true]),
    array_replace($raw,['utc_offset_seconds'=>-28800]),array_replace($raw,['supports_dst'=>false]),
    array_replace($raw,['observed_at'=>'2026-07-01T12:06:00Z'])] as $bad) clock_check($project($bad)===null,'unusable clock falls back');
clock_check($project($raw,'2026-07-01 12:00:00',$now+28801)===null,'stale zone not claimed current');
clock_check($project($raw,'2026-07-01 12:00:31')===null,'future receive time rejected');
clock_check($project($raw,'2026-02-30 12:00:00')===null,'invalid receive date rejected');
$before=date_default_timezone_get();date_default_timezone_set('Asia/Tokyo');
clock_check($project($raw)===$pacific,'server timezone cannot change endpoint conversion');date_default_timezone_set($before);
clock_check(!array_key_exists('injected',mp_computer_clock_normalize($raw+['injected'=>'ignore'])),'unknown fields removed');
clock_check(mp_inventory_normalize(['computer_clock'=>$raw])['computer_clock']===$raw,'routine inventory retains clock evidence');
clock_check(!isset(mp_inventory_normalize(['computer_clock'=>['bad'=>'data']])['computer_clock']),'bad optional evidence does not break inventory');
clock_check(!isset(mp_inventory_normalize([])['computer_clock']),'legacy inventory remains valid');
clock_check(mp_computer_clock_format('2026-11-01 08:30:00',$pacific)==='2026-11-01 01:30:00 -07:00 (America/Los_Angeles)','human receipt formats DST event offset');
clock_check(mp_computer_clock_format('2026-11-01 09:30:00',$pacific)==='2026-11-01 01:30:00 -08:00 (America/Los_Angeles)','repeated hour stays distinguishable');
clock_check(str_contains(mp_computer_clock_format('2026-07-01 12:00:00',null),'UTC (computer timezone unavailable)'),'human UTC fallback explicit');
clock_check(mp_computer_clock_format('2026-07-01',$pacific)==='Time unavailable','calendar date is not an instant');
clock_check(str_contains(mp_computer_clock_grounding($pacific,$now),'2026-07-01 05:00:00 -07:00'),'model gets deterministic selected-computer time');
clock_check(str_contains(mp_computer_clock_grounding(null,$now),'label all human-readable timestamps UTC'),'model unknown-zone fallback explicit');
echo "$checks computer clock checks passed\n";
