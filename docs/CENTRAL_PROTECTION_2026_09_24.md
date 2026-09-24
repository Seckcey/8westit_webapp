# Central customer protection projection

Central's existing signed customer device service adds an optional `central.protection.v1` summary. `central_protection.php` uses the existing Security Gateway customer endpoint reader; no provider mutations, grants, schemas, agent files, Android/Linux/macOS settings or onboarding defaults change.

The latest exact customer/company receipt supplies a confirmed opaque endpoint identity only. Missing/unconfirmed/newer-incomplete or competing links fail closed, including rivals outside the requested page. Current evidence must come from the live normalized reader with exact company/mapping revision. It is never inferred from installation success. The link is re-read after the provider request; the outer device reader then rechecks device ownership and the account binding.

Output fields: `contract`, `state` (`current`, `attention`, `stale`, `unavailable`), `observed_at`, `installed`/`licensed`/`current` (`yes`, `no`, `unknown`), `policy` (`applied`, `not_applied`, `unknown`). No raw provider ID, hostname match or provider response reaches Central. Older consumers ignore the optional field; newer consumers render unavailable when it is absent.

Current requires complete evidence within 15 minutes, online/recent agent, update within 24 hours, active license, applied policy, enabled antimalware, no stale product/signatures and no reported malware. Stale positives are historical observations, not current assurance. Provider failure preserves the device list and returns unavailable.

Validation: `portal/tests/central_protection_test.php` exercises facts and the real tenancy query seam; `tests/repo/central_protection.test.js` includes it in repository CI. Coordinated Central MySQL tests exercise cross-customer/company responses, ambiguity, provider failure and link/device reassignment during reads. Existing Central device, customer deployment and Security Gateway tests remain required.

Release coordination: the concurrent task **Assess Linux and Android agents** owns the one combined current-main Milepost deployment and its source-bound agent publication. Central's task supplies its merged SHA and independently verifies the production service. Do not dispatch a competing release or modify that task's worktree. Rollback should revert only this projection when needed, preserving newer platform work and all tenant/provider configuration. No migration rollback is required.

Real enrollment, supplier rights, exact package, signing and test-computer acceptance remain gated. This read-only summary does not activate any of them.
