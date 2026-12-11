# SEPA EU Sanctions List Screening Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A `SepaScreening` provider named `eu` that checks the other party of a SEPA payment against the official EU consolidated sanctions list, which FinAegis imports itself.

**Architecture:** `sepa:sanctions-import` streams the EU Financial Sanctions Files XML into two new tables. A list becomes active only after a complete, plausible import. `EuSanctionsScreening` matches the subject's normalised name against the cached names of the active list and answers clear, hit or unavailable. `ScreeningGate` and everything after a hit stay as they are.

**Tech Stack:** PHP 8.4, Laravel 12, `XMLReader`, Pest, MariaDB/SQLite.

**Spec:** docs/superpowers/specs/2026-12-11-sepa-eu-sanctions-list-design.md

## Global Constraints

- Off unless `SEPA_SCREENING_PROVIDER=eu`. The demo keeps `simulated`.
- Default URL: `https://webgate.ec.europa.eu/fsd/fsf/public/files/xmlFullSanctionsList_1_1/content?token=dG9rZW4tMjAxNw` (env `SEPA_EU_SANCTIONS_URL`).
- Config `sepa.screening.eu`: `url`, `max_age_hours` 48, `min_entities` 1000, `max_bytes` 200 MB (209715200), `timeout_seconds` 120.
- XML namespace `http://eu.europa.ec/fpi/fsd/export`. Always parse with `LIBXML_NONET`.
- Hit label: list name `EU consolidated sanctions list`, matched name `<wholeName> (<euReferenceNumber>)`.
- Similarity threshold 0.85. A one-word listed name hits only an identical one-word subject. Weak names hit only on the same words.
- Fail closed: no active list, a stale list, or an empty subject name all answer `unavailable`.
- Texts follow the CLAUDE.md writing rules. The European Commission is named as the data source.
- Never call the real URL in tests. Use `Http::fake` and the fixture file.

## Review Focus

1. A download that breaks halfway (truncated XML) or holds too few subjects: the old active list must stay, and the half-written list must be deleted.
2. The list cannot be refreshed for more than 48 hours: screening must answer unavailable, never clear.
3. A one-word alias such as "Ali" must not hit "Ali Hassan". A weak alias must not hit through similarity.
4. Accents and Cyrillic: "Müller" must hit "MULLER". A Cyrillic alias is stored transliterated and matches its Latin transliteration.
5. Two imports at once: the schedule uses `withoutOverlapping()`, and the command takes a cache lock and exits when it cannot get it.

---

### Task 1: Tables, models and name matching

**Files:**
- Create: `database/migrations/2026_12_11_120000_create_sepa_sanctions_lists_table.php`, `database/migrations/2026_12_11_120100_create_sepa_sanctions_names_table.php`
- Create: `app/Domain/Sepa/Models/SepaSanctionsList.php`, `app/Domain/Sepa/Models/SepaSanctionsName.php`
- Create: `app/Domain/Sepa/Screening/SanctionsNameNormaliser.php`, `app/Domain/Sepa/Screening/SanctionsNameMatcher.php`
- Test: `tests/Unit/Domain/Sepa/SanctionsNameMatcherTest.php` (uses `Tests\TestCase`)

**Interfaces:**
- Produces: table `sepa_sanctions_lists` (id, source string(20), global_file_id string(50), generated_at timestamp nullable, entity_count uint, name_count uint, status string(20) `importing|active|superseded`, checked_at timestamp nullable, timestamps). Index on (source, status).
- Produces: table `sepa_sanctions_names` (id, list_id FK cascade, entity_id string(50), eu_reference string(50) nullable, subject_type string(20), whole_name string(500), normalised string(500), strong bool). Index on list_id.
- Produces: `SanctionsNameNormaliser::normalise(string $name): string` (static). Str::ascii, upper case, `[^A-Z0-9]+` to a space, drop the words LTD LLC LLP INC CORP CO UAB AB GMBH AG SA SAS SRL BV NV PLC JSC OJSC CJSC PJSC OOO OAO ZAO PAO TOO MR MRS MS DR, collapse spaces, trim.
- Produces: `SanctionsNameMatcher::matches(string $subject, string $listed, bool $strong): bool`. Both arguments are already normalised. Rules 1 to 3 of the spec, in that order.

