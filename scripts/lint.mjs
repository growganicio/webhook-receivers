// Checks every file in the repository the way its own platform would read it:
//   .php        php -l
//   .mjs .js    node --check
//   .ts .mts    the types stripped as Node strips them, then node --check
//   .json       parsed
//   .xml        parsed by PHP's XML reader (the one Joomla, Magento and XenForo use)
//   .ini        parsed as Joomla parses its language files, every value quoted
// and that no text file holds an en or em dash.
//   node scripts/lint.mjs
//
// Copyright (C) 2026 CERION SRLS. GPL-2.0-or-later, see LICENSE.

import { execFileSync } from "node:child_process";
import { mkdtempSync, readFileSync, readdirSync, rmSync, writeFileSync } from "node:fs";
import { stripTypeScriptTypes } from "node:module";
import { tmpdir } from "node:os";
import { dirname, extname, join, relative } from "node:path";
import { fileURLToPath } from "node:url";
import { PHP, havePhp, phpArgs } from "../tools/php.mjs";

const root = join(dirname(fileURLToPath(import.meta.url)), "..");
const SKIP = new Set([".git", ".proof", ".work", "dist", "for-site", "node_modules"]);
const TEXT = new Set([".php", ".mjs", ".js", ".ts", ".mts", ".json", ".xml", ".ini", ".md", ".html", ".txt", ".yml", ".yaml", ""]);
const DASHES = new RegExp(`[${String.fromCharCode(0x2013)}${String.fromCharCode(0x2014)}]`);

function walk(dir, out = []) {
  for (const entry of readdirSync(dir, { withFileTypes: true })) {
    if (SKIP.has(entry.name)) continue;
    const path = join(dir, entry.name);
    if (entry.isDirectory()) walk(path, out);
    else out.push(path);
  }
  return out;
}

const files = walk(root).sort();
const problems = [];
const counts = {};
const count = (kind) => (counts[kind] = (counts[kind] ?? 0) + 1);
const name = (file) => relative(root, file).replaceAll("\\", "/");
const run = (cmd, args) => {
  try {
    execFileSync(cmd, args, { encoding: "utf8", stdio: "pipe" });
    return "";
  } catch (error) {
    return `${error.stdout ?? ""}${error.stderr ?? ""}`.trim() || error.message;
  }
};

const php = havePhp();
const work = mkdtempSync(join(tmpdir(), "gg-lint-"));
const phpFiles = [];
const xmlFiles = [];
const iniFiles = [];

for (const file of files) {
  const ext = extname(file).toLowerCase();
  if (TEXT.has(ext) || file.endsWith(".d.mts")) {
    const text = readFileSync(file, "utf8");
    const line = text.split("\n").findIndex((l) => DASHES.test(l));
    if (line >= 0) problems.push(`${name(file)}:${line + 1}: an en or em dash`);
  }
  if (ext === ".php") phpFiles.push(file);
  else if (ext === ".xml") xmlFiles.push(file);
  else if (ext === ".ini") iniFiles.push(file);
  else if (ext === ".mjs" || ext === ".js" || ext === ".ts" || ext === ".mts") {
    let target = file;
    if (ext === ".ts" || ext === ".mts") {
      try {
        const stripped = stripTypeScriptTypes(readFileSync(file, "utf8"));
        target = join(work, `${count("stripped")}.mjs`);
        writeFileSync(target, stripped);
      } catch (error) {
        problems.push(`${name(file)}: ${error.message}`);
        continue;
      }
    }
    const error = run(process.execPath, ["--check", target]);
    if (error) problems.push(`${name(file)}: ${error.split("\n").slice(0, 5).join("\n")}`);
    count("javascript");
  } else if (ext === ".json") {
    try {
      JSON.parse(readFileSync(file, "utf8"));
      count("json");
    } catch (error) {
      problems.push(`${name(file)}: ${error.message}`);
    }
  }
}

if (php) {
  const args = phpArgs(["mbstring"]);
  for (const file of phpFiles) {
    const error = run(PHP, [...args, "-l", file]);
    if (error) problems.push(`${name(file)}: ${error}`);
    count("php");
  }
  // XML and the language files, read by PHP as the platforms read them.
  const checker = join(work, "structured.php");
  writeFileSync(
    checker,
    `<?php
libxml_use_internal_errors(true);
$failed = 0;
foreach (array_slice($argv, 1) as $file) {
    if (substr($file, -4) === '.xml') {
        $doc = new DOMDocument();
        if (!$doc->loadXML((string) file_get_contents($file))) {
            $error = libxml_get_last_error();
            echo $file, ': ', $error ? trim($error->message) . ' (line ' . $error->line . ')' : 'not XML', "\\n";
            $failed++;
        }
        libxml_clear_errors();
        continue;
    }
    $text = (string) file_get_contents($file);
    if (@parse_ini_string($text, false, INI_SCANNER_RAW) === false) {
        echo $file, ": not a valid language file\\n";
        $failed++;
        continue;
    }
    foreach (preg_split('/\\r?\\n/', $text) as $i => $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === ';') {
            continue;
        }
        if (!preg_match('/^[A-Z0-9_]+="(?:[^"\\\\\\\\]|\\\\\\\\.|"_QQ_")*"$/', $line)) {
            echo $file, ':', $i + 1, ": not KEY=\\"value\\"\\n";
            $failed++;
        }
    }
}
exit($failed ? 1 : 0);
`,
  );
  const structured = [...xmlFiles, ...iniFiles];
  if (structured.length) {
    const error = run(PHP, [checker, ...structured]);
    if (error) problems.push(...error.split("\n").map((l) => l.replace(root, "").replace(/^[\\/]/, "")));
    counts.xml = xmlFiles.length;
    counts.ini = iniFiles.length;
  }
} else {
  console.log(`PHP was not found: ${phpFiles.length} PHP, ${xmlFiles.length} XML and ${iniFiles.length} language files not checked (set PHP_BIN).`);
}

rmSync(work, { recursive: true, force: true });
console.log(
  Object.entries(counts)
    .filter(([kind]) => kind !== "stripped")
    .map(([kind, n]) => `${n} ${kind}`)
    .join(", "),
  `files checked, ${files.length} files read for dashes.`,
);
if (problems.length) {
  console.log(`\n${problems.length} problem(s):\n${problems.join("\n")}`);
  process.exit(1);
}
console.log("no problems");
