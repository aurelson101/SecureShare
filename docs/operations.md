# Operations, maintenance and recovery

Run commands from `/opt/secureshare`. If the verified offline OAuth image is used, add `-f compose.yaml -f compose.offline.yaml` consistently to Compose lifecycle commands. Add the standalone override only on a dedicated TLS host.

## Routine checks

```sh
sudo docker compose ps
sudo docker compose exec worker php scripts/console.php health
sudo docker compose exec worker php scripts/console.php jobs
sudo docker compose exec worker php scripts/console.php cleanup
sudo docker compose exec worker php scripts/console.php report-preview > /root/secureshare-report.html
```

Reports contain operational email addresses; keep previews private. Health checks cover process readiness, proxy/OAuth readiness and worker heartbeat. They do not replace a fresh SSO login or actual decrypted download test. Worker failures are logged with sanitized job identifiers, not user contents.

The worker ticks every 30 seconds. Cleanup and monitoring run every five minutes. Maintenance runs every night after 03:30 in `APP_TIMEZONE`: verified database backup (the three newest are kept), integrity check, WAL checkpoint, ANALYZE/optimize and space-aware reclamation. It takes an exclusive maintenance gate and retries when active requests prevent safe maintenance. Active ciphertext is never deleted simply to reduce storage pressure. No initial healthy-storage recovery alert is sent.

On a shared host install `docker/worker/secureshare-watch.{service,timer}` in `/etc/systemd/system/`, reload systemd and enable `secureshare-watch.timer`. This host-level check can notify through a separate short-lived worker invocation if the normal worker fails. It still depends on Docker, networking and Graph being available; monitor the host externally as well. Logs rotate per stream; see SECURITY.md for retention limits.

## Backup and restore

```sh
sudo docker compose exec worker php scripts/console.php backup
```

This produces a tar under `/data/backups/` with a consistent SQLite snapshot, active unexpired ciphertext and a SHA256 manifest. The application temporarily excludes writes while collecting it. Copy the archive and separately protect `.env` and secrets using an encrypted operator backup destination. Keys in recipient/creator URL fragments are **not** recoverable from the server backup.

To restore, stop incoming traffic and services using the target data directory. Use a **new empty directory**, owned by UID 10001; never overwrite the live directory. Mount that directory at `/data` and the trusted archive read-only, and run the same application image:

```sh
sudo docker run --rm --network none --read-only --user 10001:10001   --tmpfs /tmp:rw,noexec,nosuid,size=64m,uid=10001,gid=10001   -e DATA_DIR=/data -v /srv/restore-empty:/data   -v /srv/backup:/backup:ro --entrypoint php secureshare-app:1.0.0   scripts/console.php restore /backup/full-backup.tar --empty-directory-only
```

The restore verifies entry names, rejects links/traversal, checks hashes and SQLite integrity. Preserve the original live data directory for rollback. After a successful restore, run cleanup with the original configuration before exposing the new directory; create a new test share and open it. An archive is sensitive even though payloads are encrypted. Independent backup retention can outlast online expiration; document this explicitly.

### Links are revoked by a restore

A backup cannot know what happened after it was taken: a one-time link may have been opened, or a link revoked. A restore therefore closes **everything that was open in the backup**, and reports `"priorLinks":"revoked"`:

- active and uploading links become revoked, including unused ones, personal recipient links and deposit links;
- downloads already authorized in the backup are ended;
- queued invitation e-mails and reminders are discarded;
- one `restore_revoked` audit event is recorded per revoked link that had not expired, visible in the sender's history (10 latest entries) and in the link timeline, plus one global `restore_invalidated` event. A large instance produces as many events, which are also forwarded to the SIEM if export is on. They are not chained (no integrity seal) when the restore container has no `APP_KEY`.

This is stored in the database, so it holds after restarts. Links created after the restore work normally.

**Impact to announce before restoring:** senders must create and send new links. Files received through a deposit link and not yet downloaded can no longer be opened in the restored service, and cleanup deletes their ciphertext from the restored directory. The archive still holds it, but restoring it again revokes the links again. If those files matter and the current data is still readable, have their owners download them first.

Every backup copy, including the nightly `sqlite-*.sqlite` files, carries a marker that triggers the same revocation the first time the application opens it, so copying one into place by hand is covered too.

**Not covered:**

- A volume or virtual machine snapshot, a copy of the live `share.sqlite`, or a `.sqlite` copy made before this protection and put back by hand. Keep traffic stopped and run, before starting the services:

  ```sh
  sudo docker compose run --rm --no-deps worker php scripts/console.php revoke-restored --confirm-revoke-all
  ```

