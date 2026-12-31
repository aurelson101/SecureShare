<?php
declare(strict_types=1);
ob_start();
$dir =
    getenv("SS_TEST_DIR") ?:
    sys_get_temp_dir() . "/secureshare-test-" . bin2hex(random_bytes(6));
if (!is_dir($dir)) {
    mkdir($dir, 0700, true);
}
putenv("DATA_DIR=" . $dir);
putenv("APP_ENV=test");
putenv("SS_TEST_DIR=" . $dir);
putenv("PUBLIC_URL=http://localhost");
putenv("APP_TIMEZONE=Europe/Paris");
if (!is_file($dir . "/key")) {
    file_put_contents($dir . "/key", bin2hex(random_bytes(32)));
}
putenv("APP_KEY_FILE=" . $dir . "/key");
require __DIR__ . "/../app/bootstrap.php";
require __DIR__ . "/../app/Jobs.php";
require __DIR__ . "/../app/Backup.php";
use function SecureShare\{
    db,
    sql,
    token,
    create,
    link,
    reserve,
    complete,
    authorize,
    transfer,
    chunk,
    id,
    objectPath,
    revoke,
    cleanup,
    previousWeek,
    report,
    maintenance,
    actor,
    checkCsrf,
    csrf,
};
use SecureShare\ApiError;
if (($argv[1] ?? "") === "race") {
    try {
        authorize(link($argv[2]), []);
        exit(0);
    } catch (ApiError $e) {
        exit($e->status === 410 ? 10 : 20);
    }
}
$count = 0;
function test(string $name, callable $fn): void
{
    global $count;
    $fn();
    $count++;
    echo "PASS $name\n";
}
function eq(mixed $a, mixed $b): void
{
    if ($a !== $b) {
        throw new RuntimeException(
            "Assertion failed: " . json_encode([$a, $b]),
        );
    }
}
function rejects(callable $fn, int $status): void
{
    try {
        $fn();
    } catch (ApiError $e) {
        eq($e->status, $status);
        return;
    }
    throw new RuntimeException("Expected rejection");
}
$a = ["id" => "alice", "email" => "alice@example.test"];
$b = ["id" => "bob", "email" => "bob@example.test"];
function newLink(array $extra = []): array
{
    global $a;
    $t = token();
    $body = array_replace_recursive(
        [
            "kind" => "secret",
            "token" => $t,
            "crypto" => [
                "v" => 1,
                "salt" => base64_encode(random_bytes(16)),
                "password" => false,
            ],
            "limit" => 1,
            "expiresIn" => 86400,
        ],
        $extra,
    );
    create($body, $a);
    return [$t, link($t)];
}
function ready(array $l, array $files = []): array
{
    $u = reserve($l, [
        "manifest" => base64_encode(random_bytes(64)),
        "files" => $files,
    ]);
    foreach ($files as $f) {
        for ($i = 0; $i < $f["chunks"]; $i++) {
            chunk(
                $u["uploadToken"],
                $f["id"],
                $i,
                str_repeat("c", (int) ($f["bytes"] / $f["chunks"])),
            );
        };
    }
    complete($u["uploadToken"]);
    return $u;
}
test(
    "database integrity and prepared statements",
    fn() => eq(db()->query("PRAGMA integrity_check")->fetchColumn(), "ok"),
);
test("token entropy and malformed tokens", function () {
    eq(strlen(token()), 43);
    rejects(fn() => link("../secret"), 404);
});
[$t, $l] = newLink();
$u = ready($l);
test("GET-style metadata does not consume a retrieval", function () use ($t) {
    link($t);
    link($t);
    eq(link($t)["used"], 0);
});
$s = authorize(link($t), []);
test(
    "one retrieval is atomic and subsequent sessions are blocked",
    function () use ($t, $s) {
        eq(link($t)["used"], 1);
        rejects(fn() => authorize(link($t), []), 410);
        eq(transfer($s["transferToken"])["state"], "ACTIVE");
    },
);
test("active transfers survive cleanup", function () use ($u) {
    cleanup();
    eq(
        sql("SELECT state FROM uploads WHERE id=?", [$u["id"]])->fetchColumn(),
        "COMPLETE",
    );
});
test("consumed payload removed after active session expires", function () use (
    $u,
) {
    sql("UPDATE transfers SET expires=0 WHERE upload_id=?", [$u["id"]]);
    cleanup();
    eq(
        sql("SELECT state FROM uploads WHERE id=?", [$u["id"]])->fetchColumn(),
        "DELETED",
    );
});
test("wrong password does not consume a retrieval", function () {
    [$t, $l] = newLink([
        "crypto" => ["password" => true],
        "proof" => base64_encode(str_repeat("p", 32)),
    ]);
    $u = reserve($l, [
        "manifest" => base64_encode(random_bytes(64)),
        "proof" => base64_encode(str_repeat("p", 32)),
    ]);
    complete($u["uploadToken"]);
    rejects(fn() => authorize(link($t), ["proof" => "wrong"]), 403);
    eq(link($t)["used"], 0);
    authorize(link($t), ["proof" => base64_encode(str_repeat("p", 32))]);
});
test("N-use links enforce the configured limit", function () {
    [$t, $l] = newLink(["limit" => 2]);
    ready($l);
    authorize(link($t), []);
    authorize(link($t), []);
    rejects(fn() => authorize(link($t), []), 410);
});
test("each e-mail recipient gets a personal one-time link and nobody can use up the others'", function () use ($a) {
    [$t, $l] = newLink(["limit" => 1]);
    ready($l);
    $base = rtrim(getenv("PUBLIC_URL") ?: "", "/");
    eq(SecureShare\sendLinkMail($a, ["url" => $base . "/s/" . $t . "#k=zz", "to" => ["a@example.test", "b@example.test", "c@example.test"], "lang" => "en"]), 3);
    eq((int) sql("SELECT COUNT(*) FROM link_tokens WHERE link_id=?", [$l["id"]])->fetchColumn(), 3);
    eq((int) sql("SELECT max_uses FROM links WHERE id=?", [$l["id"]])->fetchColumn(), 3);
    $urls = [];
    foreach (sql("SELECT key,value FROM settings WHERE key LIKE 'outbox:%'")->fetchAll() as $row) {
        $p = json_decode((string) SecureShare\openBox($row["value"]), true);
        if (($p["link"] ?? "") === $l["id"] && preg_match('~/s/([A-Za-z0-9_-]{43})#k=zz~', $p["html"], $m)) {
            $urls[$p["to"][0]] = $m[1];
        }
    }
    eq(count($urls), 3);
    eq(count(array_unique($urls)), 3);
    eq(in_array($t, $urls, true), false);
    // recipient A tries to use as many openings as possible: only the first works
    $auth = authorize(link($urls["a@example.test"], false, true), []);
    eq(sql("SELECT recipient FROM transfers WHERE token_hash=?", [SecureShare\hashToken($auth["transferToken"])])->fetchColumn(), "a@example.test");
    // the address is dropped from the transfer row once the transfer is over
    sql("UPDATE transfers SET state='FINISHED' WHERE token_hash=?", [SecureShare\hashToken($auth["transferToken"])]);
    SecureShare\cleanup();
    eq(sql("SELECT recipient FROM transfers WHERE token_hash=?", [SecureShare\hashToken($auth["transferToken"])])->fetchColumn(), "");
    // the creator is told which mailbox opened the link
    SecureShare\event("retrieval_client_ack", sql("SELECT * FROM links WHERE id=?", [$l["id"]])->fetch() + ["recipient" => "a@example.test"], 0);
    eq((int) sql("SELECT COUNT(*) FROM settings WHERE key LIKE 'who:%' AND value='a@example.test'")->fetchColumn(), 1);
    [$sn, $hn] = SecureShare\notificationMail("retrieval_client_ack", "en", null, "a@example.test");
    eq(str_contains($hn, "Opened by a@example.test."), true);
    [$sn, $hn] = SecureShare\notificationMail("retrieval_client_ack", "fr", null, "a@example.test");
    eq(str_contains($hn, "Ouvert par a@example.test."), true);
    [$sn, $hn] = SecureShare\notificationMail("retrieval_client_ack", "en", null);
    eq(str_contains($hn, "Opened by"), false);
    [$sn, $hn] = SecureShare\notificationMail("retrieval_client_ack", "en", null, "<b>x</b>@example.test");
    eq(str_contains($hn, "<b>x</b>"), false);
    rejects(fn() => authorize(link($urls["a@example.test"], false, true), []), 410);
    rejects(fn() => authorize(link($urls["a@example.test"], false, true), []), 410);
    // B and C can still read; the link is consumed only after the last one
    authorize(link($urls["b@example.test"], false, true), []);
    eq(sql("SELECT status FROM links WHERE id=?", [$l["id"]])->fetchColumn(), "ACTIVE");
    authorize(link($urls["c@example.test"], false, true), []);
    eq(sql("SELECT status FROM links WHERE id=?", [$l["id"]])->fetchColumn(), "CONSUMED");
    rejects(fn() => authorize(link($urls["b@example.test"], false, true), []), 410);
    // a personal token is not valid as a creator/upload token and unknown tokens stay 404
    rejects(fn() => link($urls["a@example.test"]), 404);
    rejects(fn() => link(token(), false, true), 404);
    sql("DELETE FROM settings WHERE key LIKE 'outbox:%' OR key LIKE 'remind:%'");
});
test("the creator's own link and personal links do not starve each other", function () use ($a) {
    [$t, $l] = newLink(["limit" => 1]);
    ready($l);
    $base = rtrim(getenv("PUBLIC_URL") ?: "", "/");
    SecureShare\sendLinkMail($a, ["url" => $base . "/s/" . $t . "#k=q", "to" => ["a@example.test", "b@example.test"], "lang" => "en"]);
    $tok = sql("SELECT token_hash FROM link_tokens WHERE link_id=?", [$l["id"]])->fetchAll(PDO::FETCH_COLUMN);
    eq(count($tok), 2);
    authorize(link($t), []);
    authorize(link($t), []);
    // pool is spent by the creator's link, yet both personal links still open once
    eq(sql("SELECT status FROM links WHERE id=?", [$l["id"]])->fetchColumn(), "ACTIVE");
    foreach ($tok as $h) {
        $row = sql("SELECT l.*,t.token_hash AS tok_hash,t.used AS tok_used FROM link_tokens t JOIN links l ON l.id=t.link_id WHERE t.token_hash=?", [$h])->fetch();
        authorize($row, []);
    }
    eq(sql("SELECT status FROM links WHERE id=?", [$l["id"]])->fetchColumn(), "CONSUMED");
    sql("DELETE FROM settings WHERE key LIKE 'outbox:%' OR key LIKE 'remind:%'");
});
test("large uploads: the window grows with the size and a short link is not cut short while uploading", function () {
    // 5-minute link, 300 MB payload: the upload window is proportional to the size (capped at 3 hours)
    [$t, $l] = newLink(["expiresIn" => 300]);
    $big = bin2hex(random_bytes(16));
    $u = reserve($l, ["manifest" => base64_encode(random_bytes(64)), "files" => [["id" => $big, "bytes" => 100 * 1048576 + 1600, "chunks" => 100]]]);
    $window = (int) sql("SELECT expires-created FROM uploads WHERE token_hash=?", [SecureShare\hashToken($u["uploadToken"])])->fetchColumn();
    eq($window > 1800 && $window <= 10800, true);
    // the upload outlasts the link's own 5 minutes: it must still be accepted and the link must not be expired
    sql("UPDATE links SET created=created-400,expires=expires-400 WHERE id=?", [$l["id"]]);
    SecureShare\cleanup();
    eq(sql("SELECT status FROM links WHERE id=?", [$l["id"]])->fetchColumn(), "UPLOADING");
    chunk($u["uploadToken"], $big, 0, str_repeat("c", 1048592));
    // the expiry then counts from the end of the upload
    $f = bin2hex(random_bytes(16));
    [$t2, $l2] = newLink(["expiresIn" => 300]);
    $u2 = reserve($l2, ["manifest" => base64_encode(random_bytes(64)), "files" => [["id" => $f, "bytes" => 1048592, "chunks" => 1]]]);
    sql("UPDATE links SET created=created-400,expires=expires-400 WHERE id=?", [$l2["id"]]);
    chunk($u2["uploadToken"], $f, 0, str_repeat("c", 1048592));
    complete($u2["uploadToken"]);
    $row = sql("SELECT status,expires FROM links WHERE id=?", [$l2["id"]])->fetch();
    eq($row["status"], "ACTIVE");
    eq($row["expires"] >= time() + 290 && $row["expires"] <= time() + 310, true);
    authorize(link($t2), []);
    // an abandoned upload past its window does expire with the link
    sql("UPDATE uploads SET expires=? WHERE token_hash=?", [time() - 1, SecureShare\hashToken($u["uploadToken"])]);
    SecureShare\cleanup();
    eq(in_array(sql("SELECT status FROM links WHERE id=?", [$l["id"]])->fetchColumn(), ["EXPIRED", "DELETED"], true), true);
});
test("expiration and revocation reject new access", function () use ($a) {
    [$t, $l] = newLink();
    ready($l);
    sql("UPDATE links SET expires=0 WHERE id=?", [$l["id"]]);
    rejects(fn() => authorize(link($t), []), 410);
    [$t, $l] = newLink();
    ready($l);
    revoke($l["id"], $a);
    rejects(fn() => authorize(link($t), []), 410);
    cleanup();
    eq(link($t)["status"], "DELETED");
});
test("ownership cannot be forged", function () use ($b) {
    [$t, $l] = newLink();
    rejects(fn() => revoke($l["id"], $b), 404);
});
test("chunks are bounded, idempotent and collision safe", function () {
    [$t, $l] = newLink();
    $oid = id();
    $u = reserve($l, [
        "manifest" => base64_encode(random_bytes(64)),
        "files" => [["id" => $oid, "bytes" => 32, "chunks" => 1]],
    ]);
    chunk($u["uploadToken"], $oid, 0, str_repeat("a", 32));
    chunk($u["uploadToken"], $oid, 0, str_repeat("a", 32));
    rejects(
        fn() => chunk($u["uploadToken"], $oid, 0, str_repeat("b", 32)),
        409,
    );
    rejects(
        fn() => chunk($u["uploadToken"], $oid, 1, str_repeat("a", 32)),
        404,
    );
    complete($u["uploadToken"]);
    eq(file_get_contents(objectPath($oid, 0)), str_repeat("a", 32));
});
test("incomplete uploads cannot become active", function () {
    [$t, $l] = newLink();
    $u = reserve($l, [
        "manifest" => base64_encode(random_bytes(64)),
        "files" => [["id" => id(), "bytes" => 32, "chunks" => 1]],
    ]);
    rejects(fn() => complete($u["uploadToken"]), 409);
});
test("paths and oversized uploads are rejected", function () {
    rejects(fn() => objectPath("../../root", 0), 404);
    [$t, $l] = newLink();
    rejects(
        fn() => reserve($l, [
            "manifest" => base64_encode(random_bytes(64)),
            "files" => [["id" => id(), "bytes" => 9999999999, "chunks" => 1]],
        ]),
        400,
    );
});
test(
    "public deposit quotas and private ownership are independent",
    function () use ($a, $b) {
        $recovery = token();
        [$t, $l] = newLink([
            "kind" => "deposit",
            "recoveryToken" => $recovery,
            "crypto" => [
                "publicKey" => [
                    "kty" => "RSA",
                    "e" => "AQAB",
                    "n" => str_repeat("A", 512),
                ],
            ],
        ]);
        $u = reserve($l, [
            "manifest" => base64_encode(random_bytes(64)),
            "wrappedKey" => base64_encode(random_bytes(384)),
        ]);
        rejects(
            fn() => reserve($l, [
                "manifest" => base64_encode(random_bytes(64)),
                "wrappedKey" => base64_encode(random_bytes(384)),
            ]),
            409,
        );
        complete($u["uploadToken"]);
        rejects(
            fn() => authorize(
                link($recovery, true),
                ["uploadId" => $u["id"]],
                $b,
            ),
            404,
        );
        $s = authorize(link($recovery, true), ["uploadId" => $u["id"]], $a);
        eq(strlen($s["wrappedKey"]), 512);
        rejects(
            fn() => authorize(
                link($recovery, true),
                ["uploadId" => $u["id"]],
                $a,
            ),
            410,
        );
    },
);
test("two PHP processes cannot both consume the last retrieval", function () {
    [$t, $l] = newLink();
    ready($l);
    $procs = [];
    foreach ([1, 2] as $_) {
        $procs[] = proc_open(
            [PHP_BINARY, __FILE__, "race", $t],
            [1 => ["pipe", "w"], 2 => ["pipe", "w"]],
            $pipes,
        );
    }
    $exits = array_map("proc_close", $procs);
    sort($exits);
    eq($exits, [0, 10]);
});
test("anonymous employee actions are rejected", function () {
    unset($_SERVER["HTTP_X_AUTH_REQUEST_USER"]);
    rejects(fn() => actor(), 401);
});
test("CSRF requires correct origin, cookie, signature and header", function () {
    $_SERVER["HTTP_ORIGIN"] = "http://localhost";
    $_COOKIE["ss_csrf"] = "invalid";
    $_SERVER["HTTP_X_CSRF_TOKEN"] = "invalid";
    rejects(fn() => checkCsrf(), 403);
    $v = csrf();
    $_COOKIE["ss_csrf"] = $v;
    $_SERVER["HTTP_X_CSRF_TOKEN"] = $v;
    checkCsrf();
    $_SERVER["HTTP_ORIGIN"] = "http://evil.example";
    rejects(fn() => checkCsrf(), 403);
});
test("abandoned uploads and orphaned files are removed", function () {
    [$t, $l] = newLink();
    $u = reserve($l, ["manifest" => base64_encode(random_bytes(64))]);
    sql("UPDATE uploads SET expires=0 WHERE id=?", [$u["id"]]);
    if (!is_dir($GLOBALS["dir"] . "/objects")) {
        mkdir($GLOBALS["dir"] . "/objects");
    }
    $path = $GLOBALS["dir"] . "/objects/tmp-" . id();
    file_put_contents($path, "ciphertext");
    touch($path, time() - 4000);
    cleanup();
    eq(is_file($path), false);
    eq(
        sql("SELECT state FROM uploads WHERE id=?", [$u["id"]])->fetchColumn(),
        "DELETED",
    );
});
test(
    "report periods handle Europe/Paris daylight saving transitions",
    function () {
        [$start, $end] = previousWeek(
            new DateTimeImmutable(
                "2026-10-26T12:00:00",
                new DateTimeZone("Europe/Paris"),
            ),
        );
        eq($end->getTimestamp() - $start->getTimestamp(), 169 * 3600);
        [$start, $end] = previousWeek(
            new DateTimeImmutable(
                "2026-03-30T12:00:00",
                new DateTimeZone("Europe/Paris"),
            ),
        );
        eq($end->getTimestamp() - $start->getTimestamp(), 167 * 3600);
    },
);
test(
    "report escapes identities and never includes keys or full URLs",
    function () {
        sql("INSERT INTO events(id,at,event,link_id,email,kind,bytes) VALUES(?,?,?,?,?,?,?)", [
            id(),
            time() - 100,
            "link_created",
            id(),
            "<script>alert(1)</script>",
            "secret",
            0,
        ]);
        $end = new DateTimeImmutable("tomorrow");
        $start = $end->modify("-7 days");
        $r = report($start, $end);
        eq(str_contains($r["html"], "<script>"), false);
        eq(str_contains($r["html"], "&lt;script&gt;"), true);
        eq(str_contains($r["html"], "#k="), false);
    },
);
test(
    "monthly maintenance uses a consistent verified SQLite backup",
    function () {
        $result = maintenance();
        eq($result["integrity"], "ok");
        eq(is_file($GLOBALS["dir"] . "/backups/" . $result["backup"]), true);
    },
);

