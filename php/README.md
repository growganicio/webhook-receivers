# GrowGanic for a PHP site

One file, [`growganic.php`](growganic.php), for a site without a CMS: it receives the articles
GrowGanic writes for your site, keeps them on your site and shows them at `/guides/` (or a folder
name you choose) inside your own header, menu and footer. It needs PHP 7.4 or newer (tested on
PHP 8.3) and no database.

GrowGanic sends each article to this file, signed with a secret only your site and GrowGanic know.
The file holds no password of yours, and GrowGanic holds no password of your site. It changes no file
of yours and reads no database.

## Install

1. Download [`growganic.php`](growganic.php).

2. Choose a key and a signing secret: two different values of at least 16 letters and digits. For
   example, run this twice (or open the file in a browser before you fill them in: it suggests two
   fresh values each time):

   ```bash
   openssl rand -hex 20
   ```

3. Put them in the settings at the top of the file:

   ```php
   $gg_settings = array(
       'key' => 'YOUR_KEY',
       'secret' => 'YOUR_SECRET',
       'section' => 'guides',          // the folder the articles are shown in
       'section_title' => 'Guides',    // its title
       'byline' => '',                 // the author shown; empty: your site's own name
       'classes' => array(),           // see "Your site's look" below
   );
   ```

   Or leave the file as it is and create `growganic-config.php` beside it, so a newer
   `growganic.php` can replace the old one without touching your settings:

   ```php
   <?php
   return array(
       'key' => 'YOUR_KEY',
       'secret' => 'YOUR_SECRET',
   );
   ```

4. Upload `growganic.php` (and `growganic-config.php`, if you made one) to the folder your home page
   is served from, so it opens at `https://www.example.com/growganic.php`.

5. Open `https://www.example.com/growganic.php` in your browser. It creates its two folders
   (`gg-data` and `guides`), checks which form of address your server serves, and shows the exact
   values for the next step. It never shows your key or secret. If the folder it sits in is not
   writable, it says so; give that folder write permission (755) and open it again.

6. In GrowGanic, open **Site**, then **Developers**, and press **Send each article to your own app**
   (the Custom Integration; direct link: <https://growganic.io/sites?section=publishing&provider=webhook>).
   - **Endpoint URL**: `https://www.example.com/growganic.php?key=YOUR_KEY`
   - **Signing secret**: `YOUR_SECRET`
   - **Public article URL pattern** (under **Advanced settings**): the value the install page shows,
     for example `https://www.example.com/guides/{slug}/`.
   - Click **Connect and test**.

Use your site's address exactly as its pages are served. GrowGanic does not follow redirects, so if
your site moves `http://` to `https://`, or `example.com` to `www.example.com`, use the final form.

Until the key and the signing secret are both filled in, the file refuses every request.

## Addresses

The file serves the articles in the best form your server allows, and tells you which on its page:

| Form | An article's address | When |
| --- | --- | --- |
| Short | `/guides/my-article/` | The server reads the `.htaccess` the file writes into `guides/` (Apache, LiteSpeed). |
| Standard | `/guides/?a=my-article` | The server serves the folder but ignores `.htaccess` (nginx, for example). |
| Through this file | `/growganic.php?a=my-article` | The site's own rules take the folder (a front controller, for example). |

Each form also has a list of the articles (`/guides/`) and a sitemap (`/guides/sitemap.xml` with short
addresses, else `?sitemap=1`). An older form of address moves to the current one with a permanent
redirect.

With addresses through this file, every article is still delivered and shown, but GrowGanic cannot
record its address, because it shares the address of the endpoint itself; leave the Public article
URL pattern empty in that case. To get short addresses on nginx, ask your host to add the two
rewrite rules of `guides/.htaccess` to the server's configuration.

## Your site's look

Each article page is built from one of your own pages as visitors see it (one of your own article
pages when the file can find one, else your home page): your header, menu, footer and styles stay,
and the page's own title, description and structured data are replaced by the article's. The look is
read again every six hours.

`classes` names the classes your own article pages use, so an article sits in the same boxes as
yours. Any of `wrap`, `column`, `article`, `category`, `meta`, `image`, `content`, `breadcrumbs`:

```php
'classes' => array('article' => 'post', 'content' => 'post-body', 'meta' => 'post-meta'),
```

## What it keeps

- `gg-data/`: one small PHP file per article, the settings it learned and the cached look. Closed to
  visitors twice over: by a `.htaccess` rule, and by each file itself (a visitor who opens one gets
  nothing).
- `guides/`: an `index.php` of three lines that hands the folder to `growganic.php`, the `.htaccess`
  for short addresses, and `img/` with each article's cover (https images only, up to 8 MB, real
  pictures only).

An update changes the same article and keeps its address. A removal takes the article down. A draft
is kept but not shown, and answered as a draft with no address until it is published. A folder with
the section's name that already holds a page of yours is never touched.

To remove it all, delete `growganic.php`, `growganic-config.php`, `gg-data` and `guides`.

## Security

- The key in the address and the signing secret are compared in constant time.
- The signature is HMAC-SHA256 of `<timestamp>.<raw body>`, sent as
  `X-GrowGanic-Signature: t=<timestamp>,v1=<hex>`; a request older than 5 minutes is refused.
  The root [README](../README.md#verify-the-signature) explains the format.
- Requests larger than 2 MB are refused. Only a signed `POST` changes anything; opening the file in a
  browser shows its install page, which never shows the key or the secret.
- The file reads your own pages (for their look) only at your site's own address: the one you first
  opened it at, updated by each connection test from GrowGanic. Before that it reads nothing. A
  visitor's request, whatever host it names, never points it at another site.

## For agencies: a file made for one site

If you install it for a client, you can make a `growganic.php` with that site's key and signing
secret already filled in, so your client copies nothing:

```bash
node php/make-for-site.mjs www.example.com for-site --byline "Example Shop" --classes classes.json
#   classes.json: {"article": "post", "content": "post-body"} (optional)
```

The key and secret are kept in a private record on your machine (`~/.growganic/receivers/`, or the
folder named by `GROWGANIC_RECEIVERS_DIR`), readable only by you, and never printed. Running it again
for the same host makes the same file.

## Tests

`test/run.mjs` puts the file inside a sample site ([`test/site/`](test/site/)) behind PHP's own web
server, once for each form of address, and sends it GrowGanic's own requests (built and signed as
GrowGanic builds them, see [`fixtures/requests.mjs`](../fixtures/requests.mjs)). It checks every
answer and every page: the refusals, the article in the site's own look with one title and one
canonical, the list, the sitemap, the redirects, an update, a second article with the same slug, a
draft, a removal, that a visitor can read nothing in `gg-data` or the settings, and that a request
naming another host never changes the page around the articles.

```bash
node php/test/run.mjs                # needs PHP (with curl and mbstring) and Node.js 22 or newer
```

`TEST_IMAGE=<an https .png, .jpg or .webp>` also tests copying a cover; on Windows, PHP may also need
`PHP_CAINFO=<path to a CA bundle>`. `PHP_BIN` picks another PHP.

## Licence

GPL-2.0-or-later. See [LICENSE](../LICENSE).

Questions: hey@growganic.io

The GrowGanic Team
