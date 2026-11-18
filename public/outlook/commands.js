/* Outlook add-in command: opens the SecureShare composer in a dialog and inserts the link in the message. */
const TEXT = {
  fr: "Lien sécurisé (chiffré de bout en bout) :",
  en: "Secure link (end-to-end encrypted):",
  es: "Enlace seguro (cifrado de extremo a extremo):",
  sk: "Zabezpečený odkaz (šifrovaný end-to-end):",
};
const escapeHtml = (s) =>
  s.replace(/[&<>"']/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" })[c]);

function openDialog(event) {
  const url = location.origin + "/app?outlook=1";
  Office.context.ui.displayDialogAsync(url, { height: 85, width: 42, promptBeforeOpen: false }, (result) => {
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
        "<p>" + escapeHtml(TEXT[lang] || TEXT.fr) + ' <a href="' + escapeHtml(link) + '">' + escapeHtml(link) + "</a></p>";
      Office.context.mailbox.item.body.setSelectedDataAsync(html, { coercionType: Office.CoercionType.Html }, () =>
        event.completed(),
      );
    });
    dialog.addEventHandler(Office.EventType.DialogEventReceived, () => event.completed());
  });
}

Office.onReady(() => {});
Office.actions.associate("openDialog", openDialog);
