# Administrator file transfers

The portal accepts one administrator-requested file for one Windows computer. This slice supplies the transfer library, polling protocol and retention. The browser, session routes and Windows handlers belong to later slices.

## Polling contract

Only the file-transfer library can mint a job. The tenant and the computer must be active, the requester must be an active administrator of that tenant, and the computer must advertise `file_transfer` on Windows with agent version 1.32.0 or later. This is the planned protocol floor. The capability registry records a released minimum when a Windows build ships. A generic job, script, schedule, automation, or real-time dispatch cannot create or deliver a transfer.

The normal bearer-authenticated job poll returns `payload` as a JSON **string**. Decode it once. The two v1 objects have exactly these members, with JSON integers for numbers. Digests are 64 lowercase hexadecimal characters. The following field descriptions use placeholders.

```text
file_push  {"v":1,"transfer":<transfer id>,"name":"<clean basename>","bytes":<size>,"sha256":"<digest>"}
file_pull  {"v":1,"transfer":<transfer id>,"path":"<absolute local Windows file>","max_bytes":104857600}
```

Use the **job ID** from the enclosing poll response in the following URLs. The portal binds it to the current bearer, tenant, device, requester, direction and stored transfer. At pickup it rechecks authority, expiry, switch and stored push bytes under the pickup transaction. A refusal closes the job and records its reason. Realtime wake-ups and service receipts cannot deliver or complete a transfer.

### Send a file to the computer

Call `GET /api/file_transfer_content.php?job=<job id>`. A complete response is HTTP 200 with `Content-Type: application/octet-stream`, exact `Content-Length`, `X-Content-Type-Options: nosniff`, `Cache-Control: no-store, no-transform` and `Accept-Ranges: bytes`.

To resume, send exactly one open-ended `Range: bytes=N-`. A valid start yields 206 and `Content-Range: bytes N-(size-1)/size`. Invalid, closed, multiple and end-of-file ranges yield 416 with `Content-Range: bytes */size`. An empty file is a 200 with length zero. The portal checks the size and SHA-256 of the opened file before sending any bytes, including on a resume. A missing or changed blob fails the transfer with 410. An interrupted stream can resume while the job and deadline permit.

The Windows handler must write beneath the fixed directory `C:\ProgramData\Milepost\Transfers` using the supplied clean basename, verify the complete size and hash, and report the exact resulting absolute path. It must resolve a safe regular file within that directory and publish only a complete verified file.

### Get a file from the computer

Call `POST /api/file_transfer_upload.php?job=<job id>&offset=<n>` with one raw binary chunk of 1 through 1,048,576 bytes. The first offset is zero. A successful response is `{"ok":true,"bytes":<committed total>}`. Advance to that total. An exact replay of the last chunk, including its offset, length and contents, returns the same total. A gap, older chunk or conflicting replay returns 409 and `{"ok":false,"bytes":<current total>}`. The portal checks the 100 MiB ceiling before writing. Only the committed prefix counts after an interrupted append.

Append `&final=1&sha256=<digest>&bytes=<total>` to seal the file. Send an empty body at the committed end, or include the last chunk at its starting offset. The portal independently hashes the stored file and checks the declared total. Mismatch returns 410, fails the job and removes the private data. A matching final request can be retried. Conflicting retry metadata returns 409 and preserves the accepted seal. If the sealed bytes on disk have changed, a matching retry returns 410 and fails the job. The transfer stays in `receiving` until the separate job result matches.

Both routes require the correct HTTP method and agent bearer. Wrong method is 405, missing or invalid authentication is 401, and an insecure request is 403 when HTTPS is required. Malformed or duplicate query parameters return 400. Wrong device, tenant, direction, missing job, expired authority or an ineligible job state return the same 404 response. An oversized body returns 413. One active transfer request per device and four across the portal database share non-waiting slots across both routes. A full slot returns 429 with `Retry-After: 2`. The kill switch or unavailable storage returns 503. Error bodies contain no file data.

### Job result

Post the normal `job_id`, `status`, `exit_code` and `output` to `/api/jobs.php`. The output is a JSON **string** containing exactly one object of at most 2,048 bytes.

| Outcome | Exact fields inside the output |
| --- | --- |
| Push success | `{"ok":true,"bytes":<n>,"sha256":"<digest>","saved_as":"<fixed directory plus exact basename>"}` |
| Pull success | `{"ok":true,"bytes":<n>,"sha256":"<digest>","name":"<clean requested basename>"}` |
| Failure | `{"ok":false,"reason":"<code>"}` |

Success requires `status=done` and exit code zero or null. A push must match its recorded size and digest. A pull must have a verified final upload, matching result and matching bytes on disk. Only the reconstructed fields enter `jobs.output`. Unrecognized keys, types, names, paths, reason strings and malformed results become `{"ok":false,"reason":"invalid_result"}`. A late result cannot reopen a closed job.

