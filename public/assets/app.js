import * as C from "./crypto.js";
import { messages } from "./i18n.js";
const app = document.querySelector("#app");
let locale =
  localStorage.getItem("ss-language") ||
  ["fr", "es", "sk"].find((l) => (navigator.language || "").toLowerCase().startsWith(l)) ||
  "en";
if (!messages[locale]) locale = "en";
const QUERY = new URLSearchParams(location.search),
  OUTLOOK = QUERY.get("outlook") === "1";
let officeReady = null;
const loadOffice = () =>
  (officeReady ??= new Promise((resolve) => {
    const s = document.createElement("script");
    s.src = "https://appsforoffice.microsoft.com/lib/1/hosted/office.js";
    s.onload = () => window.Office.onReady(() => resolve(true));
    s.onerror = () => resolve(false);
    setTimeout(() => resolve(false), 8000);
    document.head.append(s);
  }));
if (OUTLOOK) loadOffice();
let settings,
  identity = null,
  csrf = "",
  page = 1,
  ownedKey = null;
try {
  for (const key of Object.keys(localStorage))
    if (key.startsWith("ss-rk:")) {
      const saved = JSON.parse(localStorage.getItem(key) || "null");
      if (!saved || Date.now() - saved.t > 90 * 86400000) localStorage.removeItem(key);
    }
} catch {}
const initialFragment = new URLSearchParams(location.hash.slice(1));
if (location.hash)
  history.replaceState(null, "", location.pathname + location.search);
const t = (key) => messages[locale][key] || messages.en[key] || key;
const el = (tag, attrs = {}, ...children) => {
  const node = document.createElement(tag);
  for (const [k, v] of Object.entries(attrs)) {
    if (k === "class") node.className = v;
    else if (k.startsWith("on")) node.addEventListener(k.slice(2), v);
    else if (k in node) node[k] = v;
    else node.setAttribute(k, v);
  }
  for (const child of children.flat())
    if (child !== null && child !== undefined)
      node.append(
        child instanceof Node ? child : document.createTextNode(String(child)),
      );
  return node;
};
const button = (key, fn, cls = "") =>
  el("button", { type: "button", class: cls, onclick: fn }, t(key));
const field = (label, input) => el("label", {}, t(label), input);
function toast(key) {
  const node = document.querySelector("#toast");
  node.textContent = t(key);
  node.classList.add("visible");
  setTimeout(() => node.classList.remove("visible"), 2500);
}
function failure(error, target = app) {
  const box = el(
    "p",
    { class: "error", role: "alert" },
    t(messages.en[error?.message] ? error.message : "error"),
  );
  if (error?.message === "sign_in")
    box.append(
      " ",
      el("a", { href: "/signin", rel: "noopener noreferrer" }, t("signin")),
    );
  target.prepend(box);
}
async function transport(url, options, attempt = 0) {
  const { signal: external, ...rest } = options;
  const response = await fetch(url, {
    cache: "no-store",
    redirect: "error",
    signal: external
      ? AbortSignal.any([AbortSignal.timeout(60000), external])
      : AbortSignal.timeout(60000),
    ...rest,
  });
  if (
    response.status === 429 &&
    attempt < 3 &&
    response.headers.has("Retry-After")
  ) {
    const wait = Math.max(
      1,
      Math.min(60, Number(response.headers.get("Retry-After")) || 5),
    );
    await response.body?.cancel();
    await new Promise((resolve) => setTimeout(resolve, wait * 1000));
    return transport(url, options, attempt + 1);
  }
  return response;
}
async function request(
  url,
  body,
  method = body === undefined ? "GET" : "POST",
  signal,
) {
  const headers = {};
  if (method !== "GET") {
    headers["X-CSRF-Token"] = csrf;
    if (!(body instanceof Uint8Array))
      headers["Content-Type"] = "application/json";
  }
  const response = await transport(url, {
    method,
    signal,
    headers,
    body:
      body === undefined
        ? undefined
        : body instanceof Uint8Array
          ? body
          : JSON.stringify(body),
  });
  const json = await response.json();
  if (!response.ok) throw new Error(json.error || "error");
  return json;
}
const when = (unix) => new Date(unix * 1000).toLocaleString(locale);
function top(title) {
  app.replaceChildren(
    el(
      "div",
      { class: "form-head" },
      button("back", () => location.assign("/app")),
      el("h1", {}, title),
    ),
  );
}
async function copy(text, input) {
  try {
    await navigator.clipboard.writeText(text);
    toast("copied");
  } catch {
    input?.focus();
    input?.select();
    toast("copyManual");
  }
}
const SVG_NS = "http://www.w3.org/2000/svg";
const ICONS = {
  lock: '<rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/>',
  upload:
    '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/>',
  download:
    '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/>',
  check: '<polyline points="20 6 9 17 4 12"/>',
  folder:
    '<path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z"/>',
  file: '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/>',
  shield: '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>',
  chevron: '<polyline points="6 9 12 15 18 9"/>',
  logout:
    '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/>',
  admin:
    '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><polyline points="9 12 11 14 15 10"/>',
  list: '<line x1="8" y1="6" x2="21" y2="6"/><line x1="8" y1="12" x2="21" y2="12"/><line x1="8" y1="18" x2="21" y2="18"/><line x1="3" y1="6" x2="3.01" y2="6"/><line x1="3" y1="12" x2="3.01" y2="12"/><line x1="3" y1="18" x2="3.01" y2="18"/>',
  sliders:
    '<line x1="4" y1="21" x2="4" y2="14"/><line x1="4" y1="10" x2="4" y2="3"/><line x1="12" y1="21" x2="12" y2="12"/><line x1="12" y1="8" x2="12" y2="3"/><line x1="20" y1="21" x2="20" y2="16"/><line x1="20" y1="12" x2="20" y2="3"/><line x1="1" y1="14" x2="7" y2="14"/><line x1="9" y1="8" x2="15" y2="8"/><line x1="17" y1="16" x2="23" y2="16"/>',
  copy: '<rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/>',
};
function icon(name, size = 20) {
  const svg = document.createElementNS(SVG_NS, "svg");
  svg.setAttribute("viewBox", "0 0 24 24");
  svg.setAttribute("width", String(size));
  svg.setAttribute("height", String(size));
  svg.setAttribute("fill", "none");
  svg.setAttribute("stroke", "currentColor");
  svg.setAttribute("stroke-width", "2");
  svg.setAttribute("stroke-linecap", "round");
  svg.setAttribute("stroke-linejoin", "round");
  svg.setAttribute("aria-hidden", "true");
  svg.classList.add("icon-svg");
  svg.innerHTML = ICONS[name] || "";
  return svg;
}
const fmtSize = (bytes) => {
  const units = ["B", "KB", "MB", "GB"];
  let n = bytes,
    u = 0;
  while (n >= 1024 && u < units.length - 1) {
    n /= 1024;
    u++;
  }
  return (
    new Intl.NumberFormat(locale, { maximumFractionDigits: u ? 1 : 0 }).format(
      n,
    ) +
    " " +
    units[u]
  );
};
const extOf = (name) => {
  const m = /\.([A-Za-z0-9]{1,5})$/.exec(name);
  return m ? m[1].toUpperCase() : "";
};
const extClass = (ext) =>
  /^(PNG|JPG|JPEG|GIF|WEBP|SVG|HEIC|BMP|TIFF?)$/.test(ext)
    ? "img"
    : /^(PDF|DOCX?|XLSX?|PPTX?|ODT|ODS|TXT|CSV|RTF|MD)$/.test(ext)
      ? "doc"
      : /^(ZIP|7Z|RAR|TAR|GZ)$/.test(ext)
        ? "zip"
        : "other";
// Only this site's own deposit links become clickable (the "reply" link added by the sender).
function linkified(text) {
  const pre = el("pre", { class: "output-text" }),
    origin = location.origin.replace(/[.*+?^${}()|[\]\\]/g, "\\$&"),
    re = new RegExp("(" + origin + "/d/[A-Za-z0-9_-]{43})", "g");
  text.split(re).forEach((part, i) =>
    pre.append(i % 2 ? el("a", { href: part, rel: "noopener noreferrer" }, part) : document.createTextNode(part)),
  );
  return pre;
}
function fileBadge(name) {
  const ext = extOf(name);
  return el("span", { class: "ext " + extClass(ext) }, ext || "•");
}
function renderAccount() {
  const holder = document.querySelector("#accountMenu");
  document.querySelector("#language").hidden = !!identity;
  if (!identity) {
    holder.replaceChildren(
      el("a", { class: "account-signin", href: "/signin" }, t("signinShort")),
    );
    return;
  }
  const email = identity.email || identity.user || "",
    initials = (email.split("@")[0].match(/[A-Za-z0-9]/g) || ["?"])
      .slice(0, 2)
      .join("")
      .toUpperCase(),
    button = el(
      "button",
      {
        type: "button",
        class: "account-btn",
        "aria-haspopup": "menu",
        "aria-expanded": "false",
        "aria-label": t("menuAccount"),
      },
      el("span", { class: "avatar" }, initials),
      el("span", { class: "account-label" }, email),
      icon("chevron", 16),
    ),
    item = (href, iconName, label) =>
      el(
        "a",
        { role: "menuitem", href, class: "menu-item" },
        icon(iconName, 18),
        label,
      ),
    menu = el(
      "div",
      { class: "menu", role: "menu", hidden: true },
      el(
        "div",
        { class: "menu-head" },
        el("span", { class: "avatar big" }, initials),
        el(
          "div",
          {},
          el("strong", {}, email),
          el(
            "span",
            { class: "role " + (identity.admin ? "admin" : "") },
            t(identity.admin ? "roleAdmin" : "roleUser"),
          ),
        ),
      ),
      el(
        "div",
        { class: "menu-lang", role: "group", "aria-label": t("language") },
        el("span", { class: "menu-label" }, t("language")),
        el(
          "div",
          { class: "seg" },
          ...[
            ["fr", "FR", "Français"],
            ["en", "EN", "English"],
            ["es", "ES", "Español"],
            ["sk", "SK", "Slovenčina"],
          ].map(([code, label, name]) =>
            el(
              "button",
              {
                type: "button",
                class: "seg-btn" + (code === locale ? " active" : ""),
                "aria-pressed": String(code === locale),
                title: name,
                "aria-label": name,
                onclick: () => setLocale(code),
              },
              label,
            ),
          ),
        ),
      ),
      item("/app", "list", t("menuLinks")),
      item("/app?prefs=1", "sliders", t("menuPrefs")),
      identity.admin ? item("/admin", "admin", t("adminOpen")) : null,
      el("hr"),
      item("/signout", "logout", t("menuSignout")),
    );
  const close = () => {
    menu.hidden = true;
    button.setAttribute("aria-expanded", "false");
  };
  button.addEventListener("click", (e) => {
    e.stopPropagation();
    menu.hidden = !menu.hidden;
    button.setAttribute("aria-expanded", String(!menu.hidden));
    if (!menu.hidden) menu.querySelector("a")?.focus();
  });
  menu.addEventListener("keydown", (e) => {
    if (e.key === "Escape") {
      close();
      button.focus();
    }
  });
  renderAccount.off?.();
  const onDocument = (e) => {
    if (!holder.contains(e.target)) close();
  };
  document.addEventListener("click", onDocument);
  renderAccount.off = () => document.removeEventListener("click", onDocument);
  holder.replaceChildren(button, menu);
}
async function setLocale(code) {
  if (!messages[code] || code === locale) return;
  locale = code;
  localStorage.setItem("ss-language", code);
  document.querySelector("#language").value = code;
  if (identity)
    request("/api/employee/profile", { lang: code }, "PUT").catch(() => {});
  await route();
}
async function auth() {
  try {
    identity = await request("/api/employee/me");
    renderAccount();
    return true;
  } catch (error) {
    if (error.message !== "sign_in") throw error;
    identity = null;
    renderAccount();
    return false;
  }
}
function signin(recovery = false) {
  const card = el(
    "section",
    { class: "card narrow" },
    el("h1", {}, t("signin")),
    el("p", {}, t(recovery ? "signinSeparate" : "intro")),
    el(
      "a",
      {
        href: OUTLOOK ? "/oauth2/start?rd=" + encodeURIComponent("/app" + location.search) : "/signin",
        class: "button primary",
        target: recovery ? "_blank" : "_self",
        rel: "noopener noreferrer",
      },
      t("signin"),
    ),
  );
  if (recovery) card.append(button("retry", () => route()));
  app.replaceChildren(card);
}
function prefsPanel() {
  top(t("prefsTitle"));
  const p = identity.prefs || {},
    chk = (name, key, on) =>
      el("label", { class: "check" }, el("input", { type: "checkbox", name, checked: !!on }), t(key)),
    expirySel = el(
      "select",
      { name: "expiry" },
      el("option", { value: "" }, t("prefExpiryNone")),
      ...TTL_CHOICES.map(([value, key]) => el("option", { value, selected: p.expiry === value }, t(key))),
    ),
    usesInput = el("input", { type: "number", name: "uses", min: 1, max: settings.config.maxUses, value: p.uses || "" }),
    status = el("p", { class: "status", role: "status" }),
    form = el(
      "form",
      { class: "card fields narrow" },
      chk("notifyOpened", "prefNotifyOpened", p.notifyOpened),
      chk("digest", "prefDigest", p.digest),
      chk("notifyReuse", "prefNotifyReuse", p.notifyReuse),
      field("prefExpiry", expirySel),
      field("prefUses", usesInput),
      el("small", {}, t("prefUsesHint")),
      el("button", { type: "submit", class: "primary" }, t("settingsSave")),
      status,
    );
  form.addEventListener("submit", async (e) => {
    e.preventDefault();
    form.querySelectorAll(".error").forEach((n) => n.remove());
    const body = {
      notifyOpened: form.elements.notifyOpened.checked,
      digest: form.elements.digest.checked,
      notifyReuse: form.elements.notifyReuse.checked,
      expiry: expirySel.value ? +expirySel.value : null,
      uses: usesInput.value ? +usesInput.value : null,
    };
    try {
      status.textContent = t("busy");
      await request("/api/employee/profile", body, "PUT");
      identity.prefs = { ...identity.prefs, ...body };
      status.textContent = "";
      toast("prefsSaved");
    } catch (err) {
      status.textContent = "";
      failure(err, form);
    }
  });
  app.append(form);
}
async function home() {
  if (!(await auth())) return signin();
  if (QUERY.get("prefs")) return prefsPanel();
  if (OUTLOOK && ["s", "d"].includes(QUERY.get("mode"))) return editor(QUERY.get("mode") === "d");
  app.replaceChildren(
    el(
      "section",
      { class: "hero" },
      el("span", { class: "eyebrow" }, "SecureShare"),
      el("h1", {}, t("title")),
      el("p", { class: "muted" }, t("intro")),
    ),
    el(
      "section",
      { class: "cards" },
      actionCard("send", "sendHelp", icon("lock", 30), false),
      actionCard("deposit", "depositHelp", icon("download", 30), true),
    ),
    el("p", { class: "trust" }, t("security")),
  );
  const pending = OUTLOOK ? null : pendingResume();
  if (pending) app.querySelector(".hero").after(pending);
  await myLinks();
}
function actionCard(title, help, icon, deposit) {
  return el(
    "article",
    { class: "card action-card" },
    el("span", { class: "action-icon", "aria-hidden": "true" }, icon),
    el("h2", {}, t(title)),
    el("p", {}, t(help)),
    button(
      deposit ? "createDeposit" : "create",
      () => editor(deposit),
      deposit ? "blue" : "primary",
    ),
  );
}
const evLabel = (name) =>
  messages[locale]["ev_" + name] || messages.en["ev_" + name] || name;
