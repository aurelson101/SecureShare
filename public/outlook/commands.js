/* Outlook add-in command: opens the SecureShare composer in a dialog and inserts the link in the message. */
const TEXT = {
  fr: "Lien sécurisé (chiffré de bout en bout) :",
  en: "Secure link (end-to-end encrypted):",
  es: "Enlace seguro (cifrado de extremo a extremo):",
  sk: "Zabezpečený odkaz (šifrovaný end-to-end):",
};
const DEPOSIT = {
  fr: "Déposez vos fichiers de façon sécurisée (chiffré de bout en bout) :",
  en: "Upload your files securely (end-to-end encrypted):",
  es: "Suba sus archivos de forma segura (cifrado de extremo a extremo):",
  sk: "Nahrajte súbory bezpečne (šifrované end-to-end):",
};
const escapeHtml = (s) =>
  s.replace(/[&<>"']/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" })[c]);

// Number of recipients already typed in the message (To + Cc): one opening each.
function countRecipients() {
  const item = Office.context.mailbox.item;
  const get = (field) =>
    new Promise((resolve) =>
      field && field.getAsync
        ? field.getAsync((r) => resolve(r.status === "succeeded" ? r.value.length : 0))
        : resolve(0),
    );
  return Promise.all([get(item.to), get(item.cc)]).then(([a, b]) => a + b);
}

function openDialog(event, mode) {
  countRecipients().then((n) => showDialog(event, mode, n));
}
function openSend(event) {
  openDialog(event, "s");
}
function openDeposit(event) {
  openDialog(event, "d");
}

function showDialog(event, mode, n) {
  const url = location.origin + "/app?outlook=1&mode=" + mode + "&n=" + n;
  Office.context.ui.displayDialogAsync(url, { height: mode === "d" ? 60 : 70, width: 36, promptBeforeOpen: false }, (result) => {
    if (result.status !== Office.AsyncResultStatus.Succeeded) {
      event.completed();
      return;
    }
    const dialog = result.value;
    dialog.addEventHandler(Office.EventType.DialogMessageReceived, (arg) => {
      dialog.close();
      let message;
      try {
        message = JSON.parse(arg.message);
      } catch {
        event.completed();
        return;
      }
      const link = message && message.url;
      if (typeof link !== "string" || !link.startsWith(location.origin + "/") || link.length > 1200) {
        event.completed();
        return;
      }
      const lang = String(Office.context.displayLanguage || "fr").slice(0, 2).toLowerCase();
      const html =
        "<p>" + escapeHtml((message.kind === "d" ? DEPOSIT : TEXT)[lang] || TEXT.fr) + ' <a href="' + escapeHtml(link) + '">' + escapeHtml(link) + "</a></p>";
      const opts = { coercionType: Office.CoercionType.Html },
        body = Office.context.mailbox.item.body;
      body.setSelectedDataAsync(html, opts, (r) => {
        if (r.status === Office.AsyncResultStatus.Succeeded) return event.completed();
        body.prependAsync(html, opts, () => event.completed());
      });
    });
    dialog.addEventHandler(Office.EventType.DialogEventReceived, () => event.completed());
  });
}

Office.onReady(() => {});
Office.actions.associate("openDialog", openSend); // earlier manifest name
Office.actions.associate("openSend", openSend);
Office.actions.associate("openDeposit", openDeposit);
