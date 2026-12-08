# GrowGanic for Joomla

A Joomla system plugin that receives the articles GrowGanic writes for your site and saves each one
as a Joomla article in the category you choose. It is written for Joomla 4.2 and newer, Joomla 5
included, and tested on Joomla 5.4 with PHP 8.3.

GrowGanic sends each article to an address on your site, signed with a secret only your site and
GrowGanic know. The plugin holds no password of yours, and GrowGanic holds no password of your site.
Nothing else on the site is changed.

## Install

1. Get the package: download `growganic-joomla.zip` from this repository's Releases, or build it
   yourself with Node.js 22 or newer:

   ```bash
   node joomla/build.mjs            # writes dist/growganic-joomla.zip
   ```

2. In your Joomla administrator, open **System**, then **Install**, then **Extensions**, and upload
   the zip under **Upload Package File**.

3. The installation screen shows two values, each in a box you can click to select:
   - **the address**: your site's address followed by `/?growganic=1&key=` and a key made for your site;
   - **the signing secret**: made for your site at the same moment.

   You can find both again at any time under **System**, **Plugins**, **System - GrowGanic**.

4. In GrowGanic, open **Site**, then **Developers**, and press **Send each article to your own app**
   (the Custom Integration; direct link: <https://growganic.io/sites?section=publishing&provider=webhook>).
   - Paste the address under **Endpoint URL**.
   - Paste the signing secret under **Signing secret**.
   - **Public article URL pattern** (under **Advanced settings**) can stay empty: the plugin tells
     GrowGanic the address of each article itself. If you let new articles arrive unpublished for
     review, fill it in with the form your article addresses take, with `{slug}` where the alias goes
     (open one of your published articles to see it, for example `https://www.example.com/blog/{slug}`),
     so GrowGanic sees when you publish one.
   - Click **Connect and test**.

That is all. New articles arrive in the category the plugin chose: one called blog (or news,
articles and the like) when your site has one, else your fullest article category.

Use the address exactly as your pages are served. GrowGanic does not follow redirects, so if your
site moves `http://` to `https://`, or `example.com` to `www.example.com`, paste the final form.

## Settings

Under **System**, **Plugins**, **System - GrowGanic**:

| Setting | What it does |
| --- | --- |
| The address to paste into GrowGanic | Read only. The **Endpoint URL** for GrowGanic. |
| Key | Made at installation. Only a request whose address carries it is accepted. |
| Signing secret | Made at installation. Every request must carry GrowGanic's signature made with it, at most 5 minutes old. If you empty it, only the key is checked (not recommended). |
| Category for new articles | Where each new article is saved. |
| New articles arrive | **Published**, live as soon as they arrive, or **Unpublished, for me to review first**. |
| Author | The user shown as the author. When none is chosen, the site's first Super User. |
| Copy the cover image to this site | Saves each article's cover in `images/growganic` and sets it as the intro and full article image. |

If you change the key or the signing secret, paste the new values into GrowGanic as well.

## What each article becomes

- A Joomla article in the chosen category, with the article's title, its alias from GrowGanic's slug,
  the first paragraph as the intro text and the rest as the full text.
- The meta description, and the browser page title in the article's options.
- The cover image, when the setting is on (https images only, up to 8 MB).
- A note `growganic:<id>`, which is how the plugin finds the same article again. Only articles that
  carry this note are ever changed or removed.

An update changes the same article and keeps the state you gave it (published, unpublished or
archived). A removal moves the article to the trash; it is never deleted for good. When two articles
would share an alias in the same category, the second one gets a short suffix.

When new articles arrive unpublished, the plugin tells GrowGanic the article is a draft and sends no
address for it, so GrowGanic does not link to a page that is not live yet.

## Security

- The key in the address and the signing secret are both made for your site with PHP's
  `random_bytes`, and compared in constant time.
- The signature is HMAC-SHA256 of `<timestamp>.<raw body>`, sent as
  `X-GrowGanic-Signature: t=<timestamp>,v1=<hex>`; a request older than 5 minutes is refused.
  The root [README](../README.md#verify-the-signature) explains the format.
- Requests larger than 2 MB are refused. Only `POST` is accepted.

Updating the plugin never changes your key or your signing secret, so a site already connected
keeps working.

## For agencies: a package made for one site

If you install the plugin for a client, you can make a package that already carries that site's key
and signing secret, so your client copies nothing:

```bash
node joomla/make-for-site.mjs www.example.com 0 for-site
#   www.example.com  the host the site's pages are served from
#   0                new articles arrive unpublished for review (1: published at once)
#   for-site         the folder the package is written to
```

The key and secret are kept in a private record on your machine (`~/.growganic/receivers/`, or the
folder named by `GROWGANIC_RECEIVERS_DIR`), readable only by you, and never printed. Running it again
for the same host makes the same package. The values in the package apply only to a first
installation: installing it on a site that already has the plugin changes nothing.

## Tests

`test/send.mjs` sends GrowGanic's own requests (built and signed as GrowGanic builds them, see
[`fixtures/requests.mjs`](../fixtures/requests.mjs)) to a running Joomla site and checks every answer
and the article's public page. Run it against a test copy of a site, never a live one. The articles
it creates are moved to the trash at the end.

```bash
GROWGANIC_KEY=<key> GROWGANIC_SECRET=<signing secret> node joomla/test/send.mjs http://localhost:8080
# add --review when the plugin is set to "Unpublished, for me to review first"
# TEST_IMAGE=<an https .png, .jpg or .webp> also tests the cover
```

Any test site on Joomla 4.2 or newer works, for example the official Docker image (`joomla:5`). On PHP's own
development server (`php -S`), Joomla's search engine friendly addresses work only when
`$live_site` is set in `configuration.php`.

Lint every PHP file with `php -l` (`npm run lint` at the root does it for the whole repository).

## Licence

GPL-2.0-or-later, like Joomla itself. See [LICENSE](../LICENSE).

Questions: hey@growganic.io

The GrowGanic Team