test(
    "full backups restore database and ciphertext into a fresh directory",
    function () {
        [$t, $l] = newLink(["limit" => 2]);
        $oid = id();
        $u = ready($l, [["id" => $oid, "bytes" => 32, "chunks" => 1]]);
        $archive = SecureShare\fullBackup();
        $target = $GLOBALS["dir"] . "/restored";
        mkdir($target, 0700);
        $process = proc_open(
            [
                PHP_BINARY,
                __DIR__ . "/../scripts/console.php",
                "restore",
                $archive,
                "--empty-directory-only",
            ],
            [1 => ["pipe", "w"], 2 => ["pipe", "w"]],
            $pipes,
            null,
            array_merge(getenv(), ["DATA_DIR" => $target]),
        );
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        if ($exit !== 0) {
            throw new RuntimeException($stderr);
        }
        eq(json_decode($stdout, true)["restored"], true);
        eq(
            file_get_contents($target . "/objects/" . $oid . ".0.bin"),
            str_repeat("c", 32),
        );
        $db = new SQLite3($target . "/share.sqlite", SQLITE3_OPEN_READONLY);
        eq($db->querySingle("PRAGMA integrity_check"), "ok");
        $db->close();
    },
);
test(
    "scheduled jobs deduplicate success and respect Graph Retry-After",
    function () {
        putenv("GRAPH_ENABLED=true");
        $calls = 0;
        $name = "mock-mail:" . id();
        SecureShare\job(
            $name,
            function () use (&$calls) {
                $calls++;
                return ["status" => 202];
            },
            true,
        );
        SecureShare\job(
            $name,
            function () use (&$calls) {
                $calls++;
                return ["status" => 202];
            },
            true,
        );
        eq($calls, 1);
        $name = "mock-throttle:" . id();
        SecureShare\job(
            $name,
            fn() => ["status" => 429, "retryAfter" => 1200],
            true,
        );
        eq(
            sql("SELECT state FROM jobs WHERE name=?", [$name])->fetchColumn(),
            "RETRY",
        );
        if (
            (int) sql("SELECT next_attempt FROM jobs WHERE name=?", [
                $name,
            ])->fetchColumn() <
            time() + 1190
        ) {
            throw new RuntimeException("Retry-After ignored");
        }
        putenv("GRAPH_ENABLED=false");
    },
);
test(
    "ambiguous mail results never trigger an automatic duplicate",
    function () {
        putenv("GRAPH_ENABLED=true");
        $name = "mock-ambiguous:" . id();
        SecureShare\job(
            $name,
            fn() => throw new RuntimeException("network timeout"),
            true,
        );
        eq(
            sql("SELECT state FROM jobs WHERE name=?", [$name])->fetchColumn(),
            "AMBIGUOUS",
        );
        $calls = 0;
        SecureShare\job(
            $name,
            function () use (&$calls) {
                $calls++;
                return ["status" => 202];
            },
            true,
        );
        eq($calls, 0);
        putenv("GRAPH_ENABLED=false");
    },
);

