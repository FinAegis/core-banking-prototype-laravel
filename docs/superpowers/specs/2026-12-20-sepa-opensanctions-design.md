# SEPA screening with OpenSanctions data (sanctions step 5f)

Date: 2026-12-20. Owner decisions: OpenSanctions as the list vendor, its bulk
data checked by our own matcher (2026-12-20); hits are the entries of the
European Union, United Nations and Lithuanian lists and the companies they own
or control according to OpenSanctions (2026-12-20). Off by default.

## Why

The legal review of 2026-12-18 (point M6, open question 6) asks whether the
European Commission's public file is enough, or whether the institution needs
a commercial provider or its own watch of the Official Journal. Point M5 says
the freeze covers funds that a listed person owns or controls. We already
screen our own business customers' owners (step 5d), but we cannot see who
owns the other party of a payment. OpenSanctions links listed people to the
companies they own, merges spellings from many sources, and reads the Official
Journal itself, so it adds the two things our official imports cannot give.

## Goals

- A fourth imported list, `os`, checked by `SanctionsListsScreening` like the
  other three, with the same fail-closed rule while it is configured.
- Its entries: every person or company that OpenSanctions shows on the
  configured datasets (default `eu_fsf`, `eu_journal_sanctions`,
  `un_sc_sanctions`, `lt_fiu_freezes`), and every company that such an entry
  owns or controls, directly or through other companies.
- Licensed use: the import downloads from the data delivery service with the
  customer's delivery token. The token goes only to the delivery host.
- Off by default: `SEPA_SANCTIONS_LISTS` stays `eu,un,lt`; `os` is added by
  the operator once the licence is signed.

## Non-goals

- No call to the OpenSanctions matching API. Names stay on our servers.
- No other countries' lists as hits (United States, United Kingdom and
  others). The owner chose the lists that bind us in Lithuania.
- No replacement of the official imports. They stay required in production.

## Approaches considered

1. Bulk FollowTheMoney export of the `sanctions` collection, read in two
   passes (chosen). The export holds the `Sanction` records with their source
   dataset and the `Ownership` links, so both the listed entries and the
   companies they own can be found. About 400 MB, published several times a
   day.
2. The simplified CSV export (`targets.simple.csv`, about 86 MB). It has no
   ownership links and OpenSanctions discourages it, so companies owned by a
   listed person cannot be found.
3. The OpenSanctions matching API. Every payee name would leave our servers
   for a third party in the payment path, and an outage would stop payments.
   Rejected.

## Design

Import (`OpenSanctionsImporter`):

- `importFromUrl()` reads the collection's `index.json` from
  `SEPA_OPENSANCTIONS_URL` (default
  `https://delivery.opensanctions.com/datasets/latest/sanctions/index.json`)
  with `Authorization: Token <SEPA_OPENSANCTIONS_TOKEN>`. Redirects are not
  followed automatically: a redirect is followed once by hand, over https,
  without the header (the delivery service sends large files from a CDN).
  No token: the import fails with a sentence that names the setting.
- The index gives the export's checksum (SHA-1) for `entities.ftm.json` and
  the time of the export. An export older than `max_age_hours` (25) is no
  check: the import fails and `checked_at` stays. When the checksum and the
  reading inputs (the datasets and a reader version) equal those of the last
  import and that version is still the active list, only `checked_at` moves
  and nothing is downloaded.
- Otherwise the file is downloaded (at most `max_bytes`, default 1 GiB), its
  SHA-1 must equal the checksum, and `importFile()` reads it.
