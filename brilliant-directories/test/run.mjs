// Runs the widget the way a Brilliant Directories page of the type Custom Widget as Web Page runs it
// (test/bd-page.php, behind PHP's own web server), against a stand-in for the site's API and its post
// pages (test/bd-api.mjs), and sends it GrowGanic's own requests (fixtures/requests.mjs), checking
// every answer and what the site holds afterwards.
//   node brilliant-directories/test/run.mjs
//
// Copyright (C) 2026 CERION SRLS. GPL-2.0-or-later, see LICENSE.
import { spawn } from "node:child_process";
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from "node:fs";
import { createServer as createHttpServer } from "node:http";
import { createServer } from "node:net";
import { tmpdir } from "node:os";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { PHP, phpArgs } from "../../tools/php.mjs";
import { checker, deletePayload, publishPayload, sampleArticle, send, testPayload, updatePayload } from "../../fixtures/requests.mjs";
import { fillWidget } from "../widget-settings.mjs";
import { ALL_PERMISSIONS, seedSite, startBdApi } from "./bd-api.mjs";

const here = dirname(fileURLToPath(import.meta.url));
const check = checker();
const KEY = "0123456789abcdef0123456789abcdef01234567";
const SECRET = "fedcba9876543210fedcba9876543210fedcba98";
const API_KEY = "bd-api-key-4c1f0e7a9b2d4c6e8f1a3b5c7d9e0f12";
const PAGE = "/growganic-webhook";
const COVER = "https://cdn.growganic.test/articles/0b6f1c1e/1473829601.webp";
const article = sampleArticle({ featuredImageUrl: COVER, tags: ["Gardening", "vegetables", "small-space gardens"] });
const articleId = "0b6f1c1e-5d1a-4c55-9a52-3f2d8c1e7a10";
const source = readFileSync(join(here, "..", "growganic-widget.php"), "utf8");
const answers = [];

const freePort = () =>
  new Promise((resolve) => {
    const s = createServer();
    s.listen(0, "127.0.0.1", () => {
      const { port } = s.address();
      s.close(() => resolve(port));
    });
  });

/** Sends one request and keeps the answer, to check later that no answer holds a backslash. */
async function ask(url, payload, options = {}) {
  const r = await send(url, payload, options);
  answers.push(r.text);
  return r;
}

/** A site: the stand-in API with its options, and the widget with its settings, served on its page. */
async function site({ api: apiOptions = {}, settings = {}, mbstring = true } = {}, scenario) {
  const api = await startBdApi({ apiKey: API_KEY, ...apiOptions });
  const dir = mkdtempSync(join(tmpdir(), "gg-bd-site-"));
  const widget = join(dir, "widget.php");
  writeFileSync(widget, fillWidget(source, { key: KEY, secret: SECRET, api_key: API_KEY, site: api.url, ...settings }));
  const port = await freePort();
  const server = spawn(PHP, [...phpArgs(mbstring ? ["curl", "openssl", "mbstring"] : ["curl", "openssl"]), "-S", `127.0.0.1:${port}`, join(here, "bd-page.php")], {
    env: { ...process.env, BD_WIDGET: widget, BD_PAGE_PATH: PAGE },
    stdio: ["ignore", "pipe", "pipe"],
  });
  let log = "";
  server.stdout.on("data", (d) => (log += d));
  server.stderr.on("data", (d) => (log += d));
  const exited = new Promise((resolve) => server.once("exit", resolve));
  const base = `http://127.0.0.1:${port}`;
  for (let i = 0; i < 60; i += 1) {
    try {
      await fetch(`${base}/`);
      break;
    } catch {
      await new Promise((r) => setTimeout(r, 100));
    }
  }
  try {
    await scenario({ base, endpoint: `${base}${PAGE}?key=${KEY}`, api, state: api.state, port });
  } finally {
    server.kill();
    await exited;
    await api.close();
    const problems = log.split(/\r?\n/).filter((l) => /(warning|notice|deprecated|fatal error|parse error)/i.test(l));
    check("no PHP warnings or errors", problems.length === 0, problems.slice(0, 5).join("\n"));
    rmSync(dir, { recursive: true, force: true, maxRetries: 10, retryDelay: 200 });
  }
}

