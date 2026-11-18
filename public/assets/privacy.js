// ---- Operator-specific values (edit these when deploying) -------------------------------------
const OPERATOR = {
  brand: "SecureShare",
  hosting: {
    fr: "SecureShare est exploité par votre organisation sur son propre serveur. Indiquez ici le fournisseur et la région d’hébergement.",
    en: "SecureShare is operated by your organisation on its own server. State the hosting provider and region here.",
    es: "SecureShare lo opera su organización en su propio servidor. Indique aquí el proveedor y la región de alojamiento.",
    sk: "SecureShare prevádzkuje vaša organizácia na vlastnom serveri. Uveďte tu poskytovateľa a región hostingu.",
  },
  contact: {
    fr: "Pour toute question relative aux données personnelles, à leur conservation ou à un incident de sécurité, contactez l’équipe informatique de votre organisation.",
    en: "For any question about personal data, retention or a security incident, contact your organisation’s IT team.",
    es: "Para cualquier consulta sobre datos personales, conservación o un incidente de seguridad, contacte con el equipo informático de su organización.",
    sk: "S otázkami o osobných údajoch, uchovávaní alebo bezpečnostnom incidente sa obráťte na IT tím vašej organizácie.",
  },
};
// -------------------------------------------------------------------------------------------------

const pages = {
  en: {
    title: "Privacy and security",
    back: "Back to SecureShare",
    lead: "SecureShare is built so that the people who run it cannot read what you share. Here is what is protected, what is kept, and what remains your responsibility.",
    glance: [
      ["Encrypted on your device", "Text and files are locked in your browser before they are sent. The server only receives unreadable data."],
      ["Temporary by design", "Every link expires, can be limited to a number of openings, and can be revoked at any time."],
      ["No account needed", "The person you write to only needs the link. Nothing to install, nothing tracked."],
    ],
    sections: [
      ["What the server can and cannot see", "", [
        "<b>Cannot see:</b> your messages and the content of your files. The decryption key is in the part of the link after the # sign, which your browser never sends to the server.",
        "<b>Can see:</b> basic technical information about a link, such as its creator, e-mail recipients, dates, size and status.",
      ]],
      ["Your responsibilities", "", [
        "Protect the <b>complete link</b>: anyone who holds it can open the content within its limits.",
        "Send the <b>password</b> through a <b>different channel</b> than the link.",
        "A recipient may keep a copy of what they download.",
        "Revoke a link as soon as it is no longer needed or was sent by mistake.",
      ]],
      ["E-mail", "", [
        "An e-mail sent from SecureShare contains the full link, including the key. For sensitive content, add a password and give it by another channel.",
        "Notification e-mails never contain files, passwords or the secret link.",
      ]],
      ["Security", "", [
        "Content is encrypted with AES-256 in your browser before it is sent.",
        "Employees sign in with their company account; recipients never access the employee area.",
        "No advertising, no analytics, no third-party trackers.",
      ]],
      ["Hosting", OPERATOR.hosting.en, []],
      ["Good to know", "Deleted data may remain for a short time in protected backups. A lost link cannot be recovered by anyone. SecureShare is a temporary sharing service, not an archive.", []],
      ["Questions", OPERATOR.contact.en, []],
    ],
    table: {
      title: "What is kept, and for how long",
      head: ["Data", "Who can read it", "Kept"],
      rows: [
        ["Encrypted content", "Only holders of the full link", "Until the link expires or is revoked, then deleted automatically"],
        ["Link information and activity history", "Creator and administrators", "For a limited period"],
        ["Backups", "Administrators only; content stays encrypted", "Short-lived, replaced on a rolling basis"],
        ["Language and theme preferences", "Your browser", "Until you clear your browser data"],
      ],
    },
  },
  fr: {
    title: "Confidentialité et sécurité",
    back: "Retour à SecureShare",
    lead: "SecureShare est conçu pour que les personnes qui l’exploitent ne puissent pas lire ce que vous partagez. Voici ce qui est protégé, ce qui est conservé et ce qui reste de votre responsabilité.",
    glance: [
      ["Chiffré sur votre appareil", "Les textes et fichiers sont verrouillés dans votre navigateur avant l’envoi. Le serveur ne reçoit que des données illisibles."],
      ["Temporaire par conception", "Chaque lien expire, peut être limité à un nombre d’ouvertures et peut être révoqué à tout moment."],
      ["Aucun compte requis", "La personne à qui vous écrivez n’a besoin que du lien. Rien à installer, aucun suivi."],
    ],
    sections: [
      ["Ce que le serveur voit ou non", "", [
        "<b>Ne voit pas :</b> vos messages ni le contenu de vos fichiers. La clé de déchiffrement se trouve dans la partie du lien après le signe #, que votre navigateur n’envoie jamais au serveur.",
        "<b>Voit :</b> des informations techniques de base sur un lien, comme son créateur, ses destinataires e-mail, ses dates, sa taille et son statut.",
      ]],
      ["Votre responsabilité", "", [
        "Protégez le <b>lien complet</b> : toute personne qui le possède peut ouvrir le contenu dans ses limites.",
        "Transmettez le <b>mot de passe</b> par un <b>autre canal</b> que le lien.",
        "Un destinataire peut conserver une copie de ce qu’il télécharge.",
        "Révoquez un lien dès qu’il n’est plus utile ou s’il a été envoyé par erreur.",
      ]],
      ["E-mail", "", [
        "Un e-mail envoyé depuis SecureShare contient le lien complet, clé comprise. Pour un contenu sensible, ajoutez un mot de passe et transmettez-le par un autre canal.",
        "Les e-mails de notification ne contiennent jamais de fichier, de mot de passe ni de lien secret.",
      ]],
      ["Sécurité", "", [
        "Le contenu est chiffré en AES-256 dans votre navigateur avant l’envoi.",
        "Les employés se connectent avec leur compte professionnel ; les destinataires n’accèdent jamais à l’espace employé.",
        "Aucune publicité, aucune statistique, aucun traceur tiers.",
      ]],
      ["Hébergement", OPERATOR.hosting.fr, []],
      ["Bon à savoir", "Des données supprimées peuvent subsister brièvement dans des sauvegardes protégées. Un lien perdu ne peut être récupéré par personne. SecureShare est un service de partage temporaire, pas une archive.", []],
      ["Questions", OPERATOR.contact.fr, []],
    ],
    table: {
      title: "Ce qui est conservé, et combien de temps",
      head: ["Donnée", "Qui peut la lire", "Conservation"],
      rows: [
        ["Contenu chiffré", "Uniquement les détenteurs du lien complet", "Jusqu’à l’expiration ou la révocation du lien, puis supprimé automatiquement"],
        ["Informations du lien et historique d’activité", "Le créateur et les administrateurs", "Pendant une durée limitée"],
        ["Sauvegardes", "Administrateurs uniquement ; le contenu reste chiffré", "Courte durée, remplacées en continu"],
        ["Préférences de langue et de thème", "Votre navigateur", "Jusqu’à l’effacement des données du navigateur"],
      ],
    },
  },
  es: {
    title: "Privacidad y seguridad",
    back: "Volver a SecureShare",
    lead: "SecureShare está diseñado para que quienes lo operan no puedan leer lo que usted comparte. Esto es lo que se protege, lo que se conserva y lo que sigue siendo responsabilidad suya.",
    glance: [
      ["Cifrado en su dispositivo", "Los textos y archivos se bloquean en su navegador antes del envío. El servidor solo recibe datos ilegibles."],
      ["Temporal por diseño", "Cada enlace caduca, puede limitarse a un número de aperturas y puede revocarse en cualquier momento."],
      ["Sin cuenta necesaria", "La persona a la que escribe solo necesita el enlace. Nada que instalar, ningún seguimiento."],
    ],
    sections: [
      ["Lo que el servidor puede y no puede ver", "", [
        "<b>No ve:</b> sus mensajes ni el contenido de sus archivos. La clave de descifrado está en la parte del enlace posterior al signo #, que su navegador nunca envía al servidor.",
        "<b>Ve:</b> información técnica básica de un enlace, como su creador, destinatarios de correo, fechas, tamaño y estado.",
      ]],
      ["Su responsabilidad", "", [
        "Proteja el <b>enlace completo</b>: quien lo tenga puede abrir el contenido dentro de sus límites.",
        "Envíe la <b>contraseña</b> por un <b>canal distinto</b> al del enlace.",
        "Un destinatario puede conservar una copia de lo que descarga.",
        "Revoque un enlace en cuanto deje de ser necesario o si se envió por error.",
      ]],
      ["Correo electrónico", "", [
        "Un correo enviado desde SecureShare contiene el enlace completo, incluida la clave. Para contenido sensible, añada una contraseña y comuníquela por otro canal.",
        "Los correos de notificación nunca contienen archivos, contraseñas ni el enlace secreto.",
      ]],
      ["Seguridad", "", [
        "El contenido se cifra con AES-256 en su navegador antes del envío.",
        "Los empleados inician sesión con su cuenta corporativa; los destinatarios nunca acceden al área de empleados.",
        "Sin publicidad, sin analítica, sin rastreadores de terceros.",
      ]],
      ["Alojamiento", OPERATOR.hosting.es, []],
      ["Conviene saber", "Los datos eliminados pueden permanecer brevemente en copias de seguridad protegidas. Nadie puede recuperar un enlace perdido. SecureShare es un servicio de intercambio temporal, no un archivo.", []],
      ["Consultas", OPERATOR.contact.es, []],
    ],
    table: {
      title: "Qué se conserva y durante cuánto tiempo",
      head: ["Dato", "Quién puede leerlo", "Conservación"],
      rows: [
        ["Contenido cifrado", "Solo quien tenga el enlace completo", "Hasta que el enlace caduque o se revoque; después se elimina automáticamente"],
        ["Información del enlace e historial de actividad", "El creador y los administradores", "Durante un período limitado"],
        ["Copias de seguridad", "Solo administradores; el contenido sigue cifrado", "Corta duración, sustituidas de forma continua"],
        ["Preferencias de idioma y tema", "Su navegador", "Hasta que borre los datos del navegador"],
      ],
    },
  },
  sk: {
    title: "Súkromie a bezpečnosť",
    back: "Späť na SecureShare",
    lead: "SecureShare je navrhnutý tak, aby ľudia, ktorí ho prevádzkujú, nemohli čítať to, čo zdieľate. Tu je, čo je chránené, čo sa uchováva a čo zostáva vašou zodpovednosťou.",
    glance: [
      ["Šifrované na vašom zariadení", "Texty a súbory sa pred odoslaním zamknú vo vašom prehliadači. Server prijíma len nečitateľné údaje."],
      ["Dočasné už z princípu", "Každý odkaz vyprší, možno ho obmedziť na počet otvorení a kedykoľvek zrušiť."],
      ["Účet nie je potrebný", "Osoba, ktorej píšete, potrebuje len odkaz. Nič sa neinštaluje a nič sa nesleduje."],
    ],
    sections: [
      ["Čo server vidí a nevidí", "", [
        "<b>Nevidí:</b> vaše správy ani obsah súborov. Dešifrovací kľúč je v časti odkazu za znakom #, ktorú váš prehliadač nikdy neposiela serveru.",
        "<b>Vidí:</b> základné technické informácie o odkaze, napríklad tvorcu, e-mailových príjemcov, dátumy, veľkosť a stav.",
      ]],
      ["Vaša zodpovednosť", "", [
        "Chráňte <b>celý odkaz</b>: kto ho má, môže obsah otvoriť v rámci jeho obmedzení.",
        "<b>Heslo</b> odovzdajte <b>iným kanálom</b> než odkaz.",
        "Príjemca si môže ponechať kópiu stiahnutého obsahu.",
        "Odkaz zrušte, hneď ako ho už nepotrebujete alebo ak bol odoslaný omylom.",
      ]],
      ["E-mail", "", [
        "E-mail odoslaný zo SecureShare obsahuje celý odkaz vrátane kľúča. Pri citlivom obsahu pridajte heslo a odovzdajte ho iným kanálom.",
        "Oznamovacie e-maily nikdy neobsahujú súbory, heslá ani tajný odkaz.",
      ]],
      ["Bezpečnosť", "", [
        "Obsah sa pred odoslaním šifruje v prehliadači pomocou AES-256.",
        "Zamestnanci sa prihlasujú firemným účtom; príjemcovia nikdy nezískajú prístup do zamestnaneckej časti.",
        "Žiadna reklama, analytika ani sledovače tretích strán.",
      ]],
      ["Hosting", OPERATOR.hosting.sk, []],
      ["Dobré vedieť", "Vymazané údaje môžu krátko zostať v chránených zálohách. Stratený odkaz nemôže obnoviť nikto. SecureShare je služba dočasného zdieľania, nie archív.", []],
      ["Otázky", OPERATOR.contact.sk, []],
    ],
    table: {
      title: "Čo sa uchováva a ako dlho",
      head: ["Údaj", "Kto ho môže čítať", "Uchovávanie"],
      rows: [
        ["Šifrovaný obsah", "Len držitelia celého odkazu", "Do vypršania alebo zrušenia odkazu, potom sa automaticky vymaže"],
        ["Informácie o odkaze a história aktivity", "Tvorca a administrátori", "Obmedzenú dobu"],
        ["Zálohy", "Len administrátori; obsah zostáva šifrovaný", "Krátkodobo, priebežne nahrádzané"],
        ["Predvoľby jazyka a motívu", "Váš prehliadač", "Kým nevymažete údaje prehliadača"],
      ],
    },
  },
};