test(
    "a restored backup never reopens a consumed one-time link",
    function () {
        [$used, $usedLink] = newLink();
        ready($usedLink);
        [$unused, $unusedLink] = newLink();
        ready($unusedLink);
        $archive = SecureShare\fullBackup();
        $plain = $GLOBALS["dir"] . "/nightly.sqlite";
        SecureShare\backupDatabase($plain);
        authorize(link($used), []);
        rejects(fn() => authorize(link($used), []), 410);
        // Every run is a new process, as after a restart. Exit 10 means refused with 410.
        $run = function (string $dir, array $args): int {
            $env = array_merge(getenv(), ["DATA_DIR" => $dir, "SS_TEST_DIR" => $dir]);
            $p = proc_open([PHP_BINARY, ...$args], [1 => ["pipe", "w"], 2 => ["pipe", "w"]], $pipes, null, $env);
            stream_get_contents($pipes[1]);
            stream_get_contents($pipes[2]);
            return proc_close($p);
        };
        $full = $GLOBALS["dir"] . "/after-restore";
        eq($run($full, [__DIR__ . "/../scripts/console.php", "restore", $archive, "--empty-directory-only"]), 0);
        // A database copy put back by hand, without the restore command.
        $manual = $GLOBALS["dir"] . "/after-manual-copy";
        mkdir($manual, 0700);
        copy($plain, $manual . "/share.sqlite");
        foreach ([$full, $manual] as $dir) {
            foreach ([$used, $used, $unused] as $t) {
                eq($run($dir, [__FILE__, "race", $t]), 10);
            }
        }
        // The sender's history names every link that was open in the backup: both of them,
        // since the consumed one was still open when the backup was taken.
        foreach ([$full, $manual] as $dir) {
            $db = new SQLite3($dir . "/share.sqlite", SQLITE3_OPEN_READONLY);
            foreach ([$usedLink, $unusedLink] as $l) {
                eq($db->querySingle("SELECT COUNT(*) FROM events WHERE event='restore_revoked' AND link_id='" . $l["id"] . "'"), 1);
            }
            $db->close();
        }
        // The live database the copies came from is not affected.
        authorize(link($unused), []);
    },
);
test("notification queue is created only for completed external actions", function () {
    $l = ["id" => id(), "email" => "owner@example.test", "kind" => "secret"];
    $before = (int) sql("SELECT COUNT(*) FROM jobs WHERE name LIKE 'notification:%'")->fetchColumn();
    SecureShare\event("retrieval_client_ack", $l);
    SecureShare\event("retrieval_authorized", $l);
    $l["kind"] = "deposit";
    SecureShare\event("retrieval_client_ack", $l);
    SecureShare\event("deposit_complete", $l);
    eq((int) sql("SELECT COUNT(*) FROM jobs WHERE name LIKE 'notification:%'")->fetchColumn(), $before + 2);
});

test("archive keeps only the ten newest inactive links per owner", function () {
    $o = ["id" => "archiver", "email" => "archiver@example.test"];
    for ($i = 0; $i < 13; $i++) {
        sql("INSERT INTO links(id,token_hash,recovery_hash,owner,email,kind,status,created,expires,max_uses,used,title,instructions,password_hash,crypto,deleted) VALUES(?,?,NULL,?,?,'secret','DELETED',?,?,1,0,'','',NULL,'{}',?)", [id(), hash("sha256", id()), $o["id"], $o["email"], 1000 + $i, 2000, time()]);
    }
    create(["kind" => "secret", "token" => token(), "crypto" => ["v" => 1, "salt" => base64_encode(random_bytes(16)), "password" => false], "limit" => 1, "expiresIn" => 86400], $o);
    cleanup();
    eq((int) sql("SELECT COUNT(*) FROM links WHERE owner='archiver' AND status='DELETED'")->fetchColumn(), 10);
    eq((int) sql("SELECT MIN(created) FROM links WHERE owner='archiver' AND status='DELETED'")->fetchColumn(), 1003);
    eq((int) sql("SELECT COUNT(*) FROM links WHERE owner='archiver' AND status<>'DELETED'")->fetchColumn(), 1);
});
test("server backups never exceed three files", function () {
    $dir = $GLOBALS["dir"] . "/backups";
    if (!is_dir($dir)) {
        mkdir($dir, 0700, true);
    }
    for ($i = 0; $i < 5; $i++) {
        $f = $dir . "/sqlite-2099010" . $i . "-000000.sqlite";
        file_put_contents($f, "x");
        touch($f, time() + 100 + $i);
    }
    SecureShare\pruneBackups();
    eq(count(glob($dir . "/*")), 3);
    eq(is_file($dir . "/sqlite-20990100-000000.sqlite"), false);
    eq(is_file($dir . "/sqlite-20990104-000000.sqlite"), true);
});
test("admin role comes only from the configured Entra group id", function () {
    $_SERVER["HTTP_X_AUTH_REQUEST_USER"] = "u1";
    $_SERVER["HTTP_X_AUTH_REQUEST_GROUPS"] = "other, ABC-123";
    putenv("ADMIN_GROUP_ID=abc-123");
    eq(actor()["admin"], true);
    $_SERVER["HTTP_X_AUTH_REQUEST_GROUPS"] = "other";
    eq(actor()["admin"], false);
    $_SERVER["HTTP_X_AUTH_REQUEST_GROUPS"] = "abc-123";
    putenv("ADMIN_GROUP_ID=");
    eq(actor()["admin"], false);
    unset($_SERVER["HTTP_X_AUTH_REQUEST_USER"], $_SERVER["HTTP_X_AUTH_REQUEST_GROUPS"]);
});
test("owners can extend an active link, others cannot", function () use ($a, $b) {
    [$t, $l] = newLink();
    $new = SecureShare\extend($l["id"], $a, ["expiresIn" => 604800]);
    eq($new > $l["expires"], true);
    rejects(fn() => SecureShare\extend($l["id"], $b, ["expiresIn" => 604800]), 404);
    rejects(fn() => SecureShare\extend($l["id"], $a, ["expiresIn" => 5]), 400);
});
test("repeated wrong link passwords are locked out", function () {
    [$t, $l] = newLink(["crypto" => ["password" => true], "proof" => base64_encode(random_bytes(32))]);
    for ($i = 0; $i < 10; $i++) {
        rejects(fn() => reserve($l, ["proof" => "wrong"]), 403);
    }
    rejects(fn() => reserve($l, ["proof" => "wrong"]), 429);
});