const rel = (unix) => {
  const s = unix - Date.now() / 1000,
    a = Math.abs(s),
    [v, u] =
      a < 3600
        ? [Math.round(s / 60), "minute"]
        : a < 86400
          ? [Math.round(s / 3600), "hour"]
          : [Math.round(s / 86400), "day"];
  return new Intl.RelativeTimeFormat(locale, { numeric: "auto" }).format(v, u);
};
function dataTable(heads, rows) {
  const body = el("tbody");
  for (const r of rows)
    body.append(
      el(
        "tr",
        {},
        ...r.map((c, i) => el("td", { "data-label": heads[i] }, c)),
      ),
    );
  return el(
    "div",
    { class: "table-wrap" },
    el(
      "table",
      {},
      el("thead", {}, el("tr", {}, ...heads.map((h) => el("th", {}, h)))),
      body,
    ),
  );
}
async function showTimeline(path, host) {
  try {
    const r = await request(path);
    const close = button("close", () => host.replaceChildren());
    host.replaceChildren(
      el(
        "div",
        { class: "card timeline" },
        el("div", { class: "section-title" }, el("h3", {}, t("timeline")), close),
        r.recipients?.length
          ? el(
              "div",
              {},
              el("h4", {}, t("recipientsTitle")),
              dataTable(
                [t("recipient"), t("status"), ""],
                r.recipients.map((x) => [
                  x.email,
                  t("rcpt_" + x.state),
                  x.state === "waiting"
                    ? button(
                        "revokeRecipient",
                        async () => {
                          if (!confirm(t("confirmRevokeRecipient"))) return;
                          try {
                            await request(path.replace(/timeline$/, "recipients/revoke"), { email: x.email });
                            toast("recipientRevokedOk");
                            await showTimeline(path, host);
                          } catch (e) {
                            failure(e, host);
                          }
                        },
                        "danger",
                      )
                    : "",
                ]),
              ),
            )
          : "",
        r.items.length
          ? dataTable(
              [t("created"), t("event"), ...(r.items.some((e) => e.recipient) ? [t("recipient")] : []), t("size")],
              r.items.map((e) => [
                when(e.at),
                evLabel(e.event),
                ...(r.items.some((x) => x.recipient) ? [e.recipient || ""] : []),
                e.bytes ? (e.bytes / 1048576).toFixed(1) + " MB" : "",
              ]),
            )
          : el("p", { class: "empty" }, t("historyEmpty")),
      ),
    );
    host.scrollIntoView({ block: "nearest", behavior: "smooth" });
  } catch (e) {
    failure(e, host);
  }
}
const STATUSES = [
  "ACTIVE",
  "UPLOADING",
  "EXPIRED",
  "REVOKED",
  "CONSUMED",
  "DELETED",
];
const statusFilter = () =>
  el(
    "select",
    { "aria-label": t("status"), class: "filter" },
    el("option", { value: "" }, t("filterAll")),
    ...STATUSES.map((s) => el("option", { value: s }, t(s.toLowerCase()))),
  );
