// Optional: makes growganic.php for ONE site with its settings already filled in, for an agency or
// developer who installs it for a client (the client then copies nothing). The key and the signing
// secret are made here and kept in a private record on this machine (see tools/site-record.mjs);
// neither is ever printed.
//
//   node php/make-for-site.mjs <host, e.g. www.example.com> [out dir] [--section guides] [--title Guides]
//        [--byline "Site Name"] [--classes classes.json]
//
// The host is the one the site's pages are served from: GrowGanic never follows a redirect.
// --classes: a JSON file of the class names the site's own article pages use (wrap, column,
// article, category, meta, image, content, breadcrumbs), so an article looks like one of theirs.
import { mkdirSync, mkdtempSync, readFileSync, rmSync, statSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { dirname, join, resolve } from "node:path";
import { fileURLToPath } from "node:url";
import { siteRecord } from "../tools/site-record.mjs";
import { zipFolder } from "../tools/zip.mjs";

const here = dirname(fileURLToPath(import.meta.url));
const args = process.argv.slice(2);
const flag = (name, fallback = null) => {
  const i = args.indexOf(`--${name}`);
  return i >= 0 && args[i + 1] ? args[i + 1] : fallback;
};
const positional = args.filter((a, i) => !a.startsWith("--") && !(i > 0 && args[i - 1].startsWith("--")));
const [host, outDir = "for-site"] = positional;

const section = flag("section", "guides");
if (!/^[a-z][a-z0-9-]{1,30}$/.test(section)) throw new Error("--section is a short lower-case folder name");
const title = flag("title", "Guides");
const byline = flag("byline", "");
const classes = flag("classes") ? JSON.parse(readFileSync(resolve(flag("classes")), "utf8")) : {};
const ALLOWED = ["wrap", "column", "article", "category", "meta", "image", "content", "breadcrumbs"];
for (const [k, v] of Object.entries(classes)) {
  if (!ALLOWED.includes(k)) throw new Error(`--classes: unknown entry ${k} (allowed: ${ALLOWED.join(", ")})`);
  if (!/^[A-Za-z0-9_ -]*$/.test(String(v))) throw new Error(`--classes: ${k} has characters a class name cannot have`);
}
const text = (s, what) => {
  if (/['\\\n\r]/.test(s)) throw new Error(`${what} cannot hold a quote, a backslash or a line break`);
  return s;
};

const { record, path } = siteRecord("php", host, { section });
record.endpoint = `https://${record.host}/growganic.php?key=${record.key}`;
writeFileSync(path, JSON.stringify(record, null, 2), { mode: 0o600 });

const phpArray = Object.entries(classes).map(([k, v]) => `'${k}' => '${v}'`).join(", ");
const fill = [
  ["    'key' => '',", `    'key' => '${record.key}',`],
  ["    'secret' => '',", `    'secret' => '${record.secret}',`],
  ["    'section' => 'guides',", `    'section' => '${record.section}',`],
  ["    'section_title' => 'Guides',", `    'section_title' => '${text(title, "--title")}',`],
  ["    'byline' => '',", `    'byline' => '${text(byline, "--byline")}',`],
  ["    'classes' => array(),", `    'classes' => array(${phpArray}),`],
];
let php = readFileSync(join(here, "growganic.php"), "utf8");
for (const [from, to] of fill) {
  if (php.split(from).length !== 2) throw new Error(`the settings line ${from.trim()} is not in growganic.php exactly once`);
  php = php.replace(from, to);
}

const out = resolve(outDir);
mkdirSync(out, { recursive: true });
const work = mkdtempSync(join(tmpdir(), "gg-php-"));
try {
  writeFileSync(join(work, "growganic.php"), php);
  const zip = join(out, `growganic-${record.domain}.zip`);
  zipFolder(work, zip, ["growganic.php"]);
  writeFileSync(join(out, `growganic-${record.domain}.php`), php);
  console.log(`package: ${zip} (${statSync(zip).size} bytes), and the file itself beside it`);
  console.log(`record: ${path} (endpoint host ${record.host}, section /${record.section}/)`);
} finally {
  rmSync(work, { recursive: true, force: true });
}
