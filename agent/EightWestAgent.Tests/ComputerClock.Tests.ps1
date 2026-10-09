$ErrorActionPreference = 'Stop'
Add-Type -Path (Join-Path $PSScriptRoot '../EightWestAgent/ComputerClock.cs')
$zone = [TimeZoneInfo]::FindSystemTimeZoneById('Pacific Standard Time')
$summer = [EightWest.Agent.ComputerClock]::Snapshot($zone,[DateTimeOffset]::Parse('2026-07-01T12:00:00Z'))
$winter = [EightWest.Agent.ComputerClock]::Snapshot($zone,[DateTimeOffset]::Parse('2026-01-01T12:00:00Z'))
if ($summer.timezone_id -ne 'Pacific Standard Time' -or $summer.timezone_kind -ne 'windows' -or $summer.utc_offset_seconds -ne -25200 -or $winter.utc_offset_seconds -ne -28800) { throw 'Endpoint DST evidence mismatch' }
if ($summer.observed_at -ne '2026-07-01T12:00:00Z' -or -not $summer.supports_dst) { throw 'UTC evidence was changed' }
$utc = [EightWest.Agent.ComputerClock]::Snapshot([TimeZoneInfo]::Utc,[DateTimeOffset]::Parse('2026-07-01T12:00:00Z'))
if ($utc.utc_offset_seconds -ne 0 -or $utc.supports_dst) { throw 'UTC endpoint mismatch' }
$fixed = [TimeZoneInfo]::CreateCustomTimeZone('Custom local zone',[TimeSpan]::FromMinutes(330),'Custom','Custom')
$custom = [EightWest.Agent.ComputerClock]::Snapshot($fixed,[DateTimeOffset]::Parse('2026-07-01T12:00:00Z'))
if ($custom.timezone_id -ne 'Custom local zone' -or $custom.utc_offset_seconds -ne 19800 -or $custom.supports_dst) { throw 'Custom zone must remain literal evidence' }
if ($null -ne [EightWest.Agent.ComputerClock]::Snapshot($null,[DateTimeOffset]::UtcNow)) { throw 'Missing zone guessed' }
Write-Output '5 endpoint clock scenarios passed; no clock or timezone changed.'