async function myLinks() {
  const [response, hist] = await Promise.all([
    request("/api/employee/links?page=" + page),
    request("/api/employee/history"),
  ]);
  const title = el("div", { class: "section-title" }, el("h2", {}, t("mine"))),
    section = el("section", {}, title);
  if (!response.items.length)
    section.append(el("p", { class: "empty" }, t("empty")));
  else {
    const filter = { value: "" };
    const timeHost = el("div"),
      tbody = el("tbody"),
      table = el(
        "table",
        {},
        el(
          "thead",
          {},
          el(
            "tr",
            {},
            ...["created", "expires", "status", "count", ""].map((x) =>
              el("th", {}, x ? t(x) : ""),
            ),
          ),
        ),
        tbody,
      );
    const act = async (path, body, ok) => {
      try {
        await request(path, body);
        toast(ok);
        await home();
      } catch (e) {
        failure(e, section);
      }
    };
    const extend = (row, seconds) =>
      act(
        "/api/employee/links/" + row.id + "/extend",
        { expiresIn: seconds },
        "extendedOk",
      );
    const draw = () => {
      tbody.replaceChildren();
      for (const row of response.items) {
        if (filter.value && row.status !== filter.value) continue;
        const status = row.status.toLowerCase(),
          live = ["ACTIVE", "UPLOADING"].includes(row.status),
          actions = el("td", { class: "actions" });
        actions.append(
          button("timeline", () =>
            showTimeline("/api/employee/links/" + row.id + "/timeline", timeHost),
          ),
        );
        const received = !!+row.received;
        if (live && received)
          actions.append(
            button("recoverFiles", async () => {
              try {
                const r = await request("/api/employee/links/" + row.id + "/recovery");
                location.assign(r.path);
              } catch (e) {
                failure(e, section);
              }
            }, "primary"),
          );
        if (live && !received)
          actions.append(
            button("addUse", () =>
              act("/api/employee/links/" + row.id + "/uses", { add: 1 }, "usesAddedOk"),
            ),
            ...(row.expires < Date.now() / 1000 + 86400 ? [button("extend24", () => extend(row, 86400))] : []),
            ...(row.expires < Date.now() / 1000 + 604800 ? [button("extend7", () => extend(row, 604800))] : []),
          );
        if (live)
          actions.append(
            button(
              "revoke",
              () =>
                confirm(t(received ? "confirmDeleteReceived" : "confirmRevoke")) &&
                act(
                  "/api/employee/links/" + row.id + "/revoke",
                  {},
                  "revokedOk",
                ),
              "danger",
            ),
          );
        tbody.append(
          el(
            "tr",
            {},
            el(
              "td",
              { "data-label": t("created") },
              row.label ? el("strong", {}, row.label + " · ") : null,
              t(row.kind === "secret" ? "send" : "deposit"),
              el("small", {}, " · " + when(row.created)),
            ),
            el(
              "td",
              { "data-label": t("expires") },
              when(row.expires),
              live ? el("small", {}, " · " + rel(row.expires)) : null,
            ),
            el(
              "td",
              { "data-label": t("status") },
              el(
                "span",
                { class: "badge " + (+row.received ? "consumed" : status) },
                t(+row.received ? "received" : status),
              ),
            ),
            el(
              "td",
              { "data-label": t("count") },
              row.used + " / " + row.max_uses,
            ),
            actions,
          ),
        );
      }
    };
    draw();
    section.append(el("div", { class: "table-wrap" }, table), timeHost);
  }
  const previous = button("previous", async () => {
      page--;
      await home();
    }),
    next = button("next", async () => {
      page++;
      await home();
    });
  previous.disabled = page <= 1;
  next.disabled = !response.hasNext;
  section.append(el("div", { class: "pagination" }, previous, next));
  const history = el(
    "section",
    {},
    el("div", { class: "section-title" }, el("h2", {}, t("history"))),
  );
  if (!hist.items.length)
    history.append(el("p", { class: "empty" }, t("historyEmpty")));
  else
    history.append(
      dataTable(
        [t("created"), t("event"), t("reference")],
        hist.items.map((e) => [when(e.at), evLabel(e.event), e.ref]),
      ),
    );
  if (app.querySelector(".hero")) app.append(section, history);
}
function pager(get, set, load, r) {
  const previous = button("previous", () => {
      set(get() - 1);
      load();
    }),
    next = button("next", () => {
      set(get() + 1);
      load();
    });
  previous.disabled = get() <= 1;
  next.disabled = !r.hasNext;
  return el("div", { class: "pagination" }, previous, next);
}
async function admin() {
  if (!(await auth())) return signin();
  if (!identity.admin) throw new Error("forbidden");
  top(t("adminTitle"));
  const ov = await request("/api/employee/admin/overview"),
    sum = (o) => Object.values(o || {}).reduce((n, x) => n + x, 0),
    kpi = (label, value) =>
      el(
        "div",
        { class: "kpi" },
        el("strong", {}, String(value)),
        el("span", {}, label),
      );
  const wide = el("div");
  wide.append(
    el(
      "div",
      { class: "kpis" },
      kpi(t("active"), ov.status.ACTIVE || 0),
      kpi(t("adminLinks"), sum(ov.status)),
      kpi(
        t("send") + " / " + t("deposit"),
        (ov.kind.secret || 0) + " / " + (ov.kind.deposit || 0),
      ),
      kpi(t("storageLabel"), (ov.storage.usedPercent ?? "?") + " %"),
      kpi(t("ev_link_created") + " (24 h)", ov.events24h.link_created || 0),
    ),
  );
  const ad = ov.adoption || {};
  wide.append(
    el(
      "div",
      { class: "card" },
      el("h3", {}, t("adoptionTitle")),
      el(
        "div",
        { class: "kpis" },
        kpi(t("adoptUsers"), ad.activeUsers ?? 0),
        kpi(t("adoptCreated"), ad.created ?? 0),
        kpi(t("adoptOpened"), ad.openedPct == null ? "—" : ad.openedPct + " %"),
        kpi(t("adoptDelay"), ad.medianHours == null ? "—" : ad.medianHours + " h"),
      ),
    ),
  );
  const hl = ov.health || {},
    mb = (n) => (n / 1048576).toFixed(1) + " MB",
    secStatus = el("p", { class: "status", role: "status" }),
    security = el(
      "div",
      { class: "card" },
      el("h3", {}, t("securityTitle")),
      el(
        "div",
        { class: "kpis" },
        kpi(t("healthDb"), mb(hl.dbBytes || 0)),
        kpi(t("healthData"), mb(hl.dataBytes || 0)),
        kpi(t("healthJobs"), hl.failedJobs || 0),
        kpi(t("healthWorker"), hl.workerAge == null ? "—" : hl.workerAge + " s"),
      ),
      hl.readOnly ? el("p", { class: "error" }, t("readOnlyOn")) : "",
      el(
        "div",
        { class: "actions" },
        button("auditVerify", async () => {
          try {
            const r = await request("/api/employee/admin/audit-verify");
            secStatus.textContent = r.ok
              ? t("auditOk") + " (" + r.checked + ")"
              : t("auditBroken") + " " + when(r.brokenAt);
          } catch (e) {
            failure(e, security);
          }
        }),
        button(
          "revokeAll",
          async () => {
            if (!confirm(t("confirmRevokeAll")) || !confirm(t("confirmRevokeAll2")))
              return;
            try {
              const r = await request("/api/employee/admin/revoke-all", {});
              secStatus.textContent = t("revokedAllOk") + " (" + r.revoked + ")";
              await Promise.all([loadLinks(), loadEvents()]);
            } catch (e) {
              failure(e, security);
            }
          },
          "danger",
        ),
      ),
      secStatus,
    );
  const linksBox = el("div"),
    timeHost = el("div"),
    usersBox = el("div"),
    eventsBox = el("div"),
    q = el("input", {
      type: "search",
      "aria-label": t("search"),
      placeholder: t("search"),
      maxLength: 64,
    }),
    st = statusFilter();
  let lp = 1,
    ep = 1;
  async function loadLinks() {
    const r = await request(
      "/api/employee/admin/links?" +
        new URLSearchParams({ page: lp, status: st.value, q: q.value.trim() }),
    );
    linksBox.replaceChildren(
      dataTable(
        [
          t("owner"),
          t("created"),
          t("expires"),
          t("status"),
          t("count"),
          t("reference"),
          "",
        ],
        r.items.map((l) => [
          l.email || "—",
          t(l.kind === "secret" ? "send" : "deposit") + " · " + when(l.created),
          when(l.expires),
          el(
            "span",
            { class: "badge " + l.status.toLowerCase() },
            t(l.status.toLowerCase()),
          ),
          l.used + " / " + l.max_uses,
          l.id.slice(0, 8),
          el(
            "span",
            { class: "actions" },
            button("timeline", () =>
              showTimeline(
                "/api/employee/admin/links/" + l.id + "/timeline",
                timeHost,
              ),
            ),
            ["ACTIVE", "UPLOADING"].includes(l.status)
            ? button(
                "revoke",
                async () => {
                  if (!confirm(t("confirmRevoke"))) return;
                  try {
                    await request(
                      "/api/employee/admin/links/" + l.id + "/revoke",
                      {},
                    );
                    toast("revokedOk");
                    await Promise.all([loadLinks(), loadEvents()]);
                  } catch (e) {
                    failure(e, linksBox);
                  }
                },
                "danger",
              )
            : "",
          ),
        ]),
      ),
      pager(() => lp, (v) => (lp = v), () => loadLinks().catch((x) => failure(x, linksBox)), r),
    );
  }
  async function loadEvents() {
    const r = await request(
      "/api/employee/admin/events?" +
        new URLSearchParams({ page: ep, q: eq.value.trim(), event: ee.value }),
    );
    eventsBox.replaceChildren(
      dataTable(
        [t("created"), t("event"), t("reference"), t("owner"), t("size")],
        r.items.map((e) => [
          when(e.at),
          evLabel(e.event),
          e.ref,
          e.email || "—",
          e.bytes ? (e.bytes / 1048576).toFixed(1) + " MB" : "",
        ]),
      ),
      pager(() => ep, (v) => (ep = v), () => loadEvents().catch((x) => failure(x, eventsBox)), r),
    );
  }
  const eq = el("input", {
      type: "search",
      "aria-label": t("search"),
      placeholder: t("search"),
      maxLength: 64,
    }),
    ee = el(
      "select",
      { "aria-label": t("event"), class: "filter" },
      el("option", { value: "" }, t("filterAll")),
      ...Object.keys(messages.en)
        .filter((k) => k.startsWith("ev_"))
        .map((k) => el("option", { value: k.slice(3) }, evLabel(k.slice(3)))),
    ),
    evForm = el("form", { class: "toolbar" }, eq, ee, el("button", { type: "submit", class: "primary" }, "OK"));
  evForm.addEventListener("submit", (e) => {
    e.preventDefault();
    ep = 1;
    loadEvents().catch((x) => failure(x, eventsBox));
  });
  ee.addEventListener("change", () => evForm.requestSubmit());
  const uq = el("input", {
    type: "search",
    "aria-label": t("search"),
    placeholder: t("search"),
    maxLength: 64,
  });
  async function loadUsers() {
    const r = await request(
      "/api/employee/admin/users?" + new URLSearchParams({ q: uq.value.trim() }),
    );
    const act = async (path, body, ok) => {
      try {
        await request(path, body);
        toast(ok);
        await Promise.all([loadUsers(), loadLinks(), loadEvents()]);
      } catch (e) {
        failure(e, usersBox);
      }
    };
    usersBox.replaceChildren(
      dataTable(
        [t("owner"), t("adminLinks"), t("active"), t("volume"), t("created"), t("status"), ""],
        r.items.map((u) => [
          u.email,
          u.total,
          u.active || 0,
          ((u.bytes || 0) / 1048576).toFixed(1) + " MB",
          u.last ? when(u.last) : "—",
          el(
            "span",
            { class: "badge " + (u.blocked ? "revoked" : "active") },
            t(u.blocked ? "blockedLabel" : "active"),
          ),
          el(
            "span",
            { class: "actions" },
            button("viewLinks", () => {
              q.value = u.email;
              st.value = "";
              lp = 1;
              loadLinks().catch((x) => failure(x, linksBox));
              show("links");
            }),
            u.owner === identity.user
              ? ""
              : button(
              u.blocked ? "unblockUser" : "blockUser",
              () =>
                confirm(t(u.blocked ? "confirmUnblock" : "confirmBlock")) &&
                act(
                  "/api/employee/admin/users/block",
                  { owner: u.owner, blocked: !u.blocked },
                  u.blocked ? "unblockedOk" : "blockedOk",
                ),
              u.blocked ? "" : "danger",
            ),
            u.owner === identity.user
              ? ""
              : button(
              "deleteUser",
              () =>
                confirm(t("confirmDeleteUser")) &&
                confirm(t("confirmRevokeAll2")) &&
                act(
                  "/api/employee/admin/users/delete",
                  { owner: u.owner },
                  "userDeletedOk",
                ),
              "danger",
            ),
          ),
        ]),
      ),
    );
  }
  const usersForm = el(
    "form",
    { class: "toolbar" },
    uq,
    el("button", { type: "submit", class: "primary" }, "OK"),
  );
  usersForm.addEventListener("submit", (e) => {
    e.preventDefault();
    loadUsers().catch((x) => failure(x, usersBox));
  });
  const search = el(
    "form",
    { class: "toolbar" },
    q,
    st,
    el("button", { type: "submit", class: "primary" }, "OK"),
  );
  search.addEventListener("submit", (e) => {
    e.preventDefault();
    lp = 1;
    loadLinks().catch((x) => failure(x, linksBox));
  });
  st.addEventListener("change", () => search.requestSubmit());
  const days = ov.daily || [],
    peak = Math.max(1, ...days.map((d) => d.n)),
    chart = el(
      "div",
      { class: "card chart" },
      el("h3", {}, t("chartTitle")),
      el(
        "div",
        { class: "bars", role: "img", "aria-label": t("chartTitle") },
        ...days.map((d) => {
          const fill = el("span");
          fill.style.height = Math.round((d.n / peak) * 100) + "%";
          return el("div", { class: "bar", title: d.day + " : " + d.n }, fill, el("small", {}, d.day.slice(8)));
        }),
      ),
    );
  wide.append(chart, security);
  const panes = {
      overview: wide,
      users: el("div", {}, usersForm, usersBox),
      links: el("div", {}, search, linksBox, timeHost),
      audit: el("div", {}, evForm, eventsBox),
      settings: settingsPanel(await request("/api/employee/admin/settings")),
    },
    nav = el("nav", { class: "admin-nav", "aria-label": t("adminTitle") }),
    show = (name) => {
      for (const [k, n] of Object.entries(panes)) n.hidden = k !== name;
      for (const b of nav.children)
        b.setAttribute("aria-current", b.dataset.pane === name ? "page" : "false");
      history.replaceState(null, "", "#" + name);
    };
  for (const k of Object.keys(panes))
    nav.append(
      el(
        "button",
        { type: "button", class: "nav-item", "data-pane": k, onclick: () => show(k) },
        t("nav_" + k),
      ),
    );
  app.append(
    el("div", { class: "admin-layout" }, nav, el("div", { class: "admin-content" }, ...Object.values(panes))),
  );
  show(panes[location.hash.slice(1)] ? location.hash.slice(1) : "overview");
  await Promise.all([loadLinks(), loadEvents(), loadUsers()]);
}
async function qrNode(url) {
  const { qrSvg } = await import("./qr.js"),
    svg = qrSvg(url, 5);
  svg.setAttribute("aria-label", t("qrCode"));
  svg.classList.add("qr");
  return el(
    "div",
    { class: "qr-box" },
    svg,
    el("p", { class: "muted" }, t("qrHelp")),
  );
}
function qrBlock(url) {
  const holder = el("div"),
    toggle = button("qrShow", async () => {
      if (holder.childElementCount) {
        holder.replaceChildren();
        return;
      }
      try {
        holder.append(await qrNode(url));
      } catch (e) {
        failure(e, holder);
      }
    });
  return el("div", {}, toggle, holder);
}
function settingsPanel(data) {
  const v = data.values,
    form = el("form", { class: "card fields settings" }),
    num = (key, label) =>
      field(
        label,
        el("input", {
          type: "number",
          name: key,
          min: data.bounds[key][0],
          max: data.bounds[key][1],
          value: v[key],
          required: true,
        }),
      ),
    txt = (key, label, max, req = true) =>
      field(
        label,
        el("input", { type: "text", name: key, maxLength: max, value: v[key], required: req }),
      ),
    chk = (key, label) =>
      el(
        "label",
        { class: "check" },
        el("input", { type: "checkbox", name: key, checked: !!v[key] }),
        t(label),
      );
  let logo;
  const preview = el("img", {
      class: "logo-preview",
      alt: "",
      hidden: !v.logo,
      src: v.logo ? "/api/public/logo?v=" + Date.now() : "",
      height: 40,
    }),
    logoInput = el("input", { type: "file", accept: "image/png,image/jpeg,image/webp,image/svg+xml" }),
    removeLogo = button("settingsLogoRemove", () => {
      logo = "";
      preview.hidden = true;
      logoInput.value = "";
    });
  logoInput.addEventListener("change", () => {
    const f = logoInput.files[0];
    if (!f) return;
    if (!/^image\/(png|jpeg|webp|svg\+xml)$/.test(f.type) || f.size > 140000)
      return failure(new Error("invalid_request"), form);
    const reader = new FileReader();
    reader.onload = () => {
      logo = reader.result;
      preview.src = logo;
      preview.hidden = false;
    };
    reader.readAsDataURL(f);
  });
  const accent = el("input", { type: "color", name: "accent", value: v.accent }),
    status = el("p", { class: "status", role: "status" });
  const siemMode = el(
      "select",
      { name: "siemMode" },
      ...[
        ["off", "siemOff"],
        ["webhook", "siemWebhook"],
        ["syslog-udp", "siemSyslogUdp"],
        ["syslog-tcp", "siemSyslogTcp"],
      ].map(([value, key]) => el("option", { value, selected: v.siemMode === value }, t(key))),
    ),
    siemTarget = el("input", {
      type: "text",
      name: "siemTarget",
      maxLength: 300,
      value: v.siemTarget,
      autocomplete: "off",
      spellcheck: false,
    }),
    siemSecret = el("input", {
      type: "password",
      name: "siemSecret",
      maxLength: 200,
      autocomplete: "new-password",
      placeholder: v.siemSecret ? "••••••••" : "",
    }),
    siemClear = el("input", { type: "checkbox", name: "siemSecretClear" }),
    siemTest = button("siemTest", async () => {
      form.querySelectorAll(".error").forEach((n) => n.remove());
      status.textContent = t("busy");
      try {
        await request("/api/employee/admin/siem/test", {});
        status.textContent = "✓ " + t("siemTestOk");
      } catch (err) {
        status.textContent = "";
        failure(err, form);
      }
    });
  const domMode = el(
      "select",
      { name: "mailDomainMode" },
      ...[
        ["off", "mailDomainOff"],
        ["allow", "mailDomainAllow"],
        ["deny", "mailDomainDeny"],
      ].map(([value, key]) => el("option", { value, selected: v.mailDomainMode === value }, t(key))),
    ),
    domList = el("textarea", { name: "mailDomains", rows: 3, maxLength: 4000, spellcheck: false }),
    signature = el("textarea", { name: "mailSignature", rows: 2, maxLength: 300 });
  domList.value = v.mailDomains || "";
  signature.value = v.mailSignature || "";
  form.append(
    el("h3", {}, t("settingsBranding")),
    txt("appName", "settingsAppName", 40),
    txt("organisation", "settingsOrganisation", 60, false),
    txt("mailFromName", "settingsMailFrom", 60),
    field("settingsAccent", accent),
    el("div", { class: "logo-row" }, field("settingsLogo", logoInput), preview, removeLogo),
    el("h3", {}, t("settingsLimits")),
    el(
      "div",
      { class: "row" },
      num("maxFileMB", "settingsMaxFile"),
      num("maxFiles", "settingsMaxFiles"),
    ),
    el(
      "div",
      { class: "row" },
      num("maxLinkMB", "settingsMaxLink"),
      num("maxUses", "settingsMaxUses"),
    ),
    el(
      "div",
      { class: "row" },
      num("storageQuotaGB", "settingsQuota"),
      num("userQuotaMB", "settingsUserQuota"),
      num("archiveLimit", "settingsArchive"),
    ),
    num("eventRetentionDays", "settingsRetention"),
    chk("zip", "settingsZip"),
    chk("folders", "settingsFolders"),
    chk("readOnly", "settingsReadOnly"),
    el("h3", {}, t("settingsMessages")),
    field("mailDomainMode", domMode),
    field("mailDomains", domList),
    field("mailSignature", signature),
    el("h3", {}, t("settingsSiem")),
    el("small", {}, t("siemHelp")),
    field("siemMode", siemMode),
    field("siemTarget", siemTarget),
    field("siemSecret", siemSecret),
    v.siemSecret ? el("label", { class: "check" }, siemClear, t("siemSecretClear")) : "",
    siemTest,
    el("button", { type: "submit", class: "primary" }, t("settingsSave")),
    status,
  );
  form.addEventListener("submit", async (e) => {
    e.preventDefault();
    form.querySelectorAll(".error").forEach((n) => n.remove());
    const body = {};
    for (const k of Object.keys(data.bounds)) body[k] = Number(form.elements[k].value);
    for (const k of ["appName", "organisation", "mailFromName"]) body[k] = form.elements[k].value.trim();
    body.accent = accent.value;
    body.zip = form.elements.zip.checked;
    body.folders = form.elements.folders.checked;
    body.readOnly = form.elements.readOnly.checked;
    body.mailDomainMode = domMode.value;
    body.mailDomains = domList.value;
    body.mailSignature = signature.value.trim();
    body.siemMode = siemMode.value;
    body.siemTarget = siemTarget.value.trim();
    if (siemSecret.value) body.siemSecret = siemSecret.value;
    if (siemClear.checked) body.siemSecretClear = true;
    if (logo !== undefined) body.logo = logo;
    try {
      status.textContent = t("busy");
      await request("/api/employee/admin/settings", body, "PUT");
      toast("settingsSaved");
      setTimeout(() => location.reload(), 900);
    } catch (err) {
      status.textContent = "";
      failure(err, form);
    }
  });
  return form;
}
const IMAGE_TYPES = ["image/png", "image/jpeg", "image/gif", "image/webp"];
function imagePreview(file, mime) {
  return new Promise((resolve) => {
    const reader = new FileReader();
    reader.onload = () =>
      resolve(el("img", { class: "preview", alt: file.name, src: reader.result }));
    reader.onerror = () => resolve(null);
    reader.readAsDataURL(new Blob([file.blob], { type: mime }));
  });
}
function applyBranding(b) {
  if (!b) return;
  document.title = b.name;
  const brand = document.querySelector(".brand");
  if (b.name !== "SecureShare") brand.querySelector("span").textContent = b.name;
  if (b.logo) {
    const img = brand.querySelector("img");
    img.src = b.logo;
    img.removeAttribute("width");
    img.height = 38;
  }
  if (b.accent.toLowerCase() !== "#0475bb")
    document.documentElement.style.setProperty("--teal", b.accent);
}
function passwordFields() {
  const enabled = el("input", { type: "checkbox" }),
    input = el("input", {
      type: "password",
      autocomplete: "new-password",
      "aria-label": t("passwordInput"),
      minLength: 12,
      maxLength: 128,
    }),
    feedback = el("small");
  const show = el("input", {
    type: "checkbox",
    onchange: () => (input.type = show.checked ? "text" : "password"),
  });
  const group = el(
    "div",
    { hidden: true },
    el(
      "div",
      { class: "password-row" },
      input,
      button("generate", () => {
        input.value = C.url64(C.random(18));
        feedback.textContent = t("strong");
      }),
      button("copy", async () => {
        await copy(input.value, input);
      }),
    ),
    el("label", { class: "check" }, show, t("show")),
    feedback,
  );
  input.addEventListener(
    "input",
    () =>
      (feedback.textContent = t(input.value.length >= 16 ? "strong" : "weak")),
  );
  enabled.addEventListener("change", () => {
    group.hidden = !enabled.checked;
    input.required = enabled.checked;
  });
  return {
    node: el(
      "div",
      {},
      el("label", { class: "check" }, enabled, t("password")),
      group,
    ),
    enabled,
    input,
  };
}
async function walkEntry(entry, path, out) {
  if (entry.isFile) {
    const file = await new Promise((res, rej) => entry.file(res, rej));
    if (path)
      Object.defineProperty(file, "webkitRelativePath", {
        value: path + file.name,
      });
    out.push(file);
    return;
  }
  const reader = entry.createReader();
  for (;;) {
    const batch = await new Promise((res, rej) =>
      reader.readEntries(res, rej),
    );
    if (!batch.length) break;
    for (const child of batch)
      await walkEntry(child, path + entry.name + "/", out);
  }
}
function attachments() {
  let files = [];
  const list = el("ul", { class: "file-list" }),
    totals = el("p", { class: "totals", "aria-live": "polite" }),
    input = el("input", {
      type: "file",
      multiple: true,
      class: "sr-only",
      tabindex: -1,
      "aria-label": t("files"),
    }),
    folder = el("input", {
      type: "file",
      multiple: true,
      webkitdirectory: true,
      class: "sr-only",
      tabindex: -1,
      "aria-label": t("addFolder"),
    }),
    zip = el("input", { type: "checkbox" }),
    zipName = el("input", {
      type: "text",
      maxLength: 80,
      value: "secureshare.zip",
      "aria-label": t("zipName"),
    }),
    zipBox = el(
      "div",
      { class: "zip-opt", hidden: true },
      el("label", { class: "check" }, zip, t("zipPack")),
      zipName,
    ),
    folderOk = settings.config.folders && settings.config.zip;
  const packing = () =>
    settings.config.zip &&
    files.length > 0 &&
    (zip.checked || files.some((f) => f.webkitRelativePath));
  function add(incoming, fromFolder = false) {
    const cap = settings.config.zip ? 500 : settings.config.maxFiles;
    for (const f of incoming) {
      if (f.size > settings.config.maxFileBytes || files.length >= cap) {
        failure(new Error("too_large"), list);
        continue;
      }
      files.push(f);
    }
    if (fromFolder && settings.config.zip) zip.checked = true;
    draw();
  }
  function draw() {
    list.replaceChildren();
    const forced = files.some((f) => f.webkitRelativePath),
      total = files.reduce((n, f) => n + f.size, 0);
    zip.disabled = forced;
    if (forced) zip.checked = true;
    zipBox.hidden = !settings.config.zip || files.length < 2;
    totals.textContent = files.length
      ? files.length + " " + t("filesTotal") + " · " + fmtSize(total)
      : "";
    files.forEach((f, i) =>
      list.append(
        el(
          "li",
          {},
          fileBadge(f.name),
          el(
            "div",
            { class: "file-info" },
            el("strong", {}, f.webkitRelativePath || f.name),
            el("small", {}, fmtSize(f.size)),
          ),
          el(
            "button",
            {
              type: "button",
              class: "icon-btn",
              "aria-label": t("remove") + " " + f.name,
              onclick: () => {
                files.splice(i, 1);
                draw();
              },
            },
            "×",
          ),
        ),
      ),
    );
  }
  input.addEventListener("change", () => {
    add(input.files);
    input.value = "";
  });
  folder.addEventListener("change", () => {
    add(folder.files, true);
    folder.value = "";
  });
  const zone = el(
    "div",
    { class: "dropzone" },
    el("div", { class: "dz-icon" }, icon("upload", 30)),
    el("p", { class: "dz-title" }, t("dzTitle")),
    el(
      "div",
      { class: "dz-actions" },
      el(
        "button",
        { type: "button", class: "primary", onclick: () => input.click() },
        icon("file", 18),
        t("dzChoose"),
      ),
      folderOk
        ? el(
            "button",
            { type: "button", onclick: () => folder.click() },
            icon("folder", 18),
            t("dzFolder"),
          )
        : null,
    ),
    el(
      "small",
      {},
      `${Math.round(settings.config.maxFileBytes / 1048576)} ${t("unit")} / ${settings.config.maxFiles} ${t("fileCount")}`,
    ),
    input,
    folder,
  );
  zone.addEventListener("dragover", (e) => {
    e.preventDefault();
    zone.classList.add("drag");
  });
  zone.addEventListener("dragleave", () => zone.classList.remove("drag"));
  zone.addEventListener("drop", async (e) => {
    e.preventDefault();
    zone.classList.remove("drag");
    const items = e.dataTransfer.items,
      entries =
        items && items.length && items[0].webkitGetAsEntry
          ? [...items].map((i) => i.webkitGetAsEntry()).filter(Boolean)
          : null;
    if (!entries) return add(e.dataTransfer.files);
    const found = [];
    try {
      for (const entry of entries) await walkEntry(entry, "", found);
    } catch (err) {
      return failure(err, list);
    }
    add(found, found.some((f) => f.webkitRelativePath));
  });
  return {
    node: el("div", { class: "attachments" }, zone, list, totals, zipBox),
    get: () => files,
    async pack() {
      if (!packing()) {
        if (files.length > settings.config.maxFiles)
          throw new Error("too_large");
        return files;
      }
      const { makeZip } = await import("./zip.js"),
        blob = await makeZip(
          files.map((f) => ({
            name: f.webkitRelativePath || f.name,
            file: f,
          })),
        );
      if (blob.size > settings.config.maxFileBytes)
        throw new Error("too_large");
      let name = (zipName.value.trim() || "secureshare.zip").replace(
        /[\\/]/g,
        "_",
      );
      if (!/\.zip$/i.test(name)) name += ".zip";
      return [new File([blob], name, { type: "application/zip" })];
    },
  };
}
function textField() {
  const input = el("textarea", {
      maxLength: 64000,
      rows: 5,
      "aria-label": t("text"),
      placeholder: t("textPlaceholder"),
    }),
    counter = el("small", { class: "counter" }, "0 / 64 000");
  input.addEventListener(
    "input",
    () =>
      (counter.textContent =
        new Intl.NumberFormat(locale).format(input.value.length) + " / 64 000"),
  );
  return { input, node: el("div", { class: "textfield" }, input, counter) };
}
const step = (n, key, ...children) =>
  el(
    "section",
    { class: "step" },
    el("h2", {}, el("span", { class: "num" }, String(n)), t(key)),
    ...children,
  );
