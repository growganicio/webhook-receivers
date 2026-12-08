// Sends GrowGanic's own requests (fixtures/requests.mjs) over HTTP to the module running behind
// PHP's own web server on the stand-in Magento (test/server.php), and opens the pages it makes.
//   node magento2/test/http.mjs
import { spawn } from "node:child_process";
import { mkdtempSync, rmSync } from "node:fs";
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

const port = await new Promise((resolve) => {
  const s = createServer();
  s.listen(0, "127.0.0.1", () => {
    const p = s.address().port;
    s.close(() => resolve(p));
  });
});
const state = mkdtempSync(join(tmpdir(), "gg-magento-http-"));
const server = spawn(PHP, [...phpArgs(["mbstring", "curl", "openssl", "fileinfo"]), "-S", `127.0.0.1:${port}`, join(here, "server.php")], {
  env: { ...process.env, GG_KEY: KEY, GG_SECRET: SECRET, GG_STATE: state },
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

const endpoint = `${base}/growganic/receive?key=${KEY}`;
const article = sampleArticle();
const id = "0b6f1c1e-5d1a-4c55-9a52-3f2d8c1e7a10";
const address = `${base}/guides/${article.slug}.html`;
try {
  check("a wrong key is refused", (await send(`${base}/growganic/receive?key=wrong`, testPayload(), { secret: SECRET })).status === 401);
  check("no signature is refused", (await send(endpoint, testPayload())).status === 401);
  check("a stale signature is refused", (await send(endpoint, testPayload(), { secret: SECRET, timestamp: Math.floor(Date.now() / 1000) - 600 })).status === 401);
  const signedFor = JSON.stringify(publishPayload(id, article));
  check("a body changed after signing is refused", (await send(endpoint, null, { secret: SECRET, rawBody: signedFor.replace("Vegetable", "Vegetabel"), signedBody: signedFor })).status === 401);
  const test = await send(endpoint, testPayload(), { secret: SECRET });
  check("the connection test passes and names the URL pattern", test.status === 200 && test.json?.ok === true && test.json?.urlPattern === `${base}/guides/{slug}.html`, test.text);

  const created = await send(endpoint, publishPayload(id, article), { secret: SECRET, idempotencyKey: "create-1" });
  check("publish answers with the page id, its address and published", created.status === 200 && /^\d+$/.test(created.json?.externalId ?? "") && created.json?.url === address && created.json?.status === "published", created.text);
  if (article.featuredImageUrl) check("the cover is confirmed with the address sent", created.json?.featuredImageUpdated === true && created.json?.featuredImageUrl === article.featuredImageUrl, created.text);
  const again = await send(endpoint, publishPayload(id, article), { secret: SECRET, idempotencyKey: "create-1" });
  check("the same article sent again keeps one page", again.json?.externalId === created.json?.externalId);
  const page = await fetch(address);
  const body = await page.text();
  check("the page opens with the article, its table and its sources", page.status === 200 && body.includes(article.title) && body.includes("<table>") && body.includes("<h2>Sources</h2>"), `${page.status}`);

  const updated = await send(endpoint, updatePayload(id, created.json?.externalId, { ...article, title: "Planning a Small Vegetable Garden" }), { secret: SECRET });
  check("an update keeps the page and its address", updated.json?.externalId === created.json?.externalId && updated.json?.url === address, updated.text);
  check("and the page shows the new title", (await (await fetch(address)).text()).includes("Planning a Small Vegetable Garden"));

  const gone = await send(endpoint, deletePayload(created.json?.externalId), { secret: SECRET });
  check("a removal disables the page", gone.status === 200 && gone.json?.externalId === created.json?.externalId && (await fetch(address)).status === 404, gone.text);
  check("removing it again changes nothing", (await send(endpoint, deletePayload(created.json?.externalId), { secret: SECRET })).status === 200);
} finally {
  server.kill();
  await exited;
  const problems = log.split(/\r?\n/).filter((l) => /(warning|notice|deprecated|fatal error|parse error)/i.test(l));
  check("no PHP warnings or errors", problems.length === 0, problems.slice(0, 5).join("\n"));
  rmSync(state, { recursive: true, force: true, maxRetries: 10, retryDelay: 200 });
}

process.exit(check.summary() ? 1 : 0);
