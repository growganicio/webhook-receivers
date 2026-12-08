// The Node receiver, sent GrowGanic's own request shapes and signature (fixtures/requests.mjs).
//   node --test node/test/receiver.test.mjs
import { test } from "node:test";
import assert from "node:assert/strict";
import { cpSync, existsSync, mkdirSync, mkdtempSync, readFileSync, readdirSync, rmSync } from "node:fs";
import { tmpdir } from "node:os";
import { dirname, join } from "node:path";
import { fileURLToPath, pathToFileURL } from "node:url";
import { createServer, request as httpRequest } from "node:http";
import { createReceiver, toNodeHandler, verifySignature } from "../growganic-receiver.mjs";
import { fileStore } from "../file-store.mjs";
import { startServer } from "../examples/server.mjs";
import {
  SAMPLE_ARTICLE_ID,
  deletePayload,
  publishPayload,
  sampleArticle,
  send,
  sign,
  testPayload,
  updatePayload,
} from "../../fixtures/requests.mjs";

const here = dirname(fileURLToPath(import.meta.url));
const SECRET = "test-secret-0123456789abcdef";
const now = () => Math.floor(Date.now() / 1000);

test("verifySignature accepts GrowGanic's signature and nothing else", () => {
  const body = JSON.stringify(testPayload());
  const t = now();
  const header = sign(SECRET, body, t);
  assert.deepEqual(verifySignature(body, header, SECRET), { ok: true, timestamp: t });
  assert.equal(verifySignature(Buffer.from(body), header, SECRET).ok, true, "a Buffer body verifies like a string");
  assert.equal(verifySignature(body.replace("test", "tset"), header, SECRET).reason, "mismatch", "a changed body");
  assert.equal(verifySignature(body, header, "another-secret").reason, "mismatch", "another secret");
  assert.equal(verifySignature(body, sign(SECRET, body, t - 301), SECRET).reason, "stale", "older than 5 minutes");
  assert.equal(verifySignature(body, sign(SECRET, body, t + 301), SECRET).reason, "stale", "more than 5 minutes ahead");
  assert.equal(verifySignature(body, sign(SECRET, body, t - 299), SECRET).ok, true, "within the window");
  assert.equal(verifySignature(body, null, SECRET).reason, "missing");
  assert.equal(verifySignature(body, "v1=abc", SECRET).reason, "malformed");
  assert.equal(verifySignature(body, `t=${t},v1=${"z".repeat(64)}`, SECRET).reason, "malformed");
  assert.equal(verifySignature(body, header, "").reason, "no-secret");
  const [tPart, v1Part] = header.split(",");
  assert.equal(verifySignature(body, `${tPart},v1=${"0".repeat(64)},${v1Part}`, SECRET).ok, true, "any one matching v1 is enough");
  assert.equal(verifySignature(body, `t=${t - 1},${v1Part}`, SECRET).reason, "mismatch", "the timestamp is part of what is signed");
});

test("a receiver without a signing secret accepts nothing", async () => {
  const handle = createReceiver({ secret: "", save: () => ({}) });
  const body = JSON.stringify(testPayload());
  const result = await handle({ method: "POST", rawBody: body, headers: { "x-growganic-signature": sign("x", body) } });
  assert.equal(result.status, 503);
});

test("the receiver's answers: defaults, the size limit, a failing save, removal", async () => {
  const removed = [];
  let fail = false;
  const handle = createReceiver({
    secret: SECRET,
    save: () => {
      if (fail) throw new Error("the database is away");
    },
    remove: ({ externalId }) => removed.push(externalId),
    maxBodyBytes: 4096,
  });
  const call = (payload, raw = JSON.stringify(payload)) => handle({ method: "POST", rawBody: raw, headers: { "x-growganic-signature": sign(SECRET, raw) } });

  const saved = await call(publishPayload(SAMPLE_ARTICLE_ID, sampleArticle({ contentHtml: "<p>Short.</p>" })));
  assert.deepEqual(saved, { status: 200, body: { ok: true, externalId: SAMPLE_ARTICLE_ID, status: "published" } }, "save returning nothing: GrowGanic's id, published");
  assert.equal((await call(publishPayload(SAMPLE_ARTICLE_ID, sampleArticle()), "x".repeat(5000))).status, 413, "larger than the limit");
  fail = true;
  const failed = await call(publishPayload(SAMPLE_ARTICLE_ID, sampleArticle({ contentHtml: "<p>Short.</p>" })));
  assert.equal(failed.status, 500);
  assert.match(failed.body.error, /the database is away/);
  assert.deepEqual((await call(deletePayload("post-7"))).body, { ok: true, externalId: "post-7" });
  assert.deepEqual(removed, ["post-7"]);
  const testBody = JSON.stringify(testPayload());
  const headerFetch = await handle({ method: "POST", rawBody: testBody, headers: new Headers({ "X-GrowGanic-Signature": sign(SECRET, testBody) }) });
  assert.deepEqual(headerFetch, { status: 200, body: { ok: true } }, "Fetch API Headers are read too");
});

