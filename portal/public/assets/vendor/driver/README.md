# Driver.js vendored asset

This directory contains the browser-ready files used by Milepost's first-run
onboarding tour. They are copied byte-for-byte from the `driver.js` 1.8.0
package installed in the Coastline workspace. No CDN or runtime package manager
is required.

| File | SHA-256 |
|---|---|
| `driver.js.iife.js` | `C6ADE0B831C6C043DAF480861208CD2FA45EA4AAC581CC8BB8E234281C011DDF` |
| `driver.css` | `D095D440021FCF133AD46D37F18A2745FB76440F14F5208D17E203C039F765C9` |
| `LICENSE.txt` | `EC3CE3A08736FEFD6A03A6D5B52B0705E6919FE06DE9D7BD3FB63DCFB492D76D` |

- Upstream: <https://github.com/nilbuild/driver.js>
- Version: `1.8.0`
- License: MIT, copyright Kamran Ahmed. See `LICENSE.txt`.

Milepost uses the IIFE distribution because the portal is plain PHP with no
front-end build step. The global factory is `window.driver.js.driver`.