const ours = (state) => Object.values(state.meta).filter((m) => m.database === "data_posts" && m.key === "growganic_article_id");
const writes = (state) => state.calls.filter((c) => c.method !== "GET");
const postOf = (state, id) => state.posts[String(id)];

// ---- The widget as BD's widget editor needs it. -------------------------------------------------
console.log("\n=== the widget's own text");
check("it holds no backslash (the widget editor drops them)", !source.includes("\\"));
check("it declares nothing of its own and never writes the word function", !/function/i.test(source));
check("it never ends the request (exit or die)", !/\b(exit|die)\b/.test(source));
check("it is one PHP block from its first character to its last", source.startsWith("<?php\n") && !source.includes("?>"));
check("it holds no text BD reads as its own codes", !source.includes("%%%") && !source.toLowerCase().includes("[widget="));
const names = [...new Set(source.match(/\$[A-Za-z_][A-Za-z0-9_]*/g) ?? [])].filter((n) => !/^\$gg_/.test(n) && n !== "$_SERVER" && n !== "$_GET");
check("every variable it sets starts with gg_, so the page's own are never touched", names.length === 0, names.join(", "));

// ---- Not set up yet. ----------------------------------------------------------------------------
await site({ settings: { key: "", secret: "", api_key: "" } }, async ({ endpoint, state }) => {
  console.log("\n=== a widget not set up yet");
  const r = await ask(endpoint, testPayload(), { secret: SECRET });
  check("every request is refused (503) and the answer says where to fill in the settings", r.status === 503 && /Widget Manager/.test(r.json?.error ?? ""), r.text);
  check("and nothing is asked of the site", state.calls.length === 0);
});

