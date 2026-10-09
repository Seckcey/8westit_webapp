# Westy Companion branding

The Windows Companion uses the authentic horizontal Westy logo in its native
header and the original Westy mascot for its executable, window and tray icon.
Its window title and tray tooltip are **Westy Companion**. The artwork is bundled
with the app, so the native identity remains visible before sign-in and offline.
The shared Milepost portal avatar is unchanged.

## Source and reproduction

Source library: [8 West Ventures, LLC — 8WestWesty](https://ggitsecuritycom.sharepoint.com/sites/8WestVenturesLLC/8WVCorporateDocuments/Branding%20Assets/8WestWesty).
The library/site and both files were verified through the SharePoint connector
on October 8, 2026 Pacific. Downloaded file bytes matched the synced library copies.

| Original file | Dimensions | SHA-256 |
| --- | --- | --- |
| `westy-horizontal-logo-v1.png` | 2172 × 724, RGBA | `77495b2260a478ebdd5cc1c92bda1b6748e2df1f041e44227ad18218ff049ab4` |
| `westy-animation-poses/westy-1.png` | 512 × 512, RGBA | `86300229fb0792f20e67ca0bb3e9be7c4decb3a43c059f05ebd098256cb6df35` |

Exact originals are retained under `agent/WestyDesktop/Branding/`. No replacement
artwork, cropping, recoloring or background removal was performed. The original
alpha transparency is retained. `westy.ico` packages the square mascot at 16, 20,
24, 32, 40, 48, 64, 128 and 256 pixels as 32-bit PNG frames, using System.Drawing
HighQualityBicubic interpolation and HighQuality pixel offset. Its SHA-256 is
`453899ae368467c6576144ce9c5693e307d95769ce127877a0f3faa0214c5fff`.
The header uses proportional Zoom rendering rather than stretching the artwork.

## Validation and release boundary

Build `agent/WestyDesktop/WestyDesktop.csproj` and
`agent/WestyDesktop.Windows.Tests/WestyDesktop.Windows.Tests.csproj` in Release.
Run the Windows test executable with an output directory to retain normal-launch
and compact reconnect screenshots. The harness verifies the original logo
dimensions, transparency, icon resource, product title and layout along with its
existing launch/reopen/control assertions. Run `WestyDesktop.Tests` for the
unchanged desktop contract assertions and the repository Node guard suite.
`agent/installer/tests/Test-WestyIcon.ps1` pins the original mascot SHA-256,
derives its expected 256-pixel image with the documented scaling, and preserves
the nine-size, transparency, executable/runtime-frame and compiled-MSI shortcut
checks. The unsigned installer architecture harness passed those checks and its
existing negative controls. The initial hosted attempt failed because the ICO
omitted 20- and 40-pixel frames; that failure is retained in PR #642 history.

The embedded Safeharbor Companion workspace has a separate presentation change
in `Seckcey/8_west_helpdesk`; both source changes need coordinated release review.
This change does not modify pairing, permissions, execution, recovery, Stop,
signing policy, version pins, or the signed 1.26.11 package. A subsequent reviewed
version/package is required to deliver the native branding. Building this source
does not establish a signed release, deployment or laptop acceptance.
