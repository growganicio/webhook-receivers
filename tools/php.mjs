// Finds PHP for the tests and the arguments that load the extensions a test needs when the local
// php.ini does not load them already. PHP_BIN picks another PHP; PHP_CAINFO names a CA bundle for
// a PHP that has none (common on Windows), so a test can download a cover image over https.
import { execFileSync } from "node:child_process";

export const PHP = process.env.PHP_BIN || "php";

let loaded = null;

function loadedExtensions() {
  if (loaded) return loaded;
  try {
    loaded = new Set(execFileSync(PHP, ["-m"], { encoding: "utf8" }).split(/\r?\n/).map((l) => l.trim().toLowerCase()).filter(Boolean));
  } catch {
    throw new Error(`PHP was not found (tried "${PHP}"). Install PHP 7.4 or newer, or set PHP_BIN.`);
  }
  return loaded;
}

/** `-d` arguments for the named extensions this PHP has but does not load, and for a CA bundle. */
export function phpArgs(extensions = []) {
  const have = loadedExtensions();
  const args = [];
  for (const ext of extensions) if (!have.has(ext)) args.push("-d", `extension=${ext}`);
  if (process.env.PHP_CAINFO) args.push("-d", `curl.cainfo=${process.env.PHP_CAINFO}`, "-d", `openssl.cafile=${process.env.PHP_CAINFO}`);
  return args;
}

/** True when PHP can be run at all. */
export function havePhp() {
  try {
    loadedExtensions();
    return true;
  } catch {
    return false;
  }
}