// ---- The whole life of an article. --------------------------------------------------------------
for (const emptyList of ["success", "error400"]) {
  await site({ api: { emptyList, leanCreate: emptyList === "error400" } }, async ({ base, endpoint, api, state }) => {
    console.log(`\n=== an article from start to removal (empty lists answered as ${emptyList === "success" ? "an empty success" : "an error with total 0"}${emptyList === "error400" ? ", a new post answered with its id only" : ""})`);
    let r = await ask(`${base}${PAGE}`, testPayload(), { secret: SECRET, method: "GET" });
    check("a visitor who opens the page gets a short JSON answer (405), not a page of the site", r.status === 405 && /application\/json/.test(r.headers.get("content-type") ?? "") && /GrowGanic/.test(r.json?.error ?? ""), r.text);
    check("a wrong key is refused (401)", (await ask(`${base}${PAGE}?key=${"0".repeat(40)}`, testPayload(), { secret: SECRET })).status === 401);
    check("no key is refused (401)", (await ask(`${base}${PAGE}`, testPayload(), { secret: SECRET })).status === 401);
    check("no signature is refused (401)", (await ask(endpoint, testPayload())).status === 401);
    check("a wrong signature is refused (401)", (await ask(endpoint, testPayload(), { secret: "f".repeat(40) })).status === 401);
    check("an hour-old signature is refused (401)", (await ask(endpoint, testPayload(), { secret: SECRET, timestamp: Math.floor(Date.now() / 1000) - 3600 })).status === 401);
    const signedFor = JSON.stringify(publishPayload(articleId, article));
    check("a body changed after signing is refused (401)", (await ask(endpoint, null, { secret: SECRET, rawBody: signedFor.replace("Vegetable", "Vegetabel"), signedBody: signedFor })).status === 401);
    check("a body that is not JSON is refused (400)", (await ask(endpoint, { event: "test" }, { secret: SECRET, rawBody: "not json" })).status === 400);
    check("a body over 4 MB is refused (413)", (await ask(endpoint, { event: "test" }, { secret: SECRET, rawBody: "x".repeat(4194305) })).status === 413);
    check("none of these asked anything of the site", state.calls.length === 0, JSON.stringify(state.calls.slice(0, 3)));

    r = await ask(endpoint, testPayload(), { secret: SECRET });
    check("the connection test answers 200 as JSON", r.status === 200 && r.json?.ok === true && /application\/json/.test(r.headers.get("content-type") ?? ""), r.text);
    check("it names the post type and the author it found", r.json?.postType?.id === "14" && r.json?.postType?.name === "Website Blog Article" && r.json?.author === "7", r.text);
    check("it says the site's API accepted the key", r.json?.apiKey === "accepted" && r.json?.site === api.url, r.text);
    check("it saves nothing", writes(state).length === 0, JSON.stringify(writes(state)));
    check("every call carried the API key and form fields only", state.calls.every((c) => c.path.startsWith("/api/v2/")));

    r = await ask(endpoint, publishPayload(articleId, article), { secret: SECRET, idempotencyKey: "create-1" });
    const first = r.json;
    check("publish answers 200 with the post's id, its address and published", r.status === 200 && /^\d+$/.test(first?.externalId ?? "") && first?.url === `${api.url}/blog/how-to-plan-a-small-vegetable-garden` && first?.status === "published", r.text);
    const post = postOf(state, first?.externalId);
    check("the post is a Website Blog Article by the blog's author, published", post?.data_id === "14" && post?.data_type === "20" && post?.user_id === "7" && post?.post_status === "1", JSON.stringify(post));
    check("its title and body are the article's", post?.post_title === article.title && post?.post_content === article.contentHtml.trim(), (post?.post_content ?? "").slice(0, 200));
    check("its search title and description are the article's", post?.post_meta_title === article.metaTitle && post?.post_meta_description === article.metaDescription);
    check("its tags are lower case, without hyphens, joined by commas, and the same in Meta Keywords", post?.post_tags === "gardening,vegetables,small space gardens" && post?.post_meta_keywords === post?.post_tags, post?.post_tags);
    check("the cover is handed to BD to copy into the site's storage", post?.original_image_url === COVER && state.calls.some((c) => c.path === "/api/v2/data_posts/create" && c.fields.auto_image_import === "1" && c.fields.post_image === COVER));
    check("the cover is not claimed while BD has not copied it yet", first?.featuredImageUpdated === undefined, JSON.stringify(first));
    check("the post records which article it is", ours(state).length === 1 && ours(state)[0].database_id === first?.externalId && ours(state)[0].value === articleId, JSON.stringify(state.meta));
    const page = await fetch(first?.url ?? `${api.url}/none`);
    check("the address it answered opens the post", page.status === 200 && (await page.text()).includes(`<h1>${article.title}</h1>`));

    const creates = () => state.calls.filter((c) => c.path === "/api/v2/data_posts/create").length;
    let mark = state.calls.length;
    r = await ask(endpoint, publishPayload(articleId, article), { secret: SECRET, idempotencyKey: "create-1" });
    check("the same article sent again keeps one post and its address", r.status === 200 && r.json?.externalId === first?.externalId && r.json?.url === first?.url && creates() === 1 && ours(state).length === 1, r.text);
    const again = state.calls.slice(mark).find((c) => c.path === "/api/v2/data_posts/update");
    check("while BD is still copying the cover, it is neither claimed nor handed over twice", r.json?.featuredImageUpdated === undefined && again && again.fields.post_image === undefined, `${r.text} ${JSON.stringify(again?.fields?.post_image)}`);

    api.importImages();
    mark = state.calls.length;
    r = await ask(endpoint, updatePayload(articleId, first?.externalId, { ...article, title: "Planning a Small Vegetable Garden", contentHtml: article.contentHtml.replace("A small vegetable garden", "A little vegetable garden") }), { secret: SECRET });
    const update = state.calls.slice(mark).find((c) => c.path === "/api/v2/data_posts/update");
    check("an update answers the same post and the address BD keeps for it", r.status === 200 && r.json?.externalId === first?.externalId && r.json?.url === first?.url, r.text);
    check("it changes the title and the body", postOf(state, first?.externalId)?.post_title === "Planning a Small Vegetable Garden" && /A little vegetable garden/.test(postOf(state, first?.externalId)?.post_content ?? ""));
    check("once BD has copied the cover, it is confirmed with the address sent and not sent again", r.json?.featuredImageUpdated === true && r.json?.featuredImageUrl === COVER && update && update.fields.post_image === undefined, `${r.text} ${JSON.stringify(update?.fields?.post_image)}`);

    const newCover = COVER.replace("1473829601", "1473829999");
    r = await ask(endpoint, updatePayload(articleId, first?.externalId, { ...article, featuredImageUrl: newCover }), { secret: SECRET });
    check("a new cover is handed to BD to copy, and not claimed yet", r.status === 200 && postOf(state, first?.externalId)?.original_image_url === newCover && r.json?.featuredImageUpdated === undefined, r.text);
    check("and the update puts the article's own title back", postOf(state, first?.externalId)?.post_title === article.title);

    r = await ask(endpoint, publishPayload("11111111-2222-3333-4444-555555555555", article), { secret: SECRET });
    const second = r.json;
    check("another article with the same title gets a post and an address of its own", r.status === 200 && second?.externalId !== first?.externalId && second?.url !== first?.url && ours(state).length === 2, r.text);

    const titleBefore = postOf(state, first?.externalId)?.post_title;
    r = await ask(endpoint, updatePayload("99999999-2222-3333-4444-555555555555", first?.externalId, { ...article, title: "Someone Else's Title" }), { secret: SECRET });
    check("an update naming another article's post never overwrites it", r.status === 200 && r.json?.externalId !== first?.externalId && postOf(state, first?.externalId)?.post_title === titleBefore && titleBefore === article.title, r.text);

    r = await ask(endpoint, publishPayload("22222222-2222-3333-4444-555555555555", { ...article, title: "Lenses for Night Driving", status: "draft" }), { secret: SECRET });
    const draft = r.json;
    check("a draft is saved unpublished, answered as a draft with no address", r.status === 200 && draft?.status === "draft" && draft?.url === "" && postOf(state, draft?.externalId)?.post_status === "0", r.text);
    check("and its page does not open", (await fetch(`${api.url}/blog/lenses-for-night-driving`)).status === 404);
    r = await ask(endpoint, updatePayload("22222222-2222-3333-4444-555555555555", draft?.externalId, { ...article, title: "Lenses for Night Driving", status: "publish" }), { secret: SECRET });
    check("published later, it is answered with its address, which opens", r.status === 200 && r.json?.status === "published" && r.json?.url === `${api.url}/blog/lenses-for-night-driving` && (await fetch(r.json.url)).status === 200, r.text);

    const coded = { ...article, title: "Codes in an Article", contentHtml: "<p>Type [widget=Header] or %%%website_name%%% in a page.</p>" };
    r = await ask(endpoint, publishPayload("44444444-2222-3333-4444-555555555555", coded), { secret: SECRET });
    const codedBody = postOf(state, r.json?.externalId)?.post_content ?? "";
    check("text that BD reads as its own codes is kept as text", r.status === 200 && !codedBody.includes("[widget=") && !codedBody.includes("%%%") && codedBody.includes("&#91;widget=Header]"), codedBody);

    mark = state.calls.length;
    r = await ask(endpoint, publishPayload("77777777-2222-3333-4444-555555555555", { ...article, title: "A Cover With a Quote", featuredImageUrl: 'https://cdn.growganic.test/a"b.webp' }), { secret: SECRET });
    const odd = state.calls.slice(mark).find((c) => c.path === "/api/v2/data_posts/create");
    check("a cover address that is not a plain https address is left out, and the article is saved", r.status === 200 && odd && odd.fields.post_image === undefined && r.json?.featuredImageUpdated === undefined, r.text);

    const many = Array.from({ length: 30 }, (_, i) => `Tag Number ${i}`);
    r = await ask(endpoint, publishPayload("55555555-2222-3333-4444-555555555555", { ...article, title: "Many Tags", tags: many }), { secret: SECRET });
    const tags = postOf(state, r.json?.externalId)?.post_tags ?? "";
    check("tags stop before BD's 100 characters, whole", r.status === 200 && tags.length <= 100 && tags.split(",").every((t) => /^tag number \d+$/.test(t)), tags);

    check("an empty article is refused (400)", (await ask(endpoint, publishPayload("33333333-2222-3333-4444-555555555555", { ...article, title: "", contentHtml: "" }), { secret: SECRET })).status === 400);
    check("an unknown event is refused (400)", (await ask(endpoint, { event: "article.unknown" }, { secret: SECRET })).status === 400);

    r = await ask(endpoint, deletePayload("5"), { secret: SECRET });
    check("a removal never touches a post the widget did not make", r.status === 200 && r.json?.externalId === "" && state.posts["5"]?.post_title === "Choosing Frames for a Round Face", r.text);
    r = await ask(endpoint, deletePayload(second?.externalId), { secret: SECRET });
    check("a removal deletes the widget's post and its record", r.status === 200 && r.json?.externalId === second?.externalId && !state.posts[second?.externalId] && !ours(state).some((m) => m.database_id === second?.externalId), r.text);
    check("and its page no longer opens", (await fetch(second?.url ?? `${api.url}/none`)).status === 404);
    r = await ask(endpoint, deletePayload(second?.externalId), { secret: SECRET });
    check("removing it again changes nothing", r.status === 200 && r.json?.externalId === "", r.text);

    // The owner deletes the widget's post in the admin; GrowGanic then sends an update.
    delete state.posts[first.externalId];
    r = await ask(endpoint, updatePayload(articleId, first?.externalId, article), { secret: SECRET });
    check("an update of a post deleted in the admin saves the article as a new post", r.status === 200 && /^\d+$/.test(r.json?.externalId ?? "") && r.json?.externalId !== first?.externalId && postOf(state, r.json?.externalId)?.post_title === article.title, r.text);
    check("and the record of the deleted post goes", ours(state).filter((m) => m.value === articleId).length === 1 && !ours(state).some((m) => m.database_id === first?.externalId), JSON.stringify(ours(state)));

    check("the site's own posts are all still there", state.posts["5"] && state.posts["6"]);
  });
}

