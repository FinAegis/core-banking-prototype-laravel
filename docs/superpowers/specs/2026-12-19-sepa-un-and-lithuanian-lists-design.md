# SEPA sanctions step 5c: the United Nations list and the Lithuanian lists

Date: 2026-12-19. This is step 5c of the work on the legal review of 18 December 2026. It covers the list part of point M5. Steps 5d (owners, managers and representatives of business customers) and 5e (the Annex XIX list and the Russia restrictions) follow.

## Why

Today we screen payments and customers against one imported list, the European Union consolidated list, plus the entries our officers enter by hand. The legal review says this is not enough in Lithuania.

- United Nations Security Council sanctions apply in Lithuania in full and directly (Law on International Sanctions, Article 6(2)). The European Union list carries them only after a delay.
- The order of the Financial Crime Investigation Service on sanctions checks (Order No. V-191, point 5.2) names three sources. They are the European Union lists, the United Nations Security Council lists, and the Service's own list of terrorists under United Nations Security Council Resolution 1373.
- The Service also publishes a binding list of companies that sanctioned persons own or control. It has published that list as a machine-readable file since 24 November 2026.
- Lithuania has a national list of persons under national sanctions. The Government approved it by Resolution No. 770 of 14 October 2026. It is published only as a legal act with a document annex.

## What we found out

These facts were read from the official sources on 19 December 2026.

- **United Nations list.** The Security Council publishes one XML file at a fixed public address. It needs no key. The file is rebuilt every day even when nothing changed, so its own date does not show a change. It holds about 730 people and 275 entities.
- **The Service's list of owned or controlled companies.** The Service publishes an XML file and a CSV file. Their address changes with each upload, so the address has to be read from the Service's list page each time. The file holds 19 companies today. It does not name their owners.
- **The Service's terrorism list.** It exists only as a table on a web page. It holds one person today.
- **The national list.** It exists only as the annex of Government Resolution No. 770, as a document file. It holds two people. It applies until 31 December 2027.

## Goals

- Screen payments and customers against the United Nations list and the Service's list of owned or controlled companies, imported every hour like the European Union list.
- Keep the fail-closed rule for every imported list. If any of them is missing or too old, a payment that no list stops gets "unavailable" and waits.
- Let officers enter the people of the terrorism list and of the national list by hand, with the list they come from, so a case names the right list.
- Tell the person on call when the terrorism list page changes, so the entries by hand stay up to date.
- Check every customer again after any list changes.

## Non-goals

- Owners, managers and representatives of business customers. That is step 5d.
- Matching by company registration number. The Service's file has the numbers, but our customers' company numbers come in step 5d.
- Reading the national list automatically. It has no machine-readable form.
- A commercial list provider. That is the institution's decision.

## Decisions

### One store, three imported lists

Each imported list keeps its own versions in the existing list tables, under its own source name: `eu_fsf`, `un_sc` and `lt_fntt`. The import, the switch to a new version in one transaction, and the clean-up of old versions are shared. Each list has its own reader, its own download address and its own minimum size. The minimum is 500 entries for the United Nations list and one entry for the Service's list.

A list entry is known by a key with the list's prefix: `eu:` with the entry's id, `un:` with the United Nations record id, and `lt:` with the Service's subject id. Clearances, reports, report packs and entry fingerprints work with all three prefixes.

### Which lists are screened

The setting `SEPA_SANCTIONS_LISTS` names the imported lists, with the default `eu,un,lt`. The screening provider name stays `eu` for existing settings. The deployment check fails in production when one of the three lists is left out, or when a listed name is unknown.

### Screening order and the unavailable answer

Entries by hand are checked first, as today. Then every imported list that is fresh is searched, in the order European Union, United Nations, the Service. A hit on any of them is a hit. If none hits and any list is missing or too old, the answer is "unavailable". A hit is reported even while another list is too old, because the payment stops either way and the case should name the entry.

### Change detection

A new version is kept only when the entries changed. The importer compares a hash of the entries it read, not the file date. The United Nations file gets a new date every day, and the Service's publication number may stay the same after a correction.

### How the files are read

- **United Nations.** A person's name is made from the four name parts, without the placeholder "na". The name in the original script and aliases of low quality are weak names, so they hit only when the words are the same. Other aliases are strong. Birth dates become the same tokens the European Union list uses. A date given as approximate is marked as approximate, a range of years becomes a range, and a date given only as a note cannot be read, so it rules nobody out. The date of the last update of an entry is the latest of its update dates and its listing date.
- **The Service.** The importer accepts only an official, full publication. Every name of a subject is a strong name, also former names, because payments may still use them. A subject is skipped only when its status clearly says it was removed. The page link is followed only to the Service's own website over a secure connection.

### The lists entered by hand

An entry by hand gets a field that says which list it comes from. The choices are the Official Journal of the European Union, the Lithuanian national list, the Service's terrorism list, and another list. A case and a report name that list. The admin page says which people to enter from the national list and from the terrorism list.

### Watching the terrorism list page

A scheduled check reads the table of the Service's terrorism list page every hour. It keeps a hash of the table text. When the text changes, it opens a task in the exception queue and pages the person on call, so an officer updates the entries by hand. The first reading only stores the hash. A page that cannot be read is logged, and the person on call is paged once while it keeps failing. It does not stop payments, because the entries by hand stay in force.

### Paging the person on call

Each imported list has its own paging state. A failed import and a list that became too old are paged once per list, with the list's name and what to do.

## Approaches

1. **Each list as its own screening provider, combined in a wrapper.** This keeps each list separate but repeats the index and matching code three times. It was not chosen.
2. **One screening over every imported list, sharing the index and matching code (chosen).** The existing European Union screening becomes a screening over the configured lists. Each list has its own cached index.
3. **One merged list of all sources.** This hides which list an entry came from and makes one broken source spoil the others. It was not chosen.

## Left to the builder

- The names of the new classes, and how much of the European Union importer moves into the shared store.
- The exact words of the page texts and of the admin help, following the plain-language rules.

## After the final review

A fresh review of the whole branch on 2026-12-19 found these, and each is fixed with a test.

- The reference a customer's result is stored with names all three lists and the entries by hand. It is longer than the old column of 80 characters, so MySQL would have refused every customer check. The column now holds 190 characters, like the reference on the screening events, and a test on a real database stores such a reference.
- The United Nations list joins several names with a semicolon and adds acronyms in brackets. Each part is now a name of its own, also without the brackets, and the acronym is a weak name that hits only when the words are the same.
- The Lithuanian list writes the Latvian and Estonian legal forms (SIA, AS, OU) and the words "prekybos namai", which the name normaliser keeps. Each name is now also stored without them.
- The version id of the United Nations and Lithuanian lists no longer depends on the order of the entries, and a row that cannot be encoded stops the import.
- The terrorism list page opens a new task when it returns to a version whose task was already resolved. Only an open task of the same version stops a second one.
- The evidence pack and the entries by hand write birth dates in words. The advice on retiring an entry by hand depends on the list it comes from. The import and page check outputs are plain sentences, and the import says when nothing was imported because screening against the lists is off.

Left for later, as they change nothing a customer or the authority relies on today:

- The Lithuanian importer and the page check follow redirects to any host, and the size limit is checked after the download. The Service's own pages do not redirect today.
- A one-word listed company of seven letters or more (UAB „Valientė“) also hits inside a longer payee name, such as a person called Valiente. The common-word list was tuned on the European Union list only.
- A clearance on a list entry without an amendment date gets no fingerprint, so its yearly review is skipped. Every entry of the current Lithuanian file has a date.
