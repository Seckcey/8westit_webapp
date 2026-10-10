# Private Westy Full 1.26.18

Status: release preparation. No signed artifact, installation or acceptance is
claimed by this preparation record. The target remains only 8WV-FRANKIE.

This patch contains the current browser-address and pointer-confirmation fixes:

- A complete ordinary browser document takes priority over unfocused browser
  address fields. Actual controller documents and incomplete observations retain
  their existing handling.
- Pointer markers fit within the 32 bits preserved by the observed Windows
  mouse path, allowing delivered clicks to retain their confirmation. Partial
  or unknown delivery remains truthful; uncertain clicks are not replayed.
- Failed pointer batches close before diagnostic logging. Existing approved
  failure records retain bounded, content-free cause information.

Frozen worker sources are browser `3e30401592709ba4a32beea61d521b8c6809a8c4`
and pointer `76aa940d907b72b74276e38a915aaf0454ed95f1`. MAIN mechanically combined
them as `411deb20894e84d93781eb7293f02fc318ad1ea9`; both diagnostic methods were
preserved by the automatic merge. Release version/source bindings are pending.

Existing evidence includes 373 browser contract assertions, 41 pointer
confirmation assertions, 64 pointer boundary assertions and clean native
builds. The original source reproduces both corrected source defects. The
local Windows marker observation is separate from laptop acceptance.

The single read-only laptop browser probe already completed before the owner's
hold arrived. Its 11:14:37-38 PDT snapshot classified the Example Domain window
as available and the controller window as excluded under both versions. It did
not reproduce the earlier browser failure or establish that the browser fix
resolves it. No additional probe or live task was run after the hold.

The owner directed no additional checks, tooling or manual test rounds. MAIN
will finish this patch through the existing private release process, then stop
until Frankie responds. The accepted backup remains sufficient, unknown job
4446 and earlier uncertain clicks remain untouched, and other development stays
on hold. No fleet publication or broader release is authorized.

Actual signing, artifact identity, delivery and the final stopping state will be
recorded here when established. Frankie owns the next live acceptance results.
