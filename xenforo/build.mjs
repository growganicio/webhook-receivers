// Builds the XenForo add-on package (XenForo 2.2 and 2.3), in XenForo's own archive layout:
// upload/src/addons/GrowGanic/Publisher/..., with hashes.json for the forum's File health check.
//
//   node xenforo/build.mjs [--out dist/growganic-xenforo.zip]
//
// Without flags it is the public package: the forum's owner fills in the key, the signing secret,
// the forum and the author under Setup, Options, GrowGanic. With --key and --secret it is a package
// made for one forum, whose option defaults already carry them (make-for-site.mjs keeps the private
// record and calls this):
//   node xenforo/build.mjs --out for-site.zip --key <40 hex> --secret <40 hex> --forum <node id>
//        [--author <username>] [--publish 1|0] [--lang en|it] [--toc "In this article:"]
// --dir leaves the built folder in place for a test and prints its path instead of zipping it.
import { createHash } from "node:crypto";
import { cpSync, existsSync, mkdirSync, mkdtempSync, readdirSync, readFileSync, rmSync, statSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { dirname, join, relative, resolve, sep } from "node:path";
import { fileURLToPath } from "node:url";
import { zipFolder } from "../tools/zip.mjs";

const here = dirname(fileURLToPath(import.meta.url));
const arg = (name, fallback = null) => {
  const i = process.argv.indexOf(`--${name}`);
  return i > 0 ? process.argv[i + 1] : fallback;
};
const out = resolve(arg("out") ?? join(here, "..", "dist", "growganic-xenforo.zip"));
const key = arg("key", "");
const secret = arg("secret", "");
const forum = Number(arg("forum", "0"));
const author = arg("author", "");
const publish = arg("publish", "1");
const lang = arg("lang", "en");
const toc = arg("toc", lang === "it" ? "In questo articolo:" : "");
const workOnly = process.argv.includes("--dir");
const DASHES = new RegExp(`[${String.fromCharCode(0x2013, 0x2014)}]`);

for (const [name, value] of [["key", key], ["secret", secret]]) {
  if (value !== "" && !/^[A-Za-z0-9]{16,64}$/.test(value)) throw new Error(`--${name} must be 16 to 64 letters and digits`);
}
if (Boolean(key) !== Boolean(secret)) throw new Error("--key and --secret go together");
if (!Number.isInteger(forum) || forum < 0) throw new Error("--forum is the node id of the forum the articles open in");
if (!/^[01]$/.test(publish)) throw new Error("--publish is 1 (visible at once) or 0 (approval queue)");
if (!["it", "en"].includes(lang)) throw new Error("--lang is en or it");
if (/['\\\n<>&]/.test(author) || /['\\\n<>&]/.test(toc)) throw new Error("--author and --toc are plain text");
if (DASHES.test(toc)) throw new Error("--toc: no dashes");

const VERSION_ID = 1010070;
const VERSION = "1.1.0";
const ADDON = "src/addons/GrowGanic/Publisher";

const T = {
  en: {
    description: "Publishes the articles GrowGanic writes as new discussions in your forum.",
    group: "GrowGanic",
    groupDescription: "The articles GrowGanic writes for this forum: how GrowGanic reaches it, which forum they open in, who writes them and whether they are visible at once.",
    key: "Key",
    keyExplain: "At least 16 letters and digits, made up for this forum (for example the output of: openssl rand -hex 20). In GrowGanic, the Endpoint URL is your forum's address followed by /?growganic=1&key= and this key.",
    secret: "Signing secret",
    secretExplain: "At least 16 letters and digits, different from the key. Paste the same value under Signing secret in GrowGanic: every request must carry GrowGanic's signature made with it, at most 5 minutes earlier.",
    forum: "Forum for the articles",
    forumExplain: "The number of the forum each article opens a new discussion in: the number after the dot in the forum's address (for example forums/articles.12/).",
    author: "Author of the articles",
    authorExplain: "The username the articles are posted with. When no member has that name, they are posted by the forum's first super administrator.",
    publish: "Visible at once",
    publishExplain: "On: each new article is visible as soon as it arrives. Off: each new article waits in the approval queue and becomes visible when approved. A discussion already on the forum always keeps its state.",
    toc: "Line above the list of sections",
    tocExplain: "When it is filled in (for example: In this article:), an article with three sections or more opens with this line and a numbered list of its sections. Empty: no list.",
  },
  it: {
    description: "Pubblica gli articoli scritti da GrowGanic come nuove discussioni del forum.",
    group: "GrowGanic",
    groupDescription: "Gli articoli che GrowGanic scrive per questo forum: come GrowGanic lo raggiunge, in quale forum escono, con quale autore e se sono visibili subito.",
    key: "Chiave",
    keyExplain: "Almeno 16 lettere e cifre, inventate per questo forum (per esempio il risultato di: openssl rand -hex 20). In GrowGanic, l'Endpoint URL è l'indirizzo del forum seguito da /?growganic=1&key= e da questa chiave.",
    secret: "Segreto di firma",
    secretExplain: "Almeno 16 lettere e cifre, diverse dalla chiave. Incollate lo stesso valore in GrowGanic, sotto Signing secret: ogni richiesta deve portare la firma di GrowGanic fatta con esso, al massimo 5 minuti prima.",
    forum: "Forum degli articoli",
    forumExplain: "Il numero del forum in cui ogni articolo apre una nuova discussione: è il numero dopo il punto nell'indirizzo del forum (per esempio forums/articoli.12/).",
    author: "Autore degli articoli",
    authorExplain: "Il nome utente con cui escono gli articoli. Se il nome non esiste, gli articoli escono con il primo super amministratore del forum.",
    publish: "Visibili subito",
    publishExplain: "Acceso: ogni nuovo articolo è visibile appena arriva. Spento: ogni nuovo articolo attende nella coda di approvazione e diventa visibile quando viene approvato. Una discussione già sul forum conserva sempre lo stato che ha.",
    toc: "Riga sopra l'elenco delle sezioni",
    tocExplain: "Se compilata (per esempio: In questo articolo:), un articolo con tre sezioni o più si apre con questa riga e un elenco numerato delle sue sezioni. Vuota: nessun elenco.",
  },
}[lang];

const xml = (s) => s.replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;").replace(/"/g, "&quot;");
const cdata = (s) => `<![CDATA[${s.replace(/]]>/g, "]]]]><![CDATA[>")}]]>`;
const phrase = (title, text) => `  <phrase title="${title}" version_id="${VERSION_ID}" version_string="${VERSION}">${cdata(text)}</phrase>`;
const NS = ["GrowGanic", "Publisher", "Listener"].join(String.fromCharCode(92));

