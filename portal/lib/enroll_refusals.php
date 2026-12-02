<?php
/** Platform bookkeeping for a request whose ordinary enrollment has already been refused. */
declare(strict_types=1);

const MP_ENROLL_BURST_SECS = 600;
const MP_ENROLL_WAIT_SECS = 259200;
const MP_ENROLL_REFUSAL_MAX_ROWS = 20000;

/** The new row and the actions for this refusal, using only the caller's UTC clock and prior row. */
function mp_enroll_refusal_decide(?array $previous, int $now, array $request, bool $parkOldAgents): array
{
    $at = gmdate('Y-m-d H:i:s', $now);
    $dayAgo = gmdate('Y-m-d H:i:s', $now - 86400);
    $reason = $request['reason'];
    $addressChanged = $previous !== null && $previous['last_ip'] !== $request['last_ip'];
    $first = $previous['first_seen_at'] ?? $at;
    $count = (int)($previous['refusal_count'] ?? 0) + 1;
    $parked = $previous['parked_at'] ?? null;
    $parkStart = $previous['park_window_started_at'] ?? null;
    $parkCount = (int)($previous['park_window_count'] ?? 0);
    $disabled = (int)($previous['park_disabled'] ?? 0);
    $auditPark = false;
    $status = 403;
    $flag = $request['enroll_stop'] ?? null;
    $stop = $flag === true || $flag === 1;
    // A key changed under the tenant lock gets the existing generic answer, even if its
    // internal audit reason is bad_key or expired_key. Only public key errors signal a wait.
    if ($request['public_key_refusal'] && ($reason === 'bad_key' || $reason === 'expired_key')) {
        if ($stop) {
            $status = 410;
        } elseif ($parkOldAgents && !$disabled && $count >= 20 && $first <= $dayAgo
            && (str_starts_with($request['os_name'], 'Microsoft Windows') || str_starts_with($request['os_name'], 'Windows'))) {
            if ($parkStart === null || $parkStart <= $dayAgo) {
                $parkStart = $at;
                $parkCount = 0;
            }
            if ($parkCount >= 30) {
                $disabled = 1;
            } else {
                $status = 200;
                $auditPark = !$addressChanged && ($parked === null || $parked <= $dayAgo);
                $parked = $at;
                ++$parkCount;
            }
        }
    }
    // A move needs a durable rejection against the new address, even when parking starts.
    // At the same address a due park audit still counts the attempt once.
    $audit = !$auditPark && ($previous === null || $addressChanged || $previous['reason'] !== $reason
        || $previous['last_audited_at'] === null || $previous['last_audited_at'] < $dayAgo);
    $audited = $audit || $auditPark;
    $burstStart = $previous['burst_started_at'] ?? null;
    $burstCount = (int)($previous['burst_count'] ?? 0);
    if ($addressChanged || $burstStart === null
        || $burstStart <= gmdate('Y-m-d H:i:s', $now - MP_ENROLL_BURST_SECS)) {
        $burstStart = null;
        $burstCount = 0;
    }
    if (!$audited) {
        $burstStart ??= $at;
        ++$burstCount;
    }
    return ['status' => $status, 'audit' => $audit, 'audit_park' => $auditPark, 'row' => [
        'agent_uid' => strtolower($request['agent_uid']), 'reason' => $reason, 'hostname' => $request['hostname'],
        'os_name' => $request['os_name'], 'agent_version' => $request['agent_version'], 'last_ip' => $request['last_ip'],
        'first_seen_at' => $first, 'last_seen_at' => $at, 'refusal_count' => $count,
        'last_audited_at' => $audited ? $at : $previous['last_audited_at'],
        'burst_started_at' => $burstStart, 'burst_count' => $burstCount, 'parked_at' => $parked,
        'park_window_started_at' => $parkStart, 'park_window_count' => $parkCount, 'park_disabled' => $disabled,
    ]];
}

