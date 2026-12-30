# Changelog

## Unreleased

- `SpreadsheetToText` converts `.xlsx` workbooks with thousands of defined names and many formulas much faster. PhpSpreadsheet searched every name for each cell reference it calculated, which could use up the time limit and truncate the text.
- Preserve literal JSON kinds in tool schemas, including queued claim, renewal and completion. Existing records keep their stored JSON. A corrected literal can require a new idempotency key.
- Price separate Anthropic tool attempts at their individual prompt tiers while keeping aggregate usage.
- Legacy Word `.doc` now requires `symfony/process`, PHP CLI and POSIX isolation. Other Word conversions restore host style and media state. The supported optional dependency minimums are Dompdf 3.1.6 and PhpSpreadsheet 5.10.
- Report actual provider coverage in the opt-in workflow and check a tool-result round trip for each selected provider.

## 0.4.3 — 2026-12-22

- `GeminiClient::extractUsage()` counts thinking tokens (`thoughtsTokenCount`) in `outputTokens`.
  Gemini bills them as output but reports them apart from `candidatesTokenCount`, so costs computed
  from `Usage` were too low for models that think. The other providers already include them.

## 0.4.2 — 2026-12-21

- Allow `bherila/mcp-laravel-bridge` 0.8, which only adds optional features. 0.7 stays supported.

## 0.4.1 — 2026-12-08

- Security: `WordDocumentToPdf` removes every external relationship
  (`TargetMode="External"`) from a `.docx` before PhpWord reads it. PhpWord
  loads images while reading, so an image whose relationship pointed at a URL
  made the server fetch it (SSRF), and a `file://` or local path target put
  that file into the PDF sent to the provider. Every caller is covered,
  including `GeminiClient::converseWithInlineFile()`, the Anthropic and Chat
  Completions clients and `bin/genai-convert`. Images stored inside the
  document still render; a hyperlink keeps its text and loses only the link.
- The check reads every part PhpWord could read as relationships: `_rels/.rels`
  and every non-directory entry under `word/_rels/` whatever its suffix (a
  suffix-less `word/_rels/document` included), and more besides. A `.docx` that
  cannot be checked is refused with `GenAiFatalException` instead of being
  converted: an archive that does not open, an entry recorded twice, or a
  relationships part that is not well-formed, declares a DTD, or is over 1 MiB.
- Security: a `.docx` or `.odt` entry whose name climbs out of the archive
  root (a `..` segment, a leading `/`, a backslash, a NUL or a drive letter)
  is refused. PhpWord extracts an embedded image to its temp dir under the
  entry's name, then reads and deletes that path, so such an entry put a file
  outside the temp dir into the PDF and then deleted it. The names are checked
  as libzip, which PhpWord reads with, sees them: libzip takes the Info-ZIP
  Unicode Path extra field (0x7075) over the raw name the package's own
  `ZipBounds` preflight read. Entry count and sizes are checked again from
  libzip's view too.
- A `.docx` or `.odt` whose central directory `ZipBounds` cannot read (a
  ZIP64 archive, or a fake end-of-directory record in the archive comment) is
  now refused instead of being opened without the zip-bomb preflight. A legacy
  `.doc` or `.rtf` is not an archive and is unaffected.
- Security: Word → PDF renders only through Dompdf, with remote loading off,
  only `data:` URIs allowed and an empty chroot of the conversion's own, all set
  explicitly. PhpWord copies some document values into its intermediate HTML
  unescaped, so a document could put a real `<img>` tag in front of the
  renderer. `mpdf/mpdf` and `tecnickcom/tcpdf`, which fetch what that HTML
  names, are no longer used: with only one of them installed,
  `WordDocumentToPdf::isAvailable()` is false and `convert()` refuses.
  `Settings::setPdfRendererName()` and `setPdfRendererPath()` are no longer
  changed.
- Security: a document's `@font-face` installs nothing. The same unescaped
  HTML let a style colour declare a font from a `data:` URI, which Dompdf
  installed in its own package directory (`lib/fonts`, with an
  `installed-fonts.json` entry) and in a process-wide cache, so every later
  render, in any process, drew that family with the document's glyphs, and
  each such document took more disk. Dompdf's font directory and font cache
  are also the conversion's own now; the fonts Dompdf ships are still used.
- Each conversion runs in a fresh private temp directory, removed afterwards.
  PhpWord's temp dir (`Settings::setTempDir()`) points into it for the
  duration and is then restored, so the `word/media` folders PhpWord used to
  leave in the system temp dir are gone with it. PhpWord's MsDoc reader writes
  a `.doc`'s pictures to the system temp dir whatever that setting says; the
  files the loaded document's own pictures were written to are deleted
  afterwards, so another process's conversion keeps its own.
