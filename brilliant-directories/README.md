# GrowGanic for Brilliant Directories

A widget that receives the articles GrowGanic writes for your directory site and saves each one as a
post of your site: a **Website Blog Article** by default, listed on your `/blog` page, or a post of
any other post type you choose. For sites run on Brilliant Directories.

Brilliant Directories hosts your site, so there is no file to upload. The receiver is a widget you
paste into the **Widget Manager**, served alone by a web page of the type **Custom Widget as Web
Page** (Brilliant Directories' own way to make a page from a widget's code, with the content type
the widget sets). The widget checks GrowGanic's signature and saves the article through your site's
own API, with an API key of your site. GrowGanic sends each article signed with a secret only your
site and GrowGanic know; it never receives your API key or any password of yours. Nothing else on
your site is changed.

## Install

1. **Make an API key.** In your site's admin, open **Developer Hub**, then **Manage API Keys**, and
   click **Generate API Key**. Name it `GrowGanic` in **API Key nickname** and click **Generate API
   Key**. Copy the key from the **Save Your API Key** window: it is shown only once. Click
   **Configure Permissions** (later: the key's **Actions** menu, **Permissions**):

   | Tab | Tick | So the widget can |
   | --- | --- | --- |
   | **Standard Endpoints** | **Single Image Posts** (GET, POST, PUT, DEL) | make, change and remove the posts |
   | **Standard Endpoints** | **Post Types** (GET) | find the post type |
   | **Advanced Endpoints** | **User Metadata** (GET, POST, DEL) | record which article each post is |

   A new key has every Standard Endpoint on and every Advanced Endpoint off, so the one thing to
   turn on is **User Metadata** (the **Search** box in the window finds it). To give the key nothing
   more than the widget needs, click **All Off** on **Standard Endpoints** first and tick the two
   above. Click **Save**.

2. **Choose a key and a signing secret**: two different values of at least 16 letters and digits.
   A password manager's generator makes good ones (40 letters and digits, no symbols), or run this
   twice:

   ```bash
   openssl rand -hex 20
   ```

3. **Make the widget.** Open **Toolbox**, **Widget Manager**, and click **New Widget**. Name it
   `GrowGanic Receiver` in **Widget Name**. Paste the whole of
   [`growganic-widget.php`](growganic-widget.php) into the **HTML** tab, and leave **CSS** and
   **Javascript** empty. At the top of what you pasted, fill in the settings:

   ```php
   $gg_settings = array(
       'key' => 'YOUR_KEY',
       'secret' => 'YOUR_SECRET',
       'api_key' => 'THE_API_KEY_FROM_STEP_1',
       'site' => 'https://www.example.com',
       'post_type' => '',
       'author' => '',
   );
   ```

   Keep **Type of widget** on **Widget (Default)** and click **Save**.

4. **Make the page.** Open **My Content**, **Web Page Builder**, and click **New Web Page +**. Then:
   - **Page Type** (on the **Page Details** tab): **Custom Widget as Web Page**.
   - **Select A Widget To Render**: **GrowGanic Receiver**, under **Use Custom Widget**.
   - **Select Content Type (advanced)**: `application/json` if the list offers it; otherwise leave
     **Use Default**, because the widget sets it itself.
   - The page's address (**Enter Page URL**): `growganic-webhook`.
   - On the **Page Options** tab, **Exclude from Sitemap**: **NoIndex, NoFollow**. Leave **Protect
     Page** off.
   - Click **Save Changes**.

5. **Check the page.** Open `https://www.example.com/growganic-webhook` in your browser. It shows one
   line: `{"error":"This page receives the articles GrowGanic writes for this site. It answers only GrowGanic signed POST requests."}`.
   If you see a page of your site instead, check the page's **Page Type** and its widget.

6. **Connect it in GrowGanic.** Open **Site**, then **Developers**, and press **Send each article to
   your own app** (the Custom Integration; direct link:
   <https://growganic.io/sites?section=publishing&provider=webhook>).
   - **Endpoint URL**: `https://www.example.com/growganic-webhook?key=YOUR_KEY`
   - **Signing secret**: `YOUR_SECRET`, the same value as in the widget.
   - Leave **Public article URL pattern** (under **Advanced settings**) empty: the widget tells
     GrowGanic each post's address itself.
   - Click **Connect and test**. The test finds the post type and the author on your site, checks
     that the API key may read what the widget records, and saves nothing. GrowGanic shows the
     answer, for example `"postType": {"id": "14", "name": "Website Blog Article"}, "author": "7"`;
     if something is missing, the answer says what and where.

Use your site's address exactly as its pages are served. GrowGanic does not follow redirects, so if
your site moves `http://` to `https://`, or `example.com` to `www.example.com`, use the final form,
in the Endpoint URL and in `site`.

Brilliant Directories documents each part used here:
[Custom Widget as Web Page](https://support.brilliantdirectories.com/support/solutions/articles/12000076547),
[the Widget Manager](https://support.brilliantdirectories.com/support/solutions/articles/12000025507),
[API keys and their permissions](https://support.brilliantdirectories.com/support/solutions/articles/12000088768),
[the API](https://support.brilliantdirectories.com/support/solutions/articles/12000108046) and
[its posts](https://support.brilliantdirectories.com/support/solutions/articles/12000093239).

## Settings

At the top of the widget, in **Toolbox**, **Widget Manager**:

| Setting | What to write |
| --- | --- |
| `key` | Your key. Only a request whose address ends in `?key=` and this value is answered. |
| `secret` | Your signing secret. Every request must carry GrowGanic's signature made with it, at most 5 minutes old. |
| `api_key` | The API key from step 1. |
| `site` | Your site's address as its pages are served, for example `https://www.example.com`. Empty: the address the page is opened at. |
| `post_type` | The ID of the post type the articles become. Empty: your Website Blog Article post type. |
| `author` | The member ID of the articles' author. Empty: the author of your newest post of that post type, which on most sites is the **Admin - Blog Author** member every site comes with. |

Until `key`, `secret` and `api_key` are filled in, the widget refuses every request. If you change
`key` or `secret`, paste the new values into GrowGanic as well.

## What each article becomes

- A post of the post type, by the author, published at once, at the address Brilliant Directories
  gives every post: the post type's folder and the title, for example
  `/blog/how-to-plan-a-small-vegetable-garden`. The widget tells GrowGanic that address.
- Its title, and its body as HTML (headings, lists, tables, quotes, links). The article's search
  title and description become the post's **Meta Title** and **Meta Description**, and its tags
  become **Post Tags** and **Meta Keywords** (lower case, within the 100 characters the site keeps).
- The cover is handed to your site as the post's image, and your site copies it into its own
  storage itself (its automatic image import, which can take a few minutes). Once the copy is
  there, the next update tells GrowGanic so, and the cover is not sent again.
- Text in an article that your site would read as its own codes (a `[widget=...]` shortcode, a
  `%%%...%%%` token) stays text.

An update changes the same post: title, body, Meta fields, tags and cover. Its address stays (your
site keeps a post's address when its title changes). A draft is saved unpublished and answered as a
draft with no address until it is published. A removal deletes the post; the API has no bin, so it
is gone for good, and GrowGanic can send the article again.

Only posts the widget made are ever changed or removed. It records each one by GrowGanic's own id
for the article, in the post's own **User Metadata** (key `growganic_article_id`). The same article
sent twice keeps one post, and an article whose post you deleted in the admin is saved as a new
post at its next update.

## When Connect and test does not pass

| GrowGanic shows | What to check |
| --- | --- |
| A page of your site, or "not found" | The page's **Page Type** is **Custom Widget as Web Page**, and its address is the one in the Endpoint URL. |
| 401 | `key` is the value at the end of the Endpoint URL, and `secret` is the Signing secret in GrowGanic. |
| 503 | `key`, `secret` and `api_key` are filled in at the top of the widget. |
| 409 naming a permission | The answer names it: turn it on in the key's **Permissions** and click **Save**. |
| 409 naming `api_key` | Your site does not know the API key: make a new one (step 1) and paste it. |
| 409 naming `post_type` or `author` | Write the post type's ID or the author's member ID in that setting. |
| 409 saying your address moves to another | Write the address it names in `site`, and use it in the Endpoint URL too. |
| 502 naming your address, or 422 saying the address may not be this site | `site` is your site's address exactly as its pages are served. |

## Security

- The key in the address and the signing secret are compared in constant time.
- The signature is HMAC-SHA256 of `<timestamp>.<raw body>`, sent as
  `X-GrowGanic-Signature: t=<timestamp>,v1=<hex>`; a request older than 5 minutes is refused.
  The root [README](../README.md#verify-the-signature) explains the format.
- Requests larger than 4 MB are refused. Only `POST` is accepted; a browser that opens the page gets
  one line of JSON, never the settings.
- The API key stays in the widget, which only your site's administrators can see; GrowGanic never
  receives it. The widget uses it only after a request's signature checks out, and only to call
  your own site's address. Give it only the three permissions in step 1.
- The widget writes no file, and every name it uses starts with `gg_`, so nothing of the page around
  it is touched.

## For agencies: a widget made for one site

If you install it for a client, you can make the widget with that site's key, signing secret and
address already filled in, so your client only pastes it:

```bash
node brilliant-directories/make-for-site.mjs www.example.com for-site --post-type 14 --author 7
#   BD_API_KEY=<the site's API key> fills in api_key too; --page names another page address
```

The key and secret are kept in a private record on your machine (`~/.growganic/receivers/`, or the
folder named by `GROWGANIC_RECEIVERS_DIR`), readable only by you, and never printed. The site's API
key goes into the widget only, never into the record. Running it again for the same host makes the
same widget.

## Tests

The tests run the widget the way a page of the type Custom Widget as Web Page runs it
([`test/bd-page.php`](test/bd-page.php): the widget's output alone, its backslashes dropped and
declarations refused as the widget editor does), behind PHP's own web server, against a stand-in for
your site's API and post pages ([`test/bd-api.mjs`](test/bd-api.mjs), answering as Brilliant
Directories documents its API). They send it GrowGanic's own requests (built and signed as GrowGanic
builds them, see [`fixtures/requests.mjs`](../fixtures/requests.mjs)) and check every answer and
every post: the refusals, the connection test, a publish, the same publish again, an update, the
cover, a second article with the same title, a draft, a removal, a post the widget did not make, a
post deleted in the admin, each missing permission, a busy, unreachable or moved site, and the
widget's own text (no backslash, no declaration, no name outside `gg_`).

```bash
node brilliant-directories/test/run.mjs     # needs PHP 7.4 or newer (with curl) and Node.js 22 or newer
```

A stand-in is not your site: it is only as faithful as Brilliant Directories' documents. Connect
and test on your own site is the real check.

## Licence

GPL-2.0-or-later. See [LICENSE](../LICENSE).

Questions: hey@growganic.io