- [ ] Step 1: tests:
  - `normalise('Müller GmbH')` is `'MULLER'`; `normalise('  Mr. Saddam  Hussein Al-Tikriti ')` is `'SADDAM HUSSEIN AL TIKRITI'`.
  - `normalise('Сергей Иванов')` is non-empty and Latin only (`/^[A-Z0-9 ]+$/`).
  - Matches: same words in another order (strong and weak); `'SADDAM HUSSEIN AL TIKRITI'` against the subject `'SADDAM HUSSEIN AL TIKRITI JUNIOR'` (strong); `'SADAM HUSEIN AL TIKRITI'` against `'SADDAM HUSSEIN AL TIKRITI'` (strong).
  - No match: `'ALI'` against `'ALI HASSAN'`; the weak `'SADAM HUSEIN AL TIKRITI'` against `'SADDAM HUSSEIN AL TIKRITI'`; `'JOHN SMITH'` against `'JANE SMYTHE-BROWN'`; an empty subject.
- [ ] Step 2: run `./vendor/bin/pest tests/Unit/Domain/Sepa/SanctionsNameMatcherTest.php`. Expected: FAIL, class not found.
- [ ] Step 3: migrations, models (explicit `$table`, casts: dates and `strong` bool, `names()` hasMany, `list()` belongsTo), normaliser, matcher. Similarity is `1 - levenshtein(a, b) / max(strlen)` on the sorted-word strings. Skip it when the shorter string is under 4 characters, or when the lengths differ by more than 15%.
- [ ] Step 4: run again. Expected: PASS.
- [ ] Step 5: commit `feat(sepa): sanctions list tables and name matching`.

### Task 2: Importer, command and schedule

**Files:**
- Create: `app/Domain/Sepa/Screening/EuSanctionsListImporter.php`, `app/Domain/Sepa/Console/Commands/ImportSanctionsList.php`
- Create: `tests/Fixtures/sepa/eu-fsf-sample.xml` (three made-up subjects: one person with a strong alias, a weak alias and a Cyrillic alias, one enterprise, one person; namespace and attributes as in the spec)
- Modify: `config/sepa.php` (`screening.eu` block), `routes/console.php` (schedule)
- Test: `tests/Feature/Sepa/SanctionsListImportTest.php`

**Interfaces:**
- Consumes: Task 1 models and `SanctionsNameNormaliser::normalise`.
- Produces: `EuSanctionsListImporter::importFile(string $path): string`, which returns `'imported'` or `'unchanged'` and throws `RuntimeException` with a plain message on any failure. Also `importFromUrl(): string`, which downloads to a temporary file with `Http::timeout()->sink()`, refuses a body over `max_bytes` and a non-200 answer, and then calls `importFile`.
- Produces: command `sepa:sanctions-import {--file=}`. It exits SUCCESS at once unless `sepa.enabled` and the provider is `eu`, or `--file` is given. It prints the outcome and the counts, and it names the European Commission as the source. It returns FAILURE with the message on an error. It takes `Cache::lock('sepa:sanctions-import', 900)` and exits FAILURE when the lock is taken.
- Produces: a schedule `sepa:sanctions-import` `->everyThreeHours()->withoutOverlapping()->onOneServer()`.

- [ ] Step 1: tests (config `sepa.screening.eu.min_entities` set to 1 in `beforeEach`):
  - The fixture imports one active list with entity_count 3 and the right name_count. Names are stored normalised, with `strong` and `eu_reference`.
  - The same fixture again returns `'unchanged'`, adds no list and moves `checked_at` forward (use `travel`).
  - A file with another `globalFileId` makes the new list active and the old one `superseded`. A third import deletes the oldest list and its names.
  - A truncated copy of the fixture throws. The active list stays, and no `importing` list or its names remain.
  - With `min_entities` 1000 the fixture throws ("too few"). The active list stays.
  - A file whose root is not `export` in the namespace throws.
  - `importFromUrl` with `Http::fake` returning the fixture imports. A 500 answer throws, and nothing changes.
  - The command with `--file` prints "European Commission". With SEPA off and no `--file`, it does nothing.