const files = {
  "addon.json": JSON.stringify(
    {
      legacy_addon_id: "",
      title: "GrowGanic",
      description: T.description,
      version_id: VERSION_ID,
      version_string: VERSION,
      dev: "GrowGanic",
      dev_url: "https://growganic.io",
      faq_url: "",
      support_url: "https://github.com/growganicio/webhook-receivers",
      extra_urls: [],
      require: { XF: [2020070, "XenForo 2.2.0+"] },
      icon: "icon.png",
    },
    null,
    4,
  ),
  "_data/code_event_listeners.xml": `<?xml version="1.0" encoding="utf-8"?>
<code_event_listeners>
  <listener event_id="app_pub_start_end" execute_order="10" callback_class="${NS}" callback_method="appPubStartEnd" active="1" description="${xml("Receives the articles GrowGanic sends (requests with ?growganic=1 only)")}"/>
</code_event_listeners>
`,
  "_data/option_groups.xml": `<?xml version="1.0" encoding="utf-8"?>
<option_groups>
  <group group_id="growganic" icon="fa-newspaper" display_order="5000" debug_only="0"/>
</option_groups>
`,
  "_data/options.xml": `<?xml version="1.0" encoding="utf-8"?>
<options>
  <option option_id="growganicKey" edit_format="textbox" data_type="string" advanced="0">
    <default_value>${xml(key)}</default_value>
    <relation group_id="growganic" display_order="10"/>
  </option>
  <option option_id="growganicSecret" edit_format="textbox" data_type="string" advanced="0">
    <default_value>${xml(secret)}</default_value>
    <relation group_id="growganic" display_order="20"/>
  </option>
  <option option_id="growganicForumId" edit_format="spinbox" data_type="unsigned_integer" advanced="0">
    <default_value>${forum}</default_value>
    <edit_format_params>min=0</edit_format_params>
    <relation group_id="growganic" display_order="30"/>
  </option>
  <option option_id="growganicAuthor" edit_format="textbox" data_type="string" advanced="0">
    <default_value>${xml(author)}</default_value>
    <relation group_id="growganic" display_order="40"/>
  </option>
  <option option_id="growganicPublishNow" edit_format="onoff" data_type="boolean" advanced="0">
    <default_value>${publish}</default_value>
    <relation group_id="growganic" display_order="50"/>
  </option>
  <option option_id="growganicTocLabel" edit_format="textbox" data_type="string" advanced="0">
    <default_value>${xml(toc)}</default_value>
    <relation group_id="growganic" display_order="60"/>
  </option>
</options>
`,
  "_data/phrases.xml": `<?xml version="1.0" encoding="utf-8"?>
<phrases>
${[
  phrase("option_group.growganic", T.group),
  phrase("option_group_description.growganic", T.groupDescription),
  phrase("option.growganicKey", T.key),
  phrase("option_explain.growganicKey", T.keyExplain),
  phrase("option.growganicSecret", T.secret),
  phrase("option_explain.growganicSecret", T.secretExplain),
  phrase("option.growganicForumId", T.forum),
  phrase("option_explain.growganicForumId", T.forumExplain),
  phrase("option.growganicAuthor", T.author),
  phrase("option_explain.growganicAuthor", T.authorExplain),
  phrase("option.growganicPublishNow", T.publish),
  phrase("option_explain.growganicPublishNow", T.publishExplain),
  phrase("option.growganicTocLabel", T.toc),
  phrase("option_explain.growganicTocLabel", T.tocExplain),
].join("\n")}
</phrases>
`,
};