// ---- A site whose API drops a filter without saying so. ------------------------------------------
await site({ api: { ignoreFilters: ["value"] } }, async ({ endpoint, state }) => {
  console.log("\n=== a site whose API ignores the filter on the article's id");
  const a = await ask(endpoint, publishPayload(articleId, article), { secret: SECRET });
  const b = await ask(endpoint, publishPayload("66666666-2222-3333-4444-555555555555", { ...article, title: "Reading Glasses at Forty" }), { secret: SECRET });
  check("two articles still get two posts: the widget checks every row it gets back itself", a.status === 200 && b.status === 200 && a.json?.externalId !== b.json?.externalId && postOf(state, a.json?.externalId)?.post_title === article.title, `${a.text} ${b.text}`);
  const u = await ask(endpoint, updatePayload(articleId, a.json?.externalId, { ...article, title: "Planning a Small Vegetable Garden" }), { secret: SECRET });
  check("and an update changes its own article's post only", u.json?.externalId === a.json?.externalId && postOf(state, b.json?.externalId)?.post_title === "Reading Glasses at Forty", u.text);
});

// ---- Settings that choose the post type and the author. ------------------------------------------
await site({ settings: { post_type: "20", author: "9" } }, async ({ endpoint, state }) => {
  console.log("\n=== a post type and an author chosen in the settings");
  let r = await ask(endpoint, testPayload(), { secret: SECRET });
  check("the test names the chosen post type and author", r.status === 200 && r.json?.postType?.id === "20" && r.json?.postType?.name === "Eye Care News" && r.json?.author === "9", r.text);
  r = await ask(endpoint, publishPayload(articleId, article), { secret: SECRET });
  const post = postOf(state, r.json?.externalId);
  check("the article becomes a post of that type, by that member, at its address", r.status === 200 && post?.data_id === "20" && post?.user_id === "9" && /\/news\/how-to-plan-a-small-vegetable-garden$/.test(r.json?.url ?? ""), r.text);
});