/** A device can echo a submitted credential in any of its free-text fields. Redact before truncation. */
function mp_enroll_refusal_field(string $value, int $limit, string $key, ?string $bearer): string
{
    $secrets = [$key];
    if ($bearer !== null && $bearer !== '') $secrets[] = $bearer;
    $value = str_ireplace($secrets, '[redacted]', $value);
    return mb_substr(trim(preg_replace('/[a-f0-9]{64}/i', '[redacted]', $value)), 0, $limit);
}

/** The callers hold the UID row lock. The count, both windows and audit timestamps advance in one write. */
function mp_enroll_refusal_save(PDO $pdo, array $row, bool $isNew): void
{
    $st = $pdo->prepare('INSERT INTO enroll_refusals
        (agent_uid, reason, hostname, os_name, agent_version, last_ip, first_seen_at, last_seen_at, refusal_count,
         last_audited_at, burst_started_at, burst_count, parked_at, park_window_started_at, park_window_count, park_disabled)
        VALUES (:agent_uid, :reason, :hostname, :os_name, :agent_version, :last_ip, :first_seen_at, :last_seen_at,
         :refusal_count, :last_audited_at, :burst_started_at, :burst_count, :parked_at, :park_window_started_at,
         :park_window_count, :park_disabled)
        ON DUPLICATE KEY UPDATE reason=VALUES(reason), hostname=VALUES(hostname), os_name=VALUES(os_name),
         agent_version=VALUES(agent_version), last_ip=VALUES(last_ip), last_seen_at=VALUES(last_seen_at),
         refusal_count=VALUES(refusal_count), last_audited_at=VALUES(last_audited_at),
         burst_started_at=VALUES(burst_started_at), burst_count=VALUES(burst_count), parked_at=VALUES(parked_at),
         park_window_started_at=VALUES(park_window_started_at), park_window_count=VALUES(park_window_count),
         park_disabled=VALUES(park_disabled)');
    $st->execute($row);
    // Never commit a first-sighting decision over a UID that another writer already inserted.
    if ($isNew && $st->rowCount() !== 1) throw new RuntimeException('concurrent first enrollment refusal');
}

/** Hold through the HTTP answer, including the 429 or fallback audit. json_out exits and db()'s
 * nonpersistent request connection releases the lock, including on exceptions or disconnects. */
function mp_enroll_lock_refusal_address(PDO $pdo, string $ip): void
{
    $lock = $pdo->prepare("SELECT GET_LOCK(SHA2(CONCAT(DATABASE(), '/enroll-refusals/', ?), 256), 2)");
    $lock->execute([$ip]);
    if ((int)$lock->fetchColumn() !== 1) throw new RuntimeException('enrollment refusal lock unavailable');
}

/** Serialize first sightings across addresses. Take the lock before opening the transaction so the
 * capacity probe sees the previous holder's commit and waiters hold no InnoDB gap locks. */
function mp_enroll_lock_new_refusal(PDO $pdo, string $uid): ?string
{
    $name = $pdo->prepare("SELECT SHA2(CONCAT(DATABASE(), '/enroll-refusals-insert'), 256)
        WHERE NOT EXISTS (SELECT 1 FROM enroll_refusals WHERE agent_uid = ?)");
    $name->execute([$uid]);
    $lockName = $name->fetchColumn();
    if ($lockName === false) return null;
    $lock = $pdo->prepare('SELECT GET_LOCK(?, 2)');
    $lock->execute([$lockName]);
    if ((int)$lock->fetchColumn() !== 1) throw new RuntimeException('enrollment refusal insert lock unavailable');
    return $lockName;
}

/** Only refusals without an audit row contribute to this part of the address window. */
function mp_enroll_address_burst_count(PDO $pdo, string $ip, int $now): int
{
    $bursts = $pdo->prepare('SELECT COALESCE(SUM(burst_count), 0) FROM enroll_refusals
        WHERE last_ip = ? AND burst_started_at > ?');
    $bursts->execute([$ip, gmdate('Y-m-d H:i:s', $now - MP_ENROLL_BURST_SECS)]);
    return (int)$bursts->fetchColumn();
}

/** The HTTP caller holds the address lock. A stop or park is usable only after the audit and row commit. */
function mp_enroll_record_refusal(PDO $pdo, int $now, array $request, string $detail, bool $parkOldAgents,
    int $limit, callable $countAudited, int $rowCap = MP_ENROLL_REFUSAL_MAX_ROWS): int
{
    if ($pdo->inTransaction()) throw new LogicException('ordinary refusal needs its own transaction');
    if ($rowCap < 1 || $rowCap > MP_ENROLL_REFUSAL_MAX_ROWS) throw new InvalidArgumentException('invalid refusal row cap');
    // Skip the shared first-sighting lock for an already limited address. Recount after any wait.
    if ($countAudited() >= $limit) return 429;
    $ip = $request['last_ip'];
    $uid = strtolower($request['agent_uid']);
    $insertLock = mp_enroll_lock_new_refusal($pdo, $uid);
    try {
        if (!$pdo->beginTransaction()) throw new RuntimeException('enrollment refusal transaction unavailable');
        $audited = $countAudited();
        if ($audited >= $limit) {
            $pdo->rollBack();
            return 429;
        }
        $read = $pdo->prepare('SELECT * FROM enroll_refusals WHERE agent_uid = ? FOR UPDATE');
        $read->execute([$uid]);
        $previous = $read->fetch(PDO::FETCH_ASSOC);
        $full = false;
        if ($previous === false) {
            // A success or prune could have removed a previously known UID. Use the legacy answer
            // for this request instead of taking an insert lock while holding a row/gap lock.
            if ($insertLock === null) throw new RuntimeException('enrollment refusal row disappeared');
            $probe = $pdo->prepare('SELECT 1 FROM enroll_refusals LIMIT 1 OFFSET ?');
            $probe->bindValue(1, $rowCap - 1, PDO::PARAM_INT);
            $probe->execute();
            $full = $probe->fetchColumn() !== false;
        }
        if ($full) {
            mp_audit_write($pdo, null, null, null, 'enroll', $detail, $ip);
            $status = 403;
        } else {
            if ($audited + mp_enroll_address_burst_count($pdo, $ip, $now) >= $limit) {
                $pdo->rollBack();
                return 429;
            }
            $decision = mp_enroll_refusal_decide($previous ?: null, $now, $request, $parkOldAgents);
            mp_enroll_refusal_save($pdo, $decision['row'], $previous === false);
            if ($decision['audit']) mp_audit_write($pdo, null, null, null, 'enroll', $detail, $ip);
            if ($decision['audit_park']) mp_audit_write($pdo, null, null, null, 'enroll', 'rejected parked host=' . $request['hostname'], $ip);
            $status = $decision['status'];
        }
        // A full table also gets a prune on a first sighting, freeing slots for later requests.
        if ($previous === false) {
            $prune = $pdo->prepare('DELETE FROM enroll_refusals WHERE last_seen_at < ? ORDER BY last_seen_at LIMIT 100');
            $prune->execute([gmdate('Y-m-d H:i:s', $now - 90 * 86400)]);
        }
        if (!$pdo->commit()) throw new RuntimeException('enrollment refusal commit failed');
        return $status;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    } finally {
        if ($insertLock !== null) {
            // If the connection is lost after commit, MySQL releases the lock on disconnect.
            // A release error must not replay an already committed audit through the fallback.
            try { $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$insertLock]); } catch (Throwable) { }
        }
    }
}

function mp_enroll_clear_refusal(PDO $pdo, string $uid): void
{
    $pdo->prepare('DELETE FROM enroll_refusals WHERE agent_uid = ?')->execute([strtolower($uid)]);
}
