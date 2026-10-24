# Backlog board dependency security

## Undici patch, October 23, 2026

The board's development and synthetic-preview dependency graph is:

```text
it365-internal-backlog-board
└─ miniflare@4.20260730.0 (development dependency)
   └─ undici@7.30.1 (Miniflare-scoped override; previously 7.29.1)
```

Miniflare declares the exact parent constraint `undici: 7.28.0`. Retaining the
existing parent and updating its existing scoped override avoids changing the
unrelated workerd/tool dependency graph. This is not a package-wide override.
Only the Undici lock record changes; no graph nodes are added or removed.

Upstream identifies 7.30.1 as the patched 7.x release for all three advisories:

- [CVE-2026-109869 / GHSA-xjj6-f33q-929c](https://github.com/nodejs/undici/security/advisories/GHSA-xjj6-f33q-929c): unhandled error on excessive content encodings.
- [CVE-2026-109924 / GHSA-4qv8-2p9j-2685](https://github.com/nodejs/undici/security/advisories/GHSA-4qv8-2p9j-2685): unbounded EventSource parser memory.
- [CVE-2026-109841 / GHSA-f72v-6w45-q472](https://github.com/nodejs/undici/security/advisories/GHSA-f72v-6w45-q472): subresource-integrity algorithm case bypass.

The lockfile retains npm's published tarball integrity for 7.30.1:
`sha512-03KrMbjIFDWQR5RNPrSw3bd1r12JpyFQl9/yxjUbJtqkjmllqC5lFjZh6ujeuJCKr8EOQvRW872Oy/az+nLYxg==`.

## Build and publication boundary

`preview-server.mjs` and the server tests import Miniflare to run the Worker
against disposable synthetic D1 data. The production build instead starts at
`server/worker.js`, embeds the Vite client assets, and emits `dist/server/index.js`
plus hosting/schema files. The preview adapter and installed `node_modules` are
not published by that build.

Before/after qualification used two disposable copies of base commit
`5745bbb766b098a74232925a9abdeb4234802e94`, differing only in the two package
manifests. Both were installed with `npm ci --ignore-scripts` and built with
`npm run build`. Disposable instrumentation enabled esbuild's metafile output;
the repository's build script was unchanged. Both Worker input lists contain
only the embedded assets and board source modules, with no Miniflare or Undici.
Every emitted `dist` file is byte-identical before and after the patch, including:

- Worker SHA-256: `89ecef03b2254013e2097cd19b945ab69d36bb566df1c2d0c608b53fbce02d3b`.
- Client JavaScript SHA-256: `a737b5ac88fd4ecd7c768149f87e400a1124b49d84cd5bcb87f33fd687172d80`.

This patch repairs installed development/preview tooling. It does not establish
that the hosted Site was running vulnerable Undici, and requires no Site
republication. No live Site version, private audience, authentication, plans,
database, immutable MP-PRE evidence, revisions, idempotency or planning dates
are changed. Live hosted-runtime inspection and owner acceptance are separate
from the synthetic checks below.

## Qualification

Run from this directory in an isolated Coastline container, with the existing
heavy-test mutex and task-specific resources:

```sh
npm ci --ignore-scripts
npm ls undici --all
npm audit
npm test
npm run build
npm run test:server
npm run test:ui
```

The October 23 run used Node 24.18.0, npm 11.16.0, Playwright 1.64.0 and an
explicit Chrome for Testing 151.0.7922.34 executable in an existing disposable
QA image. The baseline audit reported two vulnerable package records; the
patched audit reported zero vulnerabilities. All existing tests passed: 35 model,
15 server and 17 browser tests. The task container and remote test directory were
removed and the existing mutex released without changing its inode. All test
owners/data are synthetic; no live plan was used.
