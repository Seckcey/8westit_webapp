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

echo "\n" . ($fail === 0 ? 'PATCH SCHEDULE TESTS PASSED' : 'PATCH SCHEDULE TESTS FAILED') . " ($pass pass, $fail fail)\n";
exit($fail === 0 ? 0 : 1);
