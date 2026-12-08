// The private record a per-site package is made from: the site's host, its key and its signing
// secret. Used by every make-for-site.mjs here, for an agency or developer who prepares a package
// for a client so the client copies nothing. The record stays on the machine that made it, readable
// by its owner only; the key and the secret are never printed.
//
// Where records are kept: $GROWGANIC_RECEIVERS_DIR, else ~/.growganic/receivers/<domain>.json.
import { randomBytes } from "node:crypto";
import { chmodSync, existsSync, mkdirSync, readFileSync, writeFileSync } from "node:fs";
import { homedir } from "node:os";
import { join } from "node:path";

export const HOST_PATTERN = /^[a-z0-9.-]+\.[a-z]{2,}$/;

export function recordsDir() {
  return process.env.GROWGANIC_RECEIVERS_DIR || join(homedir(), ".growganic", "receivers");
}

/** A new random key or secret: 40 hex characters. */
export function newToken() {
  return randomBytes(20).toString("hex");
}

/**
 * The record for this host, made the first time and kept for good after that: a second run makes
 * the same package again, so a file already handed to the site stays valid.
 */
export function siteRecord(platform, host, fields = {}) {
  if (!HOST_PATTERN.test(host ?? "")) throw new Error("the site's host, exactly as its pages are served (for example www.example.com)");
  const domain = host.replace(/^www\./, "");
  const dir = recordsDir();
  mkdirSync(dir, { recursive: true });
  const path = join(dir, `${domain}.json`);
  const record = existsSync(path)
    ? JSON.parse(readFileSync(path, "utf8"))
    : { platform, host, domain, key: newToken(), secret: newToken(), madeAt: new Date().toISOString() };
  if (record.platform !== platform) throw new Error(`${path} was made for ${record.platform}, not for ${platform}`);
  Object.assign(record, fields);
  writeFileSync(path, JSON.stringify(record, null, 2), { mode: 0o600 });
  try {
    chmodSync(path, 0o600);
  } catch {
    // Windows keeps its own permissions
  }
  return { record, path };
}
