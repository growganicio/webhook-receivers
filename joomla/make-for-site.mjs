// Optional: makes the Joomla package for ONE site, with its key and signing secret already inside,
// for an agency or developer who installs it for a client (the client then copies nothing). The
// key and secret are made here and kept in a private record on this machine (tools/site-record.mjs);
// neither is ever printed.
//
//   node joomla/make-for-site.mjs <host, e.g. www.example.com> [state: 0 review | 1 published] [out dir]
//
// The host is the one the site's pages are served from: GrowGanic never follows a redirect.
import { execFileSync } from "node:child_process";
import { mkdirSync, writeFileSync } from "node:fs";
import { dirname, join, resolve } from "node:path";
import { fileURLToPath } from "node:url";
import { siteRecord } from "../tools/site-record.mjs";

const here = dirname(fileURLToPath(import.meta.url));
const [host, state = "0", outDir = "for-site"] = process.argv.slice(2);
if (!/^[01]$/.test(state)) throw new Error("state is 0 (articles arrive unpublished, for review) or 1 (published at once)");

const { record, path } = siteRecord("joomla", host, { state: Number(state) });
record.endpoint = `https://${record.host}/?growganic=1&key=${record.key}`;
writeFileSync(path, JSON.stringify(record, null, 2), { mode: 0o600 });

mkdirSync(resolve(outDir), { recursive: true });
const out = resolve(outDir, `growganic-joomla-${record.domain}.zip`);
execFileSync(process.execPath, [join(here, "build.mjs"), "--out", out, "--key", record.key, "--secret", record.secret, "--state", String(record.state)], { stdio: "ignore" });
console.log(`package: ${out}`);
console.log(`record: ${path} (endpoint host ${record.host}, ${record.state === 0 ? "articles arrive unpublished, for review" : "articles arrive published"})`);
