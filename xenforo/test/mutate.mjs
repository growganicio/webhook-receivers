// Breaks one guard at a time in Receiver.php and checks that test/run.mjs catches it; the file is
// restored afterwards, whatever happens.
//   node xenforo/test/mutate.mjs
import { execFileSync } from "node:child_process";
import { readFileSync, writeFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

const here = dirname(fileURLToPath(import.meta.url));
const file = join(here, "..", "addon", "upload", "src", "addons", "GrowGanic", "Publisher", "Receiver.php");
const original = readFileSync(file, "utf8");
const mutations = [
  ["no set-up check", "if (strlen($ownKey) < self::MIN_TOKEN || strlen($ownSecret) < self::MIN_TOKEN) {", "if (false) {"],
  ["no key check", "if (!hash_equals($ownKey, $key)) {", "if (false) {"],
  ["no signature check", "if (!self::signed($raw, $ownSecret)) {", "if (false) {"],
  ["no replay window", "if (abs(time() - (int) $m[1]) > self::MAX_AGE_SECONDS) {", "if (false) {"],
  ["no ownership check on an external id", "if ($owner !== '' && ($articleId === '' || $owner === $articleId)) {", "if (true) {"],
  ["content before automated", "$creator->setIsAutomated();\n            $creator->setContent($title, $message, false);", "$creator->setContent($title, $message, false);\n            $creator->setIsAutomated();"],
  ["always a new discussion", "if ($existing) {", "if (false) {"],
  ["drafts published", "$draft = isset($article['status']) && (string) $article['status'] === 'draft';", "$draft = false;"],
  ["publish option ignored", "$state = (!$draft && $this->option('growganicPublishNow', 1)) ? 'visible' : 'moderated';", "$state = !$draft ? 'visible' : 'moderated';"],
  ["a waiting discussion answered as published", "$live = (string) $thread->discussion_state === 'visible';", "$live = true;"],
];
let survived = 0;
try {
  for (const [name, from, to] of mutations) {
    if (original.split(from).length !== 2) throw new Error(`mutation "${name}" does not match the source exactly once`);
    writeFileSync(file, original.replace(from, to));
    let caught = false;
    try {
      execFileSync(process.execPath, [join(here, "run.mjs")], { stdio: "pipe", env: { ...process.env, TEST_IMAGE: "" } });
    } catch {
      caught = true;
    }
    if (!caught) survived += 1;
    console.log(`${caught ? "caught  " : "SURVIVED"} ${name}`);
  }
} finally {
  writeFileSync(file, original);
}
console.log(survived ? `\n${survived} mutation(s) survived` : "\nevery mutation caught");
process.exit(survived ? 1 : 0);
