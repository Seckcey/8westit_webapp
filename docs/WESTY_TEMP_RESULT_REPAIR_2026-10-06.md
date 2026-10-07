# Temporary-file result repair

The Windows temporary-file preview could finish with exit code zero while Westy
reported that its result needed review. Windows PowerShell's first-use module
progress was serialized to stderr as CLIXML; the existing service runner combines
stdout and stderr, so the result was no longer one JSON document.

The server-owned temporary-file script now suppresses progress before loading
modules, matching the health-check producer. Warnings and errors remain visible.
The result decoder is unchanged: it requires the whole output to be one bounded,
fresh document with exactly the expected fields. It does not extract JSON from
mixed output or reinterpret old failed operations as successful.

No schema, configuration, service binary or installer change is required. Deploy
the source through the normal coordinated Milepost release. Existing queued
operations bind their script hash and cannot silently acquire the new script.
After deployment request a new preview; do not replay or adopt the failed preview.
Any deletion still requires approval of the new unchanged manifest. Rollback is
the previous reviewed server script; it does not undo a completed cleanup.

Validation includes the actual unchanged JobRunner and Windows PowerShell 5.1 on
an owned synthetic temporary directory. The negative control reproduces the
exit-zero mixed stream. The corrected preview and cleanup yield valid JSON;
changed inventories fail without deleting files, and locked files, hard links,
fresh files, subdirectories and root junctions retain their existing protections.
The PHP regression rejects mixed streams, duplicates, malformed or stale results,
wrong types and execution/delivery mismatches. The normal customer health-result
test also runs this regression, and the existing Windows cleanup CI step now uses
the actual service runner. These tests are source evidence, not real-endpoint
acceptance or proof that the user's cleanup has completed.

For the optional cross-runtime check, pass an owned evidence directory to
`portal/tests/customer_system_temp_test.ps1 -EvidenceDirectory ...`, then set
`MILEPOST_TEST_TEMP_WIRE_DIR` to it while running
`php portal/tests/customer_health_result_test.php`. Evidence contains synthetic
output only. The usual `customer_health_wire_test.ps1` independently covers the
shared follow-up verification producer.
