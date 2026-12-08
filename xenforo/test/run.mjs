// Builds the add-on, serves it inside the stand-in XenForo (test/xf-stub.php) behind PHP's own web
// server, and sends it GrowGanic's own requests (fixtures/requests.mjs), checking every answer and
// what the forum holds afterwards.
//   node xenforo/test/run.mjs          (TEST_IMAGE=<https image url> also tests the cover)
import { execFileSync, spawn } from "node:child_process";
import { existsSync, mkdtempSync, readdirSync, readFileSync, rmSync, writeFileSync } from "node:fs";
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
const OPTIONS = { growganicKey: KEY, growganicSecret: SECRET, growganicForumId: 12, growganicAuthor: "gardener", growganicPublishNow: 1, growganicTocLabel: "In this article:" };
const article = sampleArticle();
const articleId = "0b6f1c1e-5d1a-4c55-9a52-3f2d8c1e7a10";

// The public package: no key, no secret, no forum of its own.
const built = execFileSync(process.execPath, [join(here, "..", "build.mjs"), "--dir"], { encoding: "utf8" }).trim();
const uploadDir = join(built, "upload");

const freePort = () =>
  new Promise((resolve) => {
    const s = createServer();
    s.listen(0, "127.0.0.1", () => {
      const { port } = s.address();
      s.close(() => resolve(port));
    });
  });

async function forum({ options = OPTIONS, mode = "23" } = {}, scenario) {
  const dir = mkdtempSync(join(tmpdir(), "gg-xf-forum-"));
  const store = join(dir, "state.json");
  const port = await freePort();
  const server = spawn(PHP, [...phpArgs(["mbstring", "curl", "openssl", "fileinfo"]), "-S", `127.0.0.1:${port}`, join(here, "router.php")], {
    env: { ...process.env, XF_ADDON_DIR: uploadDir, XF_STORE: store, XF_OPTIONS: JSON.stringify(options), XF_STUB_MODE: mode },
    stdio: ["ignore", "ignore", "pipe"],
  });
  let errors = "";
  server.stderr.on("data", (d) => (errors += d));
  const exited = new Promise((resolve) => server.once("exit", resolve));
  const base = `http://127.0.0.1:${port}`;
  for (let i = 0; i < 60; i += 1) {
    try {
      await fetch(base);
      break;
    } catch {
      await new Promise((r) => setTimeout(r, 100));
    }
  }
  const state = () => JSON.parse(readFileSync(store, "utf8"));
  const writeState = (next) => writeFileSync(store, JSON.stringify(next));
  try {
    await scenario({ base, endpoint: `${base}/?growganic=1&key=${options.growganicKey ?? ""}`, state, writeState, dir });
  } finally {
    server.kill();
    await exited;
    const problems = errors.split("\n").filter((l) => /PHP (Fatal|Warning|Notice|Deprecated|Parse)/i.test(l));
    check(`no PHP warnings or errors (XenForo ${mode === "22" ? "2.2" : "2.3"} names)`, problems.length === 0, problems.join("\n"));
    rmSync(dir, { recursive: true, force: true, maxRetries: 10, retryDelay: 200 });
  }
}

const threads = (s) => Object.values(s.thread ?? {});
const live = (s) => threads(s).filter((t) => t.discussion_state !== "deleted");

await forum({ options: { growganicForumId: 12, growganicAuthor: "gardener" } }, async ({ endpoint, state }) => {
  const r = await send(endpoint, testPayload(), { secret: SECRET });
  check("a forum with no key and secret refuses every request (503) and says where to fill them in", r.status === 503 && /Setup, Options, GrowGanic/.test(r.json?.error ?? ""), r.text);
  check("and saves nothing", threads(state()).length === 0);
});