test("a sender that goes away in the middle of the body never stops the server", async (t) => {
  const server = createServer(toNodeHandler(createReceiver({ secret: SECRET, save: () => ({}) })));
  await new Promise((resolve) => server.listen(0, "127.0.0.1", resolve));
  t.after(() => server.close());
  const { port } = server.address();
  const rejections = [];
  const onRejection = (error) => rejections.push(error);
  process.on("unhandledRejection", onRejection);
  t.after(() => process.off("unhandledRejection", onRejection));

  const req = httpRequest({ host: "127.0.0.1", port, method: "POST", path: "/", headers: { "Content-Type": "application/json", "Content-Length": "100000" } });
  req.on("error", () => {});
  req.write('{"event":');
  await new Promise((resolve) => setTimeout(resolve, 100));
  req.destroy();
  await new Promise((resolve) => setTimeout(resolve, 300));
  assert.deepEqual(rejections, [], "no unhandled rejection");

  const body = JSON.stringify(testPayload());
  const after = await fetch(`http://127.0.0.1:${port}/`, { method: "POST", headers: { "X-GrowGanic-Signature": sign(SECRET, body) }, body });
  assert.equal(after.status, 200, "and the next request is answered");
});

test("a route whose body was already parsed says how to fix it", async () => {
  const handler = toNodeHandler(createReceiver({ secret: SECRET, save: () => ({}) }));
  const sent = {};
  const res = { headersSent: false, destroyed: false, writeHead: (status) => (sent.status = status), end: (text) => (sent.body = JSON.parse(text)) };
  await handler({ method: "POST", headers: {}, body: { event: "test" }, readableEnded: true }, res);
  assert.equal(sent.status, 500);
  assert.match(sent.body.error, /raw body/);
});

test("an article whose slug is index never replaces the store's own index", async (t) => {
  const dir = mkdtempSync(join(tmpdir(), "gg-store-"));
  t.after(() => rmSync(dir, { recursive: true, force: true }));
  const store = fileStore({ dir, publicUrl: (slug) => `https://example.test/blog/${slug}` });
  const saved = await store.save({ articleId: SAMPLE_ARTICLE_ID, article: { title: "Index", slug: "index", contentHtml: "<p>Body.</p>" } });
  assert.equal(saved.url, "https://example.test/blog/index-2");
  assert.equal(store.read("index-2")?.title, "Index");
  assert.deepEqual(store.list().map((a) => a.title), ["Index"]);
});

