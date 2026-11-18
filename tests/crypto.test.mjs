import { test } from "node:test";
import assert from "node:assert/strict";
import * as C from "../public/assets/crypto.js";
import { messages } from "../public/assets/i18n.js";
test("FR and EN dictionaries have matching keys", () =>
  assert.deepEqual(
    Object.keys(messages.en).sort(),
    Object.keys(messages.fr).sort(),
  ));
test("manifest encrypts text and filenames, and authenticates tampering", async () => {
  const key = await C.rootKey(C.random(32), C.random(16));
  const manifest = {
    v: 1,
    text: "confidential text",
    files: [{ name: "private-financial-document.xlsx" }],
  };
  const cipher = await C.encryptManifest(key, manifest);
  assert(!cipher.includes("confidential"));
  assert(!cipher.includes("financial"));
  assert.deepEqual(await C.decryptManifest(key, cipher), manifest);
  const bytes = C.unb64(cipher);
  bytes[bytes.length - 1] ^= 1;
  await assert.rejects(C.decryptManifest(key, C.b64(bytes)));
});
test("password participates in payload encryption and access proof", async () => {
  const fragment = C.random(32),
    salt = C.random(16),
    password = "correct strong passphrase";
  const a = await C.rootKey(fragment, salt, password),
    b = await C.rootKey(fragment, salt, "incorrect");
  const c = await C.encryptManifest(a, { v: 1, text: "protected", files: [] });
  await assert.rejects(C.decryptManifest(b, c));
  assert.equal((await C.accessProof(password, salt)).length, 44);
  assert.notEqual(
    await C.accessProof(password, salt),
    await C.accessProof("wrong", salt),
  );
});
test("chunked files retain order, size and authentication", async () => {
  const key = await C.rootKey(C.random(32), C.random(16));
  const file = new File(
    [new Uint8Array(C.CHUNK).fill(42), new Uint8Array([1, 2, 3])],
    "sample.pdf",
  );
  const meta = C.fileMeta(file);
  const first = await C.encryptChunk(
    key,
    meta,
    0,
    await file.slice(0, C.CHUNK).arrayBuffer(),
  );
  const last = await C.encryptChunk(
    key,
    meta,
    1,
    await file.slice(C.CHUNK).arrayBuffer(),
  );
  assert.equal((await C.decryptChunk(key, meta, 0, first)).length, C.CHUNK);
  assert.deepEqual(
    await C.decryptChunk(key, meta, 1, last),
    new Uint8Array([1, 2, 3]),
  );
  await assert.rejects(C.decryptChunk(key, meta, 1, first));
  first[17] ^= 1;
  await assert.rejects(C.decryptChunk(key, meta, 0, first));
});
test("empty files have one authenticated chunk", async () => {
  const key = await C.rootKey(C.random(32), C.random(16)),
    meta = C.fileMeta(new File([], "empty.txt"));
  const cipher = await C.encryptChunk(key, meta, 0, new Uint8Array());
  assert.equal(cipher.length, 16);
  assert.equal((await C.decryptChunk(key, meta, 0, cipher)).length, 0);
});
test("deposits require creator private key; exports are password encrypted", async () => {
  const pair = await C.depositKeys(),
    wrapped = await C.wrapDeposit(pair.publicKey),
    restored = await C.unwrapDeposit(pair.privateKey, wrapped.wrappedKey);
  assert(!("d" in pair.publicKey));
  const cipher = await C.encryptManifest(wrapped.key, {
    v: 1,
    text: "customer data",
    files: [],
  });
  assert.equal(
    (await C.decryptManifest(restored, cipher)).text,
    "customer data",
  );
  const other = await C.depositKeys();
  await assert.rejects(C.unwrapDeposit(other.privateKey, wrapped.wrappedKey));
  const exported = await C.exportRecovery(
    pair.privateKey,
    "very strong recovery password",
  );
  assert(!exported.includes(pair.privateKey.d));
  assert.deepEqual(
    await C.importRecovery(exported, "very strong recovery password"),
    pair.privateKey,
  );
  await assert.rejects(C.importRecovery(exported, "wrong password"));
});
