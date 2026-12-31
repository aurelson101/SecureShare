<?php
declare(strict_types=1);
namespace SecureShare;
function fullBackup(): string
{
    $guard = fopen(root() . "/maintenance.lock", "c");
    if (!$guard || !flock($guard, LOCK_EX | LOCK_NB)) {
        throw new \RuntimeException("Active requests; retry backup");
    }
    try {
        return locked(function () {
            $dir = root() . "/backups";
            if (!is_dir($dir)) {
                mkdir($dir, 0700, true);
            }
            $rows = sql(
                "SELECT c.object_id,c.idx,c.bytes FROM chunks c JOIN objects o ON o.id=c.object_id JOIN uploads u ON u.id=o.upload_id JOIN links l ON l.id=u.link_id WHERE u.state='COMPLETE' AND l.status='ACTIVE' AND l.expires>?",
                [time()],
            )->fetchAll();
            $required =
                array_sum(array_column($rows, "bytes")) +
                filesize(root() . "/share.sqlite") * 2;
            check(
                disk_free_space(root()) > $required + 134217728,
                507,
                "storage_full",
            );
            $name = "full-" . gmdate("Ymd-His") . "-" . id();
            $database = $dir . "/" . $name . ".sqlite";
            $archive = $dir . "/" . $name . ".tar";
            backupDatabase($database);
            $manifest = [
                "version" => 1,
                "created" => time(),
                "database" => [
                    "bytes" => filesize($database),
                    "sha256" => hash_file("sha256", $database),
                ],
                "objects" => [],
            ];
            try {
                $tar = new \PharData($archive);
                $tar->addFile($database, "share.sqlite");
                foreach ($rows as $row) {
                    $path = objectPath($row["object_id"], (int) $row["idx"]);
                    check(
                        is_file($path) && !is_link($path),
                        500,
                        "backup_missing_object",
                    );
                    $relative = "objects/" . basename($path);
                    $tar->addFile($path, $relative);
                    $manifest["objects"][$relative] = [
                        "bytes" => filesize($path),
                        "sha256" => hash_file("sha256", $path),
                    ];
                }
                $tar->addFromString(
                    "manifest.json",
                    json_encode($manifest, JSON_THROW_ON_ERROR),
                );
                unset($tar);
                chmod($archive, 0600);
            } catch (\Throwable $e) {
                if (is_file($archive)) {
                    unlink($archive);
                }
                throw $e;
            } finally {
                if (is_file($database)) {
                    unlink($database);
                }
            }
            pruneBackups();
            return $archive;
        });
    } finally {
        flock($guard, LOCK_UN);
        fclose($guard);
    }
}
function restoreFresh(string $archive): array
{
    check(
        is_file($archive) &&
            !is_link($archive) &&
            str_ends_with($archive, ".tar"),
        400,
        "invalid_backup",
    );
    if (!is_dir(root())) {
        mkdir(root(), 0700, true);
    }
    check(
        !file_exists(root() . "/share.sqlite") &&
            !file_exists(root() . "/objects"),
        409,
        "restore_requires_empty_directory",
    );
    $guard = fopen(root() . "/maintenance.lock", "c");
    check(
        $guard !== false && flock($guard, LOCK_EX | LOCK_NB),
        409,
        "database_busy",
    );
    $stage = root() . "/restore-" . id();
    mkdir($stage, 0700);
    mkdir($stage . "/objects", 0700);
    $written = [];
    try {
        $tar = new \PharData(realpath($archive));
        $prefix = "phar://" . realpath($archive) . "/";
        $names = [];
        foreach (new \RecursiveIteratorIterator($tar) as $file) {
            $path = $file->getPathname();
            check(
                str_starts_with($path, $prefix) &&
                    !$file->isLink() &&
                    $file->isFile(),
                400,
                "invalid_backup",
            );
            $name = substr($path, strlen($prefix));
            check(
                $name === "manifest.json" ||
                    $name === "share.sqlite" ||
                    preg_match(
                        '/^objects\/[a-f0-9]{32}\.\d{1,5}\.bin$/D',
                        $name,
                    ),
                400,
                "invalid_backup",
            );
            $names[] = $name;
        }
        check(
            isset($tar["manifest.json"]) &&
                $tar["manifest.json"]->getSize() <= 2000000,
            400,
            "invalid_backup",
        );
        $meta = json_decode(
            $tar["manifest.json"]->getContent(),
            true,
            32,
            JSON_THROW_ON_ERROR,
        );
        check(
            ($meta["version"] ?? 0) === 1 && is_array($meta["objects"] ?? null),
            400,
            "invalid_backup",
        );
        $expected = ["share.sqlite" => $meta["database"]] + $meta["objects"];
        $expectedNames = array_keys($expected);
        $actualNames = array_values(array_diff($names, ["manifest.json"]));
        sort($expectedNames);
        sort($actualNames);
        check($expectedNames === $actualNames, 400, "invalid_backup");
        $bytes = 0;
        foreach ($expected as $name => $entry) {
            check(
                is_int($entry["bytes"] ?? null) &&
                    $entry["bytes"] >= 0 &&
                    preg_match('/^[a-f0-9]{64}$/D', $entry["sha256"] ?? ""),
                400,
                "invalid_backup",
            );
            check(
                $tar[$name]->getSize() === $entry["bytes"],
                400,
                "invalid_backup",
            );
            $bytes += $entry["bytes"];
        }
        check(
            disk_free_space(root()) > $bytes + 134217728,
            507,
            "storage_full",
        );
        foreach ($expected as $name => $entry) {
            $from = fopen("phar://" . realpath($archive) . "/" . $name, "rb");
            $target = $stage . "/" . $name;
            $to = fopen($target, "xb");
            $written[] = $target;
            check($from !== false && $to !== false, 500, "restore_failed");
            stream_copy_to_stream($from, $to);
            fclose($from);
            fclose($to);
            chmod($target, 0600);
            check(
                hash_file("sha256", $target) === $entry["sha256"],
                400,
                "invalid_backup",
            );
        }
        $db = new \SQLite3($stage . "/share.sqlite", SQLITE3_OPEN_READWRITE);
        try {
            check(
                $db->querySingle("PRAGMA integrity_check") === "ok",
                400,
                "invalid_backup",
            );
            // Also covers archives made before backups carried the marker.
            markRestorePending($db);
        } finally {
            $db->close();
        }
        check(
            rename($stage . "/objects", root() . "/objects"),
            500,
            "restore_failed",
        );
        check(
            rename($stage . "/share.sqlite", root() . "/share.sqlite"),
            500,
            "restore_failed",
        );
        rmdir($stage);
        return [
            "restored" => true,
            "objects" => count($meta["objects"]),
            "integrity" => "ok",
        ];
    } finally {
        foreach ($written as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        if (is_dir($stage . "/objects")) {
            rmdir($stage . "/objects");
        }
        if (is_dir($stage)) {
            rmdir($stage);
        }
        flock($guard, LOCK_UN);
        fclose($guard);
    }
}
