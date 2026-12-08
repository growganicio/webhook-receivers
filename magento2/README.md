# GrowGanic for Magento 2

A Magento 2 module that receives the articles GrowGanic writes for your shop and saves each one as
a CMS page of its own, at `<your shop>/<section>/<article>.html`, with its cover, meta title, meta
description and structured data. For Magento Open Source and Adobe Commerce 2.4.

GrowGanic sends each article to one address on your shop, signed with a secret only your shop and
GrowGanic know. The module holds no password of yours, and GrowGanic holds no password of your shop.
Nothing else in the shop is changed.

## Install

1. Get the package: download `growganic-magento2.zip` from this repository's Releases, or build it
   yourself with Node.js 22 or newer:

   ```bash
   node magento2/build.mjs          # writes dist/growganic-magento2.zip
   ```

   You can also copy [`app/code/GrowGanic/Receiver`](app/code/GrowGanic/Receiver) from this folder
   by hand, or install it with Composer from a path repository (its `composer.json` names it
   `growganic/module-receiver`).

2. Upload the `app` folder of the zip into your shop's main folder, so the module sits in
   `app/code/GrowGanic/Receiver`, and run in that main folder:

   ```bash
   bin/magento module:enable GrowGanic_Receiver
   bin/magento setup:upgrade
   bin/magento setup:di:compile
   bin/magento cache:flush
   ```

3. Choose a key and a signing secret: two different values of at least 16 letters and digits. For
   example, run this twice:

   ```bash
   openssl rand -hex 20
   ```

4. In the admin, open **Stores**, **Configuration**, **GrowGanic**, **Articles**, fill in **Key** and
   **Signing secret**, and save. Or from the command line:

   ```bash
   bin/magento config:set growganic/connection/key YOUR_KEY
   bin/magento config:set growganic/connection/secret YOUR_SECRET
   bin/magento cache:flush
   ```

   Until both are filled in, the module refuses every request.

5. In GrowGanic, open **Site**, then **Developers**, and press **Send each article to your own app**
   (the Custom Integration; direct link: <https://growganic.io/sites?section=publishing&provider=webhook>).
   - **Endpoint URL**: your shop's address followed by `/growganic/receive?key=` and your key, for
     example `https://www.example.com/growganic/receive?key=YOUR_KEY`.
   - **Signing secret**: `YOUR_SECRET`, the same value as in Magento.
   - **Public article URL pattern** (under **Advanced settings**): your shop's address, the section
     and `{slug}.html`, for example `https://www.example.com/guides/{slug}.html`. The module tells
     GrowGanic each page's address itself; the pattern lets GrowGanic see when a page that waited for
     your review goes live.
   - Click **Connect and test**.

Use your shop's address exactly as its pages are served. GrowGanic does not follow redirects, so if
your shop moves `http://` to `https://`, or `example.com` to `www.example.com`, paste the final form.
If your shop's addresses include `index.php`, include it too:
`https://www.example.com/index.php/growganic/receive?key=YOUR_KEY`.

## Settings

Under **Stores**, **Configuration**, **GrowGanic**, **Articles** (paths `growganic/connection/*`):

| Setting | Path | What it does |
| --- | --- | --- |
| Key | `key` | Only a request whose address carries it is accepted. |
| Signing secret | `secret` | Every request must carry GrowGanic's signature made with it, at most 5 minutes old. Stored encrypted. |
| Address section | `section` | The part of the address the articles live under. Default `guides`. Changing it moves only new articles. |
| New articles wait for review | `review` | **Yes**: each new article arrives as a disabled CMS page and goes live when you enable it under **Content**, **Pages**. **No** (default): live as soon as it arrives. |

If you change the key or the signing secret, paste the new values into GrowGanic as well.

## What each article becomes

- A CMS page in every store view, with the article's title as page title and content heading, its
  meta title and meta description, and the URL key `<section>/<slug>.html` (accented letters spelled
  out). If that URL key is taken, a short mark from the article's id is added.
- The cover image, copied into `pub/media/growganic` (https images only, up to 8 MB, real pictures only)
  and shown at the top of the page.
- The structured data, as one `application/ld+json` script.
- Any `{{ }}` in the article is written as text, so no Magento directive can run from an article.

The module remembers which page belongs to which article in `var/growganic/pages.json`. Only pages it
made are ever changed. An update changes the same page and keeps the state you gave it. A removal
disables the page; it is never deleted.

A page that is disabled (waiting for your review, or sent by GrowGanic as a draft) is answered as a
draft with no address, so GrowGanic never links to a page your visitors cannot open yet.

## Security

- The key in the address and the signing secret are compared in constant time.
- The signature is HMAC-SHA256 of `<timestamp>.<raw body>`, sent as
  `X-GrowGanic-Signature: t=<timestamp>,v1=<hex>`; a request older than 5 minutes is refused.
  The root [README](../README.md#verify-the-signature) explains the format.
- The address needs no form key (GrowGanic's requests carry none); the key and the signature stand
  in for it. Requests larger than 2 MB are refused. Only `POST` is accepted.

## For agencies: a package made for one shop

If you install the module for a client, you can make a package whose defaults already carry that
shop's key and signing secret, so your client fills in nothing:

```bash
node magento2/make-for-site.mjs www.example.com for-site --section guides --review 1
```

The key and secret are kept in a private record on your machine (`~/.growganic/receivers/`, or the
folder named by `GROWGANIC_RECEIVERS_DIR`), readable only by you, and never printed. Running it again
for the same host makes the same package. Values saved later under **Stores**, **Configuration**
take precedence over the package's defaults.

## Tests

The tests run the module against a stand-in for the Magento classes it uses
([`test/stubs.php`](test/stubs.php)), which keeps Magento's own rules for CMS page URL keys. They
need PHP 7.4 or newer with `mbstring`, and Node.js 22 or newer for the HTTP test. A stand-in is not
a shop: install the module on a staging copy of your shop before your live one.

```bash
php magento2/test/run.php            # the module in-process: 47 checks
node magento2/test/http.mjs          # GrowGanic's requests over HTTP, then the pages it made
php magento2/test/corpus.php articles.json   # your own articles ([{"id", "html"}]) through the page content
```

`test/server.php` serves the module on the stand-in behind PHP's own web server, if you want to send
it requests yourself:

```bash
GG_KEY=YOUR_KEY GG_SECRET=YOUR_SECRET php -S 127.0.0.1:8090 magento2/test/server.php
```

`TEST_IMAGE=<an https .png, .jpg or .webp>` makes `http.mjs` test a real cover download as well; on
Windows, PHP may also need `PHP_CAINFO=<path to a CA bundle>`.

## Licence

GPL-2.0-or-later. See [LICENSE](../LICENSE).

Questions: hey@growganic.io

The GrowGanic Team
