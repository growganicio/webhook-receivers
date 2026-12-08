// Builds the packages for Joomla, Magento 2 and XenForo into dist/.
//   node scripts/build-all.mjs
// Each folder's own build.mjs also makes a package for one site; see its README.
//
// Copyright (C) 2026 CERION SRLS. GPL-2.0-or-later, see LICENSE.

import { execFileSync } from "node:child_process";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

const root = join(dirname(fileURLToPath(import.meta.url)), "..");
for (const folder of ["joomla", "magento2", "xenforo"]) {
  execFileSync(process.execPath, [join(root, folder, "build.mjs")], { cwd: root, stdio: "inherit" });
}
