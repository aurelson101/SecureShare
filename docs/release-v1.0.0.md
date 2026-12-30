# SecureShare v1.0.0

First public source release of SecureShare, a self-hosted application for temporary encrypted file and text sharing.

## Included

- Browser-side encryption, expiring links, retrieval limits and optional passwords.
- Microsoft Entra employee sign-in; recipients do not need an account.
- Customer deposit links, sender controls and optional Microsoft Graph email.
- Administrative settings, audit trail, quotas, backup/restore tooling and optional SIEM export.
- French, English, Spanish and Slovak interfaces; responsive screenshots with fictitious data.
- English README and installation, configuration, identity, operations and security documentation.

## Installation

Build locally with Docker Compose; this release does not provide prebuilt application images. Start with [Deployment](../DEPLOYMENT.md), [Configuration](configuration.md) and [Identity and mail](identity-and-mail.md).

## Scope and limitations

This publication is not an independent security audit. Lost sharing/decryption keys cannot be recovered by administrators. Emailing a sharing link exposes its key to the mail system. The Outlook add-in is a scaffold to validate in your own tenant; Spanish and Slovak translations still need native review. See [Security](../SECURITY.md) and [Validation](validation.md).

The existing PolyForm Noncommercial 1.0.0 license applies. Commercial use requires the author's prior written authorisation. Public source availability does not make the project OSI open source.