test("admin settings are validated, applied to limits and branding", function () use ($a) {
    SecureShare\adminSettingsPut($a, ["maxFileMB" => 5, "zip" => false, "accent" => "#112233", "appName" => "SecureShare Test"]);
    $c = SecureShare\config();
    eq($c["maxFileBytes"], 5 * 1048576);
    eq($c["zip"], false);
    eq(SecureShare\branding()["name"], "SecureShare Test");
    eq(SecureShare\branding()["accent"], "#112233");
    rejects(fn() => SecureShare\adminSettingsPut($a, ["maxFileMB" => 0]), 400);
    rejects(fn() => SecureShare\adminSettingsPut($a, ["maxFileMB" => 5000]), 400);
    rejects(fn() => SecureShare\adminSettingsPut($a, ["accent" => "red"]), 400);
    rejects(fn() => SecureShare\adminSettingsPut($a, ["appName" => "<b>x</b>"]), 400);
    rejects(fn() => SecureShare\adminSettingsPut($a, ["logo" => "data:image/svg+xml;base64,PHN2Zz4="]), 400);
    rejects(fn() => SecureShare\adminSettingsPut($a, ["logo" => "data:image/png;base64," . base64_encode("not a png at all, sorry")]), 400);
    $png = "data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==";
    SecureShare\adminSettingsPut($a, ["logo" => $png]);
    eq(str_starts_with(SecureShare\branding()["logo"], "/api/public/logo"), true);
    SecureShare\adminSettingsPut($a, ["logo" => "", "maxFileMB" => 100, "zip" => true, "accent" => "#0475bb", "appName" => "SecureShare"]);
    eq(SecureShare\branding()["logo"], "");
    eq(SecureShare\config()["maxFileBytes"], 100 * 1048576);
});
test("the owner can revoke the personal link of one mailbox without touching the others", function () use ($a, $b) {
    [$t, $l] = newLink(["limit" => 1]);
    ready($l);
    $base = rtrim(getenv("PUBLIC_URL") ?: "", "/");
    SecureShare\sendLinkMail($a, ["url" => $base . "/s/" . $t . "#k=zz", "to" => ["a@example.test", "b@example.test"], "lang" => "en"]);
    $urls = [];
    foreach (sql("SELECT key,value FROM settings WHERE key LIKE 'outbox:%'")->fetchAll() as $row) {
        $p = json_decode((string) SecureShare\openBox($row["value"]), true);
        if (($p["link"] ?? "") === $l["id"] && preg_match('~/s/([A-Za-z0-9_-]{43})#k=zz~', $p["html"], $m)) {
            $urls[$p["to"][0]] = $m[1];
        }
    }
    eq(array_column(SecureShare\linkRecipients($l["id"], $a), "state", "email"), ["a@example.test" => "waiting", "b@example.test" => "waiting"]);
    rejects(fn() => SecureShare\linkRecipients($l["id"], $b), 404);
    rejects(fn() => SecureShare\revokeRecipient($l["id"], $b, ["email" => "a@example.test"]), 404);
    rejects(fn() => SecureShare\revokeRecipient($l["id"], $a, ["email" => "nobody@example.test"]), 404);
    SecureShare\revokeRecipient($l["id"], $a, ["email" => "A@Example.test"]);
    eq(array_column(SecureShare\linkRecipients($l["id"], $a), "state", "email"), ["a@example.test" => "revoked", "b@example.test" => "waiting"]);
    rejects(fn() => link($urls["a@example.test"], false, true), 410);
    authorize(link($urls["b@example.test"], false, true), []);
    eq((int) sql("SELECT COUNT(*) FROM events WHERE event='recipient_revoked' AND link_id=? AND recipient='a@example.test'", [$l["id"]])->fetchColumn(), 1);
    // nothing is left to open (a revoked, b opened): the opening was released and the link ended
    eq([sql("SELECT status FROM links WHERE id=?", [$l["id"]])->fetchColumn(), (int) sql("SELECT max_uses FROM links WHERE id=?", [$l["id"]])->fetchColumn()], ["CONSUMED", 1]);
    rejects(fn() => SecureShare\revokeRecipient($l["id"], $a, ["email" => "b@example.test"]), 410);
    sql("DELETE FROM settings WHERE key LIKE 'outbox:%' OR key LIKE 'remind:%'");
});
test("links carry a private label that is validated and dropped with the link", function () use ($a) {
    [$t, $l] = newLink(["limit" => 1, "label" => "Contrat Dupont"]);
    eq(sql("SELECT label FROM links WHERE id=?", [$l["id"]])->fetchColumn(), "Contrat Dupont");
    rejects(fn() => newLink(["label" => str_repeat("x", 61)]), 400);
    rejects(fn() => newLink(["label" => "<b>x</b>"]), 400);
    eq(array_key_exists("label", SecureShare\adminLinks(1, "", "")["items"][0] ?? []), false);
    SecureShare\revoke($l["id"], $a);
    SecureShare\cleanup();
    eq(in_array(sql("SELECT label FROM links WHERE id=?", [$l["id"]])->fetchColumn(), ["", false], true), true);
});
test("administrators can limit the domains that invitations go to and add a signature", function () use ($a) {
    [$t, $l] = newLink(["limit" => 1]);
    ready($l);
    $url = rtrim(getenv("PUBLIC_URL") ?: "", "/") . "/s/" . $t . "#k=zz";
    $send = fn(string $to) => SecureShare\sendLinkMail($a, ["url" => $url, "to" => [$to], "lang" => "en"]);
    SecureShare\adminSettingsPut($a, ["mailDomainMode" => "allow", "mailDomains" => "Example.test, partner.example.org"]);
    eq(SecureShare\settings(true)["mailDomains"], "example.test\npartner.example.org");
    eq($send("x@example.test"), 1);
    eq($send("y@sub.example.test"), 1);
    rejects(fn() => $send("z@other.test"), 403);
    rejects(fn() => $send("z@notexample.test"), 403);
    SecureShare\adminSettingsPut($a, ["mailDomainMode" => "deny", "mailDomains" => "example.test"]);
    rejects(fn() => $send("x@example.test"), 403);
    eq($send("z@other.test"), 1);
    rejects(fn() => SecureShare\adminSettingsPut($a, ["mailDomainMode" => "allow", "mailDomains" => ""]), 400);
    rejects(fn() => SecureShare\adminSettingsPut($a, ["mailDomains" => "not a domain!"]), 400);
    rejects(fn() => SecureShare\adminSettingsPut($a, ["mailDomainMode" => "bogus"]), 400);
    SecureShare\adminSettingsPut($a, ["mailDomainMode" => "off", "mailSignature" => "Équipe IT\nExample Corp"]);
    rejects(fn() => SecureShare\adminSettingsPut($a, ["mailSignature" => "<b>x</b>"]), 400);
    [$subject, $html] = SecureShare\linkInvitationMail(sql("SELECT * FROM links WHERE id=?", [$l["id"]])->fetch(), "alice@example.test", "", "en", "/s/x");
    eq(str_contains($html, "Équipe IT") && str_contains($html, "Example Corp"), true);
    SecureShare\adminSettingsPut($a, ["mailDomainMode" => "off", "mailDomains" => "", "mailSignature" => ""]);
    sql("DELETE FROM settings WHERE key LIKE 'outbox:%' OR key LIKE 'remind:%'");
});
test("per-user preferences: defaults, validation, notification filter and weekly digest opt-out", function () use ($a) {
    $lang = SecureShare\profilePrefs("alice")["lang"];
    $p = SecureShare\profilePrefs("alice");
    eq([$p["notifyOpened"], $p["digest"], $p["notifyReuse"], $p["expiry"], $p["uses"]], [true, true, false, null, null]);
    SecureShare\profilePut($a, ["notifyOpened" => false, "expiry" => 604800, "uses" => 3]);
    $p = SecureShare\profilePrefs("alice");
    eq([$p["notifyOpened"], $p["expiry"], $p["uses"], $p["lang"]], [false, 604800, 3, $lang]);
    rejects(fn() => SecureShare\profilePut($a, ["expiry" => 123]), 400);
    rejects(fn() => SecureShare\profilePut($a, ["uses" => 0]), 400);
    rejects(fn() => SecureShare\profilePut($a, ["digest" => "no"]), 400);
    rejects(fn() => SecureShare\profilePut($a, []), 400);
    eq([SecureShare\notifyWanted("retrieval_client_ack", "alice"), SecureShare\notifyWanted("expiry_warning", "alice"), SecureShare\notifyWanted("reuse_attempt", "alice")], [false, true, false]);
    SecureShare\profilePut($a, ["notifyReuse" => true, "expiry" => null, "uses" => null]);
    eq([SecureShare\notifyWanted("reuse_attempt", "alice"), SecureShare\profilePrefs("alice")["expiry"]], [true, null]);
    // weekly digest: nothing is queued for a user who opted out
    [$t, $l] = newLink(["limit" => 2]);
    ready($l);
    $name = "digest:2026-11-16:" . substr(hash("sha256", "alice"), 0, 16);
    sql("DELETE FROM jobs WHERE name LIKE 'digest:%'");
    SecureShare\profilePut($a, ["digest" => false]);
    SecureShare\sendLinkDigests(new DateTimeImmutable("2026-11-16 09:00", SecureShare\appZone()));
    eq((int) sql("SELECT COUNT(*) FROM jobs WHERE name=?", [$name])->fetchColumn(), 0);
    SecureShare\profilePut($a, ["digest" => true, "notifyOpened" => true, "notifyReuse" => false]);
    SecureShare\sendLinkDigests(new DateTimeImmutable("2026-11-16 09:00", SecureShare\appZone()));
    eq((int) sql("SELECT COUNT(*) FROM jobs WHERE name=?", [$name])->fetchColumn(), 1);
    sql("DELETE FROM jobs WHERE name LIKE 'digest:%'");
});
test("a used link opened again is recorded once a day and can notify its owner", function () use ($a) {
    [$t, $l] = newLink(["limit" => 1]);
    ready($l);
    SecureShare\reuseAttempt(link($t, false, true));
    eq((int) sql("SELECT COUNT(*) FROM events WHERE event='reuse_attempt' AND link_id=?", [$l["id"]])->fetchColumn(), 0);
    authorize(link($t), []);
    $before = (int) sql("SELECT COUNT(*) FROM jobs WHERE name LIKE 'notification:%'")->fetchColumn();
    SecureShare\reuseAttempt(link($t, false, true));
    SecureShare\reuseAttempt(link($t, false, true));
    eq((int) sql("SELECT COUNT(*) FROM events WHERE event='reuse_attempt' AND link_id=?", [$l["id"]])->fetchColumn(), 1);
    eq((int) sql("SELECT COUNT(*) FROM jobs WHERE name LIKE 'notification:%'")->fetchColumn(), $before + 1);
    // an unopened personal link is not a reuse, even if the shared pool is spent; an opened one is
    [$t2, $l2] = newLink(["limit" => 1]);
    ready($l2);
    $row = sql("SELECT * FROM links WHERE id=?", [$l2["id"]])->fetch();
    $row["used"] = $row["max_uses"];
    SecureShare\reuseAttempt($row + ["tok_hash" => "x", "tok_used" => 0]);
    eq((int) sql("SELECT COUNT(*) FROM events WHERE event='reuse_attempt' AND link_id=?", [$l2["id"]])->fetchColumn(), 0);
    SecureShare\reuseAttempt($row + ["tok_hash" => "x", "tok_used" => 1]);
    eq((int) sql("SELECT COUNT(*) FROM events WHERE event='reuse_attempt' AND link_id=?", [$l2["id"]])->fetchColumn(), 1);
    [$sn, $hn] = SecureShare\notificationMail("reuse_attempt", "fr");
    eq(str_contains($sn, "Tentative d’ouverture"), true);
});
test("the admin overview reports adoption over the last 30 days", function () use ($a) {
    $ad = SecureShare\adminOverview($a)["adoption"];
    eq(array_keys($ad), ["activeUsers", "created", "openedPct", "medianHours"]);
    eq($ad["created"] >= 1 && $ad["activeUsers"] >= 1, true);
    eq($ad["openedPct"] >= 0 && $ad["openedPct"] <= 100, true);
});
test("SIEM export settings are validated, the secret is sealed and events are formatted", function () use ($a) {
    $bad = fn(array $b) => rejects(fn() => SecureShare\adminSettingsPut($a, $b), 400);
    $bad(["siemMode" => "bogus"]);
    $bad(["siemMode" => "webhook", "siemTarget" => "http://192.0.2.10/hook"]);
    $bad(["siemMode" => "webhook", "siemTarget" => "https://user:pw@192.0.2.10/hook"]);
    $bad(["siemMode" => "webhook", "siemTarget" => "https://127.0.0.1/hook"]);
    $bad(["siemMode" => "syslog-tcp", "siemTarget" => "192.0.2.10"]);
    $bad(["siemMode" => "syslog-udp", "siemTarget" => "169.254.169.254:514"]);
    $max = (int) sql("SELECT COALESCE(MAX(rowid),0) FROM events")->fetchColumn();
    SecureShare\adminSettingsPut($a, ["siemMode" => "webhook", "siemTarget" => "https://192.0.2.10/hook", "siemSecret" => "s3cret-token"]);
    $v = SecureShare\adminSettingsGet()["values"];
    eq([$v["siemMode"], $v["siemTarget"], $v["siemSecret"]], ["webhook", "https://192.0.2.10/hook", true]);
    eq(str_contains((string) sql("SELECT value FROM settings WHERE key='app'")->fetchColumn(), "s3cret-token"), false);
    eq(SecureShare\openBox(SecureShare\settings(true)["siemSecret"]), "s3cret-token");
    eq((int) sql("SELECT value FROM settings WHERE key='siem:cursor'")->fetchColumn() >= $max, true);
    $ev = SecureShare\siemEvents([["id" => "e1", "at" => 0, "event" => "link_created", "link_id" => "l1", "email" => "alice@example.test", "kind" => "secret", "bytes" => 5, "chain" => "c"]]);
    eq($ev[0]["time"], "1970-01-01T00:00:00Z");
    [$body, $headers] = SecureShare\siemWebhookRequest($ev, "SecureShare", "k");
    eq(in_array("X-SecureShare-Signature: sha256=" . hash_hmac("sha256", $body, "k"), $headers, true), true);
    eq(json_decode($body, true)["events"][0]["event"], "link_created");
    $line = SecureShare\siemSyslogLines($ev, "host1")[0];
    eq(str_starts_with($line, "<134>1 1970-01-01T00:00:00Z host1 secureshare - link_created - {"), true);
    eq(str_contains($line, "\n"), false);
    SecureShare\adminSettingsPut($a, ["siemMode" => "off", "siemSecretClear" => true]);
    eq(SecureShare\adminSettingsGet()["values"]["siemSecret"], false);
    eq(SecureShare\siemFlush()["sent"], 0);
});
test("expiring unused links warn their creator once", function () {
    [$t, $l] = newLink();
    sql("UPDATE links SET status='ACTIVE',created=?,expires=? WHERE id=?", [time() - 86400, time() + 3000, $l["id"]]);
    $before = (int) sql("SELECT COUNT(*) FROM jobs WHERE name LIKE 'notification:%'")->fetchColumn();
    SecureShare\warnExpiring();
    SecureShare\warnExpiring();
    eq((int) sql("SELECT COUNT(*) FROM events WHERE event='expiry_warning' AND link_id=?", [$l["id"]])->fetchColumn(), 1);
    eq((int) sql("SELECT COUNT(*) FROM jobs WHERE name LIKE 'notification:%'")->fetchColumn(), $before + 1);
});
test("notification e-mails are escaped and carry sign-in buttons", function () {
    $html = SecureShare\mailLayout("<b>Titre</b>", ["Ligne <script>x</script>"], [["Se connecter", "/signin", true]], "note");
    eq(str_contains($html, "<script>"), false);
    eq(str_contains($html, "&lt;script&gt;"), true);
    eq(str_contains($html, 'href="http://localhost/signin"'), true);
    eq(str_contains($html, SecureShare\settings()["mailFromName"]), true);
});

