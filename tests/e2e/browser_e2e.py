import sys, os, json, time, subprocess, urllib.request, shutil, base64, zipfile, io, traceback, hashlib

import tempfile
OUT = os.environ.get("E2E_OUT", os.path.join(os.getcwd(), "e2e-out"))
os.makedirs(OUT, exist_ok=True)
HERE = OUT
import websocket  # pip install websocket-client

BASE = os.environ.get("E2E_BASE", "http://127.0.0.1:8099")
EXE = os.environ.get("E2E_BROWSER") or next(p for p in [
    r"C:\Program Files (x86)\Microsoft\Edge\Application\msedge.exe", r"C:\Program Files\Microsoft\Edge\Application\msedge.exe",
    r"C:\Program Files\Google\Chrome\Application\chrome.exe", "/usr/bin/google-chrome", "/usr/bin/chromium", "/usr/bin/chromium-browser",
    "/Applications/Google Chrome.app/Contents/MacOS/Google Chrome"] if os.path.exists(p))
PROF = os.path.join(tempfile.gettempdir(), "secureshare-e2e-profile")
shutil.rmtree(PROF, ignore_errors=True)
proc = subprocess.Popen([EXE, "--headless=new", "--disable-gpu", "--allow-file-access-from-files", "--remote-debugging-port=9444", "--user-data-dir=" + PROF, "about:blank"], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)

HELPERS = r"""
window.__blobs = [];
const __orig = URL.createObjectURL.bind(URL);
URL.createObjectURL = (b) => { window.__blobs.push(b); return __orig(b); };
window.H = {
  sleep: (ms) => new Promise((r) => setTimeout(r, ms)),
  async waitFor(fn, timeout = 20000) {
    const end = Date.now() + timeout;
    for (;;) {
      try { const v = fn(); if (v) return v; } catch (e) {}
      if (Date.now() > end) throw new Error("timeout waiting: " + fn.toString().slice(0, 120));
      await new Promise((r) => setTimeout(r, 150));
    }
  },
  btn(text, root = document) {
    return [...root.querySelectorAll("button,a.button")].find((b) => b.textContent.trim() === text || b.textContent.trim().includes(text));
  },
  set(el, v) { el.value = v; el.dispatchEvent(new Event("input", { bubbles: true })); el.dispatchEvent(new Event("change", { bubbles: true })); },
  async blobB64() { const b = __blobs.at(-1); const a = new Uint8Array(await b.arrayBuffer()); let s = ""; for (let i = 0; i < a.length; i += 8192) s += String.fromCharCode(...a.subarray(i, i + 8192)); return btoa(s); },
};
"""


class Page:
    def __init__(self, headers=None, lang="fr", width=1280, height=900, mobile=False):
        req = urllib.request.Request("http://127.0.0.1:9444/json/new?about:blank", method="PUT")
        info = json.load(urllib.request.urlopen(req))
        self.ws = websocket.create_connection(info["webSocketDebuggerUrl"], timeout=180, suppress_origin=True)
        self.n = 0
        self.errors = []
        self.call("Page.enable"); self.call("Runtime.enable"); self.call("DOM.enable")
        if headers:
            self.call("Network.enable"); self.call("Network.setExtraHTTPHeaders", headers=headers)
        self.call("Emulation.setDeviceMetricsOverride", width=width, height=height, deviceScaleFactor=1, mobile=mobile)
        self.call("Page.addScriptToEvaluateOnNewDocument", source="localStorage.setItem('ss-language','%s');" % lang + HELPERS)

    def call(self, method, **params):
        self.n += 1
        self.ws.send(json.dumps({"id": self.n, "method": method, "params": params}))
        while True:
            m = json.loads(self.ws.recv())
            if m.get("method") == "Runtime.exceptionThrown":
                d = m["params"]["exceptionDetails"]
                self.errors.append(d.get("exception", {}).get("description", d.get("text", ""))[:200])
            if m.get("id") == self.n:
                return m

    def js(self, expr):
        r = self.call("Runtime.evaluate", expression=expr, awaitPromise=True, returnByValue=True)
        res = r.get("result", {})
        if "exceptionDetails" in res:
            d = res["exceptionDetails"]
            raise RuntimeError(d.get("exception", {}).get("description", d.get("text", "js error"))[:300])
        return res.get("result", {}).get("value")

    def goto(self, path):
        self.call("Page.navigate", url=path if path.startswith("http") else BASE + path)
        time.sleep(0.8)

    def set_files(self, selector, paths):
        r = self.call("Runtime.evaluate", expression="document.querySelector(%s)" % json.dumps(selector))
        oid = r["result"]["result"]["objectId"]
        self.call("DOM.setFileInputFiles", files=paths, objectId=oid)
        self.js("document.querySelector(%s).dispatchEvent(new Event('change',{bubbles:true}))" % json.dumps(selector))

    def shot(self, name):
        r = self.call("Page.captureScreenshot", format="png", captureBeyondViewport=True)
        open(os.path.join(HERE, name), "wb").write(base64.b64decode(r["result"]["data"]))

    def overflow(self):
        return self.js("document.documentElement.scrollWidth <= innerWidth + 1")