function externalPage(kind, meta, main) {
  const b = settings.branding || {},
    info = el(
      "aside",
      { class: "ext-info" },
      el(
        "div",
        { class: "ext-badge" },
        icon("lock", 16),
        t(kind === "d" ? "extDepositBadge" : "extRevealBadge"),
      ),
      el(
        "h1",
        {},
        meta.title || t(kind === "d" ? "extDepositTitle" : "extRevealTitle"),
      ),
      b.organisation
        ? el("p", { class: "muted" }, t("extFrom") + " " + b.organisation)
        : null,
      meta.instructions
        ? el("div", { class: "notice" }, meta.instructions)
        : null,
      el(
        "ul",
        { class: "trust-list" },
        ...["extTrust1", "extTrust2", "extTrust3"].map((k) =>
          el("li", {}, icon("check", 16), t(k)),
        ),
      ),
      el(
        "p",
        { class: "ext-meta" },
        el("small", {}, t("expires") + " : " + when(meta.expires) + " · " + rel(meta.expires)),
      ),
    );
  app.replaceChildren(
    el("div", { class: "external" }, info, el("div", { class: "ext-main" }, main)),
  );
}
function depositPage(meta, token) {
  if (meta.remaining <= 0) throw new Error("quota");
  const text = textField(),
    files = attachments(),
    password = el("input", {
      type: "password",
      autocomplete: "current-password",
      maxLength: 128,
      "aria-label": t("passwordInput"),
    }),
    progress = el("progress", { max: 100, value: 0, hidden: true }),
    cancelBtn = el(
      "button",
      { type: "button", class: "danger", hidden: true, onclick: () => ctl?.abort() },
      t("cancel"),
    ),
    status = el("p", { class: "status", role: "status" }),
    submit = el(
      "button",
      { type: "submit", class: "primary big" },
      icon("lock", 20),
      t("extSend"),
    ),
    form = el(
      "form",
      { class: "card ext-form" },
      step(1, "extYourMessage", text.node),
      step(2, "extYourFiles", files.node),
      meta.crypto.password
        ? step(3, "extPassword", field("passwordInput", password))
        : null,
      submit,
      progress,
      cancelBtn,
      status,
    );
  let ctl = null,
    rs = {};
  form.addEventListener("submit", async (e) => {
    e.preventDefault();
    if (submit.disabled) return;
    form.querySelectorAll(".error").forEach((n) => n.remove());
    submit.disabled = true;
    try {
      if (!rs.args) {
        if (!text.input.value.trim() && !files.get().length)
          throw new Error("noContent");
        status.textContent = t("extEncrypting");
        const proof = meta.crypto.password
            ? await C.accessProof(password.value, C.unb64(meta.crypto.salt))
            : undefined,
          wrapped = await C.wrapDeposit(meta.crypto.publicKey);
        rs.args = [wrapped.key, await files.pack(), text.input.value, proof, wrapped.wrappedKey];
      }
      progress.hidden = false;
      cancelBtn.hidden = false;
      ctl = new AbortController();
      const id = await pushPayload(
        "/api/public/links/" + token + "/uploads",
        rs.args[0],
        rs.args[1],
        rs.args[2],
        rs.args[3],
        rs.args[4],
        progressUi(progress, status),
        ctl.signal,
        rs,
      );
      form.replaceChildren(
        el(
          "div",
          { class: "success" },
          el("div", { class: "success-icon" }, icon("check", 36)),
          el("h2", {}, t("extDoneTitle")),
          el("p", {}, t("extDoneText")),
          el(
            "p",
            { class: "receipt" },
            t("extRef") + " " + String(id).slice(0, 8).toUpperCase() + " · " + when(Date.now() / 1000),
          ),
          button("extAnother", () => location.reload(), "primary"),
        ),
      );
    } catch (error) {
      cancelBtn.hidden = true;
      if (canResume(rs, error, ctl?.signal)) {
        submit.disabled = false;
        progress.hidden = true;
        status.textContent = t("uploadInterrupted");
        return;
      }
      rs = {};
      if (ctl?.signal.aborted) {
        submit.disabled = false;
        status.textContent = t("cancelled");
        progress.hidden = true;
        ctl = null;
        return;
      }
      failure(error, form);
      submit.disabled = false;
      status.textContent = "";
      progress.hidden = true;
    }
  });
  externalPage("d", meta, form);
}
function revealPage(meta, token) {
  const raw = initialFragment.get("k");
  if (!raw) throw new Error("invalid_key");
  const fragment = C.fromUrl(raw);
  if (fragment.length !== 32) throw new Error("invalid_key");
  history.replaceState(null, "", location.pathname);
  const password = el("input", {
      type: "password",
      autocomplete: "current-password",
      maxLength: 128,
      "aria-label": t("passwordInput"),
    }),
    submit = el(
      "button",
      { type: "submit", class: "primary big" },
      icon("download", 20),
      t("reveal"),
    ),
    form = el(
      "form",
      { class: "card ext-form" },
      el("h2", { class: "reveal-title" }, icon("lock", 22), t("extRevealTitle")),
      el("p", { class: "muted" }, t("extRevealHelp")),
      meta.crypto.password ? field("passwordInput", password) : null,
      submit,
    );
  let pending = null;
  form.addEventListener("submit", async (e) => {
    e.preventDefault();
    if (submit.disabled) return;
    form.querySelectorAll(".error").forEach((n) => n.remove());
    submit.disabled = true;
    try {
      const proof = meta.crypto.password
          ? await C.accessProof(password.value, C.unb64(meta.crypto.salt))
          : undefined,
        key = await C.rootKey(
          fragment,
          C.unb64(meta.crypto.salt),
          meta.crypto.password ? password.value : "",
        );
      pending ||= await request("/api/public/links/" + token + "/retrieve", {
        proof,
      });
      await retrieve(pending.transferToken, key, form);
    } catch (error) {
      failure(error, form);
      submit.disabled = false;
    }
  });
  externalPage("s", meta, form);
}
async function recoveryPage(meta, token) {
  top(t("recovery"));
  const form = el("form", { class: "card narrow fields" });
  if (meta.title) form.append(el("h2", {}, meta.title));
  if (meta.instructions)
    form.append(el("p", { class: "notice" }, meta.instructions));
  form.append(
    el("p", { class: "muted" }, t("privateNotice")),
    el("small", {}, t("expires") + ": " + when(meta.expires)),
  );
  let privateKey;
  try {
    const raw = initialFragment.get("j");
    if (raw) privateKey = JSON.parse(new TextDecoder().decode(C.fromUrl(raw)));
  } catch {
    throw new Error("invalid_key");
  }
  history.replaceState(null, "", location.pathname);
  if (!privateKey) {
    try {
      const saved = JSON.parse(localStorage.getItem("ss-rk:" + token) || "null");
      if (saved?.k) privateKey = saved.k;
    } catch {}
  }
  function drawDeposits() {
    form.replaceChildren(el("p", { class: "notice warning" }, t("lost")));
    if (!meta.submissions.length) form.append(el("p", {}, t("noDeposits")));
    for (const row of meta.submissions) {
      let pending = null;
      const b = button(
        "receive",
        async () => {
          b.disabled = true;
          try {
            const key = await C.unwrapDeposit(privateKey, row.wrapped_key);
            pending ||= await request(
              "/api/employee/links/" + token + "/retrieve",
              { uploadId: row.id },
            );
            await retrieve(pending.transferToken, key, form);
          } catch (error) {
            failure(error, form);
            b.disabled = false;
          }
        },
        "primary",
      );
      b.disabled = row.used >= 1;
      form.append(el("div", {}, el("small", {}, when(row.created)), b));
    }
  }
  if (!privateKey) {
    const file = el("input", {
        type: "file",
        accept: ".json,application/json",
      }),
      pass = el("input", { type: "password" });
    form.append(field("keyFile", file), field("recoveryPassword", pass));
    form.append(
      button("importKey", async () => {
        try {
          privateKey = await C.importRecovery(
            await file.files[0].text(),
            pass.value,
          );
          drawDeposits();
        } catch {
          failure(new Error("invalid_key"), form);
        }
      }),
    );
  } else drawDeposits();
  app.append(form);
}
async function receive(kind, token) {
  const employee = kind === "r";
  if (employee && !(await auth())) return signin(true);
  const meta = await request(
    "/api/" + (employee ? "employee" : "public") + "/links/" + token,
  );
  if (kind === "d") return depositPage(meta, token);
  if (kind === "s") return revealPage(meta, token);
  return recoveryPage(meta, token);
}
const fetched = new Map();
async function retrieve(token, key, form) {
  const output = await request("/api/public/transfers/" + token + "/manifest");
  let manifest;
  try {
    manifest = await C.decryptManifest(key, output.manifest);
  } catch {
    throw new Error("invalid_payload");
  }
  if (manifest.files.length > 500) throw new Error("invalid_payload");
  for (const meta of manifest.files) {
    if (
      !Number.isSafeInteger(meta.size) ||
      meta.size < 0 ||
      meta.size > 1073741824 ||
      meta.chunks !== Math.max(1, Math.ceil(meta.size / C.CHUNK)) ||
      !/^\w{32}$/.test(meta.id)
    )
      throw new Error("invalid_payload");
  }
  const total = manifest.files.reduce((n, m) => n + m.chunks, 0),
    bar = el("progress", { max: 100, value: 0 }),
    note = el("p", { class: "status", role: "status" }),
    tick = progressUi(bar, note),
    sleep = (ms) => new Promise((r) => setTimeout(r, ms)),
    have = fetched.get(token) || fetched.set(token, new Map()).get(token),
    results = [];
  // Chunks already received by an earlier attempt are kept: a retry only fetches the missing ones.
  let finished = have.size;
  if (total > 8) form.append(bar, note);
  try {
    for (const meta of manifest.files) {
      // One chunk: retried on network errors and server hiccups, fatal when the transfer is gone.
      const get = async (i) => {
        const cached = have.get(meta.id + ":" + i);
        if (cached) return cached;
        for (let attempt = 0; ; attempt++) {
          let buffer;
          try {
            const response = await transport("/api/public/transfers/" + token + "/" + meta.id + "/" + i, {});
            if (response.status === 404 || response.status === 410) throw new Error("unavailable");
            if (!response.ok) throw new Error("retry");
            buffer = await response.arrayBuffer();
          } catch (e) {
            if (e.message === "unavailable" || attempt >= 9) throw new Error("unavailable");
            while (!navigator.onLine) await sleep(1000);
            await sleep(Math.min(30000, 500 * 2 ** attempt));
            continue;
          }
          try {
            const blob = new Blob([await C.decryptChunk(key, meta, i, buffer)]);
            have.set(meta.id + ":" + i, blob);
            return blob;
          } catch {
            throw new Error("invalid_payload");
          }
        }
      };
      // Four chunks in flight; each decrypted chunk is held as a Blob (managed by the browser).
      let next = 0,
        failed = false;
      const worker = async () => {
        while (!failed && next < meta.chunks) {
          const i = next++;
          try {
            if (!have.has(meta.id + ":" + i)) {
              await get(i);
              tick((++finished / total) * 100);
            }
          } catch (e) {
            failed = true;
            throw e;
          }
        }
      };
      await Promise.all(Array.from({ length: Math.min(4, meta.chunks) }, worker));
      results.push({
        blob: new Blob(
          Array.from({ length: meta.chunks }, (_, i) => have.get(meta.id + ":" + i)),
          { type: "application/octet-stream" },
        ),
        meta,
      });
    }
  } finally {
    bar.remove();
    note.remove();
  }
  fetched.delete(token);
  for (const r of results) {
    const meta = r.meta;
    delete r.meta;
    Object.assign(r, {
      name:
        String(meta.name)
          .replace(/[\\/\x00-\x1f]/g, "_")
          .slice(0, 180) || "download",
      type: String(meta.type || ""),
    });
  }
  form.replaceChildren(
    el(
      "div",
      { class: "success-head" },
      el("div", { class: "success-icon" }, icon("check", 28)),
      el("h2", {}, t("extResultTitle")),
      el("p", { class: "muted" }, t("recovered")),
    ),
  );
  if (manifest.text)
    form.append(
      el(
        "div",
        { class: "text-result" },
        el(
          "div",
          { class: "text-head" },
          el("strong", {}, t("text")),
          el(
            "button",
            { type: "button", onclick: () => copy(String(manifest.text)) },
            icon("copy", 16),
            t("extCopyText"),
          ),
        ),
        linkified(String(manifest.text)),
      ),
    );
  const previews = el("div", { class: "previews" });
  for (const file of results) {
    const mime = IMAGE_TYPES.find((m) => m === file.type);
    if (mime && file.blob.size <= 8388608) {
      const img = await imagePreview(file, mime);
      if (img) previews.append(img);
    }
  }
  const list = el("ul", { class: "result-files" });
  for (const file of results)
    list.append(
      el(
        "li",
        {},
        fileBadge(file.name),
        el(
          "div",
          { class: "file-info" },
          el("strong", {}, file.name),
          el("small", {}, fmtSize(file.blob.size)),
        ),
        el(
          "button",
          {
            type: "button",
            class: "primary",
            onclick: () => download(file.blob, file.name),
          },
          icon("download", 18),
          t("extDownload"),
        ),
      ),
    );
  const files = el("div", { class: "downloads" }, list);
  if (results.length > 1)
    files.append(
      el(
        "button",
        {
          type: "button",
          class: "download-all",
          onclick: async () => {
            const { makeZip } = await import("./zip.js");
            download(
              await makeZip(results.map((r) => ({ name: r.name, file: r.blob }))),
              "secureshare.zip",
            );
          },
        },
        icon("download", 18),
        t("extDownloadAll"),
      ),
    );
  form.append(previews, files, el("small", {}, t("savedWarning")));
  await request("/api/public/transfers/" + token + "/finish", {});
}
const UPLOAD_FATAL = [
  "too_large",
  "unavailable",
  "not_found",
  "quota",
  "storage_full",
  "conflict",
];
// An interrupted upload can be resumed: `resume` keeps the reservation and the chunks already stored.
const canResume = (resume, error, signal) =>
  !!resume?.u && !signal?.aborted && !UPLOAD_FATAL.includes(error?.message);