test("links remember the creator language and notifications use it", function () use ($a) {
    $body = fn(array $extra) => array_replace([
        "kind" => "secret",
        "token" => token(),
        "crypto" => ["v" => 1, "salt" => base64_encode(random_bytes(16)), "password" => false],
        "limit" => 1,
        "expiresIn" => 86400,
    ], $extra);
    $en = $body(["lang" => "en"]);
    create($en, $a);
    eq(link($en["token"])["lang"], "en");
    [$t2, $l2] = newLink();
    eq($l2["lang"], "fr");
    $bad = $body(["lang" => "de"]);
    create($bad, $a);
    eq(link($bad["token"])["lang"], "fr");
    [$sFr, $hFr] = SecureShare\notificationMail("deposit_complete", "fr");
    [$sEn, $hEn] = SecureShare\notificationMail("deposit_complete", "en");
    eq(str_contains($sFr, "Vous avez reçu des fichiers"), true);
    eq(str_contains($hFr, "Récupérer mes fichiers"), true);
    eq(str_contains($hFr, '<html lang="fr">'), true);
    eq(str_contains($sEn, "You received files"), true);
    eq(str_contains($hEn, "Get my files"), true);
    eq(str_contains($hEn, "Récupérer"), false);
    eq(str_contains($hEn, '<html lang="en">'), true);
    [$s3, $h3] = SecureShare\notificationMail("expiry_warning", "en");
    eq(str_contains($h3, "Extend my link"), true);
    [$s4, $h4] = SecureShare\notificationMail("retrieval_client_ack", "xx");
    eq(str_contains($h4, '<html lang="fr">'), true);
});
test("profile language is stored per user and validated", function () use ($a, $b) {
    eq(SecureShare\profileGet($a)["lang"], null);
    SecureShare\profilePut($a, ["lang" => "en"]);
    eq(SecureShare\profileGet($a)["lang"], "en");
    eq(SecureShare\profileGet($b)["lang"], null);
    rejects(fn() => SecureShare\profilePut($a, ["lang" => "xx"]), 400);
});

