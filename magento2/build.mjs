// Builds the Magento 2 package: a zip holding app/code/GrowGanic/Receiver, to unpack in the shop's
// main folder, with a short install note and the licence.
//
//   node magento2/build.mjs [--out dist/growganic-magento2.zip]
//
// Without flags it is the public package: the shop's owner fills in the key and the signing secret
// under Stores, Configuration, GrowGanic, Articles. With --key and --secret it is a package made for
// one shop, whose defaults already carry them (make-for-site.mjs keeps the private record and calls
// this):
//   node magento2/build.mjs --out for-site.zip --key <40 hex> --secret <40 hex> [--section guides] [--review 1]
import { cpSync, existsSync, mkdirSync, mkdtempSync, readFileSync, rmSync, statSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { dirname, join, resolve } from "node:path";
import { fileURLToPath } from "node:url";
import { zipFolder } from "../tools/zip.mjs";

const here = dirname(fileURLToPath(import.meta.url));
const arg = (name) => {
  const i = process.argv.indexOf(`--${name}`);
  return i > 0 ? process.argv[i + 1] : null;
};
const out = resolve(arg("out") ?? join(here, "..", "dist", "growganic-magento2.zip"));
const key = arg("key");
const secret = arg("secret");
const section = arg("section");
const review = arg("review");
for (const [name, value] of [["key", key], ["secret", secret]]) {
  if (value != null && !/^[a-f0-9]{40}$/.test(value)) throw new Error(`--${name} must be 40 hex characters`);
}
if (Boolean(key) !== Boolean(secret)) throw new Error("--key and --secret go together");
if (section != null && !/^[a-z0-9-]{2,40}$/.test(section)) throw new Error("--section: lower case letters, digits and dashes");
if (review != null && !/^[01]$/.test(review)) throw new Error("--review is 1 (new pages arrive disabled) or 0 (live at once)");
const forOneShop = Boolean(key);

const note = `GrowGanic for Magento 2

Every article GrowGanic writes for your shop becomes a CMS page of its own at
<your shop>/<section>/<article>.html, with its cover, meta title and description. Nothing else in
the shop is changed, and GrowGanic holds no password of your shop.

Install (as for any Magento module, on the server's command line):
1. Upload the app folder of this zip into the shop's main folder
   (the module then sits in app/code/GrowGanic/Receiver).
2. In the main folder run:
   bin/magento module:enable GrowGanic_Receiver
   bin/magento setup:upgrade
   bin/magento setup:di:compile
   bin/magento cache:flush
${
  forOneShop
    ? `3. That is all: this package was made for your shop and already carries its key and signing
   secret. Whoever prepared it for you connects it in GrowGanic.`
    : `3. In the admin, open Stores, Configuration, GrowGanic, Articles and fill in a Key and a Signing
   secret: two different values of at least 16 letters and digits (for example the output of
   "openssl rand -hex 20", run twice). Save.
4. In GrowGanic, open Site, then Developers, and press Send each article to your own app (the
   Custom Integration). Endpoint URL: your shop's address followed by /growganic/receive?key= and
   your key. Signing secret: your signing secret. Click Connect and test.`
}

Full instructions: https://github.com/growganicio/webhook-receivers/tree/main/magento2
Questions: hey@growganic.io

The GrowGanic Team
`;

const work = mkdtempSync(join(tmpdir(), "gg-magento2-"));
try {
  const target = join(work, "app", "code", "GrowGanic", "Receiver");
  mkdirSync(target, { recursive: true });
  cpSync(join(here, "app", "code", "GrowGanic", "Receiver"), target, { recursive: true });
  cpSync(join(here, "..", "LICENSE"), join(target, "LICENSE"));
  if (forOneShop) {
    const configPath = join(target, "etc", "config.xml");
    let xml = readFileSync(configPath, "utf8");
    const fill = [
      ["<key></key>", `<key>${key}</key>`],
      ["<secret></secret>", `<secret>${secret}</secret>`],
      ["<section>guides</section>", `<section>${section ?? "guides"}</section>`],
      ["<review>0</review>", `<review>${review ?? "0"}</review>`],
    ];
    for (const [from, to] of fill) {
      if (xml.split(from).length !== 2) throw new Error(`${from} is not in etc/config.xml exactly once`);
      xml = xml.replace(from, to);
    }
    writeFileSync(configPath, xml);
  }
  writeFileSync(join(work, "README.txt"), note.replace(/\n/g, "\r\n"));
  writeFileSync(join(work, "LICENSE"), readFileSync(join(here, "..", "LICENSE")));
  mkdirSync(dirname(out), { recursive: true });
  if (existsSync(out)) rmSync(out);
  const files = zipFolder(work, out, ["app", "README.txt", "LICENSE"]);
  console.log(`${out} (${statSync(out).size} bytes, ${files} files)${forOneShop ? ", made for one shop" : ""}`);
} finally {
  rmSync(work, { recursive: true, force: true });
}
