// Optional: makes the Magento 2 package for ONE shop, with its key and signing secret already set as
// the module's defaults, for an agency or developer who installs it for a client (the client then
// fills in nothing). The key and secret are made here and kept in a private record on this machine
// (tools/site-record.mjs); neither is ever printed.
//
//   node magento2/make-for-site.mjs <host, e.g. www.example.com> [out dir] [--section guides] [--review 1|0]
//
// The host is the one the shop's pages are served from: GrowGanic never follows a redirect.
import { execFileSync } from "node:child_process";
import { mkdirSync, writeFileSync } from "node:fs";
import { dirname, join, resolve } from "node:path";
import { fileURLToPath } from "node:url";
import { siteRecord } from "../tools/site-record.mjs";

const here = dirname(fileURLToPath(import.meta.url));
const args = process.argv.slice(2);
const flag = (name, fallback) => {
  const i = args.indexOf(`--${name}`);
  return i >= 0 && args[i + 1] ? args[i + 1] : fallback;
};
const [host, outDir = "for-site"] = args.filter((a, i) => !a.startsWith("--") && !(i > 0 && args[i - 1].startsWith("--")));
const section = flag("section", "guides");
const review = flag("review", "0");

const { record, path } = siteRecord("magento2", host, { section, review: Number(review) });
record.endpoint = `https://${record.host}/growganic/receive?key=${record.key}`;
writeFileSync(path, JSON.stringify(record, null, 2), { mode: 0o600 });

mkdirSync(resolve(outDir), { recursive: true });
const out = resolve(outDir, `growganic-magento2-${record.domain}.zip`);
execFileSync(process.execPath, [join(here, "build.mjs"), "--out", out, "--key", record.key, "--secret", record.secret, "--section", section, "--review", review], { stdio: "ignore" });
console.log(`package: ${out}`);
console.log(`record: ${path} (endpoint host ${record.host}, section /${section}/, ${record.review === 1 ? "new pages arrive disabled for review" : "live at once"})`);