await site({ settings: { post_type: "21", author: "9" } }, async ({ endpoint }) => {
  console.log("\n=== a post type whose name and address are not in English");
  let r = await ask(endpoint, testPayload(), { secret: SECRET });
  check("the test names it in its own letters, its quotes made plain", r.status === 200 && r.json?.postType?.name === "Artículos 'Visión'", r.text);
  r = await ask(endpoint, publishPayload(articleId, article), { secret: SECRET });
  check("the post's address is answered as a browser sends it, and opens", r.status === 200 && /\/art%C3%ADculos\/how-to-plan-a-small-vegetable-garden$/.test(r.json?.url ?? "") && (await fetch(r.json.url)).status === 200, r.text);
});

await site({ settings: { post_type: "10" } }, async ({ endpoint, state }) => {
  console.log("\n=== a post type with several pictures per post");
  const r = await ask(endpoint, publishPayload(articleId, article), { secret: SECRET });
  check("is refused (409) with the reason, and nothing is saved", r.status === 409 && /one picture per post/.test(r.json?.error ?? "") && writes(state).length === 0, r.text);
});

await site({ settings: { post_type: "77" } }, async ({ endpoint }) => {
  console.log("\n=== a post type that does not exist");
  const r = await ask(endpoint, testPayload(), { secret: SECRET });
  check("fails the test (409) and names the setting", r.status === 409 && /post type 77/.test(r.json?.error ?? "") && /post_type/.test(r.json?.error ?? ""), r.text);
});

