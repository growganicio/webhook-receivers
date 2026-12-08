// Optional: makes the XenForo add-on for ONE forum, with its key and signing secret (and its forum
// and author) already set as the options' defaults, for an agency or developer who installs it for a
// client (the client then fills in nothing). The key and secret are made here and kept in a private
// record on this machine (tools/site-record.mjs); neither is ever printed.
//
//   node xenforo/make-for-site.mjs <host, e.g. www.example.com> [out dir] --forum <node id>
//        [--author <username>] [--publish 1|0] [--lang en|it] [--toc "In this article:"]
//
// The host is the one the forum's pages are served from: GrowGanic never follows a redirect.
import { execFileSync } from "node:child_process";
import { mkdirSync, writeFileSync } from "node:fs";
import { dirname, join, resolve } from "node:path";
import { fileURLToPath } from "node:url";
import { siteRecord } from "../tools/site-record.mjs";

const here = dirname(fileURLToPath(import.meta.url));
const args = process.argv.slice(2);
const flag = (name, fallback) => {
  const i = args.indexOf(`--${name}`);
  return i >= 0 && args[i + 1] !== undefined ? args[i + 1] : fallback;
};
const [host, outDir = "for-site"] = args.filter((a, i) => !a.startsWith("--") && !(i > 0 && args[i - 1].startsWith("--")));
const forum = Number(flag("forum", "0"));
if (!Number.isInteger(forum) || forum < 1) throw new Error("--forum is the node id of the forum the articles open in");
const lang = flag("lang", "en");

const { record, path } = siteRecord("xenforo", host, {
  forum,
  author: flag("author", ""),
  publish: Number(flag("publish", "1")),
  lang,
  toc: flag("toc", lang === "it" ? "In questo articolo:" : ""),
});
record.endpoint = `https://${record.host}/?growganic=1&key=${record.key}`;
writeFileSync(path, JSON.stringify(record, null, 2), { mode: 0o600 });

mkdirSync(resolve(outDir), { recursive: true });
const out = resolve(outDir, `growganic-xenforo-${record.domain}.zip`);
execFileSync(
  process.execPath,
  [join(here, "build.mjs"), "--out", out, "--key", record.key, "--secret", record.secret, "--forum", String(record.forum), "--author", record.author, "--publish", String(record.publish), "--lang", record.lang, "--toc", record.toc],
  { stdio: "ignore" },
);
console.log(`package: ${out}`);
console.log(`record: ${path} (endpoint host ${record.host}, forum ${record.forum}, ${record.publish ? "visible at once" : "approval queue"})`);
