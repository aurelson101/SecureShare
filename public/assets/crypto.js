const api = globalThis.crypto.subtle;
const enc = new TextEncoder(),
  dec = new TextDecoder("utf-8", { fatal: true });
export const CHUNK = 1024 * 1024;
export const random = (n) => crypto.getRandomValues(new Uint8Array(n));
export const b64 = (bytes) => {
  let text = "";
  for (let i = 0; i < bytes.length; i += 8192)
    text += String.fromCharCode(...bytes.subarray(i, i + 8192));
  return btoa(text);
};
export const unb64 = (text) =>
  Uint8Array.from(atob(text), (c) => c.charCodeAt(0));
export const url64 = (bytes) =>
  b64(bytes).replace(/\+/g, "-").replace(/\//g, "_").replace(/=+$/, "");
export const fromUrl = (text) =>
  unb64(
    text.replace(/-/g, "+").replace(/_/g, "/") +
      "=".repeat((4 - (text.length % 4)) % 4),
  );
export const objectId = () =>
  [...random(16)].map((x) => x.toString(16).padStart(2, "0")).join("");
async function passwordBits(password, salt) {
  const key = await api.importKey(
    "raw",
    enc.encode(password),
    "PBKDF2",
    false,
    ["deriveBits"],
  );
  return new Uint8Array(
    await api.deriveBits(
      { name: "PBKDF2", salt, iterations: 600000, hash: "SHA-256" },
      key,
      256,
    ),
  );
}
export async function accessProof(password, salt) {
  const bits = await passwordBits(password, salt);
  const key = await api.importKey(
    "raw",
    bits,
    { name: "HMAC", hash: "SHA-256" },
    false,
    ["sign"],
  );
  return b64(
    new Uint8Array(
      await api.sign("HMAC", key, enc.encode("SecureShare access v1")),
    ),
  );
}
export async function rootKey(fragment, salt, password = "") {
  const key = await api.importKey("raw", fragment, "HKDF", false, [
    "deriveKey",
  ]);
  return api.deriveKey(
    {
      name: "HKDF",
      hash: "SHA-256",
      salt: password ? await passwordBits(password, salt) : salt,
      info: enc.encode("SecureShare payload v1"),
    },
    key,
    { name: "AES-GCM", length: 256 },
    true,
    ["encrypt", "decrypt"],
  );
}
export async function encryptManifest(key, value) {
  const iv = random(12);
  const bytes = new Uint8Array(
    await api.encrypt(
      {
        name: "AES-GCM",
        iv,
        additionalData: enc.encode("SecureShare manifest v1"),
      },
      key,
      enc.encode(JSON.stringify(value)),
    ),
  );
  return b64(new Uint8Array([...iv, ...bytes]));
}
export async function decryptManifest(key, text) {
  const bytes = unb64(text);
  const result = await api.decrypt(
    {
      name: "AES-GCM",
      iv: bytes.subarray(0, 12),
      additionalData: enc.encode("SecureShare manifest v1"),
    },
    key,
    bytes.subarray(12),
  );
  const value = JSON.parse(dec.decode(result));
  if (value.v !== 1 || !Array.isArray(value.files))
    throw new Error("invalid_payload");
  return value;
}
const fileKeys = new WeakMap();
function fileKey(root, salt, id) {
  let perRoot = fileKeys.get(root);
  if (!perRoot) fileKeys.set(root, (perRoot = new Map()));
  let key = perRoot.get(id);
  if (!key) {
    key = (async () => {
      const raw = await api.exportKey("raw", root);
      const base = await api.importKey("raw", raw, "HKDF", false, [
        "deriveKey",
      ]);
      return api.deriveKey(
        {
          name: "HKDF",
          hash: "SHA-256",
          salt: unb64(salt),
          info: enc.encode("SecureShare file v1 " + id),
        },
        base,
        { name: "AES-GCM", length: 256 },
        false,
        ["encrypt", "decrypt"],
      );
    })();
    key.catch(() => perRoot.delete(id));
    perRoot.set(id, key);
  }
  return key;
}
function ivFor(prefix, index) {
  const iv = new Uint8Array(12);
  iv.set(unb64(prefix));
  new DataView(iv.buffer).setBigUint64(4, BigInt(index), false);
  return iv;
}
export function fileMeta(file) {
  return {
    id: objectId(),
    name: file.name,
    type: file.type || "application/octet-stream",
    size: file.size,
    chunks: Math.max(1, Math.ceil(file.size / CHUNK)),
    salt: b64(random(16)),
    prefix: b64(random(4)),
  };
}
export async function encryptChunk(root, meta, index, plain) {
  if (index < 0 || index >= meta.chunks) throw new Error("invalid_chunk");
  const key = await fileKey(root, meta.salt, meta.id);
  const aad = enc.encode(
    `SecureShare chunk v1|${meta.id}|${index}|${meta.size}|${meta.chunks}`,
  );
  return new Uint8Array(
    await api.encrypt(
      { name: "AES-GCM", iv: ivFor(meta.prefix, index), additionalData: aad },
      key,
      plain,
    ),
  );
}
export async function decryptChunk(root, meta, index, cipher) {
  if (index < 0 || index >= meta.chunks) throw new Error("invalid_chunk");
  const key = await fileKey(root, meta.salt, meta.id);
  const aad = enc.encode(
    `SecureShare chunk v1|${meta.id}|${index}|${meta.size}|${meta.chunks}`,
  );
  const plain = new Uint8Array(
    await api.decrypt(
      { name: "AES-GCM", iv: ivFor(meta.prefix, index), additionalData: aad },
      key,
      cipher,
    ),
  );
  const expected =
    index === meta.chunks - 1 ? meta.size - index * CHUNK : CHUNK;
  if (plain.length !== expected) throw new Error("invalid_chunk");
  return plain;
}
export async function depositKeys() {
  const pair = await api.generateKey(
    {
      name: "RSA-OAEP",
      modulusLength: 3072,
      publicExponent: new Uint8Array([1, 0, 1]),
      hash: "SHA-256",
    },
    true,
    ["encrypt", "decrypt"],
  );
  return {
    publicKey: await api.exportKey("jwk", pair.publicKey),
    privateKey: await api.exportKey("jwk", pair.privateKey),
  };
}
export async function wrapDeposit(publicKey) {
  const pub = await api.importKey(
    "jwk",
    publicKey,
    { name: "RSA-OAEP", hash: "SHA-256" },
    false,
    ["encrypt"],
  );
  const raw = random(32);
  return {
    key: await api.importKey("raw", raw, "AES-GCM", true, [
      "encrypt",
      "decrypt",
    ]),
    wrappedKey: b64(new Uint8Array(await api.encrypt("RSA-OAEP", pub, raw))),
  };
}
export async function unwrapDeposit(privateKey, wrapped) {
  const key = await api.importKey(
    "jwk",
    privateKey,
    { name: "RSA-OAEP", hash: "SHA-256" },
    false,
    ["decrypt"],
  );
  const raw = await api.decrypt("RSA-OAEP", key, unb64(wrapped));
  if (raw.byteLength !== 32) throw new Error("invalid_key");
  return api.importKey("raw", raw, "AES-GCM", true, ["encrypt", "decrypt"]);
}
export async function exportRecovery(privateKey, password) {
  if (password.length < 12) throw new Error("weak_password");
  const salt = random(16),
    raw = await passwordBits(password, salt),
    key = await api.importKey("raw", raw, "AES-GCM", false, ["encrypt"]);
  return JSON.stringify({
    v: 1,
    salt: b64(salt),
    payload: await encryptManifest(key, { v: 1, files: [], key: privateKey }),
  });
}
export async function importRecovery(text, password) {
  const value = JSON.parse(text);
  const raw = await passwordBits(password, unb64(value.salt)),
    key = await api.importKey("raw", raw, "AES-GCM", false, ["decrypt"]);
  return (await decryptManifest(key, value.payload)).key;
}
