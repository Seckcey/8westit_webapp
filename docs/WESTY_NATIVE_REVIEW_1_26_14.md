# Westy 1.26.14 native candidate review

Status on October 9, 2026: reviewed source and focused local Windows checks;
release, signing, installation and laptop acceptance remain pending.

Claude task T-20261009-03-westy-next-release-control W3 authored three commits
over `220dfcde11b186c85529f6706c1082c7683c5084`, ending at
`6e6e74649841b883fabb11f9b009d31608562768`. The superintendent integrated those
commits unchanged over main `e20d6366a61964a1ccde910ae0b22faa79619a78` in its
isolated `codex/westy-12614-native-integration` branch. Tested source head:
`cc7aa50c5b749b09c754f660d75782826e3ad2e3`. All eight changed source/test files
match the reviewed Claude head byte for byte. Subsequent documentation changes
do not change those tested files.

The repairs cover bounded desktop-read contention, truthful preflight and
post-capture results, atomic Unicode character delivery and partial-input key
release, startup readiness and local text readback, and reachable Companion
window placement. Existing Stop, target identity and uncertain-result semantics
remain in place. No schema, wire contract, installer version or private signing
policy changed in this source slice.

## Checks actually run by the superintendent

The five checks ran on October 9 on Windows in the isolated integration
checkout, using .NET SDK 10.0.303. No laptop installer or customer session was
used.

| Existing check | Result |
| --- | --- |
| Release build of `agent/WestyDesktop/WestyDesktop.csproj` | PASS, zero warnings/errors |
| `dotnet run` for `agent/WestyDesktop.Tests/WestyDesktop.Tests.csproj` | PASS, 306 assertions |
| Release build of `agent/WestyDesktop.Windows.Tests/WestyDesktop.Windows.Tests.csproj` | PASS, zero warnings/errors |
| Windows fixture executable with an isolated output directory | PASS, 50 launch/window assertions |
| Windows fixture `--takeover` against the built Companion | PASS, 28 production callback/input assertions; recording sender, no injected OS input |

Logs and synthetic images are retained in the superintendent's
`native-12614-checks` evidence directory. The callback fixture exercises the
production assembly's paths through reflection and a recording sender. These
checks establish source and fixture behavior, not an actual Chrome navigation
or Store Notepad edit.

## Dependencies and remaining limits

Safeharbor PR #199, merged as `397b78c5c233cd308b64cab461815cf9f1da0976`,
preserves delivered-versus-verified action reasons. Its compatible runtime cut
must precede the new native producer; GitHub merge alone is not deployment.

The original incident trigger is unproven: slow Chrome UI Automation, delayed
Store Notepad translation, and monitor/DPI changes are hypotheses. An unavailable
window inventory still needs a separately acknowledged backend/native response
lane. Long typing may starve the current UI-thread lease timer; that is a
diagnosis item, not a demonstrated incident cause or an implemented timer fix.
Startup/reconnect and task-end lifecycle work remain separate pending claims.

Text readback uses before/after occurrence counts in existing local captures.
It does not export editor content. Autocorrection or delayed application of
input can produce a mismatch; content beyond 65,536 characters is unavailable.
Key chords retain their existing behavior. Window fixtures are DPI-unaware;
real monitor changes and ordinary-input/Stop/task-end acceptance are Frankie's
post-release checks.

The accepted recovery backup, frozen 1.26.13 release, held security work and
unknown job 4446 remain unchanged. No new backup or broad test was performed.