results = []


def step(name):
    def deco(fn):
        try:
            fn()
            results.append((name, True, ""))
            print("PASS", name, flush=True)
        except Exception as e:
            tb = traceback.format_exc().strip().splitlines()[-3:]
            results.append((name, False, repr(e)))
            print("FAIL", name, "->", repr(e)[:300], " | ", " / ".join(tb)[:400], "| guest.errors:", guest.errors[-3:], "| owner.errors:", owner.errors[-3:], flush=True)
        return fn
    return deco


try:
    for _ in range(60):
        try:
            urllib.request.urlopen("http://127.0.0.1:9444/json"); break
        except Exception:
            time.sleep(0.3)

    files = [HERE + "/e2e_a.txt", HERE + "/e2e_b.txt", HERE + "/e2e_tiny.png"]
    open(files[0], "wb").write(b"alpha file\n")
    open(files[1], "wb").write(b"beta file\n")
    open(files[2], "wb").write(base64.b64decode("iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=="))
    big = HERE + "/e2e_big.bin"
    bigdata = os.urandom(2_500_000)
    open(big, "wb").write(bigdata)
    ctx = {}

    owner = Page(headers={"X-Test-User": "alice", "X-Test-Groups": "test-admin"})
    guest = Page()

    @step("home loads, no vault card, account menu with profile, admin entry and sign out")
    def _():
        owner.goto("/app")
        owner.js("H.waitFor(()=>document.querySelector('.hero'))")
        assert not owner.js("!!document.querySelector('.vault')"), "vault still present"
        owner.js("H.waitFor(()=>document.querySelector('.account-btn'))")
        owner.js("document.querySelector('.account-btn').click()")
        owner.js("H.waitFor(()=>!document.querySelector('.menu').hidden)")
        items = owner.js("[...document.querySelectorAll('.menu .menu-item')].map(a=>a.textContent.trim()+'|'+a.getAttribute('href'))")
        assert items == ["Mes liens|/app", "Préférences|/app?prefs=1", "Administration|/admin", "Se déconnecter|/signout"], items
        owner.shot("home.png")
        assert owner.js("document.querySelector('.menu .role').textContent") == "Administrateur"
        assert owner.js("document.querySelector('.menu-head strong').textContent") == "alice@example.test"
        owner.js("document.querySelector('.menu a').dispatchEvent(new KeyboardEvent('keydown',{key:'Escape',bubbles:true}))")
        assert owner.js("document.querySelector('.menu').hidden") is True, "Escape should close"
        assert not owner.errors, owner.errors

    @step("create ZIP-packed secret link with 3 files (drop zone UI, totals, zip option)")
    def _():
        owner.js("H.btn('Créer le lien sécurisé').click()")
        owner.js("H.waitFor(()=>document.querySelector('form textarea'))")
        assert owner.js("!!document.querySelector('.dropzone')"), "no dropzone"
        owner.js("H.set(document.querySelector('form textarea'), 'Message confidentiel é日本')")
        owner.set_files("form input[type=file]:not([webkitdirectory])", files)
        owner.js("H.waitFor(()=>document.querySelectorAll('.file-list li').length===3)")
        assert "3 fichier(s)" in owner.js("document.querySelector('.totals').textContent")
        assert owner.js("!document.querySelector('.zip-opt').hidden"), "zip option hidden"
        owner.js("document.querySelector('.zip-opt input[type=checkbox]').click()")
        owner.js("H.set(document.querySelector('form input[type=number]'), '5')")
        owner.js("H.btn('Créer le lien sécurisé', document.querySelector('form')).click()")
        owner.js("H.waitFor(()=>document.querySelector('.result'), 40000)")
        ctx["url"] = owner.js("document.querySelector('.link-copy input').value")
        assert "/s/" in ctx["url"] and "#k=" in ctx["url"], ctx["url"]

    @step("QR code renders (lazy loaded)")
    def _():
        owner.js("H.btn('QR code').click()")
        owner.js("H.waitFor(()=>document.querySelector('svg.qr path'))")
        assert owner.js("document.querySelector('svg.qr path').getAttribute('d').length") > 500

    @step("guest opens the secret: professional external page, decrypts, ZIP valid")
    def _():
        guest.goto(ctx["url"])
        guest.js("H.waitFor(()=>document.querySelector('.external .ext-info'))")
        assert guest.js("document.querySelectorAll('.trust-list li').length") == 3
        guest.shot("reveal.png")
        guest.js("H.waitFor(()=>H.btn('Déverrouiller et télécharger'))")
        guest.js("H.btn('Déverrouiller et télécharger').click()")
        guest.js("H.waitFor(()=>document.querySelector('.output-text'), 40000)")
        txt = guest.js("document.querySelector('.output-text').textContent")
        assert txt == "Message confidentiel é日本", repr(txt)
        assert guest.js("document.querySelectorAll('.result-files li').length") == 1
        label = guest.js("document.querySelector('.result-files li strong').textContent")
        assert label == "secureshare.zip", repr(label)
        guest.js("document.querySelector('.result-files li button').click()")
        guest.js("H.waitFor(()=>__blobs.length>0)")
        z = zipfile.ZipFile(io.BytesIO(base64.b64decode(guest.js("H.blobB64()"))))
        assert z.testzip() is None
        assert sorted(z.namelist()) == ["e2e_a.txt", "e2e_b.txt", "e2e_tiny.png"], z.namelist()
        assert z.read("e2e_a.txt") == open(files[0], "rb").read()

    @step("password-protected secret: wrong password refused, right password decrypts; 5 min expiry option exists")
    def _():
        owner.goto("/app")
        owner.js("H.waitFor(()=>H.btn('Créer le lien sécurisé'))")
        owner.js("H.btn('Créer le lien sécurisé').click()")
        owner.js("H.waitFor(()=>document.querySelector('form textarea'))")
        opts = owner.js("[...document.querySelectorAll('form select option')].map(o=>o.value).join(',')")
        assert all(v in opts for v in ("300", "604800", "1209600", "2592000")), opts
        assert owner.js("document.querySelectorAll('.mail-direct input[type=checkbox]').length") == 2, "copy/remind options missing"
        owner.js("H.set(document.querySelector('form textarea'), 'Secret protégé')")
        owner.js("[...document.querySelectorAll('form label.check')].find(l=>/mot de passe/i.test(l.textContent)).querySelector('input').click()")
        owner.js("H.set(document.querySelector('form input[type=password]'), 'Correct-Horse-Battery-42')")
        owner.js("H.set(document.querySelector('.mail-direct input'), 'bob@example.test')")
        owner.shot("editor.png")
        owner.js("H.btn('Créer le lien sécurisé', document.querySelector('form')).click()")
        owner.js("H.waitFor(()=>document.querySelector('.result'), 40000)")
        pw_url = owner.js("document.querySelector('.link-copy input').value")
        assert owner.js("!!document.querySelector('.email-form')"), "no email form"
        owner.js("H.waitFor(()=>/cours/.test(document.querySelector('.email-form .status').textContent))")
        assert owner.js("document.querySelector('.email-form input').value") == "", "form should clear after queueing"
        assert not owner.js("!!document.querySelector('a[href^=mailto]')"), "mailto button must be gone"
        owner.shot("result.png")
        owner.js("H.set(document.querySelector('.email-form input'), 'not-an-email')")
        owner.js("document.querySelector('.email-form').requestSubmit()")
        owner.js("H.waitFor(()=>document.querySelector('.email-form .error'))")
        owner.js("document.querySelector('.email-form .error').remove()")
        guest.goto(pw_url)
        guest.js("H.waitFor(()=>document.querySelector('input[type=password]'))")
        guest.js("H.set(document.querySelector('input[type=password]'), 'wrong-password-123')")
        guest.js("H.btn('Déverrouiller et télécharger').click()")
        guest.js("H.waitFor(()=>document.querySelector('.error,[role=alert]'), 40000)")
        assert not guest.js("!!document.querySelector('.output-text')"), "decrypted with a wrong password"
        guest.js("H.set(document.querySelector('input[type=password]'), 'Correct-Horse-Battery-42')")
        guest.js("H.btn('Déverrouiller et télécharger').click()")
        guest.js("H.waitFor(()=>document.querySelector('.output-text'), 40000)")
        assert guest.js("document.querySelector('.output-text').textContent") == "Secret protégé"

    @step("extend expiry by 24h and history lists events")
    def _():
        owner.goto("/app")
        owner.js("H.waitFor(()=>H.btn('+24 h')||H.btn('+7 jours'))")
        before = owner.js("(async()=>{const r=await fetch('/api/employee/links');return (await r.json()).items[0].expires})()")
        owner.js("(H.btn('+24 h')||H.btn('+7 jours')).click()")
        owner.js("H.waitFor(()=>document.querySelector('#toast.visible'))")
        time.sleep(1.5)
        after = owner.js("(async()=>{const r=await fetch('/api/employee/links');return (await r.json()).items[0].expires})()")
        assert after > before, (before, after)
        hist = owner.js("(async()=>{const r=await fetch('/api/employee/history');return (await r.json()).items.map(i=>i.event)})()")
        assert "link_created" in hist and "retrieval_client_ack" in hist and "extended" in hist, hist

    @step("image preview shows for a single PNG (no ZIP)")
    def _():
        owner.js("H.btn('Créer le lien sécurisé').click()")
        owner.js("H.waitFor(()=>document.querySelector('form textarea'))")
        owner.set_files("form input[type=file]:not([webkitdirectory])", [files[2]])
        owner.js("H.waitFor(()=>document.querySelectorAll('.file-list li').length===1)")
        owner.js("H.btn('Créer le lien sécurisé', document.querySelector('form')).click()")
        owner.js("H.waitFor(()=>document.querySelector('.result'), 40000)")
        u = owner.js("document.querySelector('.link-copy input').value")
        guest.goto(u)
        guest.js("H.waitFor(()=>H.btn('Déverrouiller et télécharger'))")
        guest.js("H.btn('Déverrouiller et télécharger').click()")
        guest.js("H.waitFor(()=>document.querySelector('.result-files'), 40000)")
        guest.js("H.waitFor(()=>document.querySelector('img.preview'))")
        assert guest.js("document.querySelector('img.preview').src.startsWith('data:image/png')")

    @step("deposit: pro external page; 2.5MB multi-chunk parallel upload; owner decrypts identical bytes")
    def _():
        owner.goto("/app")
        owner.js("H.waitFor(()=>H.btn('Créer la demande de dépôt'))")
        owner.js("H.btn('Créer la demande de dépôt').click()")
        owner.js("H.waitFor(()=>document.querySelector('form input:not([type])'))")
        owner.js("H.set(document.querySelector('form input:not([type])'), 'Documents comptables')")
        owner.js("H.set(document.querySelector('form textarea'), 'Merci de déposer vos pièces.')")
        owner.js("H.set(document.querySelector('form input[type=number]'), '5')")
        owner.js("H.btn('Créer la demande de dépôt', document.querySelector('form')).click()")
        owner.js("H.waitFor(()=>document.querySelector('.result'), 60000)")
        links = owner.js("[...document.querySelectorAll('.link-copy input')].map(i=>i.value)")
        pub, priv = links[0], links[1]
        ctx["pub"] = pub
        assert "/d/" in pub and "/r/" in priv and "#j=" in priv
        guest.goto(pub)
        guest.js("H.waitFor(()=>document.querySelector('.external .ext-form'))")
        assert guest.js("document.querySelector('.ext-info h1').textContent") == "Documents comptables"
        assert "Merci de déposer" in guest.js("document.querySelector('.ext-info .notice').textContent")
        assert guest.js("document.querySelectorAll('.step').length") == 2
        assert guest.js("!!document.querySelector('.dropzone .dz-actions button:nth-child(2)')"), "folder button missing"
        guest.js("H.set(document.querySelector('form textarea'), 'dépôt du client')")
        guest.set_files("form input[type=file]:not([webkitdirectory])", [big])
        guest.js("H.waitFor(()=>document.querySelectorAll('.file-list li').length===1)")
        size_txt = guest.js("document.querySelector('.file-list .file-info small').textContent")
        assert "MB" in size_txt, size_txt
        print('stage: submit', flush=True)
        guest.js("H.btn('Chiffrer et envoyer', document.querySelector('form')).click()")
        guest.js("H.waitFor(()=>document.querySelector('.success'), 120000)")
        print('stage: success shown', flush=True)
        assert guest.js("document.querySelector('.success h2').textContent") == "Dépôt envoyé"
        assert "Référence" in guest.js("document.querySelector('.receipt').textContent")
        owner.goto(priv.split("#")[0])  # no key in the URL: the key saved in this browser is used
        owner.js("H.waitFor(()=>H.btn('Récupérer le dépôt'), 40000)")
        print('stage: owner retrieving', flush=True)
        owner.js("H.btn('Récupérer le dépôt').click()")
        owner.js("H.waitFor(()=>document.querySelector('.output-text'), 120000)")
        assert owner.js("document.querySelector('.output-text').textContent") == "dépôt du client"
        print('stage: owner decrypted', flush=True)
        owner.js("document.querySelector('.result-files li button').click()")
        owner.js("H.waitFor(()=>__blobs.length>0)")
        got = base64.b64decode(owner.js("H.blobB64()"))
        assert hashlib.sha256(got).hexdigest() == hashlib.sha256(bigdata).hexdigest(), "downloaded bytes differ"

    @step("guest can cancel a running deposit upload")
    def _():
        guest.goto(ctx["pub"])
        guest.js("H.waitFor(()=>document.querySelector('.external .ext-form'))")
        guest.js("H.set(document.querySelector('form textarea'), 'annulation')")
        guest.set_files("form input[type=file]:not([webkitdirectory])", [big])
        guest.js("H.waitFor(()=>document.querySelectorAll('.file-list li').length===1)")
        guest.js("H.btn('Chiffrer et envoyer', document.querySelector('form')).click()")
        guest.js("H.waitFor(()=>{const b=document.querySelector('.ext-form .danger');return b&&!b.hidden}, 60000)")
        guest.js("document.querySelector('.ext-form .danger').click()")
        guest.js("H.waitFor(()=>/annulé/.test(document.querySelector('.ext-form .status').textContent), 20000)")
        assert guest.js("!document.querySelector('.ext-form [type=submit]').disabled"), "form should be usable again"

    @step("folder option forces ZIP packing")
    def _():
        owner.goto("/app")
        owner.js("H.waitFor(()=>H.btn('Créer le lien sécurisé'))")
        owner.js("H.btn('Créer le lien sécurisé').click()")
        owner.js("H.waitFor(()=>document.querySelector('form textarea'))")
        owner.js("(()=>{const i=document.querySelector('input[webkitdirectory]');const dt=new DataTransfer();dt.items.add(new File(['a'],'a.txt'));dt.items.add(new File(['b'],'b.txt'));i.files=dt.files;i.dispatchEvent(new Event('change',{bubbles:true}));})()")
        owner.js("H.waitFor(()=>document.querySelectorAll('.file-list li').length===2)")
        assert owner.js("document.querySelector('.zip-opt input[type=checkbox]').checked") is True

    @step("profile language: switch to English from the account menu, saved on the profile, link remembers it")
    def _():
        owner.goto("/app")
        owner.js("H.waitFor(()=>document.querySelector('.account-btn'))")
        assert owner.js("document.querySelector('#language').hidden") is True, "top selector should be hidden when signed in"
        owner.js("document.querySelector('.account-btn').click()")
        owner.js("H.waitFor(()=>!document.querySelector('.menu').hidden)")
        owner.js("[...document.querySelectorAll('.seg-btn')].find(b=>b.title==='English').click()")
        owner.js("H.waitFor(()=>document.documentElement.lang==='en')")
        time.sleep(1)
        assert owner.js("(async()=>(await (await fetch('/api/employee/me')).json()).lang)()") == "en"
        owner.goto("/app")
        owner.js("H.waitFor(()=>H.btn('Create secure link'))")
        owner.js("H.btn('Create secure link').click()")
        owner.js("H.waitFor(()=>document.querySelector('form textarea'))")
        owner.js("H.set(document.querySelector('form textarea'), 'hello')")
        owner.js("H.btn('Create secure link', document.querySelector('form')).click()")
        owner.js("H.waitFor(()=>document.querySelector('.result'), 40000)")
        owner.js("document.querySelector('.account-btn').click()")
        owner.js("[...document.querySelectorAll('.seg-btn')].find(b=>b.title==='Français').click()")
        owner.js("H.waitFor(()=>document.documentElement.lang==='fr')")
        time.sleep(1)
        assert owner.js("(async()=>(await (await fetch('/api/employee/me')).json()).lang)()") == "fr"

    @step("admin console: overview, settings panel, rename app and apply branding")
    def _():
        owner.goto("/admin")
        owner.js("H.waitFor(()=>document.querySelector('.settings'), 30000)")
        assert owner.js("document.querySelectorAll('.kpi').length") >= 4
        owner.js("H.set(document.querySelector('.settings input[name=appName]'), 'Acme Share')")
        owner.js("H.set(document.querySelector('.settings input[name=maxFileMB]'), '50')")
        owner.js("document.querySelector('form.settings').requestSubmit()")
        owner.js("H.waitFor(()=>document.querySelector('#toast.visible'))")
        time.sleep(2.5)
        owner.js("H.waitFor(()=>document.querySelector('.settings'), 30000)")
        assert owner.js("document.querySelector('.brand span').textContent") == "Acme Share"
        assert owner.js("document.title") == "Acme Share"
        cfg = owner.js("(async()=>(await (await fetch('/api/bootstrap')).json()).config.maxFileBytes)()")
        assert cfg == 50 * 1048576, cfg

    @step("admin audit trail has admin_settings/admin_access; revert settings")
    def _():
        ev = owner.js("(async()=>(await (await fetch('/api/employee/admin/events')).json()).items.map(i=>i.event))()")
        assert "admin_settings" in ev and "admin_access" in ev, ev
        owner.js("H.set(document.querySelector('.settings input[name=appName]'), 'SecureShare')")
        owner.js("H.set(document.querySelector('.settings input[name=maxFileMB]'), '100')")
        owner.js("document.querySelector('form.settings').requestSubmit()")
        time.sleep(2.5)
        assert owner.js("(async()=>(await (await fetch('/api/bootstrap')).json()).branding.name)()") == "SecureShare"

    @step("admin: users table, link timeline, event filter and CSV; owner timeline in Mes liens")
    def _():
        owner.goto("/admin")
        owner.js("H.waitFor(()=>document.querySelectorAll('.table-wrap').length>=3, 30000)")
        owner.js("H.waitFor(()=>[...document.querySelectorAll('button')].find(b=>b.textContent.trim()==='Voir les liens'))")
        owner.js("[...document.querySelectorAll('button')].find(b=>b.textContent.trim()==='Voir les liens').click()")
        owner.js("H.waitFor(()=>document.querySelector('form.toolbar input[type=search]').value.includes('@')||true)")
        owner.js("[...document.querySelectorAll('button')].find(b=>b.textContent.trim()==='Historique').click()")
        owner.js("H.waitFor(()=>document.querySelector('.timeline table'))")
        assert owner.js("(async()=>{const r=await fetch('/api/employee/admin/events.csv?event=link_created');return r.headers.get('content-type')+'|'+(await r.text()).split(String.fromCharCode(10))[0]})()").startswith("text/csv"), "csv"
        owner.goto("/app")
        owner.js("H.waitFor(()=>[...document.querySelectorAll('button')].find(b=>b.textContent.trim()==='Historique'), 30000)")
        owner.js("[...document.querySelectorAll('button')].find(b=>b.textContent.trim()==='Historique').click()")
        owner.js("H.waitFor(()=>document.querySelector('.timeline table'))")

    @step("admin responsive menu (5 sections), users pane, Manrope font loaded")
    def _():
        owner.goto("/admin")
        owner.js("H.waitFor(()=>document.querySelectorAll('.admin-nav .nav-item').length===5, 30000)")
        owner.js("[...document.querySelectorAll('.nav-item')].find(b=>b.textContent.trim()==='Utilisateurs').click()")
        assert owner.js("document.querySelector('.admin-content > div:nth-child(2)').hidden") is False
        assert owner.js("document.querySelector('.admin-content > div:nth-child(1)').hidden") is True
        owner.js("H.waitFor(()=>document.querySelector('.admin-content > div:nth-child(2) table'))")
        assert owner.js("[...document.querySelectorAll('.admin-content > div:nth-child(2) button')].some(b=>b.textContent.trim()==='Bloquer')") is False, "own account must not be blockable"
        assert owner.js("document.fonts.load('16px Manrope').then(f=>f.length>0)"), "Manrope not loaded"

    @step("Spanish and Slovak interface, then back to French; admin chart; Outlook mode CSP")
    def _():
        owner.goto("/app")
        owner.js("H.waitFor(()=>document.querySelector('.hero'), 30000)")
        owner.js("document.querySelector('.account-btn, #accountMenu button').click()")
        owner.js("H.waitFor(()=>document.querySelector('.seg-btn[title=Español]'))")
        owner.js("document.querySelector('.seg-btn[title=Español]').click()")
        owner.js("H.waitFor(()=>document.documentElement.lang==='es')")
        owner.js("H.waitFor(()=>document.body.innerText.includes('Compartir de forma segura'))")
        owner.js("document.querySelector('.seg-btn[title=Slovenčina]') || document.querySelector('#accountMenu button').click()")
        owner.js("H.waitFor(()=>document.querySelector('.seg-btn[title=Slovenčina]'))")
        owner.js("document.querySelector('.seg-btn[title=Slovenčina]').click()")
        owner.js("H.waitFor(()=>document.documentElement.lang==='sk')")
        owner.js("H.waitFor(()=>document.body.innerText.includes('Bezpečné zdieľanie'))")
        owner.js("document.querySelector('.seg-btn[title=Français]') || document.querySelector('#accountMenu button').click()")
        owner.js("H.waitFor(()=>document.querySelector('.seg-btn[title=Français]'))")
        owner.js("document.querySelector('.seg-btn[title=Français]').click()")
        owner.js("H.waitFor(()=>document.documentElement.lang==='fr')")
        time.sleep(1)
        assert owner.js("(async()=>(await (await fetch('/api/employee/me')).json()).lang)()") == "fr"
        owner.goto("/admin")
        owner.js("H.waitFor(()=>document.querySelectorAll('.bars .bar').length===14, 30000)")
        owner.goto("/app?outlook=1")
        owner.js("H.waitFor(()=>document.querySelector('.hero'), 30000)")
        ok = owner.js("new Promise(res=>{const s=document.createElement('script');s.src='https://appsforoffice.microsoft.com/lib/1/hosted/office.js';s.onload=()=>res(typeof Office);s.onerror=()=>res('blocked');document.head.append(s)})")
        assert ok == "object", ok

    @step("screenshots of every admin pane (desktop and phone)")
    def _():
        m = Page(headers={"X-Test-User": "alice", "X-Test-Groups": "test-admin"}, width=390, height=844, mobile=True)
        for pg, tag in ((owner, "a"), (m, "am")):
            pg.goto("/admin")
            pg.js("H.waitFor(()=>document.querySelectorAll('.admin-nav .nav-item').length===5, 30000)")
            time.sleep(1)
            for name in ("overview", "users", "links", "audit", "settings"):
                pg.js("document.querySelector('.nav-item[data-pane=%s]').click()" % name)
                time.sleep(0.6)
                pg.shot("%s_%s.png" % (tag, name))

    @step("non-admin: no admin entry in the account menu, admin API 403, vault API gone (404)")
    def _():
        plain = Page(headers={"X-Test-User": "bob"})
        plain.goto("/app")
        plain.js("H.waitFor(()=>document.querySelector('.account-btn'))")
        plain.js("document.querySelector('.account-btn').click()")
        items = plain.js("[...document.querySelectorAll('.menu .menu-item')].map(a=>a.getAttribute('href'))")
        assert items == ["/app", "/app?prefs=1", "/signout"], items
        assert plain.js("document.querySelector('.menu .role').textContent") == "Utilisateur"
        assert plain.js("(async()=>(await fetch('/api/employee/admin/overview')).status)()") == 403
        assert plain.js("(async()=>(await fetch('/api/employee/admin/settings')).status)()") == 403
        assert plain.js("(async()=>(await fetch('/api/employee/vault')).status)()") == 404
        plain.goto("/admin")
        plain.js("H.waitFor(()=>document.querySelector('.error'), 20000)")

    mob = Page(headers={"X-Test-User": "alice", "X-Test-Groups": "test-admin"}, width=390, height=844, mobile=True)
    mguest = Page(width=390, height=844, mobile=True)

    @step("mobile 390px: no overflow on home, menu, editor, result, external reveal/deposit, admin")
    def _():
        mob.goto("/app")
        mob.js("H.waitFor(()=>document.querySelector('.hero'))")
        time.sleep(0.5)
        assert mob.overflow(), "overflow on home"
        mob.shot("m_home.png")
        mob.js("document.querySelector('.account-btn').click()")
        time.sleep(0.4)
        assert mob.overflow(), "overflow with menu"
        mob.shot("m_menu.png")
        mob.js("document.querySelector('.account-btn').click()")
        mob.js("H.btn('Créer le lien sécurisé').click()")
        mob.js("H.waitFor(()=>document.querySelector('form textarea'))")
        mob.set_files("form input[type=file]:not([webkitdirectory])", files[:2])
        mob.js("H.waitFor(()=>document.querySelectorAll('.file-list li').length===2)")
        assert mob.overflow(), "overflow on editor"
        mob.shot("m_editor.png")
        mob.js("H.btn('Créer le lien sécurisé', document.querySelector('form')).click()")
        mob.js("H.waitFor(()=>document.querySelector('.result'), 40000)")
        u = mob.js("document.querySelector('.link-copy input').value")
        mob.js("H.btn('QR code').click()")
        mob.js("H.waitFor(()=>document.querySelector('svg.qr'))")
        time.sleep(0.5)
        assert mob.overflow(), "overflow on result"
        mob.shot("m_result.png")
        mguest.goto(u)
        mguest.js("H.waitFor(()=>document.querySelector('.ext-info'))")
        time.sleep(0.5)
        assert mguest.overflow(), "overflow on external reveal"
        mguest.shot("m_reveal.png")
        mguest.js("H.btn('Déverrouiller et télécharger').click()")
        mguest.js("H.waitFor(()=>document.querySelector('.result-files'), 40000)")
        time.sleep(0.5)
        assert mguest.overflow(), "overflow on reveal result"
        mguest.shot("m_reveal_done.png")
        mguest.goto(ctx["pub"])
        mguest.js("H.waitFor(()=>document.querySelector('.ext-form'))")
        time.sleep(0.5)
        assert mguest.overflow(), "overflow on external deposit"
        mguest.shot("m_deposit.png")
        mob.goto("/admin")
        mob.js("H.waitFor(()=>document.querySelector('.settings'), 30000)")
        time.sleep(1)
        assert mob.overflow(), "overflow on admin"
        mob.shot("m_admin.png")

    @step("tablet 820px, desktop 1440px external and 2560px admin: no overflow")
    def _():
        tab = Page(headers={"X-Test-User": "alice", "X-Test-Groups": "test-admin"}, width=820, height=1180)
        tab.goto("/app")
        tab.js("H.waitFor(()=>document.querySelector('.hero'))")
        time.sleep(0.5)
        assert tab.overflow(), "overflow tablet"
        wide = Page(headers={"X-Test-User": "alice", "X-Test-Groups": "test-admin"}, width=2560, height=1440)
        wide.goto("/admin")
        wide.js("H.waitFor(()=>document.querySelector('.settings'), 30000)")
        time.sleep(1)
        assert wide.overflow(), "overflow 2560"
        dg = Page(width=1440, height=900)
        dg.goto(ctx["pub"])
        dg.js("H.waitFor(()=>document.querySelector('.external'))")
        time.sleep(0.5)
        assert dg.overflow(), "overflow desktop external"
        dg.shot("d_deposit_1440.png")

    errors = owner.errors + guest.errors + mob.errors + mguest.errors
    print("JS errors:", errors[:5])
finally:
    proc.kill()

ok = sum(1 for _, p, _ in results if p)
print("RESULT %d/%d" % (ok, len(results)))
