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
const LABEL = {
  s: { fr: "Ouvrir le message sécurisé", en: "Open the secure message", es: "Abrir el mensaje seguro", sk: "Otvoriť zabezpečenú správu" },
  d: { fr: "Déposer vos fichiers", en: "Upload your files", es: "Subir sus archivos", sk: "Nahrať súbory" },
};
const VALID = {
  fr: (d, n) => "Valable jusqu’au " + d + " · " + n + (n > 1 ? " ouvertures" : " ouverture"),
  en: (d, n) => "Valid until " + d + " · " + n + (n > 1 ? " openings" : " opening"),
  es: (d, n) => "Válido hasta el " + d + " · " + n + (n > 1 ? " aperturas" : " apertura"),
  sk: (d, n) => "Platí do " + d + " · počet otvorení: " + n,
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
    // The dialog stays open until the link is in the message; on failure it is told so and shows the link.
    const fail = () => {
      try {
        dialog.messageChild("fail");
      } catch {}
    };
    dialog.addEventHandler(Office.EventType.DialogMessageReceived, (arg) => {
      let message;
      try {
        message = JSON.parse(arg.message);
      } catch {
        return fail();
      }
      const link = message && message.url;
      if (typeof link !== "string" || !link.startsWith(location.origin + "/") || link.length > 1200) return fail();
      const lang = String(Office.context.displayLanguage || "fr").slice(0, 2).toLowerCase(),
        kind = message.kind === "d" ? "d" : "s",
        locale = String(Office.context.displayLanguage || "fr");
      let note = "";
      if (Number.isInteger(message.expires) && Number.isInteger(message.limit) && message.limit > 0 && message.limit <= 1000) {
        let when = "";
        try {
          when = new Date(message.expires * 1000).toLocaleString(locale, { dateStyle: "short", timeStyle: "short" });
        } catch {
          when = new Date(message.expires * 1000).toISOString().slice(0, 16).replace("T", " ");
        }
        note = "<br><small>" + escapeHtml((VALID[lang] || VALID.fr)(when, message.limit)) + "</small>";
      }
      const html =
        "<p>" + escapeHtml((kind === "d" ? DEPOSIT : TEXT)[lang] || TEXT.fr) + '<br><a href="' + escapeHtml(link) + '">' +
        escapeHtml((LABEL[kind][lang] || LABEL[kind].fr)) + "</a>" + note + "</p>";
      const opts = { coercionType: Office.CoercionType.Html },
        body = Office.context.mailbox.item.body,
        done = () => {
          dialog.close();
          event.completed();
        };
      body.setSelectedDataAsync(html, opts, (r) => {
        if (r.status === Office.AsyncResultStatus.Succeeded) return done();
        body.prependAsync(html, opts, (p) => (p.status === Office.AsyncResultStatus.Succeeded ? done() : fail()));
      });
    });
    dialog.addEventHandler(Office.EventType.DialogEventReceived, () => event.completed());
  });
}

Office.onReady(() => {});
Office.actions.associate("openDialog", openSend); // earlier manifest name
Office.actions.associate("openSend", openSend);
Office.actions.associate("openDeposit", openDeposit);
