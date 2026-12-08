// Runs growganic.php behind PHP's own server, inside a sample site (test/site/), and sends it
// GrowGanic's own requests (fixtures/requests.mjs), checking every answer and every page.
//   node php/test/run.mjs                       (TEST_IMAGE=<https image url> also tests the cover)
//
// Three runs, one per address form the file can serve: short addresses (a router stands in for the
// folder's .htaccess), standard addresses (a server that ignores .htaccess), and addresses through
// the file itself (a site whose own rules take the folder). PHP's server answers one request at a
// time, so the file's own look at the site goes to a second server on the same folder (GG_LOOPBACK).
import { spawn } from "node:child_process";
import { copyFileSync, mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from "node:fs";
import { request as httpRequest } from "node:http";
import { createServer } from "node:net";
import { tmpdir } from "node:os";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { PHP, phpArgs } from "../../tools/php.mjs";
import { checker, deletePayload, publishPayload, sampleArticle, send, testPayload, updatePayload } from "../../fixtures/requests.mjs";

const here = dirname(fileURLToPath(import.meta.url));
const check = checker();
const KEY = "0123456789abcdef0123456789abcdef01234567";
const SECRET = "fedcba9876543210fedcba9876543210fedcba98";
const POST_PATH = "/news/spring-planting-starts-this-weekend-in-the-garden-centre/";
const CLASSES = { wrap: "container", column: "main-col", article: "single-article", meta: "article-meta", content: "article-content" };
const args = phpArgs(["curl", "openssl", "mbstring"]);

const freePort = () =>
  new Promise((resolve) => {
    const s = createServer();
    s.listen(0, "127.0.0.1", () => {
      const { port } = s.address();
      s.close(() => resolve(port));
    });
  });

function router(mode) {
  const pretty = mode === "pretty" ? "true" : "false";
  const taken = mode === "file" ? "true" : "false";
  return `<?php
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$root = $_SERVER['DOCUMENT_ROOT'];
if (${taken} && preg_match('#^/guides(/|$)#', $path)) { http_response_code(404); echo 'this site has no such page'; return true; }
if (${pretty} && preg_match('#^/guides/sitemap\\.xml$#', $path)) { $_GET['sitemap'] = '1'; chdir($root . '/guides'); require $root . '/guides/index.php'; return true; }
if (${pretty} && preg_match('#^/guides/([a-z0-9-]+)/?$#', $path, $m) && !is_dir($root . '/guides/' . $m[1])) { $_GET['a'] = $m[1]; chdir($root . '/guides'); require $root . '/guides/index.php'; return true; }
if (preg_match('#^/gg-data/#', $path) && !preg_match('#\\.php$#', $path)) { http_response_code(403); echo 'denied'; return true; }
if ($path !== '/' && !is_file($root . $path) && !is_dir($root . $path)) { http_response_code(404); echo 'not found'; return true; }
return false;
`;
}

async function startPhp(site, routerFile, port, env = {}) {
  const proc = spawn(PHP, [...args, "-S", `127.0.0.1:${port}`, "-t", site, routerFile], { cwd: site, env: { ...process.env, ...env }, stdio: ["ignore", "pipe", "pipe"] });
  let log = "";
  proc.stdout.on("data", (d) => (log += d));
  proc.stderr.on("data", (d) => (log += d));
  for (let i = 0; i < 60; i += 1) {
    try {
      await fetch(`http://127.0.0.1:${port}/`);
      break;
    } catch {
      await new Promise((r) => setTimeout(r, 100));
    }
  }
  const exited = new Promise((resolve) => proc.once("exit", resolve));
  return { proc, log: () => log, stop: async () => { proc.kill(); await exited; } };
}

/** Removes a test folder; Windows may hold it a moment after its server has exited. */
function cleanUp(path) {
  rmSync(path, { recursive: true, force: true, maxRetries: 10, retryDelay: 200 });
}

const page = async (url) => {
  const res = await fetch(url, { redirect: "manual" });
  return { status: res.status, body: await res.text(), location: res.headers.get("location") };
};

function makeSite(withConfig) {
  const site = mkdtempSync(join(tmpdir(), "gg-php-site-"));
  writeFileSync(join(site, "index.php"), readFileSync(join(here, "site", "home.html"), "utf8").replace(/<\?/g, "&lt;?"));
  mkdirSync(join(site, ...POST_PATH.split("/").filter(Boolean)), { recursive: true });
  writeFileSync(join(site, ...POST_PATH.split("/").filter(Boolean), "index.php"), readFileSync(join(here, "site", "post.html"), "utf8").replace(/<\?/g, "&lt;?"));
  copyFileSync(join(here, "..", "growganic.php"), join(site, "growganic.php"));
  if (withConfig) {
    writeFileSync(
      join(site, "growganic-config.php"),
      `<?php\nreturn ${phpArray({ key: KEY, secret: SECRET, section: "guides", section_title: "Guides", byline: "Green Corner Gardens", classes: CLASSES })};\n`,
    );
  }
  return site;
}

function phpArray(value) {
  if (value && typeof value === "object") {
    return `array(${Object.entries(value).map(([k, v]) => `'${k}' => ${phpArray(v)}`).join(", ")})`;
  }
  return `'${String(value).replace(/\\/g, "\\\\").replace(/'/g, "\\'")}'`;
}

function noWarnings(label, log) {
  const lines = log.split(/\r?\n/).filter((l) => /(warning|notice|deprecated|fatal error|parse error)/i.test(l));
  check(`${label}: no PHP warnings or errors`, lines.length === 0, lines.slice(0, 5).join("\n"));
}

// ---- A file not set up yet: it asks for its two settings and accepts nothing. -----------------------
{
  const site = makeSite(false);
  const routerFile = join(site, "..", `gg-router-${Date.now()}.php`);
  writeFileSync(routerFile, router("folder"));
  const port = await freePort();
  const server = await startPhp(site, routerFile, port);
  const base = `http://127.0.0.1:${port}`;
  const first = await page(`${base}/growganic.php`);
  check("not set up: the page asks for key and secret and suggests two values", first.status === 200 && /Two settings are missing/.test(first.body) && (first.body.match(/<code>[0-9a-f]{40}<\/code>/g) ?? []).length === 2, first.body.slice(0, 300));
  const second = await page(`${base}/growganic.php`);
  check("not set up: the suggested values change on every view (none is kept)", second.body.match(/<code>[0-9a-f]{40}<\/code>/)?.[0] !== first.body.match(/<code>[0-9a-f]{40}<\/code>/)?.[0]);
  const refused = await send(`${base}/growganic.php?key=`, testPayload(), { secret: SECRET });
  check("not set up: every request is refused (503) with the reason", refused.status === 503 && /not set up/.test(refused.json?.error ?? ""), refused.text);
  await server.stop();
  noWarnings("not set up", server.log());
  cleanUp(site);
  cleanUp(routerFile);
}

// ---- The three address forms. ---------------------------------------------------------------------
for (const mode of ["pretty", "folder", "file"]) {
  console.log(`\n=== ${mode} addresses`);
  const site = makeSite(true);
  const routerFile = join(site, "..", `gg-router-${mode}-${Date.now()}.php`);
  writeFileSync(routerFile, router(mode));
  const [p1, p2] = [await freePort(), await freePort()];
  const loop = await startPhp(site, routerFile, p2);
  const main = await startPhp(site, routerFile, p1, { GG_LOOPBACK: `http://127.0.0.1:${p2}` });
  const base = `http://127.0.0.1:${p1}`;
  const endpoint = `${base}/growganic.php?key=${KEY}`;
  const sectionUrl = mode === "file" ? `${base}/growganic.php?list=1` : `${base}/guides/`;
  const sitemapUrl = mode === "pretty" ? `${base}/guides/sitemap.xml` : mode === "file" ? `${base}/growganic.php?sitemap=1` : `${base}/guides/?sitemap=1`;
  const addr = (slug) => (mode === "pretty" ? `${base}/guides/${slug}/` : mode === "file" ? `${base}/growganic.php?a=${slug}` : `${base}/guides/?a=${slug}`);
  const article = sampleArticle();
  const id = "9f54cd7a-6684-44f6-a5d5-74cd9a487edb";

  try {
    const install = await page(`${base}/growganic.php`);
    check("the first visit installs and says what to paste into GrowGanic", install.status === 200 && /Installed on/.test(install.body) && /Custom Integration/.test(install.body) && /Endpoint URL/.test(install.body) && /Signing secret/.test(install.body), `${install.status}`);
    check("the install page never shows the key or the secret", !install.body.includes(KEY) && !install.body.includes(SECRET));
    if (mode === "pretty") check("the install page names the Public article URL pattern", install.body.includes(`${base}/guides/{slug}/`));

    check("a wrong key is refused", (await send(`${base}/growganic.php?key=wrong`, testPayload(), { secret: SECRET })).status === 401);
    check("no signature is refused", (await send(endpoint, testPayload())).status === 401);
    check("a wrong signature is refused", (await send(endpoint, testPayload(), { secret: "0".repeat(40) })).status === 401);
    check("a stale signature is refused", (await send(endpoint, testPayload(), { secret: SECRET, timestamp: Math.floor(Date.now() / 1000) - 3600 })).status === 401);
    const signedFor = JSON.stringify(publishPayload(id, article));
    const forged = await send(endpoint, null, { secret: SECRET, rawBody: signedFor.replace("Vegetable", "Vegetabel"), signedBody: signedFor });
    check("a body changed after signing is refused", forged.status === 401, forged.text);
    const test = await send(endpoint, testPayload(), { secret: SECRET });
    check("the connection test passes", test.status === 200 && test.json?.ok === true, test.text);
    check("the test answer names the URL pattern for this address form", mode === "file" ? test.json?.urlPattern === "" : String(test.json?.urlPattern).includes("{slug}"), test.text);

    const empty = await page(sectionUrl);
    check("the section page is there before any article, and asks not to be indexed", empty.status === 200 && /<h1>Guides<\/h1>/.test(empty.body) && /noindex/.test(empty.body));

    const created = await send(endpoint, publishPayload(id, article), { secret: SECRET, idempotencyKey: "create-1" });
    check("publish answers with the article's id, its address and published", created.status === 200 && created.json?.externalId === id && created.json?.url === addr(article.slug) && created.json?.status === "published", created.text);
    if (article.featuredImageUrl) check("the cover is confirmed with the address sent", created.json?.featuredImageUpdated === true && created.json?.featuredImageUrl === article.featuredImageUrl, created.text);
    const again = await send(endpoint, publishPayload(id, article), { secret: SECRET, idempotencyKey: "create-1" });
    check("the same article sent again keeps one copy and one address", again.json?.url === created.json?.url);

    const shown = await page(created.json?.url ?? addr(article.slug));
    check("the article's page opens", shown.status === 200, `${shown.status}`);
    check("it carries the title, the table and the sources", shown.body.includes(`<h1>${article.title}</h1>`) && shown.body.includes("<table>") && shown.body.includes("<h2>Sources</h2>"));
    check("its head is the article's own", shown.body.includes(`<title>${article.metaTitle}</title>`) && shown.body.includes(`<link rel="canonical" href="${addr(article.slug)}">`) && shown.body.includes('"@type":"Article"'));
    check("one title, one description and one canonical", (shown.body.match(/<title>/g) ?? []).length === 1 && (shown.body.match(/rel="canonical"/g) ?? []).length === 1 && (shown.body.match(/name="description"/g) ?? []).length === 1);
    check("it sits inside the site's own header, menu and footer", shown.body.includes('class="site-header"') && shown.body.includes('class="main-nav"') && shown.body.includes('class="site-footer"'));
    check("it uses the site's own article classes", shown.body.includes('class="single-article gg-article"') && shown.body.includes('class="article-content gg-content"') && shown.body.includes('class="article-meta gg-meta"'));
    check("its look is one of the site's own article pages, not the home page", shown.body.includes("ARTICLE-PAGE-LOOK") && !shown.body.includes("HOME-BANNER-ONLY") && !shown.body.includes("ARTICLE-PAGE-ONLY-CONTENT"));
    check("the model page's own title, description and data are gone from it", !/POST-PAGE-OWN-(DESCRIPTION|TITLE|HEADLINE)/.test(shown.body));
    if (article.featuredImageUrl) {
      const img = shown.body.match(mode === "file" ? /<img src="(\/growganic\.php\?img=[^"]+)"/ : /<img src="(\/guides\/img\/[^"]+)"/)?.[1];
      check("the cover is served from this site", Boolean(img) && (await fetch(`${base}${img}`)).status === 200, img ?? "no image");
    }

    const list = await page(sectionUrl);
    check("the section page lists it", list.status === 200 && list.body.includes(addr(article.slug)) && !/noindex/.test(list.body));
    const map = await page(sitemapUrl);
    check("the sitemap names it", map.status === 200 && map.body.includes(`<loc>${addr(article.slug).replace(/&/g, "&amp;")}</loc>`));
    if (mode === "pretty") {
      const long = await page(`${base}/guides/?a=${article.slug}`);
      check("the long address moves to the short one", long.status === 301 && long.location === addr(article.slug), `${long.status} ${long.location}`);
    }
    if (mode !== "file") {
      const through = await page(`${base}/growganic.php?a=${article.slug}`);
      check("the address through the file moves to the folder's", through.status === 301 && through.location === addr(article.slug), `${through.status} ${through.location}`);
    } else {
      check("the folder's addresses are not this site's to serve, and the file's are", (await page(`${base}/guides/?a=${article.slug}`)).status === 404 && shown.status === 200);
      check("a cover that is not there, or a path out of the folder, is refused", (await page(`${base}/growganic.php?img=nope.jpg`)).status === 404 && (await page(`${base}/growganic.php?img=..%2Fgrowganic.php`)).status === 404);
    }

    const updated = await send(endpoint, updatePayload(id, created.json?.externalId, { ...article, title: "Planning a Small Vegetable Garden", slug: "another-slug" }), { secret: SECRET });
    check("an update keeps the address", updated.status === 200 && updated.json?.url === created.json?.url, updated.text);
    check("and shows the new title", (await page(created.json.url)).body.includes("<h1>Planning a Small Vegetable Garden</h1>"));

    const other = await send(endpoint, publishPayload("11111111-2222-3333-4444-555555555555", article), { secret: SECRET });
    check("another article with the same slug gets an address of its own", other.status === 200 && other.json?.url === addr(`${article.slug}-2`), other.text);

    const draft = await send(endpoint, publishPayload("33333333-2222-3333-4444-555555555555", { ...article, slug: "a-draft", status: "draft" }), { secret: SECRET });
    check("a draft is kept, answered as a draft, with no address yet", draft.status === 200 && draft.json?.url === "" && draft.json?.status === "draft" && (await page(addr("a-draft"))).status === 404, draft.text);
    const live = await send(endpoint, updatePayload("33333333-2222-3333-4444-555555555555", draft.json?.externalId, { ...article, slug: "a-draft", status: "publish" }), { secret: SECRET });
    check("published later, it opens", live.json?.url === addr("a-draft") && live.json?.status === "published" && (await page(addr("a-draft"))).status === 200);

    check("an empty article is refused", (await send(endpoint, publishPayload("22222222-2222-3333-4444-555555555555", { title: "", contentHtml: "" }), { secret: SECRET })).status === 400);
    check("an unknown event is refused", (await send(endpoint, { event: "article.unknown" }, { secret: SECRET })).status === 400);
    check("a page that is not there says so", (await page(addr("no-such-article"))).status === 404);

    for (const f of [`gg-data/articles/${id}.php`, "gg-data/settings.php", "gg-data/shell.php"]) {
      const r = await page(`${base}/${f}`);
      check(`a visitor cannot read ${f}`, !r.body.includes("Vegetable") && !r.body.includes(KEY) && !r.body.includes('"top"'), `${r.status} ${r.body.slice(0, 40)}`);
    }
    const config = await page(`${base}/growganic-config.php`);
    check("a visitor cannot read growganic-config.php", !config.body.includes(KEY) && !config.body.includes(SECRET));

    const gone = await send(endpoint, deletePayload(created.json?.externalId), { secret: SECRET });
    check("a removal takes the article down", gone.status === 200 && gone.json?.externalId === id && (await page(created.json.url)).status === 404, gone.text);
    check("removing it again, or one that was never here, changes nothing", (await send(endpoint, deletePayload(created.json?.externalId), { secret: SECRET })).json?.externalId === "" && (await send(endpoint, deletePayload("never-here"), { secret: SECRET })).json?.externalId === "");
    check("the other articles are still there", (await page(addr(`${article.slug}-2`))).status === 200 && (await page(addr("a-draft"))).status === 200);
  } finally {
    await main.stop();
    await loop.stop();
    noWarnings(mode, main.log() + loop.log());
    cleanUp(site);
    cleanUp(routerFile);
  }
}

// ---- A visitor's Host header never chooses the page around the articles. --------------------------
// Only the address the site was set up at is asked for its own look. p2 stands for that address (a
// second server on the same folder, as above); p3 is another site, named by a forged Host header.
{
  console.log("\n=== a forged Host header");
  const site = makeSite(true);
  const other = mkdtempSync(join(tmpdir(), "gg-php-other-"));
  writeFileSync(join(other, "index.php"), "<!doctype html><html><head><title>Other</title></head><body><header>OTHER-SITE-HEADER</header><main>x</main><footer>other</footer></body></html>");
  const routerFile = join(site, "..", `gg-router-host-${Date.now()}.php`);
  writeFileSync(routerFile, router("file"));
  const [p1, p2, p3] = [await freePort(), await freePort(), await freePort()];
  const main = await startPhp(site, routerFile, p1);
  const own = await startPhp(site, routerFile, p2);
  const stranger = await startPhp(other, routerFile, p3);
  const pageAs = (path, host) =>
    new Promise((resolve, reject) => {
      const req = httpRequest({ host: "127.0.0.1", port: p1, path, headers: { Host: host } }, (res) => {
        let body = "";
        res.setEncoding("utf8");
        res.on("data", (d) => (body += d));
        res.on("end", () => resolve({ status: res.statusCode, body }));
      });
      req.on("error", reject);
      req.end();
    });
  try {
    const early = await pageAs("/growganic.php?list=1", `127.0.0.1:${p3}`);
    check("before set-up, a forged Host gets no other site's page", early.status === 200 && !early.body.includes("OTHER-SITE-HEADER"), early.body.slice(0, 200));
    const setup = await pageAs("/growganic.php", `127.0.0.1:${p2}`);
    check("the set-up page keeps the address it was opened at", setup.status === 200 && /Installed on/.test(setup.body), setup.body.slice(0, 200));
    rmSync(join(site, "gg-data", "shell.php"), { force: true });
    const forged = await pageAs("/growganic.php?list=1", `127.0.0.1:${p3}`);
    check("after set-up, a forged Host still gets the site's own look", !forged.body.includes("OTHER-SITE-HEADER") && forged.body.includes('class="site-header"'), forged.body.slice(0, 200));
    const visitor = await pageAs("/growganic.php?list=1", `127.0.0.1:${p1}`);
    check("and every visitor after it does too", !visitor.body.includes("OTHER-SITE-HEADER") && visitor.body.includes('class="site-header"'), visitor.body.slice(0, 200));
  } finally {
    await main.stop();
    await own.stop();
    await stranger.stop();
    noWarnings("forged Host", main.log() + own.log() + stranger.log());
    cleanUp(site);
    cleanUp(other);
    cleanUp(routerFile);
  }
}

process.exit(check.summary() ? 1 : 0);
