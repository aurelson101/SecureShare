# Microsoft identity and notification configuration

## Employee SSO

1. Register a dedicated single-tenant Web application in Microsoft Entra ID.
2. Register `https://share.example.com/oauth2/callback` exactly. Use authorization code flow with PKCE; do not enable implicit access tokens.
3. Configure delegated OIDC scopes `openid`, `profile`, `email` and the tenant consent policy. SecureShare does not need `Mail.Read`, `Directory.Read.All` or Graph application permissions for login.
4. Store tenant/client IDs in `.env`, and a dedicated client secret value in `secrets/entra_secret` (0400, UID 65532). Track its expiration; rotate with overlap, restart only OAuth2 Proxy and validate a fresh session before removing the old credential.
5. Set `ENTRA_EMAIL_DOMAIN` to the intended corporate sign-in domain. The proxy uses the `preferred_username` claim. This limits accepted sign-in identities; it does not independently prove that an Exchange mailbox is enabled or that the account is human.
6. Choose either explicit user/group assignment for a pilot, or assignment not required for the intended tenant-wide audience. If assignments are required, unassigned users receive an Entra access error. Keep Conditional Access/MFA policies active.

The application uses a secure, HTTP-only, same-site cookie limited to eight hours. Sign out clears this application session; it does not promise to sign the user out of Microsoft in other tabs. New sign-ins may reuse a valid Microsoft session. External depositors and recipients do not need Entra accounts. Private recovery requires the original creator identity, including tenant/subject continuity.

## Dedicated Graph notification application

Create a separate application and service principal. Prefer a certificate credential: upload the **public** X.509 certificate to Entra and put the matching PEM private key and certificate in `secrets/graph_private_key.pem` and `secrets/graph_certificate.pem` (0400, UID 10001). Set its tenant/client IDs in `.env`. Never upload the private key or reuse a TLS certificate.

Use Exchange Online **RBAC for Applications** to scope the `Application Mail.Send` role to the one sender mailbox. Example, in an authenticated Exchange Online PowerShell session:

```powershell
# Use the enterprise application's service-principal Object ID, not its app-registration Object ID.
New-ServicePrincipal -AppId '<application-id>' -ObjectId '<service-principal-object-id>' -DisplayName 'SecureShare Notifications'
New-ManagementScope -Name 'SecureShare-Mailbox' -RecipientRestrictionFilter "PrimarySmtpAddress -eq 'notifications@example.com'"
New-ManagementRoleAssignment -Name 'SecureShare-MailSend' -Role 'Application Mail.Send' -App '<application-id>' -CustomResourceScope 'SecureShare-Mailbox'
Test-ServicePrincipalAuthorization -Identity '<application-id>' -Resource 'notifications@example.com'
Test-ServicePrincipalAuthorization -Identity '<application-id>' -Resource 'another-mailbox@example.com'
```

Confirm the sender is in scope **and** an unrelated mailbox is out of scope. `InScope` may be returned as the string `True` or `False`; compare its string value explicitly. Allow permission propagation before testing. Do not additionally grant tenant-wide Graph `Mail.Send` application permission: grants from different authorization mechanisms can be additive.

The sender must be an Exchange mailbox. A distribution group is not a valid Graph `users/{sender}/sendMail` mailbox. Configure separate sender, storage-alert recipient and weekly-report recipient, then set `GRAPH_ENABLED=true` and recreate the worker. The PHP web service does not receive the Graph certificate/key.

The mail implementation also supports a client-secret environment fallback, but certificate authentication is the supplied deployment path. An Entra secret ID is not a secret value. Avoid placing credential values in command arguments or committed Compose files.

## Delivery and scheduling

One explicitly authorized operator test can use `php scripts/console.php mail-test --confirm-send` inside the worker. Do not send repeated messages merely to check configuration. Graph 202 means accepted, not delivered; use Exchange message trace to confirm downstream delivery without giving the application `Mail.Read` permissions.

Weekly reports cover Monday 00:00 through the following Monday 00:00 in `Europe/Paris`; delivery is scheduled Monday 09:00. Failed/throttled reports remain retryable after their scheduled period. Daily/monthly jobs and reports persist deduplication state in SQLite. HTTP 429 honors Retry-After. An uncertain mail outcome is marked `AMBIGUOUS` and is not automatically resent, avoiding duplicates; inspect provider traces before an operator chooses any intervention.

Storage alerts use 80% warning, 90% critical and recovery below 75%; inode pressure is considered when the filesystem exposes it. Monitor the mailbox, job history and worker heartbeat; if the entire host/network is down, an external monitor is required to report it.
