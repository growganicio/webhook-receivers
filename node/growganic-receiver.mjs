// GrowGanic webhook receiver for Node.js (Next.js, Express, plain node:http, or any runtime with
// the Fetch API). No dependencies: copy this one file into your project.
//
// It checks that each request really comes from GrowGanic (the X-GrowGanic-Signature header, an
// HMAC-SHA256 of "<timestamp>.<raw body>" with your signing secret, at most 5 minutes old), reads
// the event, and hands the article to your own `save` and `remove` functions. What they do with it
// (a database row, a Markdown file, a CMS entry) is up to you. It answers in the JSON GrowGanic
// reads: your id for the article, its public address, and whether it is live or kept as a draft.
//
// Request format and signature: https://growganic.io/docs/webhooks
//
// Copyright (C) 2026 CERION SRLS. Licensed under the GNU General Public License, version 2 or
// (at your option) any later version. See the LICENSE file at the root of this repository.

import { createHmac, timingSafeEqual } from "node:crypto";

/** How old a signed request may be, in seconds (either way, for clocks that drift). */
export const MAX_AGE_SECONDS = 300;

/** The largest request accepted. An article with its HTML is far below this. */
export const MAX_BODY_BYTES = 5 * 1024 * 1024;

/**
 * Checks the X-GrowGanic-Signature header against the raw request body.
 *
 * @param {Buffer|Uint8Array|string} rawBody  the body exactly as it arrived, before any JSON parsing
 * @param {string|null|undefined} header      the X-GrowGanic-Signature header: t=<unix>,v1=<hex>
 * @param {string} secret                     the signing secret you also saved in GrowGanic
 * @param {{ maxAgeSeconds?: number, now?: number }} [options]  now in milliseconds, for tests
 * @returns {{ ok: true, timestamp: number } | { ok: false, reason: "no-secret" | "missing" | "malformed" | "stale" | "mismatch" }}
 */
export function verifySignature(rawBody, header, secret, options = {}) {
  const maxAge = options.maxAgeSeconds ?? MAX_AGE_SECONDS;
  const now = options.now ?? Date.now();
  if (typeof secret !== "string" || secret === "") return { ok: false, reason: "no-secret" };
  if (typeof header !== "string" || header.trim() === "") return { ok: false, reason: "missing" };

  // t=<unix seconds>,v1=<hex>. Parsed as pairs, so a future second signature (another v1 while a
  // secret is being changed) is accepted when any one of them matches.
  let timestamp = null;
  const signatures = [];
  for (const part of header.split(",")) {
    const at = part.indexOf("=");
    if (at < 1) continue;
    const name = part.slice(0, at).trim();
    const value = part.slice(at + 1).trim();
    if (name === "t" && /^\d{1,12}$/.test(value)) timestamp = Number(value);
    else if (name === "v1" && /^[0-9a-f]{64}$/.test(value)) signatures.push(value);
  }
  if (timestamp === null || signatures.length === 0) return { ok: false, reason: "malformed" };
  if (Math.abs(Math.floor(now / 1000) - timestamp) > maxAge) return { ok: false, reason: "stale" };

  const body = typeof rawBody === "string" ? Buffer.from(rawBody, "utf8") : Buffer.from(rawBody);
  const expected = createHmac("sha256", secret).update(`${timestamp}.`).update(body).digest();
  for (const candidate of signatures) {
    if (timingSafeEqual(expected, Buffer.from(candidate, "hex"))) return { ok: true, timestamp };
  }
  return { ok: false, reason: "mismatch" };
}