- `importFile()` reads the file twice, one JSON object per line. A line that
  is not JSON stops the import (a cut-off file).
  - Pass 1: the listed entries are the `entity` of every `Sanction` record
    whose `datasets` include a configured dataset, and every entity with the
    topic `sanction` whose `datasets` include one. It also collects every
    `Ownership` link (owner, asset, percentage) that has not ended. A chosen
    dataset that gives no entry stops the import (a wrong name, a renamed
    dataset or an export without it).
  - Control: an asset is controlled when the listed or controlled owners
    together hold more than 50 percent, or when any such owner's percentage
    cannot be read. A number with a percent sign wins; otherwise numbers
    above 100 are not a share and a fraction such as 0.75 is 75 percent.
    Several records about the same holding are one holding.
    This repeats until nothing changes, so control through other companies
    counts. Cycles stop by themselves.
  - Pass 2: the names of every listed or controlled `Person`, `LegalEntity`,
    `Organization`, `Company` or `PublicBody`. `name`, `alias` and
    `previousName` are strong names, `weakAlias` is weak. Birth dates come
    from `birthDate` (full date, month or year; anything else becomes `?`).
    The date kept as the amendment date is the day OpenSanctions first
    recorded the entity (`first_seen`, else `last_change`).
- Rows go through `SanctionsListStore::store()`. The version id is a hash of
  the rows (`contentId('os-', ...)`), so a new export that does not change our
  entries does not start the reviews and the customer screening again.
- Fewer than `min_entities` listed entries (default 2000) never replace the
  active list.
- `eu_reference` holds why the entry is there: `EU`, `UN`, `LT` or a
  combination for a listed entry, and `owned or controlled` for a company
  that is only controlled. An OpenSanctions id longer than 50 characters is
  kept as its first 33 characters, a `~` and 16 characters of its hash.

Screening and the rest:

- `SanctionsListSources::LISTS['os']`: source `opensanctions`, prefix `os:`,
  marked not required. `ops:verify-env` keeps failing in production only when
  a required list (`eu`, `un`, `lt`) is left out. With `os` configured it
  fails in production when the token is empty.
- The official lists come first in `SEPA_SANCTIONS_LISTS`, so a name on both
  is reported with the official entry.
- `SanctionsReportPack` explains an `os:` entry in words: the lists it is on,
  or that a listed person or company owns or controls it, and the link to its
  OpenSanctions page (not for a shortened id).
- `sepa:sanctions-import --list=os` and `--file=` work as for the others; the
  command lock lasts an hour instead of 15 minutes, because the download is
  larger. A list that is not in `SEPA_SANCTIONS_LISTS` pages nobody when its
  import fails, because it stops no payment. The command is kept out of
  Telescope, whose client request watcher would read the whole download into
  memory.

## Rulings (my calls; cost if wrong)

- Datasets by default include `eu_journal_sanctions` (OpenSanctions' own
  reading of the Official Journal), because the review names a watch of the
  Journal as one of the options. Cost: a few more reviews for entries that
  are already on the EU list under another spelling.
- More than 50 percent together, or an unknown percentage, counts as
  control. The EU best practices define ownership as more than 50 percent;
  an unknown percentage goes to the operator rather than being ignored.
  Cost: some companies with a smaller listed holding go to review.
- A shortened id keeps clearances and lookups working; it only loses the
  link to the OpenSanctions page. Cost: none for screening.
- The amendment date is the day OpenSanctions first recorded the entity, not
  its `last_change`. `last_change` moves whenever any source of a merged
  entity changes anything, which would make a new version most days and
  suspend clearances. A change of names, birth dates or lists still changes
  the fingerprint. Cost: a change of another field (an address, a
  nationality) does not reopen a clearance of an `os` entry; the official
  lists still track their own amendments.
- Clearances are not carried over from the official lists. Cost: when `os` is
  switched on, a customer cleared against an official entry hits again on
  the matching OpenSanctions entry once, and an operator clears it again.

## Left to the operator

- Sign the OpenSanctions data licence and set `SEPA_OPENSANCTIONS_TOKEN`
  (a secret, server `.env` only).
- Add `os` to `SEPA_SANCTIONS_LISTS` after the first import by hand
  (`php artisan sepa:sanctions-import --list=os`). Expect each customer who
  was cleared against an official entry to come back once for review.
- Measure the screening time with the real data before switching it on: the
  name index of `os` is larger than that of the European Union list.