test("admin users, event filters, csv and link timelines", function () use ($a, $b) {
    [$t, $l] = newLink();
    $users = SecureShare\adminUsers();
    eq(count($users) >= 1, true);
    eq(count(SecureShare\linkTimeline($l["id"], $a)) >= 1, true);
    rejects(fn() => SecureShare\linkTimeline($l["id"], $b), 404);
    rejects(fn() => SecureShare\linkTimeline(str_repeat("0", 32), null), 404);
    eq(count(SecureShare\linkTimeline($l["id"], null)) >= 1, true);
    $ev = SecureShare\adminEvents(1, "", "link_created");
    eq(count($ev["items"]) >= 1, true);
    foreach ($ev["items"] as $r) {
        eq($r["event"], "link_created");
    }
    eq(count(SecureShare\adminEvents(1, "no-such-%_user", "")["items"]), 0);
    eq(SecureShare\csvCell("=1+1"), "\"'=1+1\"");
    eq(SecureShare\csvCell('a"b'), '"a""b"');
    $csv = SecureShare\adminEventsCsv("", "");
    eq(str_starts_with($csv, "at,event,reference,email,kind,bytes\r\n"), true);
});

test("password links verify the proof, lock after 10 failures and notify", function () use ($a) {
    $t = token();
    $proofValue = base64_encode(random_bytes(32));
    create(["kind" => "secret", "token" => $t, "limit" => 1, "expiresIn" => 3600, "proof" => $proofValue,
        "crypto" => ["v" => 1, "salt" => base64_encode(random_bytes(16)), "password" => true]], $a);
    $l = link($t);
    eq(SecureShare\proof($l, $proofValue), null);
    rejects(fn() => SecureShare\proof($l, base64_encode(random_bytes(32))), 403);
    rejects(fn() => SecureShare\proof($l, null), 403);
    for ($i = 0; $i < 8; $i++) {
        rejects(fn() => SecureShare\proof($l, "x" . $i), 403);
    }
    rejects(fn() => SecureShare\proof($l, $proofValue), 429);
    eq((int) sql("SELECT COUNT(*) FROM events WHERE event='link_locked' AND link_id=?", [$l["id"]])->fetchColumn(), 1);
    rejects(fn() => create(["kind" => "secret", "token" => token(), "limit" => 1, "expiresIn" => 3600,
        "crypto" => ["v" => 1, "salt" => base64_encode(random_bytes(16)), "password" => true]], $a), 400);
});
test("expiry values are validated and expired links are unavailable", function () use ($a) {
    foreach ([300, 3600, 86400, 259200, 604800] as $ttl) {
        $t = token();
        create(["kind" => "secret", "token" => $t, "limit" => 1, "expiresIn" => $ttl,
            "crypto" => ["v" => 1, "salt" => base64_encode(random_bytes(16)), "password" => false]], $a);
        $l = link($t);
        eq(abs($l["expires"] - (time() + $ttl)) <= 3, true);
        SecureShare\available($l);
    }
    foreach ([0, 1, 12345, 31536000, "3600", null] as $bad) {
        if ($bad === null) { continue; }
        rejects(fn() => create(["kind" => "secret", "token" => token(), "limit" => 1, "expiresIn" => $bad,
            "crypto" => ["v" => 1, "salt" => base64_encode(random_bytes(16)), "password" => false]], $a), 400);
    }
    [$t, $l] = newLink();
    sql("UPDATE links SET expires=? WHERE id=?", [time() - 1, $l["id"]]);
    rejects(fn() => SecureShare\available(link($t)), 410);
});
test("read-only mode, revoke-all, history cap and audit chain", function () use ($a) {
    SecureShare\adminSettingsPut($a, ["readOnly" => true]);
    rejects(fn() => create(["kind" => "secret", "token" => token(), "limit" => 1, "expiresIn" => 3600,
        "crypto" => ["v" => 1, "salt" => base64_encode(random_bytes(16)), "password" => false]], $a), 503);
    SecureShare\adminSettingsPut($a, ["readOnly" => false]);
    [$t1, $l1] = newLink();
    [$t2, $l2] = newLink();
    eq(SecureShare\adminRevokeAll($a) >= 2, true);
    eq(link($t1)["status"], "REVOKED");
    for ($i = 0; $i < 14; $i++) {
        SecureShare\event("expired", $l1);
    }
    eq(count(SecureShare\history($a)), 10);
    $v = SecureShare\auditVerify();
    eq($v["ok"], true);
    eq($v["checked"] > 10, true);
    $id = sql("SELECT id FROM events WHERE chain<>'' ORDER BY rowid LIMIT 1 OFFSET 5")->fetchColumn();
    $old = sql("SELECT email FROM events WHERE id=?", [$id])->fetchColumn();
    sql("UPDATE events SET email='tampered' WHERE id=?", [$id]);
    eq(SecureShare\auditVerify()["ok"], false);
    sql("UPDATE events SET email=? WHERE id=?", [$old, $id]);
    eq(SecureShare\auditVerify()["ok"], true);
    $n = SecureShare\securityWatch();
    eq(is_array($n), true);
});

test("e-mailing a link: strict validation, ownership, FR/EN invitation templates", function () use ($a, $b) {
    [$t, $l] = newLink();
    $base = rtrim(getenv("PUBLIC_URL") ?: "", "/");
    $url = $base . "/s/" . $t . "#k=abc_DEF-123";
    $ok = ["url" => $url, "to" => ["bob@example.test"], "message" => "Hello", "lang" => "en"];
    eq(SecureShare\sendLinkMail($a, $ok), 1);
    $box = sql("SELECT key,value FROM settings WHERE key LIKE 'outbox:%' ORDER BY updated DESC,rowid DESC LIMIT 1")->fetch();
    eq(str_contains($box["value"], "abc_DEF"), false);
    eq(str_contains((string) SecureShare\openBox($box["value"]), "abc_DEF-123"), true);
    SecureShare\sendOutbox();
    $left = sql("SELECT value FROM settings WHERE key=?", [$box["key"]])->fetchColumn();
    eq(json_decode((string) SecureShare\openBox($left), true)["tries"], 1);
    $p = json_decode((string) SecureShare\openBox($left), true);
    $p["tries"] = 4;
    $p["next"] = 0;
    sql("UPDATE settings SET value=? WHERE key=?", [SecureShare\sealBox(json_encode($p)), $box["key"]]);
    SecureShare\sendOutbox();
    eq((int) sql("SELECT COUNT(*) FROM settings WHERE key=?", [$box["key"]])->fetchColumn(), 0);
    eq((int) sql("SELECT COUNT(*) FROM events WHERE event='link_email_failed'")->fetchColumn() >= 1, true);
    eq(SecureShare\openBox("garbage"), null);
    rejects(fn() => SecureShare\sendLinkMail($a, ["to" => []] + $ok), 400);
    rejects(fn() => SecureShare\sendLinkMail($a, ["to" => ["not-an-email"]] + $ok), 400);
    rejects(fn() => SecureShare\sendLinkMail($a, ["to" => array_fill(0, 6, "a@example.test")] + $ok), 400);
    rejects(fn() => SecureShare\sendLinkMail($a, ["url" => "https://evil.example/s/" . $t] + $ok), 400);
    rejects(fn() => SecureShare\sendLinkMail($a, ["url" => $base . "/d/" . $t] + $ok), 400);
    rejects(fn() => SecureShare\sendLinkMail($a, ["message" => str_repeat("x", 501)] + $ok), 400);
    rejects(fn() => SecureShare\sendLinkMail($a, ["message" => "<b>x</b>"] + $ok), 400);
    rejects(fn() => SecureShare\sendLinkMail($b, $ok), 404);
    [$sEn, $hEn] = SecureShare\linkInvitationMail($l, "alice@example.test", "Hi <team>", "en", "/s/" . $t . "#k=1");
    [$sFr, $hFr] = SecureShare\linkInvitationMail($l, "alice@example.test", "", "fr", "/s/" . $t . "#k=1");
    eq(str_contains($sEn, "shared a secure link"), true);
    eq(str_contains($hEn, "Open the secure link"), true);
    eq(str_contains($hEn, "Hi &lt;team&gt;"), true);
    eq(str_contains($sFr, "a partagé un lien sécurisé"), true);
    eq(str_contains($hFr, "Ouvrir le lien sécurisé"), true);
    eq(str_contains($hFr, "Open the"), false);
    eq(str_contains($hFr, "#k=1"), true);
});
test("admin can block, unblock and delete users; admins cannot target themselves", function () use ($a, $b) {
    [$t, $l] = newLink();
    $bobLink = SecureShare\id();
    $adminId = "admin-1";
    $admin = ["id" => $adminId, "email" => "admin@example.test"];
    create(["kind" => "secret", "token" => token(), "limit" => 1, "expiresIn" => 3600,
        "crypto" => ["v" => 1, "salt" => base64_encode(random_bytes(16)), "password" => false]], $b);
    eq(SecureShare\userBlocked("bob"), false);
    rejects(fn() => SecureShare\adminUserBlock("admin-1", true, $admin), 400);
    rejects(fn() => SecureShare\adminUserBlock("ghost-user", true, $admin), 404);
    rejects(fn() => SecureShare\adminUserBlock("bad owner!", true, $admin), 400);
    eq(SecureShare\adminUserBlock("bob", true, $admin) >= 1, true);
    eq(SecureShare\userBlocked("bob"), true);
    $row = array_values(array_filter(SecureShare\adminUsers(), fn($u) => $u["owner"] === "bob"))[0];
    eq((int) $row["blocked"], 1);
    eq((int) sql("SELECT COUNT(*) FROM links WHERE owner='bob' AND status IN ('ACTIVE','UPLOADING')")->fetchColumn(), 0);
    SecureShare\adminUserBlock("bob", false, $admin);
    eq(SecureShare\userBlocked("bob"), false);
    create(["kind" => "secret", "token" => token(), "limit" => 1, "expiresIn" => 3600,
        "crypto" => ["v" => 1, "salt" => base64_encode(random_bytes(16)), "password" => false]], $b);
    SecureShare\adminUserRevokeAll("bob", $admin);
    SecureShare\cleanup();
    eq(SecureShare\adminUserPurge("bob") >= 1, true);
    eq((int) sql("SELECT COUNT(*) FROM links WHERE owner='bob'")->fetchColumn(), 0);
    eq(SecureShare\auditVerify()["ok"], true);
});

