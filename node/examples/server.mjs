// A complete example with nothing but Node.js: it receives GrowGanic's articles at
// POST /api/growganic, keeps them as JSON files, and shows them at /blog and /blog/<slug>.
//
//   GROWGANIC_WEBHOOK_SECRET=YOUR_SECRET SITE_URL=https://example.com node examples/server.mjs
//
// In GrowGanic: Endpoint URL https://example.com/api/growganic, Signing secret YOUR_SECRET, and
// under Advanced settings the Public article URL pattern https://example.com/blog/{slug}.
//
// Copyright (C) 2026 CERION SRLS. GPL-2.0-or-later, see LICENSE.

import { createServer } from "node:http";
import { resolve } from "node:path";
import { pathToFileURL } from "node:url";
import { createReceiver, toNodeHandler } from "../growganic-receiver.mjs";
import { fileStore } from "../file-store.mjs";

const escape = (text) =>
  String(text ?? "").replace(/[&<>"']/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" })[c]);

function page(res, status, head, body) {
  res.writeHead(status, { "Content-Type": "text/html; charset=utf-8" });
  res.end(`<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">${head}</head><body><main style="max-width:760px;margin:0 auto;padding:24px;font:18px/1.6 system-ui,sans-serif">${body}</main></body></html>`);
}

/** Starts the example site. Returns the node:http server. */
export function startServer({ port = 3000, host = "127.0.0.1", secret, dir, siteUrl }) {
  const base = String(siteUrl ?? `http://${host}:${port}`).replace(/\/+$/, "");
  const store = fileStore({ dir, publicUrl: (slug) => `${base}/blog/${slug}` });
  const receive = toNodeHandler(createReceiver({ secret, save: store.save, remove: store.remove }));

  const server = createServer(async (req, res) => {
    const path = new URL(req.url ?? "/", "http://localhost").pathname;
    if (path === "/api/growganic") return receive(req, res);

    if (path === "/blog" || path === "/blog/") {
      const items = store
        .list()
        .map((a) => `<li><a href="/blog/${escape(a.slug)}">${escape(a.title)}</a><br><small>${escape(a.excerpt)}</small></li>`)
        .join("");
      return page(res, 200, "<title>Blog</title>", `<h1>Blog</h1><ul>${items || "<li>No articles yet.</li>"}</ul>`);
    }

    const match = /^\/blog\/([a-z0-9-]+)\/?$/.exec(path);
    const article = match ? store.read(match[1]) : null;
    if (!article || article.status !== "published") return page(res, 404, "<title>Not found</title>", "<h1>Not found</h1>");

    const url = `${base}/blog/${article.slug}`;
    const head = [
      `<title>${escape(article.metaTitle || article.title)}</title>`,
      `<meta name="description" content="${escape(article.metaDescription || article.excerpt)}">`,
      `<link rel="canonical" href="${escape(url)}">`,
      article.schemaMarkup ? `<script type="application/ld+json">${JSON.stringify(article.schemaMarkup).replace(/</g, "\\u003c")}</script>` : "",
    ].join("");
    const cover = article.featuredImageUrl ? `<img src="${escape(article.featuredImageUrl)}" alt="${escape(article.title)}" style="width:100%;height:auto">` : "";
    // The article's HTML comes from GrowGanic over a signed request, and is rendered as sent.
    return page(res, 200, head, `<article><h1>${escape(article.title)}</h1>${cover}${article.html}</article>`);
  });

  server.listen(port, host);
  return server;
}

if (process.argv[1] && import.meta.url === pathToFileURL(resolve(process.argv[1])).href) {
  const port = Number(process.env.PORT ?? 3000);
  startServer({
    port,
    host: process.env.HOST ?? "127.0.0.1",
    secret: process.env.GROWGANIC_WEBHOOK_SECRET ?? "",
    dir: process.env.GROWGANIC_CONTENT_DIR ?? "content/growganic",
    siteUrl: process.env.SITE_URL,
  });
  console.log(`Listening on port ${port}: POST /api/growganic, articles at /blog`);
}
