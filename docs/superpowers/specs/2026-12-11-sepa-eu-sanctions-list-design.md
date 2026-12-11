# SEPA screening against the EU consolidated sanctions list

Owner approval: 2026-12-11 (Marijus, "yes" to the approach and to the rule for similar names).

## Why

SEPA screening has a contract (`SepaScreening`) and a made-up list for the demo. A company that runs FinAegis needs a real list. Dow Jones needs a licence that we do not have. The owner asked for a free source.

## Approaches

1. **Our own importer of the official EU list (chosen).** The European Commission publishes the Financial Sanctions Files as XML 1.1. A public download link works without an account: `https://webgate.ec.europa.eu/fsd/fsf/public/files/xmlFullSanctionsList_1_1/content?token=dG9rZW4tMjAxNw`. We store the names in our database and match them ourselves. It is free and fast, and it does not depend on a third-party service at payment time. The cost is that matching quality is ours to own.
2. A hosted matching service such as OpenSanctions. Its data licence is non-commercial, so a company would have to pay. It would also add a network call inside the instant payment's ten seconds.
3. Dow Jones. It needs a licence and access that the owner does not have.

## What the file looks like (checked 2026-12-11)

- About 26 MB. Root `<export xmlns="http://eu.europa.ec/fpi/fsd/export" generationDate="..." globalFileId="240538">`.
- 6,443 `<sanctionEntity logicalId=".." euReferenceNumber="EU.27.28" ...>`: 4,593 persons and 1,850 enterprises (`<subjectType code="person|enterprise">`).
- 31,572 `<nameAlias wholeName=".." strong="true|false" nameLanguage="..">`. Up to 145 per entity. No empty `wholeName`. Many are in Cyrillic, Greek or other scripts. The longest is 245 characters.

## Decisions

- **Import.** `sepa:sanctions-import` downloads the file, or reads `--file=`. It streams the XML with `XMLReader` and `LIBXML_NONET`. Each import is written as a new list. The new list becomes active only when the whole file has been read and it holds at least `min_entities` (1,000) subjects. A broken or truncated file never replaces the active list. A file with the same `globalFileId` as the active list changes nothing, except that it records the time of the check. The previous list is kept, and older lists are deleted. The schedule runs it every three hours while SEPA is on with the `eu` provider.
- **Freshness.** If the last successful check of the list is older than `max_age_hours` (48), screening answers `unavailable`. The existing gate then refuses an outgoing payment and rejects an incoming one. A list that cannot be refreshed must not quietly keep passing payments.
- **Matching.** Names are normalised the same way on both sides: transliterated to Latin letters, upper case, punctuation removed, and legal-form words and titles dropped. A subject is a hit when any listed name:
  1. has the same words in any order (strong and weak names); or
  2. has at least two words, is a strong name, and all its words appear in the subject's name ("Mr Saddam Hussein Al Tikriti" hits "Saddam Hussein Al-Tikriti"); or
  3. is a strong name that holds every word of a subject name of at least two words. A payment often carries only the first name and the surname ("Vladimir Putin" against the listed "Vladimir Vladimirovich Putin"). This rule was added after a check against the real list on 2026-12-11, where that name passed without it; or
  4. is a strong name that is at least 85% alike to the subject's name, with the words sorted on both sides. **This is the owner's rule: a similar name counts as a hit.** The money is frozen, and an operator releases it after checking.

  A one-word listed name hits only an identical one-word subject, so a common word does not hit everyone. Weak names (`strong="false"`) hit only through rule 1. Rules 1 to 3 compare whole words, so a spelling difference inside a word ("Sergey" and "Sergei") is caught only by rule 4 when the whole names are alike.
- **Answer.** `ScreeningResult::hit('EU consolidated sanctions list', '<wholeName> (<euReferenceNumber>)')`. An empty subject name is `unavailable`. With no active list, the answer is also `unavailable`.
- **Speed.** The normalised names of the active list are cached per list id. One check must finish well inside the gate's 2,000 ms budget. A test with 32,000 names checks this.
- **Operations.** The provider name is `eu` (`SEPA_SCREENING_PROVIDER=eu`). The URL comes from `SEPA_EU_SANCTIONS_URL`, which defaults to the public link above. The token in it is public, not a secret. `ops:verify-env` fails when the provider is `eu` and there is no active list or the list is stale.
- **Source credit.** The data comes from the European Commission. The command output and the documents name it as the source.

## Non-goals

- Other lists (United Nations, United States, United Kingdom). Each can be added later as another import source.
- Checking birth dates, countries or identity numbers. Payment messages do not carry them reliably.
- Switching the demo to the real list. The demo keeps the made-up list, so visitors can still try a hit with "SANCTIONED PERSON".
- Any change to what happens after a hit. That stays as built in v7.20.2: an incoming payment is frozen, and an outgoing one is refused.

## Changes after the final review (2026-12-11)

A review against the real list found misses and false hits. The rules now work as follows.

- Cyrillic is transliterated the Russian way, which gives the spellings payments use: "Mishustin" instead of "Misustin". Apostrophes are removed instead of splitting a word.
- Words count as alike when they are equal, or when they have five or more letters and differ by one letter. Words of eight or more letters may differ by two. This catches "Yevgeny" against "Yevgeniy" and "Wladimir" against "Vladimir".
- The rule for a name without the patronymic now applies to persons only. The payment name must also hold the first and last word of the listed name. Two common words from the middle of a long name no longer hit.
- One-letter words and repeated words do not count.
- Screening keeps a word index and checks only the listed names that share a word close to the payment name.
- A failed import and an unavailable screening each write a critical log line.

Measured against the real list:

| Common names tested | Hits |
|---|---|
| Lithuanian and Polish | 0 of 288 |
| English, German, Southern European and East Asian | 1 to 5 of about 140 per group |
| Russian | 109 of 306 |
| Arabic and Turkish | 60 of 204 |

Most of these hits are real listed people with the same name.

- Exact one-word names such as ESO, AMD and HM hit.
- Known names that still pass are Lithuanian and German forms with two letters changed in a short word ("Putinas", "Lawrow"), a lone initial ("V. Putin"), and a company named in a longer phrase ("Sberbank of Russia").