test("the example server receives, stores, shows and removes articles", async (t) => {
  const dir = mkdtempSync(join(tmpdir(), "gg-node-"));
  const server = startServer({ port: 0, secret: SECRET, dir, siteUrl: "https://example.test" });
  await new Promise((resolve) => server.once("listening", resolve));
  const base = `http://127.0.0.1:${server.address().port}`;
  const endpoint = `${base}/api/growganic`;
  t.after(() => {
    server.close();
    rmSync(dir, { recursive: true, force: true });
  });
  const article = sampleArticle();
  const url = `https://example.test/blog/${article.slug}`;

  assert.equal((await send(endpoint, testPayload(), { method: "GET" })).status, 405, "GET is refused");
  assert.equal((await send(endpoint, testPayload())).status, 401, "no signature is refused");
  assert.equal((await send(endpoint, testPayload(), { secret: "wrong" })).status, 401, "a wrong secret is refused");
  assert.equal((await send(endpoint, testPayload(), { secret: SECRET, timestamp: now() - 3600 })).status, 401, "an hour-old signature is refused");
  const signedFor = JSON.stringify(publishPayload(SAMPLE_ARTICLE_ID, article));
  const tampered = signedFor.replace("Small Vegetable Garden", "Small Vegetable Gardem");
  const forged = await send(endpoint, null, { secret: SECRET, rawBody: tampered, signedBody: signedFor });
  assert.equal(forged.status, 401, "a body changed after signing is refused");
  assert.equal(readdirSync(dir).length, 0, "nothing was saved by a refused request");

  const ok = await send(endpoint, testPayload(), { secret: SECRET });
  assert.equal(ok.status, 200);
  assert.equal(ok.json.ok, true, "the connection test answers ok");

  const created = await send(endpoint, publishPayload(SAMPLE_ARTICLE_ID, article), { secret: SECRET, idempotencyKey: "create-1" });
  assert.equal(created.status, 200, created.text);
  assert.deepEqual(created.json, { ok: true, externalId: SAMPLE_ARTICLE_ID, status: "published", url });
  const shown = await fetch(`${base}/blog/${article.slug}`);
  const html = await shown.text();
  assert.equal(shown.status, 200);
  assert.ok(html.includes(`<h1>${article.title}</h1>`) && html.includes("<table>") && html.includes(`<link rel="canonical" href="${url}">`));

  const again = await send(endpoint, publishPayload(SAMPLE_ARTICLE_ID, article), { secret: SECRET, idempotencyKey: "create-1" });
  assert.equal(again.json.url, url, "the same article sent again keeps its address");
  assert.equal(readdirSync(dir).filter((f) => f.endsWith(".json") && f !== "index.json").length, 1, "and one copy");

  const updated = await send(endpoint, updatePayload(SAMPLE_ARTICLE_ID, created.json.externalId, { ...article, title: "Planning a Small Vegetable Garden", slug: "another-slug" }), { secret: SECRET });
  assert.equal(updated.json.url, url, "an update keeps the address");
  assert.ok((await (await fetch(`${base}/blog/${article.slug}`)).text()).includes("<h1>Planning a Small Vegetable Garden</h1>"), "and shows the new title");

  const other = await send(endpoint, publishPayload("11111111-2222-3333-4444-555555555555", article), { secret: SECRET });
  assert.equal(other.json.url, `${url}-2`, "another article with the same slug gets its own address");

  const draft = await send(endpoint, publishPayload("33333333-2222-3333-4444-555555555555", { ...article, slug: "a-draft", status: "draft" }), { secret: SECRET });
  assert.deepEqual(draft.json, { ok: true, externalId: "33333333-2222-3333-4444-555555555555", status: "draft" }, "a draft has no address");
  assert.equal((await fetch(`${base}/blog/a-draft`)).status, 404);

  assert.equal((await send(endpoint, publishPayload("44444444-2222-3333-4444-555555555555", { title: "", contentHtml: "" }), { secret: SECRET })).status, 400, "an empty article is refused");
  assert.equal((await send(endpoint, { event: "article.unknown" }, { secret: SECRET })).status, 400, "an unknown event is refused");
  assert.equal((await send(endpoint, null, { secret: SECRET, rawBody: "not json" })).status, 400, "a body that is not JSON is refused");

  const gone = await send(endpoint, deletePayload(created.json.externalId), { secret: SECRET });
  assert.equal(gone.status, 200);
  assert.equal((await fetch(`${base}/blog/${article.slug}`)).status, 404, "a removed article is gone");
  assert.equal((await send(endpoint, deletePayload(created.json.externalId), { secret: SECRET })).status, 200, "removing it again is fine");
  assert.equal((await fetch(`${base}/blog/${article.slug}-2`)).status, 200, "the other article is still there");
});

test("the Next.js route handler verifies, saves and answers", { skip: !process.features?.typescript && "this Node cannot load TypeScript files" }, async (t) => {
  // The route file exactly as a project would hold it: app/api/growganic/route.ts beside lib/.
  const project = mkdtempSync(join(tmpdir(), "gg-next-"));
  t.after(() => rmSync(project, { recursive: true, force: true }));
  mkdirSync(join(project, "app", "api", "growganic"), { recursive: true });
  mkdirSync(join(project, "lib"));
  cpSync(join(here, "..", "examples", "nextjs", "app", "api", "growganic", "route.ts"), join(project, "app", "api", "growganic", "route.ts"));
  for (const f of ["growganic-receiver.mjs", "file-store.mjs"]) cpSync(join(here, "..", f), join(project, "lib", f));
  process.env.GROWGANIC_WEBHOOK_SECRET = SECRET;
  process.env.SITE_URL = "https://example.test/";
  process.env.GROWGANIC_CONTENT_DIR = join(project, "content");
  const route = await import(pathToFileURL(join(project, "app", "api", "growganic", "route.ts")).href);
  assert.equal(route.dynamic, "force-dynamic");

  const request = (payload, secret = SECRET, body = JSON.stringify(payload)) =>
    new Request("https://example.test/api/growganic", {
      method: "POST",
      headers: { "Content-Type": "application/json", "X-GrowGanic-Signature": sign(secret, body) },
      body,
    });
  assert.equal((await route.POST(request(testPayload()))).status, 200);
  assert.equal((await route.POST(request(testPayload(), "wrong"))).status, 401);
  const res = await route.POST(request(publishPayload(SAMPLE_ARTICLE_ID, sampleArticle())));
  assert.equal(res.status, 200);
  const json = await res.json();
  assert.equal(json.url, `https://example.test/blog/${sampleArticle().slug}`);
  assert.ok(existsSync(join(project, "content", `${sampleArticle().slug}.json`)));
  assert.equal(JSON.parse(readFileSync(join(project, "content", `${sampleArticle().slug}.json`), "utf8")).title, sampleArticle().title);
});
