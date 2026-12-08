// Types for file-store.mjs. Copy this file beside it in a TypeScript project.
import type { SaveInput, SaveResult } from "./growganic-receiver.mjs";

export interface StoredArticle {
  articleId: string;
  title: string;
  slug: string;
  html: string;
  excerpt: string;
  metaTitle: string;
  metaDescription: string;
  schemaMarkup: unknown;
  tags: string[];
  featuredImageUrl: string;
  status: "published" | "draft";
  publishedAt: string;
  updatedAt: string;
}

export declare function cleanSlug(text: string): string;

export declare function fileStore(options: { dir: string; publicUrl: (slug: string) => string }): {
  save: (input: SaveInput) => Promise<SaveResult>;
  remove: (input: { externalId: string }) => Promise<boolean>;
  list: (includeDrafts?: boolean) => StoredArticle[];
  read: (slug: string) => StoredArticle | null;
};