for (const [name, text] of Object.entries(files)) {
  if (DASHES.test(text)) throw new Error(`${name} contains a dash`);
}

const work = mkdtempSync(join(tmpdir(), "gg-xenforo-"));
try {
  const addonDir = join(work, "upload", ...ADDON.split("/"));
  cpSync(join(here, "addon", "upload"), join(work, "upload"), { recursive: true });
  mkdirSync(join(addonDir, "_data"), { recursive: true });
  for (const [name, text] of Object.entries(files)) writeFileSync(join(addonDir, ...name.split("/")), text.replace(/\r\n/g, "\n"));
  cpSync(join(here, "icon.png"), join(addonDir, "icon.png"));
  cpSync(join(here, "..", "LICENSE"), join(addonDir, "LICENSE"));

  // hashes.json: every file under upload/ but itself, sha256, keyed by its path below upload/,
  // sorted the way XenForo sorts it (natural, case-insensitive), pretty-printed, no final newline.
  const list = [];
  const walk = (dir) => {
    for (const entry of readdirSync(dir)) {
      if (entry.startsWith(".")) continue;
      const full = join(dir, entry);
      if (statSync(full).isDirectory()) walk(full);
      else list.push(full);
    }
  };
  walk(join(work, "upload"));
  const hashes = {};
  const collator = new Intl.Collator("en", { numeric: true, sensitivity: "base" });
  for (const path of list
    .map((f) => relative(join(work, "upload"), f).split(sep).join("/"))
    .filter((p) => p !== `${ADDON}/hashes.json`)
    .sort(collator.compare)) {
    hashes[path] = createHash("sha256").update(readFileSync(join(work, "upload", ...path.split("/")))).digest("hex");
  }
  writeFileSync(join(addonDir, "hashes.json"), JSON.stringify(hashes, null, 4));

  if (workOnly) {
    console.log(work);
    process.exit(0);
  }
  mkdirSync(dirname(out), { recursive: true });
  if (existsSync(out)) rmSync(out);
  const count = zipFolder(work, out, ["upload"]);
  console.log(`${out} (${statSync(out).size} bytes, ${count} files)${key ? ", made for one forum" : ""}`);
} finally {
  if (!workOnly) rmSync(work, { recursive: true, force: true });
}
