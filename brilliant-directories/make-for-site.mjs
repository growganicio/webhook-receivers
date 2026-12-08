// Optional: makes the widget for ONE Brilliant Directories site with its settings already filled in,
// for an agency or developer who installs it for a client (the client then pastes it and fills in
// nothing). The key and the signing secret are made here and kept in a private record on this
// machine (tools/site-record.mjs); neither is ever printed.
//
//   node brilliant-directories/make-for-site.mjs <host, e.g. www.example.com> [out dir]
//        [--post-type <post type ID>] [--author <member ID>] [--page growganic-webhook]
//
// The site's API key is the site's own (Developer Hub, Manage API Keys). Give it in the environment
// as BD_API_KEY to fill it in too; it is written into the widget only, never into the record and
// never printed. Without it, the client pastes it into api_key.
// The host is the one the site's pages are served from: GrowGanic never follows a redirect.
//
// Copyright (C) 2026 CERION SRLS. GPL-2.0-or-later, see LICENSE.
import { mkdirSync, readFileSync, writeFileSync } from "node:fs";
import { dirname, join, resolve } from "node:path";
import { fileURLToPath } from "node:url";
import { siteRecord } from "../tools/site-record.mjs";
import { fillWidget } from "./widget-settings.mjs";

const here = dirname(fileURLToPath(import.meta.url));
const args = process.argv.slice(2);
const flag = (name) => {
  const i = args.indexOf(`--${name}`);
  return i >= 0 && args[i + 1] !== undefined ? args[i + 1] : undefined;
};
const [host, outDir = "for-site"] = args.filter((a, i) => !a.startsWith("--") && !(i > 0 && args[i - 1].startsWith("--")));

// A choice left out keeps the one recorded for this site before, so a second run makes the same widget.
const chosen = {};
const postType = flag("post-type");
if (postType !== undefined) {
  if (postType !== "" && !/^\d{1,9}$/.test(postType)) throw new Error("--post-type is the ID (data_id) of the post type the articles become");
  chosen.postType = postType;
}
const author = flag("author");
if (author !== undefined) {
  if (author !== "" && !/^\d{1,12}$/.test(author)) throw new Error("--author is the member ID of the author of the articles");
  chosen.author = author;
}
const page = flag("page");
if (page !== undefined) {
  if (!/^[a-z0-9][a-z0-9-]{1,60}$/.test(page)) throw new Error("--page is the page's address after the site's, in lower-case letters, digits and hyphens");
  chosen.page = page;
}
const apiKey = (process.env.BD_API_KEY ?? "").trim();

const { record, path } = siteRecord("brilliant-directories", host, chosen);
record.postType ??= "";
record.author ??= "";
record.page ??= "growganic-webhook";
record.endpoint = `https://${record.host}/${record.page}?key=${record.key}`;
writeFileSync(path, JSON.stringify(record, null, 2), { mode: 0o600 });

const widget = fillWidget(readFileSync(join(here, "growganic-widget.php"), "utf8"), {
  key: record.key,
  secret: record.secret,
  api_key: apiKey,
  site: `https://${record.host}`,
  post_type: record.postType,
  author: record.author,
});

const out = resolve(outDir);
mkdirSync(out, { recursive: true });
const file = join(out, `growganic-widget-${record.domain}.php`);
writeFileSync(file, widget, { mode: 0o600 });
console.log(`widget: ${file} (paste all of it into the widget's HTML tab)`);
console.log(`record: ${path} (endpoint host ${record.host}, page /${record.page}, ${apiKey ? "API key filled in" : "API key still to be pasted into api_key"})`);