await forum({}, async ({ base, endpoint, state, writeState, dir }) => {
  check("GET is refused (405)", (await send(endpoint, testPayload(), { secret: SECRET, method: "GET" })).status === 405);
  check("a wrong key is refused (401)", (await send(`${base}/?growganic=1&key=${"0".repeat(40)}`, testPayload(), { secret: SECRET })).status === 401);
  check("no signature is refused (401)", (await send(endpoint, testPayload())).status === 401);
  check("a wrong signature is refused (401)", (await send(endpoint, testPayload(), { secret: "f".repeat(40) })).status === 401);
  check("an hour-old signature is refused (401)", (await send(endpoint, testPayload(), { secret: SECRET, timestamp: Math.floor(Date.now() / 1000) - 3600 })).status === 401);
  const signedFor = JSON.stringify(publishPayload(articleId, article));
  check("a body changed after signing is refused (401)", (await send(endpoint, null, { secret: SECRET, rawBody: signedFor.replace("Vegetable", "Vegetabel"), signedBody: signedFor })).status === 401);
  check("a body that is not JSON is refused (400)", (await send(endpoint, { event: "test" }, { secret: SECRET, rawBody: "not json" })).status === 400);

  let r = await send(endpoint, testPayload(), { secret: SECRET });
  check("the connection test answers 200", r.status === 200 && r.json?.ok === true, r.text);
  check("it names the forum and the author", r.json?.forum?.title === "Garden Guides" && r.json?.author?.username === "gardener", r.text);
  check("it runs XenForo's own check", r.json?.xenforoCheck === "accepted", r.text);
  check("it saves nothing", threads(state()).length === 0, JSON.stringify(state().thread));

  r = await send(endpoint, { ...testPayload(), showMessage: true, article }, { secret: SECRET });
  const bb = r.json?.message ?? "";
  check("the BB code has headings, the list of sections, lists, the table and the quote", /\[HEADING=1\]/.test(bb) && /\[HEADING=2\]/.test(bb) && /In this article:\n\[LIST=1\]/.test(bb) && /\[LIST\]/.test(bb) && /\[TABLE\]/.test(bb) && /\[\/TABLE\]/.test(bb) && /\[QUOTE\]/.test(bb), bb.slice(0, 600));
  check("the links are kept", bb.includes("[URL='https://example.com/gardening-basics']") || bb.includes("[URL=https://example.com/gardening-basics]"), bb.slice(bb.indexOf("[URL"), bb.indexOf("[URL") + 120));

  // A long article: more than XenForo's default limit of 10,000 characters for a message, which binds
  // a member's post but not an automated one (the add-on posts as XenForo's own RSS importer does).
  const long = { ...article, contentHtml: Array.from({ length: 6 }, () => article.contentHtml).join("\n") };
  r = await send(endpoint, { ...testPayload(), article: long }, { secret: SECRET });
  check("a long article passes XenForo's own check", r.status === 200 && r.json?.messageChars > 10000 && r.json?.xenforoCheck === "accepted", `${r.json?.messageChars} ${r.json?.xenforoCheck}`);

  r = await send(endpoint, publishPayload("44444444-2222-3333-4444-555555555555", long), { secret: SECRET });
  const longThread = state().thread?.[r.json?.externalId];
  check("and is saved whole", r.status === 200 && longThread && state().post[String(longThread.first_post_id)].message.length > 10000, r.text.slice(0, 300));
  await send(endpoint, deletePayload(r.json?.externalId), { secret: SECRET });

  r = await send(endpoint, publishPayload(articleId, article), { secret: SECRET, idempotencyKey: "create-1" });
  const first = r.json;
  check("publish answers 200 with the thread id, its address and published", r.status === 200 && /^\d+$/.test(first?.externalId ?? "") && String(first?.url).startsWith("https://www.forum.test/threads/") && first?.status === "published", r.text);
  if (article.featuredImageUrl) {
    check("the cover is confirmed with the address sent", first?.featuredImageUpdated === true && first?.featuredImageUrl === article.featuredImageUrl, r.text);
    const images = existsSync(join(dir, "data", "growganic")) ? readdirSync(join(dir, "data", "growganic")) : [];
    check("the cover file is in data/growganic", images.length === 1, images.join(","));
  }
  let s = state();
  const t = s.thread?.[first?.externalId];
  const p = t ? s.post?.[String(t.first_post_id)] : null;
  check("one visible discussion in Garden Guides by gardener", live(s).length === 1 && t?.discussion_state === "visible" && t?.node_id === 12 && t?.username === "gardener", JSON.stringify(t));
  check("its title is the article's", t?.title === article.title, t?.title);
  check("the first post opens with the article's first words", /^A small vegetable garden/.test((p?.message ?? "").replace(/^\[IMG\][^[]*\[\/IMG\]\s*/, "").replace(/^\[B\]/, "")), (p?.message ?? "").slice(0, 200));
  check("members watching the forum are notified; no IP is logged", (s.log ?? []).includes("notified for thread") && p?.ip_logged === false, JSON.stringify(s.log));

  r = await send(endpoint, publishPayload(articleId, article), { secret: SECRET, idempotencyKey: "create-1" });
  check("the same article again keeps one discussion", r.status === 200 && r.json?.externalId === first?.externalId && live(state()).length === 1, r.text);

  r = await send(endpoint, updatePayload(articleId, first?.externalId, { ...article, title: "Planning a Small Vegetable Garden", contentHtml: article.contentHtml.replace("A small vegetable garden", "A little vegetable garden") }), { secret: SECRET });
  s = state();
  check("an update answers the same id, and the address XenForo now gives the discussion", r.status === 200 && r.json?.externalId === first?.externalId && String(r.json?.url).endsWith(`.${first?.externalId}/`), r.text);
  check("it changes the title and the first post", s.thread[first.externalId].title === "Planning a Small Vegetable Garden" && /A little vegetable garden/.test(s.post[String(s.thread[first.externalId].first_post_id)].message));
  check("it keeps the discussion visible and its author", s.thread[first.externalId].discussion_state === "visible" && s.thread[first.externalId].username === "gardener");

  r = await send(endpoint, publishPayload("11111111-2222-3333-4444-555555555555", article), { secret: SECRET });
  check("another article with the same title opens its own discussion", r.status === 200 && r.json?.externalId !== first?.externalId && live(state()).length === 2, r.text);

  r = await send(endpoint, updatePayload("99999999-2222-3333-4444-555555555555", first?.externalId, article), { secret: SECRET });
  check("an update naming another article's discussion never overwrites it", r.status === 200 && r.json?.externalId !== first?.externalId && state().thread[first.externalId].title === "Planning a Small Vegetable Garden", r.text);

  r = await send(endpoint, publishPayload("22222222-2222-3333-4444-555555555555", { ...article, status: "draft" }), { secret: SECRET });
  check("a draft waits in the approval queue, answered as a draft with no address", r.status === 200 && state().thread[r.json?.externalId]?.discussion_state === "moderated" && r.json?.status === "draft" && r.json?.url === "", r.text);

  check("an empty article is refused (400)", (await send(endpoint, publishPayload("33333333-2222-3333-4444-555555555555", { ...article, title: "", contentHtml: "" }), { secret: SECRET })).status === 400);
  check("an unknown event is refused (400)", (await send(endpoint, { event: "article.unknown" }, { secret: SECRET })).status === 400);

  // A discussion a member wrote, never ours.
  s = state();
  s.thread["5"] = { thread_id: 5, node_id: 12, title: "When should I sow carrots?", discussion_state: "visible", user_id: 1, username: "Admin", first_post_id: 0 };
  writeState(s);
  r = await send(endpoint, deletePayload("5"), { secret: SECRET });
  check("delete never touches a discussion the add-on did not make", r.status === 200 && r.json?.externalId === "" && state().thread["5"].discussion_state === "visible", r.text);
  r = await send(endpoint, deletePayload(first?.externalId), { secret: SECRET });
  check("delete moves our discussion to the deleted items", r.status === 200 && state().thread[first.externalId].discussion_state === "deleted", r.text);
  r = await send(endpoint, deletePayload(first?.externalId), { secret: SECRET });
  check("delete again changes nothing", r.status === 200 && (state().log ?? []).filter((l) => l.startsWith(`soft deleted thread ${first.externalId}`)).length === 1, r.text);

  check("every other page is the forum's own", (await (await fetch(`${base}/threads/when-should-i-sow-carrots.5/`)).text()).includes("forum page"));
});

await forum({ options: { ...OPTIONS, growganicPublishNow: 0 } }, async ({ endpoint, state }) => {
  const r = await send(endpoint, publishPayload(articleId, article), { secret: SECRET });
  check("with Visible at once off, a new article waits in the approval queue as a draft", r.status === 200 && state().thread[r.json?.externalId]?.discussion_state === "moderated" && r.json?.status === "draft", r.text);
});

await forum({ options: { ...OPTIONS, growganicForumId: 42 } }, async ({ endpoint, state }) => {
  let r = await send(endpoint, testPayload(), { secret: SECRET });
  check("a forum that does not exist fails the test (409) with the reason", r.status === 409 && /forum/.test(r.json?.error ?? ""), r.text);
  r = await send(endpoint, publishPayload(articleId, article), { secret: SECRET });
  check("and refuses the article (409), saving nothing", r.status === 409 && threads(state()).length === 0, r.text);
});

await forum({ options: { ...OPTIONS, growganicAuthor: "nobody-by-that-name" } }, async ({ endpoint, state }) => {
  const r = await send(endpoint, publishPayload(articleId, article), { secret: SECRET });
  check("an unknown author name falls back to the first super administrator", r.status === 200 && state().thread[r.json?.externalId]?.username === "Admin", r.text);
});

await forum({ mode: "22" }, async ({ endpoint, state }) => {
  let r = await send(endpoint, testPayload(), { secret: SECRET });
  check("XenForo 2.2 names: the test answers 200", r.status === 200 && r.json?.xenforoCheck === "accepted", r.text);
  r = await send(endpoint, publishPayload(articleId, article), { secret: SECRET });
  check("XenForo 2.2 names: publish saves the discussion", r.status === 200 && threads(state()).length === 1, r.text);
});

rmSync(built, { recursive: true, force: true, maxRetries: 10, retryDelay: 200 });
process.exit(check.summary() ? 1 : 0);
