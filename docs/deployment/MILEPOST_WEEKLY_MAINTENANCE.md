# Milepost weekly maintenance

Scheduled scripts use the scheduled-script master switch, the individual schedule switch and current approvals for both the schedule and the saved script. A global schedule targets the active tenant's devices. Before claiming a due run, the dispatcher validates the approved script snapshot and filters out archived devices, devices whose OS or reported capability cannot deliver that language, and devices with a current cleanup Stop applicable to that payload. A Stop follows the current device and customer identity. Unrelated commands remain eligible.

Saved scripts can queue PowerShell and CMD through the Windows polling contract. Linux and macOS native operations use their own job types and delivery contracts. A raw Bash or other library-only script is ineligible for scheduled dispatch. An eligible offline device can receive a queued job when it next polls, subject to the existing claim and expiry rules.

An empty runnable set logs `skipped` and leaves `last_run_at` and the script's run count as they were. A refusal during job creation logs `internal_error` and rolls back the claim, job inserts and run-count changes for that schedule. Job creation and polling enforce current authority and the applicable Stop again. Keep the cron output to its aggregate reason counts when collecting evidence.

## Tenant 1 weekly Windows temp cleanup

- Confirm schedule 6 still points to script 2, is global within tenant 1, and is scheduled for Tuesday at 03:00 UTC. Compare the saved body SHA-256 to `4f5215dac4bf8b3e04403d4d84a672855d23b8c06665fb6efee03a06c012eda5`. The approved script handles ordinary files older than 24 hours directly under `C:\Windows\Temp` and skips subfolders, links and locked files.
- Before activation, verify that the account named in the cron entry can traverse the directory path and write to the exact destinations for standard output and errors. A failed shell redirection prevents PHP from starting. Use a dedicated log location owned by the Milepost service account and keep the shared legacy log directory's access in place.
- After publishing the qualified dispatcher, check the cron is installed, the scheduled-script master switch is on, and both approvals are current. Read the tenant's current target eligibility and applicable Stops without claiming a run, then verify the individual schedule switch through the normal control.
- Observe the first normal due tick. Compare its aggregate outcome, the schedule timestamp, the script run-count change and the newly attributed jobs against the eligible devices at that tick. Use those new jobs' own completion records to verify endpoint execution. An on switch establishes configuration, and queued jobs establish dispatch.
- To contain a problem, turn off the individual schedule and verify the saved state. Keep the existing queue, Stop decisions and job history for reconciliation. Use the normal release rollback procedure if the dispatcher source must be reverted.
