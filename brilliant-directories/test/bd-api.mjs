// A stand-in for a Brilliant Directories site, for the tests: its API (v2) for the resources the
// widget uses, and its public post pages. It answers as BD documents its API:
//   https://support.brilliantdirectories.com/support/solutions/articles/12000108046 (Getting Started)
//   https://support.brilliantdirectories.com/support/solutions/articles/12000108050 (Single Image Posts)
//   https://support.brilliantdirectories.com/support/solutions/articles/12000093239 (Member Posts API)
//   https://support.brilliantdirectories.com/support/solutions/articles/12000108063 (User Metadata)
// and as BD's own OpenAPI description of it says (github.com/brilliantdirectories/brilliant-directories-mcp):
//   - the key in X-Api-Key, else 401; an endpoint the key may not use, 403; over the limit, 429;
//   - POST, PUT and DELETE bodies are form fields (application/x-www-form-urlencoded);
//   - every answer is {status, message}; a list adds total; a record that is not there is a 400
//     with total 0, and an empty list is either an empty success or that same error (emptyList);
//   - a new post's address (post_filename) is the post type's folder and its title, and it stays
//     when the title changes; empty fields in an update are ignored;
//   - a cover sent as post_image with auto_image_import=1 is copied into the site's storage
//     minutes later (importImages() stands for that moment);
//   - users_meta keeps key and value pairs for any row (database, database_id);
//   - and, for the test that the widget checks every row it gets back itself, a filter the API drops
//     silently (ignoreFilters).
// Nothing here is BD's code: it is only as faithful as BD's documents are.
//
// Copyright (C) 2026 CERION SRLS. GPL-2.0-or-later, see LICENSE.

import { randomBytes } from "node:crypto";
import { createServer } from "node:http";

export const ALL_PERMISSIONS = { data_posts: "GET,POST,PUT,DELETE", data_categories: "GET", users_meta: "GET,POST,PUT,DELETE" };

/** A directory with a blog: its post types, one blog article and one member article of its own. */
export function seedSite({ blog = true, posts = true } = {}) {
  const categories = [
    { data_id: "3", data_type: "20", data_name: "Community Article", system_name: "community_article", form_name: "member_article_fields", data_filename: "articles", data_active: "1" },
    { data_id: "10", data_type: "4", data_name: "Photo Album", system_name: "photo_album", form_name: "photo_album_fields", data_filename: "albums", data_active: "1" },
    { data_id: "20", data_type: "20", data_name: "Eye Care News", system_name: "eye_care_news", form_name: "news_fields", data_filename: "news", data_active: "1" },
    { data_id: "21", data_type: "20", data_name: 'Artículos "Visión"', system_name: "articulos", form_name: "articulos_fields", data_filename: "artículos", data_active: "1" },
  ];
  if (blog) categories.unshift({ data_id: "14", data_type: "20", data_name: "Website Blog Article", system_name: "website_blog_article", form_name: "blog_article_fields", data_filename: "blog", data_active: "1" });
  const own = {
    5: { post_id: "5", user_id: "7", data_id: "14", data_type: "20", post_title: "Choosing Frames for a Round Face", post_filename: "blog/choosing-frames-for-a-round-face", post_status: "1", post_content: "<p>The owner's own article.</p>", post_image: "frames-5.jpg", original_image_url: "" },
    6: { post_id: "6", user_id: "12", data_id: "3", data_type: "20", post_title: "My First Year as an Optometrist", post_filename: "articles/my-first-year-as-an-optometrist", post_status: "1", post_content: "<p>A member's article.</p>", post_image: "", original_image_url: "" },
  };
  return { categories, posts: posts ? own : {}, meta: {}, nextPost: 300, nextMeta: 9000 };
}

const slugify = (s) =>
  String(s)
    .toLowerCase()
    .normalize("NFKD")
    .replace(/[^\x00-\x7f]+/g, "")
    .replace(/[^a-z0-9]+/g, "-")
    .replace(/^-+|-+$/g, "") || "post";

/** Form fields or a query string, with PHP's brackets: a[]=1&a[]=2 and a[0]=1&a[1]=2 are arrays. */
function parseFields(text) {
  const out = {};
  for (const [rawKey, value] of new URLSearchParams(text)) {
    const m = /^([^[\]]+)\[(\d*)\]$/.exec(rawKey);
    if (m) {
      if (!Array.isArray(out[m[1]])) out[m[1]] = [];
      if (m[2] === "") out[m[1]].push(value);
      else out[m[1]][Number(m[2])] = value;
    } else {
      out[rawKey] = value;
    }
  }
  return out;
}

