<?php
declare(strict_types=1);
namespace SecureShare;
function cleanup(): array
{
    return locked(function () {
        $now = time();
        $deleted = 0;
        $bytes = 0;
        $orphaned = 0;
        foreach (
            sql(
                "SELECT * FROM links WHERE status IN ('ACTIVE','UPLOADING') AND expires<=? AND NOT (kind='secret' AND status='UPLOADING' AND EXISTS(SELECT 1 FROM uploads u WHERE u.link_id=links.id AND u.state='UPLOADING' AND u.expires>?))",
                [$now, $now],
            )->fetchAll()
            as $l
        ) {
            tx(function () use ($l) {
                sql("UPDATE links SET status='EXPIRED' WHERE id=?", [$l["id"]]);
                event("expired", $l);
            });
        }
        sql(
            "UPDATE transfers SET state='EXPIRED' WHERE state='ACTIVE' AND expires<=?",
            [$now],
        );
        $uploads = sql(
            "SELECT u.* FROM uploads u JOIN links l ON l.id=u.link_id WHERE u.state<>'DELETED' AND (l.status IN ('EXPIRED','REVOKED','CONSUMED','PENDING_DELETE','DELETED') OR (u.state='UPLOADING' AND u.expires<=?) OR (l.kind='deposit' AND u.used>=1)) AND NOT EXISTS(SELECT 1 FROM transfers t WHERE t.upload_id=u.id AND t.state='ACTIVE' AND t.expires>?) LIMIT 200",
            [$now, $now],
        )->fetchAll();
        foreach ($uploads as $u) {
            sql("UPDATE uploads SET state='PENDING_DELETE' WHERE id=?", [
                $u["id"],
            ]);
            $good = true;
            $reclaimed = 0;
            foreach (
                sql(
                    "SELECT c.* FROM chunks c JOIN objects o ON o.id=c.object_id WHERE o.upload_id=?",
                    [$u["id"]],
                )->fetchAll()
                as $c
            ) {
                $path = objectPath($c["object_id"], (int) $c["idx"]);
                if (is_file($path)) {
                    if (unlink($path)) {
                        $reclaimed += (int) $c["bytes"];
                    } else {
                        $good = false;
                    }
                }
            }
            if (!$good) {
                event("cleanup_failed");
                continue;
            }
            tx(function () use ($u, $reclaimed) {
                sql("DELETE FROM objects WHERE upload_id=?", [$u["id"]]);
                sql(
                    "UPDATE uploads SET state='DELETED',manifest='',wrapped_key=NULL,expected=0 WHERE id=?",
                    [$u["id"]],
                );
                $l = sql("SELECT * FROM links WHERE id=?", [
                    $u["link_id"],
                ])->fetch();
                event("cleanup", $l, $reclaimed);
            });
            $deleted++;
            $bytes += $reclaimed;
        }
        sql(
            "UPDATE links SET status='CONSUMED' WHERE kind='deposit' AND status='ACTIVE' AND used>=max_uses AND NOT EXISTS(SELECT 1 FROM uploads u WHERE u.link_id=links.id AND u.state<>'DELETED')",
        );
        sql(
            "UPDATE links SET status='DELETED',crypto='{}',password_hash=NULL,instructions='',title='',label='',recovery_hash=NULL,deleted=? WHERE status IN ('EXPIRED','REVOKED','CONSUMED','PENDING_DELETE') AND NOT EXISTS(SELECT 1 FROM uploads u WHERE u.link_id=links.id AND u.state<>'DELETED')",
            [$now],
        );
        sql("DELETE FROM link_tokens WHERE link_id IN (SELECT id FROM links WHERE status='DELETED')");
        sql("UPDATE transfers SET recipient='' WHERE recipient<>'' AND state<>'ACTIVE'");
        sql("UPDATE events SET recipient='' WHERE recipient<>'' AND link_id IN (SELECT id FROM links WHERE status NOT IN ('ACTIVE','UPLOADING'))");
        sql("DELETE FROM settings WHERE key LIKE 'who:%' AND updated<?", [$now - 604800]);
        foreach (glob(root() . "/objects/*") ?: [] as $file) {
            if (
                !is_file($file) ||
                is_link($file) ||
                filemtime($file) > $now - 3600
            ) {
                continue;
            }
            $base = basename($file);
            $exists = false;
            if (preg_match('/^([a-f0-9]{32})\.(\d+)\.bin$/D', $base, $m)) {
                $exists = (bool) sql(
                    "SELECT 1 FROM objects o JOIN uploads u ON u.id=o.upload_id WHERE o.id=? AND (EXISTS(SELECT 1 FROM chunks c WHERE c.object_id=o.id AND c.idx=?) OR (u.state='UPLOADING' AND u.expires>?))",
                    [$m[1], (int) $m[2], $now],
                )->fetchColumn();
            } elseif (!preg_match('/^tmp-[a-f0-9]{32}$/D', $base)) {
                continue;
            }
            if (!$exists) {
                $size = filesize($file);
                if (unlink($file)) {
                    $orphaned++;
                    $bytes += $size;
                    event("orphan_cleanup", null, $size);
                }
            }
        }
        pruneBackups();
        foreach (
            sql(
                "SELECT owner FROM links WHERE status='DELETED' GROUP BY owner HAVING COUNT(*)>" . (int) settings()["archiveLimit"] . "",
            )->fetchAll(\PDO::FETCH_COLUMN)
            as $owner
        ) {
            $old = sql(
                "SELECT id FROM links WHERE owner=? AND status='DELETED' ORDER BY created DESC,id DESC LIMIT -1 OFFSET " . (int) settings()["archiveLimit"] . "",
                [$owner],
            )->fetchAll(\PDO::FETCH_COLUMN);
            tx(function () use ($old) {
                foreach ($old as $id) {
                    sql(
                        "DELETE FROM transfers WHERE upload_id IN (SELECT id FROM uploads WHERE link_id=? AND state='DELETED')",
                        [$id],
                    );
                    sql("DELETE FROM uploads WHERE link_id=? AND state='DELETED'", [
                        $id,
                    ]);
                    sql(
                        "DELETE FROM links WHERE id=? AND status='DELETED' AND NOT EXISTS(SELECT 1 FROM uploads WHERE link_id=?)",
                        [$id, $id],
                    );
                }
            });
        }
        $cutoff = $now - 86400 * (int) settings()["eventRetentionDays"];
        tx(function () use ($cutoff) {
            sql("DELETE FROM events WHERE at<?", [$cutoff]);
            sql("DELETE FROM settings WHERE key LIKE 'rt:%' AND substr(key,4) NOT IN (SELECT id FROM links WHERE status<>'DELETED')");
            sql("DELETE FROM samples WHERE at<?", [$cutoff]);
            sql("DELETE FROM transfers WHERE state<>'ACTIVE' AND expires<?", [
                $cutoff,
            ]);
            sql(
                "DELETE FROM uploads WHERE state='DELETED' AND created<? AND NOT EXISTS(SELECT 1 FROM transfers WHERE upload_id=uploads.id)",
                [$cutoff],
            );
            sql(
                "DELETE FROM links WHERE status='DELETED' AND deleted<? AND NOT EXISTS(SELECT 1 FROM uploads WHERE link_id=links.id)",
                [$cutoff],
            );
            sql(
                "DELETE FROM jobs WHERE updated<? AND name<>'installed' AND state='DONE'",
                [$cutoff],
            );
        });
        return [
            "deleted" => $deleted,
            "orphaned" => $orphaned,
            "bytes" => $bytes,
        ];
    });
}
function pruneBackups(int $keep = 3): void
{
    $files = array_filter(
        glob(root() . "/backups/*") ?: [],
        fn($f) => is_file($f) &&
            !is_link($f) &&
            preg_match(
                '/^(?:full-|sqlite-|manual-)[a-z0-9-]+\.(?:tar|sqlite)$/D',
                basename($f),
            ),
    );
    usort(
        $files,
        fn($a, $b) => [filemtime($b), $b] <=> [filemtime($a), $a],
    );
    foreach (array_slice($files, $keep) as $old) {
        unlink($old);
    }
}
// Written into copies only, never into the live database: see quarantineRestored().
function markRestorePending(\SQLite3 $copy): void
{
    if (!$copy->exec("INSERT OR REPLACE INTO settings(key,value,updated) VALUES('" . RESTORE_MARKER . "','1'," . time() . ")")) {
        throw new \RuntimeException("Restore marker failed");
    }
}
function backupDatabase(string $path): void
{
    $source = new \SQLite3(root() . "/share.sqlite", SQLITE3_OPEN_READONLY);
    $dest = new \SQLite3($path);
    $source->busyTimeout(5000);
    $dest->busyTimeout(5000);
    try {
        if (!$source->backup($dest)) {
            throw new \RuntimeException("SQLite backup failed");
        }
        if ($dest->querySingle("PRAGMA integrity_check") !== "ok") {
            throw new \RuntimeException("Backup integrity failed");
        }
        markRestorePending($dest);
    } finally {
        $source->close();
        $dest->close();
    }
    chmod($path, 0600);
}
function maintenance(): array
{
    $guard = fopen(root() . "/maintenance.lock", "c");
    if (!$guard || !flock($guard, LOCK_EX | LOCK_NB)) {
        throw new \RuntimeException("Active requests; maintenance deferred");
    }
    try {
        return locked(function () {
            $size = filesize(root() . "/share.sqlite");
            check(
                disk_free_space(root()) > max(268435456, $size * 4),
                507,
                "storage_full",
            );
            $dir = root() . "/backups";
            if (!is_dir($dir)) {
                mkdir($dir, 0700, true);
            }
            $backup = $dir . "/sqlite-" . gmdate("Ymd-His") . ".sqlite";
            backupDatabase($backup);
            check(
                db()->query("PRAGMA integrity_check")->fetchColumn() === "ok",
                500,
                "database_integrity",
            );
            $checkpoint = db()
                ->query("PRAGMA wal_checkpoint(TRUNCATE)")
                ->fetch();
            check(
                (int) array_values($checkpoint)[0] === 0,
                503,
                "database_busy",
            );
            db()->exec("PRAGMA optimize");
            $pages = (int) db()->query("PRAGMA page_count")->fetchColumn();
            $free = (int) db()->query("PRAGMA freelist_count")->fetchColumn();
            if ((int) db()->query("PRAGMA auto_vacuum")->fetchColumn() === 2) {
                db()->exec("PRAGMA incremental_vacuum(2048)");
            } elseif (
                $size > 52428800 &&
                $pages > 0 &&
                $free / $pages > 0.3 &&
                disk_free_space(root()) > $size * 4
            ) {
                db()->exec("VACUUM");
            }
            check(
                db()->query("PRAGMA integrity_check")->fetchColumn() === "ok",
                500,
                "database_integrity",
            );
            pruneBackups();
            return [
                "integrity" => "ok",
                "pages" => $pages,
                "freePages" => $free,
                "backup" => basename($backup),
            ];
        });
    } finally {
        flock($guard, LOCK_UN);
        fclose($guard);
    }
}
function previousWeek(?\DateTimeImmutable $now = null): array
{
    $tz = appZone();
    $now = ($now ?? new \DateTimeImmutable("now", $tz))->setTimezone($tz);
    $end = $now->modify("monday this week")->setTime(0, 0);
    $start = $end->modify("-7 days");
    return [$start, $end];
}
function html(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8");
}
function eventLabel(string $event): string
{
    return [
        "link_created" => "Link created",
        "upload_complete" => "Encrypted upload completed",
        "deposit_complete" => "Customer deposit completed",
        "retrieval_authorized" => "Retrieval authorized",
        "retrieval_client_ack" => "Retrieval acknowledged",
        "expired" => "Link expired",
        "revoked" => "Link revoked",
        "admin_revoked" => "Link revoked by admin",
        "consumed" => "Link consumed",
        "extended" => "Expiry extended",
        "expiry_warning" => "Expiry warning sent",
        "admin_settings" => "Settings changed by admin",
        "access_denied" => "Access denied",
        "wrong_password" => "Wrong password",
        "admin_access" => "Admin console opened",
        "cleanup" => "Payload cleaned",
        "cleanup_failed" => "Cleanup failed",
        "admin_revoke_all" => "All links revoked by admin",
        "link_locked" => "Link locked after repeated wrong passwords",
        "link_emailed" => "Link sent by e-mail",
        "link_email_failed" => "E-mail could not be delivered",
        "admin_user_blocked" => "User blocked by admin",
        "admin_user_unblocked" => "User unblocked by admin",
        "admin_user_deleted" => "User data deleted by admin",
        "admin_siem_test" => "SIEM test sent",
        "recipient_revoked" => "Recipient link revoked",
        "reuse_attempt" => "Attempt to open a used link",
    ][$event] ?? $event;
}
function report(\DateTimeImmutable $start, \DateTimeImmutable $end): array
{
    $from = $start->getTimestamp();
    $to = $end->getTimestamp();
    $stats = [];
    foreach (
        sql(
            "SELECT event,COUNT(*) AS count,COALESCE(SUM(bytes),0) AS bytes FROM events WHERE at>=? AND at<? GROUP BY event",
            [$from, $to],
        )->fetchAll()
        as $s
    ) {
        $stats[$s["event"]] = $s;
    }
    $prior = [];
    foreach (
        sql(
            "SELECT event,COUNT(*) AS count FROM events WHERE at>=? AND at<? GROUP BY event",
            [$start->modify("-7 days")->getTimestamp(), $from],
        )->fetchAll()
        as $s
    ) {
        $prior[$s["event"]] = $s["count"];
    }
    $free = disk_free_space(root());
    $total = disk_total_space(root());
    $used = $total ? round((1 - $free / $total) * 100, 1) : 0.0;
    $peak = sql("SELECT MAX(used) FROM samples WHERE at>=? AND at<?", [
        $from,
        $to,
    ])->fetchColumn();
    $payload = (int) sql(
        "SELECT COALESCE(SUM(expected),0) FROM uploads WHERE state='COMPLETE'",
    )->fetchColumn();
    $temp = (int) sql(
        "SELECT COALESCE(SUM(expected),0) FROM uploads WHERE state='UPLOADING'",
    )->fetchColumn();
    $period =
        $start->format("Y-m-d") .
        " to " .
        $end->modify("-1 day")->format("Y-m-d");
    $subject = "[SecureShare] Weekly Activity Report — " . $period;
    $count = fn(string $k) => (int) ($stats[$k]["count"] ?? 0);
    $mb = fn(int $b) => number_format($b / 1048576, 1) . " MB";
    $cert = certificateStatus();
    $alerts =
        $count("access_denied") +
        $count("wrong_password") +
        $count("cleanup_failed");
    $kpi = fn(
        string $label,
        int|string $value,
    ) => '<td class="kpi" width="25%" style="padding:6px"><div style="background:#f3f7fb;border-radius:10px;padding:14px;text-align:center"><div style="font-size:26px;font-weight:bold;color:#0475bb">' .
        html((string) $value) .
        '</div><div style="font-size:12px;color:#687176">' .
        html($label) .
        "</div></div></td>";
    $line = '<tr><td style="border-bottom:1px solid #d8e4ef">';
    $cell = '</td><td align="right" style="border-bottom:1px solid #d8e4ef">';
    $markup =
        '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="color-scheme" content="light"><style>' .
        "body{margin:0;background:#edf3fa;font-family:Arial,sans-serif;color:#102744}h2{font-size:18px;margin:26px 0 10px}table{border-collapse:collapse}" .
        ".log td,.log th{padding:7px;border-bottom:1px solid #d8e4ef;text-align:left;font-size:12px}" .
        "@media (max-width:620px){.kpi{display:block!important;width:auto!important;box-sizing:border-box}.log thead{display:none}.log tr{display:block;border-bottom:2px solid #d8e4ef;padding:6px 0}.log td{display:block;border:0;padding:2px 7px}.log td:before{content:attr(data-label) ': ';color:#687176;font-weight:bold}.pad{padding:16px!important}}" .
        '</style></head><body><table role="presentation" width="100%"><tr><td align="center"><table role="presentation" width="720" style="width:100%;max-width:720px"><tr><td class="pad" style="background:#052e47;color:white;padding:28px;font-size:24px"><b>SecureShare</b><br><span style="font-size:15px">Weekly activity and traceability report · ' .
        html($period) .
        '</span></td></tr><tr><td class="pad" style="padding:24px;background:white"><table role="presentation" width="100%"><tr>' .
        $kpi("Links created", $count("link_created")) .
        $kpi("Uploads", $count("upload_complete") + $count("deposit_complete")) .
        $kpi("Retrievals", $count("retrieval_client_ack")) .
        $kpi("Alerts", $alerts) .
        '</tr></table><h2>Activity summary</h2><table width="100%" cellpadding="8">';
    foreach (
        [
            "link_created" => "Links created",
            "upload_complete" => "Encrypted uploads completed",
            "deposit_complete" => "Customer deposits completed",
            "retrieval_authorized" => "Retrieval sessions authorized",
            "retrieval_client_ack" => "Client completion acknowledgements",
            "extended" => "Expiry extensions",
            "expired" => "Expired links",
            "revoked" => "Revoked links",
            "admin_revoked" => "Links revoked by administrators",
            "consumed" => "Consumed links",
            "access_denied" => "Application access denials",
            "wrong_password" => "Wrong link passwords",
            "cleanup" => "Payload cleanup operations",
            "cleanup_failed" => "Cleanup failures",
            "nginx_429" => "Rate limit responses",
            "nginx_401" => "SSO/API unauthorized responses",
        ]
        as $key => $label
    ) {
        $now = $count($key);
        $before = (int) ($prior[$key] ?? 0);
        $comparison =
            $before > 0
                ? " (" .
                    sprintf("%+.0f", (($now - $before) * 100) / $before) .
                    "% vs previous week)"
                : "";
        $markup .= $line . html($label) . $cell . $now . html($comparison) . "</td></tr>";
    }
    $markup .=
        '</table><h2>Link inventory (current)</h2><table width="100%" cellpadding="8">';
    foreach (
        sql(
            "SELECT kind,status,COUNT(*) AS n FROM links GROUP BY kind,status ORDER BY kind,status",
        )->fetchAll()
        as $row
    ) {
        $markup .=
            $line .
            ($row["kind"] === "secret" ? "Secret" : "Deposit") .
            " · " .
            html(strtolower($row["status"])) .
            $cell .
            (int) $row["n"] .
            "</td></tr>";
    }
    $markup .= '</table><h2>Top creators</h2><table width="100%" cellpadding="8">';
    foreach (
        sql(
            "SELECT email,COUNT(*) AS n FROM events WHERE event='link_created' AND at>=? AND at<? AND email<>'' GROUP BY email ORDER BY n DESC,email LIMIT 5",
            [$from, $to],
        )->fetchAll()
        as $row
    ) {
        $markup .= $line . html($row["email"]) . $cell . (int) $row["n"] . "</td></tr>";
    }
    $markup .=
        '</table><p style="font-size:12px;color:#687176">Authorized sessions and client acknowledgements do not prove that a browser saved a file. Provider authentication failures outside this application are not included.</p><h2>Storage</h2><p>Current: ' .
        $used .
        "%; peak: " .
        ($peak === false || $peak === null
            ? "n/a"
            : html((string) $peak) . "%") .
        "<br>Free: " .
        number_format($free / 1073741824, 2) .
        " GiB<br>Active encrypted data: " .
        $mb($payload) .
        "; temporary reservations: " .
        $mb($temp) .
        "<br>Reclaimed: " .
        $mb((int) ($stats["cleanup"]["bytes"] ?? 0)) .
        "; orphan cleanup: " .
        $count("orphan_cleanup") .
        "<br>Encrypted uploads: " .
        $mb(
            (int) ($stats["upload_complete"]["bytes"] ?? 0) +
                (int) ($stats["deposit_complete"]["bytes"] ?? 0),
        ) .
        "; chunk data requested during acknowledged sessions (retries included): " .
        $mb((int) ($stats["retrieval_client_ack"]["bytes"] ?? 0)) .
        ".</p><h2>Availability and maintenance</h2>";
    foreach (["cleanup:", "daily:", "monthly:"] as $prefix) {
        $last = sql(
            "SELECT name,state,updated FROM jobs WHERE name LIKE ? ORDER BY updated DESC LIMIT 1",
            [$prefix . "%"],
        )->fetch();
        $markup .=
            "<p>" .
            html($prefix) .
            " " .
            ($last
                ? html($last["state"]) . " · " . gmdate("c", $last["updated"])
                : "No completed record") .
            "</p>";
    }
    $markup .= "<p>Certificate: " . html($cert["status"]) . "</p>";
    $filter =
        "at>=? AND at<? AND event NOT LIKE 'nginx_%' AND event<>'orphan_cleanup'";
    $totalEvents = (int) sql("SELECT COUNT(*) FROM events WHERE " . $filter, [
        $from,
        $to,
    ])->fetchColumn();
    $markup .=
        "<h2>Traceability — " .
        min($totalEvents, 200) .
        " of " .
        $totalEvents .
        ' events</h2><table class="log" width="100%"><thead><tr><th>Date (' . html(appZone()->getName()) . ')</th><th>Event</th><th>Link</th><th>Creator</th><th>Size</th></tr></thead><tbody>';
    foreach (
        sql(
            "SELECT at,event,link_id,email,bytes FROM events WHERE " .
                $filter .
                " ORDER BY at DESC LIMIT 200",
            [$from, $to],
        )->fetchAll()
        as $row
    ) {
        $at = new \DateTimeImmutable("@" . $row["at"])
            ->setTimezone(appZone())
            ->format("Y-m-d H:i");
        $markup .=
            '<tr><td data-label="Date">' .
            html($at) .
            '</td><td data-label="Event">' .
            html(eventLabel($row["event"])) .
            '</td><td data-label="Link">' .
            html(substr($row["link_id"] ?? "", 0, 8)) .
            '</td><td data-label="Creator">' .
            html($row["email"]) .
            '</td><td data-label="Size">' .
            ((int) $row["bytes"] > 0 ? $mb((int) $row["bytes"]) : "") .
            "</td></tr>";
    }
    $admin = rtrim(env("PUBLIC_URL"), "/");
    $markup .=
        "</tbody></table><h2>Recommended action</h2><p>" .
        ($used > 80 ||
        $count("cleanup_failed") > 0 ||
        $cert["status"] !== "valid"
            ? "Review storage, cleanup and certificate monitoring results."
            : "No action required.") .
        "</p>" .
        ($admin !== ""
            ? '<p><a href="' .
                html($admin . "/admin") .
                '" style="color:#0475bb">Open the administration console</a> (administrator group members).</p>'
            : "") .
        '<p style="color:#60708a;font-size:12px">Operational metadata only. No content, filenames, tokens or encryption keys are included.</p></td></tr></table></td></tr></table></body></html>';
    return ["subject" => $subject, "html" => $markup, "stats" => $stats];
}
function certificateStatus(): array
{
    $file = env("TLS_CERT_FILE", "/certs/live/share.example.com/fullchain.pem");
    if (!is_file($file)) {
        return ["status" => "not configured"];
    }
    $cert = openssl_x509_parse(file_get_contents($file));
    if (!$cert) {
        return ["status" => "invalid"];
    }
    return [
        "status" =>
            $cert["validTo_time_t"] > time() + 21 * 86400
                ? "valid"
                : "expiring",
        "expires" => $cert["validTo_time_t"],
    ];
}
function graphMail(string $recipient, string $subject, string $html, ?string $replyTo = null, ?string $fromName = null): array
{
    check(
        env("GRAPH_ENABLED", "false") === "true",
        503,
        "graph_not_configured",
    );
    check(filter_var($recipient, FILTER_VALIDATE_EMAIL) !== false);
    static $cached = ["token" => "", "exp" => 0];
    $tenant = env("GRAPH_TENANT_ID");
    $client = env("GRAPH_CLIENT_ID");
    check(
        (bool) preg_match('/^[a-f0-9-]{36}$/iD', $tenant) &&
            (bool) preg_match('/^[a-f0-9-]{36}$/iD', $client),
    );
    if ($cached["exp"] > time() + 120) {
        $result = graphSend($cached["token"], $recipient, $subject, $html, $replyTo, $fromName);
        if ($result["status"] === 401) {
            $cached = ["token" => "", "exp" => 0];
        }
        return $result;
    }
    $authority =
        "https://login.microsoftonline.com/" . $tenant . "/oauth2/v2.0/token";
    $fields = [
        "client_id" => $client,
        "grant_type" => "client_credentials",
        "scope" => "https://graph.microsoft.com/.default",
    ];
    if (env("GRAPH_PRIVATE_KEY_FILE")) {
        $cert = openssl_x509_read(
            file_get_contents(env("GRAPH_CERTIFICATE_FILE")),
        );
        check($cert !== false);
        $thumb = hex2bin(openssl_x509_fingerprint($cert, "sha1"));
        $b64 = fn($s) => rtrim(strtr(base64_encode($s), "+/", "-_"), "=");
        $head = $b64(
            json_encode([
                "alg" => "RS256",
                "typ" => "JWT",
                "x5t" => $b64($thumb),
            ]),
        );
        $claims = $b64(
            json_encode([
                "aud" => $authority,
                "iss" => $client,
                "sub" => $client,
                "jti" => id(),
                "nbf" => time() - 30,
                "exp" => time() + 300,
            ]),
        );
        $unsigned = $head . "." . $claims;
        check(
            openssl_sign(
                $unsigned,
                $signature,
                file_get_contents(env("GRAPH_PRIVATE_KEY_FILE")),
                OPENSSL_ALGO_SHA256,
            ),
        );
        $fields["client_assertion_type"] =
            "urn:ietf:params:oauth:client-assertion-type:jwt-bearer";
        $fields["client_assertion"] = $unsigned . "." . $b64($signature);
    } else {
        $fields["client_secret"] = secret("GRAPH_CLIENT_SECRET");
    }
    $token = http($authority, http_build_query($fields), [
        "Content-Type: application/x-www-form-urlencoded",
    ]);
    check($token["status"] === 200, 503, "graph_token_failed");
    $decoded = json_decode($token["body"], true);
    $access = $decoded["access_token"] ?? "";
    check($access !== "", 503, "graph_token_failed");
    $cached = [
        "token" => $access,
        "exp" => time() + (int) ($decoded["expires_in"] ?? 0),
    ];
    return graphSend($access, $recipient, $subject, $html, $replyTo, $fromName);
}
function graphSend(
    string $access,
    string $recipient,
    string $subject,
    string $html,
    ?string $replyTo = null,
    ?string $fromName = null,
): array {
    $payload = json_encode(
        [
            "message" => [
                "from" => [
                    "emailAddress" => [
                        "name" => $fromName ?? settings()["mailFromName"],
                        "address" => env("GRAPH_MAIL_SENDER"),
                    ],
                ],
                "subject" => $subject,
                "body" => ["contentType" => "HTML", "content" => $html],
                "toRecipients" => [
                    ["emailAddress" => ["address" => $recipient]],
                ],
            ] + ($replyTo ? ["replyTo" => [["emailAddress" => ["address" => $replyTo]]]] : []),
            "saveToSentItems" => true,
        ],
        JSON_THROW_ON_ERROR,
    );
    $response = http(
        "https://graph.microsoft.com/v1.0/users/" .
            rawurlencode(env("GRAPH_MAIL_SENDER")) .
            "/sendMail",
        $payload,
        ["Authorization: Bearer " . $access, "Content-Type: application/json"],
    );
    return [
        "status" => $response["status"],
        "retryAfter" => (int) ($response["headers"]["retry-after"] ?? 60),
        "requestId" => $response["headers"]["request-id"] ?? "",
    ];
}
function http(string $url, string $body, array $headers): array
{
    $responseHeaders = [];
    $curl = curl_init($url);
    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 25,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_HEADERFUNCTION => function ($_, $line) use (&$responseHeaders) {
            $p = explode(":", $line, 2);
            if (count($p) === 2) {
                $responseHeaders[strtolower(trim($p[0]))] = trim($p[1]);
            }
            return strlen($line);
        },
    ]);
    $result = curl_exec($curl);
    $status = curl_getinfo($curl, CURLINFO_HTTP_CODE);
    if ($result === false) {
        throw new \RuntimeException("Graph transport result ambiguous");
    }
    return [
        "status" => $status,
        "headers" => $responseHeaders,
        "body" => $result,
    ];
}
function job(string $name, callable $run, bool $mail = false): void
{
    $old = sql("SELECT * FROM jobs WHERE name=?", [$name])->fetch();
    if (
        $old &&
        ($old["state"] === "DONE" ||
            $old["state"] === "AMBIGUOUS" ||
            $old["state"] === "SENDING" ||
            $old["next_attempt"] > time())
    ) {
        return;
    }
    sql(
        "INSERT INTO jobs(name,state,updated,attempts) VALUES(?,'RUNNING',?,1) ON CONFLICT(name) DO UPDATE SET state='RUNNING',updated=excluded.updated,attempts=jobs.attempts+1",
        [$name, time()],
    );
    try {
        if ($mail) {
            check(
                env("GRAPH_ENABLED", "false") === "true",
                503,
                "graph_not_configured",
            );
            sql("UPDATE jobs SET state='SENDING',updated=? WHERE name=?", [
                time(),
                $name,
            ]);
        }
        $result = $run();
        if ($mail) {
            if ($result["status"] === 429) {
                sql(
                    "UPDATE jobs SET state='RETRY',next_attempt=?,detail='Graph throttled' WHERE name=?",
                    [
                        time() + max(60, min(86400, $result["retryAfter"])),
                        $name,
                    ],
                );
                return;
            }
            if (
                in_array($result["status"], [400, 401, 403, 404, 413], true) ||
                ($result["status"] === 503 && isset($result["retryAfter"]))
            ) {
                sql(
                    "UPDATE jobs SET state=CASE WHEN attempts>=50 THEN 'FAILED' ELSE 'RETRY' END,next_attempt=?,detail='Provider rejected the request' WHERE name=?",
                    [
                        time() +
                        max(60, min(86400, $result["retryAfter"] ?? 300)),
                        $name,
                    ],
                );
                return;
            }
            check($result["status"] === 202, 503, "graph_rejected");
        }
        sql(
            "UPDATE jobs SET state='DONE',updated=?,detail=?,next_attempt=0 WHERE name=?",
            [time(), json_encode($result), $name],
        );
    } catch (\Throwable $e) {
        $current = sql("SELECT state FROM jobs WHERE name=?", [
            $name,
        ])->fetchColumn();
        $ambiguous =
            $mail &&
            $current === "SENDING" &&
            (!($e instanceof ApiError) || $e->reason === "graph_rejected");
        sql(
            "UPDATE jobs SET state=?,updated=?,next_attempt=?,detail=? WHERE name=?",
            [
                $ambiguous
                    ? "AMBIGUOUS"
                    : ($mail &&
                    (int) sql("SELECT attempts FROM jobs WHERE name=?", [
                        $name,
                    ])->fetchColumn() >= 50
                        ? "FAILED"
                        : "RETRY"),
                time(),
                time() + 300,
                $e instanceof ApiError ? $e->reason : "job_failed",
                $name,
            ],
        );
        error_log(
            json_encode([
                "job" => strtok($name, ":"),
                "state" => $ambiguous ? "AMBIGUOUS" : "RETRY",
                "code" => $e instanceof ApiError ? $e->reason : "job_failed",
            ]),
        );
    }
}
function ingestLogs(): void
{
    foreach (glob("/logs/access.log*") ?: [] as $path) {
        if (!is_file($path)) {
            continue;
        }
        $inode = fileinode($path);
        $name = "log:" . $inode;
        $record = sql("SELECT detail FROM jobs WHERE name=?", [
            $name,
        ])->fetchColumn();
        $offset = (int) $record;
        if ($offset > filesize($path)) {
            $offset = 0;
        }
        $file = fopen($path, "r");
        fseek($file, $offset);
        $n = 0;
        while (($line = fgets($file)) !== false && $n++ < 10000) {
            $next = ftell($file);
            $entry = json_decode($line, true);
            if (
                is_array($entry) &&
                in_array($entry["status"] ?? 0, [401, 403, 429], true)
            ) {
                sql("INSERT OR IGNORE INTO events(id,at,event,link_id,email,kind,bytes) VALUES(?,?,?,?,?,?,?)", [
                    substr(hash("sha256", $inode . ":" . $offset), 0, 32),
                    strtotime($entry["at"]) ?: time(),
                    "nginx_" . $entry["status"],
                    null,
                    "",
                    "",
                    0,
                ]);
            }
            $offset = $next;
        }
        fclose($file);
        sql(
            "INSERT INTO jobs(name,state,updated,detail) VALUES(?,'DONE',?,?) ON CONFLICT(name) DO UPDATE SET updated=excluded.updated,detail=excluded.detail",
            [$name, time(), (string) $offset],
        );
    }
}
function monitor(): array
{
    $total = disk_total_space(root());
    $free = disk_free_space(root());
    if (!$total || $free === false) {
        throw new \RuntimeException("Disk statistics unavailable");
    }
    $used = (1 - $free / $total) * 100;
    sql("INSERT OR REPLACE INTO samples VALUES(?,?,?)", [
        time(),
        $used,
        (int) $free,
    ]);
    $inode = inodeStats();
    $pressure = max($used, $inode["usedPercent"] ?? 0);
    $old = sql(
        "SELECT detail FROM jobs WHERE name='storage-state'",
    )->fetchColumn();
    $level =
        $pressure > 90
            ? "CRITICAL"
            : ($pressure > 80
                ? "WARNING"
                : ($pressure < 75
                    ? "RECOVERED"
                    : ($old ?:
                    "RECOVERED")));
    if (!$old && $level === "RECOVERED") {
        sql(
            "INSERT INTO jobs(name,state,updated,detail) VALUES('storage-state','DONE',?,'RECOVERED')",
            [time()],
        );
        return ["usedPercent" => round($used, 1), "freeBytes" => (int) $free];
    }
    if ($level !== $old) {
        $pending = sql(
            "SELECT name FROM jobs WHERE name LIKE ? AND state IN ('RETRY','SENDING','AMBIGUOUS') ORDER BY updated DESC LIMIT 1",
            ["storage:" . $level . ":%"],
        )->fetchColumn();
        $name = $pending ?: "storage:" . $level . ":" . id();
        job(
            $name,
            fn() => graphMail(
                env("GRAPH_STORAGE_ALERT_RECIPIENT"),
                "[SecureShare][" .
                    $level .
                    "] Storage pressure " .
                    round($pressure) .
                    "%",
                mailLayout(
                    "Alerte stockage · Storage alert",
                    [
                        "Serveur : " . gethostname() . " · " . gmdate("c"),
                        "Utilisation : " . round($used, 1) . " % · Free bytes : " . (int) $free,
                        "Vérifiez le nettoyage et la capacité. Les données actives ne sont jamais supprimées pour libérer de la place. · Check cleanup and capacity; active data is never deleted to make space.",
                    ],
                    [["Console d’administration · Admin console", "/admin", true]],
                    "Métadonnées uniquement · Metadata only.",
                ),
            ),
            true,
        );
        $done = sql("SELECT state FROM jobs WHERE name=?", [
            $name,
        ])->fetchColumn();
        if ($done === "DONE") {
            sql(
                "INSERT INTO jobs(name,state,updated,detail) VALUES('storage-state','DONE',?,?) ON CONFLICT(name) DO UPDATE SET updated=excluded.updated,detail=excluded.detail",
                [time(), $level],
            );
        }
    }
    return ["usedPercent" => round($used, 1), "freeBytes" => (int) $free];
}

