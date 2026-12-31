<?php
declare(strict_types=1);
namespace SecureShare;
use PDO;
const LANGS = ["fr", "en", "es", "sk"];
const TTLS = [300, 3600, 86400, 259200, 604800, 1209600, 2592000];
function normLang(mixed $l): string
{
    return in_array($l, LANGS, true) ? $l : "fr";
}
function boxKey(?string $key = null): string
{
    return hash_hmac("sha256", "outbox-v1", $key ?? secret("APP_KEY"), true);
}
function sealBox(string $plain, ?string $key = null): string
{
    $iv = random_bytes(12);
    $cipher = openssl_encrypt($plain, "aes-256-gcm", boxKey($key), OPENSSL_RAW_DATA, $iv, $tag);
    return base64_encode($iv . $tag . $cipher);
}
function openBox(string $box, ?string $key = null): ?string
{
    $raw = base64_decode($box, true);
    if ($raw === false || strlen($raw) < 29) {
        return null;
    }
    $plain = openssl_decrypt(substr($raw, 28), "aes-256-gcm", boxKey($key), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
    return $plain === false ? null : $plain;
}
function appZone(): \DateTimeZone
{
    try {
        return new \DateTimeZone(env("APP_TIMEZONE", "UTC"));
    } catch (\Throwable) {
        return new \DateTimeZone("UTC");
    }
}
function env(string $key, string $default = ""): string
{
    return (string) (getenv($key) ?: $default);
}
function root(): string
{
    return env("DATA_DIR", "/data");
}
function secret(string $key): string
{
    $file = env($key . "_FILE");
    if (!$file || !is_readable($file)) {
        throw new \RuntimeException("Secret unavailable");
    }
    return trim((string) file_get_contents($file));
}
function id(): string
{
    return bin2hex(random_bytes(16));
}
function token(): string
{
    return rtrim(strtr(base64_encode(random_bytes(32)), "+/", "-_"), "=");
}
class ApiError extends \RuntimeException
{
    function __construct(public int $status, public string $reason)
    {
        parent::__construct($reason);
    }
}
function check(
    bool $ok,
    int $status = 400,
    string $reason = "invalid_request",
): void {
    if (!$ok) {
        throw new ApiError($status, $reason);
    }
}
function hashToken(string $token): string
{
    check((bool) preg_match('/^[\w-]{43}$/D', $token), 404, "not_found");
    return hash("sha256", $token);
}
function db(): PDO
{
    static $db = null;
    if ($db) {
        return $db;
    }
    if (!is_dir(root())) {
        mkdir(root(), 0700, true);
    }
    $new = !is_file(root() . "/share.sqlite");
    $db = new PDO("sqlite:" . root() . "/share.sqlite", null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $db->exec(
        "PRAGMA foreign_keys=ON;PRAGMA busy_timeout=5000;PRAGMA synchronous=FULL;PRAGMA cache_size=-16384;PRAGMA temp_store=MEMORY;PRAGMA mmap_size=134217728;PRAGMA journal_size_limit=67108864;PRAGMA secure_delete=ON;PRAGMA trusted_schema=OFF;",
    );
    if ($new) {
        $db->exec("PRAGMA auto_vacuum=INCREMENTAL");
    }
    $db->exec("PRAGMA journal_mode=WAL");
    if ((int) $db->query("PRAGMA user_version")->fetchColumn() === 0) {
        $db->exec(file_get_contents(__DIR__ . "/../database/schema.sql"));
    }
    if ((int) $db->query("PRAGMA user_version")->fetchColumn() < 5) {
        $has = false;
        foreach ($db->query("PRAGMA table_info(links)") as $col) {
            $has = $has || $col["name"] === "lang";
        }
        if (!$has) {
            $db->exec("ALTER TABLE links ADD COLUMN lang TEXT NOT NULL DEFAULT 'fr'");
        }
        $db->exec("PRAGMA user_version=5");
    }
    if ((int) $db->query("PRAGMA user_version")->fetchColumn() < 6) {
        $has = false;
        foreach ($db->query("PRAGMA table_info(events)") as $col) {
            $has = $has || $col["name"] === "chain";
        }
        if (!$has) {
            $db->exec("ALTER TABLE events ADD COLUMN chain TEXT NOT NULL DEFAULT ''");
        }
        $db->exec("PRAGMA user_version=6");
    }
    if ((int) $db->query("PRAGMA user_version")->fetchColumn() < 7) {
        $db->exec("CREATE TABLE IF NOT EXISTS user_flags(owner TEXT PRIMARY KEY,email TEXT NOT NULL DEFAULT '',blocked INTEGER NOT NULL DEFAULT 0,updated INTEGER NOT NULL)");
        $db->exec("BEGIN IMMEDIATE");
        $prev = "";
        $sealed = true;
        foreach ($db->query("SELECT id,at,event,link_id,email,kind,bytes FROM events WHERE event NOT LIKE 'nginx_%' ORDER BY rowid")->fetchAll() as $r) {
            $c = eventChain($prev, array_values($r));
            if ($c === "") {
                $sealed = false;
                break;
            }
            $db->prepare("UPDATE events SET chain=? WHERE id=?")->execute([$c, $r["id"]]);
            $prev = $c;
        }
        $db->exec($sealed ? "COMMIT" : "ROLLBACK");
        if ($sealed) {
            $db->exec("PRAGMA user_version=7");
        }
    }
    if ((int) $db->query("PRAGMA user_version")->fetchColumn() === 7) {
        $db->exec("CREATE TABLE IF NOT EXISTS link_tokens(token_hash TEXT PRIMARY KEY,link_id TEXT NOT NULL,used INTEGER NOT NULL DEFAULT 0)");
        $db->exec("CREATE INDEX IF NOT EXISTS link_tokens_link ON link_tokens(link_id,used)");
        $db->exec("PRAGMA user_version=8");
    }
    if ((int) $db->query("PRAGMA user_version")->fetchColumn() === 8) {
        $has = ["link_tokens" => false, "transfers" => false];
        foreach (["link_tokens" => "email", "transfers" => "recipient"] as $table => $column) {
            foreach ($db->query("PRAGMA table_info($table)") as $col) {
                $has[$table] = $has[$table] || $col["name"] === $column;
            }
        }
        if (!$has["link_tokens"]) {
            $db->exec("ALTER TABLE link_tokens ADD COLUMN email TEXT NOT NULL DEFAULT ''");
        }
        if (!$has["transfers"]) {
            $db->exec("ALTER TABLE transfers ADD COLUMN recipient TEXT NOT NULL DEFAULT ''");
        }
        $db->exec("PRAGMA user_version=9");
    }
    if ((int) $db->query("PRAGMA user_version")->fetchColumn() === 9) {
        $has = false;
        foreach ($db->query("PRAGMA table_info(events)") as $col) {
            $has = $has || $col["name"] === "recipient";
        }
        if (!$has) {
            $db->exec("ALTER TABLE events ADD COLUMN recipient TEXT NOT NULL DEFAULT ''");
        }
        $db->exec("CREATE TABLE IF NOT EXISTS templates(id TEXT PRIMARY KEY,owner TEXT NOT NULL,name TEXT NOT NULL,title TEXT NOT NULL DEFAULT '',instructions TEXT NOT NULL DEFAULT '',updated INTEGER NOT NULL,UNIQUE(owner,name))");
        $db->exec("PRAGMA user_version=10");
    }
    if ((int) $db->query("PRAGMA user_version")->fetchColumn() === 10) {
        $has = false;
        foreach ($db->query("PRAGMA table_info(links)") as $col) {
            $has = $has || $col["name"] === "label";
        }
        if (!$has) {
            $db->exec("ALTER TABLE links ADD COLUMN label TEXT NOT NULL DEFAULT ''");
        }
        $db->exec("PRAGMA user_version=11");
    }
    if ((int) $db->query("PRAGMA user_version")->fetchColumn() < 4) {
        $db->exec(
            "CREATE INDEX IF NOT EXISTS events_link ON events(link_id,at);" .
                "CREATE TABLE IF NOT EXISTS settings(key TEXT PRIMARY KEY,value TEXT NOT NULL,updated INTEGER NOT NULL);" .
                "DROP TABLE IF EXISTS vaults;" .
                "PRAGMA user_version=4",
        );
    }
    try {
        quarantineRestored();
    } catch (\Throwable $e) {
        $db = null; // Never hand out a restored database that is still trusted.
        throw $e;
    }
    if ($new) {
        chmod(root() . "/share.sqlite", 0600);
        $db->exec("PRAGMA optimize");
    }
    return $db;
}
// Backup copies carry this marker. Use counts and revocations may have changed since the copy was
// taken, so nothing that was open in it is trusted: everything is closed once, in one transaction.
const RESTORE_MARKER = "restore:pending";
function quarantineRestored(): void
{
    if (!sql("SELECT 1 FROM settings WHERE key=?", [RESTORE_MARKER])->fetchColumn()) {
        return;
    }
    tx(function () {
        if (sql("DELETE FROM settings WHERE key=?", [RESTORE_MARKER])->rowCount() !== 1) {
            return; // Another process did it first.
        }
        // One event per link, so each sender sees why it stopped working. Read before the update.
        foreach (sql("SELECT id,email,kind FROM links WHERE status IN ('ACTIVE','UPLOADING') AND expires>?", [time()])->fetchAll() as $l) {
            event("restore_revoked", $l);
        }
        sql("UPDATE links SET status='REVOKED' WHERE status IN ('ACTIVE','UPLOADING')");
        // A download already authorized does not look at the link status.
        sql("UPDATE transfers SET state='EXPIRED' WHERE state='ACTIVE'");
        // Queued invitations and reminders would send links that no longer open.
        sql("DELETE FROM settings WHERE key LIKE 'outbox:%' OR key LIKE 'remind:%'");
        event("restore_invalidated");
    });
}
function sql(string $q, array $args = []): \PDOStatement
{
    $s = db()->prepare($q);
    $s->execute($args);
    return $s;
}
function tx(callable $fn): mixed
{
    db()->exec("BEGIN IMMEDIATE");
    try {
        $r = $fn();
        db()->exec("COMMIT");
        return $r;
    } catch (\Throwable $e) {
        try {
            db()->exec("ROLLBACK");
        } catch (\Throwable) {
        }
        throw $e;
    }
}
function locked(callable $fn): mixed
{
    $f = fopen(root() . "/storage.lock", "c");
    if (!$f || !flock($f, LOCK_EX)) {
        throw new \RuntimeException("Lock unavailable");
    }
    try {
        return $fn();
    } finally {
        flock($f, LOCK_UN);
        fclose($f);
    }
}
function eventChain(string $prev, array $row, ?string $key = null): string
{
    try {
        return hash_hmac("sha256", $prev . "|" . implode("|", array_map("strval", $row)), $key ?? secret("APP_KEY"));
    } catch (\Throwable) {
        return "";
    }
}
function event(string $name, ?array $link = null, int $bytes = 0): void
{
    $eventId = id();
    $insert = function () use ($eventId, $name, $link, $bytes) {
        $row = [
            $eventId,
            time(),
            $name,
            $link["id"] ?? null,
            $link["email"] ?? "",
            $link["kind"] ?? "",
            $bytes,
        ];
        $prev = (string) sql("SELECT chain FROM events WHERE chain<>'' ORDER BY rowid DESC LIMIT 1")->fetchColumn();
        sql("INSERT INTO events(id,at,event,link_id,email,kind,bytes,recipient) VALUES(?,?,?,?,?,?,?,?)", [...$row, (string) ($link["recipient"] ?? "")]);
        sql("UPDATE events SET chain=? WHERE id=?", [eventChain($prev, $row), $eventId]);
        if ($name === "retrieval_client_ack" && ($link["recipient"] ?? "") !== "") {
            sql("INSERT INTO settings(key,value,updated) VALUES(?,?,?)", ["who:" . $eventId, $link["recipient"], time()]);
        }
    };
    db()->inTransaction() ? $insert() : tx($insert);
    if (in_array($name, ["deposit_complete", "retrieval_client_ack", "expiry_warning", "link_locked", "reuse_attempt"], true)
        && ($name !== "retrieval_client_ack" || ($link["kind"] ?? "") === "secret")
        && filter_var($link["email"] ?? "", FILTER_VALIDATE_EMAIL)) {
        sql("INSERT INTO jobs(name,state,updated) VALUES(?,'QUEUED',?)", ["notification:" . $eventId, time()]);
    }
}
function settingDefaults(): array
{
    return [
        "maxFileMB" => (int) round((int) env("MAX_FILE_BYTES", "104857600") / 1048576),
        "maxFiles" => (int) env("MAX_FILES", "10"),
        "maxLinkMB" => (int) round((int) env("MAX_LINK_BYTES", "524288000") / 1048576),
        "maxUses" => (int) env("MAX_USES", "100"),
        "zip" => true,
        "folders" => true,
        "readOnly" => false,
        "userQuotaMB" => 0,
        "archiveLimit" => 10,
        "eventRetentionDays" => (int) env("EVENT_RETENTION_DAYS", "90"),
        "storageQuotaGB" => (int) round((int) env("STORAGE_QUOTA_BYTES", "10737418240") / 1073741824),
        "appName" => "SecureShare",
        "organisation" => env("ORGANISATION", "SecureShare"),
        "accent" => "#0475bb",
        "mailFromName" => env("MAIL_FROM_NAME", "SecureShare"),
        "logo" => "",
        "siemMode" => "off",
        "siemTarget" => "",
        "siemSecret" => "",
        "mailDomainMode" => "off",
        "mailDomains" => "",
        "mailSignature" => "",
    ];
}
function settingBounds(): array
{
    return [
        "maxFileMB" => [1, 1024],
        "maxFiles" => [1, 50],
        "maxLinkMB" => [1, 5120],
        "maxUses" => [1, 1000],
        "archiveLimit" => [1, 100],
        "eventRetentionDays" => [7, 730],
        "storageQuotaGB" => [1, 2000],
        "userQuotaMB" => [0, 1000000],
    ];
}
function settings(bool $fresh = false): array
{
    static $cache = null, $at = 0;
    if ($fresh || $cache === null || $at < time() - 5) {
        $raw = sql("SELECT value FROM settings WHERE key='app'")->fetchColumn();
        $stored = $raw ? json_decode((string) $raw, true) : [];
        $cache = array_replace(settingDefaults(), is_array($stored) ? $stored : []);
        $at = time();
    }
    return $cache;
}
function config(): array
{
    $s = settings();
    return [
        "maxFileBytes" => $s["maxFileMB"] * 1048576,
        "maxFiles" => $s["maxFiles"],
        "maxTotalBytes" => $s["maxLinkMB"] * 1048576,
        "maxUses" => $s["maxUses"],
        "zip" => (bool) $s["zip"],
        "folders" => (bool) $s["folders"],
        "readOnly" => (bool) $s["readOnly"],
    ];
}
function branding(): array
{
    $s = settings();
    $stamp = (int) sql("SELECT updated FROM settings WHERE key='app'")->fetchColumn();
    return [
        "name" => $s["appName"],
        "organisation" => $s["organisation"],
        "accent" => $s["accent"],
        "logo" => $s["logo"] !== "" ? "/api/public/logo?v=" . $stamp : "",
    ];
}
function actor(): array
{
    $who = (string) ($_SERVER["HTTP_X_AUTH_REQUEST_USER"] ?? "");
    $email = (string) ($_SERVER["HTTP_X_AUTH_REQUEST_EMAIL"] ?? "");
    check($who !== "" && strlen($who) <= 255, 401, "sign_in");
    $admin = strtolower(env("ADMIN_GROUP_ID"));
    $groups = array_map(
        fn($g) => strtolower(trim($g)),
        explode(",", (string) ($_SERVER["HTTP_X_AUTH_REQUEST_GROUPS"] ?? "")),
    );
    return [
        "id" => $who,
        "email" => filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : "",
        "admin" => $admin !== "" && in_array($admin, $groups, true),
    ];
}
function body(int $max = 300000): array
{
    check((int) ($_SERVER["CONTENT_LENGTH"] ?? 0) <= $max, 413, "too_large");
    $raw = file_get_contents("php://input", false, null, 0, $max + 1);
    check($raw !== false && strlen($raw) <= $max, 413, "too_large");
    try {
        $data = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
    } catch (\Throwable) {
        throw new ApiError(400, "invalid_request");
    }
    check(is_array($data));
    return $data;
}
function respond(mixed $data, int $status = 200): never
{
    http_response_code($status);
    header("Content-Type: application/json; charset=utf-8");
    header("Cache-Control: no-store");
    echo json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    exit();
}
function csrf(): string
{
    $v = (string) ($_COOKIE["ss_csrf"] ?? "");
    $p = explode(".", $v);
    if (
        count($p) !== 3 ||
        (int) $p[1] < time() ||
        !hash_equals(
            hash_hmac("sha256", $p[0] . "." . $p[1], secret("APP_KEY")),
            $p[2],
        )
    ) {
        $base = token() . "." . (time() + 3600);
        $v = $base . "." . hash_hmac("sha256", $base, secret("APP_KEY"));
        setcookie("ss_csrf", $v, [
            "expires" => time() + 3600,
            "path" => "/",
            "secure" => env("APP_ENV") !== "test",
            "httponly" => true,
            "samesite" => "Strict",
        ]);
    }
    return $v;
}
function checkCsrf(): void
{
    check(
        ($_SERVER["HTTP_ORIGIN"] ?? "") === env("PUBLIC_URL"),
        403,
        "forbidden",
    );
    $a = (string) ($_COOKIE["ss_csrf"] ?? "");
    $b = (string) ($_SERVER["HTTP_X_CSRF_TOKEN"] ?? "");
    check($a !== "" && $b !== "" && hash_equals($a, $b), 403, "forbidden");
    $p = explode(".", $a);
    check(
        count($p) === 3 &&
            (int) $p[1] >= time() &&
            hash_equals(
                hash_hmac("sha256", $p[0] . "." . $p[1], secret("APP_KEY")),
                $p[2],
            ),
        403,
        "forbidden",
    );
}
function objectPath(string $id, int $i): string
{
    check(
        (bool) preg_match('/^[a-f0-9]{32}$/D', $id) && $i >= 0 && $i < 100000,
        404,
        "not_found",
    );
    return root() . "/objects/" . $id . "." . $i . ".bin";
}

function inodeStats(): ?array
{
    $process = proc_open(
        ["stat", "-f", "-c", "%d %c", root()],
        [1 => ["pipe", "w"], 2 => ["pipe", "w"]],
        $pipes,
    );
    if (!is_resource($process)) {
        return null;
    }
    $value = trim(stream_get_contents($pipes[1], 100));
    stream_get_contents($pipes[2], 100);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($process);
    if (
        $exit !== 0 ||
        !preg_match('/^(\d+)\s+(\d+)$/D', $value, $match) ||
        (int) $match[2] === 0
    ) {
        return null;
    }
    return [
        "free" => (int) $match[1],
        "total" => (int) $match[2],
        "usedPercent" => (1 - (int) $match[1] / (int) $match[2]) * 100,
    ];
}

function capacity(int $extra): void
{
    $inode = inodeStats();
    if ($inode) {
        $pending = (int) sql(
            "SELECT COALESCE(SUM(o.chunks),0) FROM objects o JOIN uploads u ON u.id=o.upload_id WHERE u.state='UPLOADING'",
        )->fetchColumn();
        check(
            $inode["free"] - $pending > max(1024, $inode["total"] * 0.1),
            507,
            "storage_full",
        );
    }
    $reserved = (int) sql(
        "SELECT COALESCE(SUM(expected),0) FROM uploads WHERE state IN ('UPLOADING','COMPLETE')",
    )->fetchColumn();
    $free = disk_free_space(root());
    $size = disk_total_space(root());
    check(
        $extra >= 0 &&
            $reserved + $extra <=
                settings()["storageQuotaGB"] * 1073741824 &&
            $free !== false &&
            $free - $reserved - $extra > max(134217728, $size * 0.1),
        507,
        "storage_full",
    );
}
require_once __DIR__ . "/Store.php";
