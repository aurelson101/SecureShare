// Minimal QR Code encoder: byte mode, error correction level L, versions 1-10.
const SIZE_TABLE = [
  // [dataCodewords, ecPerBlock, blocksGroup1, dataPerBlockGroup1, blocksGroup2]
  null,
  [19, 7, 1, 19, 0],
  [34, 10, 1, 34, 0],
  [55, 15, 1, 55, 0],
  [80, 20, 1, 80, 0],
  [108, 26, 1, 108, 0],
  [136, 18, 2, 68, 0],
  [156, 20, 2, 78, 0],
  [194, 24, 2, 97, 0],
  [232, 30, 2, 116, 0],
  [274, 18, 2, 68, 2],
];
const ALIGN = [
  null,
  [],
  [6, 18],
  [6, 22],
  [6, 26],
  [6, 30],
  [6, 34],
  [6, 22, 38],
  [6, 24, 42],
  [6, 26, 46],
  [6, 28, 50],
];
const EXP = new Uint8Array(512),
  LOG = new Uint8Array(256);
for (let i = 0, x = 1; i < 255; i++) {
  EXP[i] = x;
  LOG[x] = i;
  x <<= 1;
  if (x & 0x100) x ^= 0x11d;
}
for (let i = 255; i < 512; i++) EXP[i] = EXP[i - 255];
const mul = (a, b) => (a && b ? EXP[LOG[a] + LOG[b]] : 0);
function generator(degree) {
  let poly = [1];
  for (let i = 0; i < degree; i++) {
    const next = new Array(poly.length + 1).fill(0);
    for (let j = 0; j < poly.length; j++) {
      next[j] ^= poly[j];
      next[j + 1] ^= mul(poly[j], EXP[i]);
    }
    poly = next;
  }
  return poly;
}
function remainder(data, degree) {
  const gen = generator(degree),
    result = new Array(degree).fill(0);
  for (const byte of data) {
    const factor = byte ^ result.shift();
    result.push(0);
    for (let i = 0; i < degree; i++) result[i] ^= mul(gen[i + 1], factor);
  }
  return result;
}
function bchRemainder(value, poly) {
  const polyLen = 32 - Math.clz32(poly);
  let v = value;
  while (32 - Math.clz32(v) >= polyLen)
    v ^= poly << (32 - Math.clz32(v) - polyLen);
  return v;
}
function buildData(bytes, version) {
  const [dataWords] = SIZE_TABLE[version],
    bits = [];
  const push = (value, length) => {
    for (let i = length - 1; i >= 0; i--) bits.push((value >>> i) & 1);
  };
  push(0b0100, 4);
  push(bytes.length, version >= 10 ? 16 : 8);
  for (const b of bytes) push(b, 8);
  const capacity = dataWords * 8;
  push(0, Math.min(4, capacity - bits.length));
  while (bits.length % 8) bits.push(0);
  const words = [];
  for (let i = 0; i < bits.length; i += 8) {
    let w = 0;
    for (let j = 0; j < 8; j++) w = (w << 1) | bits[i + j];
    words.push(w);
  }
  for (let pad = 0xec; words.length < dataWords; pad ^= 0xec ^ 0x11)
    words.push(pad);
  return words;
}
function interleave(words, version) {
  const [, ec, n1, d1, n2] = SIZE_TABLE[version],
    blocks = [];
  let at = 0;
  for (let i = 0; i < n1; i++, at += d1) blocks.push(words.slice(at, at + d1));
  for (let i = 0; i < n2; i++, at += d1 + 1)
    blocks.push(words.slice(at, at + d1 + 1));
  const ecs = blocks.map((b) => remainder(b, ec)),
    out = [],
    longest = Math.max(...blocks.map((b) => b.length));
  for (let i = 0; i < longest; i++)
    for (const b of blocks) if (i < b.length) out.push(b[i]);
  for (let i = 0; i < ec; i++) for (const e of ecs) out.push(e[i]);
  return out;
}
function makeMatrix(version) {
  const size = 17 + 4 * version,
    modules = Array.from({ length: size }, () => new Array(size).fill(false)),
    reserved = Array.from({ length: size }, () => new Array(size).fill(false));
  const set = (r, c, dark) => {
    modules[r][c] = dark;
    reserved[r][c] = true;
  };
  const finder = (row, col) => {
    for (let r = -1; r <= 7; r++)
      for (let c = -1; c <= 7; c++) {
        const rr = row + r,
          cc = col + c;
        if (rr < 0 || cc < 0 || rr >= size || cc >= size) continue;
        const dark =
          (r >= 0 && r <= 6 && (c === 0 || c === 6)) ||
          (c >= 0 && c <= 6 && (r === 0 || r === 6)) ||
          (r >= 2 && r <= 4 && c >= 2 && c <= 4);
        set(rr, cc, dark);
      }
  };
  finder(0, 0);
  finder(0, size - 7);
  finder(size - 7, 0);
  const positions = ALIGN[version];
  for (const r of positions)
    for (const c of positions) {
      if (
        (r === 6 && c === 6) ||
        (r === 6 && c === positions.at(-1)) ||
        (r === positions.at(-1) && c === 6)
      )
        continue;
      for (let dr = -2; dr <= 2; dr++)
        for (let dc = -2; dc <= 2; dc++)
          set(
            r + dr,
            c + dc,
            Math.max(Math.abs(dr), Math.abs(dc)) !== 1,
          );
    }
  for (let i = 8; i < size - 8; i++) {
    set(6, i, i % 2 === 0);
    set(i, 6, i % 2 === 0);
  }
  set(size - 8, 8, true);
  for (let i = 0; i < 9; i++) {
    if (!reserved[8][i]) set(8, i, false);
    if (!reserved[i][8]) set(i, 8, false);
  }
  for (let i = 0; i < 8; i++) {
    if (!reserved[8][size - 1 - i]) set(8, size - 1 - i, false);
    if (!reserved[size - 1 - i][8]) set(size - 1 - i, 8, false);
  }
  if (version >= 7) {
    const info = (version << 12) | bchRemainder(version << 12, 0x1f25);
    for (let i = 0; i < 18; i++) {
      const dark = ((info >> i) & 1) === 1,
        a = Math.floor(i / 3),
        b = (i % 3) + size - 11;
      set(a, b, dark);
      set(b, a, dark);
    }
  }
  return { size, modules, reserved };
}
const MASKS = [
  (r, c) => (r + c) % 2 === 0,
  (r) => r % 2 === 0,
  (r, c) => c % 3 === 0,
  (r, c) => (r + c) % 3 === 0,
  (r, c) => (Math.floor(r / 2) + Math.floor(c / 3)) % 2 === 0,
  (r, c) => ((r * c) % 2) + ((r * c) % 3) === 0,
  (r, c) => (((r * c) % 2) + ((r * c) % 3)) % 2 === 0,
  (r, c) => (((r + c) % 2) + ((r * c) % 3)) % 2 === 0,
];
function place(base, codewords, mask) {
  const { size, reserved } = base,
    modules = base.modules.map((row) => row.slice()),
    bits = [];
  for (const w of codewords)
    for (let i = 7; i >= 0; i--) bits.push((w >> i) & 1);
  let index = 0,
    upward = true;
  for (let col = size - 1; col > 0; col -= 2) {
    if (col === 6) col--;
    for (let step = 0; step < size; step++) {
      const row = upward ? size - 1 - step : step;
      for (let k = 0; k < 2; k++) {
        const c = col - k;
        if (reserved[row][c]) continue;
        let dark = index < bits.length ? bits[index] === 1 : false;
        index++;
        if (MASKS[mask](row, c)) dark = !dark;
        modules[row][c] = dark;
      }
    }
    upward = !upward;
  }
  const format = ((0b01 << 3) | mask) << 10,
    code = (format | bchRemainder(format, 0x537)) ^ 0x5412,
    bit = (i) => ((code >> i) & 1) === 1;
  for (let i = 0; i <= 5; i++) modules[i][8] = bit(i);
  modules[7][8] = bit(6);
  modules[8][8] = bit(7);
  modules[8][7] = bit(8);
  for (let i = 9; i < 15; i++) modules[8][14 - i] = bit(i);
  for (let i = 0; i < 8; i++) modules[8][size - 1 - i] = bit(i);
  for (let i = 8; i < 15; i++) modules[size - 15 + i][8] = bit(i);
  modules[size - 8][8] = true;
  return modules;
}
function penalty(m) {
  const n = m.length;
  let score = 0;
  const run = (line) => {
    let s = 0,
      count = 1;
    for (let i = 1; i <= line.length; i++) {
      if (i < line.length && line[i] === line[i - 1]) count++;
      else {
        if (count >= 5) s += count - 2;
        count = 1;
      }
    }
    return s;
  };
  for (let i = 0; i < n; i++) {
    score += run(m[i]);
    score += run(m.map((row) => row[i]));
  }
  for (let r = 0; r < n - 1; r++)
    for (let c = 0; c < n - 1; c++)
      if (
        m[r][c] === m[r][c + 1] &&
        m[r][c] === m[r + 1][c] &&
        m[r][c] === m[r + 1][c + 1]
      )
        score += 3;
  const pattern = [true, false, true, true, true, false, true],
    finderAt = (line, i) =>
      pattern.every((v, k) => line[i + k] === v) &&
      ((i >= 4 && line.slice(i - 4, i).every((v) => !v)) ||
        (i + 11 <= line.length &&
          line.slice(i + 7, i + 11).every((v) => !v)));
  for (let i = 0; i < n; i++) {
    const col = m.map((row) => row[i]);
    for (let j = 0; j + 7 <= n; j++) {
      if (finderAt(m[i], j)) score += 40;
      if (finderAt(col, j)) score += 40;
    }
  }
  let dark = 0;
  for (const row of m) for (const v of row) if (v) dark++;
  score += Math.floor(Math.abs((dark * 100) / (n * n) - 50) / 5) * 10;
  return score;
}
export function qrMatrix(text) {
  const bytes = new TextEncoder().encode(text);
  let version = 1;
  while (
    version <= 10 &&
    bytes.length > SIZE_TABLE[version][0] - (version >= 10 ? 3 : 2)
  )
    version++;
  if (version > 10) throw new Error("qr_too_long");
  const codewords = interleave(buildData(bytes, version), version),
    base = makeMatrix(version);
  let best = null,
    bestScore = Infinity;
  for (let mask = 0; mask < 8; mask++) {
    const candidate = place(base, codewords, mask),
      score = penalty(candidate);
    if (score < bestScore) {
      best = candidate;
      bestScore = score;
    }
  }
  return best;
}
export function qrSvg(text, scale = 6) {
  const matrix = qrMatrix(text),
    n = matrix.length,
    quiet = 4,
    total = n + quiet * 2;
  let path = "";
  for (let r = 0; r < n; r++)
    for (let c = 0; c < n; c++)
      if (matrix[r][c]) path += `M${c + quiet} ${r + quiet}h1v1h-1z`;
  const ns = "http://www.w3.org/2000/svg",
    svg = document.createElementNS(ns, "svg"),
    bg = document.createElementNS(ns, "rect"),
    dark = document.createElementNS(ns, "path");
  svg.setAttribute("viewBox", `0 0 ${total} ${total}`);
  svg.setAttribute("width", String(total * scale));
  svg.setAttribute("height", String(total * scale));
  svg.setAttribute("role", "img");
  svg.setAttribute("shape-rendering", "crispEdges");
  bg.setAttribute("width", String(total));
  bg.setAttribute("height", String(total));
  bg.setAttribute("fill", "#ffffff");
  dark.setAttribute("d", path);
  dark.setAttribute("fill", "#000000");
  svg.append(bg, dark);
  return svg;
}