/**
 * The receiver itself, independent of any framework.
 *
 * @param {object} options
 * @param {string} options.secret  your signing secret (the value in GrowGanic's "Signing secret" field)
 * @param {(input: SaveInput) => Promise<SaveResult|void>|SaveResult|void} options.save
 *   Called for article.publish and article.update. Save the article where you choose and return
 *   { externalId, url, status } (all optional). Must be idempotent on input.articleId: the same
 *   article can arrive more than once.
 * @param {(input: { externalId: string }) => Promise<unknown>|unknown} [options.remove]
 *   Called for article.delete with the externalId you returned when the article was saved.
 * @param {number} [options.maxAgeSeconds]
 * @param {number} [options.maxBodyBytes]
 * @returns {(request: { method?: string, rawBody: Buffer|Uint8Array|string, headers: Record<string, string|undefined> | Headers }) => Promise<{ status: number, body: object }>}
 *
 * @typedef {{ event: "article.publish"|"article.update", articleId: string, externalId: string|null,
 *   article: Article, deliveryId: string|null }} SaveInput
 * @typedef {{ title: string, content?: string, contentHtml: string, excerpt?: string,
 *   metaTitle?: string, metaDescription?: string, schemaMarkup?: unknown, slug?: string,
 *   tags?: string[], featuredImageUrl?: string, status?: "publish"|"draft" }} Article
 * @typedef {{ externalId?: string, url?: string, status?: "published"|"draft",
 *   featuredImageUpdated?: boolean, featuredImageUrl?: string }} SaveResult
 */
export function createReceiver(options) {
  const { secret, save, remove, maxAgeSeconds = MAX_AGE_SECONDS, maxBodyBytes = MAX_BODY_BYTES } = options ?? {};
  if (typeof save !== "function") throw new TypeError("createReceiver needs a save function");

  return async function handle(request) {
    const method = String(request.method ?? "POST").toUpperCase();
    if (method !== "POST") return answer(405, { error: "This address accepts POST requests from GrowGanic only." });
    if (typeof secret !== "string" || secret === "") {
      return answer(503, { error: "This receiver has no signing secret yet. Set the same value here and in GrowGanic's Signing secret field." });
    }

    const raw = typeof request.rawBody === "string" ? Buffer.from(request.rawBody, "utf8") : Buffer.from(request.rawBody ?? []);
    if (raw.length > maxBodyBytes) return answer(413, { error: "The request is larger than this receiver accepts." });

    const signature = readHeader(request.headers, "x-growganic-signature");
    const verified = verifySignature(raw, signature, secret, { maxAgeSeconds });
    if (!verified.ok) {
      const why = {
        missing: "The request carries no X-GrowGanic-Signature header.",
        malformed: "The X-GrowGanic-Signature header is not in the form t=<unix>,v1=<hex>.",
        stale: "The signature is older than 5 minutes.",
        mismatch: "The signature does not match this receiver's signing secret.",
      }[verified.reason];
      return answer(401, { error: why });
    }

    let payload;
    try {
      payload = JSON.parse(raw.toString("utf8"));
    } catch {
      return answer(400, { error: "The request body is not JSON." });
    }
    if (!payload || typeof payload !== "object") return answer(400, { error: "The request body is not a JSON object." });

    const deliveryId = readHeader(request.headers, "x-growganic-delivery-id");
    try {
      switch (payload.event) {
        case "test":
          return answer(200, { ok: true });

        case "article.publish":
        case "article.update": {
          const article = payload.article && typeof payload.article === "object" ? payload.article : {};
          const articleId = typeof payload.articleId === "string" ? payload.articleId : "";
          if (!articleId || !nonEmpty(article.title) || !nonEmpty(article.contentHtml)) {
            return answer(400, { error: "The article has no id, no title or no content." });
          }
          const externalId = typeof payload.externalId === "string" && payload.externalId !== "" ? payload.externalId : null;
          const saved = (await save({ event: payload.event, articleId, externalId, article, deliveryId })) ?? {};
          return answer(200, saveAnswer(saved, externalId ?? articleId));
        }

        case "article.delete": {
          const externalId = typeof payload.externalId === "string" ? payload.externalId : "";
          if (externalId !== "" && typeof remove === "function") await remove({ externalId });
          return answer(200, { ok: true, externalId });
        }

        default:
          return answer(400, { error: "Unknown event." });
      }
    } catch (error) {
      return answer(500, { error: `The article could not be saved: ${error instanceof Error ? error.message : String(error)}` });
    }
  };
}