await site({ api: { site: seedSite({ blog: false }) } }, async ({ endpoint }) => {
  console.log("\n=== a site without a Website Blog Article post type");
  const r = await ask(endpoint, testPayload(), { secret: SECRET });
  check("fails the test (409) and says to choose a post type", r.status === 409 && /Website Blog Article/.test(r.json?.error ?? "") && /post_type/.test(r.json?.error ?? ""), r.text);
});

await site({ api: { site: seedSite({ posts: false }) } }, async ({ endpoint }) => {
  console.log("\n=== a blog with no article yet, and no author in the settings");
  const r = await ask(endpoint, testPayload(), { secret: SECRET });
  check("fails the test (409) and asks for the author's member ID", r.status === 409 && /author/.test(r.json?.error ?? "") && /Admin - Blog Author/.test(r.json?.error ?? ""), r.text);
});

// ---- What the API key may do. -------------------------------------------------------------------
await site({ api: { permissions: { ...ALL_PERMISSIONS, users_meta: "" } } }, async ({ endpoint, state }) => {
  console.log("\n=== an API key without User Metadata");
  let r = await ask(endpoint, testPayload(), { secret: SECRET });
  check("fails the test (409) and says which permission to turn on, and where", r.status === 409 && /User Metadata \(under Advanced Endpoints\) with GET/.test(r.json?.error ?? "") && /Developer Hub, Manage API Keys/.test(r.json?.error ?? ""), r.text);
  r = await ask(endpoint, publishPayload(articleId, article), { secret: SECRET });
  check("and a publish is refused (409) before anything is saved", r.status === 409 && writes(state).length === 0, r.text);
});

await site({ api: { permissions: { ...ALL_PERMISSIONS, users_meta: "GET,DELETE" } } }, async ({ endpoint, state }) => {
  console.log("\n=== an API key that may read User Metadata but not add to it");
  const r = await ask(endpoint, publishPayload(articleId, article), { secret: SECRET });
  check("a publish is refused (409) naming User Metadata with POST", r.status === 409 && /User Metadata \(under Advanced Endpoints\) with POST/.test(r.json?.error ?? ""), r.text);
  check("and the post it made is taken back, so a new try makes no second one", Object.keys(state.posts).length === 2 && state.calls.some((c) => c.method === "DELETE" && c.path === "/api/v2/data_posts/delete"), JSON.stringify(Object.keys(state.posts)));
});

