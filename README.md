# SecureShare

**Self-hosted, end-to-end encrypted, temporary file and text sharing — a WeTransfer-style experience for your organisation.**
Employees sign in with Microsoft Entra ID. Recipients and customers need **no account**.
Everything is encrypted **in the browser** before it leaves the device: the server only ever stores ciphertext.

[Français](README.fr.md) · [Install](#installation) · [Security model](#how-it-works) · [Documentation](#documentation) · [License](#license)

| Create a link | Link ready, send by e-mail | Recipient page |
|---|---|---|
| ![Editor](docs/screenshots/editor.png) | ![Result](docs/screenshots/result.png) | ![Recipient](docs/screenshots/reveal.png) |

| Employee home | Admin console | Phone |
|---|---|---|
| ![Home](docs/screenshots/home.png) | ![Admin](docs/screenshots/admin-overview.png) | ![Phone](docs/screenshots/mobile-result.png) |

## Features

**For users**
- Send text, files, folders (auto-packed as ZIP) or any mix; drag & drop; progress with time remaining; **cancel** an upload at any time.
- Expiry from 5 minutes to **30 days**, number of allowed retrievals, optional **password** (it takes part in the encryption).
- **Send the link by e-mail from the interface** (up to 5 recipients, personal message, FR/EN/ES/SK template, "send me a copy", automatic reminder after 24 h if the link was not opened). No mail client is opened. **Each recipient receives a personal one-time link**, so with 4 recipients all 4 can read and nobody can use up the others' openings.
- **Customer deposit links**: external people upload files to you, encrypted to your key.
- QR code, link history (active links only), extend/revoke, e-mail notifications (deposit received, content opened, expiry soon, link locked).
- Sender controls: see each invited mailbox (not opened / opened) and **revoke one mailbox's link** without touching the others, private link names, an optional **reply** link added inside the encrypted message, and per-user **preferences** (notifications, weekly-summary opt-out, default validity).
- Interface and e-mails in **French, English, Spanish and Slovak**; the language is stored on the user's profile. Dark mode, installable PWA, responsive from phone to 4K.
- Optional **Outlook add-in** that inserts a secure link in a message ([docs](docs/outlook-addin.md)).

**For administrators**
- Role from an Entra group (the admin entry is hidden from everybody else and the API refuses non-admins).
- Console with responsive menu: overview with 14-day chart and health, users (volume, **block / unblock / delete data**), all links with per-link history, audit trail, settings.
- Settings: application name, logo (PNG/JPEG/WebP/**SVG**, sanitised), accent colour, file/folder/link limits, ZIP & folder switches, per-user storage quota, retention, **read-only mode**, "revoke everything" emergency button.
- **SIEM export** (HTTPS webhook or RFC 5424 syslog, managed from the console, secret stored encrypted), recipient **domain allow/deny list**, invitation e-mail signature and 30-day **adoption figures**.
- **Tamper-evident audit trail** (HMAC hash chain, verified daily and on demand), anomaly alerts, certificate/disk/worker alerts, weekly activity report by e-mail.
- Verified SQLite backups (3 kept), restore into a fresh directory, **APP_KEY rotation script**.

## How it works

- Content is encrypted in the browser with **AES-256-GCM** using per-file keys derived with HKDF. Secret links keep the key in the URL **fragment** (never sent to the server). A password adds a PBKDF2-SHA256 (600k iterations) derived factor.
- Deposit links use **RSA-OAEP 3072**: the external person encrypts to the creator's public key; only the creator's private key (kept in their recovery link / browser) can decrypt.
- The server stores ciphertext, hashed bearer tokens and operational metadata. Titles/instructions of deposit requests are visible to the server by design.
- E-mailing a link necessarily sends the key to the mail system; the UI says so and recommends a password sent through another channel.
- Strict CSP, CSRF protection, rate limiting, no third-party assets, read-only containers with all capabilities dropped. See [SECURITY.md](SECURITY.md).

## Stack

PHP 8.5-FPM (Alpine), Nginx, SQLite (WAL), OAuth2-Proxy, a CLI worker, vanilla JavaScript modules (no build step). Optional Microsoft Graph for mail. Docker Compose; images are pinned in [images.lock.json](images.lock.json). SQLite comfortably serves hundreds of users.

## Installation

Requirements: a Linux host with Docker Engine + Compose ≥ 2.24.4, OpenSSL, a DNS name, ports 80/443, and a Microsoft Entra tenant.

```sh
# 1. Get the code
git clone https://github.com/aurelson101/SecureShare.git /opt/secureshare
cd /opt/secureshare

# 2. Create runtime folders, the application key and secret placeholders
sudo sh scripts/prepare-runtime.sh

# 3. Configure
sudoedit .env                 # PUBLIC_URL, ENTRA_*, ADMIN_GROUP_ID, APP_TIMEZONE, MAIL_FROM_NAME ...
sudoedit secrets/entra_secret # the Entra client secret VALUE

# 4. Build and start (dedicated host: add -f compose.standalone.yaml)
sudo docker compose build app nginx
sudo docker compose up -d
```

**Entra app registration** (detailed in [docs/identity-and-mail.md](docs/identity-and-mail.md)):
1. Register a web application with redirect URI `https://YOUR_HOST/oauth2/callback`.
2. Add a client secret; put its *value* in `secrets/entra_secret`.
3. To enable the admin role, add the **groups claim** (`ApplicationGroup` is enough) and set `ADMIN_GROUP_ID` to the group's object id.
4. Set `ENTRA_TENANT_ID`, `ENTRA_CLIENT_ID`, `ENTRA_EMAIL_DOMAIN` in `.env`.

**HTTPS**: either put the stack behind your existing reverse proxy (it listens on `127.0.0.1:8090`, see `docker/nginx/host-vhost.conf.example`) or use the standalone override with Certbot (HTTP-01 or OVH DNS-01). Full procedures, renewal timers and troubleshooting: [DEPLOYMENT.md](DEPLOYMENT.md).

**E-mail (optional)**: create a Graph application with certificate authentication and `Mail.Send` restricted to one shared mailbox with an Exchange RBAC scope, then set `GRAPH_ENABLED=true` and the `GRAPH_*` variables. Without Graph the app works fully except notifications, e-mail sending and reports. See [docs/identity-and-mail.md](docs/identity-and-mail.md).

**First checks**: `docker compose ps`, open `PUBLIC_URL`, sign in, create a link, open it in a private window, then try a deposit link.

### Main settings (`.env`)

| Variable | Purpose |
|---|---|
| `PUBLIC_URL` | Public HTTPS URL (required) |
| `ORGANISATION`, `MAIL_FROM_NAME` | Name shown in pages and as e-mail sender name |
| `APP_TIMEZONE` | Time zone for reports and e-mail dates (default `UTC`) |
| `ADMIN_GROUP_ID` | Entra group object id of administrators |
| `MAX_FILE_BYTES`, `MAX_FILES`, `MAX_LINK_BYTES`, `MAX_USES` | Default limits (editable in the console) |
| `STORAGE_QUOTA_BYTES`, `EVENT_RETENTION_DAYS` | Global quota and audit retention |
| `GRAPH_*` | Optional Microsoft Graph mail |

Most limits, the branding, the language-independent options and the per-user quota can be changed live in **Administration → Settings**.

## Operations

```sh
docker compose exec worker php scripts/console.php health      # worker heartbeat
docker compose exec worker php scripts/console.php backup      # full verified backup
docker compose exec worker php scripts/console.php jobs        # recent jobs
sudo COMPOSE="docker compose" ./scripts/rotate-key.sh          # rotate APP_KEY (re-seals queued data, re-chains the audit log)
```

Database maintenance and an integrity-checked SQLite backup run nightly; only the three newest backups are kept. See [docs/operations.md](docs/operations.md) for updates, rollback and restore.

## Tests

```sh
./tests/run-in-docker.sh              # PHP backend suite (build the app image first)
node --test tests/crypto.test.mjs     # crypto vectors (npm install first)
```

The browser end-to-end scenarios (Edge/Chromium driven over CDP) cover creation, ZIP, deposits, passwords, languages, admin, responsive layouts and Outlook mode; see [docs/validation.md](docs/validation.md).

## Documentation

[Installation & deployment](DEPLOYMENT.md) · [Configuration](docs/configuration.md) · [Operations](docs/operations.md) · [Identity & mail](docs/identity-and-mail.md) · [Outlook add-in](docs/outlook-addin.md) · [Security](SECURITY.md) · [User guide EN](docs/user-guide-en.md) · [Guide FR](docs/user-guide-fr.md) · [Validation](docs/validation.md)

## Limitations

- A completed transfer does not prove the recipient saved the file. Lost keys/links cannot be recovered by anyone, including administrators.
- The Spanish and Slovak translations have not been reviewed by native speakers.
- The Outlook add-in is provided as a working scaffold; test it in your tenant before wide deployment.
- Screenshots show the French interface with sample data.

## License

Released under the **[PolyForm Noncommercial License 1.0.0](LICENSE)**.
You may use, study, modify and share SecureShare for any **non-commercial** purpose. **Any commercial use requires the prior written authorisation of the author** (open an issue or contact [@aurelson101](https://github.com/aurelson101)). This is a *source-available* licence, not an OSI "open source" licence. Third-party components are listed in [THIRD_PARTY_NOTICES.md](THIRD_PARTY_NOTICES.md).
