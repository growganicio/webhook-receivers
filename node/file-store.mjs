// An example store for growganic-receiver.mjs: each article is written as one JSON file in a
// folder you choose, which your site then reads to render its blog. Suits a self-hosted Node or
// Next.js site, or a static site built from a content folder. On a serverless host whose disk is
// read-only, write your own save and remove instead (a database row, a CMS entry): the receiver
// only needs the two functions.
//
//   const store = fileStore({ dir: "content/growganic", publicUrl: (slug) => `https://example.com/blog/${slug}` });
//   createReceiver({ secret, save: store.save, remove: store.remove });
//
// Each file, <dir>/<slug>.json, holds: articleId, title, slug, html, excerpt, metaTitle,
// metaDescription, schemaMarkup, tags, featuredImageUrl, status ("published" or "draft"),
// publishedAt, updatedAt.
//
// Copyright (C) 2026 CERION SRLS. GPL-2.0-or-later, see LICENSE.

import { existsSync, mkdirSync, readFileSync, renameSync, rmSync, writeFileSync } from "node:fs";
import { join } from "node:path";

/** Lower-case letters, digits and dashes, at most 120 characters. */
export function cleanSlug(text) {
  return String(text ?? "")
    .normalize("NFKD")
    .replace(/[\u0300-\u036f]/g, "")
    .toLowerCase()
    .replace(/[^a-z0-9]+/g, "-")
    .replace(/^-+|-+$/g, "")
    .slice(0, 120)
    .replace(/-+$/g, "");
}

/** GrowGanic article ids are UUIDs: letters, digits and dashes only. */
function cleanId(id) {
  return String(id ?? "").replace(/[^A-Za-z0-9-]/g, "").slice(0, 80);
}

export function fileStore({ dir, publicUrl }) {
  if (!dir) throw new TypeError("fileStore needs a dir");
  if (typeof publicUrl !== "function") throw new TypeError("fileStore needs publicUrl(slug)");
  const indexPath = join(dir, "index.json");

  // { articleId: slug }, with no prototype, so no id can reach an object's built-in keys.
  const readIndex = () => Object.assign(Object.create(null), existsSync(indexPath) ? JSON.parse(readFileSync(indexPath, "utf8")) : {});
  const writeJson = (path, data) => {
    mkdirSync(dir, { recursive: true });
    const temp = `${path}.${process.pid}.tmp`;
    writeFileSync(temp, JSON.stringify(data, null, 2));
    renameSync(temp, path);
  };

  /** Every stored article, newest first. Pass true to include drafts. */
  function list(includeDrafts = false) {
    const index = readIndex();
    return Object.values(index)
      .map((slug) => read(slug))
      .filter((a) => a && (includeDrafts || a.status === "published"))
      .sort((a, b) => String(b.publishedAt).localeCompare(String(a.publishedAt)));
  }

  /** One stored article by its slug, or null. */
  function read(slug) {
    const path = join(dir, `${cleanSlug(slug)}.json`);
    return existsSync(path) ? JSON.parse(readFileSync(path, "utf8")) : null;
  }

  async function save({ articleId: rawId, article }) {
    const articleId = cleanId(rawId);
    if (!articleId) throw new Error("the article has no usable id");
    const index = readIndex();
    const old = index[articleId] ? read(index[articleId]) : null;
    // An article already here keeps its address, so a link to it never breaks.
    let slug = old?.slug ?? (cleanSlug(article.slug || article.title) || `article-${articleId.slice(0, 8)}`);
    if (!old) {
      // "index" is the name of this store's own index file, never an article's.
      const taken = new Set([...Object.values(index), "index"]);
      for (let n = 2; taken.has(slug); n += 1) slug = `${cleanSlug(article.slug || article.title)}-${n}`;
    }
    const now = new Date().toISOString();
    const status = article.status === "draft" ? "draft" : "published";
    const record = {
      articleId,
      title: article.title,
      slug,
      html: article.contentHtml,
      excerpt: article.excerpt ?? "",
      metaTitle: article.metaTitle ?? "",
      metaDescription: article.metaDescription ?? "",
      schemaMarkup: article.schemaMarkup ?? null,
      tags: Array.isArray(article.tags) ? article.tags : [],
      featuredImageUrl: article.featuredImageUrl ?? "",
      status,
      publishedAt: old?.publishedAt || (status === "published" ? now : ""),
      updatedAt: now,
    };
    writeJson(join(dir, `${slug}.json`), record);
    index[articleId] = slug;
    writeJson(indexPath, index);
    return { externalId: articleId, url: status === "published" ? publicUrl(slug) : "", status };
  }

  async function remove({ externalId: rawId }) {
    const externalId = cleanId(rawId);
    const index = readIndex();
    const slug = externalId ? index[externalId] : undefined;
    if (!slug) return false;
    rmSync(join(dir, `${slug}.json`), { force: true });
    delete index[externalId];
    writeJson(indexPath, index);
    return true;
  }

  return { save, remove, list, read };
}