await site({ api: { permissions: { ...ALL_PERMISSIONS, data_posts: "GET" } } }, async ({ endpoint, state }) => {
  console.log("\n=== an API key that may not add posts");
  const r = await ask(endpoint, publishPayload(articleId, article), { secret: SECRET });
  check("a publish is refused (409) naming Single Image Posts with POST", r.status === 409 && /Single Image Posts \(under Standard Endpoints\) with POST/.test(r.json?.error ?? "") && Object.keys(state.posts).length === 2, r.text);
});

await site({ settings: { api_key: "a-key-this-site-never-made" } }, async ({ endpoint }) => {
  console.log("\n=== an API key the site does not know");
  const r = await ask(endpoint, testPayload(), { secret: SECRET });
  check("fails the test (409), never 401 (GrowGanic would ask to reconnect, though its secret is right)", r.status === 409 && /does not accept the API key/.test(r.json?.error ?? ""), r.text);
});

await site({}, async ({ endpoint, state }) => {
  console.log("\n=== a site whose API is busy");
  state.options.busy = true;
  const r = await ask(endpoint, publishPayload(articleId, article), { secret: SECRET });
  check("answers 429 with Retry-After, so GrowGanic waits and tries again", r.status === 429 && r.headers.get("retry-after") === "60", `${r.status} ${r.headers.get("retry-after")} ${r.text}`);
});

const closedPort = await freePort();
await site({ settings: { site: `http://127.0.0.1:${closedPort}` } }, async ({ endpoint }) => {
  console.log("\n=== a site address the widget cannot reach");
  const r = await ask(endpoint, testPayload(), { secret: SECRET });
  check("fails the test (502) and names the address and the setting", r.status === 502 && r.json?.error?.includes(`http://127.0.0.1:${closedPort}`) && /site at the top/.test(r.json?.error ?? ""), r.text);
});

let moves = false;
const plain = createHttpServer((req, res) => {
  if (moves) {
    res.writeHead(301, { location: `https://www.example.com${req.url}` });
    res.end();
    return;
  }
  res.writeHead(200, { "content-type": "text/html" });
  res.end("<html><body>A site that is not this one</body></html>");
});
await new Promise((resolve) => plain.listen(0, "127.0.0.1", resolve));
await site({ settings: { site: `http://127.0.0.1:${plain.address().port}` } }, async ({ endpoint }) => {
  console.log("\n=== a site address that answers with a page, not the API");
  let r = await ask(endpoint, testPayload(), { secret: SECRET });
  check("fails the test (422) and says the address may not be this site", r.status === 422 && /not the JSON of the API/.test(r.json?.error ?? ""), r.text);
  console.log("\n=== a site address that moves to another");
  moves = true;
  r = await ask(endpoint, testPayload(), { secret: SECRET });
  check("fails the test (409) and names the address to write in site", r.status === 409 && r.json?.error?.includes("moves to https://www.example.com: write that address in site"), r.text);
});
await new Promise((resolve) => plain.close(resolve));

await site({ settings: { site: "" } }, async ({ endpoint, port }) => {
  console.log("\n=== no site address in the settings");
  const r = await ask(endpoint, testPayload(), { secret: SECRET });
  check("the widget uses the address its page is served at", r.status === 502 && r.json?.error?.includes(`https://127.0.0.1:${port}`), r.text);
});

await site({ mbstring: false }, async ({ endpoint, state }) => {
  console.log("\n=== a PHP without mbstring");
  const r = await ask(endpoint, publishPayload(articleId, article), { secret: SECRET });
  check("saves the article, with its tags in lower case", r.status === 200 && postOf(state, r.json?.externalId)?.post_tags === "gardening,vegetables,small space gardens", r.text);
});

// ---- Every answer. ------------------------------------------------------------------------------
console.log("\n=== every answer");
check("no answer holds a backslash, so none can be changed on its way out of the page", answers.every((t) => !t.includes("\\")), answers.find((t) => t.includes("\\")));
check("every answer is JSON", answers.every((t) => {
  try {
    JSON.parse(t);
    return true;
  } catch {
    return false;
  }
}), answers.find((t) => !t.startsWith("{")));

process.exit(check.summary() ? 1 : 0);
