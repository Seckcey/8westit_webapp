/*
  Milepost — Phase 5 (Modern Remote Tools & Technician UX), Tier A: Governed Quick Actions seed.

  The tool_actions / tool_invocations tables + jobs.tool_action_id ALREADY EXIST (2026-06-30_phase1_realtime.sql).
  This migration only:
    (1) adds a short human `description` column to tool_actions (run-once structural change), and
    (2) SEEDS a fixed, code-reviewed starter catalog of READ + STANDARD actions (idempotent).

  NO destructive actions in this first pass. NO free-text params (only a fixed enum param on
  get-service-status). Admins may enable/disable seeded actions; custom action authoring is out of scope.

  MySQL 8.0.46 / Percona compatible: plain ALTER (no MariaDB-only IF NOT EXISTS). The seed uses
  INSERT ... ON DUPLICATE KEY UPDATE so re-running the seed block is idempotent (safe to re-apply).

  HOW TO RUN: cPanel > phpMyAdmin > select the DB (qygiabte_8westit_webapp) > Import > this file > Go.
*/

SET NAMES utf8mb4;
SET time_zone = '+00:00';

/* (1) Run-once: add a short description shown in the technician UI. */
ALTER TABLE tool_actions
  ADD COLUMN description VARCHAR(255) NOT NULL DEFAULT '' AFTER display_name;

/* (2) Idempotent seed. tier: read = info only, standard = safe non-destructive change.
       requires_approval=0 (no confirm needed for these safe actions); max_blast_radius=1 (single device). */
INSERT INTO tool_actions (id, display_name, description, job_type, payload_tmpl, params_schema, tier, max_blast_radius, requires_approval, is_enabled) VALUES
 ('ipconfig-all',      'IP configuration',   'Show full network configuration (ipconfig /all).',
    'cmd',        'ipconfig /all',
    '{"type":"object","additionalProperties":false,"properties":{},"required":[]}', 'read', 1, 0, 1),
 ('disk-space',        'Disk space',         'List fixed drives with used/free space.',
    'powershell', 'Get-PSDrive -PSProvider FileSystem | Select-Object Name,@{n=''UsedGB'';e={[math]::Round((($_.Used)/1GB),1)}},@{n=''FreeGB'';e={[math]::Round((($_.Free)/1GB),1)}} | Format-Table -AutoSize',
    '{"type":"object","additionalProperties":false,"properties":{},"required":[]}', 'read', 1, 0, 1),
 ('last-boot',         'Last boot time',     'Show when the machine last booted.',
    'powershell', '(Get-CimInstance Win32_OperatingSystem).LastBootUpTime',
    '{"type":"object","additionalProperties":false,"properties":{},"required":[]}', 'read', 1, 0, 1),
 ('top-processes',     'Top processes',      'List the 15 highest-CPU processes.',
    'powershell', 'Get-Process | Sort-Object CPU -Descending | Select-Object -First 15 Name,Id,CPU,WS | Format-Table -AutoSize',
    '{"type":"object","additionalProperties":false,"properties":{},"required":[]}', 'read', 1, 0, 1),
 ('logged-on-users',   'Logged-on users',    'Show interactive/RDP sessions (query user).',
    'cmd',        'query user',
    '{"type":"object","additionalProperties":false,"properties":{},"required":[]}', 'read', 1, 0, 1),
 ('pending-reboot',    'Pending reboot?',    'Report whether a reboot is pending.',
    'powershell', '$p=$false; if (Get-Item ''HKLM:\\SOFTWARE\\Microsoft\\Windows\\CurrentVersion\\WindowsUpdate\\Auto Update\\RebootRequired'' -ErrorAction SilentlyContinue){$p=$true}; if (Get-Item ''HKLM:\\SOFTWARE\\Microsoft\\Windows\\CurrentVersion\\Component Based Servicing\\RebootPending'' -ErrorAction SilentlyContinue){$p=$true}; "RebootPending=$p"',
    '{"type":"object","additionalProperties":false,"properties":{},"required":[]}', 'read', 1, 0, 1),
 ('service-status',    'Service status',     'Show status/start type for a common Windows service.',
    'powershell', 'Get-Service -Name {{service}} | Select-Object Name,Status,StartType | Format-Table -AutoSize',
    '{"type":"object","additionalProperties":false,"required":["service"],"properties":{"service":{"type":"string","label":"Service","enum":["Spooler","Dnscache","W32Time","wuauserv","BITS","WinRM","LanmanServer","Netlogon"]}}}', 'read', 1, 0, 1),
 ('flush-dns',         'Flush DNS cache',    'Clear the DNS resolver cache (ipconfig /flushdns).',
    'cmd',        'ipconfig /flushdns',
    '{"type":"object","additionalProperties":false,"properties":{},"required":[]}', 'standard', 1, 0, 1),
 ('gpupdate',          'Group Policy update','Re-apply computer Group Policy (gpupdate /force).',
    'cmd',        'gpupdate /target:computer /force',
    '{"type":"object","additionalProperties":false,"properties":{},"required":[]}', 'standard', 1, 0, 1),
 ('sync-time',         'Resync system time', 'Resynchronize the Windows time service (w32tm /resync).',
    'cmd',        'w32tm /resync',
    '{"type":"object","additionalProperties":false,"properties":{},"required":[]}', 'standard', 1, 0, 1)
ON DUPLICATE KEY UPDATE
  display_name     = VALUES(display_name),
  description      = VALUES(description),
  job_type         = VALUES(job_type),
  payload_tmpl     = VALUES(payload_tmpl),
  params_schema    = VALUES(params_schema),
  tier             = VALUES(tier),
  max_blast_radius = VALUES(max_blast_radius),
  requires_approval= VALUES(requires_approval);
