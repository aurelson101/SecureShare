<?php
declare(strict_types=1);
namespace SecureShare;
function link(string $token, bool $recovery = false, bool $personal = false): array
{
    $v = sql(
        "SELECT * FROM links WHERE " .
            ($recovery ? "recovery_hash" : "token_hash") .
            "=?",
        [hashToken($token)],
    )->fetch();
    if (!$v && $personal) {
        // A personal one-time token minted for one e-mail recipient.
        $v = sql(
            "SELECT l.*,t.token_hash AS tok_hash,t.used AS tok_used,t.email AS tok_email FROM link_tokens t JOIN links l ON l.id=t.link_id WHERE t.token_hash=?",
            [hashToken($token)],
        )->fetch();
    }
    check((bool) $v, 404, "not_found");
    check((int) ($v["tok_used"] ?? 0) !== 2, 410, "unavailable");
    return $v;
}
function available(array $l): void
{
    check(
        in_array($l["status"], ["ACTIVE", "UPLOADING"], true) &&
            $l["expires"] > time(),
        410,
        "unavailable",
    );
}
function owner(array $l, array $a): void
{
    check(hash_equals($l["owner"], $a["id"]), 404, "not_found");
}
function proof(array $l, mixed $proof): void
{
    if ($l["password_hash"]) {
        check(
            (int) sql(
                "SELECT COUNT(*) FROM events WHERE event='wrong_password' AND link_id=? AND at>?",
                [$l["id"], time() - 900],
            )->fetchColumn() < 10,
            429,
            "quota",
        );
        if (
            !is_string($proof) ||
            strlen($proof) > 100 ||
            !password_verify($proof, $l["password_hash"])
        ) {
            event("wrong_password", $l);
            if (
                (int) sql(
                    "SELECT COUNT(*) FROM events WHERE event='wrong_password' AND link_id=? AND at>?",
                    [$l["id"], time() - 900],
                )->fetchColumn() === 10
            ) {
                event("link_locked", $l);
            }
            throw new ApiError(403, "wrong_password");
        }
    }
}
function cryptoParams(mixed $c, bool $deposit): array
{
    check(is_array($c) && ($c["v"] ?? null) === 1);
    $salt = $c["salt"] ?? null;
    check(
        is_string($salt) && strlen((string) base64_decode($salt, true)) === 16,
    );
    $out = [
        "v" => 1,
        "salt" => $salt,
        "password" => (bool) ($c["password"] ?? false),
    ];
    if ($deposit) {
        $k = $c["publicKey"] ?? null;
        check(
            is_array($k) &&
                ($k["kty"] ?? "") === "RSA" &&
                ($k["e"] ?? "") === "AQAB" &&
                !isset($k["d"]) &&
                is_string($k["n"] ?? null) &&
                strlen($k["n"]) === 512,
        );
        $out["publicKey"] = [
            "kty" => "RSA",
            "n" => $k["n"],
            "e" => "AQAB",
            "alg" => "RSA-OAEP-256",
            "ext" => true,
            "key_ops" => ["encrypt"],
        ];
    }
    return $out;
}
function create(array $b, array $a): array
{
    check(!settings()["readOnly"], 503, "maintenance");
    $kind = $b["kind"] ?? "";
    check(in_array($kind, ["secret", "deposit"], true));
    $t = (string) ($b["token"] ?? "");
    hashToken($t);
    $ttl = $b["expiresIn"] ?? 86400;
    $uses = $b["limit"] ?? 1;
    check(
        is_int($ttl) &&
            in_array($ttl, TTLS, true) &&
            is_int($uses) &&
            $uses >= 1 &&
            $uses <= config()["maxUses"],
    );
    $c = cryptoParams($b["crypto"] ?? null, $kind === "deposit");
    $v = $b["proof"] ?? null;
    check(
        !$c["password"] ||
            (is_string($v) && preg_match('~^[A-Za-z0-9+/=]{44}$~D', $v)),
    );
    $recovery =
        $kind === "deposit" ? (string) ($b["recoveryToken"] ?? "") : null;
    if ($kind === "deposit") {
        hashToken($recovery);
        check($recovery !== $t);
    }
    $title = (string) ($b["title"] ?? "");
    $instructions = (string) ($b["instructions"] ?? "");
    check(strlen($title) <= 160 && strlen($instructions) <= 2000);
    $label = trim((string) ($b["label"] ?? ""));
    check(mb_strlen($label) <= 60 && !preg_match('/[\x00-\x1f<>]/u', $label));
    $lang = normLang($b["lang"] ?? "");
    return tx(function () use (
        $lang,
        $kind,
        $t,
        $ttl,
        $uses,
        $c,
        $v,
        $recovery,
        $title,
        $instructions,
        $label,
        $a,
    ) {
        check(
            (int) sql(
                "SELECT COUNT(*) FROM links WHERE owner=? AND status IN ('ACTIVE','UPLOADING')",
                [$a["id"]],
            )->fetchColumn() < 100,
            429,
            "quota",
        );
        $id = id();
        sql(
            "INSERT INTO links(id,token_hash,recovery_hash,owner,email,kind,status,created,expires,max_uses,title,instructions,password_hash,crypto,lang,label) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)",
            [
                $id,
                hashToken($t),
                $recovery ? hashToken($recovery) : null,
                $a["id"],
                $a["email"],
                $kind,
                $kind === "secret" ? "UPLOADING" : "ACTIVE",
                time(),
                time() + $ttl,
                $uses,
                $kind === "deposit" ? $title : "",
                $kind === "deposit" ? $instructions : "",
                $c["password"]
                    ? password_hash($v, PASSWORD_ARGON2ID, [
                        "memory_cost" => 19456,
                        "time_cost" => 2,
                        "threads" => 1,
                    ])
                    : null,
                json_encode($c, JSON_THROW_ON_ERROR),
                $lang,
                $label,
            ],
        );
        if ($kind === "deposit") {
            sql("INSERT INTO settings(key,value,updated) VALUES(?,?,?)", ["rt:" . $id, sealBox($recovery), time()]);
        }
        $l = sql("SELECT * FROM links WHERE id=?", [$id])->fetch();
        event("link_created", $l);
        return ["id" => $id, "expires" => $l["expires"]];
    });
}
function reserve(array $l, array $b): array
{
    check(!settings()["readOnly"], 503, "maintenance");
    available($l);
    proof($l, $b["proof"] ?? null);
    $manifest = (string) ($b["manifest"] ?? "");
    $plain = base64_decode($manifest, true);
    check($plain !== false && strlen($plain) >= 29 && strlen($plain) <= 200000);
    $files = $b["files"] ?? [];
    check(is_array($files) && count($files) <= config()["maxFiles"]);
    $total = strlen($plain);
    $seen = [];
    foreach ($files as $f) {
        $oid = $f["id"] ?? "";
        $bytes = $f["bytes"] ?? null;
        $chunks = $f["chunks"] ?? null;
        check(
            is_string($oid) &&
                preg_match('/^[a-f0-9]{32}$/D', $oid) &&
                !isset($seen[$oid]) &&
                is_int($bytes) &&
                $bytes >= 16 &&
                $bytes <= config()["maxFileBytes"] + 16384 &&
                is_int($chunks) &&
                $chunks > 0 &&
                $chunks <= ceil(config()["maxFileBytes"] / 1048576) + 1 &&
                $bytes >= $chunks * 16,
        );
        $seen[$oid] = true;
        $total += $bytes;
    }
    check($total <= config()["maxTotalBytes"] + 200000, 413, "too_large");
    $wrapped = $b["wrappedKey"] ?? null;
    if ($l["kind"] === "deposit") {
        check(
            is_string($wrapped) &&
                strlen((string) base64_decode($wrapped, true)) === 384,
        );
    }
    return locked(
        fn() => tx(function () use ($l, $files, $manifest, $total, $wrapped) {
            $l = sql("SELECT * FROM links WHERE id=?", [$l["id"]])->fetch();
            available($l);
            $active = (int) sql(
                "SELECT COUNT(*) FROM uploads WHERE link_id=? AND state='UPLOADING' AND expires>?",
                [$l["id"], time()],
            )->fetchColumn();
            check(
                $l["kind"] === "secret"
                    ? $l["status"] === "UPLOADING" && $active === 0
                    : $l["used"] + $active < $l["max_uses"],
                409,
                "quota",
            );
            capacity($total);
            $quota = (int) settings()["userQuotaMB"];
            if ($quota > 0) {
                $held = (int) sql(
                    "SELECT COALESCE(SUM(o.expected),0) FROM objects o JOIN uploads u ON u.id=o.upload_id JOIN links k ON k.id=u.link_id WHERE k.owner=? AND u.state<>'DELETED'",
                    [$l["owner"]],
                )->fetchColumn();
                check($held + $total <= $quota * 1048576, 413, "quota");
            }
            $uid = id();
            $t = token();
            // Time allowed to send the payload: proportional to its size (about 100 KB/s at least), 30 min to 3 h.
            $window = (int) min(10800, max(1800, 900 + intdiv($total, 102400)));
            sql(
                "INSERT INTO uploads(id,token_hash,link_id,state,created,expires,manifest,wrapped_key,expected) VALUES(?,?,?,?,?,?,?,?,?)",
                [
                    $uid,
                    hashToken($t),
                    $l["id"],
                    "UPLOADING",
                    time(),
                    $l["kind"] === "secret" ? time() + $window : min(time() + $window, $l["expires"]),
                    $manifest,
                    $wrapped,
                    $total,
                ],
            );
            foreach ($files as $f) {
                sql("INSERT INTO objects VALUES(?,?,?,?)", [
                    $f["id"],
                    $uid,
                    $f["bytes"],
                    $f["chunks"],
                ]);
            }
            return ["id" => $uid, "uploadToken" => $t];
        }),
    );
}
function upload(string $t): array
{
    $u = sql(
        "SELECT u.*,l.kind,l.owner,l.email,l.status AS link_status,l.expires AS link_expires FROM uploads u JOIN links l ON l.id=u.link_id WHERE u.token_hash=?",
        [hashToken($t)],
    )->fetch();
    check(
        (bool) $u &&
            $u["state"] === "UPLOADING" &&
            $u["expires"] > time() &&
            ($u["link_expires"] > time() || ($u["kind"] === "secret" && $u["link_status"] === "UPLOADING")) &&
            in_array($u["link_status"], ["ACTIVE", "UPLOADING"], true),
        410,
        "unavailable",
    );
    return $u;
}
function chunk(string $t, string $oid, int $i, string $content): array
{
    check(
        strlen($content) >= 16 && strlen($content) <= 1048592,
        413,
        "too_large",
    );
    return locked(
        fn() => tx(function () use ($t, $oid, $i, $content) {
            $u = upload($t);
            $o = sql("SELECT * FROM objects WHERE id=? AND upload_id=?", [
                $oid,
                $u["id"],
            ])->fetch();
            check((bool) $o && $i >= 0 && $i < $o["chunks"], 404, "not_found");
            $path = objectPath($oid, $i);
            $digest = hash("sha256", $content);
            $old = sql("SELECT * FROM chunks WHERE object_id=? AND idx=?", [
                $oid,
                $i,
            ])->fetch();
            if ($old) {
                check(hash_equals($old["digest"], $digest), 409, "conflict");
                return ["stored" => true];
            }
            $bytes = (int) sql(
                "SELECT COALESCE(SUM(bytes),0) FROM chunks WHERE object_id=?",
                [$oid],
            )->fetchColumn();
            check(
                $bytes + strlen($content) <= $o["expected"],
                413,
                "too_large",
            );
            capacity(0);
            if (!is_dir(root() . "/objects")) {
                mkdir(root() . "/objects", 0700, true);
            }
            $temp = root() . "/objects/tmp-" . id();
            try {
                check(
                    file_put_contents($temp, $content, LOCK_EX) ===
                        strlen($content),
                    507,
                    "storage_full",
                );
                chmod($temp, 0600);
                check(rename($temp, $path), 507, "storage_full");
                sql("INSERT INTO chunks VALUES(?,?,?,?)", [
                    $oid,
                    $i,
                    strlen($content),
                    $digest,
                ]);
            } finally {
                if (is_file($temp)) {
                    unlink($temp);
                }
            }
            return ["stored" => true];
        }),
    );
}
function complete(string $t): array
{
    return locked(
        fn() => tx(function () use ($t) {
            $u = upload($t);
            foreach (
                sql("SELECT * FROM objects WHERE upload_id=?", [
                    $u["id"],
                ])->fetchAll()
                as $o
            ) {
                $s = sql(
                    "SELECT COUNT(*) AS n,COALESCE(SUM(bytes),0) AS bytes FROM chunks WHERE object_id=?",
                    [$o["id"]],
                )->fetch();
                check(
                    (int) $s["n"] === $o["chunks"] &&
                        (int) $s["bytes"] === $o["expected"],
                    409,
                    "incomplete",
                );
            }
            sql("UPDATE uploads SET state='COMPLETE' WHERE id=?", [$u["id"]]);
            $l = sql("SELECT * FROM links WHERE id=?", [
                $u["link_id"],
            ])->fetch();
            if ($l["kind"] === "secret") {
                sql("UPDATE links SET status='ACTIVE',expires=? WHERE id=?", [
                    time() + max(300, (int) $l["expires"] - (int) $l["created"]),
                    $l["id"],
                ]);
            } else {
                sql("UPDATE links SET used=used+1 WHERE id=?", [$l["id"]]);
            }
            event(
                $l["kind"] === "secret"
                    ? "upload_complete"
                    : "deposit_complete",
                $l,
                (int) $u["expected"],
            );
            return ["complete" => true];
        }),
    );
}
function authorize(array $l, array $b, ?array $a = null): array
{
    $tok = $l["tok_hash"] ?? null;
    $who = (string) ($l["tok_email"] ?? "");
    if ($l["kind"] === "secret") {
        // Outside the transaction so failed attempts persist for the lockout.
        available($l);
        proof($l, $b["proof"] ?? null);
    }
    return tx(function () use ($l, $b, $a, $tok, $who) {
        $l = sql("SELECT * FROM links WHERE id=?", [$l["id"]])->fetch();
        available($l);
        if ($l["kind"] === "deposit") {
            check($a !== null, 401, "sign_in");
            owner($l, $a);
            $u = sql(
                "SELECT * FROM uploads WHERE id=? AND link_id=? AND state='COMPLETE'",
                [(string) ($b["uploadId"] ?? ""), $l["id"]],
            )->fetch();
        } else {
            $u = sql(
                "SELECT * FROM uploads WHERE link_id=? AND state='COMPLETE'",
                [$l["id"]],
            )->fetch();
        }
        check((bool) $u, 410, "unavailable");
        if ($tok !== null) {
            // Each recipient's personal link opens exactly once, whatever the others do.
            check(
                sql("UPDATE link_tokens SET used=1 WHERE token_hash=? AND used=0", [$tok])->rowCount() === 1,
                410,
                "unavailable",
            );
        } else {
            check(
                $l["kind"] === "secret"
                    ? $l["used"] < $l["max_uses"]
                    : $u["used"] < 1,
                410,
                "unavailable",
            );
        }
        if ($l["kind"] === "secret") {
            // Consumed only when the pool is spent and no personal link is still waiting.
            sql(
                "UPDATE links SET used=used+1,status=CASE WHEN used+1>=max_uses AND NOT EXISTS(SELECT 1 FROM link_tokens t WHERE t.link_id=links.id AND t.used=0) THEN 'CONSUMED' ELSE status END WHERE id=?",
                [$l["id"]],
            );
            if (sql("SELECT status FROM links WHERE id=?", [$l["id"]])->fetchColumn() === "CONSUMED") {
                event("consumed", $l);
            }
        }
        sql("UPDATE uploads SET used=used+1 WHERE id=?", [$u["id"]]);
        $t = token();
        sql("INSERT INTO transfers(id,token_hash,upload_id,expires,state,bytes,recipient) VALUES(?,?,?,?,?,0,?)", [
            id(),
            hashToken($t),
            $u["id"],
            time() + 900,
            "ACTIVE",
            $who,
        ]);
        event("retrieval_authorized", $l + ["recipient" => $who]);
        return [
            "transferToken" => $t,
            "expires" => time() + 900,
            "wrappedKey" => $u["wrapped_key"],
        ];
    });
}
function transfer(string $t): array
{
    $s = sql(
        "SELECT t.*,u.manifest,u.link_id,u.expected FROM transfers t JOIN uploads u ON u.id=t.upload_id WHERE t.token_hash=?",
        [hashToken($t)],
    )->fetch();
    check(
        (bool) $s && $s["state"] === "ACTIVE" && $s["expires"] > time(),
        410,
        "unavailable",
    );
    return $s;
}
function revoke(string $id, array $a): void
{
    tx(function () use ($id, $a) {
        $l = sql("SELECT * FROM links WHERE id=?", [$id])->fetch();
        check((bool) $l, 404, "not_found");
        owner($l, $a);
        sql(
            "UPDATE links SET status='REVOKED' WHERE id=? AND status NOT IN ('DELETED','PENDING_DELETE')",
            [$id],
        );
        event("revoked", $l);
    });
}
function history(array $a): array
{
    return sql(
        "SELECT e.at,e.event,e.kind,e.bytes,substr(e.link_id,1,8) AS ref FROM events e JOIN links l ON l.id=e.link_id WHERE l.owner=? AND e.event IN ('link_created','upload_complete','deposit_complete','retrieval_authorized','retrieval_client_ack','expired','revoked','admin_revoked','restore_revoked','consumed','extended','uses_added','link_locked','link_emailed','link_email_failed') ORDER BY e.at DESC,e.rowid DESC LIMIT 10",
        [$a["id"]],
    )->fetchAll();
}
function extend(string $id, array $a, array $b): int
{
    $ttl = $b["expiresIn"] ?? null;
    check(is_int($ttl) && in_array($ttl, [86400, 604800], true));
    return tx(function () use ($id, $a, $ttl) {
        $l = sql("SELECT * FROM links WHERE id=?", [$id])->fetch();
        check((bool) $l, 404, "not_found");
        owner($l, $a);
        available($l);
        $new = time() + $ttl;
        check($new > $l["expires"], 400, "invalid_request");
        sql("UPDATE links SET expires=? WHERE id=?", [$new, $id]);
        event("extended", $l);
        return $new;
    });
}
// More openings on a live link (e.g. a recipient was added afterwards), within the global maximum.
function addUses(string $id, array $a, array $b): int
{
    $n = $b["add"] ?? null;
    check(is_int($n) && $n >= 1 && $n <= 25);
    return tx(function () use ($id, $a, $n) {
        $l = sql("SELECT * FROM links WHERE id=?", [$id])->fetch();
        check((bool) $l, 404, "not_found");
        owner($l, $a);
        available($l);
        $max = min((int) settings()["maxUses"], (int) $l["max_uses"] + $n);
        check($max > (int) $l["max_uses"], 400, "invalid_request");
        sql("UPDATE links SET max_uses=? WHERE id=?", [$max, $id]);
        event("uses_added", $l);
        return $max;
    });
}
// Saved deposit-request templates (title and instructions), 20 per user.
function templates(array $a): array
{
    return sql("SELECT id,name,title,instructions FROM templates WHERE owner=? ORDER BY name LIMIT 20", [$a["id"]])->fetchAll();
}
function saveTemplate(array $a, array $b): array
{
    $v = fn(string $k) => is_string($b[$k] ?? "") ? trim((string) ($b[$k] ?? "")) : null;
    [$name, $title, $text] = [$v("name"), $v("title"), $v("instructions")];
    check($name !== null && $title !== null && $text !== null && $name !== "" && mb_strlen($name) <= 60 && mb_strlen($title) <= 160 && mb_strlen($text) <= 2000);
    return tx(function () use ($a, $name, $title, $text) {
        $old = sql("SELECT id FROM templates WHERE owner=? AND name=?", [$a["id"], $name])->fetchColumn();
        if ($old) {
            sql("UPDATE templates SET title=?,instructions=?,updated=? WHERE id=?", [$title, $text, time(), $old]);
            return ["id" => $old];
        }
        check((int) sql("SELECT COUNT(*) FROM templates WHERE owner=?", [$a["id"]])->fetchColumn() < 20, 400, "invalid_request");
        $id = id();
        sql("INSERT INTO templates(id,owner,name,title,instructions,updated) VALUES(?,?,?,?,?,?)", [$id, $a["id"], $name, $title, $text, time()]);
        return ["id" => $id];
    });
}
function deleteTemplate(string $id, array $a): void
{
    check(sql("DELETE FROM templates WHERE id=? AND owner=?", [$id, $a["id"]])->rowCount() === 1, 404, "not_found");
}
// Chunks already stored for an upload in progress: lets an interrupted upload continue where it stopped.
function uploadStatus(string $t): array
{
    $u = upload($t);
    $files = [];
    foreach (
        sql("SELECT c.object_id,c.idx FROM chunks c JOIN objects o ON o.id=c.object_id WHERE o.upload_id=? ORDER BY c.object_id,c.idx", [$u["id"]])->fetchAll()
        as $r
    ) {
        $files[$r["object_id"]][] = (int) $r["idx"];
    }
    return ["files" => (object) $files];
}
function adminOverview(array $a): array
{
    $count = fn(string $q) => sql($q)->fetchAll(\PDO::FETCH_KEY_PAIR);
    event("admin_access", ["id" => null, "email" => $a["email"]]);
    $free = disk_free_space(root());
    $total = disk_total_space(root());
    return [
        "status" => $count(
            "SELECT status,COUNT(*) FROM links GROUP BY status",
        ),
        "kind" => $count("SELECT kind,COUNT(*) FROM links GROUP BY kind"),
        "events24h" => $count(
            "SELECT event,COUNT(*) FROM events WHERE at>" .
                (time() - 86400) .
                " GROUP BY event",
        ),
        "daily" => (function () {
            $rows = sql(
                "SELECT strftime('%Y-%m-%d',at,'unixepoch') AS d,COUNT(*) AS n FROM events WHERE event='link_created' AND at>? GROUP BY d",
                [time() - 14 * 86400],
            )->fetchAll(\PDO::FETCH_KEY_PAIR);
            $out = [];
            for ($i = 13; $i >= 0; $i--) {
                $d = gmdate("Y-m-d", time() - $i * 86400);
                $out[] = ["day" => $d, "n" => (int) ($rows[$d] ?? 0)];
            }
            return $out;
        })(),
        "adoption" => (function () {
            $since = time() - 30 * 86400;
            $users = (int) sql("SELECT COUNT(DISTINCT email) FROM events WHERE event='link_created' AND at>? AND email<>''", [$since])->fetchColumn();
            $rows = sql(
                "SELECT c.at AS created,(SELECT MIN(a.at) FROM events a WHERE a.link_id=c.link_id AND a.event IN ('retrieval_authorized','deposit_complete')) AS first FROM events c WHERE c.event='link_created' AND c.at>?",
                [$since],
            )->fetchAll();
            $delays = [];
            foreach ($rows as $r) {
                if ($r["first"] !== null) {
                    $delays[] = max(0, (int) $r["first"] - (int) $r["created"]);
                }
            }
            sort($delays);
            $n = count($delays);
            $median = $n ? ($n % 2 ? $delays[intdiv($n, 2)] : ($delays[$n / 2 - 1] + $delays[$n / 2]) / 2) : null;
            return [
                "activeUsers" => $users,
                "created" => count($rows),
                "openedPct" => count($rows) ? (int) round(100 * $n / count($rows)) : null,
                "medianHours" => $median === null ? null : round($median / 3600, 1),
            ];
        })(),
        "storage" => [
            "usedPercent" => $total ? round((1 - $free / $total) * 100, 1) : null,
            "freeBytes" => (int) $free,
        ],
        "health" => [
            "dbBytes" => (int) @filesize(root() . "/share.sqlite"),
            "dataBytes" => (int) sql("SELECT COALESCE(SUM(bytes),0) FROM chunks")->fetchColumn(),
            "failedJobs" => (int) sql("SELECT COUNT(*) FROM jobs WHERE state IN ('RETRY','AMBIGUOUS','FAILED') AND updated>?", [time() - 604800])->fetchColumn(),
            "workerAge" => ($hb = (int) sql("SELECT updated FROM jobs WHERE name='heartbeat'")->fetchColumn()) ? time() - $hb : null,
            "readOnly" => (bool) settings()["readOnly"],
        ],
    ];
}
function adminRevokeAll(array $a): int
{
    return tx(function () use ($a) {
        $n = sql("UPDATE links SET status='REVOKED' WHERE status IN ('ACTIVE','UPLOADING')")->rowCount();
        event("admin_revoke_all", ["id" => null, "email" => $a["email"]]);
        return $n;
    });
}
function auditVerify(?string $key = null): array
{
    $prev = null;
    $checked = 0;
    foreach (
        db()->query("SELECT id,at,event,link_id,email,kind,bytes,chain FROM events WHERE chain<>'' ORDER BY rowid LIMIT 500000")
        as $r
    ) {
        $row = [$r["id"], $r["at"], $r["event"], $r["link_id"], $r["email"], $r["kind"], $r["bytes"]];
        if ($prev !== null && !hash_equals(eventChain($prev, $row, $key), $r["chain"])) {
            return ["ok" => false, "checked" => $checked, "brokenAt" => (int) $r["at"]];
        }
        $prev = $r["chain"];
        $checked++;
    }
    return ["ok" => true, "checked" => $checked, "brokenAt" => null];
}
function adminLinks(int $page, string $status, string $q): array
{
    $where = [];
    $args = [];
    if (
        in_array(
            $status,
            [
                "ACTIVE",
                "UPLOADING",
                "EXPIRED",
                "REVOKED",
                "CONSUMED",
                "DELETED",
            ],
            true,
        )
    ) {
        $where[] = "status=?";
        $args[] = $status;
    }
    if ($q !== "") {
        $where[] = "(email LIKE ? ESCAPE '\' OR id LIKE ? ESCAPE '\')";
        $like = "%" . addcslashes(substr($q, 0, 64), "%_\\") . "%";
        array_push($args, $like, $like);
    }
    $args[] = ($page - 1) * 25;
    $rows = sql(
        "SELECT id,email,kind,status,created,expires,max_uses,used FROM links" .
            ($where ? " WHERE " . implode(" AND ", $where) : "") .
            " ORDER BY created DESC,id DESC LIMIT 26 OFFSET ?",
        $args,
    )->fetchAll();
    $next = count($rows) > 25;
    return ["items" => array_slice($rows, 0, 25), "page" => $page, "hasNext" => $next];
}
function adminEventRows(string $q, string $event, int $limit, int $offset): array
{
    $where = ["event NOT LIKE 'nginx_%'"];
    $args = [];
    if (preg_match('~^[a-z_]{1,40}$~D', $event) === 1) {
        $where[] = "event=?";
        $args[] = $event;
    }
    if ($q !== "") {
        $where[] = "(email LIKE ? ESCAPE '\\' OR link_id LIKE ? ESCAPE '\\')";
        $like = "%" . addcslashes(substr($q, 0, 64), "%_\\") . "%";
        array_push($args, $like, $like);
    }
    array_push($args, $limit, $offset);
    return sql(
        "SELECT at,event,substr(link_id,1,8) AS ref,email,kind,bytes FROM events WHERE " .
            implode(" AND ", $where) .
            " ORDER BY at DESC,id DESC LIMIT ? OFFSET ?",
        $args,
    )->fetchAll();
}
function adminEvents(int $page, string $q = "", string $event = ""): array
{
    $rows = adminEventRows($q, $event, 51, ($page - 1) * 50);
    return ["items" => array_slice($rows, 0, 50), "page" => $page, "hasNext" => count($rows) > 50];
}
function csvCell(mixed $v): string
{
    $s = (string) $v;
    if ($s !== "" && strpos("=+-@\t\r", $s[0]) !== false) {
        $s = "'" . $s;
    }
    return '"' . str_replace('"', '""', $s) . '"';
}
function adminEventsCsv(string $q, string $event): string
{
    $out = "at,event,reference,email,kind,bytes\r\n";
    foreach (adminEventRows($q, $event, 5000, 0) as $r) {
        $out .= implode(",", [
            csvCell(gmdate("c", (int) $r["at"])),
            csvCell($r["event"]),
            csvCell($r["ref"]),
            csvCell($r["email"]),
            csvCell($r["kind"]),
            csvCell($r["bytes"]),
        ]) . "\r\n";
    }
    return $out;
}
function recoveryPath(string $linkId): ?string
{
    $box = sql("SELECT value FROM settings WHERE key=?", ["rt:" . $linkId])->fetchColumn();
    $token = $box ? openBox((string) $box) : null;
    return $token !== null && preg_match('~^[A-Za-z0-9_-]{43}$~D', $token) ? "/r/" . $token : null;
}
function rotateKey(string $old, string $new): array
{
    check(strlen($old) >= 32 && strlen($new) >= 32 && !hash_equals($old, $new));
    $chain = auditVerify($old);
    check($chain["ok"], 409, "conflict");
    return tx(function () use ($old, $new) {
        $sealed = 0;
        $lost = 0;
        foreach (sql("SELECT key,value FROM settings WHERE key LIKE 'outbox:%' OR key LIKE 'remind:%' OR key LIKE 'rt:%'")->fetchAll() as $r) {
            $plain = openBox($r["value"], $old);
            if ($plain === null) {
                $lost++;
                continue;
            }
            sql("UPDATE settings SET value=? WHERE key=?", [sealBox($plain, $new), $r["key"]]);
            $sealed++;
        }
        $raw = sql("SELECT value FROM settings WHERE key='app'")->fetchColumn();
        $app = $raw ? json_decode((string) $raw, true) : null;
        if (is_array($app) && ($app["siemSecret"] ?? "") !== "") {
            $plain = openBox((string) $app["siemSecret"], $old);
            if ($plain === null) {
                $lost++;
            } else {
                $app["siemSecret"] = sealBox($plain, $new);
                sql("UPDATE settings SET value=? WHERE key='app'", [json_encode($app, JSON_THROW_ON_ERROR)]);
                $sealed++;
            }
        }
        $prev = "";
        $events = 0;
        foreach (sql("SELECT id,at,event,link_id,email,kind,bytes FROM events WHERE event NOT LIKE 'nginx_%' ORDER BY rowid")->fetchAll() as $e) {
            $prev = eventChain($prev, array_values($e), $new);
            sql("UPDATE events SET chain=? WHERE id=?", [$prev, $e["id"]]);
            $events++;
        }
        return ["resealed" => $sealed, "unreadable" => $lost, "rechained" => $events];
    });
}
function userBlocked(string $owner): bool
{
    return (bool) sql("SELECT blocked FROM user_flags WHERE owner=?", [$owner])->fetchColumn();
}
function adminUsers(string $q = ""): array
{
    $like = "%" . addcslashes(substr($q, 0, 64), "%_\\") . "%";
    $rows = sql(
        "SELECT owner,MAX(email) AS email,COUNT(*) AS total,SUM(status IN ('ACTIVE','UPLOADING') AND expires>?) AS active,SUM(used) AS used,MAX(created) AS last FROM links WHERE email<>'' AND email LIKE ? ESCAPE '\\' GROUP BY owner ORDER BY last DESC LIMIT 100",
        [time(), $like],
    )->fetchAll();
    $flags = sql("SELECT owner,email,blocked FROM user_flags WHERE email LIKE ? ESCAPE '\\'", [$like])->fetchAll(\PDO::FETCH_UNIQUE);
    $seen = [];
    $volume = sql(
        "SELECT k.owner,COALESCE(SUM(o.expected),0) FROM objects o JOIN uploads u ON u.id=o.upload_id JOIN links k ON k.id=u.link_id WHERE u.state<>'DELETED' GROUP BY k.owner",
    )->fetchAll(\PDO::FETCH_KEY_PAIR);
    foreach ($rows as &$r) {
        $r["bytes"] = (int) ($volume[$r["owner"]] ?? 0);
        $r["blocked"] = (int) ($flags[$r["owner"]]["blocked"] ?? 0);
        $seen[$r["owner"]] = true;
    }
    unset($r);
    foreach ($flags as $owner => $f) {
        if (!isset($seen[$owner]) && $f["blocked"]) {
            $rows[] = ["owner" => $owner, "email" => $f["email"], "total" => 0, "active" => 0, "used" => 0, "last" => null, "blocked" => 1];
        }
    }
    return $rows;
}
function userTarget(string $owner, array $a): array
{
    check(preg_match('~^[\w@.:|+=-]{1,200}$~D', $owner) === 1);
    check(!hash_equals($owner, $a["id"]), 400, "invalid_request");
    $email = (string) sql("SELECT MAX(email) FROM links WHERE owner=?", [$owner])->fetchColumn();
    $known = $email !== "" || (bool) sql("SELECT 1 FROM user_flags WHERE owner=?", [$owner])->fetchColumn();
    check($known, 404, "not_found");
    return [$email ?: (string) sql("SELECT email FROM user_flags WHERE owner=?", [$owner])->fetchColumn()];
}
function adminUserBlock(string $owner, bool $blocked, array $a): int
{
    [$email] = userTarget($owner, $a);
    return tx(function () use ($owner, $blocked, $a, $email) {
        sql(
            "INSERT INTO user_flags(owner,email,blocked,updated) VALUES(?,?,?,?) ON CONFLICT(owner) DO UPDATE SET blocked=excluded.blocked,email=excluded.email,updated=excluded.updated",
            [$owner, $email, (int) $blocked, time()],
        );
        $n = $blocked
            ? sql("UPDATE links SET status='REVOKED' WHERE owner=? AND status IN ('ACTIVE','UPLOADING')", [$owner])->rowCount()
            : 0;
        event($blocked ? "admin_user_blocked" : "admin_user_unblocked", ["id" => null, "email" => $email]);
        return $n;
    });
}
function adminUserRevokeAll(string $owner, array $a): void
{
    [$email] = userTarget($owner, $a);
    tx(function () use ($owner, $email) {
        sql("UPDATE links SET status='REVOKED' WHERE owner=? AND status IN ('ACTIVE','UPLOADING')", [$owner]);
        sql("DELETE FROM settings WHERE key=?", ["profile:" . $owner]);
        event("admin_user_deleted", ["id" => null, "email" => $email]);
    });
}
function adminUserPurge(string $owner): int
{
    return tx(function () use ($owner) {
        $ids = sql(
            "SELECT id FROM links WHERE owner=? AND status='DELETED' AND NOT EXISTS(SELECT 1 FROM uploads u WHERE u.link_id=links.id AND u.state<>'DELETED')",
            [$owner],
        )->fetchAll(\PDO::FETCH_COLUMN);
        foreach ($ids as $id) {
            sql("DELETE FROM transfers WHERE upload_id IN (SELECT id FROM uploads WHERE link_id=?)", [$id]);
            sql("DELETE FROM uploads WHERE link_id=?", [$id]);
            sql("DELETE FROM links WHERE id=?", [$id]);
        }
        return count($ids);
    });
}
// Administrator policy on the domains that invitations may be sent to (allow list or deny list).
function mailDomainCheck(array $addresses): void
{
    $s = settings();
    if ($s["mailDomainMode"] === "off") {
        return;
    }
    $list = array_values(array_filter(explode("\n", (string) $s["mailDomains"])));
    foreach ($addresses as $x) {
        $domain = substr((string) strrchr($x, "@"), 1);
        $hit = false;
        foreach ($list as $d) {
            $hit = $hit || $domain === $d || str_ends_with($domain, "." . $d);
        }
        check($s["mailDomainMode"] === "allow" ? $hit : !$hit, 403, "domain_not_allowed");
    }
}
function sendLinkMail(array $a, array $b): int
{
    check(!settings()["readOnly"], 503, "maintenance");
    $to = $b["to"] ?? null;
    check(is_array($to) && count($to) >= 1 && count($to) <= 5);
    $to = array_values(array_unique(array_map(fn($x) => is_string($x) ? strtolower(trim($x)) : "", $to)));
    foreach ($to as $x) {
        check(strlen($x) <= 254 && filter_var($x, FILTER_VALIDATE_EMAIL) !== false);
    }
    mailDomainCheck($to);
    $remind = ($b["remind"] ?? false) === true;
    $self = strtolower($a["email"]);
    $copy = ($b["copy"] ?? false) === true;
    $people = $to;
    $message = (string) ($b["message"] ?? "");
    check(mb_strlen($message) <= 500 && !preg_match('/[\x00-\x08\x0b-\x1f<>]/u', $message));
    $lang = normLang($b["lang"] ?? "");
    $base = rtrim(env("PUBLIC_URL"), "/");
    $url = (string) ($b["url"] ?? "");
    check(
        preg_match("~^" . preg_quote($base, "~") . '/(s|d)/([A-Za-z0-9_-]{43})(#[A-Za-z0-9_=&.-]{0,700})?$~D', $url, $m) === 1,
    );
    $l = sql("SELECT * FROM links WHERE token_hash=?", [hashToken($m[2])])->fetch();
    check((bool) $l, 404, "not_found");
    owner($l, $a);
    available($l);
    check($l["kind"] === ($m[1] === "s" ? "secret" : "deposit"));
    check(
        (int) sql("SELECT COUNT(*) FROM events WHERE event='link_emailed' AND email=? AND at>?", [$a["email"], time() - 3600])->fetchColumn() < 20,
        429,
        "quota",
    );
    require_once __DIR__ . "/Jobs.php";
    $prefix = ["fr" => "Rappel : ", "en" => "Reminder: ", "es" => "Recordatorio: ", "sk" => "Pripomienka: "][$lang];
    $queue = function (array $dest, string $path, ?string $tok, bool $withReminder) use ($a, $l, $message, $lang, $prefix) {
        [$subject, $html] = linkInvitationMail($l, $a["email"], trim($message), $lang, $path);
        $box = fn(string $subj, array $extra) => sealBox(json_encode(["to" => $dest, "subject" => $subj, "html" => $html, "reply" => $a["email"], "from" => $a["email"] . " · " . settings()["mailFromName"], "done" => [], "tries" => 0, "next" => 0, "link" => $l["id"]] + $extra, JSON_THROW_ON_ERROR));
        sql("INSERT INTO settings(key,value,updated) VALUES(?,?,?)", ["outbox:" . id(), $box($subject, []), time()]);
        $due = time() + 86400;
        if ($withReminder && $l["expires"] > $due + 3600) {
            sql(
                "INSERT INTO settings(key,value,updated) VALUES(?,?,?)",
                ["remind:" . sprintf("%010d", $due) . ":" . id(), $box($prefix . $subject, ["unused" => true] + ($tok !== null ? ["tok" => hashToken($tok)] : [])), time()],
            );
        }
    };
    $plain = substr($url, strlen($base));
    if ($l["kind"] === "secret") {
        // One personal, single-use link per recipient: nobody can use up the others' openings.
        check(
            (int) sql("SELECT COUNT(*) FROM link_tokens WHERE link_id=?", [$l["id"]])->fetchColumn() + count($people) <= 25,
            429,
            "quota",
        );
        tx(function () use ($people, $l, $m, $queue, $remind) {
            foreach ($people as $x) {
                $t = token();
                sql("INSERT INTO link_tokens(token_hash,link_id,email) VALUES(?,?,?)", [hashToken($t), $l["id"], $x]);
                $queue([$x], "/s/" . $t . ($m[3] ?? ""), $t, $remind);
            }
            sql(
                "UPDATE links SET max_uses=MAX(max_uses,used+(SELECT COUNT(*) FROM link_tokens t WHERE t.link_id=links.id AND t.used=0)) WHERE id=?",
                [$l["id"]],
            );
        });
        if ($copy) {
            $queue([$self], $plain, null, false);
        }
    } else {
        $queue($people, $plain, null, $remind);
        if ($copy) {
            $queue([$self], $plain, null, false);
        }
    }
    event("link_emailed", $l);
    return count(array_unique(array_merge($people, $copy ? [$self] : [])));
}
function linkTimeline(string $id, ?array $a): array
{
    $l = sql("SELECT * FROM links WHERE id=?", [$id])->fetch();
    check((bool) $l, 404, "not_found");
    if ($a !== null) {
        owner($l, $a);
    }
    return sql(
        "SELECT at,event,bytes," . ($a !== null ? "recipient" : "'' AS recipient") . " FROM events WHERE link_id=? ORDER BY at DESC,id DESC LIMIT 50",
        [$id],
    )->fetchAll();
}
// Personal links minted for each invited mailbox, as the owner sees them (state: waiting, opened, revoked).
function linkRecipients(string $id, array $a): array
{
    $l = sql("SELECT * FROM links WHERE id=?", [$id])->fetch();
    check((bool) $l, 404, "not_found");
    owner($l, $a);
    return array_map(
        fn($r) => ["email" => $r["email"], "state" => [0 => "waiting", 1 => "opened", 2 => "revoked"][(int) $r["used"]] ?? "opened"],
        sql("SELECT email,used FROM link_tokens WHERE link_id=? AND email<>'' ORDER BY rowid", [$id])->fetchAll(),
    );
}
// Stops the personal link of one mailbox that has not opened it yet; the other recipients are not affected.
function revokeRecipient(string $id, array $a, array $b): void
{
    $email = is_string($b["email"] ?? null) ? strtolower(trim($b["email"])) : "";
    check($email !== "" && strlen($email) <= 254);
    tx(function () use ($id, $a, $email) {
        $l = sql("SELECT * FROM links WHERE id=?", [$id])->fetch();
        check((bool) $l, 404, "not_found");
        owner($l, $a);
        available($l);
        check(
            sql("UPDATE link_tokens SET used=2 WHERE link_id=? AND email=? AND used=0", [$id, $email])->rowCount() >= 1,
            404,
            "not_found",
        );
        event("recipient_revoked", $l + ["recipient" => $email]);
        // The revoked opening is released; a link with nothing left to open ends instead of waiting for its expiry.
        sql(
            "UPDATE links SET max_uses=MAX(used+(SELECT COUNT(*) FROM link_tokens t WHERE t.link_id=links.id AND t.used=0),max_uses-1) WHERE id=?",
            [$id],
        );
        if (
            sql(
                "UPDATE links SET status='CONSUMED' WHERE id=? AND status='ACTIVE' AND used>=max_uses AND NOT EXISTS(SELECT 1 FROM link_tokens t WHERE t.link_id=links.id AND t.used=0)",
                [$id],
            )->rowCount() === 1
        ) {
            event("consumed", $l);
        }
    });
}
function adminRevoke(string $id, array $a): void
{
    tx(function () use ($id, $a) {
        $l = sql("SELECT * FROM links WHERE id=?", [$id])->fetch();
        check((bool) $l, 404, "not_found");
        sql(
            "UPDATE links SET status='REVOKED' WHERE id=? AND status IN ('ACTIVE','UPLOADING')",
            [$id],
        );
        event("admin_revoked", $l);
    });
}
function svgCheck(string $raw): void
{
    check(strlen($raw) > 16 && !preg_match('/<!(DOCTYPE|ENTITY)/i', $raw));
    $prev = libxml_use_internal_errors(true);
    $doc = new \DOMDocument();
    $ok = $doc->loadXML($raw, LIBXML_NONET);
    libxml_clear_errors();
    libxml_use_internal_errors($prev);
    check(
        $ok &&
            $doc->documentElement?->localName === "svg" &&
            $doc->documentElement->namespaceURI === "http://www.w3.org/2000/svg",
    );
    $allowed = array_flip(["svg", "g", "path", "rect", "circle", "ellipse", "line", "polyline", "polygon", "text", "tspan", "defs", "lineargradient", "radialgradient", "stop", "clippath", "mask", "title", "desc", "style", "symbol", "use"]);
    $badCss = '/(@import|expression|javascript:|url\(\s*[\'"]?(?!#))/i';
    foreach ($doc->getElementsByTagName("*") as $n) {
        check(isset($allowed[strtolower($n->localName)]));
        if (strtolower($n->localName) === "style") {
            check(!preg_match($badCss, $n->textContent));
        }
        foreach ($n->attributes as $at) {
            $name = strtolower($at->localName);
            check(!str_starts_with($name, "on"));
            if ($name === "href") {
                check(str_starts_with($at->value, "#"));
            } elseif (in_array($name, ["style", "fill", "stroke", "filter", "clip-path", "mask"], true)) {
                check(!preg_match($badCss, $at->value));
            }
        }
    }
}
function logoCheck(string $dataUrl): void
{
    check(
        strlen($dataUrl) <= 200000 &&
            preg_match(
                '~^data:image/(png|jpeg|webp|svg\+xml);base64,([A-Za-z0-9+/]+={0,2})$~D',
                $dataUrl,
                $m,
            ) === 1,
    );
    $raw = base64_decode($m[2], true);
    check($raw !== false && strlen($raw) > 16);
    $ok = match ($m[1]) {
        "png" => str_starts_with($raw, "\x89PNG\r\n\x1a\n"),
        "svg+xml" => (function () use ($raw) {
            svgCheck($raw);
            return true;
        })(),
        "jpeg" => str_starts_with($raw, "\xFF\xD8\xFF"),
        default => substr($raw, 0, 4) === "RIFF" && substr($raw, 8, 4) === "WEBP",
    };
    check($ok);
}
function adminSettingsGet(): array
{
    $s = settings(true);
    $s["logo"] = $s["logo"] !== "";
    $s["siemSecret"] = $s["siemSecret"] !== "";
    return [
        "values" => $s,
        "defaults" => array_diff_key(settingDefaults(), ["logo" => 1, "siemSecret" => 1]),
        "bounds" => settingBounds(),
    ];
}
function adminSettingsPut(array $a, array $b): void
{
    $clean = [];
    foreach (settingBounds() as $key => [$min, $max]) {
        if (array_key_exists($key, $b)) {
            check(is_int($b[$key]) && $b[$key] >= $min && $b[$key] <= $max);
            $clean[$key] = $b[$key];
        }
    }
    foreach (["zip", "folders", "readOnly"] as $key) {
        if (array_key_exists($key, $b)) {
            check(is_bool($b[$key]));
            $clean[$key] = $b[$key];
        }
    }
    foreach (["appName" => [1, 40], "organisation" => [0, 60], "mailFromName" => [1, 60]] as $key => [$min, $max]) {
        if (array_key_exists($key, $b)) {
            $v = $b[$key];
            check(
                is_string($v) &&
                    mb_strlen($v) >= $min &&
                    mb_strlen($v) <= $max &&
                    !preg_match('/[\x00-\x1f<>]/u', $v),
            );
            $clean[$key] = trim($v);
        }
    }
    if (array_key_exists("accent", $b)) {
        check(
            is_string($b["accent"]) &&
                preg_match('/^#[0-9a-fA-F]{6}$/D', $b["accent"]) === 1,
        );
        $clean["accent"] = strtolower($b["accent"]);
    }
    if (array_key_exists("logo", $b)) {
        check(is_string($b["logo"]));
        if ($b["logo"] !== "") {
            logoCheck($b["logo"]);
        }
        $clean["logo"] = $b["logo"];
    }
    if (array_key_exists("mailDomainMode", $b)) {
        check(in_array($b["mailDomainMode"], ["off", "allow", "deny"], true));
        $clean["mailDomainMode"] = $b["mailDomainMode"];
    }
    if (array_key_exists("mailDomains", $b)) {
        check(is_string($b["mailDomains"]) && strlen($b["mailDomains"]) <= 4000);
        $domains = array_values(array_unique(array_filter(preg_split('/[\s,;]+/', strtolower($b["mailDomains"])))));
        check(count($domains) <= 100);
        foreach ($domains as $d) {
            check(preg_match('/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?\.[a-z]{2,}$/D', $d) === 1);
        }
        $clean["mailDomains"] = implode("\n", $domains);
    }
    if (array_intersect_key($clean, ["mailDomainMode" => 1, "mailDomains" => 1])) {
        $effective = array_replace(settings(true), $clean);
        check($effective["mailDomainMode"] === "off" || $effective["mailDomains"] !== "");
    }
    if (array_key_exists("mailSignature", $b)) {
        check(is_string($b["mailSignature"]) && mb_strlen($b["mailSignature"]) <= 300 && !preg_match('/[\x00-\x09\x0b-\x1f<>]/u', $b["mailSignature"]));
        $clean["mailSignature"] = trim($b["mailSignature"]);
    }
    if (array_key_exists("siemMode", $b)) {
        check(in_array($b["siemMode"], ["off", "webhook", "syslog-udp", "syslog-tcp"], true));
        $clean["siemMode"] = $b["siemMode"];
    }
    if (array_key_exists("siemTarget", $b)) {
        check(is_string($b["siemTarget"]) && strlen($b["siemTarget"]) <= 300 && !preg_match('/[\x00-\x20<>"]/', trim($b["siemTarget"])));
        $clean["siemTarget"] = trim($b["siemTarget"]);
    }
    if (isset($b["siemSecret"]) && $b["siemSecret"] !== "") {
        check(is_string($b["siemSecret"]) && strlen($b["siemSecret"]) <= 200 && !preg_match('/[\x00-\x1f\x7f]/', $b["siemSecret"]));
        $clean["siemSecret"] = sealBox($b["siemSecret"]);
    }
    if (($b["siemSecretClear"] ?? false) === true) {
        $clean["siemSecret"] = "";
    }
    if (array_intersect_key($clean, ["siemMode" => 1, "siemTarget" => 1])) {
        require_once __DIR__ . "/Jobs.php";
        $effective = array_replace(settings(true), $clean);
        siemValidate((string) $effective["siemMode"], (string) $effective["siemTarget"]);
    }
    tx(function () use ($a, $clean) {
        $raw = sql("SELECT value FROM settings WHERE key='app'")->fetchColumn();
        $stored = $raw ? json_decode((string) $raw, true) : [];
        $stored = is_array($stored) ? $stored : [];
        $merged = array_replace($stored, $clean);
        sql(
            "INSERT INTO settings(key,value,updated) VALUES('app',?,?) ON CONFLICT(key) DO UPDATE SET value=excluded.value,updated=excluded.updated",
            [json_encode($merged, JSON_THROW_ON_ERROR), time()],
        );
        // Turning the export on starts from now: the existing history is not replayed to the SIEM.
        if (($merged["siemMode"] ?? "off") !== "off" && ($stored["siemMode"] ?? "off") === "off") {
            sql(
                "INSERT INTO settings(key,value,updated) VALUES('siem:cursor',?,?) ON CONFLICT(key) DO UPDATE SET value=excluded.value,updated=excluded.updated",
                [(string) (int) sql("SELECT COALESCE(MAX(rowid),0) FROM events")->fetchColumn(), time()],
            );
            sql("DELETE FROM settings WHERE key='siem:state'");
        }
        event("admin_settings", ["id" => null, "email" => $a["email"]]);
    });
    settings(true);
}
// Sends the pending audit events to the SIEM now (including this test entry) and reports failure.
function adminSiemTest(array $a): array
{
    require_once __DIR__ . "/Jobs.php";
    check(settings(true)["siemMode"] !== "off");
    tx(fn() => event("admin_siem_test", ["id" => null, "email" => $a["email"]]));
    return siemFlush(true);
}
// Per-user preferences: language, which e-mails they want, and the defaults of the link editor.
function profilePrefs(string $owner): array
{
    $raw = sql("SELECT value FROM settings WHERE key=?", ["profile:" . $owner])->fetchColumn();
    $p = $raw ? json_decode((string) $raw, true) : [];
    $p = is_array($p) ? $p : [];
    return [
        "lang" => in_array($p["lang"] ?? "", LANGS, true) ? $p["lang"] : null,
        "notifyOpened" => ($p["notifyOpened"] ?? true) !== false,
        "digest" => ($p["digest"] ?? true) !== false,
        "notifyReuse" => ($p["notifyReuse"] ?? false) === true,
        "expiry" => in_array($p["expiry"] ?? null, TTLS, true) ? $p["expiry"] : null,
        "uses" => is_int($p["uses"] ?? null) && $p["uses"] >= 1 ? min($p["uses"], (int) settings()["maxUses"]) : null,
    ];
}
function notifyWanted(string $event, string $owner): bool
{
    $p = profilePrefs($owner);
    return match ($event) {
        "retrieval_client_ack" => $p["notifyOpened"],
        "reuse_attempt" => $p["notifyReuse"],
        default => true,
    };
}
function profileGet(array $a): array
{
    return profilePrefs($a["id"]);
}
function profilePut(array $a, array $b): void
{
    $new = profilePrefs($a["id"]);
    if (array_key_exists("lang", $b)) {
        check(in_array($b["lang"], LANGS, true));
        $new["lang"] = $b["lang"];
    }
    foreach (["notifyOpened", "digest", "notifyReuse"] as $k) {
        if (array_key_exists($k, $b)) {
            check(is_bool($b[$k]));
            $new[$k] = $b[$k];
        }
    }
    if (array_key_exists("expiry", $b)) {
        check($b["expiry"] === null || in_array($b["expiry"], TTLS, true));
        $new["expiry"] = $b["expiry"];
    }
    if (array_key_exists("uses", $b)) {
        check($b["uses"] === null || (is_int($b["uses"]) && $b["uses"] >= 1 && $b["uses"] <= (int) settings()["maxUses"]));
        $new["uses"] = $b["uses"];
    }
    check(array_key_exists("lang", $b) || count(array_intersect_key($b, $new)) > 0);
    sql(
        "INSERT INTO settings(key,value,updated) VALUES(?,?,?) ON CONFLICT(key) DO UPDATE SET value=excluded.value,updated=excluded.updated",
        ["profile:" . $a["id"], json_encode($new), time()],
    );
}
// A used link opened again (forwarded link?): recorded at most once a day per link, the owner may be told.
function reuseAttempt(array $l): void
{
    // A personal link already opened, or a shared link that is fully used (even once its payload is purged).
    $spent = isset($l["tok_hash"]) ? (int) $l["tok_used"] === 1 : (int) $l["used"] >= (int) $l["max_uses"];
    if ($l["kind"] !== "secret" || !$spent) {
        return;
    }
    if (sql("SELECT 1 FROM events WHERE event='reuse_attempt' AND link_id=? AND at>?", [$l["id"], time() - 86400])->fetchColumn()) {
        return;
    }
    tx(fn() => event("reuse_attempt", $l));
}
