// Types for growganic-receiver.mjs. Copy this file beside it in a TypeScript project.

export declare const MAX_AGE_SECONDS: number;
export declare const MAX_BODY_BYTES: number;

/** The article inside a publish or update request. */
export interface GrowGanicArticle {
  title: string;
  /** The article as Markdown. */
  content?: string;
  /** The article as HTML, ready to render. */
  contentHtml: string;
  excerpt?: string;
  metaTitle?: string;
  metaDescription?: string;
  /** JSON-LD structured data for the article. */
  schemaMarkup?: unknown;
  slug?: string;
  tags?: string[];
  /** The cover image's address. Download it if you want your own copy. */
  featuredImageUrl?: string;
  status?: "publish" | "draft";
}

export interface SaveInput {
  event: "article.publish" | "article.update";
  /** GrowGanic's id for the article: your idempotency key. */
  articleId: string;
  /** The id you returned the first time (on updates), or null. */
  externalId: string | null;
  article: GrowGanicArticle;
  /** X-GrowGanic-Delivery-Id. */
  deliveryId: string | null;
}

export interface SaveResult {
  /** Your id for the article. GrowGanic sends it back on every update and delete. */
  externalId?: string;
  /** The article's public address on your site. */
  url?: string;
  /** "draft" when your site keeps the article unpublished. */
  status?: "published" | "draft";
  /** true, with featuredImageUrl equal to the one sent, when your copy carries that cover. */
  featuredImageUpdated?: boolean;
  featuredImageUrl?: string;
}

export type VerifyResult =
  | { ok: true; timestamp: number }
  | { ok: false; reason: "no-secret" | "missing" | "malformed" | "stale" | "mismatch" };

export declare function verifySignature(
  rawBody: Uint8Array | string,
  header: string | null | undefined,
  secret: string,
  options?: { maxAgeSeconds?: number; now?: number },
): VerifyResult;

export interface ReceiverRequest {
  method?: string;
  rawBody: Uint8Array | string;
  headers: Headers | Record<string, string | string[] | undefined>;
}

export interface ReceiverResponse {
  status: number;
  body: Record<string, unknown>;
}

export type Receiver = (request: ReceiverRequest) => Promise<ReceiverResponse>;

export declare function createReceiver(options: {
  secret: string;
  save: (input: SaveInput) => Promise<SaveResult | void> | SaveResult | void;
  remove?: (input: { externalId: string }) => Promise<unknown> | unknown;
  maxAgeSeconds?: number;
  maxBodyBytes?: number;
}): Receiver;

export declare function toFetchHandler(handle: Receiver): (request: Request) => Promise<Response>;

export declare function toNodeHandler(
  handle: Receiver,
  options?: { maxBodyBytes?: number },
): (req: import("node:http").IncomingMessage & { body?: unknown }, res: import("node:http").ServerResponse) => Promise<void>;
