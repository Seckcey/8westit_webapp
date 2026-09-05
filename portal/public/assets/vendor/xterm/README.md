# xterm.js vendored asset

This directory contains the browser-ready terminal emulator used by Milepost's
Phase 6.4 real-time terminal (`terminal.php` + `assets/js/terminal.js`). The files
are copied byte-for-byte from the pinned npm packages below. No CDN or runtime
package manager is required — the portal is plain PHP with no front-end build step.

| File | Source package | SHA-256 |
|---|---|---|
| `xterm.js` | `@xterm/xterm` 5.5.0 (`lib/xterm.js`, UMD) | `1f991ac3b4b283ebf96e60ae23a00a52765dd3a2e46fa6fdda9f1aab032f7495` |
| `xterm.css` | `@xterm/xterm` 5.5.0 (`css/xterm.css`) | `ba8e6985669488981ccf40c0cefe3aba80722cb6c92de7ad628b0bd717faf2b6` |
| `xterm-addon-fit.js` | `@xterm/addon-fit` 0.10.0 (`lib/addon-fit.js`, UMD; peer `@xterm/xterm` ^5.0.0) | `bdaefa370b1bfc42ee88d46fe6072400902a4d4b2d45cd93438dda9b23c97089` |
| `LICENSE.txt` | `@xterm/xterm` 5.5.0 (`LICENSE`, MIT) | `b569f629d00f2626a8100df2a1798210535621e42164dfd426a6fe5aac7b0ccd` |

- Upstream: <https://github.com/xtermjs/xterm.js>
- Versions: `@xterm/xterm` **5.5.0**, `@xterm/addon-fit` **0.10.0** (version-pinned;
  the page references each file with a matching `?v=` cache-buster)
- License: MIT. See `LICENSE.txt`.

Browser globals after loading: `Terminal` (from `xterm.js`) and
`FitAddon.FitAddon` (from `xterm-addon-fit.js`). Both are the packages' standard
UMD builds, verified to load and construct headlessly before vendoring.