- PhpWord reads the document with ext-zip, the library the archive was checked
  with, even when the host chose PclZip (`Settings::setZipClass()`); the host's
  choice is restored afterwards.
- A conversion error no longer names the conversion's temp directory (the
  chained previous exception still has the library's original message).
- Security: Dompdf may load only a raster image (PNG, JPEG, GIF, BMP or WebP)
  written as a lower-case `data:image/…` URI. Dompdf matched the `data:` scheme
  in any case but decoded only lower-case `data:` itself, and php-svg-lib and
  Dompdf's stylesheet loader passed `DATA:…` to `file_get_contents()`, which
  reads it as a relative path that `..` segments take anywhere. A document
  could therefore draw any image the worker can read into the PDF (an SVG
  linking to `DATA:…/../../<file>`), read any local file as CSS
  (`@import url("DATA:…")`) and load font files by path (an SVG text's
  `font-family`). SVG images are no longer drawn.
- Security: the values PhpWord copies into its intermediate HTML unescaped are
  cleaned once the document is loaded (`DocumentMarkupSanitizer`): colours must
  be `auto`, hex or a colour name, and style names, the strings styles and
  elements carry and the document title lose `"'<>{};\` and control
  characters. PhpWord's output escaping, off by default, is turned on for the
  conversion and then restored, so the text of an `.odt` or `.rtf` can no
  longer carry tags either; text reads as before.
- Security: a `.docx`'s default font (`w:docDefaults`), which PhpWord keeps in
  its process-wide `Settings` and copies into the `<style>` element of its
  HTML, is cleaned: the colour (PhpWord 1.4 and later, written unescaped) must
  be six hex digits (black otherwise), and the name (written unescaped before
  PhpWord 1.2) loses the characters that could end the declaration or the
  element. A document could put markup into its own PDF and, because the
  setting outlived the conversion, into every later conversion in the same
  process. Each conversion now starts from PhpWord's default font and restores
  the process's afterwards, and PhpWord's style and media registries are
  emptied after it. This works across the whole supported PhpWord range,
  including releases that have no default colour.
- A `.doc` whose reading fails part way (for example on a picture PhpWord
  rejects) no longer leaves the `PHPWord_MsDoc*` files it had already written:
  those that appeared while it was being read are deleted, and the error no
  longer names them.
- Dompdf's process-wide image cache is cleared, and its global warnings (which
  quote the document) restored, after every render, a failed one included.
  Warnings are not printed while it renders.
- `IsolatedConverter` gives the child a temp directory of its own (PHP's
  `sys_temp_dir`), created and removed by the parent, so a child killed by its
  limits leaves no work dir, input or extracted image behind.
- PhpWord's temp dir, ZIP backend, output escaping and default font are
  process-wide settings, so conversions must not interleave within one process: under
  Octane or Swoole coroutines, or Fibers, convert through `IsolatedConverter`,
  which gives each conversion a child process.
- Operators: an install that converted untrusted Word documents with an
  earlier version may have fonts a document planted in Dompdf's own font
  directory, `vendor/dompdf/dompdf/lib/fonts`. Delete the files there that
  Dompdf does not ship (an `installed-fonts.json`, and `<family>_<md5>.ttf` and
  `.ufm` pairs), or reinstall `dompdf/dompdf`.
- New `WordArchiveSanitizer` (`withoutExternalRelationships()` for bytes,
  `sanitizeFile()` in place, `assertSafeArchive()` and `isUnsafeEntryName()`),
  for hosts that hand a document to PhpWord themselves. ODT, RTF and DOC keep
  their relationships: PhpWord loads no external images for them.
- New `meta` provider for Meta's Model API (`MetaClient`, `MetaCredentials`,
  `genai.providers.meta`, `META_*` env). It serves the Muse models, which Bedrock
  does not carry.
- New `ChatCompletionsClient`, an abstract client for the OpenAI-style Chat
  Completions wire format. It covers messages, tool loops, inline images and
  PDFs, the Files API, usage with cached tokens, model listing and credential
  checks. A provider that speaks the format subclasses it with its base URL,
  auth headers, limits and quirks. `MetaClient` is the first.
- On Meta, `ToolChoice::any()` and `ToolChoice::tool()` are served by prompting
  (Meta accepts only `auto`), as `AnthropicClient` already does for models that
  refuse forcing. `ToolChoice::none()` leaves the tools out.
- `ProviderErrorClassifier` understands the Chat Completions error envelope:
  `invalid_api_key` and `authentication_error` are authentication failures, and
  `model_not_found` is a model-unavailable failure.
- A Meta 504 (gateway timeout) is not retried, because the same request would
  time out again. 429 and 503 still go through the shared retry policy.
- No change to the other providers.

## 0.4.0 — 2026-11-30

- Require MCP PHP SDK `^0.10.0` and MCP Laravel Bridge `^0.7.0`. This is an
  opt-in minor: the 0.3 line keeps SDK 0.9 and bridge 0.6, and a host adopts
  all three together. SDK imports move to the split namespaces
  (`Mcp\Server\Server`, `Mcp\Server\Capability\*`, `Mcp\Server\Exception\*`).
- JSON-RPC batches sent to the standalone MCP endpoint get HTTP 400 with a
  `-32600` error from the bridge edge, before authentication or any tool runs.
  SDK 0.10 removed batch support.
- The standalone endpoint passes the credential's principal to the SDK, which
  binds each protocol session to the credential that opened it. This adds to
  the per-credential session-store prefix. Sessions opened before the upgrade
  get 404, and clients open new ones; durable leases are unaffected.
- No tool, schema, mailbox, REST or provider behavior changes.

## 0.3.3 — 2026-11-16

- `AnthropicClient` serves `ToolChoice::any()` and `ToolChoice::tool()` on models
  that reject a forced tool choice (Claude Sonnet 5.5, Claude Opus 5.5, Fable and
  Mythos 5.1+), which previously failed every such request with a 400. The
  request goes out as `auto`, with a system-prompt line naming the tool. A
  plain-text reply is asked once more in the same conversation, and both turns'
  usage is summed into the response. Models not on the list are learned from
  their first rejection. Models that accept forcing keep the forced choice and
  an unchanged request.
- New `AnthropicClient::rejectsForcedToolChoice()`.
- `PricingBook` supports long-prompt tiers. A `long_prompt` row (`above_tokens`
  plus the four prices) bills the whole request at the higher rate once input,
  cache-read and cache-creation tokens together pass the threshold, as Claude
  Haiku 5.5 does above 100,000 tokens. Existing price rows are unchanged.

## 0.3.2 — 2026-11-15

- Add `SpreadsheetToText::convertWithReport()` and its `SpreadsheetConversion`
  result so callers can check `isComplete()` instead of parsing the text marker.
  The report includes row, cell, output and time truncation, including values a
  bounded reader dropped while loading sparse XLSX, XLS or ODS workbooks. The
  existing `convert()` text/marker API remains compatible.
- Keep the XLSX completeness check's second read to the archive parts the initial
  load actually inflated, retaining the conversion deadline and archive bounds.
  Uncertain or partial extraction stays incomplete rather than being claimed as
  a whole-workbook result.
- Consumers requiring complete extraction, including PII scans, should hold an
  incomplete report. The 0.3 line continues to require MCP Laravel Bridge ^0.6
  and SDK ^0.9; consumers on 0.2 must explicitly adopt that compatibility change.

## 0.3.1 — Unreleased

- The MCP server's initialize instructions describe the mailbox tools instead of
  telling the client to claim requests until the queue is empty. A client reads
  them in every session whatever its user asked, and one that screens server
  instructions discarded the work loop as standing orders. The drain workflow
  stays in the README's starter prompt, for the user to give. No tool, schema or
  mailbox behavior changes.

## 0.3.0 — Unreleased

- Explicitly adopt signed MCP Laravel Bridge 0.6 (`^0.6.0`) while retaining
  patched MCP PHP SDK 0.9 (`^0.9.0`). This is a public opt-in minor because bridge
  0.6 corrects generated schema output. The released 0.2 line's bridge `^0.5.0`
  constraint is not widened in a patch; applications requiring bridge 0.6 must
  adopt genai-laravel 0.3 too.
- Correct claim/renewal tool-schema empty `properties` maps to serialize as `{}`
  after database array decoding, without changing stored payloads or idempotency
  hashes.
- Exercise actual mailbox MCP lifecycle outputs against their advertised
  schemas under the shared local-only validator, including empty tool input
  objects and raw-response callback/delivery metadata privacy.
- Audit each freshly resolved compatibility/MariaDB dependency graph as well
  as the existing locked static job. Full validation remains in CI.
- No provider behavior, mailbox API, callback delivery policy, auth-manager
  rollout, SDK 0.10 support or local-fragment rebasing changes accompany this
  compatibility release.