function retryPendingReports(): void
{
    foreach (
        sql(
            "SELECT name FROM jobs WHERE name LIKE 'weekly:%' AND state='RETRY' AND next_attempt<=? ORDER BY name LIMIT 3",
            [time()],
        )->fetchAll()
        as $row
    ) {
        $date = substr($row["name"], 7);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)) {
            continue;
        }
        $start = new \DateTimeImmutable(
            $date . " 00:00:00",
            appZone(),
        );
        $end = $start->modify("+7 days");
        job(
            $row["name"],
            function () use ($start, $end) {
                $report = report($start, $end);
                return graphMail(
                    env("GRAPH_WEEKLY_REPORT_RECIPIENT"),
                    $report["subject"],
                    $report["html"],
                );
            },
            true,
        );
    }
}

function mailLayout(
    string $title,
    array $lines,
    array $buttons,
    string $note = "",
    string $lang = "fr",
): string {
    $s = settings();
    $accent = preg_match('/^#[0-9a-f]{6}$/iD', $s["accent"])
        ? $s["accent"]
        : "#0475bb";
    $base = rtrim(env("PUBLIC_URL"), "/");
    $body = "";
    foreach ($lines as $line) {
        $body .=
            '<p style="margin:0 0 14px;font-size:16px;line-height:1.55;color:#102744">' .
            html($line) .
            "</p>";
    }
    $actions = "";
    foreach ($buttons as [$label, $path, $primary]) {
        $actions .=
            '<a class="btn" href="' .
            html($base . $path) .
            '" style="display:inline-block;margin:6px 8px 6px 0;padding:14px 22px;border-radius:10px;font-weight:bold;font-size:15px;text-decoration:none;' .
            ($primary
                ? "background:" . $accent . ";color:#ffffff;border:2px solid " . $accent
                : "background:#ffffff;color:#102744;border:2px solid #c9d8e8") .
            '">' .
            html($label) .
            "</a>";
    }
    return '<!doctype html><html lang="' . normLang($lang) . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="color-scheme" content="light"><style>@media (max-width:520px){.card{padding:20px!important}.btn{display:block!important;margin:8px 0!important;text-align:center}}</style></head><body style="margin:0;background:#edf3fa;font-family:Segoe UI,Arial,sans-serif"><table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td align="center" style="padding:24px 12px"><table role="presentation" width="560" cellpadding="0" cellspacing="0" style="width:100%;max-width:560px"><tr><td style="background:#052e47;border-radius:14px 14px 0 0;padding:22px 28px"><span style="font-size:22px;font-weight:bold;letter-spacing:.5px;color:#ffffff">' .
        html($s["mailFromName"]) .
        '</span><span style="display:block;margin-top:4px;font-size:12px;color:#8ed1fc">' .
        html($s["organisation"]) .
        '</span></td></tr><tr><td class="card" style="background:#ffffff;border-radius:0 0 14px 14px;padding:30px 28px"><h1 style="margin:0 0 18px;font-size:22px;color:' .
        $accent .
        '">' .
        html($title) .
        "</h1>" .
        $body .
        '<div style="margin:22px 0 8px">' .
        $actions .
        '</div><p style="margin:22px 0 0;font-size:12px;line-height:1.5;color:#60708a">' .
        html($note) .
        "</p></td></tr></table></td></tr></table></body></html>";
}
function linkInvitationMail(array $l, string $sender, string $message, string $lang, string $path): array
{
    $lang = normLang($lang);
    $deposit = $l["kind"] === "deposit";
    $zone = appZone();
    $format = ["fr" => "d/m/Y H:i", "en" => "Y-m-d H:i", "es" => "d/m/Y H:i", "sk" => "d. m. Y H:i"][$lang];
    $when = (new \DateTimeImmutable("@" . (int) $l["expires"]))->setTimezone($zone)->format($format);
    $protected = (bool) (json_decode((string) $l["crypto"], true)["password"] ?? false);
    $T = [
        "fr" => [
            "secret" => ["%s a partagé un contenu chiffré avec vous.", "%s a partagé un lien sécurisé avec vous", "Un contenu sécurisé vous attend", "Ouvrir le lien sécurisé"],
            "deposit" => ["%s vous invite à déposer des fichiers ou un message de façon sécurisée.", "%s vous invite à déposer des fichiers", "Déposez vos fichiers en sécurité", "Déposer mes fichiers"],
            "until" => "Disponible jusqu’au %s (%s).",
            "password" => "Un mot de passe est requis. Il vous sera communiqué séparément.",
            "note" => "Chiffré dans votre navigateur : vous seul pouvez le lire. Si vous ne connaissez pas l’expéditeur, ignorez ce message.",
        ],
        "en" => [
            "secret" => ["%s shared encrypted content with you.", "%s shared a secure link with you", "A secure item is waiting for you", "Open the secure link"],
            "deposit" => ["%s invites you to send files or a message securely.", "%s invites you to send files securely", "Send your files securely", "Send my files"],
            "until" => "Available until %s (%s).",
            "password" => "A password is required. It will be given to you separately.",
            "note" => "Encrypted in your browser: only you can read it. If you do not know the sender, ignore this message.",
        ],
        "es" => [
            "secret" => ["%s ha compartido contenido cifrado con usted.", "%s ha compartido un enlace seguro con usted", "Le espera un contenido seguro", "Abrir el enlace seguro"],
            "deposit" => ["%s le invita a enviar archivos o un mensaje de forma segura.", "%s le invita a enviar archivos de forma segura", "Envíe sus archivos de forma segura", "Enviar mis archivos"],
            "until" => "Disponible hasta el %s (%s).",
            "password" => "Se requiere una contraseña. Se le comunicará por separado.",
            "note" => "Cifrado en su navegador: solo usted puede leerlo. Si no conoce al remitente, ignore este mensaje.",
        ],
        "sk" => [
            "secret" => ["%s s vami zdieľa zašifrovaný obsah.", "%s s vami zdieľa zabezpečený odkaz", "Čaká na vás zabezpečený obsah", "Otvoriť zabezpečený odkaz"],
            "deposit" => ["%s vás pozýva bezpečne odoslať súbory alebo správu.", "%s vás pozýva bezpečne odoslať súbory", "Bezpečne odošlite svoje súbory", "Odoslať moje súbory"],
            "until" => "Dostupné do %s (%s).",
            "password" => "Vyžaduje sa heslo. Dostanete ho oddelene.",
            "note" => "Zašifrované vo vašom prehliadači: prečítať ho môžete iba vy. Ak odosielateľa nepoznáte, správu ignorujte.",
        ],
    ][$lang];
    [$intro, $subject, $title, $button] = $T[$deposit ? "deposit" : "secret"];
    $lines = [sprintf($intro, $sender)];
    if ($message !== "") {
        $lines[] = "« " . $message . " »";
    }
    $lines[] = sprintf($T["until"], $when, $zone->getName());
    if ($protected) {
        $lines[] = $T["password"];
    }
    foreach (preg_split('/\R/', (string) settings()["mailSignature"]) ?: [] as $sig) {
        if (trim($sig) !== "") {
            $lines[] = trim($sig);
        }
    }
    return [
        "[" . settings()["mailFromName"] . "] " . sprintf($subject, $sender),
        mailLayout($title, $lines, [[$button, $path, true]], $T["note"], $lang),
    ];
}
function warnExpiring(): void
{
    $now = time();
    foreach (
        sql(
            "SELECT * FROM links WHERE status='ACTIVE' AND used=0 AND email<>'' AND expires>? AND expires<=? AND expires-created>7200 AND NOT EXISTS(SELECT 1 FROM events e WHERE e.link_id=links.id AND e.event='expiry_warning') LIMIT 20",
            [$now, $now + 7200],
        )->fetchAll()
        as $l
    ) {
        tx(fn() => event("expiry_warning", $l));
    }
}
function notificationMail(string $event, string $lang, ?string $deepPath = null, string $who = ""): array
{
    $lang = normLang($lang);
    $T = [
        "deposit_complete" => [
            "fr" => ["Vous avez reçu des fichiers", "Fichiers reçus", "Quelqu’un a déposé des fichiers ou un message pour vous. Cliquez sur le bouton pour les récupérer.", "Récupérer mes fichiers"],
            "en" => ["You received files", "Files received", "Someone sent you files or a message. Click the button to get them.", "Get my files"],
            "es" => ["Ha recibido archivos", "Archivos recibidos", "Alguien le ha enviado archivos o un mensaje. Pulse el botón para recuperarlos.", "Recuperar mis archivos"],
            "sk" => ["Dostali ste súbory", "Súbory prijaté", "Niekto vám poslal súbory alebo správu. Kliknutím na tlačidlo ich získate.", "Získať moje súbory"],
        ],
        "reuse_attempt" => [
            "fr" => ["Tentative d’ouverture d’un lien déjà utilisé", "Lien déjà utilisé : tentative d’ouverture", "Quelqu’un a tenté d’ouvrir un de vos liens qui avait déjà été utilisé. Son contenu n’est plus disponible. Si ce n’est pas le destinataire, le lien a peut-être été transmis.", "Voir mes liens"],
            "en" => ["Attempt to open a used link", "Used link: opening attempt", "Someone tried to open one of your links that had already been used. Its content is no longer available. If it was not the recipient, the link may have been forwarded.", "See my links"],
            "es" => ["Intento de abrir un enlace ya usado", "Enlace ya usado: intento de apertura", "Alguien intentó abrir uno de sus enlaces que ya se había usado. Su contenido ya no está disponible. Si no era el destinatario, es posible que el enlace se haya reenviado.", "Ver mis enlaces"],
            "sk" => ["Pokus o otvorenie použitého odkazu", "Použitý odkaz: pokus o otvorenie", "Niekto sa pokúsil otvoriť jeden z vašich odkazov, ktorý už bol použitý. Jeho obsah už nie je dostupný. Ak to nebol príjemca, odkaz mohol byť preposlaný.", "Zobraziť moje odkazy"],
        ],
        "retrieval_client_ack" => [
            "fr" => ["Votre message a été ouvert", "Message ouvert", "Le destinataire vient d’ouvrir ce que vous lui avez envoyé.", "Voir mes liens"],
            "en" => ["Your message was opened", "Message opened", "The recipient just opened what you sent.", "See my links"],
            "es" => ["Su mensaje ha sido abierto", "Mensaje abierto", "El destinatario acaba de abrir lo que usted le envió.", "Ver mis enlaces"],
            "sk" => ["Vaša správa bola otvorená", "Správa otvorená", "Príjemca práve otvoril to, čo ste mu poslali.", "Zobraziť moje odkazy"],
        ],
        "expiry_warning" => [
            "fr" => ["Votre lien expire bientôt", "Lien bientôt expiré", "Personne n’a encore ouvert votre lien et il expire dans moins de 2 heures.", "Prolonger mon lien"],
            "en" => ["Your link expires soon", "Link expiring soon", "Nobody has opened your link yet and it expires in less than 2 hours.", "Extend my link"],
            "es" => ["Su enlace caduca pronto", "Enlace a punto de caducar", "Nadie ha abierto aún su enlace y caduca en menos de 2 horas.", "Prolongar mi enlace"],
            "sk" => ["Platnosť vášho odkazu čoskoro skončí", "Odkaz čoskoro vyprší", "Váš odkaz zatiaľ nikto neotvoril a vyprší za menej ako 2 hodiny.", "Predĺžiť môj odkaz"],
        ],
        "link_locked" => [
            "fr" => ["Votre lien a été verrouillé", "Lien verrouillé", "Plusieurs mots de passe erronés ont été saisis sur l’un de vos liens. Il est bloqué quelques minutes. Si ce n’était pas prévu, supprimez-le.", "Voir mes liens"],
            "en" => ["Your link was locked", "Link locked", "Several wrong passwords were entered on one of your links. It is blocked for a few minutes. If this was unexpected, delete it.", "See my links"],
            "es" => ["Su enlace ha sido bloqueado", "Enlace bloqueado", "Se introdujeron varias contraseñas incorrectas en uno de sus enlaces. Queda bloqueado unos minutos. Si no lo esperaba, elimínelo.", "Ver mis enlaces"],
            "sk" => ["Váš odkaz bol uzamknutý", "Odkaz uzamknutý", "Na jednom z vašich odkazov bolo zadaných viac nesprávnych hesiel. Je na niekoľko minút zablokovaný. Ak to nebolo očakávané, zmažte ho.", "Zobraziť moje odkazy"],
        ],
    ];
    $note = [
        "fr" => "Cette notification ne contient ni fichier, ni mot de passe.",
        "en" => "This notification contains no files or passwords.",
        "es" => "Esta notificación no contiene archivos ni contraseñas.",
        "sk" => "Toto oznámenie neobsahuje súbory ani heslá.",
    ][$lang];
    [$subject, $title, $line, $button] = ($T[$event] ?? $T["retrieval_client_ack"])[$lang];
    $lines = [$line];
    if ($who !== "" && $event === "retrieval_client_ack") {
        $lines[] = sprintf(["fr" => "Ouvert par %s.", "en" => "Opened by %s.", "es" => "Abierto por %s.", "sk" => "Otvorené: %s."][$lang], $who);
    }
    $target = $deepPath !== null && preg_match('~^/r/[A-Za-z0-9_-]{43}$~D', $deepPath) ? $deepPath : "/app";
    return [
        "[" . settings()["mailFromName"] . "] " . $subject,
        mailLayout($title, $lines, [[$button, "/oauth2/start?rd=" . rawurlencode($target), true]], $note, $lang),
    ];
}
function sendEventNotifications(): void
{
    $rows = sql("SELECT j.name,e.event,e.email,e.link_id AS link,COALESCE(l.lang,'fr') AS lang,COALESCE(l.owner,'') AS owner FROM jobs j JOIN events e ON j.name='notification:' || e.id LEFT JOIN links l ON l.id=e.link_id WHERE (j.state IN ('QUEUED','RETRY') OR (j.state='RUNNING' AND j.updated<?)) AND j.next_attempt<=? ORDER BY j.updated LIMIT 5", [time() - 600, time()])->fetchAll();
    foreach ($rows as $row) {
        job($row["name"], function () use ($row) {
            if ($row["owner"] !== "" && !notifyWanted($row["event"], $row["owner"])) {
                sql("DELETE FROM settings WHERE key=?", ["who:" . substr($row["name"], strlen("notification:"))]);
                return ["status" => 202, "skipped" => true];
            }
            $path = $row["event"] === "deposit_complete" && $row["link"] ? recoveryPath($row["link"]) : null;
            $key = "who:" . substr($row["name"], strlen("notification:"));
            $who = (string) sql("SELECT value FROM settings WHERE key=?", [$key])->fetchColumn();
            [$subject, $html] = notificationMail($row["event"], $row["lang"], $path, $who);
            $r = graphMail($row["email"], $subject, $html);
            if (($r["status"] ?? 0) === 202) {
                sql("DELETE FROM settings WHERE key=?", [$key]);
            }
            return $r;
        }, true);
    }
}

