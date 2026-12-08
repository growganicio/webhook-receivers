// The requests GrowGanic sends, built and signed exactly as its webhook sends them, for the tests
// of every receiver in this repository. Nothing here talks to GrowGanic: it only reproduces the
// shape of its requests so a receiver can be tested on a laptop or in CI.
//
// The request (see the README at the root of this repository):
//   POST <your endpoint>
//   Content-Type: application/json
//   User-Agent: GrowGanic-Webhook/1.0 (+https://growganic.io/docs/webhooks)
//   X-GrowGanic-Event: test | publish | update | delete
//   X-GrowGanic-Delivery-Id: <uuid>
//   X-GrowGanic-Idempotency-Key: <id>          (creates only, the same on every re-send)
//   X-GrowGanic-Signature: t=<unix seconds>,v1=<hex HMAC-SHA256 of "<t>.<raw body>">
import { createHmac, randomUUID } from "node:crypto";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

const here = dirname(fileURLToPath(import.meta.url));

export const USER_AGENT = "GrowGanic-Webhook/1.0 (+https://growganic.io/docs/webhooks)";

/** The value of X-GrowGanic-Signature for a raw body. */
export function sign(secret, rawBody, timestamp = Math.floor(Date.now() / 1000)) {
  const v1 = createHmac("sha256", secret).update(`${timestamp}.${rawBody}`).digest("hex");
  return `t=${timestamp},v1=${v1}`;
}

/** The X-GrowGanic-Event header for a body event. */
export function headerEvent(event) {
  return { "article.publish": "publish", "article.update": "update", "article.delete": "delete" }[event] ?? "test";
}

/** The sample article in fixtures/, as GrowGanic sends it inside `article`. */
export function sampleArticle(overrides = {}) {
  const meta = JSON.parse(readFileSync(join(here, "article.json"), "utf8"));
  const contentHtml = readFileSync(join(here, "article.html"), "utf8");
  return {
    title: meta.title,
    content: "A small vegetable garden gives more when it is planned before the first seed goes in.\n\n## Start with the light\n\n...",
    contentHtml,
    excerpt: meta.excerpt,
    metaTitle: meta.metaTitle,
    metaDescription: meta.metaDescription,
    schemaMarkup: meta.schemaMarkup,
    slug: meta.slug,
    tags: meta.tags,
    featuredImageUrl: process.env.TEST_IMAGE ?? "",
    status: "publish",
    ...overrides,
  };
}

export const SAMPLE_ARTICLE_ID = JSON.parse(readFileSync(join(here, "article.json"), "utf8")).articleId;

/** Body of the connection test sent when the owner clicks Connect and test. */
export function testPayload() {
  return { event: "test", timestamp: new Date().toISOString() };
}

/** Body of a new article. */
export function publishPayload(articleId, article) {
  return { event: "article.publish", articleId, timestamp: new Date().toISOString(), article };
}

/** Body of an update: the same article, with the id your receiver answered the first time. */
export function updatePayload(articleId, externalId, article) {
  return { event: "article.update", articleId, timestamp: new Date().toISOString(), externalId, article };
}

/** Body of a removal: only your id for the article. */
export function deletePayload(externalId) {
  return { event: "article.delete", timestamp: new Date().toISOString(), externalId };
}

/**
 * Sends one request the way GrowGanic does and reads the answer.
 * Options: secret (sign with it; null sends no signature), timestamp (seconds), method,
 * rawBody (send these bytes instead of the JSON of payload), idempotencyKey, headers.
 */
export async function send(url, payload, options = {}) {
  const { secret = null, timestamp, method = "POST", rawBody = null, idempotencyKey = null, headers: extra = {} } = options;
  const body = rawBody ?? JSON.stringify(payload);
  const headers = {
    "Content-Type": "application/json",
    "User-Agent": USER_AGENT,
    "X-GrowGanic-Event": headerEvent(payload?.event),
    "X-GrowGanic-Delivery-Id": randomUUID(),
  };
  if (secret) headers["X-GrowGanic-Signature"] = sign(secret, options.signedBody ?? body, timestamp);
  if (idempotencyKey) {
    headers["X-GrowGanic-Idempotency-Key"] = idempotencyKey;
    headers["X-GrowGanic-Delivery-Id"] = idempotencyKey;
  }
  Object.assign(headers, extra);
  const res = await fetch(url, { method, headers, body: method === "POST" ? body : undefined, redirect: "manual" });
  const text = await res.text();
  let json = null;
  try {
    json = JSON.parse(text);
  } catch {
    // not JSON
  }
  return { status: res.status, json, text, headers: res.headers };
}

/** A small checker that prints one line per check and remembers failures. */
export function checker() {
  let failed = 0;
  let passed = 0;
  const check = (label, ok, detail = "") => {
    if (ok) passed += 1;
    else failed += 1;
    console.log(`${ok ? "ok  " : "FAIL"} ${label}${!ok && detail ? `\n       ${String(detail).slice(0, 600)}` : ""}`);
  };
  check.summary = () => {
    console.log(failed ? `\n${failed} FAILED (${passed} passed)` : `\nall passed (${passed} checks)`);
    return failed;
  };
  return check;
}