test("SVG logos are accepted only when free of active content", function () use ($a) {
    $svg = fn(string $inner, string $attr = "") => "data:image/svg+xml;base64," . base64_encode('<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"' . $attr . '>' . $inner . '</svg>');
    SecureShare\logoCheck($svg('<path d="M0 0h10v10z" fill="#0475bb"/><style>.a{fill:#fff}</style>'));
    SecureShare\logoCheck($svg('<defs><linearGradient id="g"><stop offset="0" stop-color="#000"/></linearGradient></defs><rect width="5" height="5" fill="url(#g)"/>'));
    foreach ([
        ['<script>alert(1)</script>', ''],
        ['<path d="M0 0"/>', ' onload="alert(1)"'],
        ['<foreignObject><div/></foreignObject>', ''],
        ['<image href="https://evil.example/x.png"/>', ''],
        ['<use href="https://evil.example/x.svg#a"/>', ''],
        ['<rect width="5" height="5" style="fill:url(https://evil.example/x)"/>', ''],
        ['<style>@import url(https://evil.example/a.css);</style>', ''],
        ['<a href="javascript:alert(1)"><rect/></a>', ''],
    ] as [$inner, $attr]) {
        rejects(fn() => SecureShare\logoCheck($svg($inner, $attr)), 400);
    }
    rejects(fn() => SecureShare\logoCheck("data:image/svg+xml;base64," . base64_encode('<!DOCTYPE svg [<!ENTITY x "y">]><svg xmlns="http://www.w3.org/2000/svg">&x;</svg>')), 400);
    rejects(fn() => SecureShare\logoCheck("data:image/svg+xml;base64," . base64_encode('<html xmlns="http://www.w3.org/1999/xhtml"/>')), 400);
    SecureShare\adminSettingsPut($a, ["logo" => $svg('<path d="M0 0h10v10z"/>')]);
    eq(SecureShare\settings(true)["logo"] !== "", true);
    SecureShare\adminSettingsPut($a, ["logo" => ""]);
});

test("Spanish and Slovak are supported by links, profiles and e-mail templates", function () use ($a, $b) {
    eq(SecureShare\normLang("es"), "es");
    eq(SecureShare\normLang("sk"), "sk");
    eq(SecureShare\normLang("de"), "fr");
    SecureShare\profilePut($b, ["lang" => "sk"]);
    eq(SecureShare\profileGet($b)["lang"], "sk");
    SecureShare\profilePut($b, ["lang" => "es"]);
    eq(SecureShare\profileGet($b)["lang"], "es");
    $t = token();
    create(["kind" => "secret", "token" => $t, "limit" => 1, "expiresIn" => 3600, "lang" => "sk",
        "crypto" => ["v" => 1, "salt" => base64_encode(random_bytes(16)), "password" => false]], $a);
    $l = link($t);
    eq($l["lang"], "sk");
    foreach (["deposit_complete", "retrieval_client_ack", "expiry_warning", "link_locked"] as $ev) {
        foreach (["es", "sk"] as $lg) {
            [$s, $h] = SecureShare\notificationMail($ev, $lg);
            eq(str_contains($h, '<html lang="' . $lg . '">'), true);
            eq(str_contains($h, "Se connecter") || str_contains($h, "Sign in"), false);
        }
    }
    [$s, $h] = SecureShare\notificationMail("deposit_complete", "es");
    eq(str_contains($s, "Ha recibido archivos"), true);
    [$s, $h] = SecureShare\notificationMail("deposit_complete", "sk");
    eq(str_contains($h, "Získať moje súbory"), true);
    [$s, $h] = SecureShare\linkInvitationMail($l, "alice@example.test", "Hola", "es", "/s/" . $t . "#k=1");
    eq(str_contains($s, "ha compartido un enlace seguro"), true);
    eq(str_contains($h, "Abrir el enlace seguro"), true);
    [$s, $h] = SecureShare\linkInvitationMail($l, "alice@example.test", "", "sk", "/s/" . $t . "#k=1");
    eq(str_contains($s, "zdieľa zabezpečený odkaz"), true);
    eq(str_contains($h, "Otvoriť zabezpečený odkaz"), true);
    $d = $l;
    $d["kind"] = "deposit";
    [$s, $h] = SecureShare\linkInvitationMail($d, "alice@example.test", "", "sk", "/d/" . $t);
    eq(str_contains($h, "Odoslať moje súbory"), true);
    $o = SecureShare\adminOverview(["id" => "x", "email" => "x@example.test"]);
    eq(count($o["daily"]), 14);
});

test("deposit notifications deep-link to the recovery page; received deposits are no longer open to guests", function () use ($a, $b) {
    $rt = token();
    $dep = token();
    $pair = SecureShare\create(["kind" => "deposit", "token" => $dep, "limit" => 1, "expiresIn" => 3600, "recoveryToken" => $rt,
        "crypto" => ["v" => 1, "salt" => base64_encode(random_bytes(16)), "password" => false,
            "publicKey" => ["kty" => "RSA", "n" => str_repeat("A", 512), "e" => "AQAB"]]], $a);
    $row = sql("SELECT value FROM settings WHERE key=?", ["rt:" . $pair["id"]])->fetchColumn();
    eq(str_contains((string) $row, $rt), false);
    eq(SecureShare\recoveryPath($pair["id"]), "/r/" . $rt);
    eq(SecureShare\recoveryPath(str_repeat("0", 32)), null);
    [$s, $h] = SecureShare\notificationMail("deposit_complete", "fr", "/r/" . $rt);
    eq(str_contains($h, rawurlencode("/r/" . $rt)), true);
    eq(substr_count($h, 'class="btn"'), 1);
    [$s, $h] = SecureShare\notificationMail("deposit_complete", "fr", "/evil/path");
    eq(str_contains($h, rawurlencode("/app")), true);
    eq(str_contains($h, "evil"), false);
});

