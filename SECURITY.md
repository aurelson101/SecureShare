# Security model

## Trust boundaries

Creators authenticate through a single-tenant Entra application. OAuth2 Proxy validates the login; Nginx overwrites employee identity headers and PHP trusts them only behind this isolated gateway. Public routes receive empty identity headers. The PHP port is never published. Public recipients have narrowly scoped bearer capabilities, not employee sessions.

Only hashed link/upload/transfer tokens are stored. Creation, upload, retrieval and revocation require a signed double-submit CSRF token and an exact Origin match. SQL uses prepared statements; last-use reservations use immediate SQLite transactions. Object paths use server-validated random IDs, never filenames. Nginx enforces rate, connection and request-size limits; ciphertext travels in bounded chunks.

## Cryptography

Web Crypto performs AES-256-GCM with unique nonces and authenticated chunk metadata. HKDF derives keys per object. Optional passwords use PBKDF2-SHA256 (600,000 iterations) and participate in key derivation; the server keeps an Argon2id hash of a derived access proof. Deposit submissions use RSA-OAEP 3072/SHA256 to wrap per-submission keys. Encrypted manifests hide filenames and text.

The full secret link, or private deposit recovery link, contains key material in its fragment. The client removes the fragment from the address bar and keeps it in memory. Losing the complete link/private key prevents recovery. Browser history, clipboard tools, extensions and link recipients can still copy it. Send passwords separately.

## Administration

Administrators are the members of the Entra group configured in `ADMIN_GROUP_ID` (the group object ID emitted by `groupMembershipClaims=ApplicationGroup`). They see link metadata, the audit trail and the configuration; they never see content, keys or vault data. Opening the console and changing settings are recorded in the audit trail and the weekly report.

## Limitations

Encryption does not protect against a compromised browser, a malicious served client, screenshotting or a recipient forwarding a full link. Password-free bearer links can be used by anyone possessing the complete link. Titles/instructions on deposit forms, creator emails, timestamps, object sizes, statuses and use counts remain server-visible operational metadata. Do not place secrets in deposit titles or instructions.

The server cannot antivirus-scan plaintext it never receives. Recipients must scan downloads with their endpoint protection. Do not claim zero-knowledge against an operator capable of modifying delivered JavaScript. No independent cryptographic audit has been performed.

## Lifecycle and retention

Opening a preview does not consume a use. Authorization reserves a use atomically; an interrupted request retains its short-lived session for retries. Ciphertexts are deleted after successful client acknowledgement, expiration or revocation, while active sessions are protected until completion/timeout. Cleanup runs every five minutes. Deletion on SSDs, snapshots and independent backups is not guaranteed physical erasure.

Operational metadata is retained 90 days by default. Local backup artifacts expire after 24 hours and full backup creation keeps at most two archives. An offline backup has its own retention responsibility. A restored backup cannot prove which links were used or revoked afterwards, so restoring revokes every link that was open in it; volume snapshots need an explicit command. See [operations](docs/operations.md#links-are-revoked-by-a-restore). Always run cleanup before allowing traffic after restore.

Logs exclude request URLs, queries, bearer tokens and payloads. Nginx access and Docker logs rotate at approximately 50 MiB per stream (10 MiB x five files); rotation is periodic and can briefly exceed that amount. Aggregate logs across all services have a larger total. Host-level forwarding/retention must be configured separately.

## Deployment controls

Containers use non-root application identities, read-only roots, dropped capabilities, bounded resources and internal backend networking. Certbot is an isolated operator/renewal component with filesystem access limited to TLS/ACME material; it does not mount the Docker socket. Graph credentials are available to the worker only. TLS private keys are not readable by the PHP worker. Root Docker access remains equivalent to host administration.

Use dedicated Entra and Graph applications, least-privilege Exchange mailbox scoping, regular credential expiry checks, protected backups and a management-only SSH path. Never copy another application's credentials merely because it shares the host.

## E-mailing links, audit trail and key rotation

Sending a link from the interface necessarily gives the complete link (including its decryption key) to the mail system. The web container never holds the Graph credentials: it queues the message **sealed with AES-256-GCM** (key derived from `APP_KEY`) and the worker, which holds the Graph certificate, decrypts, sends and deletes it (five attempts, then an audit event). Optional reminders are queued the same way and dropped if the link was opened, revoked or is about to expire. The interface recommends a password sent through another channel.

Every audit event is chained with an HMAC (`APP_KEY`) of the previous event. The chain is verified daily and on demand in the console; a modified or removed event breaks it and raises an alert. Deposit recovery tokens kept for deep links in notifications are sealed the same way.

`APP_KEY` can be rotated without losing links: `scripts/rotate-key.sh` stops the app and worker, takes a verified backup, re-seals queued data and recovery tokens, re-chains the audit trail, swaps the secret and restarts. CSRF tokens signed with the old key expire naturally. Rotate after any suspected exposure of the secret file or backups.