Agent failure codes are `too_large`, `not_found`, `not_a_file`, `is_a_link`, `protected_path`, `hash_mismatch`, `no_space`, `access_denied`, `write_failed`, `download_failed`, `upload_failed` and `timed_out`. Portal decisions may additionally record `invalid_result`, `invalid_payload`, `upload_incomplete`, `transfer_missing`, `unsupported_agent`, `disabled`, `state_changed`, `requester_inactive`, `storage_unavailable`, `expired` or `job_closed`.

## File identity and protected paths

A Get request identifies a single drive-qualified local path of at most 240 UTF-8 bytes. Use backslash separators. The portal rejects device/UNC namespaces, alternate data streams, relative and dot segments, wildcards, controls, invisible formatting characters, reserved device names and ambiguous trailing dots or spaces. It keeps a separate display basename of up to 120 UTF-8 bytes. A Send name is reduced to its last component, stripped of control characters, trimmed and bounded on a character boundary. Only portal-generated names address storage.

The case-insensitive credential-store exclusions in `ft_pull_path()` cover:

- Private-key and credential-store directory names, including `.ssh`, `.gnupg`, `.aws`, `.azure`, `.kube`, `Credentials`, `Protect`, `Vault`, `keyrings`, `CryptnetUrlCache` and `Ngc`. Microsoft Crypto and TokenBroker directories are also protected.
- Windows configuration hives, repair and directory-service folders, System Volume Information, user hive files and directory-service database files.
- Browser login, cookie and key databases, `Local State`, `logins.json` and `signons.sqlite`; unattended-install answer files; password database, PKCS#12 and keychain files. The library specifies the exact names and suffixes.

The Windows handler must apply the same exclusions to the requested and resolved identities, reject links, reparse points, non-local volumes and non-regular files, and check the file it actually opens. The portal cannot inspect a Windows volume. Returning an alias, linked copy or different file cannot satisfy that endpoint-side check.

## Storage and retention

`file_transfer.enabled` defaults to true when absent. Explicit false stops new requests, browser uploads, pickup and agent byte requests. Result settlement and retention continue. Provision `file_transfer.storage_dir` once. Its default is `/srv/8west/apps/milepost/file-transfers`. It must be an existing canonical absolute directory disjoint from the application and web roots, writable and traversable by the portal, and protected against group and other writes. The portal never creates the base. It creates mode-0700 tenant directories and exclusive mode-0600 regular files named with 128 random bits in hexadecimal.

The limits are 100 MiB per file, one unfinished transfer per computer, four per tenant, and 512 MiB reserved or stored per tenant. A pending pull reserves its entire 100 MiB allowance until its actual size is verified. Retained, downloadable pulls still count towards storage. The locked tenant row serializes admissions. Failed cleanup keeps its reservation.

| Direction | State progression |
| --- | --- |
| Push | `uploading → queued → delivering → done`. Failure or expiry closes unfinished work. |
| Pull | `queued → receiving → ready → downloaded → expired`. Failure or expiry can close unfinished work. The requester may reopen a downloaded file before expiry. |

The byte deadline is the earlier of the recorded expiry and 24 hours after request creation in UTC. Authorized opens stop at that boundary. The minute job removes expired bytes before marking the row expired, and marks any still-owned unfinished job expired. Push completion and failure remove their file. A failed pull also removes its unverified bytes. Failed erasure remains eligible for cleanup. The minute sweep removes unreferenced files older than 24 hours, including files in private directories belonging to removed tenants. Physical erasure occurs on the next successful tick when the storage is accessible.

## Library calls for the browser slice

All calls use the bound tenant. Pass the authenticated requester's user ID and the selected computer ID. The library checks the active tenant, current device and administrator in storage. The future session routes own login, CSRF and attachment headers.

| Operation | PHP call and return value |
| --- | --- |
| Start Send | `ft_begin_push($pdo, $agent, $requester, $name, $bytes)` returns the transfer ID. |
| Append Send | `ft_append_browser_chunk($pdo, $requester, $id, $offset, $chunk)` returns the committed count. |
| Finish Send | `ft_complete_push($pdo, $requester, $id, $sha256)` verifies bytes and returns the polling job ID. |
| Request Get | `ft_request_pull($pdo, $agent, $requester, $path)` returns the transfer ID with its polling job already linked. |
| Download Get | `ft_open_download($pdo, $requester, $id)` returns an open, verified `handle`, `name`, `bytes` and Unix `deadline`. Stop streaming at the deadline and close the handle. The download timestamp records the authorized open. |

Audit actions are `file_transfer_request`, `file_transfer_refused`, `file_transfer_result` and `file_transfer_download`. They carry requester, computer, direction, name or requested path, known size, digest, outcome and reason. Mission Control already reads failed-job types for titles and a bounded summary of error output. A future failed transfer can contribute its type and reason to that existing signal. The new table has no Mission Control reader or new grant.
