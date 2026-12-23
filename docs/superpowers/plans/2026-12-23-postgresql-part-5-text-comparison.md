# PostgreSQL Support, Part 5: Text Comparison and the Remaining Failures

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A search, an email address and a referral code ignore letter case on PostgreSQL, as they do on MySQL and MariaDB, and the last 15 failing tests pass on PostgreSQL.

**Architecture:** The database ignores letter case, not each query. `PostgresQueryGrammar` compiles `like` as `ilike`. Columns with an email address or a referral code get the `citext` type on PostgreSQL. The remaining failures are fixed one by one.

**Tech Stack:** Laravel 12, PHP 8.4, PostgreSQL 15 and later, MariaDB 11.4, MySQL 8, SQLite, Pest.

**Spec:** `docs/superpowers/specs/2026-12-22-postgresql-support-design.md`, part 5.

## Change to the spec

The spec planned an email helper for about 45 lookups and a unique index on `lower(email)`. This plan uses the `citext` type instead.

- The helper cannot reach lookups inside packages: sign-in, password reset and the `unique:users,email` validation rule. `citext` covers them.
- `citext` makes the existing unique index ignore letter case. No second index is needed, and no code changes.
- Tried on a local PostgreSQL server: `=`, `in`, `like` and `lower()` find an address in other letters, and a second copy of an address is refused.
- The cost: the installer must be allowed to run `CREATE EXTENSION citext`. It is a trusted extension since PostgreSQL 13, so the owner of the database may do that. A host that does not offer it stops the migration with a clear message.

## Global Constraints

- Nothing changes on MySQL, MariaDB and SQLite. The new migration has a `pgsql` branch only and does nothing elsewhere.
- Every existing required check stays green. The MariaDB workflow stays at zero failures.
- `PostgresQueryGrammar` compiles a query without `like` exactly as before.
- Values that the system writes and reads back (statuses, codes, addresses of blockchains, hashes) stay exact on PostgreSQL. Solana addresses depend on letter case.
- An asset code in a request stays exact on PostgreSQL: `usd` is refused with a validation error. It is a key of other tables, not a text that a person searches for.
- MariaDB also treats `é` and `e` as equal. PostgreSQL does not, and this part does not change that.
- No deploy.

## Review Focus

- A `like` with a wildcard, a backslash or a percent sign in the typed text finds the same rows as on MariaDB.
- `not like` and `like` on a number, an identifier or a JSON path work on PostgreSQL.
- Two people cannot register the same address in different letters, also at the same moment.
- An invitation, a password reset and a newsletter sign-off find an address in other letters.
- An existing PostgreSQL database with two copies of one address stops the migration and keeps its data.

---

### Task 1: Searches ignore letter case

**Files:**
- Modify: `app/Infrastructure/Database/PostgresQueryGrammar.php`
- Test: `tests/Feature/Database/TextComparisonTest.php`; existing `AssetControllerTest` (four failing tests)

**Interfaces:**
- Produces: `where($column, 'like', ...)` and `'not like'` compile to `ilike` and `not ilike` on PostgreSQL. `whereLike($column, $value, caseSensitive: true)` stays `like`.

- [ ] Write tests: `like` and `not like` in other letters; a text with `%`, `_` and `\`; `like` on a JSON path, on a number and on an identifier column; `whereLike` with `caseSensitive: true`.
- [ ] Run them on PostgreSQL. Expected: the tests in other letters fail.
- [ ] Implement in `whereBasic()`. All 70 `like` calls of `app/` use it; none needs a change.
- [ ] Run the tests on the three databases. Expected: PASS.
- [ ] Commit.

### Task 2: Email addresses and referral codes ignore letter case

**Files:**
- Create: `database/migrations/2026_12_23_000001_ignore_letter_case_on_postgresql.php`
- Modify: the allowlist of `db:schema-parity`, if the command reports the new type
- Test: `tests/Feature/Database/TextComparisonTest.php`, `tests/MultiConnection/Auth/SameEmailTest.php`

**Interfaces:**
- Produces: type `citext` for every column named `email` (11 tables: `cardholders`, `cgo_investments`, `cgo_notifications`, `contact_submissions`, `investor_inquiries`, `password_reset_tokens`, `subscribers`, `team_invitations`, `user_invitations`, `user_profiles`, `users`) and for the referral code in `users` and `referral_codes`, the two tables where a code is looked up.

- [ ] Write tests: sign-in, password reset, invitation and referral with other letters; registration of a taken address in other letters is refused; every `email` column of the schema is `citext` on PostgreSQL, so that a new table cannot forget it.
- [ ] Write the two-session test: two requests register one address in different letters, and one user exists afterwards.
- [ ] Run them on PostgreSQL. Expected: FAIL.
- [ ] Write the migration. When two rows differ only in letters, it stops, names the table and the number of such addresses without printing them, and changes nothing. `down()` returns the columns to `varchar`.
- [ ] Run the tests on the three databases and `db:schema-parity`. Expected: PASS, and no unexplained difference.
- [ ] Commit.

### Task 3: The remaining failures

One row is one fix with its own failing test. Where the test assumed MySQL, the test changes.

| Failing test | Cause | Fix |
|---|---|---|
| Two balance filters in the admin panel | a fraction is compared with a column of whole cents | the filter compares whole cents and finds the same accounts |
| On-chain transactions of a user | `address_uuid` is text, `blockchain_addresses.uuid` is an identifier | the column becomes an identifier on PostgreSQL, in the migration of task 2 |
| Pilot users from `.env` | `LOWER(uuid)` | lower the value in PHP |
| Sign-in that loses a race to create the account | an insert that fails breaks the transaction | find the cause first; a savepoint if the code catches the error |
| Limit on new baskets | the same | the same |
| Oldest session is ended | sessions of one second have no order | order by time and then by `id`, on every database |
| Erasure of personal data | a short sample in a fixed-width column | a sample of the real length |
| Acknowledged alert, liquidity forecast, insert that ignores a copy | the test assumes MySQL | the test checks the meaning, not the form |

- [ ] For each row: reproduce on PostgreSQL, find the cause, fix, run on the three databases, commit.
- [ ] Run the full PostgreSQL workflow. Expected: zero failures.

### Task 4: Finish

- [ ] Changelog entry, static checks, architecture tests, suites from fresh migrations on the three databases, two-session suite on MariaDB and PostgreSQL.
- [ ] One fresh reviewer for the whole branch. Fix the important findings, tests first.
- [ ] Pull request, green required checks, merge. No deploy.

Part 6 then makes the PostgreSQL workflow a required check and updates the documentation and the site.
