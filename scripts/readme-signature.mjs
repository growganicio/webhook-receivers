// Runs the PHP and Node.js snippets under "Verify the signature" in README.md against requests signed
// the way GrowGanic signs them (fixtures/requests.mjs), so the README never shows code that does not
// work.
//   node scripts/readme-signature.mjs
//
// Copyright (C) 2026 CERION SRLS. GPL-2.0-or-later, see LICENSE.

import { execFileSync } from "node:child_process";
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { dirname, join } from "node:path";
import { fileURLToPath, pathToFileURL } from "node:url";
import { checker, publishPayload, sampleArticle, sign } from "../fixtures/requests.mjs";
import { PHP, havePhp } from "../tools/php.mjs";

const root = join(dirname(fileURLToPath(import.meta.url)), "..");
const readme = readFileSync(join(root, "README.md"), "utf8");
const section = readme.split(/^## Verify the signature$/m)[1]?.split(/^## /m)[0] ?? "";
const block = (lang) => section.match(new RegExp("```" + lang + "\\r?\\n([\\s\\S]*?)```"))?.[1] ?? "";
const phpCode = block("php");
const jsCode = block("js");

const check = checker();
check("the README has a PHP snippet", phpCode.includes("function growganic_verified"));
check("the README has a Node.js snippet", jsCode.includes("export function growganicVerified"));

const SECRET = "readme-secret-0123456789abcdef";
const body = JSON.stringify(publishPayload("0b6f1c1e-5d1a-4c55-9a52-3f2d8c1e7a10", sampleArticle({ title: "Café garden, à la carte" })));
const now = Math.floor(Date.now() / 1000);
const good = sign(SECRET, body, now);
const cases = [
  ["a request GrowGanic signed", body, good, SECRET, true],
  ["one signed 4 minutes ago", body, sign(SECRET, body, now - 240), SECRET, true],
  ["the header with spaces around it", body, ` ${good} `, SECRET, true],
  ["a body changed after signing", body.replace("garden", "gardem"), good, SECRET, false],
  ["another signing secret", body, good, "another-secret-0123456789", false],
  ["one signed 6 minutes ago", body, sign(SECRET, body, now - 360), SECRET, false],
  ["one dated 6 minutes ahead", body, sign(SECRET, body, now + 360), SECRET, false],
  ["the timestamp changed", body, good.replace(`t=${now}`, `t=${now - 1}`), SECRET, false],
  ["no header", body, "", SECRET, false],
  ["a header in another form", body, `v1=${good.split("v1=")[1]}`, SECRET, false],
  ["an empty secret", body, sign("", body, now), "", false],
];

const work = mkdtempSync(join(tmpdir(), "gg-readme-"));
try {
  // Node.js
  const jsFile = join(work, "verify.mjs");
  writeFileSync(jsFile, jsCode);
  const { growganicVerified } = await import(pathToFileURL(jsFile).href);
  for (const [label, raw, header, secret, want] of cases) {
    check(`Node.js: ${label}`, growganicVerified(Buffer.from(raw, "utf8"), header, secret) === want);
  }

  // PHP
  if (havePhp()) {
    const casesFile = join(work, "cases.json");
    writeFileSync(casesFile, JSON.stringify(cases.map(([, raw, header, secret]) => ({ raw, header, secret }))));
    const phpFile = join(work, "verify.php");
    writeFileSync(
      phpFile,
      `<?php\n${phpCode}\n$cases = json_decode(file_get_contents($argv[1]), true);\nforeach ($cases as $c) {\n    echo growganic_verified($c['raw'], $c['header'], $c['secret']) ? "1" : "0";\n}\n`,
    );
    const answers = execFileSync(PHP, [phpFile, casesFile], { encoding: "utf8" }).trim();
    cases.forEach(([label, , , , want], i) => check(`PHP: ${label}`, answers[i] === (want ? "1" : "0"), answers));
  } else {
    console.log("PHP was not found: the PHP snippet was not run (set PHP_BIN).");
  }
} finally {
  rmSync(work, { recursive: true, force: true });
}
process.exitCode = check.summary() ? 1 : 0;
