# GrowGanic webhook receivers

Open-source receivers that let a site save the articles [GrowGanic](https://growganic.io) writes for
it as its own posts, through GrowGanic's **Custom Integration** (a signed webhook).

GrowGanic publishes directly to WordPress, Shopify and HubSpot. For every other site, it sends each
finished article as signed JSON to an address on your site. A receiver is the small piece of code
that answers at that address: it checks the signature, saves the article where your site keeps its
posts, and tells GrowGanic the article's id and public address.

## Which folder for your site

| Your site | Folder | What you install |
| --- | --- | --- |
| Brilliant Directories | [`brilliant-directories/`](brilliant-directories/) | A widget you paste into the Widget Manager, and a page that serves it. Articles become Website Blog Articles, or posts of the post type you choose. |
| Joomla 4.2 or newer, Joomla 5 included | [`joomla/`](joomla/) | A system plugin. Articles become Joomla articles in the category you choose. |
| Magento 2.4 | [`magento2/`](magento2/) | A module. Articles become CMS pages at `/<section>/<article>.html`. |
| XenForo 2.2 or 2.3 | [`xenforo/`](xenforo/) | An add-on. Articles become discussions in the forum you choose. |
| Any PHP site without a CMS | [`php/`](php/) | One file, `growganic.php`. Articles are shown at `/guides/` in your site's own look. |
| Node.js or Next.js | [`node/`](node/) | One module with no dependencies. You choose where articles are saved. |

Each folder has its own README with the install steps, the settings and the tests.

Anything else that can answer an https `POST` can be a receiver too: the format below is all it
needs. The full reference is at <https://growganic.io/docs/webhooks>.

## Connect it in GrowGanic

A receiver and GrowGanic share two values:

- a **signing secret**: a long random value (at least 16 letters and digits; `openssl rand -hex 20`
  makes a good one);
- for Brilliant Directories, Joomla, Magento 2, XenForo and the PHP file, also a **key**: a second,
  different random value at the end of the receiver's address, so the receiver answers nobody who
  does not know it.

Each folder's README says where they are kept: the Brilliant Directories widget holds them in the
settings at its top; the Joomla plugin makes both at installation and shows them; Magento 2 and
XenForo take them on their settings screen; the PHP file and the Node.js receiver read them from
their own settings or environment. Then, in GrowGanic, open **Site**, then
**Developers**, and press **Send each article to your own app** (the Custom Integration; direct
link: <https://growganic.io/sites?section=publishing&provider=webhook>):

| Field | What to paste |
| --- | --- |
| **Endpoint URL** | The receiver's address, exactly as your site serves it (GrowGanic does not follow redirects). |
| **Signing secret** | The same signing secret as in the receiver. |
| **Public article URL pattern** (under **Advanced settings**) | Where your articles appear, with `{slug}` for the article's slug, for example `https://www.example.com/blog/{slug}`. Write `{slug:50}` if your site cuts slugs at 50 characters. Leave it empty when the receiver answers each article's address itself (the folder's README says so). |

Then click **Connect and test**. GrowGanic sends a `test` request and shows the receiver's answer.

## The requests

Every request is a `POST` with a JSON body and these headers:

```
Content-Type: application/json
User-Agent: GrowGanic-Webhook/1.0 (+https://growganic.io/docs/webhooks)
X-GrowGanic-Event: test | publish | update | delete
X-GrowGanic-Delivery-Id: <a new id for each attempt; on a publish, the idempotency key>
X-GrowGanic-Idempotency-Key: <on a publish only: the same on every re-send of that article>
X-GrowGanic-Signature: t=<unix seconds>,v1=<hex HMAC-SHA256>
```

The body has one of four forms:

```jsonc
// Connect and test
{ "event": "test", "timestamp": "2026-12-07T10:00:00.000Z" }

// A new article
{
  "event": "article.publish",
  "articleId": "0b6f1c1e-5d1a-4c55-9a52-3f2d8c1e7a10",
  "timestamp": "2026-12-07T10:00:00.000Z",
  "article": {
    "title": "How to Plan a Small Vegetable Garden",
    "content": "The article as Markdown.",
    "contentHtml": "<p>The article as HTML, ready to show.</p>",
    "excerpt": "One or two sentences for a list of articles.",
    "metaTitle": "The page title for search results",
    "metaDescription": "The page description for search results",
    "schemaMarkup": { "@context": "https://schema.org", "@type": "Article" },
    "slug": "how-to-plan-a-small-vegetable-garden",
    "tags": ["gardening", "vegetables"],
    "featuredImageUrl": "https://.../cover.webp",
    "status": "publish"
  }
}

// A change to an article you saved: the same, with your id for it
{ "event": "article.update", "articleId": "...", "externalId": "<your id>", "timestamp": "...", "article": { ... } }

// A removal
{ "event": "article.delete", "externalId": "<your id>", "timestamp": "..." }
```

[`fixtures/article.json`](fixtures/article.json) is a complete example article, and
[`fixtures/requests.mjs`](fixtures/requests.mjs) builds and signs every request exactly as GrowGanic
does; the tests in every folder use it.

## Verify the signature

`X-GrowGanic-Signature` is `t=<unix seconds>,v1=<hex>`, where `<hex>` is the HMAC-SHA256, keyed with
your signing secret, of the timestamp, a dot and the raw request body:

```
v1 = hex( HMAC-SHA256( secret, "<t>." + <raw body bytes> ) )
```

Check it over the body exactly as it arrived, before any JSON parsing, compare in constant time, and
refuse a timestamp more than 5 minutes away from your clock, so a captured request cannot be sent
again later.

PHP:

```php
function growganic_verified(string $raw, string $header, string $secret): bool
{
    if ($secret === '' || !preg_match('/^t=(\d{1,12}),v1=([0-9a-f]{64})$/', trim($header), $m)) {
        return false;
    }
    if (abs(time() - (int) $m[1]) > 300) {
        return false;
    }
    return hash_equals(hash_hmac('sha256', $m[1] . '.' . $raw, $secret), $m[2]);
}

// growganic_verified(file_get_contents('php://input'), $_SERVER['HTTP_X_GROWGANIC_SIGNATURE'] ?? '', 'YOUR_SECRET')
```

Node.js:

```js
import { createHmac, timingSafeEqual } from "node:crypto";

export function growganicVerified(rawBody, header, secret) {
  const m = /^t=(\d{1,12}),v1=([0-9a-f]{64})$/.exec(String(header ?? "").trim());
  if (!secret || !m) return false;
  if (Math.abs(Date.now() / 1000 - Number(m[1])) > 300) return false;
  const expected = createHmac("sha256", secret).update(`${m[1]}.`).update(rawBody).digest();
  return timingSafeEqual(expected, Buffer.from(m[2], "hex"));
}
```

`npm test` runs both snippets above against requests signed the way GrowGanic signs them.

## What to answer

Answer within 30 seconds (save, then answer; anything slow can happen afterwards). A `2xx` with
this JSON (every field optional) tells GrowGanic what happened:

| Field | Meaning |
| --- | --- |
| `externalId` (or `id`, on a publish) | Your id for the article. GrowGanic sends it back as `externalId` with every update and removal. |
| `url` (or `publishedUrl`) | The article's public address. Leave it out while the article is not live. |
| `status` | `"draft"` when your site keeps the article unpublished (waiting for approval, for example). GrowGanic records it as waiting on you, and as published once it is live at your Public article URL pattern. Leave it out, or answer `"published"`, when it is live. |
| `featuredImageUpdated` and `featuredImageUrl` | Only when you copied the cover: `true`, and the exact `article.featuredImageUrl` GrowGanic sent. Otherwise the cover is sent again with the next update, which costs you nothing. |

For example: `{ "externalId": "42", "url": "https://www.example.com/blog/how-to-plan-a-small-vegetable-garden", "status": "published" }`.

### When a request is sent again

- **A publish** can reach your receiver more than once (your receiver saved it, and its answer was
  lost on the way back). Save by `articleId`: the same `articleId` again updates the article you
  already have rather than making a second one. With a Public article URL pattern set, GrowGanic
  first looks for the page instead of sending it again.
- **An update or a removal** is tried up to three times, a few hundred milliseconds apart, on
  408, 500, 502, 503, 504 and 520 to 524, and when your server cannot be reached. A `429` is waited
  out once, honouring `Retry-After`.
- A `401` or `403` on a publish or update (and a `410` on a publish) switches the connection off and
  shows a Reconnect badge in GrowGanic, so a wrong secret never fails quietly. A redirect on an
  update does the same, because GrowGanic does not follow it. Any other `4xx`, and a redirect on a
  publish, is shown on that article and the connection stays on.
- A removal of an article you no longer have may answer `200` or `404`: both count as removed.
- A body that starts with `{` or `[` must be valid JSON. A plain `ok` is accepted too; GrowGanic then
  keeps its own id for the article.
- An answer that is a web page (an HTML document) is what a website answers, not a receiver: without
  a Public article URL pattern, GrowGanic does not count the article as delivered.

## Tests

The tests need Node.js 22.6 or newer and PHP 7.4 or newer with `curl` and `mbstring` (PHP 8.3 is what
they run on). From the repository root:

```bash
npm run lint     # php -l on every PHP file, node --check on every script, the TypeScript example
npm test         # every folder's tests, and the signature snippets above
npm run build    # the packages for Joomla, Magento 2 and XenForo, in dist/
```

Each folder's README lists its own tests and what they cover. The Joomla tests run against a real
Joomla site you point them at; the Magento 2 and XenForo tests run the module inside a stand-in for
the platform's classes, and the Brilliant Directories tests run the widget against a stand-in for the
site's page and API, so try a new version on a test copy of your site before your live one.

`npm test` skips the PHP tests when no `php` is found (`PHP_BIN` picks another one).
`TEST_IMAGE=<an https image>` adds a real cover download to the tests that copy covers.

## Licence

GPL-2.0-or-later. See [LICENSE](LICENSE). Copyright (C) 2026 CERION SRLS, Italy.

Questions: hey@growganic.io

The GrowGanic Team
