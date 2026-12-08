// Next.js App Router route handler: app/api/growganic/route.ts
//
// Copy growganic-receiver.mjs and file-store.mjs into lib/ at the root of your project (beside
// app/), and set two environment variables:
//   GROWGANIC_WEBHOOK_SECRET  the same value as the Signing secret field in GrowGanic
//   SITE_URL                  your site's address, for example https://example.com
//
// In GrowGanic: Endpoint URL https://example.com/api/growganic, and under Advanced settings the
// Public article URL pattern https://example.com/blog/{slug}.
//
// This example keeps each article as a JSON file in content/growganic (see file-store.mjs). On a
// host whose disk is read-only at runtime, replace `store` with your own save and remove: insert
// the article into your database or CMS and return { externalId, url, status }.
//
// Copyright (C) 2026 CERION SRLS. GPL-2.0-or-later, see LICENSE.

import { createReceiver, toFetchHandler } from "../../../lib/growganic-receiver.mjs";
import { fileStore } from "../../../lib/file-store.mjs";

// The signature is checked over the raw body, on every request: never cache this route.
export const runtime = "nodejs";
export const dynamic = "force-dynamic";

const siteUrl = (process.env.SITE_URL ?? "").replace(/\/+$/, "");

const store = fileStore({
  dir: process.env.GROWGANIC_CONTENT_DIR ?? "content/growganic",
  publicUrl: (slug: string) => `${siteUrl}/blog/${slug}`,
});

export const POST = toFetchHandler(
  createReceiver({
    secret: process.env.GROWGANIC_WEBHOOK_SECRET ?? "",
    save: store.save,
    remove: store.remove,
  }),
);
