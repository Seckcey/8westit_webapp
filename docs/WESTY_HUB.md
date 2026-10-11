# Westy hub and running Companion version

The Milepost sidebar places **Westy** immediately below **Bitdefender** for the existing administrator and technician roles. `westy.php` collects the existing computer, active alert, saved diagnostic session, and task history entry points. Opening diagnostics or an alert queue keeps Westy selected in the sidebar.

Search finds non-archived computers in the signed-in operator's tenant. A selected computer is resolved again on the server before any history is read; a missing, retired, malformed, or other-tenant ID returns 404. Computer/client joins require the same tenant and exclude broken customer bindings. Selecting a computer filters the recent results; every destination retains its own existing authorization and execution checks.

The hub performs GET reads only. It creates no task, command, approval, provider request, permission policy, or customer login route. Customer and employee computer lists/actions remain on the existing signed customer service channel and Safeharbor interface, including assignment checks on lists and direct access. The hub does not activate employee schema or access.

- Computers: the first 100 search matches, with a notice to narrow a larger search.
- Alerts: the latest 200 actionable alerts from the existing Needs attention service, optionally filtered to the selected computer. This bounded sample is not a full alert count.
- Saved diagnostics: the latest 20 permitted diagnostic sessions, using the existing owner-or-administrator rule. Stored status is shown verbatim; session history is distinct from quick chat, whose recent replies are held by the existing chat window.
- Tasks & history: the latest 20 existing computer jobs, using the shared activity event labels and the existing native customer-binding visibility predicate. Payloads and outputs are not read. A completed task does not prove symptom recovery. Stored unknown/stopped states are not changed or replayed.

Missing diagnostic/task storage is shown as unavailable, never as a successful or empty history. Device and alert read failures remain errors. UTC timestamps and heartbeat-derived Online/Offline labels are saved evidence, not new device probes.

The native window title shows `Westy Companion <major.minor.build>` from the **running Companion assembly**, including before sign-in and offline. It does not read the installed Agent/MSI version or a catalog target. The duplicate native logo/version banner is removed, returning its 104-pixel layout row to the conversation area. Portal branding, native close/minimize/resize controls, connection controls, and computer-control behavior are retained. The packaging owner remains the sole writer of Agent/MSI/Companion numeric versions and must include this Companion source change in its final patch version before release freeze.

## Validation and release boundary

Focused cases use the existing Westy diagnostic UI source suite, actual-PHP-rendered synthetic workflow browser harness, and Windows Companion launch/layout suite. Synthetic rendering is UI evidence only; it does not prove live customer authorization, schema activation, provider execution, signing, deployment, or device behavior.

This source change requires normal coordinator integration and the coordinated packaging version bump. Frankie still tests the actual release through both Milepost push-update and package creator after the separate release gates pass.
