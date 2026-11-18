# Validation scope

The automated checks use fictitious content and isolated storage. They do not consume production sharing links or send notification emails.

| Check                | Evidence / scope                                                                                                                                                       |
| -------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Backend              | 24 checks: SQLite integrity, actual two-process last-use concurrency, CSRF, ownership, bounds, expiration, cleanup, backup/restore, DST, mail deduplication/throttling |
| Browser cryptography | 6 checks: matching translations, authenticated manifests/chunks, password-derived encryption, empty files, private deposit keys and encrypted exports                  |
| Browser workflows    | Mobile 390px and desktop 1440px, real PHP/SQLite and browser crypto; fictitious SSO identity in a test-only router; encrypted file bytes verified after download       |
| Production SSO       | Fresh Microsoft sign-in and both creator actions confirmed by the pilot user                                                                                           |
| Mail                 | One authorized test accepted by Graph and confirmed Delivered in Exchange message trace; no repeat test sent                                                           |
| Public access        | DNS resolves the public address; external HTTPS succeeds; anonymous employee API is denied                                                                             |

The test-only router rejects non-test configuration and is never routed by production Nginx. Unit mail providers are simulated. These tests are not a penetration test or an independent cryptographic audit. OVH DNS-01 remains optional and requires separately supplied restricted credentials; HTTP-01 is the deployed challenge method. Docker health, Graph acceptance and mocked identity checks alone are not end-to-end SSO/delivery proof.
