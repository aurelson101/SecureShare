# Browser end-to-end scenarios

Drives a headless Chromium/Edge over the DevTools protocol against a **test** server (never production).

```sh
pip install websocket-client
# 1. start the test server with the application image (see tests/router.php: it trusts X-Test-User / X-Test-Groups headers)
docker run -d --name ss-e2e --rm -p 127.0.0.1:8099:8099 -v "$PWD":/src:ro --tmpfs /tmp:exec,mode=1777 \
  -e APP_ENV=test -e DATA_DIR=/tmp/e2e -e PUBLIC_URL=http://127.0.0.1:8099 -e APP_KEY_FILE=/tmp/key \
  -e ADMIN_GROUP_ID=test-admin -e ORGANISATION="Example Corp" --entrypoint sh secureshare-app:1.0.0 \
  -c 'mkdir -p /tmp/e2e; head -c 32 /dev/urandom | od -An -tx1 | tr -d " \n" > /tmp/key; cd /src; exec php -S 0.0.0.0:8099 -t public tests/router.php'
# 2. run
python tests/e2e/browser_e2e.py        # E2E_BASE, E2E_BROWSER and E2E_OUT (screenshots) can be overridden
```

The scenarios assert the **French** interface labels. Screenshots and fixtures are written to `E2E_OUT` (default `./e2e-out`).