async function pushPayload(
  url,
  key,
  files,
  text,
  proof,
  wrappedKey,
  onProgress,
  signal,
  resume = {},
) {
  if (!resume.u) {
    const metas = files.map(C.fileMeta),
      manifest = await C.encryptManifest(key, { v: 1, text, files: metas });
    const reserved = await request(
      url,
      {
        manifest,
        proof,
        wrappedKey,
        files: metas.map((m) => ({
          id: m.id,
          bytes: m.size + 16 * m.chunks,
          chunks: m.chunks,
        })),
      },
      "POST",
      signal,
    );
    Object.assign(resume, { u: reserved, metas, done: new Set() });
    resume.save?.();
  }
  const { u, metas } = resume;
  const tasks = [];
  metas.forEach((meta, f) => {
    for (let i = 0; i < meta.chunks; i++)
      if (!resume.done.has(f + ":" + i)) tasks.push([f, meta, i]);
  });
  const all = metas.reduce((n, m) => n + m.chunks, 0);
  let next = 0,
    done = resume.done.size,
    failed = false;
  const fatal = UPLOAD_FATAL;
  const upload = async ([f, meta, i]) => {
    const plain = await files[f]
        .slice(i * C.CHUNK, Math.min(files[f].size, (i + 1) * C.CHUNK))
        .arrayBuffer(),
      cipher = await C.encryptChunk(key, meta, i, plain);
    for (let attempt = 0; ; attempt++) {
      try {
        await request(
          "/api/public/uploads/" + u.uploadToken + "/" + meta.id + "/" + i,
          cipher,
          "PUT",
          signal,
        );
        resume.done.add(f + ":" + i);
        break;
      } catch (e) {
        if (signal?.aborted || attempt >= 9 || fatal.includes(e.message)) throw e;
        while (!navigator.onLine)
          await new Promise((r) => setTimeout(r, 1000));
        await new Promise((r) =>
          setTimeout(r, Math.min(30000, 500 * 2 ** attempt)),
        );
      }
    }
    onProgress?.((++done / Math.max(all, 1)) * 100);
  };
  const worker = async () => {
    while (!failed && next < tasks.length) {
      try {
        await upload(tasks[next++]);
      } catch (e) {
        failed = true;
        throw e;
      }
    }
  };
  await Promise.all(
    Array.from({ length: Math.min(3, tasks.length) }, worker),
  );
  await request("/api/public/uploads/" + u.uploadToken + "/complete", {}, "POST", signal);
  return u.id;
}
const TTL_CHOICES = [
  [300, "minutes"],
  [3600, "hour"],
  [86400, "day"],
  [259200, "days3"],
  [604800, "week"],
  [1209600, "days14"],
  [2592000, "days30"],
];
function expiry() {
  const select = el(
    "select",
    {},
    ...TTL_CHOICES.map(([value, key]) => el("option", { value, selected: value === 86400 }, t(key))),
  );
  try {
    const fixed = identity?.prefs?.expiry,
      want = fixed ? String(fixed) : localStorage.getItem("ss-expiry");
    if (want && [...select.options].some((o) => o.value === want)) select.value = want;
  } catch {}
  select.addEventListener("change", () => {
    try {
      localStorage.setItem("ss-expiry", select.value);
    } catch {}
  });
  return select;
}
function uses() {
  return el("input", {
    type: "number",
    min: 1,
    max: settings.config.maxUses,
    value: identity?.prefs?.uses || 1,
    required: true,
  });
}
const PRESETS = {
  en: [
    { name: "Identity documents", title: "Identity documents", instructions: "Please upload a clear copy of your identity document (both sides) and, if requested, a proof of address. Files are encrypted in your browser." },
    { name: "Contract documents", title: "Signed contract documents", instructions: "Please upload the signed contract and its annexes as PDF files. Name each file clearly." },
    { name: "Invoices and receipts", title: "Invoices and receipts", instructions: "Please upload the invoices or receipts for the period concerned, one file per document." },
  ],
  fr: [
    { name: "Pièces d’identité", title: "Pièces d’identité", instructions: "Merci de déposer une copie lisible de votre pièce d’identité (recto et verso) et, si demandé, un justificatif de domicile. Les fichiers sont chiffrés dans votre navigateur." },
    { name: "Documents contractuels", title: "Documents contractuels signés", instructions: "Merci de déposer le contrat signé et ses annexes au format PDF. Nommez clairement chaque fichier." },
    { name: "Factures et justificatifs", title: "Factures et justificatifs", instructions: "Merci de déposer les factures ou justificatifs de la période concernée, un fichier par document." },
  ],
  es: [
    { name: "Documentos de identidad", title: "Documentos de identidad", instructions: "Suba una copia legible de su documento de identidad (anverso y reverso) y, si se solicita, un justificante de domicilio. Los archivos se cifran en su navegador." },
    { name: "Documentos contractuales", title: "Documentos contractuales firmados", instructions: "Suba el contrato firmado y sus anexos en formato PDF. Nombre claramente cada archivo." },
    { name: "Facturas y justificantes", title: "Facturas y justificantes", instructions: "Suba las facturas o justificantes del periodo correspondiente, un archivo por documento." },
  ],
  sk: [
    { name: "Doklady totožnosti", title: "Doklady totožnosti", instructions: "Nahrajte čitateľnú kópiu dokladu totožnosti (obe strany) a prípadne doklad o adrese. Súbory sa šifrujú vo vašom prehliadači." },
    { name: "Zmluvné dokumenty", title: "Podpísané zmluvné dokumenty", instructions: "Nahrajte podpísanú zmluvu a prílohy vo formáte PDF. Každý súbor jasne pomenujte." },
    { name: "Faktúry a doklady", title: "Faktúry a doklady", instructions: "Nahrajte faktúry alebo doklady za príslušné obdobie, jeden súbor na dokument." },
  ],
};
function editor(deposit) {
  top(t(deposit ? "deposit" : "send"));
  const form = el("form", { class: "card fields narrow" }),
    text = el("textarea", { maxLength: 64000 }),
    title = el("input", { maxLength: 160 }),
    instructions = el("textarea", { maxLength: 2000 }),
    files = attachments(),
    pw = passwordFields(),
    expires = expiry(),
    count = uses(),
    labelInput = el("input", { maxLength: 60 }),
    allowReply = el("input", { type: "checkbox" }),
    status = el("p", { class: "status", role: "status" }),
    progress = el("progress", { max: 100, value: 0, hidden: true }),
    mailTo = recipients(t("emailTo"), "nom@exemple.com, …"),
    mailMsg = el("textarea", { maxLength: 500, rows: 2, "aria-label": t("emailMessage") }),
    mailCopy = el("input", { type: "checkbox" }),
    mailRemind = el("input", { type: "checkbox" }),
    prefill = () => ({
      to: parseRecipients(mailTo.value()) || [],
      message: mailMsg.value.trim(),
      copy: mailCopy.checked,
      remind: mailRemind.checked,
    });
  let ctl = null,
    rs = null,
    usesTouched = !!identity?.prefs?.uses;
  if (OUTLOOK) {
    // The recipients are already in the message: one opening each, no address entry here.
    const n = parseInt(QUERY.get("n") || "0", 10) || 0;
    count.value = Math.min(Math.max(n, 1), settings.config.maxUses);
    usesTouched = true;
    if (!n) form.dataset.noRcpt = "1";
  }
  // One opening per recipient unless the user chose another number themselves.
  count.addEventListener("input", () => (usesTouched = true));
  mailTo.node.addEventListener("rcptchange", () => {
    if (usesTouched) return;
    const n = new Set(mailTo.value().toLowerCase().split(/[,;\s]+/).filter((s) => s.includes("@"))).size;
    count.value = Math.min(Math.max(n, 1), settings.config.maxUses);
  });
  const cancelBtn = el(
    "button",
    { type: "button", class: "danger", hidden: true, onclick: () => ctl?.abort() },
    t("cancel"),
  );
  if (deposit) {
    const tpl = el("select", { "aria-label": t("template") }),
      saved = [],
      presets = PRESETS[locale] || PRESETS.en,
      pick = () => {
        const v = tpl.value;
        return v[0] === "p" ? presets[+v.slice(1)] : saved.find((x) => "s" + x.id === v);
      },
      drawTemplates = () => {
        tpl.replaceChildren(
          el("option", { value: "" }, t("templateNone")),
          ...presets.map((p, i) => el("option", { value: "p" + i }, p.name)),
          ...saved.map((x) => el("option", { value: "s" + x.id }, "★ " + x.name)),
        );
      },
      loadTemplates = async () => {
        saved.splice(0, saved.length, ...(await request("/api/employee/templates")).items);
        drawTemplates();
      },
      removeTemplate = button("templateDelete", async () => {
        const x = pick();
        if (!x?.id) return;
        try {
          await request("/api/employee/templates/" + x.id + "/delete", {});
          await loadTemplates();
          removeTemplate.hidden = true;
          toast("templateDeleted");
        } catch (e) {
          failure(e, form);
        }
      });
    removeTemplate.hidden = true;
    drawTemplates();
    loadTemplates().catch(() => {});
    tpl.addEventListener("change", () => {
      const x = pick();
      removeTemplate.hidden = !x?.id;
      if (x) {
        title.value = x.title;
        instructions.value = x.instructions;
      }
    });
    form.append(
      field("template", tpl),
      field("titleField", title),
      field("instructions", instructions),
      el(
        "div",
        { class: "row" },
        button("templateSave", async () => {
          const name = (prompt(t("templateName")) || "").trim();
          if (!name) return;
          try {
            await request("/api/employee/templates", {
              name,
              title: title.value,
              instructions: instructions.value,
            });
            await loadTemplates();
            toast("templateSaved");
          } catch (e) {
            failure(e, form);
          }
        }),
        removeTemplate,
      ),
    );
  } else form.append(field("text", text), el("p", { class: "hint" }, t("textHint")), files.node);
  form.append(
    OUTLOOK ? "" : field("linkLabel", labelInput),
    pw.node,
    el(
      "div",
      { class: "row" },
      field("expires", expires),
      field("uses", count),
    ),
    deposit || OUTLOOK ? "" : el("label", { class: "check" }, allowReply, t("allowReply")),
    form.dataset.noRcpt ? el("p", { class: "hint" }, t("outlookNoRcpt")) : "",
    OUTLOOK
      ? ""
      : el(
          "details",
          { class: "email-more mail-direct" },
          el("summary", {}, t("mailDirect")),
          el(
            "div",
            { class: "email-more-body" },
            field("emailTo", mailTo.node),
            field("emailMessage", mailMsg),
            el("label", { class: "check" }, mailCopy, t("emailCopy")),
            el("label", { class: "check" }, mailRemind, t("emailRemind")),
          ),
        ),
    el(
      "button",
      { type: "submit", class: "primary submit" },
      t(deposit ? "createDeposit" : "create"),
    ),
    progress,
    cancelBtn,
    status,
  );
  form.addEventListener("submit", async (event) => {
    event.preventDefault();
    form.querySelectorAll(".error").forEach((n) => n.remove());
    const submit = form.querySelector("[type=submit]");
    if (submit.disabled) return;
    submit.disabled = true;
    status.textContent = t("busy");
    let createdId = null;
    try {
      if (!deposit && !text.value.trim() && !files.get().length)
        throw new Error("noContent");
      if (mailTo.value().trim() && !parseRecipients(mailTo.value()))
        throw new Error("invalid_request");
      if (pw.enabled.checked && pw.input.value.length < 12)
        throw new Error("weak_password");
      const token = C.url64(C.random(32)),
        salt = C.random(16),
        proof = pw.enabled.checked
          ? await C.accessProof(pw.input.value, salt)
          : undefined;
      const crypto = { v: 1, salt: C.b64(salt), password: pw.enabled.checked };
      if (deposit) {
        const pair = await C.depositKeys(),
          recoveryToken = C.url64(C.random(32));
        crypto.publicKey = pair.publicKey;
        const created = await request("/api/employee/links", {
          token,
          kind: "deposit",
          lang: locale,
          expiresIn: +expires.value,
          limit: +count.value,
          crypto,
          proof,
          title: title.value,
          instructions: instructions.value,
          recoveryToken,
          label: labelInput.value.trim(),
        });
        ownedKey = pair.privateKey;
        try {
          localStorage.setItem("ss-rk:" + recoveryToken, JSON.stringify({ k: pair.privateKey, t: Date.now() }));
        } catch {}
        showResult(
          location.origin + "/d/" + token,
          location.origin +
            "/r/" +
            recoveryToken +
            "#j=" +
            C.url64(new TextEncoder().encode(JSON.stringify(pair.privateKey))),
          pw.enabled.checked,
          {
            expires: created.expires,
            limit: +count.value,
            id: created.id,
            kind: "deposit",
          },
          prefill(),
        );
      } else {
        if (!rs) {
          const fragment = C.random(32),
            key = await C.rootKey(
              fragment,
              salt,
              pw.enabled.checked ? pw.input.value : "",
            );
          // Optional reply: a one-use deposit link is created and added, inside the encrypted message.
          let replyLine = "";
          if (allowReply.checked) {
            const pair = await C.depositKeys(),
              recoveryToken = C.url64(C.random(32)),
              replyToken = C.url64(C.random(32));
            await request("/api/employee/links", {
              token: replyToken,
              kind: "deposit",
              lang: locale,
              expiresIn: +expires.value,
              limit: Math.max(1, +count.value),
              crypto: { v: 1, salt: C.b64(C.random(16)), password: false, publicKey: pair.publicKey },
              title: t("replyTitle"),
              instructions: "",
              recoveryToken,
            });
            try {
              localStorage.setItem("ss-rk:" + recoveryToken, JSON.stringify({ k: pair.privateKey, t: Date.now() }));
            } catch {}
            replyLine = t("replyLine") + " " + location.origin + "/d/" + replyToken;
          }
          const created = await request("/api/employee/links", {
            token,
            kind: "secret",
            lang: locale,
            expiresIn: +expires.value,
            limit: +count.value,
            crypto,
            proof,
            label: labelInput.value.trim(),
          });
          rs = {
            token,
            fragment,
            key,
            proof,
            created,
            limit: +count.value,
            password: pw.enabled.checked,
            files: await files.pack(),
            text: replyLine ? [text.value.trim(), replyLine].filter(Boolean).join("\n\n") : text.value,
          };
          // Without a password the key can be kept for this tab only, so a reload can resume the upload.
          if (!pw.enabled.checked && !OUTLOOK)
            rs.save = () => {
              try {
                sessionStorage.setItem(
                  "ss-resume",
                  JSON.stringify({
                    token,
                    fragment: C.url64(fragment),
                    salt: C.b64(salt),
                    uploadToken: rs.u.uploadToken,
                    metas: rs.metas,
                    id: created.id,
                    expires: created.expires,
                    limit: rs.limit,
                  }),
                );
              } catch {}
            };
        }
        createdId = rs.created.id;
        const link = location.origin + "/s/" + rs.token + "#k=" + C.url64(rs.fragment);
        ctl = new AbortController();
        progress.hidden = false;
        cancelBtn.hidden = false;
        await pushPayload(
          "/api/employee/links/" + rs.token + "/uploads",
          rs.key,
          rs.files,
          rs.text,
          rs.proof,
          null,
          progressUi(progress, status),
          ctl.signal,
          rs,
        );
        cancelBtn.hidden = true;
        try {
          sessionStorage.removeItem("ss-resume");
        } catch {}
        const done = rs;
        rs = null;
        let manual = false;
        if (OUTLOOK && !done.password) {
          await insertInMail(link, "s", false, { expires: done.created.expires, limit: done.limit });
          manual = true; // still here: the add-in could not insert the link
        }
        showResult(
          link,
          null,
          done.password,
          {
            expires: done.created.expires,
            limit: done.limit,
            id: done.created.id,
            kind: "secret",
            manual,
          },
          prefill(),
        );
      }
    } catch (error) {
      cancelBtn.hidden = true;
      progress.hidden = true;
      if (canResume(rs, error, ctl?.signal)) {
        // Connection lost for good: the link is kept and the same button resumes the upload.
        submit.disabled = false;
        status.textContent = t("uploadInterrupted");
        return;
      }
      rs = null;
      try {
        sessionStorage.removeItem("ss-resume");
      } catch {}
      if (createdId)
        request("/api/employee/links/" + createdId + "/revoke", {}).catch(() => {});
      if (ctl?.signal.aborted) {
        submit.disabled = false;
        status.textContent = t("cancelled");
        ctl = null;
        return;
      }
      failure(error, form);
      submit.disabled = false;
      status.textContent = "";
    }
  });
  const pending = !deposit && !OUTLOOK && pendingResume();
  if (pending) app.append(pending);
  app.append(form);
}
function pendingResume() {
  let saved = null;
  try {
    saved = JSON.parse(sessionStorage.getItem("ss-resume") || "null");
  } catch {}
  return saved?.expires > Date.now() / 1000 ? resumeCard(saved) : null;
}
// After a reload: pick the same files again and the upload goes on where it stopped.
function resumeCard(saved) {
  const input = el("input", { type: "file", multiple: true }),
    bar = el("progress", { max: 100, value: 0, hidden: true }),
    status = el("p", { class: "status", role: "status" }),
    card = el(
      "section",
      { class: "card narrow fields" },
      el("h3", {}, t("resumeTitle")),
      el("p", { class: "muted" }, t("resumeHelp")),
      field("resumeFiles", input),
    ),
    forget = () => {
      try {
        sessionStorage.removeItem("ss-resume");
      } catch {}
    },
    go = button(
      "resumeUpload",
      async () => {
        card.querySelectorAll(".error").forEach((n) => n.remove());
        go.disabled = true;
        try {
          const picked = [...input.files],
            list = saved.metas.map((m) => picked.find((f) => f.name === m.name && f.size === m.size));
          if (list.some((f) => !f)) throw new Error("resumeMismatch");
          const key = await C.rootKey(C.fromUrl(saved.fragment), C.unb64(saved.salt), ""),
            known = (await request("/api/public/uploads/" + saved.uploadToken + "/status")).files,
            done = new Set();
          for (const [id, idx] of Object.entries(known)) {
            const f = saved.metas.findIndex((m) => m.id === id);
            if (f >= 0) for (const i of idx) done.add(f + ":" + i);
          }
          bar.hidden = false;
          await pushPayload(
            null,
            key,
            list,
            "",
            undefined,
            null,
            progressUi(bar, status),
            undefined,
            { u: { uploadToken: saved.uploadToken }, metas: saved.metas, done },
          );
          forget();
          app.replaceChildren();
          showResult(
            location.origin + "/s/" + saved.token + "#k=" + saved.fragment,
            null,
            false,
            { expires: saved.expires, limit: saved.limit, id: saved.id, kind: "secret" },
            { to: [], message: "", copy: false, remind: false },
          );
        } catch (e) {
          if (e.message === "unavailable" || e.message === "not_found") forget();
          bar.hidden = true;
          status.textContent = "";
          failure(e, card);
          go.disabled = false;
        }
      },
      "primary",
    );
  card.append(
    go,
    button("resumeAbandon", async () => {
      await request("/api/employee/links/" + saved.id + "/revoke", {}).catch(() => {});
      forget();
      card.remove();
    }),
    bar,
    status,
  );
  return card;
}
function linkCopy(label, url) {
  const input = el("input", {
    readOnly: true,
    value: url,
    "aria-label": t(label),
  });
  return field(
    label,
    el(
      "div",
      { class: "link-copy" },
      input,
      button(
        "copy",
        async () => {
          await copy(url, input);
        },
        "primary",
      ),
    ),
  );
}
function progressUi(progress, status) {
  const t0 = Date.now();
  return (p) => {
    progress.value = p;
    if (p > 2 && p < 100) {
      const s = Math.round((((Date.now() - t0) / p) * (100 - p)) / 1000);
      status.textContent =
        Math.round(p) + " % · " + t("eta") + " " + (s >= 60 ? Math.ceil(s / 60) + " min" : s + " s");
    }
  };
}
// Recipient field: each address becomes a removable "chip" as soon as a comma, semicolon,
// space or Enter is typed (or the field loses focus), like in Outlook.
function recipients(label, placeholder) {
  const list = [],
    ok = (x) => /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(x),
    input = el("input", { type: "text", inputmode: "email", autocomplete: "off", "aria-label": label, placeholder }),
    node = el("div", { class: "rcpt" }, input),
    changed = () => node.dispatchEvent(new Event("rcptchange", { bubbles: true })),
    draw = () => {
      node.querySelectorAll(".rcpt-chip").forEach((n) => n.remove());
      list.forEach((x, i) =>
        node.insertBefore(
          el(
            "span",
            { class: "rcpt-chip" + (ok(x) && i < 5 ? "" : " bad"), title: x },
            x,
            el(
              "button",
              {
                type: "button",
                "aria-label": "× " + x,
                onclick: () => {
                  list.splice(i, 1);
                  draw();
                  input.focus();
                },
              },
              "×",
            ),
          ),
          input,
        ),
      );
      input.placeholder = list.length ? "" : placeholder;
      changed();
    },
    commit = (all) => {
      const parts = input.value.split(/[\s,;]+/),
        rest = all ? "" : parts.pop();
      let added = false;
      for (const p of parts) {
        const x = p.trim().toLowerCase();
        if (x && !list.includes(x)) (list.push(x), (added = true));
      }
      input.value = rest;
      if (added) draw();
      else changed();
    };
  input.addEventListener("input", () => (/[\s,;]/.test(input.value) ? commit(false) : changed()));
  input.addEventListener("blur", () => input.value.trim() && commit(true));
  input.addEventListener("keydown", (e) => {
    if (e.key === "Enter" && input.value.trim()) {
      e.preventDefault();
      commit(true);
    } else if (e.key === "Backspace" && !input.value && list.length) {
      input.value = list.pop();
      draw();
    }
  });
  node.addEventListener("click", (e) => e.target === node && input.focus());
  return {
    node,
    value: () => [...list, ...input.value.split(/[\s,;]+/).filter(Boolean)].join(", "),
    set: (arr) => {
      list.splice(0, list.length, ...arr.map((x) => x.toLowerCase()));
      input.value = "";
      draw();
    },
    clear: () => {
      list.length = 0;
      input.value = "";
      draw();
    },
  };
}
function parseRecipients(v) {
  const list = v.split(/[\s,;]+/).filter(Boolean);
  return list.length <= 5 && list.every((x) => /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(x))
    ? list
    : null;
}
function emailForm(url, password, prefill) {
  const to = recipients(t("emailTo"), "nom@exemple.com"),
    msg = el("textarea", {
      maxLength: 500,
      rows: 2,
      "aria-label": t("emailMessage"),
      placeholder: t("emailMessage"),
    }),
    lang = el(
      "select",
      { "aria-label": t("emailLang") },
      el("option", { value: "fr" }, "Français"),
      el("option", { value: "en" }, "English"),
      el("option", { value: "es" }, "Español"),
      el("option", { value: "sk" }, "Slovenčina"),
    ),
    copyBox = el("input", { type: "checkbox" }),
    remindBox = el("input", { type: "checkbox" }),
    status = el("p", { class: "status", role: "status" }),
    more = el(
      "details",
      { class: "email-more" },
      el("summary", {}, t("emailMore")),
      el(
        "div",
        { class: "email-more-body" },
        msg,
        lang,
        el("label", { class: "check" }, copyBox, t("emailCopy")),
        el("label", { class: "check" }, remindBox, t("emailRemind")),
      ),
    ),
    form = el(
      "form",
      { class: "email-form" },
      el("h3", {}, t("emailTitle")),
      el(
        "div",
        { class: "email-row" },
        to.node,
        el("button", { type: "submit", class: "primary" }, t("emailSend")),
      ),
      more,
      el("p", { class: "hint" }, t(password ? "emailWarnPw" : "emailWarn")),
      status,
    );
  lang.value = locale;
  if (prefill?.to?.length) {
    to.set(prefill.to);
    msg.value = prefill.message || "";
    copyBox.checked = !!prefill.copy;
    remindBox.checked = !!prefill.remind;
    if (msg.value) more.open = true;
  }
  form.addEventListener("submit", async (e) => {
    e.preventDefault();
    form.querySelectorAll(".error").forEach((n) => n.remove());
    const list = parseRecipients(to.value());
    if (!list || !list.length)
      return failure(new Error("invalid_request"), form);
    try {
      status.className = "status";
      status.textContent = t("busy");
      const r = await request("/api/employee/links/send-email", {
        url,
        to: list,
        message: msg.value.trim(),
        lang: lang.value,
        copy: copyBox.checked,
        remind: remindBox.checked,
      });
      status.className = "status ok";
      status.textContent = "✓ " + t("emailQueued") + " (" + r.sent + ")";
      form.dispatchEvent(new Event("emailok"));
      to.clear();
      msg.value = "";
    } catch (err) {
      status.textContent = "";
      failure(err, form);
      form.dispatchEvent(new Event("emailfail"));
    }
  });
  return form;
}
// Hands the link to the add-in, which puts it in the message and closes this window. If the window is
// still here after the answer (or 12 s), the link could not be inserted and the caller shows it for copying.
async function insertInMail(url, kind, password = false, info = {}) {
  if (!(await loadOffice()) || !window.Office?.context?.ui?.messageParent) return false;
  const ui = window.Office.context.ui,
    answer = new Promise((resolve) => {
      try {
        ui.addHandlerAsync(window.Office.EventType.DialogParentMessageReceived, (arg) => resolve(arg.message), () => {});
      } catch {}
    });
  ui.messageParent(JSON.stringify({ url, password, kind, ...info }));
  await Promise.race([answer, new Promise((r) => setTimeout(r, 12000))]);
  return false;
}
function showResult(url, recovery, password, details, prefill) {
  top(t("ready"));
  const chip = (text) => el("span", { class: "chip" }, text),
    card = el(
      "section",
      { class: "card narrow result" },
      linkCopy("publicLink", url),
      el(
        "div",
        { class: "chips" },
        chip(t("expiresAt") + " " + when(details.expires)),
        chip(t("count") + " : " + details.limit),
      ),
    );
  if (recovery) {
    card.append(
      linkCopy("privateLink", recovery),
      el("p", { class: "notice warning" }, t("lost")),
    );
    card.append(
      button("exportKey", async () => {
        const password = prompt(t("exportPassword"));
        if (!password) return;
        try {
          const bytes = await C.exportRecovery(ownedKey, password);
          download(
            new Blob([bytes], { type: "application/json" }),
            "secureshare-recovery.json",
          );
        } catch (e) {
          failure(e, card);
        }
      }),
    );
  }
  if (password) card.append(el("p", { class: "notice" }, t("separate")));
  const mailForm = OUTLOOK ? el("form", { hidden: true }) : emailForm(url, password, prefill);
  if (OUTLOOK) {
    // nothing to send from here: the message itself carries the link
  } else if (prefill?.to?.length) {
    const line = el("p", { class: "status ok" }, t("emailQueued") + " — " + prefill.to.join(", ")),
      another = button("emailAnother", () => {
        another.remove();
        line.remove();
        mailForm.hidden = false;
        mailForm.querySelector("input").value = "";
        mailForm.querySelector(".status").textContent = "";
        mailForm.querySelector("input").focus();
      });
    mailForm.hidden = true;
    mailForm.addEventListener("emailfail", () => {
      line.remove();
      another.remove();
      mailForm.hidden = false;
    });
    card.append(line, another, mailForm);
  } else card.append(mailForm);
  if (!OUTLOOK)
    card.append(
      el(
        "div",
        { class: "result-actions" },
        qrBlock(url),
        button("another", () => location.assign("/app")),
      ),
    );
  app.append(card);
  if (OUTLOOK) {
    const manual = () => el("p", { class: "notice warning manual" }, t("outlookManual"));
    if (details.manual) card.prepend(manual());
    loadOffice().then((ok) => {
      if (ok && window.Office?.context?.ui?.messageParent)
        card.prepend(
          ...(details.manual ? [] : [el("p", { class: "notice" }, t("outlookInserted"))]),
          button(
            "outlookInsert",
            async () => {
              await insertInMail(url, details.kind === "deposit" ? "d" : "s", !!password, {
                expires: details.expires,
                limit: details.limit,
              });
              if (!card.querySelector(".manual")) card.prepend(manual());
            },
            "primary",
          ),
        );
    });
  }
  if (!OUTLOOK && prefill?.to?.length) card.querySelector(".email-form").requestSubmit();
}
function download(blob, name) {
  const url = URL.createObjectURL(blob),
    a = el("a", { href: url, download: name });
  a.click();
  setTimeout(() => URL.revokeObjectURL(url), 60000);
}
async function route() {
  document.documentElement.lang = locale;
  document.querySelector("#language").setAttribute("aria-label", t("language"));
  document.querySelector("#theme").setAttribute("aria-label", t("theme"));
  document
    .querySelector(".topbar nav")
    .setAttribute("aria-label", t("account"));
  document.querySelector("#footer").replaceChildren(
    document.createTextNode(t("security") + " · "),
    el("a", { href: "/assets/privacy.html?lang=" + locale }, {"fr": "Confidentialité et sécurité", "en": "Privacy and security", "es": "Privacidad y seguridad", "sk": "Súkromie a bezpečnosť"}[locale] || "Privacy and security"),
  );
  try {
    const match = location.pathname.match(/^\/(s|d|r)\/([A-Za-z0-9_-]{43})$/);
    if (location.pathname === "/admin") await admin();
    else if (match) await receive(match[1], match[2]);
    else await home();
  } catch (error) {
    app.replaceChildren(
      el("section", { class: "card narrow" }, el("h1", {}, t("error"))),
    );
    failure(error);
  }
  app.focus({ preventScroll: true });
}
async function start() {
  try {
    document.querySelector("#toast").setAttribute("role", "status");
    settings = await request("/api/bootstrap");
    csrf = settings.csrfToken;
    document.querySelector("#organisation").textContent = settings.organisation;
    applyBranding(settings.branding);
    if (!/^\/(s|d)\//.test(location.pathname)) {
      try {
        const me = await request("/api/employee/me");
        if (me.lang && messages[me.lang]) {
          locale = me.lang;
          localStorage.setItem("ss-language", locale);
        }
      } catch {}
    }
    document.querySelector("#language").value = locale;
    document
      .querySelector("#language")
      .addEventListener("change", (e) => setLocale(e.target.value));
    const storedTheme = localStorage.getItem("ss-theme");
    document.body.classList.toggle(
      "dark",
      storedTheme
        ? storedTheme === "dark"
        : matchMedia("(prefers-color-scheme: dark)").matches,
    );
    document.querySelector("#theme").addEventListener("click", () => {
      document.body.classList.toggle("dark");
      localStorage.setItem(
        "ss-theme",
        document.body.classList.contains("dark") ? "dark" : "light",
      );
    });
    await route();
  } catch (error) {
    failure(error);
  }
}
start();