const select = document.querySelector("#language");
document.querySelector("#brand").textContent = OPERATOR.brand;

function el(tag, text, cls) {
  const node = document.createElement(tag);
  if (text) node.textContent = text;
  if (cls) node.className = cls;
  return node;
}

// Only <b>…</b> is supported in the bullet strings; they are static literals from this file.
function richItem(html) {
  const li = document.createElement("li");
  for (const part of html.split(/(<b>.*?<\/b>)/)) {
    if (!part) continue;
    const m = part.match(/^<b>(.*)<\/b>$/);
    if (m) li.append(el("strong", m[1]));
    else li.append(document.createTextNode(part));
  }
  return li;
}

function render(code) {
  const lang = pages[code] ? code : "en";
  const d = pages[lang];
  document.documentElement.lang = lang;
  document.title = d.title + " | SecureShare";
  select.value = lang;
  const host = document.querySelector("#privacy");
  host.replaceChildren();
  host.append(el("h1", d.title), el("p", d.lead, "lead"));

  const glance = el("div", "", "glance");
  for (const [h, t] of d.glance) {
    const c = el("div", "", "glance-item");
    c.append(el("strong", h), el("span", t));
    glance.append(c);
  }
  host.append(glance);

  const tableSection = el("section");
  tableSection.append(el("h2", d.table.title));
  const wrap = el("div", "", "table-wrap");
  const table = document.createElement("table");
  const head = document.createElement("tr");
  for (const h of d.table.head) head.append(el("th", h));
  table.append(head);
  for (const row of d.table.rows) {
    const tr = document.createElement("tr");
    row.forEach((cell, i) => {
      const td = el("td", cell);
      td.dataset.label = d.table.head[i];
      tr.append(td);
    });
    table.append(tr);
  }
  wrap.append(table);
  tableSection.append(wrap);

  d.sections.forEach(([heading, text, bullets], i) => {
    if (i === 1) host.append(tableSection);
    const section = el("section");
    section.append(el("h2", heading));
    if (text) section.append(el("p", text));
    if (bullets.length) {
      const ul = document.createElement("ul");
      for (const b of bullets) ul.append(richItem(b));
      section.append(ul);
    }
    host.append(section);
  });
  const a = el("a", d.back);
  a.href = "/app";
  host.append(a);
  history.replaceState(null, "", "?lang=" + lang);
}
select.addEventListener("change", () => render(select.value));
render(new URLSearchParams(location.search).get("lang") || localStorage.getItem("ss-language") || navigator.language.slice(0, 2));
