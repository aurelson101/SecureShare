# SecureShare user guide

## Sign in and language

Open your organisation's SecureShare address and choose **Continue with Microsoft**. Complete MFA if requested. The first language follows the browser (French or English); the header selector and theme preference are saved on this browser.

## Send a secret

Choose **Create secure link**. Add a confidential message, files, or both. Enable password protection for sensitive content; choose a long unique password or generate one. Select expiration and the permitted number of retrievals, then create the link. Copy the **complete** link and send it to the intended recipient. Send the password separately. Save the displayed link before leaving: the server cannot reconstruct its key.

The recipient opens the link, enters the password if configured and selects **Reveal and download**. Decryption happens in the browser. Save all required files before closing or reloading the decrypted view. A preview does not consume the link; authorizing a retrieval does. Do not use real confidential data for a demonstration.

## Request a customer deposit

Choose **Create deposit request**. Enter a short non-confidential title/instructions, optional password, expiration and deposit limit. Creation provides two different links:

- **Link to share**: send this to the customer. It permits encrypted submission without an account.
- **Private recovery link**: keep this private. It contains your recovery key and additionally requires your employee account. Never send it to the customer.

The customer selects files/message and submits. Open your private link to recover each received deposit. If sign-in is needed, a separate tab opens so the key is not sent in the Microsoft callback. Return and retry after signing in. Download an encrypted recovery export with a separate strong password if offered; losing both private link and export prevents recovery.

## History and deletion

The home workspace displays your links with previous/next pagination. Revoke an active link to prevent new access. Already authorized transfers may finish during their short session. Expired, consumed and revoked payloads are cleaned automatically, normally within five minutes after eligible sessions end. Never use SecureShare as the only permanent copy of a business document.