/** The rows that match the filters; a property named in `ignored` is dropped from the filter silently. */
function filterRows(rows, q, ignored = []) {
  const props = [].concat(q.property ?? []);
  const values = [].concat(q.property_value ?? []);
  const ops = [].concat(q.property_operator ?? []);
  if (props.length !== values.length) return null;
  let out = rows.filter((r) =>
    props.every((p, i) => {
      const op = String(ops[i] ?? ops[0] ?? "eq").toLowerCase();
      if (ignored.includes(p)) return true;
      if (r[p] === undefined) return false;
      if (op === "eq" || op === "=") return String(r[p]).toLowerCase() === String(values[i]).toLowerCase();
      return false;
    }),
  );
  if (q.order_column) {
    const col = q.order_column;
    const dir = String(q.order_type ?? "asc").toLowerCase() === "desc" ? -1 : 1;
    out = [...out].sort((a, b) => {
      const x = Number(a[col]);
      const y = Number(b[col]);
      return (Number.isFinite(x) && Number.isFinite(y) ? x - y : String(a[col]).localeCompare(String(b[col]))) * dir;
    });
  }
  return out.slice(0, Math.min(100, Number(q.limit ?? 25) || 25));
}

export async function startBdApi({ apiKey, permissions = ALL_PERMISSIONS, emptyList = "success", leanCreate = false, ignoreFilters = [], site = seedSite() } = {}) {
  const state = { ...site, calls: [], options: { apiKey, permissions, emptyList, leanCreate, ignoreFilters, busy: false } };
  const pending = new Set();
  const visible = (p) => ({ ...p });

  const handle = (req, body) => {
    const url = new URL(req.url, "http://bd.test");
    const parts = url.pathname.split("/").filter(Boolean);
    if (parts[0] !== "api") {
      const post = Object.values(state.posts).find((p) => p.post_filename === parts.map(decodeURIComponent).join("/"));
      if (req.method === "GET" && post && post.post_status === "1") {
        return [200, `<!doctype html><html><head><title>${post.post_meta_title ?? post.post_title}</title></head><body><h1>${post.post_title}</h1>${post.post_content}</body></html>`, "text/html"];
      }
      return [404, "<!doctype html><html><body>Page not found</body></html>", "text/html"];
    }
    const fields = req.method === "GET" ? parseFields(url.search.slice(1)) : /x-www-form-urlencoded/.test(req.headers["content-type"] ?? "") ? parseFields(body) : {};
    state.calls.push({ method: req.method, path: url.pathname, fields });
    const o = state.options;
    if (req.headers["x-api-key"] !== o.apiKey) return [401, { status: "error", message: "API Key is invalid" }];
    if (o.busy) return [429, { status: "error", message: "Too many API requests per minute" }];
    const [, version, resource, action, id] = parts;
    if (version !== "v2" || !resource) return [404, { status: "error", message: "Endpoint not found" }];
    const methods = String(o.permissions[resource] ?? "").split(",");
    if (!methods.includes(req.method)) return [403, { status: "error", message: "API Key does not have permission to access this endpoint." }];

    const empty = () => (o.emptyList === "error400" ? [400, { status: "error", message: "No records found", total: 0 }] : [200, { status: "success", total: 0, current_page: 1, total_pages: 0, message: [] }]);
    const list = (rows) => {
      const found = filterRows(rows, fields, o.ignoreFilters);
      if (found === null) return [400, { status: "error", message: "Invalid filter parameters" }];
      return found.length ? [200, { status: "success", total: found.length, current_page: 1, total_pages: 1, message: found.map(visible) }] : empty();
    };
    const one = (row) => (row ? [200, { status: "success", total: 1, message: [visible(row)] }] : [400, { status: "error", message: "Record not found", total: 0 }]);
    const wants = (method) => req.method === method || [405, { status: "error", message: "Method not allowed" }];
    const missing = (names) => names.find((n) => fields[n] === undefined || fields[n] === "");

    if (resource === "data_categories" && action === "get") {
      const ok = wants("GET");
      if (ok !== true) return ok;
      return id ? one(state.categories.find((c) => c.data_id === id)) : list(state.categories);
    }

    if (resource === "data_posts") {
      if (action === "get") {
        const ok = wants("GET");
        if (ok !== true) return ok;
        return id ? one(state.posts[id]) : list(Object.values(state.posts));
      }
      if (action === "create") {
        const ok = wants("POST");
        if (ok !== true) return ok;
        const lack = missing(["user_id", "data_id", "data_type"]);
        if (lack) return [400, { status: "error", message: `${lack} is required` }];
        const type = state.categories.find((c) => c.data_id === fields.data_id);
        if (!type) return [400, { status: "error", message: "Invalid data_id" }];
        const postId = String(state.nextPost++);
        let filename = `${type.data_filename}/${slugify(fields.post_title ?? "")}`;
        if (Object.values(state.posts).some((p) => p.post_filename === filename)) filename = `${filename}-${postId}`;
        const { auto_image_import: autoImport, ...rest } = fields;
        const post = { post_status: "1", post_image: "", ...rest, post_id: postId, post_filename: filename, post_token: randomBytes(6).toString("hex"), post_live_date: "2026-12-08T10:00:00+02:00", original_image_url: rest.post_image ?? "", image_imported: "0" };
        state.posts[postId] = post;
        if (autoImport === "1" && /^https?:\/\//.test(post.post_image)) pending.add(postId);
        return [200, { status: "success", message: o.leanCreate ? { post_id: Number(postId), post_token: post.post_token } : visible(post) }];
      }
      if (action === "update") {
        const ok = wants("PUT");
        if (ok !== true) return ok;
        const post = state.posts[fields.post_id];
        if (!fields.post_id || !post) return [400, { status: "error", message: "Record not found", total: 0 }];
        const { auto_image_import: autoImport, post_id: _id, ...rest } = fields;
        for (const [k, v] of Object.entries(rest)) if (v !== "") post[k] = v;
        if (rest.post_image) {
          post.original_image_url = rest.post_image;
          if (autoImport === "1") pending.add(post.post_id);
        }
        return [200, { status: "success", message: visible(post) }];
      }
      if (action === "delete") {
        const ok = wants("DELETE");
        if (ok !== true) return ok;
        if (!fields.post_id || !state.posts[fields.post_id]) return [400, { status: "error", message: "Record not found", total: 0 }];
        delete state.posts[fields.post_id];
        pending.delete(fields.post_id);
        return [200, { status: "success", message: "record was deleted" }];
      }
    }

    if (resource === "users_meta") {
      if (action === "get") {
        const ok = wants("GET");
        if (ok !== true) return ok;
        return id ? one(state.meta[id]) : list(Object.values(state.meta));
      }
      if (action === "create") {
        const ok = wants("POST");
        if (ok !== true) return ok;
        const lack = missing(["database", "database_id", "key", "value"]);
        if (lack) return [400, { status: "error", message: `${lack} is required` }];
        const metaId = String(state.nextMeta++);
        state.meta[metaId] = { meta_id: metaId, database: fields.database, database_id: fields.database_id, key: fields.key, value: fields.value, date_added: "20261208100000" };
        return [200, { status: "success", message: { ...state.meta[metaId] } }];
      }
      if (action === "delete") {
        const ok = wants("DELETE");
        if (ok !== true) return ok;
        const row = state.meta[fields.meta_id];
        if (!row || row.database !== fields.database || row.database_id !== fields.database_id) return [400, { status: "error", message: "Record not found", total: 0 }];
        delete state.meta[fields.meta_id];
        return [200, { status: "success", message: "record was deleted" }];
      }
    }
    return [404, { status: "error", message: "Endpoint not found" }];
  };

  const server = createServer((req, res) => {
    let body = "";
    req.setEncoding("utf8");
    req.on("data", (d) => (body += d));
    req.on("end", () => {
      const [status, answer, type = "application/json"] = handle(req, body);
      res.writeHead(status, { "Content-Type": type === "application/json" ? "application/json; charset=utf-8" : `${type}; charset=utf-8` });
      res.end(typeof answer === "string" ? answer : JSON.stringify(answer));
    });
  });
  await new Promise((resolve) => server.listen(0, "127.0.0.1", resolve));

  return {
    url: `http://127.0.0.1:${server.address().port}`,
    state,
    /** BD's copy of the covers sent with auto_image_import=1, a few minutes later. */
    importImages() {
      for (const id of pending) {
        const post = state.posts[id];
        if (post) {
          post.post_image = `${post.post_filename.split("/").pop()}-${id}.jpg`;
          post.image_imported = "1";
        }
      }
      pending.clear();
    },
    close: () =>
      new Promise((resolve) => {
        server.closeAllConnections();
        server.close(resolve);
      }),
  };
}
