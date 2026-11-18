# Deployment

## Prerequisites

Use a supported Linux host with Docker Engine and Compose >= 2.24.4, OpenSSL, reliable time synchronization, adequate free space and a dedicated DNS name. Allow inbound TCP 80/443; restrict SSH to management networks. Never expose PHP FPM or the container backend network. Resolve the name to the public address externally; split DNS may point internal clients directly to the private address.

Install the source in `/opt/secureshare`, then run:

```sh
cd /opt/secureshare
sudo sh scripts/prepare-runtime.sh
sudoedit .env
sudoedit secrets/entra_secret
```

Configure `PUBLIC_URL`, tenant/client IDs and the permitted employee email domain. The secret is the Entra secret **value**, not its ID. Preserve the file owners set by preparation (app 10001, OAuth 65532, Nginx logs 101). Disable Graph until its dedicated application, certificate and scoped mailbox have been verified. Optional Graph/OVH files initially contain empty placeholders.

`storage/` must be on a local filesystem supporting SQLite locking. Do not use SMB/NFS for SQLite. Runtime data, TLS material and secrets stay outside images. Keep the application directory and Compose files writable only by operators.

## Existing HTTPS reverse proxy: shared host

This is the deployment mode used when another application already owns host ports 80/443. SecureShare publishes only `127.0.0.1:8090`.

```sh
sudo docker compose build app nginx
sudo docker compose up -d
```

Create a separate host Nginx virtual host using `docker/nginx/host-vhost.conf.example`; replace the sample hostname. For the first certificate, enable only its HTTP/ACME block first. Obtain a staging certificate to validate connectivity, then a production certificate:

```sh
sudo docker compose --profile tls run --rm certbot certonly   --webroot -w /var/www/acme -d share.example.com   --email operations@example.com --agree-tos --non-interactive --dry-run
sudo docker compose --profile tls run --rm certbot certonly   --webroot -w /var/www/acme -d share.example.com   --email operations@example.com --agree-tos --non-interactive
```

Enable the HTTPS block only after the real certificate exists. Run `sudo nginx -t` before reloading Nginx. Preserve existing applications and their access rules. SecureShare's container uses relative redirects so the internal port never appears in a public login URL.

Install `docker/certbot/secureshare-renew.{service,timer}` into `/etc/systemd/system/`, then `systemctl daemon-reload` and `systemctl enable --now secureshare-renew.timer`. The renewal script reloads the host proxy only after validation, exports the public certificate for monitoring and sends a deduplicated failure alert when Graph is available.

## Dedicated host: Docker terminates HTTPS

Do **not** use this override on a host whose ports are already occupied. Set `TLS_DOMAIN` and use:

```sh
sudo docker compose -f compose.yaml -f compose.standalone.yaml build app nginx
sudo docker compose -f compose.yaml -f compose.standalone.yaml up -d app oauth2-proxy nginx worker
```

Before a certificate exists, only ACME and the local health endpoint are available on port 80; normal requests return 503. Obtain the certificate with the same webroot commands above, adding `--deploy-hook '/bin/sh /hooks/certificate-permissions.sh'`. The proxy detects the certificate and enables HTTPS. Then start `certbot-renew` with both Compose files. Its renewal loop runs every 12 hours; Nginx watches certificate changes and validates configuration before reloading. Do not install the shared-host renewal timer in this mode.

### Optional OVH DNS-01

Create a restricted OVH API credential for the chosen zone, with only the record-management/refresh operations required by Certbot. Store the credential using `docker/certbot/ovh.ini.example` as a template in `secrets/ovh.ini` (root-owned, 0400). Never use an unrestricted account key.

Replace `--webroot -w /var/www/acme` with:

```sh
--dns-ovh --dns-ovh-credentials /run/secrets/ovh_credentials --dns-ovh-propagation-seconds 120
```

Certbot retains the chosen challenge method in its renewal configuration. Validate DNS-01 against staging before production. HTTP-01 does not need OVH credentials; do not configure both methods for the same lineage.

## Restricted registry access

Do not disable TLS verification when a registry is blocked or presents an unexpected certificate. Import the **official pinned image**, verifying the registry manifest, config and layer hashes from a trusted network. The optional `compose.offline.yaml` expects the verified OAuth image tagged `secureshare-oauth2-proxy:v7.15.5`. Check its image ID against the verified manifest before using that override. The supplied override does not download or verify the artifact for you.

## Validate before opening to users

Check Compose health, HTTPS certificate and redirect, anonymous employee API rejection, login with one pilot, then an encrypted share and external deposit. Confirm public DNS and HTTPS from an external network, not only via private DNS. Register the exact callback `https://share.example.com/oauth2/callback`. Follow [operations](docs/operations.md) for updates, backup and rollback.