- [ ] Step 2: run `./vendor/bin/pest tests/Feature/Sepa/SanctionsListImportTest.php --default-time-limit=300`. Expected: FAIL.
- [ ] Step 3: implement. Use `XMLReader::open($path, null, LIBXML_NONET)` and `expand()` per `sanctionEntity` into `SimpleXMLElement` (pass `LIBXML_NONET`). Insert the names in chunks of 1,000 under the new `importing` list. Swap inside `DB::transaction` (previous active to superseded, new to active, `checked_at` now). Then delete the lists other than the active one and the newest superseded one. On any error, delete the `importing` list and rethrow.
- [ ] Step 4: run again. Expected: PASS.
- [ ] Step 5: commit `feat(sepa): import the EU consolidated sanctions list`.

### Task 3: The `eu` screening provider

**Files:**
- Create: `app/Domain/Sepa/Screening/EuSanctionsScreening.php`
- Modify: `app/Domain/Sepa/Providers/SepaServiceProvider.php` (`'eu' => $app->make(EuSanctionsScreening::class)`)
- Test: `tests/Feature/Sepa/EuSanctionsScreeningTest.php`

**Interfaces:**
- Consumes: Task 1 and Task 2 (the fixture import).
- Produces: `EuSanctionsScreening::screen(ScreeningSubject $subject): ScreeningResult`. The cache key is `sepa:sanctions:eu:{listId}`, holding a list of `[normalised, strong, label]`, for one day.

- [ ] Step 1: tests (the fixture imported in `beforeEach`, provider `eu`):
  - A listed strong name, in another order and with accents, is a hit. Its list name is `EU consolidated sanctions list`, and its matched name ends with `(EU.` plus the reference.
  - An unlisted name is clear.
  - No active list gives unavailable. A list last checked 49 hours ago gives unavailable, and 47 hours ago it works.
  - An empty or punctuation-only name gives unavailable.
  - Through `ScreeningGate` with the real binding: an incoming SEPA payment from a listed name ends `frozen` (reuse the `SanctionsFreezeTest` setup), and an outgoing payment to a listed name is refused.
  - Speed: an active list with 32,000 generated names (inserted directly). The first check (cold cache) and a second one each take less than 1,500 ms.
- [ ] Step 2: run `./vendor/bin/pest tests/Feature/Sepa/EuSanctionsScreeningTest.php --default-time-limit=300`. Expected: FAIL.
- [ ] Step 3: implement. Return the first hit in list order.
- [ ] Step 4: run again. Expected: PASS. Run `tests/Feature/Sepa`. Expected: everything passes.
- [ ] Step 5: commit `feat(sepa): screen SEPA payments against the EU sanctions list`.

### Task 4: Operations check, settings and documents

**Files:**
- Modify: `app/Console/Commands/OpsVerifyEnvCommand.php` (the `sepa.screening` check)
- Modify: `.env.example`, `.env.production.example`, `.env.zelta.example` (`SEPA_SCREENING_PROVIDER` comment lists `eu`; `SEPA_EU_SANCTIONS_URL=`)
- Modify: `CHANGELOG.md` ([Unreleased]), `CLAUDE.md` (SEPA notes, if a SEPA section exists; otherwise the Notes list)
- Test: `tests/Feature/Console/OpsVerifyEnvCommandTest.php` (add cases)

- [ ] Step 1: tests. With SEPA on and the provider `eu`: no active list FAILs with "sepa:sanctions-import". A stale list FAILs with "48 hours". A fresh list PASSes, and its message names the list's generation date.
- [ ] Step 2: run them. Expected: FAIL.
- [ ] Step 3: implement. Add the env lines, the CHANGELOG entry (with the European Commission as the source and the owner's similar-name rule) and the CLAUDE.md lines.
- [ ] Step 4: run the test file and `tests/Feature/Sepa`. Run PHPStan on the new files, php-cs-fixer and phpcs. Expected: clean.
- [ ] Step 5: commit `feat(sepa): verify-env and docs for the EU sanctions list`.