function sendOutbox(): void
{
    $rows = sql("SELECT key,value,updated FROM settings WHERE key LIKE 'outbox:%' ORDER BY updated LIMIT 5")->fetchAll();
    $due = sql("SELECT key,value,updated FROM settings WHERE key LIKE 'remind:%' AND key<=? ORDER BY key LIMIT 5", ["remind:" . sprintf("%010d", time()) . "~"])->fetchAll();
    foreach (array_merge($rows, $due) as $row) {
        $p = ($plain = openBox($row["value"])) !== null ? json_decode($plain, true) : null;
        if (!is_array($p) || !isset($p["to"], $p["html"])) {
            sql("DELETE FROM settings WHERE key=?", [$row["key"]]);
            continue;
        }
        if (($p["next"] ?? 0) > time()) {
            continue;
        }
        if (!empty($p["unused"])) {
            $l = sql("SELECT status,used,expires FROM links WHERE id=?", [$p["link"] ?? ""])->fetch();
            $opened = isset($p["tok"]) ? (int) sql("SELECT used FROM link_tokens WHERE token_hash=?", [$p["tok"]])->fetchColumn() : (int) ($l["used"] ?? 0);
            if (!$l || $opened > 0 || !in_array($l["status"], ["ACTIVE", "UPLOADING"], true) || $l["expires"] <= time() + 600) {
                sql("DELETE FROM settings WHERE key=?", [$row["key"]]);
                continue;
            }
        }
        $failed = false;
        foreach ($p["to"] as $x) {
            if (in_array($x, $p["done"], true)) {
                continue;
            }
            try {
                $r = graphMail($x, $p["subject"], $p["html"], $p["reply"], $p["from"]);
                $ok = ($r["status"] ?? 0) === 202;
            } catch (\Throwable) {
                $ok = false;
            }
            if (!$ok) {
                $failed = true;
                break;
            }
            $p["done"][] = $x;
            sql("UPDATE settings SET value=? WHERE key=?", [sealBox(json_encode($p)), $row["key"]]);
        }
        if (!$failed) {
            sql("DELETE FROM settings WHERE key=?", [$row["key"]]);
            continue;
        }
        $p["tries"]++;
        if ($p["tries"] >= 5 || $row["updated"] < time() - 3600) {
            sql("DELETE FROM settings WHERE key=?", [$row["key"]]);
            event("link_email_failed", ["id" => $p["link"] ?? null, "email" => $p["reply"] ?? ""]);
            continue;
        }
        $p["next"] = time() + 20 * $p["tries"];
        sql("UPDATE settings SET value=? WHERE key=?", [sealBox(json_encode($p)), $row["key"]]);
    }
}
function opsAlert(string $key, string $subject, string $detail): void
{
    job(
        "anomaly:" . $key . ":" . gmdate("YmdH"),
        fn() => graphMail(
            env("GRAPH_STORAGE_ALERT_RECIPIENT"),
            "[" . settings()["mailFromName"] . "] " . $subject,
            mailLayout(
                $subject,
                [$detail, "Métadonnées uniquement · Metadata only."],
                [["Console d’administration · Admin console", "/admin", true]],
            ),
        ),
        true,
    );
}
// Alert tech support when e-mails keep failing (invitations that gave up, notifications stuck in retry).
function mailWatch(): array
{
    $since = time() - 3600;
    $gaveUp = (int) sql("SELECT COUNT(*) FROM events WHERE at>? AND event='link_email_failed'", [$since])->fetchColumn();
    $stuck = (int) sql(
        "SELECT COUNT(*) FROM jobs WHERE state IN ('RETRY','FAILED','AMBIGUOUS') AND updated>? AND (name LIKE 'notification:%' OR name LIKE 'digest:%' OR name LIKE 'weekly:%')",
        [$since],
    )->fetchColumn();
    if ($gaveUp >= 1 || $stuck >= 3) {
        opsAlert("mail", "E-mails en échec · Mail delivery failing", "Invitations abandonnées : " . $gaveUp . " · Notifications en échec : " . $stuck . " (dernière heure · last hour)");
    }
    return ["gaveUp" => $gaveUp, "stuck" => $stuck];
}
// Weekly reminder of the links a user still has open (metadata only), built per owner.
function linkDigestFor(string $owner): ?array
{
    $now = time();
    $rows = sql("SELECT id,kind,created,expires,max_uses,used,email,lang FROM links WHERE owner=? AND status='ACTIVE' AND expires>? ORDER BY expires LIMIT 15", [$owner, $now])->fetchAll();
    if (!$rows) {
        return null;
    }
    $total = (int) sql("SELECT COUNT(*) FROM links WHERE owner=? AND status='ACTIVE' AND expires>?", [$owner, $now])->fetchColumn();
    $email = "";
    foreach ($rows as $r) {
        if (filter_var($r["email"], FILTER_VALIDATE_EMAIL)) {
            $email = $r["email"];
            break;
        }
    }
    if ($email === "") {
        return null;
    }
    $lang = normLang((string) sql("SELECT lang FROM links WHERE owner=? ORDER BY created DESC LIMIT 1", [$owner])->fetchColumn());
    $T = [
        "fr" => ["Vos liens encore ouverts (%d)", "Liens encore ouverts", "Vous avez %d lien(s) encore actif(s). Supprimez ceux dont vous n’avez plus besoin.", ["secret" => "Envoi", "deposit" => "Dépôt"], "expire le", "ouvertures", "… et %d autre(s)", "Gérer mes liens", "Ce message ne contient ni fichier, ni lien d’accès.", "Gérer mes notifications"],
        "en" => ["Your open links (%d)", "Open links", "You have %d link(s) still active. Delete the ones you no longer need.", ["secret" => "Send", "deposit" => "Deposit"], "expires", "openings", "… and %d more", "Manage my links", "This message contains no files or access links.", "Manage my notifications"],
        "es" => ["Sus enlaces abiertos (%d)", "Enlaces abiertos", "Tiene %d enlace(s) aún activo(s). Elimine los que ya no necesite.", ["secret" => "Envío", "deposit" => "Depósito"], "caduca el", "aperturas", "… y %d más", "Gestionar mis enlaces", "Este mensaje no contiene archivos ni enlaces de acceso.", "Gestionar mis notificaciones"],
        "sk" => ["Vaše otvorené odkazy (%d)", "Otvorené odkazy", "Máte %d stále aktívnych odkazov. Zmažte tie, ktoré už nepotrebujete.", ["secret" => "Odoslanie", "deposit" => "Odovzdanie"], "vyprší", "otvorení", "… a ďalších %d", "Spravovať moje odkazy", "Táto správa neobsahuje súbory ani prístupové odkazy.", "Spravovať moje oznámenia"],
    ][$lang];
    $lines = [sprintf($T[2], $total)];
    foreach ($rows as $r) {
        $when = (new \DateTimeImmutable("@" . (int) $r["expires"]))->setTimezone(appZone())->format("d/m/Y H:i");
        $lines[] = ($T[3][$r["kind"]] ?? $r["kind"]) . " · " . substr($r["id"], 0, 8) . " · " . $T[4] . " " . $when . " · " . (int) $r["used"] . "/" . (int) $r["max_uses"] . " " . $T[5];
    }
    if ($total > count($rows)) {
        $lines[] = sprintf($T[6], $total - count($rows));
    }
    return [
        "email" => $email,
        "subject" => "[" . settings()["mailFromName"] . "] " . sprintf($T[0], $total),
        "html" => mailLayout($T[1], $lines, [[$T[7], "/oauth2/start?rd=" . rawurlencode("/app"), true], [$T[9], "/oauth2/start?rd=" . rawurlencode("/app?prefs=1"), false]], $T[8], $lang),
    ];
}
// Mondays from 08:00 (and until Tuesday, to survive a short outage): one mail per user with open links.
function sendLinkDigests(\DateTimeImmutable $now): void
{
    $monday = $now->modify("monday this week")->setTime(8, 0);
    if ($now < $monday || $now > $monday->modify("+2 days")) {
        return;
    }
    $week = $monday->format("Y-m-d");
    foreach (sql("SELECT DISTINCT owner FROM links WHERE status='ACTIVE' AND expires>? ORDER BY owner LIMIT 200", [time()])->fetchAll(\PDO::FETCH_COLUMN) as $owner) {
        $name = "digest:" . $week . ":" . substr(hash("sha256", $owner), 0, 16);
        if (sql("SELECT 1 FROM jobs WHERE name=? AND state='DONE'", [$name])->fetchColumn() || !profilePrefs($owner)["digest"]) {
            continue;
        }
        job($name, function () use ($owner) {
            $d = linkDigestFor($owner);
            return $d ? graphMail($d["email"], $d["subject"], $d["html"]) : ["status" => 202, "skipped" => true];
        }, true);
    }
}
function securityWatch(): array
{
    $since = time() - 600;
    $n = fn(string $where) => (int) sql("SELECT COUNT(*) FROM events WHERE at>? AND " . $where, [$since])->fetchColumn();
    $found = [];
    foreach (
        [
            "wrong_password" => [$n("event='wrong_password'"), 20, "Mots de passe erronés · Wrong passwords"],
            "link_created" => [$n("event='link_created'"), 100, "Créations de liens · Link creations"],
            "denied" => [$n("event LIKE 'nginx_%'"), 200, "Refus 401/403/429 · Denied requests"],
        ] as $key => [$count, $limit, $label]
    ) {
        if ($count >= $limit) {
            $found[$key] = $count;
            opsAlert($key, "Anomalie · Anomaly", $label . " : " . $count . " / 10 min");
        }
    }
    return $found;
}
// ---- SIEM export: audit events (no file names, no link keys) pushed as a JSON webhook or RFC 5424 syslog.
function siemHostAllowed(string $host): bool
{
    $ips = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ? [$host] : (gethostbynamel($host) ?: []);
    if (!$ips) {
        return false;
    }
    foreach ($ips as $ip) {
        $n = ip2long($ip);
        if ($n === false) {
            return false;
        }
        foreach ([["127.0.0.0", 8], ["0.0.0.0", 8], ["169.254.0.0", 16]] as [$net, $bits]) {
            $mask = -1 << (32 - $bits);
            if (($n & $mask) === (ip2long($net) & $mask)) {
                return false;
            }
        }
    }
    return true;
}
function siemEndpoint(string $mode, string $target): array
{
    if ($mode === "webhook") {
        $u = parse_url($target);
        return [(string) ($u["host"] ?? ""), (int) ($u["port"] ?? 443)];
    }
    preg_match('/^([A-Za-z0-9.-]{1,253}):([0-9]{1,5})$/D', $target, $m);
    return [$m[1] ?? "", (int) ($m[2] ?? 0)];
}
function siemValidate(string $mode, string $target): void
{
    if ($mode === "off") {
        return;
    }
    if ($mode === "webhook") {
        $u = parse_url($target);
        check(
            is_array($u) &&
                ($u["scheme"] ?? "") === "https" &&
                !isset($u["user"]) &&
                !isset($u["pass"]) &&
                !isset($u["fragment"]),
        );
    } else {
        check(preg_match('/^[A-Za-z0-9.-]{1,253}:[0-9]{1,5}$/D', $target) === 1);
    }
    [$host, $port] = siemEndpoint($mode, $target);
    check($host !== "" && $port >= 1 && $port <= 65535 && siemHostAllowed($host));
}
function siemEvents(array $rows): array
{
    return array_map(
        fn($r) => [
            "id" => $r["id"],
            "time" => gmdate("Y-m-d\TH:i:s\Z", (int) $r["at"]),
            "event" => $r["event"],
            "link" => $r["link_id"],
            "user" => $r["email"],
            "kind" => $r["kind"],
            "bytes" => (int) $r["bytes"],
            "chain" => $r["chain"],
        ],
        $rows,
    );
}
function siemWebhookRequest(array $events, string $app, string $secret): array
{
    $body = json_encode(
        ["source" => "secureshare", "app" => $app, "events" => $events],
        JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
    );
    $headers = ["Content-Type: application/json", "X-SecureShare-Events: " . count($events)];
    if ($secret !== "") {
        $headers[] = "Authorization: Bearer " . $secret;
        $headers[] = "X-SecureShare-Signature: sha256=" . hash_hmac("sha256", $body, $secret);
    }
    return [$body, $headers];
}
function siemSyslogLines(array $events, string $host): array
{
    return array_map(
        fn($e) => "<134>1 " . $e["time"] . " " . $host . " secureshare - " .
            preg_replace('/[^A-Za-z0-9_.-]/', "_", substr((string) $e["event"], 0, 32)) . " - " .
            json_encode($e, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        $events,
    );
}
function siemDeliver(array $rows, array $s): void
{
    $events = siemEvents($rows);
    $mode = (string) $s["siemMode"];
    [$host, $port] = siemEndpoint($mode, (string) $s["siemTarget"]);
    check($host !== "" && siemHostAllowed($host), 502, "siem_failed");
    if ($mode === "webhook") {
        $secret = $s["siemSecret"] !== "" ? (string) openBox((string) $s["siemSecret"]) : "";
        [$body, $headers] = siemWebhookRequest($events, (string) $s["appName"], $secret);
        $r = http((string) $s["siemTarget"], $body, $headers);
        check($r["status"] >= 200 && $r["status"] < 300, 502, "siem_failed");
        return;
    }
    $name = preg_replace('/[^A-Za-z0-9.-]/', "", (string) gethostname()) ?: "-";
    $udp = $mode === "syslog-udp";
    $sock = @stream_socket_client(($udp ? "udp" : "tcp") . "://" . $host . ":" . $port, $errno, $errstr, 5);
    check($sock !== false, 502, "siem_failed");
    stream_set_timeout($sock, 5);
    try {
        foreach (siemSyslogLines($events, $name) as $line) {
            $data = $udp ? $line : $line . "\n";
            for ($sent = 0; $sent < strlen($data); ) {
                $n = @fwrite($sock, substr($data, $sent));
                check($n !== false && $n > 0, 502, "siem_failed");
                $sent += $n;
            }
        }
    } finally {
        fclose($sock);
    }
}
function siemFlush(bool $wait = false): array
{
    $s = settings(true);
    if ($s["siemMode"] === "off") {
        return ["sent" => 0];
    }
    $state = json_decode((string) sql("SELECT value FROM settings WHERE key='siem:state'")->fetchColumn(), true) ?: [];
    if (!$wait && ($state["next"] ?? 0) > time()) {
        return ["sent" => 0, "waiting" => true];
    }
    $lock = fopen(root() . "/siem.lock", "c");
    if (!$lock || !flock($lock, $wait ? LOCK_EX : LOCK_EX | LOCK_NB)) {
        return ["sent" => 0, "busy" => true];
    }
    try {
        $cursor = (int) sql("SELECT value FROM settings WHERE key='siem:cursor'")->fetchColumn();
        $sent = 0;
        for ($i = 0; $i < 5; $i++) {
            $rows = sql(
                "SELECT rowid AS rid,id,at,event,link_id,email,kind,bytes,chain FROM events WHERE rowid>? ORDER BY rowid LIMIT 200",
                [$cursor],
            )->fetchAll();
            if (!$rows) {
                break;
            }
            siemDeliver($rows, $s);
            $cursor = (int) end($rows)["rid"];
            sql(
                "INSERT INTO settings(key,value,updated) VALUES('siem:cursor',?,?) ON CONFLICT(key) DO UPDATE SET value=excluded.value,updated=excluded.updated",
                [(string) $cursor, time()],
            );
            $sent += count($rows);
        }
        sql("DELETE FROM settings WHERE key='siem:state'");
        return ["sent" => $sent];
    } catch (\Throwable $e) {
        // Retry once a minute; alert tech support after ten minutes without a successful delivery.
        $since = (int) ($state["since"] ?? time());
        sql(
            "INSERT INTO settings(key,value,updated) VALUES('siem:state',?,?) ON CONFLICT(key) DO UPDATE SET value=excluded.value,updated=excluded.updated",
            [json_encode(["since" => $since, "next" => time() + 60]), time()],
        );
        if (time() - $since >= 600) {
            $min = intdiv(time() - $since, 60);
            opsAlert("siem", "Export SIEM en échec · SIEM export failing", "Aucun envoi réussi depuis " . $min . " min · No successful delivery for " . $min . " min");
        }
        throw $e instanceof ApiError ? $e : new ApiError(502, "siem_failed");
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}
function tick(): void
{
    $lock = fopen(root() . "/worker.lock", "c");
    if (!flock($lock, LOCK_EX | LOCK_NB)) {
        return;
    }
    try {
        sql(
            "INSERT OR IGNORE INTO jobs(name,state,updated) VALUES('installed','DONE',?)",
            [time()],
        );
        job("cleanup:" . intdiv(time(), 300), fn() => cleanup());
        job("monitor:" . intdiv(time(), 300), function () {
            ingestLogs();
            return monitor();
        });
        $now = new \DateTimeImmutable("now", appZone());
        $date = $now->format("Y-m-d");
        job("daily:" . $date, function () {
            db()->exec("PRAGMA optimize");
            $chain = auditVerify();
            if (!$chain["ok"]) {
                opsAlert("audit", "Journal d’audit altéré · Audit trail tampering", "Rupture de chaîne · Chain broken at " . ($chain["brokenAt"] ?? "?"));
            }
            $c = certificateStatus();
            if ($c["status"] !== "valid") {
                job(
                    "certificate:" . gmdate("Y-m-d"),
                    fn() => graphMail(
                        env("GRAPH_STORAGE_ALERT_RECIPIENT"),
                        "[" . settings()["mailFromName"] . "] Certificat à vérifier · Certificate requires attention",
                        mailLayout(
                            "Certificat TLS · TLS certificate",
                            ["Vérifiez le renouvellement et la validité du certificat. · Check TLS renewal and validity."],
                            [["Console d’administration · Admin console", "/admin", true]],
                        ),
                    ),
                    true,
                );
            }
            return ["certificate" => $c];
        });
        job("security:" . intdiv(time(), 600), fn() => securityWatch());
        job("mailwatch:" . intdiv(time(), 600), fn() => mailWatch());
        try {
            siemFlush();
        } catch (\Throwable) {
            error_log(json_encode(["job" => "siem", "code" => "siem_failed"]));
        }
        sendLinkDigests($now);
        warnExpiring();
        sendEventNotifications();
        retryPendingReports();
        [$start, $end] = previousWeek($now);
        $due = $end->setTime(9, 0);
        $installed = (int) sql(
            "SELECT updated FROM jobs WHERE name='installed'",
        )->fetchColumn();
        if ($now >= $due && $due->getTimestamp() >= $installed) {
            job(
                "weekly:" . $start->format("Y-m-d"),
                function () use ($start, $end) {
                    $r = report($start, $end);
                    return graphMail(
                        env("GRAPH_WEEKLY_REPORT_RECIPIENT"),
                        $r["subject"],
                        $r["html"],
                    );
                },
                true,
            );
        }
        if ($now >= $now->setTime(3, 30)) {
            job("maintenance:" . $date, fn() => maintenance());
        }
        sql(
            "INSERT INTO jobs(name,state,updated) VALUES('heartbeat','DONE',?) ON CONFLICT(name) DO UPDATE SET updated=excluded.updated",
            [time()],
        );
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}
