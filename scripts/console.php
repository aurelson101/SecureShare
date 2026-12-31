<?php
declare(strict_types=1);
require __DIR__ . "/../app/bootstrap.php";
require __DIR__ . "/../app/Jobs.php";
require __DIR__ . "/../app/Backup.php";
use function SecureShare\{
    db,
    root,
    sql,
    tick,
    cleanup,
    maintenance,
    previousWeek,
    report,
    graphMail,
    backupDatabase,
};
$command = $argv[1] ?? "health";
if ($command === "restore") {
    if (($argv[3] ?? "") !== "--empty-directory-only") {
        throw new RuntimeException("Explicit --empty-directory-only required");
    }
    $result = SecureShare\restoreFresh($argv[2] ?? "");
    db(); // Closes every restored link now, before any service is started.
    echo json_encode($result + ["priorLinks" => "revoked"]);
    exit();
}
db();
switch ($command) {
    case "worker":
        $lastTick = 0;
        while (true) {
            try {
                if (time() - $lastTick >= 30) {
                    $lastTick = time();
                    tick();
                }
                SecureShare\sendOutbox();
            } catch (\Throwable $e) {
                error_log(
                    json_encode([
                        "job" => "scheduler",
                        "code" => "tick_failed",
                        "type" => get_class($e),
                    ]),
                );
            }
            sleep(3);
        }
        break;
    case "jobs":
        echo json_encode(
            sql(
                "SELECT name,state,updated,next_attempt,detail FROM jobs ORDER BY updated DESC LIMIT 30",
            )->fetchAll(),
        );
        break;
    case "health":
        $at = (int) sql(
            "SELECT updated FROM jobs WHERE name='heartbeat'",
        )->fetchColumn();
        echo json_encode(["workerAgeSeconds" => time() - $at]);
        exit($at > time() - 180 ? 0 : 1);
    case "init":
        echo "Database ready\n";
        break;
    case "cleanup":
        echo json_encode(cleanup());
        break;
    case "maintenance":
        echo json_encode(maintenance());
        break;
    case "report-preview":
        [$start, $end] = previousWeek();
        echo report($start, $end)["html"];
        break;
    case "worker-alert":
        SecureShare\job(
            "worker-alert:" . gmdate("Y-m-d"),
            fn() => graphMail(
                SecureShare\env("GRAPH_STORAGE_ALERT_RECIPIENT"),
                "[" . SecureShare\settings()["mailFromName"] . "] Santé du worker · Worker health requires attention",
                SecureShare\mailLayout(
                    "Worker · Worker health",
                    ["Vérifiez le worker, le planificateur et le nettoyage. Aucun contenu utilisateur n’est inclus. · Check worker health, scheduler and cleanup. No user content is included."],
                    [["Console d’administration · Admin console", "/admin", true]],
                ),
            ),
            true,
        );
        break;
    case "certificate-alert":
        SecureShare\job(
            "renewal-failed:" . gmdate("Y-m-d"),
            fn() => graphMail(
                SecureShare\env("GRAPH_STORAGE_ALERT_RECIPIENT"),
                "[" . SecureShare\settings()["mailFromName"] . "] Renouvellement du certificat · Certificate renewal failed",
                SecureShare\mailLayout(
                    "Certificat TLS · TLS certificate",
                    ["Vérifiez les journaux ACME et la validité du certificat. · Check ACME renewal logs and TLS certificate validity."],
                    [["Console d’administration · Admin console", "/admin", true]],
                ),
            ),
            true,
        );
        break;
    case "mail-test":
        if (($argv[2] ?? "") !== "--confirm-send") {
            throw new RuntimeException("Explicit --confirm-send required");
        }
        [$start, $end] = previousWeek();
        $r = report($start, $end);
        echo json_encode(
            graphMail(
                SecureShare\env("GRAPH_WEEKLY_REPORT_RECIPIENT"),
                "[SecureShare] Explicit operator test",
                $r["html"],
            ),
        );
        break;
    case "rotate-key":
        $files = ["--old-file" => null, "--new-file" => null];
        foreach ($files as $flag => $_) {
            $i = array_search($flag, $argv, true);
            $path = $i !== false ? ($argv[$i + 1] ?? "") : "";
            if (!is_readable($path)) {
                throw new RuntimeException("Missing " . $flag);
            }
            $files[$flag] = trim((string) file_get_contents($path));
        }
        echo json_encode(SecureShare\rotateKey($files["--old-file"], $files["--new-file"])), "\n";
        break;
    case "revoke-restored":
        // For data put back without a marker: volume snapshot or a copy made by an older version.
        if (($argv[2] ?? "") !== "--confirm-revoke-all") {
            throw new RuntimeException("Explicit --confirm-revoke-all required");
        }
        SecureShare\markRestorePending(new SQLite3(SecureShare\root() . "/share.sqlite"));
        SecureShare\quarantineRestored();
        echo json_encode(["priorLinks" => "revoked"]);
        break;
    case "backup":
        echo SecureShare\fullBackup();
        break;
    default:
        throw new RuntimeException("Unknown command");
}
