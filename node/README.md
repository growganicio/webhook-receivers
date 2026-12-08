# GrowGanic for a Node.js or Next.js site

A receiver with no dependencies for a site built on Node.js: it checks that each request really comes
from GrowGanic, reads the event and hands the article to your own `save` and `remove` functions. What
they do with it (a database row, a Markdown or JSON file, an entry in your own CMS) is up to you.

| File | What it is |
| --- | --- |
| [`growganic-receiver.mjs`](growganic-receiver.mjs) | The receiver: signature check, events, answers. Copy it into your project. |
| [`file-store.mjs`](file-store.mjs) | Optional: keeps each article as a JSON file in a folder your site reads. |
| [`growganic-receiver.d.mts`](growganic-receiver.d.mts), [`file-store.d.mts`](file-store.d.mts) | Types for TypeScript. |
| [`examples/server.mjs`](examples/server.mjs) | A complete site with nothing but Node.js: the receiver, `/blog` and `/blog/<slug>`. |
| [`examples/nextjs/app/api/growganic/route.ts`](examples/nextjs/app/api/growganic/route.ts) | A Next.js App Router route. |

It uses only `node:crypto`, `Buffer` and, for the Fetch handler, `Request` and `Response`. Tested
on Node.js 24.

## Next.js (App Router)

1. Copy `growganic-receiver.mjs` (and `file-store.mjs`, if you keep articles as files) into `lib/` at
   the root of your project.
2. Add [`app/api/growganic/route.ts`](examples/nextjs/app/api/growganic/route.ts):

   ```ts
   import { createReceiver, toFetchHandler } from "../../../lib/growganic-receiver.mjs";
   import { fileStore } from "../../../lib/file-store.mjs";

   export const runtime = "nodejs";
   export const dynamic = "force-dynamic";

   const store = fileStore({
     dir: "content/growganic",
     publicUrl: (slug: string) => `https://www.example.com/blog/${slug}`,
   });

   export const POST = toFetchHandler(
     createReceiver({ secret: process.env.GROWGANIC_WEBHOOK_SECRET ?? "", save: store.save, remove: store.remove }),
   );
   ```

3. Set `GROWGANIC_WEBHOOK_SECRET` to a value of your own (for example the output of
   `openssl rand -hex 20`), and render the articles from `content/growganic/*.json` on your blog pages.

On a host whose disk is read-only at runtime (most serverless hosts), write your own `save` and
`remove` instead of `fileStore`, as below.

## Your own save and remove

```js
import { createReceiver, toNodeHandler } from "./growganic-receiver.mjs";

const handle = createReceiver({
  secret: process.env.GROWGANIC_WEBHOOK_SECRET,

  // Called for article.publish and article.update. The same article can arrive more than once:
  // find it by articleId (or by the externalId you returned before) and update it in place.
  async save({ event, articleId, externalId, article }) {
    const post = await db.upsertPost({
      growganicId: articleId,
      title: article.title,
      slug: article.slug,
      html: article.contentHtml,
      excerpt: article.excerpt,
      metaTitle: article.metaTitle,
      metaDescription: article.metaDescription,
      coverUrl: article.featuredImageUrl,
      draft: article.status === "draft",
    });
    return {
      externalId: String(post.id),
      url: post.draft ? "" : `https://www.example.com/blog/${post.slug}`,
      status: post.draft ? "draft" : "published",
    };
  },

  // Called for article.delete, with the externalId you returned.
  async remove({ externalId }) {
    await db.deletePost(externalId);
  },
});
```

`db` stands for your own data layer. Whatever `save` returns is sent back to GrowGanic:

| Field | Meaning |
| --- | --- |
| `externalId` | Your id for the article. GrowGanic sends it back with every update and removal. Default: GrowGanic's `articleId`. |
| `url` | The article's public address. Leave it empty while the article is not live. |
| `status` | `"published"`, or `"draft"` while your site keeps the article unpublished. |
| `featuredImageUpdated`, `featuredImageUrl` | Only if you copied the cover: `true`, and the exact `featuredImageUrl` GrowGanic sent. |

## Express and node:http

```js
import express from "express";
import { createReceiver, toNodeHandler } from "./growganic-receiver.mjs";

const app = express();
// The signature is checked over the raw bytes: give this route the raw body, not parsed JSON.
app.post("/api/growganic", express.raw({ type: "application/json", limit: "5mb" }), toNodeHandler(handle));
```

With `node:http`: `createServer(toNodeHandler(handle))`. The complete example in
[`examples/server.mjs`](examples/server.mjs) runs with nothing else:

```bash
GROWGANIC_WEBHOOK_SECRET=YOUR_SECRET SITE_URL=https://www.example.com node node/examples/server.mjs
```

## Connect it in GrowGanic

Open **Site**, then **Developers**, and press **Send each article to your own app** (the Custom
Integration; direct link: <https://growganic.io/sites?section=publishing&provider=webhook>).

- **Endpoint URL**: your route, for example `https://www.example.com/api/growganic`.
- **Signing secret**: `YOUR_SECRET`, the same value as `GROWGANIC_WEBHOOK_SECRET`.
- **Public article URL pattern** (under **Advanced settings**): where your articles live, with
  `{slug}` for the article's slug, for example `https://www.example.com/blog/{slug}`.
- Click **Connect and test**.

GrowGanic does not follow redirects: use the address exactly as your site serves it.

## What the receiver answers

| Request | Answer |
| --- | --- |
| Not `POST` | 405 |
| No signing secret configured | 503 |
| Larger than 5 MB | 413 |
| A body parser read the request first (Express) | 500, saying to give the route the raw body |
| Signature missing, malformed, older than 5 minutes or not matching | 401, with the reason |
| Body that is not JSON | 400 |
| `test` | 200 `{ "ok": true }` |
| `article.publish`, `article.update` without an id, a title or content | 400 |
| `article.publish`, `article.update` | 200 with what `save` returned |
| `article.delete` | 200 `{ "ok": true, "externalId": "..." }` after `remove` |
| Unknown event | 400 |
| `save` or `remove` throws | 500, with the error's message |

A sender that goes away in the middle of a request is dropped without an answer; it never stops your
server. `verifySignature(rawBody, header, secret)` is exported too, if you want only the check.

## Tests

```bash
node --test node/test/receiver.test.mjs
```

They check the signature rules (a tampered body, another secret, a stale or future timestamp, a
malformed header), every answer above, a sender that disconnects mid-request, the example server end
to end (publish, the same article again, update, a second article with the same slug, a draft,
removal, the pages), and the Next.js
route loaded as TypeScript (skipped on a Node.js that cannot load TypeScript files).
They need Node.js 22.6 or newer.

## Licence

GPL-2.0-or-later. See [LICENSE](../LICENSE).

Questions: hey@growganic.io

The GrowGanic Team
