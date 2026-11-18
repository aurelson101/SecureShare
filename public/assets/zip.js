// Store-only ZIP writer (no compression, no ZIP64). Runs entirely in the browser.
const TABLE = (() => {
  const t = new Uint32Array(256);
  for (let n = 0; n < 256; n++) {
    let c = n;
    for (let k = 0; k < 8; k++) c = c & 1 ? 0xedb88320 ^ (c >>> 1) : c >>> 1;
    t[n] = c >>> 0;
  }
  return t;
})();
const crcUpdate = (crc, bytes) => {
  for (let i = 0; i < bytes.length; i++)
    crc = TABLE[(crc ^ bytes[i]) & 0xff] ^ (crc >>> 8);
  return crc;
};
async function crcOf(file) {
  let crc = 0xffffffff;
  const reader = file.stream().getReader();
  for (;;) {
    const { done, value } = await reader.read();
    if (done) break;
    crc = crcUpdate(crc, value);
  }
  return (crc ^ 0xffffffff) >>> 0;
}
export function safeName(raw) {
  const parts = String(raw)
    .replace(/\\/g, "/")
    .split("/")
    .filter((p) => p && p !== "." && p !== "..")
    .map((p) => p.replace(/[\x00-\x1f<>:"|?*]/g, "_"));
  return parts.join("/").slice(0, 240) || "file";
}
export const MAX_ENTRIES = 5000;
export async function makeZip(entries, now = new Date()) {
  if (!entries.length || entries.length > MAX_ENTRIES)
    throw new Error("too_large");
  const dosTime =
      (now.getHours() << 11) |
      (now.getMinutes() << 5) |
      (now.getSeconds() >> 1),
    dosDate =
      ((Math.max(now.getFullYear(), 1980) - 1980) << 9) |
      ((now.getMonth() + 1) << 5) |
      now.getDate(),
    names = new Set(),
    parts = [],
    central = [];
  let offset = 0;
  for (const entry of entries) {
    let name = safeName(entry.name);
    for (let i = 2; names.has(name); i++) {
      const dot = name.lastIndexOf(".");
      name =
        dot > 0
          ? name.slice(0, dot) + " (" + i + ")" + name.slice(dot)
          : name + " (" + i + ")";
    }
    names.add(name);
    const file = entry.file,
      nameBytes = new TextEncoder().encode(name),
      crc = await crcOf(file);
    if (file.size >= 0xffffffff || offset >= 0xffffffff)
      throw new Error("too_large");
    const local = new DataView(new ArrayBuffer(30));
    local.setUint32(0, 0x04034b50, true);
    local.setUint16(4, 20, true);
    local.setUint16(6, 0x0800, true);
    local.setUint16(8, 0, true);
    local.setUint16(10, dosTime, true);
    local.setUint16(12, dosDate, true);
    local.setUint32(14, crc, true);
    local.setUint32(18, file.size, true);
    local.setUint32(22, file.size, true);
    local.setUint16(26, nameBytes.length, true);
    local.setUint16(28, 0, true);
    parts.push(local.buffer, nameBytes, file);
    const head = new DataView(new ArrayBuffer(46));
    head.setUint32(0, 0x02014b50, true);
    head.setUint16(4, 20, true);
    head.setUint16(6, 20, true);
    head.setUint16(8, 0x0800, true);
    head.setUint16(10, 0, true);
    head.setUint16(12, dosTime, true);
    head.setUint16(14, dosDate, true);
    head.setUint32(16, crc, true);
    head.setUint32(20, file.size, true);
    head.setUint32(24, file.size, true);
    head.setUint16(28, nameBytes.length, true);
    head.setUint32(42, offset, true);
    central.push(head.buffer, nameBytes);
    offset += 30 + nameBytes.length + file.size;
  }
  const centralSize = central.reduce((n, p) => n + p.byteLength, 0),
    end = new DataView(new ArrayBuffer(22));
  end.setUint32(0, 0x06054b50, true);
  end.setUint16(8, entries.length, true);
  end.setUint16(10, entries.length, true);
  end.setUint32(12, centralSize, true);
  end.setUint32(16, offset, true);
  return new Blob([...parts, ...central, end.buffer], {
    type: "application/zip",
  });
}
