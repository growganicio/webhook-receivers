// Tests the plugin on a running Joomla site (a test copy, never a live site): sends GrowGanic's own
// requests (fixtures/requests.mjs) and checks every answer and the article's public page. The
// articles it creates are moved to the trash at the end.
//
//   GROWGANIC_KEY=<key> GROWGANIC_SECRET=<signing secret> node joomla/test/send.mjs <site address>
//   (both values are in System, Plugins, System - GrowGanic; add --review when that plugin is set to
//   "Unpublished, for me to review first"; TEST_IMAGE=<https image url> also tests the cover)
import { randomUUID } from "node:crypto";
import { checker, deletePayload, publishPayload, sampleArticle, send, testPayload, updatePayload } from "../../fixtures/requests.mjs";

const base = (process.argv[2] ?? "").replace(/\/+$/, "");
const review = process.argv.includes("--review");
const key = process.env.GROWGANIC_KEY ?? "";
const secret = process.env.GROWGANIC_SECRET ?? "";
if (!/^https?:\/\//.test(base) || !key) {
  console.error("usage: GROWGANIC_KEY=<key> [GROWGANIC_SECRET=<secret>] node joomla/test/send.mjs <site address> [--review]");
  process.exit(2);
}

const check = checker();
const endpoint = `${base}/?growganic=1&key=${key}`;
const run = randomUUID().slice(0, 8);
const article = sampleArticle({ slug: `vegetable-garden-test-${run}` });
const id = randomUUID();
const otherId = randomUUID();
const page = async (url) => {
  const res = await fetch(url, { redirect: "manual" });
  return { status: res.status, body: await res.text() };
};

check("a GET is refused", (await send(endpoint, testPayload(), { secret, method: "GET" })).status === 405);
check("a wrong key is refused", (await send(`${base}/?growganic=1&key=wrong`, testPayload(), { secret })).status === 401);
if (secret) {
  check("no signature is refused", (await send(endpoint, testPayload())).status === 401);
  check("a wrong signature is refused", (await send(endpoint, testPayload(), { secret: "0".repeat(40) })).status === 401);
  check("a stale signature is refused", (await send(endpoint, testPayload(), { secret, timestamp: Math.floor(Date.now() / 1000) - 3600 })).status === 401);
  const signedFor = JSON.stringify(publishPayload(id, article));
  check("a body changed after signing is refused", (await send(endpoint, null, { secret, rawBody: signedFor.replace("Vegetable", "Vegetabel"), signedBody: signedFor })).status === 401);
} else {
  console.log("(no GROWGANIC_SECRET: the signature checks are skipped, as the plugin skips them without one)");
}

const test = await send(endpoint, testPayload(), { secret });
check("the connection test passes", test.status === 200 && test.json?.ok === true, test.text.slice(0, 300));

const created = await send(endpoint, publishPayload(id, article), { secret, idempotencyKey: randomUUID() });
const externalId = created.json?.externalId;
check("publish answers with the Joomla article id", created.status === 200 && /^\d+$/.test(externalId ?? ""), created.text.slice(0, 300));
if (review) {
  check("an article that waits for review is answered as a draft, with no address", created.json?.status === "draft" && created.json?.url === "", created.text.slice(0, 300));
} else {
  check("a published article is answered with its public address", created.json?.status === "published" && String(created.json?.url).startsWith(base), created.text.slice(0, 300));
}
if (article.featuredImageUrl) {
  check("the cover is confirmed with the address sent", created.json?.featuredImageUpdated === true && created.json?.featuredImageUrl === article.featuredImageUrl, created.text.slice(0, 300));
}

const again = await send(endpoint, publishPayload(id, article), { secret });
check("the same article sent again keeps one article", again.status === 200 && again.json?.externalId === externalId, again.text.slice(0, 300));

const retitled = { ...article, title: "Planning a Small Vegetable Garden" };
const updated = await send(endpoint, updatePayload(id, externalId, retitled), { secret });
check("an update is saved on the same article", updated.status === 200 && updated.json?.externalId === externalId && updated.json?.url === created.json?.url, updated.text.slice(0, 300));

if (!review && created.json?.url) {
  const shown = await page(created.json.url);
  check("the public page opens", shown.status === 200, `${shown.status}`);
  check("it shows the new title, the table and the sources", shown.body.includes("Planning a Small Vegetable Garden") && shown.body.includes("<table") && shown.body.includes(">Sources<"));
  if (article.featuredImageUrl) check("the cover is served from this site", shown.body.includes("images/growganic/"));
}

const other = await send(endpoint, publishPayload(otherId, article), { secret });
check("another article with the same slug is saved beside it", other.status === 200 && /^\d+$/.test(other.json?.externalId ?? "") && other.json?.externalId !== externalId, other.text.slice(0, 300));
if (!review) check("and has an address of its own", other.json?.url && other.json?.url !== created.json?.url, other.text.slice(0, 300));

check("an empty article is refused", (await send(endpoint, publishPayload(randomUUID(), { title: "", contentHtml: "" }), { secret })).status === 400);
check("an unknown event is refused", (await send(endpoint, { event: "article.unknown" }, { secret })).status === 400);

const gone = await send(endpoint, deletePayload(externalId), { secret });
check("a removal moves the article to the trash", gone.status === 200 && gone.json?.externalId === externalId, gone.text.slice(0, 300));
if (!review && created.json?.url) check("its page is gone", (await page(created.json.url)).status === 404);
check("removing it again changes nothing", (await send(endpoint, deletePayload(externalId), { secret })).status === 200);
check("removing an article that is not there changes nothing", (await send(endpoint, deletePayload("999999999"), { secret })).json?.externalId === "");
await send(endpoint, deletePayload(other.json?.externalId), { secret });

process.exit(check.summary() ? 1 : 0);
