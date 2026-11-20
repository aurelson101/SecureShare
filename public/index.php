<?php
declare(strict_types=1);
require __DIR__ . "/../app/bootstrap.php";
use function SecureShare\{
    addUses,
    deleteTemplate,
    saveTemplate,
    templates,
    uploadStatus,
    db,
    env,
    config,
    sql,
    actor,
    csrf,
    checkCsrf,
    body,
    respond,
    check,
    link,
    available,
    owner,
    create,
    reserve,
    chunk,
    complete,
    authorize,
    transfer,
    objectPath,
    revoke,
    history,
    extend,
    adminOverview,
    adminLinks,
    adminEvents,
    adminRevoke,
    adminSettingsGet,
    recoveryPath,
    adminUserBlock,
    adminUserRevokeAll,
    adminUserPurge,
    userBlocked,
    sendLinkMail,
    adminRevokeAll,
    auditVerify,
    adminEventsCsv,
    adminUsers,
    linkTimeline,
    linkRecipients,
    reuseAttempt,
    revokeRecipient,
    profileGet,
    profilePut,
    adminSettingsPut,
    adminSiemTest,
    branding,
    settings,
    tx,
    locked,
    event,
};
use SecureShare\ApiError;
$maintenance = fopen(SecureShare\root() . "/maintenance.lock", "c");
if (!$maintenance || !flock($maintenance, LOCK_SH | LOCK_NB)) {
    respond(["error" => "maintenance"], 503);
}
$p = parse_url($_SERVER["REQUEST_URI"] ?? "/", PHP_URL_PATH);
$method = $_SERVER["REQUEST_METHOD"] ?? "GET";
try {
    if ($p === "/health") {
        db()->query("SELECT 1");
        respond(["status" => "ok"]);
    }
    if ($p === "/api/public/logo" && $method === "GET") {
        $logo = settings()["logo"];
        check($logo !== "", 404, "not_found");
        [$head, $data] = explode(",", $logo, 2);
        header("Content-Type: " . substr($head, 5, strpos($head, ";") - 5));
        header("Cache-Control: public, max-age=300");
        header("X-Content-Type-Options: nosniff");
        header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; sandbox");
        echo base64_decode($data, true);
        exit();
    }
    if ($p === "/api/bootstrap") {
        respond([
            "csrfToken" => csrf(),
            "config" => config(),
            "organisation" => branding()["organisation"],
            "branding" => branding(),
        ]);
    }
    $a = [];
    if (str_starts_with($p, "/api/employee/")) {
        $a = actor();
    }
    if (!in_array($method, ["GET", "HEAD"], true)) {
        checkCsrf();
    }
    if ($a && $p !== "/api/employee/me" && userBlocked($a["id"])) {
        throw new ApiError(403, "blocked");
    }
    if ($p === "/api/employee/links/send-email" && $method === "POST") {
        respond(["sent" => sendLinkMail($a, body(4000))]);
    }
    if ($p === "/api/employee/me" && $method === "GET") {
        respond([
            "user" => $a["id"],
            "email" => $a["email"],
            "admin" => $a["admin"],
            "lang" => profileGet($a)["lang"],
            "prefs" => profileGet($a),
            "blocked" => userBlocked($a["id"]),
        ]);
    }
    if ($p === "/api/employee/profile" && $method === "PUT") {
        profilePut($a, body(2000));
        respond(["saved" => true]);
    }
    if ($p === "/api/employee/history" && $method === "GET") {
        respond(["items" => history($a)]);
    }
    if (str_starts_with($p, "/api/employee/admin/")) {
        check($a["admin"], 403, "forbidden");
        $page = max(1, min(100000, (int) ($_GET["page"] ?? 1)));
        if ($p === "/api/employee/admin/overview" && $method === "GET") {
            respond(adminOverview($a));
        }
        if ($p === "/api/employee/admin/links" && $method === "GET") {
            respond(
                adminLinks(
                    $page,
                    (string) ($_GET["status"] ?? ""),
                    (string) ($_GET["q"] ?? ""),
                ),
            );
        }
        if ($p === "/api/employee/admin/settings") {
            if ($method === "GET") {
                respond(adminSettingsGet());
            }
            if ($method === "PUT") {
                adminSettingsPut($a, body(400000));
                respond(["saved" => true]);
            }
        }
        if ($p === "/api/employee/admin/siem/test" && $method === "POST") {
            respond(adminSiemTest($a));
        }
        if ($p === "/api/employee/admin/events" && $method === "GET") {
            respond(
                adminEvents(
                    $page,
                    (string) ($_GET["q"] ?? ""),
                    (string) ($_GET["event"] ?? ""),
                ),
            );
        }
        if ($p === "/api/employee/admin/events.csv" && $method === "GET") {
            $csv = adminEventsCsv(
                (string) ($_GET["q"] ?? ""),
                (string) ($_GET["event"] ?? ""),
            );
            header("Content-Type: text/csv; charset=utf-8");
            header('Content-Disposition: attachment; filename="audit.csv"');
            header("Cache-Control: no-store");
            echo $csv;
            exit();
        }
        if ($p === "/api/employee/admin/audit-verify" && $method === "GET") {
            respond(auditVerify());
        }
        if ($p === "/api/employee/admin/revoke-all" && $method === "POST") {
            $n = adminRevokeAll($a);
            require __DIR__ . "/../app/Jobs.php";
            SecureShare\cleanup();
            respond(["revoked" => $n]);
        }
        if ($p === "/api/employee/admin/users" && $method === "GET") {
            respond(["items" => adminUsers((string) ($_GET["q"] ?? ""))]);
        }
        if ($p === "/api/employee/admin/users/block" && $method === "POST") {
            $in = body(1000);
            check(is_string($in["owner"] ?? null) && is_bool($in["blocked"] ?? null));
            respond(["revoked" => adminUserBlock($in["owner"], $in["blocked"], $a)]);
        }
        if ($p === "/api/employee/admin/users/delete" && $method === "POST") {
            $in = body(1000);
            check(is_string($in["owner"] ?? null));
            adminUserRevokeAll($in["owner"], $a);
            require __DIR__ . "/../app/Jobs.php";
            SecureShare\cleanup();
            respond(["purged" => adminUserPurge($in["owner"])]);
        }
        if (
            preg_match('~^/api/employee/admin/links/([a-f0-9]{32})/timeline$~D', $p, $m) &&
            $method === "GET"
        ) {
            respond(["items" => linkTimeline($m[1], null)]);
        }
        if (
            preg_match(
                '~^/api/employee/admin/links/([a-f0-9]{32})/revoke$~D',
                $p,
                $m,
            ) &&
            $method === "POST"
        ) {
            adminRevoke($m[1], $a);
            require __DIR__ . "/../app/Jobs.php";
            SecureShare\cleanup();
            respond(["revoked" => true]);
        }
        throw new ApiError(404, "not_found");
    }
    if (
        preg_match('~^/api/employee/links/([a-f0-9]{32})/extend$~D', $p, $m) &&
        $method === "POST"
    ) {
        respond(["expires" => extend($m[1], $a, body())]);
    }
    if (
        preg_match('~^/api/employee/links/([a-f0-9]{32})/uses$~D', $p, $m) &&
        $method === "POST"
    ) {
        respond(["max" => addUses($m[1], $a, body())]);
    }
    if ($p === "/api/employee/templates") {
        if ($method === "GET") {
            respond(["items" => templates($a)]);
        }
        if ($method === "POST") {
            respond(saveTemplate($a, body()), 201);
        }
    }
    if (
        preg_match('~^/api/employee/templates/([a-f0-9]{32})/delete$~D', $p, $m) &&
        $method === "POST"
    ) {
        deleteTemplate($m[1], $a);
        respond(["deleted" => true]);
    }
    if (
        preg_match('~^/api/employee/links/([a-f0-9]{32})/timeline$~D', $p, $m) &&
        $method === "GET"
    ) {
        respond(["items" => linkTimeline($m[1], $a), "recipients" => linkRecipients($m[1], $a)]);
    }
    if (
        preg_match('~^/api/employee/links/([a-f0-9]{32})/recipients/revoke$~D', $p, $m) &&
        $method === "POST"
    ) {
        revokeRecipient($m[1], $a, body(1000));
        respond(["revoked" => true]);
    }
    if (
        preg_match('~^/api/employee/links/([a-f0-9]{32})/recovery$~D', $p, $m) &&
        $method === "GET"
    ) {
        $l = sql("SELECT * FROM links WHERE id=?", [$m[1]])->fetch();
        check((bool) $l, 404, "not_found");
        owner($l, $a);
        $path = recoveryPath($l["id"]);
        check($path !== null && $l["kind"] === "deposit", 404, "not_found");
        respond(["path" => $path]);
    }
    if ($p === "/api/employee/links") {
        if ($method === "POST") {
            respond(create(body(), $a), 201);
        }
        if ($method === "GET") {
            $page = max(1, min(100000, (int) ($_GET["page"] ?? 1)));
            $rows = sql(
                "SELECT id,kind,status,created,expires,max_uses,used,label,(kind='deposit' AND used>=max_uses) AS received FROM links WHERE owner=? AND status IN ('ACTIVE','UPLOADING') AND expires>? ORDER BY created DESC,id DESC LIMIT 21 OFFSET ?",
                [$a["id"], time(), ($page - 1) * 20],
            )->fetchAll();
            $hasNext = count($rows) > 20;
            $rows = array_slice($rows, 0, 20);
            foreach ($rows as &$r) {
                if (
                    $r["expires"] <= time() &&
                    in_array($r["status"], ["ACTIVE", "UPLOADING"], true)
                ) {
                    $r["status"] = "EXPIRED";
                }
            }
            respond([
                "items" => $rows,
                "page" => $page,
                "hasNext" => $hasNext,
            ]);
        }
    }
    if (
        preg_match('~^/api/employee/links/([a-f0-9]{32})/revoke$~D', $p, $m) &&
        $method === "POST"
    ) {
        revoke($m[1], $a);
        require __DIR__ . "/../app/Jobs.php";
        SecureShare\cleanup();
        respond(["revoked" => true]);
    }
    if (
        preg_match('~^/api/(public|employee)/links/([\w-]{43})$~D', $p, $m) &&
        $method === "GET"
    ) {
        $l = link($m[2], $m[1] === "employee", $m[1] === "public");
        if ($m[1] === "employee") {
            owner($l, $a);
        } else {
            reuseAttempt($l);
        }
        available($l);
        check(($l["tok_used"] ?? 0) < 1, 410, "unavailable");
        check(
            !($m[1] === "public" && $l["kind"] === "deposit" && $l["used"] >= $l["max_uses"]),
            410,
            "unavailable",
        );
        $r = [
            "kind" => $l["kind"],
            "expires" => $l["expires"],
            "crypto" => json_decode($l["crypto"], true),
            "title" => $l["title"],
            "instructions" => $l["instructions"],
            "remaining" => isset($l["tok_hash"]) ? 1 : max(0, $l["max_uses"] - $l["used"]),
        ];
        if ($m[1] === "employee") {
            $r["submissions"] = sql(
                "SELECT id,created,used,wrapped_key FROM uploads WHERE link_id=? AND state='COMPLETE' ORDER BY created",
                [$l["id"]],
            )->fetchAll();
        }
        respond($r);
    }
    if (
        preg_match(
            '~^/api/(public|employee)/links/([\w-]{43})/(uploads|retrieve)$~D',
            $p,
            $m,
        ) &&
        $method === "POST"
    ) {
        $employee = $m[1] === "employee";
        $l = link($m[2], $employee && $m[3] === "retrieve", !$employee && $m[3] === "retrieve");
        $b = body();
        if ($m[3] === "uploads") {
            if ($l["kind"] === "secret") {
                check($employee, 403, "forbidden");
                owner($l, $a);
            } else {
                check(!$employee);
            }
            respond(reserve($l, $b), 201);
        }
        check(
            $l["kind"] === "deposit" ? $employee : !$employee,
            403,
            "forbidden",
        );
        respond(authorize($l, $b, $employee ? $a : null), 201);
    }
    if (
        preg_match(
            '~^/api/public/uploads/([\w-]{43})/([a-f0-9]{32})/(\d{1,5})$~D',
            $p,
            $m,
        ) &&
        $method === "PUT"
    ) {
        check(
            (int) ($_SERVER["CONTENT_LENGTH"] ?? 0) <= 1048592,
            413,
            "too_large",
        );
        $raw = file_get_contents("php://input", false, null, 0, 1048593);
        check(is_string($raw));
        respond(chunk($m[1], $m[2], (int) $m[3], $raw));
    }
    if (
        preg_match('~^/api/public/uploads/([\w-]{43})/status$~D', $p, $m) &&
        $method === "GET"
    ) {
        respond(uploadStatus($m[1]));
    }
    if (
        preg_match('~^/api/public/uploads/([\w-]{43})/complete$~D', $p, $m) &&
        $method === "POST"
    ) {
        respond(complete($m[1]));
    }
    if (
        preg_match('~^/api/public/transfers/([\w-]{43})/manifest$~D', $p, $m) &&
        $method === "GET"
    ) {
        respond(locked(fn() => ["manifest" => transfer($m[1])["manifest"]]));
    }
    if (
        preg_match(
            '~^/api/public/transfers/([\w-]{43})/([a-f0-9]{32})/(\d{1,5})$~D',
            $p,
            $m,
        ) &&
        $method === "GET"
    ) {
        $file = locked(function () use ($m) {
            $t = transfer($m[1]);
            $c = sql(
                "SELECT c.* FROM chunks c JOIN objects o ON o.id=c.object_id WHERE o.upload_id=? AND o.id=? AND c.idx=?",
                [$t["upload_id"], $m[2], (int) $m[3]],
            )->fetch();
            check((bool) $c, 404, "not_found");
            $f = fopen(objectPath($m[2], (int) $m[3]), "rb");
            check($f !== false, 410, "unavailable");
            // Sliding window: every served chunk keeps the transfer alive 15 more minutes, but only
            // while no more than twice the payload size has been served (bounded, no endless polling).
            sql("UPDATE transfers SET bytes=bytes+?,expires=CASE WHEN bytes+?<=? THEN MAX(expires,?) ELSE expires END WHERE id=?", [
                $c["bytes"],
                $c["bytes"],
                2 * (int) $t["expected"],
                time() + 900,
                $t["id"],
            ]);
            return $f;
        });
        header("Content-Type: application/octet-stream");
        header("Cache-Control: no-store");
        header("X-Content-Type-Options: nosniff");
        fpassthru($file);
        fclose($file);
        exit();
    }
    if (
        preg_match('~^/api/public/transfers/([\w-]{43})/finish$~D', $p, $m) &&
        $method === "POST"
    ) {
        tx(function () use ($m) {
            $t = transfer($m[1]);
            sql("UPDATE transfers SET state='FINISHED' WHERE id=?", [$t["id"]]);
            $l = sql("SELECT * FROM links WHERE id=?", [
                $t["link_id"],
            ])->fetch();
            event("retrieval_client_ack", $l + ["recipient" => (string) $t["recipient"]], (int) $t["bytes"]);
        });
        require __DIR__ . "/../app/Jobs.php";
        SecureShare\cleanup();
        respond(["finished" => true]);
    }
    if (str_starts_with($p, "/api/")) {
        throw new ApiError(404, "not_found");
    }
    header(
        "Content-Security-Policy: default-src 'none'; script-src 'self'" . (($_GET["outlook"] ?? "") === "1" ? " https://appsforoffice.microsoft.com" : "") . "; style-src 'self'; img-src 'self' data:; font-src 'self'; connect-src 'self'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'; object-src 'none'; manifest-src 'self'",
    );
    header("Cache-Control: no-store");
    require __DIR__ . "/../templates/shell.php";
} catch (ApiError $e) {
    if (in_array($e->status, [401, 403, 429], true)) {
        try {
            if (
                (int) sql(
                    "SELECT COUNT(*) FROM events WHERE event='access_denied' AND at>?",
                    [time() - 60],
                )->fetchColumn() < 300
            ) {
                event("access_denied");
            }
        } catch (\Throwable) {
        }
    }
    respond(["error" => $e->reason], $e->status);
} catch (\Throwable $e) {
    error_log(
        json_encode([
            "level" => "error",
            "code" => "request_failed",
            "type" => get_class($e),
        ]),
    );
    respond(["error" => "server_error"], 500);
}
