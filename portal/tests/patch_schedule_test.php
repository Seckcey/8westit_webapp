<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/patch_schedule.php';

$pass = 0; $fail = 0;
function ps_check(bool $ok, string $name): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "ok   - $name\n"; }
    else { $fail++; echo "FAIL - $name\n"; }
}

$now = strtotime('2026-08-12 12:00:00 UTC'); // Wednesday, day 12
ps_check(patch_schedule_due_slot(['recurrence'=>'daily','at_time'=>'03:00:00','last_run_at'=>null], $now) === '2026-08-12 03:00:00', 'daily slot is due after its UTC time');
ps_check(patch_schedule_due_slot(['recurrence'=>'daily','at_time'=>'13:00:00','last_run_at'=>null], $now) === null, 'daily slot is not due before its time');
ps_check(patch_schedule_due_slot(['recurrence'=>'weekly','at_time'=>'03:00:00','dow'=>3,'last_run_at'=>null], $now) === '2026-08-12 03:00:00', 'weekly slot is due on matching weekday');
ps_check(patch_schedule_due_slot(['recurrence'=>'weekly','at_time'=>'03:00:00','dow'=>4,'last_run_at'=>null], $now) === null, 'weekly slot refuses the wrong weekday');
ps_check(patch_schedule_due_slot(['recurrence'=>'monthly','at_time'=>'03:00:00','dom'=>12,'last_run_at'=>null], $now) === '2026-08-12 03:00:00', 'monthly slot is due on matching day');
ps_check(patch_schedule_due_slot(['recurrence'=>'monthly','at_time'=>'03:00:00','dom'=>11,'last_run_at'=>null], $now) === null, 'monthly slot refuses the wrong day');
ps_check(patch_schedule_due_slot(['recurrence'=>'daily','at_time'=>'03:00:00','last_run_at'=>'2026-08-12 03:00:00'], $now) === null, 'a claimed slot cannot fire twice');
ps_check(patch_schedule_due_slot(['recurrence'=>'daily','at_time'=>'03:00:00','enabled_at'=>'2026-08-12 11:59:00','last_run_at'=>null], $now) === null, 'enabling after today schedule does not trigger an immediate catch-up');
ps_check(patch_schedule_due_slot(['recurrence'=>'daily','at_time'=>'bad','last_run_at'=>null], $now) === null, 'malformed time fails closed');
ps_check(patch_schedule_due_slot(['recurrence'=>'hourly','at_time'=>'03:00:00','last_run_at'=>null], $now) === null, 'unknown recurrence fails closed');

foreach ([false, true] as $recurring) {
    ps_check(patch_ring_may_advance($recurring, 1440, false, []), 'an empty ring advances immediately');
    ps_check(!patch_ring_may_advance($recurring, 1440, false, ['verified'=>1]), 'an occupied ring must bake');
    ps_check(!patch_ring_may_advance($recurring, 1440, true, ['installing'=>1]), 'an in-flight install holds its ring');
    ps_check(patch_ring_may_advance($recurring, 1440, true, ['verified'=>3,'failed'=>1]), 'a terminal baked ring can advance');
    foreach (['pending','installed'] as $waiting) {
        ps_check(patch_ring_may_advance($recurring, 1440, true, [$waiting=>1]) === $recurring, "$waiting holds only an ordinary baked ring");
        ps_check(!patch_ring_may_advance($recurring, 0, true, [$waiting=>1]), "zero bake keeps the ordinary rule for $waiting");
    }
}

$standard = patch_default_schedule_spec();
ps_check($standard === [
    'name'=>'Standard weekly updates', 'scope_type'=>'client', 'window_id'=>null, 'ring_order'=>['canary','early','broad'],
    'recurrence'=>'weekly', 'dow'=>3, 'dom'=>null, 'at_time'=>'18:00:00', 'advance_after_min'=>1440, 'max_failure_pct'=>20,
    'is_enabled'=>1, 'is_default'=>1, 'created_by'=>null,
], 'standard schedule has the reviewed workstation stages, timing and defaults');
$slot = '2026-12-02 18:00:00';
foreach (['2026-12-01 18:00:00'=>null, '2026-12-02 17:59:59'=>null, $slot=>$slot, '2026-12-02 23:59:59'=>$slot] as $when=>$expected) {
    ps_check(patch_schedule_due_slot($standard, strtotime($when.' UTC')) === $expected, "standard schedule at $when UTC");
}
ps_check(patch_schedule_due_slot($standard + ['last_run_at'=>$slot], strtotime($slot.' UTC') + 3600) === null, 'late Wednesday tick cannot repeat the slot');
ps_check(patch_schedule_due_slot($standard + ['enabled_at'=>'2026-12-02 18:00:01'], strtotime($slot.' UTC') + 3600) === null, 'creation after the slot waits for next Wednesday');

echo "\n" . ($fail === 0 ? 'PATCH SCHEDULE TESTS PASSED' : 'PATCH SCHEDULE TESTS FAILED') . " ($pass pass, $fail fail)\n";
exit($fail === 0 ? 0 : 1);
