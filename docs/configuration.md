# Configuration guide

Start with [installation and HTTPS deployment](../DEPLOYMENT.md). Run `sudo sh scripts/prepare-runtime.sh` from the repository before editing the generated `.env` and secret files. Do not commit runtime configuration, secrets, certificates or backups.

## Required identity and public URL

| Setting | What to configure |
| --- | --- |
| `PUBLIC_URL` | The externally reachable HTTPS origin, for example `https://share.example.com`. |
| `ENTRA_TENANT_ID` | Your Microsoft Entra tenant ID. |
| `ENTRA_CLIENT_ID` | The web application's client ID. |
| `ENTRA_EMAIL_DOMAIN` | The permitted employee email domain. |
| `ADMIN_GROUP_ID` | Object ID of the administrator group; configure the groups claim before relying on this role. |

Register `https://YOUR_HOST/oauth2/callback` as the web redirect URI. Store the client secret **value** in `secrets/entra_secret`, never in the repository. See [Identity and mail](identity-and-mail.md) for registration, group claims and mailbox permissions.

## Branding and limits

`ORGANISATION` sets the organisation label; `MAIL_FROM_NAME` sets the default email sender display name. `APP_TIMEZONE` defaults to `UTC` and controls report periods and email dates. Keep `APP_ENV=production` for a deployment.

The example defaults are 100 MiB per file (`MAX_FILE_BYTES`), 10 files (`MAX_FILES`), 500 MiB per link (`MAX_LINK_BYTES`), up to 100 retrievals (`MAX_USES`) and a 10 GiB storage quota (`STORAGE_QUOTA_BYTES`). These are configuration defaults, not a capacity benchmark. Review them against available disk space and your sharing policy.

`EVENT_RETENTION_DAYS` defaults to 90 and `BACKUP_RETENTION_HOURS` to 24. Consult [Operations](operations.md) for the actual backup schedule, retained copies, cleanup and restore procedure. Copies retained outside the application can outlive online link expiry.

Many branding and limit settings can be changed through **Administration → Settings**. Treat `.env` defaults and saved console settings separately when diagnosing unexpected behaviour.

## Optional email

Leave `GRAPH_ENABLED=false` until certificate authentication and the dedicated mailbox are configured. Configure `GRAPH_TENANT_ID`, `GRAPH_CLIENT_ID`, `GRAPH_MAIL_SENDER`, `GRAPH_STORAGE_ALERT_RECIPIENT` and `GRAPH_WEEKLY_REPORT_RECIPIENT` using the [mail guide](identity-and-mail.md). Restrict sending rights to the intended mailbox.

Without Graph, link sharing still works; in-app email sending, notifications and email reports do not. Sending a sharing URL by email exposes its decryption key to the mail system; use a separate-channel password when appropriate.

## HTTPS and first-run verification

For an existing reverse proxy, the default Compose configuration binds the application to `127.0.0.1:8090`. For a dedicated host, use `compose.standalone.yaml` and configure `TLS_DOMAIN` and `ACME_EMAIL`. Follow the certificate bootstrap and renewal steps in [Deployment](../DEPLOYMENT.md); do not expose the backend directly.

After changing deployment configuration, recreate the affected services with the same Compose overrides used for installation. Check `docker compose ps`, sign in with a non-admin account, create a sample share, and decrypt it in a private browser window. Verify expiry/retrieval limits, then test a deposit link. Confirm an ordinary employee cannot access administrator APIs. If email is enabled, verify receipt independently of the application's send status.

Keep the first tests synthetic. These checks do not constitute an independent security or cryptographic audit.