test("long expiries, copy/reminder queueing, per-user quota and APP_KEY rotation", function () use ($a, $b) {
    foreach ([1209600, 2592000] as $ttl) {
        $tok = token();
        create(["kind" => "secret", "token" => $tok, "limit" => 1, "expiresIn" => $ttl,
            "crypto" => ["v" => 1, "salt" => base64_encode(random_bytes(16)), "password" => false]], $a);
        eq(abs(link($tok)["expires"] - (time() + $ttl)) <= 3, true);
    }
    [$t, $l] = newLink(["expiresIn" => 2592000]);
    $base = rtrim(getenv("PUBLIC_URL") ?: "", "/");
    $before = (int) sql("SELECT COUNT(*) FROM settings WHERE key LIKE 'outbox:%' OR key LIKE 'remind:%'")->fetchColumn();
    eq(SecureShare\sendLinkMail($a, ["url" => $base . "/s/" . $t . "#k=zz", "to" => ["x@example.test"], "copy" => true, "remind" => true, "lang" => "es"]), 2);
    eq((int) sql("SELECT COUNT(*) FROM settings WHERE key LIKE 'outbox:%' OR key LIKE 'remind:%'")->fetchColumn(), $before + 3);
    $r = sql("SELECT key,value FROM settings WHERE key LIKE 'remind:%' ORDER BY updated DESC,rowid DESC LIMIT 1")->fetch();
    $p = json_decode((string) SecureShare\openBox($r["value"]), true);
    eq($p["to"], ["x@example.test"]);
    eq(str_starts_with($p["subject"], "Recordatorio: "), true);
    SecureShare\sendOutbox();
    eq((int) sql("SELECT COUNT(*) FROM settings WHERE key=?", [$r["key"]])->fetchColumn(), 1);
    sql("UPDATE link_tokens SET used=1 WHERE token_hash=?", [$p["tok"]]);
    sql("UPDATE settings SET key=? WHERE key=?", ["remind:" . sprintf("%010d", time() - 5) . ":x", $r["key"]]);
    SecureShare\sendOutbox();
    eq((int) sql("SELECT COUNT(*) FROM settings WHERE key LIKE 'remind:%'")->fetchColumn(), 0);
    // per-user quota
    SecureShare\adminSettingsPut($a, ["userQuotaMB" => 1]);
    [$t2, $l2] = newLink();
    rejects(fn() => SecureShare\reserve($l2, ["manifest" => base64_encode(random_bytes(64)), "files" => [["id" => bin2hex(random_bytes(16)), "bytes" => 2 * 1048576, "chunks" => 2]]]), 413);
    SecureShare\adminSettingsPut($a, ["userQuotaMB" => 0]);
    $row = array_values(array_filter(SecureShare\adminUsers(), fn($u) => $u["owner"] === "alice"))[0];
    eq(is_int($row["bytes"]), true);
    // key rotation
    $old = SecureShare\secret("APP_KEY");
    $new = bin2hex(random_bytes(32));
    $box = SecureShare\sealBox("payload-xyz");
    sql("INSERT INTO settings(key,value,updated) VALUES('outbox:rot',?,?)", [$box, time()]);
    $app = json_decode((string) sql("SELECT value FROM settings WHERE key='app'")->fetchColumn(), true) ?: [];
    $app["siemSecret"] = SecureShare\sealBox("tok-rot");
    sql("INSERT INTO settings(key,value,updated) VALUES('app',?,?) ON CONFLICT(key) DO UPDATE SET value=excluded.value", [json_encode($app), time()]);
    $res = SecureShare\rotateKey($old, $new);
    eq(SecureShare\openBox(json_decode((string) sql("SELECT value FROM settings WHERE key='app'")->fetchColumn(), true)["siemSecret"], $new), "tok-rot");
    eq($res["resealed"] >= 1, true);
    eq($res["unreadable"], 0);
    $moved = sql("SELECT value FROM settings WHERE key='outbox:rot'")->fetchColumn();
    eq(SecureShare\openBox($moved, $new), "payload-xyz");
    eq(SecureShare\openBox($moved, $old), null);
    eq(SecureShare\auditVerify($new)["ok"], true);
    eq(SecureShare\auditVerify($old)["ok"], false);
    rejects(fn() => SecureShare\rotateKey($old, $new), 409);
    SecureShare\rotateKey($new, $old);
    eq(SecureShare\auditVerify()["ok"], true);
    eq(SecureShare\openBox(json_decode((string) sql("SELECT value FROM settings WHERE key='app'")->fetchColumn(), true)["siemSecret"], $old), "tok-rot");
    unset($app["siemSecret"]);
    sql("UPDATE settings SET value=? WHERE key='app'", [json_encode($app)]);
    SecureShare\settings(true);
    sql("DELETE FROM settings WHERE key='outbox:rot'");
});

test("openings can be added to a live link, by its owner, within the global maximum", function () use ($a, $b) {
    [$t, $l] = newLink(["limit" => 1]);
    ready($l);
    eq(SecureShare\addUses($l["id"], $a, ["add" => 2]), 3);
    eq((int) sql("SELECT max_uses FROM links WHERE id=?", [$l["id"]])->fetchColumn(), 3);
    rejects(fn() => SecureShare\addUses($l["id"], $b, ["add" => 1]), 404);
    rejects(fn() => SecureShare\addUses($l["id"], $a, ["add" => 0]), 400);
    rejects(fn() => SecureShare\addUses($l["id"], $a, ["add" => 26]), 400);
    rejects(fn() => SecureShare\addUses($l["id"], $a, ["add" => "2"]), 400);
    eq(SecureShare\addUses($l["id"], $a, ["add" => 25]), 28);
    eq(sql("SELECT COUNT(*) FROM events WHERE link_id=? AND event='uses_added'", [$l["id"]])->fetchColumn() >= 2, true);
});
test("an interrupted upload reports the chunks already stored and accepts the same chunk again", function () use ($a) {
    [$t, $l] = newLink();
    $f = bin2hex(random_bytes(16));
    $u = reserve($l, ["manifest" => base64_encode(random_bytes(64)), "files" => [["id" => $f, "bytes" => 3 * 1048592, "chunks" => 3]]]);
    chunk($u["uploadToken"], $f, 0, str_repeat("c", 1048592));
    chunk($u["uploadToken"], $f, 2, str_repeat("d", 1048592));
    eq(json_decode(json_encode(SecureShare\uploadStatus($u["uploadToken"])), true), ["files" => [$f => [0, 2]]]);
    chunk($u["uploadToken"], $f, 0, str_repeat("c", 1048592));
    chunk($u["uploadToken"], $f, 1, str_repeat("e", 1048592));
    eq(SecureShare\uploadStatus($u["uploadToken"])["files"]->$f, [0, 1, 2]);
    rejects(fn() => SecureShare\uploadStatus(token()), 410);
    complete($u["uploadToken"]);
    rejects(fn() => SecureShare\uploadStatus($u["uploadToken"]), 410);
});
test("deposit templates: save, update by name, cap of 20, owner-only deletion", function () use ($a, $b) {
    sql("DELETE FROM templates");
    $id = SecureShare\saveTemplate($a, ["name" => "IDs", "title" => "Identity", "instructions" => "Upload both sides"])["id"];
    eq(SecureShare\saveTemplate($a, ["name" => "IDs", "title" => "Identity 2", "instructions" => ""])["id"], $id);
    $list = SecureShare\templates($a);
    eq(count($list), 1);
    eq($list[0]["title"], "Identity 2");
    eq(SecureShare\templates($b), []);
    rejects(fn() => SecureShare\saveTemplate($a, ["name" => "", "title" => "x"]), 400);
    rejects(fn() => SecureShare\saveTemplate($a, ["name" => str_repeat("n", 61)]), 400);
    rejects(fn() => SecureShare\saveTemplate($a, ["name" => "x", "title" => ["array"]]), 400);
    for ($i = 2; $i <= 20; $i++) {
        SecureShare\saveTemplate($a, ["name" => "T" . $i]);
    }
    rejects(fn() => SecureShare\saveTemplate($a, ["name" => "one too many"]), 400);
    rejects(fn() => SecureShare\deleteTemplate($id, $b), 404);
    SecureShare\deleteTemplate($id, $a);
    eq(count(SecureShare\templates($a)), 19);
    sql("DELETE FROM templates");
});
test("the mailbox that opened a link shows in the owner's timeline only, and is dropped once the link ends", function () use ($a) {
    [$t, $l] = newLink(["limit" => 2]);
    ready($l);
    SecureShare\event("retrieval_authorized", $l + ["recipient" => "bob@example.test"]);
    $own = SecureShare\linkTimeline($l["id"], $a);
    eq(in_array("bob@example.test", array_column($own, "recipient"), true), true);
    eq(array_unique(array_column(SecureShare\linkTimeline($l["id"], null), "recipient")), [""]);
    SecureShare\revoke($l["id"], $a);
    // Newest link of the owner: the archive cap (10 per user, ties broken by random ids) must not purge it here.
    sql("UPDATE links SET created=? WHERE id=?", [time() + 3600, $l["id"]]);
    SecureShare\cleanup();
    eq(array_unique(array_column(SecureShare\linkTimeline($l["id"], $a), "recipient")), [""]);
});
test("weekly digest lists a user's open links; sent on Mondays only; none without links", function () use ($a, $b) {
    sql("UPDATE links SET status='REVOKED' WHERE owner='alice'");
    eq(SecureShare\linkDigestFor("alice"), null);
    [$t, $l] = newLink(["limit" => 3]);
    ready($l);
    $d = SecureShare\linkDigestFor("alice");
    eq($d["email"], "alice@example.test");
    eq(str_contains($d["subject"], "(1)"), true);
    eq(str_contains($d["html"], substr($l["id"], 0, 8)), true);
    eq(str_contains($d["html"], "0/3"), true);
    eq(SecureShare\linkDigestFor("nobody"), null);
    sql("DELETE FROM jobs WHERE name LIKE 'digest:%'");
    SecureShare\sendLinkDigests(new DateTimeImmutable("2026-11-19 09:00", SecureShare\appZone()));
    eq((int) sql("SELECT COUNT(*) FROM jobs WHERE name LIKE 'digest:%'")->fetchColumn(), 0);
    SecureShare\sendLinkDigests(new DateTimeImmutable("2026-11-16 07:00", SecureShare\appZone()));
    eq((int) sql("SELECT COUNT(*) FROM jobs WHERE name LIKE 'digest:%'")->fetchColumn(), 0);
    SecureShare\sendLinkDigests(new DateTimeImmutable("2026-11-16 09:00", SecureShare\appZone()));
    eq((int) sql("SELECT COUNT(*) FROM jobs WHERE name LIKE 'digest:2026-11-16:%'")->fetchColumn() >= 1, true);
    sql("DELETE FROM jobs WHERE name LIKE 'digest:%'");
});
test("mail watch alerts tech support when invitations give up or notifications pile up", function () use ($a) {
    sql("DELETE FROM jobs WHERE name LIKE 'anomaly:mail:%'");
    $before = SecureShare\mailWatch();
    SecureShare\event("link_email_failed", ["id" => null, "email" => ""]);
    $after = SecureShare\mailWatch();
    eq($after["gaveUp"], $before["gaveUp"] + 1);
    eq((int) sql("SELECT COUNT(*) FROM jobs WHERE name LIKE 'anomaly:mail:%'")->fetchColumn(), 1);
    sql("DELETE FROM jobs WHERE name LIKE 'anomaly:mail:%'");
});

echo "TOTAL $count PASSED\n";
