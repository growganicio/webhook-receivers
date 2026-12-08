# GrowGanic for XenForo

A XenForo add-on that receives the articles GrowGanic writes for your forum and posts each one as a
new discussion in the forum you choose, by the member you choose, the way XenForo's own RSS importer
posts a feed entry. For XenForo 2.2 and 2.3.

GrowGanic sends each article to one address on your forum, signed with a secret only your forum and
GrowGanic know. The add-on holds no password of yours, and GrowGanic holds no password of your forum.
Nothing else on the forum is changed. The add-on runs only for requests whose address carries
`?growganic=1`; every other page of the forum is untouched.

## Install

1. Get the package: download `growganic-xenforo.zip` from this repository's Releases, or build it
   yourself with Node.js 22 or newer:

   ```bash
   node xenforo/build.mjs           # writes dist/growganic-xenforo.zip
   ```

2. Install it like any XenForo add-on, either way:
   - In the admin control panel, **Add-ons**, **Install/upgrade from archive**, and choose the zip.
     (This needs `$config['enableAddOnArchiveInstaller'] = true;` in `src/config.php`.)
   - Or unzip it, upload the contents of its `upload` folder into your forum's main folder, and
     install **GrowGanic** from the list under **Add-ons** (or run
     `php cmd.php xf:addon-install GrowGanic/Publisher`).

3. Choose a key and a signing secret: two different values of at least 16 letters and digits. For
   example, run this twice:

   ```bash
   openssl rand -hex 20
   ```

4. In the admin control panel, open **Setup**, **Options**, **GrowGanic** and fill in:
   - **Key** and **Signing secret**: the two values you chose.
   - **Forum for the articles**: the number after the dot in the forum's address (for example `12`
     for `forums/articles.12/`).
   - **Author of the articles**: a member's username. When no member has that name, the forum's
     first super administrator is the author.

   Until the key and the signing secret are both filled in, the add-on refuses every request.

5. In GrowGanic, open **Site**, then **Developers**, and press **Send each article to your own app**
   (the Custom Integration; direct link: <https://growganic.io/sites?section=publishing&provider=webhook>).
   - **Endpoint URL**: your forum's address followed by `/?growganic=1&key=` and your key, for
     example `https://forum.example.com/?growganic=1&key=YOUR_KEY`. If the forum lives in a folder,
     include it: `https://www.example.com/community/?growganic=1&key=YOUR_KEY`.
   - **Signing secret**: `YOUR_SECRET`, the same value as in XenForo.
   - Leave **Public article URL pattern** (under **Advanced settings**) empty: the add-on tells
     GrowGanic each discussion's address itself.
   - Click **Connect and test**. The test also runs XenForo's own check of a discussion in the
     chosen forum, by the chosen author, and saves nothing; if something is missing, GrowGanic shows
     the reason.

Use your forum's address exactly as its pages are served. GrowGanic does not follow redirects, so if
your forum moves `http://` to `https://`, or `example.com` to `www.example.com`, paste the final form.

## Options

Under **Setup**, **Options**, **GrowGanic**:

| Option | What it does |
| --- | --- |
| Key | Only a request whose address carries it is accepted. |
| Signing secret | Every request must carry GrowGanic's signature made with it, at most 5 minutes old. |
| Forum for the articles | The forum each article opens a new discussion in. |
| Author of the articles | The member the articles are posted by. |
| Visible at once | **On** (default): each new article is visible as soon as it arrives. **Off**: it waits in the approval queue. |
| Line above the list of sections | When filled in (for example `In this article:`), an article with three sections or more opens with this line and a numbered list of its sections. |

If you change the key or the signing secret, paste the new values into GrowGanic as well.

## What each article becomes

- A new discussion whose title is the article's title (cut on a word at XenForo's 150 characters),
  and whose first post is the article in BB code: headings, bold and italic, links, lists, tables,
  quotes, code and images, each written as XenForo itself writes it.
- The cover, copied into the forum's `data/growganic` folder (https images only, up to 8 MB, real
  pictures only) and shown at the top of the post. When it cannot be copied, the post shows it from
  its original address.
- Members who watch the forum are notified, as for any new discussion.

An update changes the same discussion's title and first post and keeps its state. A removal moves
the discussion to the deleted items, from where it can be restored; it is never deleted for good.
Only discussions the add-on made are ever changed: it records each one by GrowGanic's own id for the
article, in XenForo's data registry.

A discussion waiting in the approval queue is answered as a draft with no address, so GrowGanic never
links to a page your members cannot open yet.

## Security

- The key in the address and the signing secret are compared in constant time.
- The signature is HMAC-SHA256 of `<timestamp>.<raw body>`, sent as
  `X-GrowGanic-Signature: t=<timestamp>,v1=<hex>`; a request older than 5 minutes is refused.
  The root [README](../README.md#verify-the-signature) explains the format.
- Requests larger than 4 MB are refused. Only `POST` is accepted.

## For agencies: a package made for one forum

If you install the add-on for a client, you can make a package whose option defaults already carry
that forum's key, signing secret, forum and author, so your client fills in nothing:

```bash
node xenforo/make-for-site.mjs forum.example.com for-site --forum 12 --author editor --publish 1
#   --lang it writes the options' labels in Italian; --toc "In this article:" sets the section list line
```

The key and secret are kept in a private record on your machine (`~/.growganic/receivers/`, or the
folder named by `GROWGANIC_RECEIVERS_DIR`), readable only by you, and never printed. Running it again
for the same host makes the same package.

## Tests

The tests run the add-on inside a stand-in for the XenForo classes it calls
([`test/xf-stub.php`](test/xf-stub.php), signatures read from XenForo 2.3, with a switch for the 2.2
class names), behind PHP's own web server. They need PHP 7.4 or newer with `mbstring`, and Node.js 22
or newer. A stand-in is not a forum: install the add-on on a test copy of your forum before your live
one.

```bash
node xenforo/test/run.mjs          # builds the add-on and sends it GrowGanic's own requests
node xenforo/test/mutate.mjs       # breaks each guard in turn and checks run.mjs notices
php xenforo/test/corpus.php articles.json   # your own articles ([{"id", "title", "html", "hero"}]) through the BB code converter
```

`TEST_IMAGE=<an https .png, .jpg or .webp>` makes `run.mjs` test a real cover download as well; on
Windows, PHP may also need `PHP_CAINFO=<path to a CA bundle>`.

## Licence

GPL-2.0-or-later. See [LICENSE](../LICENSE).

Questions: hey@growganic.io

The GrowGanic Team
