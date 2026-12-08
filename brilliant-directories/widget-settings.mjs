// Fills in the settings at the top of growganic-widget.php, for make-for-site.mjs and the tests.
//
// Copyright (C) 2026 CERION SRLS. GPL-2.0-or-later, see LICENSE.

export const SETTINGS = ["key", "secret", "api_key", "site", "post_type", "author"];

/** The widget's text with these settings filled in (each settings line must be there exactly once). */
export function fillWidget(source, values) {
  let out = source;
  for (const [name, value] of Object.entries(values)) {
    if (!SETTINGS.includes(name)) throw new Error(`unknown setting ${name} (the settings are ${SETTINGS.join(", ")})`);
    const line = `    '${name}' => '',`;
    if (out.split(line).length !== 2) throw new Error(`the settings line ${line.trim()} is not in growganic-widget.php exactly once`);
    const text = String(value ?? "");
    if (/['\\\r\n]/.test(text)) throw new Error(`${name} cannot hold a quote, a backslash or a line break`);
    out = out.replace(line, () => `    '${name}' => '${text}',`);
  }
  return out;
}
