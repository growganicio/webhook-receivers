// Runs every test in the repository, one folder after another, and prints one line per folder.
//   node scripts/test-all.mjs                 everything that can run here
//   node scripts/test-all.mjs xenforo php     only these folders
//   node scripts/test-all.mjs --mutate        also break each XenForo guard in turn (slower)
//
// The PHP folders need PHP 7.4 or newer (PHP_BIN picks another one) and are skipped when there is
// none. The Joomla tests need a running Joomla site with the plugin installed, a test copy, never a
// live site: set JOOMLA_SITE=<its address>, GROWGANIC_KEY and GROWGANIC_SECRET (add
// JOOMLA_REVIEW=1 when the plugin keeps articles unpublished for review).
//
// Copyright (C) 2026 CERION SRLS. GPL-2.0-or-later, see LICENSE.

import { spawnSync } from "node:child_process";
import { mkdtempSync, rmSync, statSync } from "node:fs";
import { tmpdir } from "node:os";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { PHP, havePhp, phpArgs } from "../tools/php.mjs";

const root = join(dirname(fileURLToPath(import.meta.url)), "..");
const asked = process.argv.slice(2).filter((a) => !a.startsWith("--"));
const mutate = process.argv.includes("--mutate");
const php = havePhp();
const node = process.execPath;
const work = mkdtempSync(join(tmpdir(), "gg-test-all-"));

const suites = [
  { folder: "readme", steps: [["the signature snippets in README.md", node, ["scripts/readme-signature.mjs"]]] },
  { folder: "node", steps: [["the receiver, the example server and the Next.js route", node, ["--test", "node/test/receiver.test.mjs"]]] },
  { folder: "php", needsPhp: true, steps: [["growganic.php in a sample site, three forms of address", node, ["php/test/run.mjs"]]] },
  { folder: "brilliant-directories", needsPhp: true, steps: [["the widget on a stand-in page and API", node, ["brilliant-directories/test/run.mjs"]]] },
  {
    folder: "magento2",
    needsPhp: true,
    steps: [
      ["the module on the stand-in", PHP, () => [...phpArgs(["mbstring", "curl", "openssl", "fileinfo"]), "magento2/test/run.php"]],
      ["the module over HTTP", node, ["magento2/test/http.mjs"]],
    ],
  },
  {
    folder: "xenforo",
    needsPhp: true,
    steps: [
      ["the add-on on the stand-in", node, ["xenforo/test/run.mjs"]],
      ...(mutate ? [["each guard broken in turn", node, ["xenforo/test/mutate.mjs"]]] : []),
    ],
  },
  {
    folder: "joomla",
    skip: process.env.JOOMLA_SITE ? "" : "set JOOMLA_SITE, GROWGANIC_KEY and GROWGANIC_SECRET to test a Joomla site",
    steps: [["the plugin on " + (process.env.JOOMLA_SITE ?? ""), node, ["joomla/test/send.mjs", process.env.JOOMLA_SITE ?? "", ...(process.env.JOOMLA_REVIEW === "1" ? ["--review"] : [])]]],
  },
  {
    folder: "build",
    steps: ["joomla", "magento2", "xenforo"].map((p) => [`the ${p} package`, node, [`${p}/build.mjs`, "--out", join(work, `growganic-${p}.zip`)], join(work, `growganic-${p}.zip`)]),
  },
];

const results = [];
for (const suite of suites) {
  if (asked.length && !asked.includes(suite.folder)) continue;
  const why = suite.skip || (suite.needsPhp && !php ? "PHP was not found (set PHP_BIN)" : "");
  if (why) {
    results.push([suite.folder, "skipped", why]);
    continue;
  }
  for (const [label, cmd, args, writes] of suite.steps) {
    console.log(`\n=== ${suite.folder}: ${label}`);
    const started = Date.now();
    const run = spawnSync(cmd, typeof args === "function" ? args() : args, { cwd: root, stdio: "inherit", env: process.env });
    const seconds = ((Date.now() - started) / 1000).toFixed(1);
    const ok = run.status === 0 && (!writes || (statSync(writes, { throwIfNoEntry: false })?.size ?? 0) > 0);
    results.push([suite.folder, ok ? "passed" : "FAILED", `${label} (${seconds} s)`]);
  }
}
rmSync(work, { recursive: true, force: true });

console.log("\nSummary");
const width = Math.max(...results.map(([folder]) => folder.length));
for (const [folder, state, label] of results) console.log(`  ${state.padEnd(7)} ${folder.padEnd(width)} ${label}`);
const failed = results.filter(([, state]) => state === "FAILED").length;
console.log(failed ? `\n${failed} step(s) FAILED` : "\nevery step that ran passed");
process.exit(failed ? 1 : 0);
