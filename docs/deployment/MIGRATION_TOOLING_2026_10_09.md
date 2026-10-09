# Migration tooling corrections for the 1.26.14 release

The reviewed tooling candidate corrects two verification defects. It changes no
migration SQL, payload checksum, schema, live database, endpoint permissions or
existing job history. Implementation is Claude task
`T-20261009-05-g50-migration-tooling`, head
`919266d4d63cb6fbbad9c1d5b694eefc92265ea7`, based on
`beb6465526556e10504326bcacaedc9e5b81c057`.

The Bitdefender deployment verifier now reads and compares the actual
`GENERATION_EXPRESSION` of `active_agent_id`, in addition to its stored-generated
flag. Its expected expression releases the endpoint in exactly `succeeded`,
`failed`, `canceled` and `unknown` states. Other columns must have no generation
expression. Changed terminal states, swapped branches, another source column,
another charset or an absent expression produce a mismatch. The comparison uses
the pinned MySQL 8.0 representation; an unexpected server representation is
reported as drift, rather than certified as the expected schema.

The older `phase6_1c_jobs_enum` applier now reads the current type, nullability and
default before its sixteen-value ALTER. Only the exact fourteen-value pre-state
or sixteen-value post-state, with `NOT NULL DEFAULT 'powershell'`, is compatible.
An ENUM with the same sixteen values followed by newer values, including the
seventeen-value Bitdefender and nineteen-value native-operation definitions,
exits nonzero with `SUPERSEDED`, without DDL or a success receipt. Other unexpected
definitions exit with `REFUSED`. The migration SQL and existing exact post-state
verification remain unchanged; a superseded state is not credited as exact S1.

The remote shell wrapper remains unchanged. It can still take its normal backup
before the applier returns `SUPERSEDED` or `REFUSED`, and its historical comment
that any ENUM is a valid starting point is inaccurate for this corrected applier.
The before-backup refusal portion of M43-01 therefore remains open for the
wrapper's owner. Existing migration serialization remains necessary because
column inspection and ALTER are separate statements. No live migration should
be run merely to validate these source changes.

At the exact implementation head, main independently passed four changed-PHP
syntax checks, 35 pure Bitdefender verifier assertions, 31 pure ENUM fixture
assertions and 15 focused Node tests with zero skipped cases. The fixtures use
synthetic data and make no database connection. The existing MySQL-backed
`portal/tests/bitdefender_deployments_migration_mysql_test.php` is unchanged and
must pass in candidate CI to establish the real server-expression representation.
These local results are source evidence, not production application, signing,
laptop acceptance or closure of the wider G50 findings.

