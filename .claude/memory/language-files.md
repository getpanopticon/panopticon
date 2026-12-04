# Language files

## The translation process in this repository

1. **English strings** (add, change, remove): edit `languages/en-GB.ini`, the only hand-edited INI file. Then run
   `phing create-pot`, which regenerates `languages/panopticon.pot`, the template the `.po` files translate against.
2. **Translations**: edit `languages/LANG.po` (every language, in the same change as the en-GB edit). For a new key,
   add an entry copied from the POT and fill in `msgstr`. For a changed English text, copy the POT's new `msgid` over
   the old one and update `msgstr` if the meaning changed. For a removed key, delete the entry. Then run
   `phing language`, which compiles every `.po` into its `LANG.ini`.

## One glossary per language, in `languages/`

The only glossaries are `languages/LANG.glossary.md`. This overrides the `machine-translation` skill, which says to
keep them under `build/glossaries`: never create that folder in this repository. Keep one rendering per English term;
when it changes, edit the existing row and the strings which still use the old rendering.

**Why:** the operator wants a single glossary. Two sets existed and disagreed with each other.

**How to apply:** consult and extend `languages/LANG.glossary.md` on every translation change.

## Translators may send an edited `.ini`

A translator's pull request may change `languages/LANG.ini`, often starting from an older release. Don't keep the INI
as submitted. Compare it three ways, with the file at that release's tag as the base, port the translator's own changes
into `LANG.po`, and compile the INI again. The translation source is the `.po`, but an edited INI is fine to receive.

**Why:** PR #1121 edited a 2.5.0 `tr-TR.ini`; merged as-is, it silently dropped the 26 strings added since.

**How to apply:** run the language tests on the result, and tell the translator what was not taken and why.

**Why:** the `.ini` translations are build output; a hand edit is overwritten by the next `phing language`. Updating
only `msgstr` and never the `msgid` let 8–28 keys per language drift from en-GB, and about 1,300 duplicate entries
pile up, before a clean-up in December 2026.

**How to apply:** edit entries in place. Don't regenerate a translation's `.po` from its `.ini` with
`ini_to_po.php LANG` unless you have to: it rewrites the whole file and drops the wrapping and comments translation
tools leave there.

## `po_to_ini` is forgiving in ways that hide damage

`LanguageTools::convertToIni()` doesn't validate the PO file, and:

- only saves an entry when a **blank line** follows it; without one, the next `msgctxt` replaces its key and the
  translation is silently lost
- lets a **duplicate** `msgctxt` overwrite the earlier one: the key keeps its first position, with the last non-empty
  `msgstr`
- trims every `"` from both ends of a string, so an unescaped `"` at the end of a `msgstr` disappears from the
  translation

**Why:** all three were found in the shipped `.po` files: missing blank lines hidden by duplicates, and Russian and
Swedish messages missing their closing quotation mark.

**How to apply:** keep exactly one entry per key, separated by a blank line, with `"` escaped as `\"` inside every
`msgid`/`msgstr` string. After `phing language`, check that no key disappeared from a compiled `.ini` you didn't mean
to remove.

## Write each escape exactly once

A string goes through two escaping layers, and each must be applied once, by the right tool:

- In a PO file, `"` inside `msgid`/`msgstr` is written `\"`. That is PO syntax; `po_to_ini` turns it into the INI `\"`.
  So the PO file has `msgstr "<a href=\"%s\">…</a>"`, never `\\"` or `\\\"`.
- In `en-GB.ini`, a `"` inside a value is always written `\"`. A bare `"` loads in AWF, which reads the file in raw
  mode, but breaks PHP's standard INI parser and translation tools; `LanguageFilesTest` rejects it.
- No other backslash is ever needed. AWF only interprets `\n`, `\t` and `\\`; anything else is displayed as-is: `\'`
  shows a backslash, `%1\$d` (a PHP double-quoted string habit) makes sprintf() throw, so the user sees
  "BAD TRANSLATION".
- Apostrophes are a plain `'`, never `\'` or `''`.

**Why:** gh-1081. `LanguageTools::convertToPo()` used to forget to undo the INI `\"` escaping, adding one backslash level
per INI → PO → INI round trip, and translators copied the double-escaped markup from the `msgid`. About 250 translated
strings ended up with broken links (`<a href=\"…\">` in the HTML) or visible backslashes.

**How to apply:** after writing a translation, read the line back and count the backslashes before every `"`.

## Keep the translation structurally identical to en-GB

- Same sprintf() placeholders as en-GB. Reordering needs positional ones (`%2$s … %1$s`). Never `% `, `%$`, `%S`.
- Same HTML tags, byte for byte, including attribute values. Only the text, and `title`/`alt`/`aria-label`/
  `placeholder` values, is translated.
- Typographic quotes (`«…»`, `„…“`, `“…”`) are fine in the text, never inside a tag: `<a href=“%s”>` is a broken link.
- Translate the whole en-GB text. Truncated translations were a recurring problem.
- en-GB is the reference markup, so a markup bug there (e.g. the old `_target='blank'`) is copied into every
  language. Fix it in en-GB and in every `.po` in the same change, or the parity test fails.

**Why:** machine and community translations dropped or mangled placeholders and markup in dozens of strings per
language, which loses information or breaks the page.

**How to apply:** run `vendor/bin/phpunit tests/Unit/Language tests/Unit/Helper/LanguageToolsTest.php` after every
language change. `LanguageFilesTest` loads each INI file through AWF and checks all of the above against en-GB.

## Never create `.ini` translations by hand; `.po` entry format

Translations are ALWAYS `.po` files (GNU gettext format) compiled to `.ini` files using `phing language`. Never create `.ini` translation files directly by hand.

**Why:** The `.ini` files are generated output, not source. Manually created `.ini` files bypass the build process and will be overwritten or conflict with `phing language`. The `.po` file is the authoritative source.

**How to apply:** When creating or updating translations:
1. Write the `.po` file (e.g., `languages/de-DE.po`)
2. Run `phing language` to compile it to the `.ini` file
3. The compiled `.ini` has no section headers — just flat `KEY="value"` pairs in `.po` order

**Format of `.po` files** (see `languages/fr-FR.po` as reference):
- Header block: `msgid ""` / `msgstr ""` with metadata strings
- Each entry: `#, phpformat` / `msgctxt "KEY"` / `msgid "English value"` / `msgstr "Translation"`
- `msgctxt` = INI key name; `msgid` = en-GB source value; `msgstr` = translation
- INI keys with `KEY = "value"` (spaces around `=`) also valid — seen in TinyMCE section
