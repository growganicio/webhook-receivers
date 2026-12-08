// Builds the Joomla package (Joomla 4 and 5), the zip installed under System, Install, Extensions.
//
//   node joomla/build.mjs [--out dist/growganic-joomla.zip]
//
// Without flags it is the public package: the site makes its own key and signing secret at
// installation and shows them. With --key (and --secret, --state) it is a package made for one
// site, which carries that site's key and secret so its owner copies nothing; make-for-site.mjs
// keeps the private record and calls this.
//   node joomla/build.mjs --out for-site.zip --key <40 hex> --secret <40 hex> --state 0
import { cpSync, existsSync, mkdirSync, mkdtempSync, rmSync, statSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { dirname, join, resolve } from "node:path";
import { fileURLToPath } from "node:url";
import { zipFolder } from "../tools/zip.mjs";

const here = dirname(fileURLToPath(import.meta.url));
const arg = (name) => {
  const i = process.argv.indexOf(`--${name}`);
  return i > 0 ? process.argv[i + 1] : null;
};
const out = resolve(arg("out") ?? join(here, "..", "dist", "growganic-joomla.zip"));
const key = arg("key");
const secret = arg("secret");
const state = arg("state");
for (const [name, value] of [["key", key], ["secret", secret]]) {
  if (value != null && !/^[a-f0-9]{40}$/.test(value)) throw new Error(`--${name} must be 40 hex characters`);
}
if (secret && !key) throw new Error("--secret needs --key");
if (state != null && !/^[01]$/.test(state)) throw new Error("--state is 0 (unpublished, for review) or 1 (published)");

const work = mkdtempSync(join(tmpdir(), "gg-joomla-"));
try {
  cpSync(join(here, "plg_system_growganic"), work, { recursive: true });
  cpSync(join(here, "..", "LICENSE"), join(work, "LICENSE"));
  const members = ["growganic.xml", "script.php", "services", "src", "language", "LICENSE"];
  if (key) {
    const lines = [`'key' => '${key}'`];
    if (secret) lines.push(`'secret' => '${secret}'`);
    if (state != null) lines.push(`'state' => ${state}`);
    writeFileSync(join(work, "preset.php"), `<?php\n\n\\defined('_JEXEC') or die;\n\nreturn [${lines.join(", ")}];\n`);
    members.push("preset.php");
  }
  mkdirSync(dirname(out), { recursive: true });
  if (existsSync(out)) rmSync(out);
  const files = zipFolder(work, out, members);
  console.log(`${out} (${statSync(out).size} bytes, ${files} files)${key ? ", made for one site" : ""}`);
} finally {
  rmSync(work, { recursive: true, force: true });
}