/**
 * For a Fetch API handler (a Request in, a Response out), such as a Next.js App Router route
 * handler: export const POST = toFetchHandler(handle). The runtime needs node:crypto and Buffer, so
 * in Next.js keep the route on the Node.js runtime (export const runtime = "nodejs").
 */
export function toFetchHandler(handle) {
  return async function POST(request) {
    const rawBody = Buffer.from(await request.arrayBuffer());
    const result = await handle({ method: request.method, rawBody, headers: request.headers });
    return new Response(JSON.stringify(result.body), { status: result.status, headers: RESPONSE_HEADERS });
  };
}

/**
 * For node:http and Express. With Express, mount it before any JSON body parser (or with
 * express.raw({ type: "application/json" })): the signature is checked over the raw bytes.
 */
export function toNodeHandler(handle, { maxBodyBytes = MAX_BODY_BYTES } = {}) {
  return async function growganic(req, res) {
    let rawBody;
    try {
      if (Buffer.isBuffer(req.body)) {
        rawBody = req.body;
      } else if (typeof req.body === "string") {
        rawBody = Buffer.from(req.body, "utf8");
      } else if (req.body !== undefined && req.readableEnded) {
        // A JSON body parser already read the request and kept only the parsed object: the bytes
        // the signature covers are gone, so say how to fix the route instead of "no match".
        send(res, 500, { error: "A body parser read this request before the GrowGanic receiver. Give this route the raw body, for example with express.raw({ type: \"application/json\" })." });
        return;
      } else {
        const chunks = [];
        let size = 0;
        for await (const chunk of req) {
          size += chunk.length;
          if (size > maxBodyBytes) {
            send(res, 413, { error: "The request is larger than this receiver accepts." });
            return;
          }
          chunks.push(chunk);
        }
        rawBody = Buffer.concat(chunks);
      }
    } catch {
      // The sender went away in the middle of the body (or the socket failed): there is nobody to
      // answer. Never let it reach the process as an unhandled rejection, which would stop the server.
      if (!res.headersSent && !res.destroyed) send(res, 400, { error: "The request body could not be read." });
      return;
    }
    const result = await handle({ method: req.method, rawBody, headers: req.headers });
    if (!res.destroyed) send(res, result.status, result.body);
  };
}

const RESPONSE_HEADERS = {
  "Content-Type": "application/json; charset=utf-8",
  "Cache-Control": "no-store",
  "X-Robots-Tag": "noindex",
};

function send(res, status, body) {
  res.writeHead(status, RESPONSE_HEADERS);
  res.end(JSON.stringify(body));
}

function answer(status, body) {
  return { status, body };
}

function nonEmpty(value) {
  return typeof value === "string" && value.trim() !== "";
}

function readHeader(headers, name) {
  if (!headers) return null;
  if (typeof headers.get === "function") return headers.get(name);
  const value = headers[name] ?? headers[name.toLowerCase()];
  return Array.isArray(value) ? value[0] : (value ?? null);
}

/** Only the fields GrowGanic reads, with the right types. */
function saveAnswer(saved, fallbackId) {
  const out = { ok: true, externalId: String(saved.externalId ?? fallbackId) };
  const draft = saved.status === "draft";
  out.status = draft ? "draft" : "published";
  // A draft has no public address yet.
  if (!draft && typeof saved.url === "string" && saved.url !== "") out.url = saved.url;
  if (saved.featuredImageUpdated === true && typeof saved.featuredImageUrl === "string") {
    out.featuredImageUpdated = true;
    out.featuredImageUrl = saved.featuredImageUrl;
  }
  return out;
}
