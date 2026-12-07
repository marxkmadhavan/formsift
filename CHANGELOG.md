# Changelog

## 0.1.0 (2026-12-07)

First public release.

- `Formsift::phone()`: phone format gate. Joins a country-code dropdown with the typed number,
  returns `+E.164`, `''` or `null`; per-country length table for about 20 codes.
- `Formsift::score()`: read-only content score with named reasons. Rules: off-site links,
  invisible characters, invalid UTF-8, keyboard mash, random email tails, repeated bodies and
  senders, blocked sender domains, and an opt-in cold-pitch phrase list.
- `Formsift::remember()`: records hashes for the repeat rules, separately from scoring, so a
  failed delivery that the visitor retries is not scored as a duplicate.
- Only the first 10,000 characters are scored, and every rule is linear in the input.
- `js/country-code.js`: preselects the country code from the browser's time zone.
- Example form and handler: refuses a bad phone visibly, delivers flagged messages with a
  `[Possible spam]` subject tag, drops only at score 14 or more.
