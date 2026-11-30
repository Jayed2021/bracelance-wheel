// Packs the plugin so WordPress can update itself from wherever public/ is served
// (see plugin/updater.php). No dependencies: a minimal zip writer.
//   plugin/ → public/bracelance-wheel/bracelance-wheel.zip (+ version.json)
// The zip's folder is named bracelance-wheel/, as WordPress expects.
import { createHash } from "node:crypto";
import { mkdirSync, readdirSync, readFileSync, statSync, writeFileSync } from "node:fs";
import { join, relative } from "node:path";
import zlib from "node:zlib";

const root = new URL("..", import.meta.url).pathname;

const table = Array.from({ length: 256 }, (_, n) => {
  let c = n;
  for (let k = 0; k < 8; k++) c = c & 1 ? 0xedb88320 ^ (c >>> 1) : c >>> 1;
  return c >>> 0;
});
const crc32 = (buf) => {
  if (typeof zlib.crc32 === "function") return zlib.crc32(buf) >>> 0;
  let c = 0xffffffff;
  for (const b of buf) c = table[(c ^ b) & 0xff] ^ (c >>> 8);
  return (c ^ 0xffffffff) >>> 0;
};

function files(dir) {
  return readdirSync(dir)
    .sort()
    .flatMap((name) => {
      const path = join(dir, name);
      return statSync(path).isDirectory() ? files(path) : [path];
    });
}

function pack(slug, folder) {
  const source = join(root, "plugin");
  const outDir = join(root, "public", folder);
  const locals = [];
  const centrals = [];
  let offset = 0;
  for (const path of files(source)) {
    const name = Buffer.from(slug + "/" + relative(source, path).split("\\").join("/"));
    const data = readFileSync(path);
    const packed = zlib.deflateRawSync(data, { level: 9 });
    const crc = crc32(data);
    // Fixed timestamp: same input → same zip → same checksum.
    const time = 0, date = (2026 - 1980) << 9 | 1 << 5 | 1;

    const local = Buffer.alloc(30);
    local.writeUInt32LE(0x04034b50, 0);
    local.writeUInt16LE(20, 4);
    local.writeUInt16LE(0x0800, 6); // UTF-8 names
    local.writeUInt16LE(8, 8); // deflate
    local.writeUInt16LE(time, 10);
    local.writeUInt16LE(date, 12);
    local.writeUInt32LE(crc, 14);
    local.writeUInt32LE(packed.length, 18);
    local.writeUInt32LE(data.length, 22);
    local.writeUInt16LE(name.length, 26);
    locals.push(local, name, packed);

    const central = Buffer.alloc(46);
    central.writeUInt32LE(0x02014b50, 0);
    central.writeUInt16LE(20, 4);
    central.writeUInt16LE(20, 6);
    central.writeUInt16LE(0x0800, 8);
    central.writeUInt16LE(8, 10);
    central.writeUInt16LE(time, 12);
    central.writeUInt16LE(date, 14);
    central.writeUInt32LE(crc, 16);
    central.writeUInt32LE(packed.length, 20);
    central.writeUInt32LE(data.length, 24);
    central.writeUInt16LE(name.length, 28);
    central.writeUInt32LE(offset, 42);
    centrals.push(central, name);
    offset += local.length + name.length + packed.length;
  }
  const centralSize = centrals.reduce((n, b) => n + b.length, 0);
  const end = Buffer.alloc(22);
  end.writeUInt32LE(0x06054b50, 0);
  end.writeUInt16LE(centrals.length / 2, 8);
  end.writeUInt16LE(centrals.length / 2, 10);
  end.writeUInt32LE(centralSize, 12);
  end.writeUInt32LE(offset, 16);
  const zip = Buffer.concat([...locals, ...centrals, end]);

  const header = readFileSync(join(source, slug + ".php"), "utf8");
  const version = header.match(/^\s*\*\s*Version:\s*([0-9.]+)/m)?.[1];
  if (!version) throw new Error(`${slug}.php has no Version header`);

  mkdirSync(outDir, { recursive: true });
  writeFileSync(join(outDir, slug + ".zip"), zip);
  writeFileSync(
    join(outDir, "version.json"),
    JSON.stringify({ version, sha256: createHash("sha256").update(zip).digest("hex"), size: zip.length }),
  );
  console.log(`${slug} ${version}: ${zip.length} bytes`);
}

pack("bracelance-wheel", "bracelance-wheel");
