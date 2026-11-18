# Outlook add-in

SecureShare ships a mail add-in (Outlook on the web, new Outlook, classic Outlook on Windows/Mac) that adds a **Secure link** button to the *compose* ribbon. One click opens the SecureShare composer in a dialog (Microsoft sign-in), and **Insert in the e-mail** places the resulting link in the message in the language of Outlook.

Files (served by the application, no authentication so Outlook can load them):

| File | Purpose |
|---|---|
| `public/outlook/manifest.xml` | Add-in manifest (replace every `secret.example.com` with your `PUBLIC_URL` host and generate a new `<Id>` GUID) |
| `public/outlook/commands.html` / `commands.js` | Function file: opens the dialog and inserts the link |
| `public/outlook/icon-*.png` | Ribbon and store icons |

How it works: the button opens `PUBLIC_URL/app?outlook=1`. In that mode the page loads Microsoft's `office.js` (the CSP is relaxed **only** for `?outlook=1` and for `/outlook/*`, see `docker/nginx/routes.conf`) and, once a link is created, shows **Insert in the e-mail**, which sends the link back to Outlook with `Office.context.ui.messageParent`.

## Install for a test user (Exchange Online PowerShell)

```powershell
Connect-ExchangeOnline
New-App -OrganizationApp -Url "https://YOUR_HOST/outlook/manifest.xml" -ProvidedTo SpecificUsers -UserList "user@example.com" -DefaultStateForUser Enabled
```

Everyone: `-ProvidedTo Everyone`. Alternatively use Microsoft 365 admin center → *Integrated apps* → *Upload custom apps* → manifest URL, or let a user sideload it from Outlook → *Get Add-ins* → *My add-ins* → *Add from URL*. Propagation may take minutes to hours; restart Outlook.

The button appears only when **composing** a message (not in the reading pane), under the *SECRET*-named group of the Message tab or in the overflow ("…") menu.

## Limitations

The add-in is a scaffold validated on the server side (manifest well-formed, CSP, dialog page) but should be tested in your tenant and Outlook clients before wide deployment. The inserted link contains the decryption key in its fragment, like any shared link.