- An application image older than this protection ignores the marker. Restore with the current image; do not open a hand-copied backup with an older one.
- Only links are handled. User blocks, settings and the audit trail return to their state at backup time: review blocked users and settings after a restore.

## Update and rollback

1. Record running image IDs and Compose versions. Tag the currently running application/Nginx images with a unique rollback tag; retain the matching source/configuration. Make and verify a full backup.
2. Review image changes and update immutable digests intentionally. Build new app/Nginx images without removing the running ones. Run backend/crypto/browser tests against isolated data and test configuration.
3. Recreate **only this Compose project**. Never run `docker compose down -v`, global image pruning, or restart another application's stack.
4. Validate health, HTTPS, anonymous authorization, fresh login, a share/deposit and worker jobs. Check error logs without printing URLs/tokens.
5. On failure, deploy the retained source/Compose with the recorded old image tags. Do not restore a database snapshot casually: it revokes every link that was open in it (see Backup and restore). Restore into a fresh directory only when needed, with traffic stopped and explicit recovery checks.

The host renewal timer is for the shared-host deployment; standalone uses its Certbot renewal loop. Test challenge configuration in staging. A renewal failure is reported through the shared-host script when Graph is available, and certificate expiry is checked daily. The standalone loop logs renewal failure and retries; external monitoring must observe its logs as well as expiry.

## Troubleshooting

- Login redirects to an internal port: retain `absolute_redirect off` in the child Nginx configuration; use the public HTTPS callback in Entra.
- Sign-in assignment error: check enterprise-app assignment and Conditional Access, not application passwords.
- External clients cannot connect: check public DNS, public-IP binding, both subnet/NIC firewall rules and the listener on TCP 443. Internal success alone is insufficient.
- `storage_full`: check free bytes, quota reservations, inode pressure and abandoned-upload cleanup. Do not bypass the guard.
- `AMBIGUOUS` mail: check Exchange trace before any manual resend.
- Lost private recovery link: the server cannot reconstruct the key. Restore the creator's password-protected recovery export if one was retained.
- Browser after an update: refresh the page; static assets may remain cached for up to an hour. Do not refresh a one-use decrypted view before saving needed files.

## Rotating the application key

```sh
sudo COMPOSE="docker compose" ./scripts/rotate-key.sh     # add -f overrides to COMPOSE if you use them
```

The script keeps the previous key as `secrets/app_key.old-<date>`; verify the service (health, a login, the audit chain button in the console) and then `shred -u` that file. A failed run leaves the original key in place and restarts the stack.

## SIEM export

**Administration › Configuration › SIEM export** forwards the audit events (event name, time, owner e-mail, link id, kind, size, chain hash; never file names or link keys) to a security information system about every 30 seconds. Choose an HTTPS webhook (JSON batch, optional `Authorization: Bearer` token and `X-SecureShare-Signature: sha256=<HMAC of the body>`) or RFC 5424 syslog over UDP or TCP. The secret is stored encrypted and is never shown again. Turning the export on starts from the current moment; history is not replayed. **Send a test event** delivers the pending events and reports failure. After ten minutes without a successful delivery, tech support is alerted by e-mail. Syslog is unencrypted: use it only on a trusted network. The webhook certificate must be trusted by the container (public CA).

## Recipients, signature, preferences and adoption

**Administration › Configuration › Messages and recipients** can restrict the domains that invitation e-mails go to (an allow list or a deny list; a domain also covers its subdomains) and adds an optional signature to invitation e-mails. The restriction applies to e-mails sent from SecureShare; mail written in Outlook is not filtered by the server. The **Overview** shows adoption over 30 days: active senders, links created, share opened by the recipient and the median time to the first opening.

Each user has **Preferences** in the account menu: e-mail when a link is opened, the weekly summary (also reachable from a button in that e-mail), an alert when someone tries to open a link that was already used (off by default; its content is already gone, so this only tells the owner the link may have been passed on; recorded once a day per link), and the default validity and number of openings. Expiry warnings and locked-link alerts are always sent. A sender can give a link a private name and let the recipient reply: a one-use deposit link is then added inside the encrypted message.

## Time zone and sender name

Set `APP_TIMEZONE` (for example `Europe/Paris`) for report periods and e-mail dates, and `MAIL_FROM_NAME` for the default sender display name (the console setting overrides it).
