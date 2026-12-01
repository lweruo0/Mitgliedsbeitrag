# Mitgliedsbeitrag / Membership fee
Membership fee calculates membership fees based on a member's role affiliations.

Membership fee is a plugin for the online membership management system Admidio (https://www.admidio.org) and cannot be used without it.

Contribution recalculation uses the full configured role fee for every member of a contribution role in the contribution year. Family roles and prorated fees are not supported.

Since version 6.4.0 the plugin includes the work service (Arbeitsdienst): target hours per member (profile field), recording of work entries with its own access right, a yearly overview and a separate billing and SEPA collection run for the replacement fee. See `docs/arbeitsdienst.md` (German).

Since version 6.12.0 the recalculation (Beiträge berechnen) has a member selection next to the role selection, e.g. to calculate a new member in advance so it is not forgotten for the next collection. Since version 6.13.0 the same member selection is available when billing the work service (Arbeitsdienst abrechnen).

Since version 7.0.0 (incompatible) the profile fields contribution, contribution text, due date, sequence type and paid date of both collections (membership fee and work service) are no longer used: all values are calculated from the booking history, and the collection date and a manually chosen sequence type are stored on the invoice (otherwise FRST until the first collected debit with the mandate or after a change of bank, then RCUR). Collection works per selected contribution or service year: a SEPA file only contains direct debit invoices of that year (one item per member and collection date, all invoice numbers in the remittance information); open items of other years are reported under 1.0 Prüfungen ("Offene Positionen früherer Jahre") and in the payments list. "Löschen am Jahresende" is gone. After updating, delete the former profile fields under Einstellungen → Umstellung auf 7.0 (`system/migration.php`); first finish any running collection. See `docs/konzept-ohne-profilfelder.md` (German).

Since version 6.15.1 cancelled items can still get a comment, and manually created items that are in no SEPA file and on no invoice (paid without SEPA file or cancelled) can be deleted as wrong bookings.

Since version 6.15.0 contribution, contribution text and paid state are calculated from the booking history (class `Bookings\MemberAccount`) instead of being read from the profile fields; the analysis shows the selected year.

Since version 6.14.0 the contribution year is chosen at the top of the membership fee pages (buttons like the service year of the work service) and applies to the current session only; the setting is now just the year the plugin starts with, so switching to last year to correct a booking no longer changes the year for other users. The service year chosen on the work service pages is kept for the session as well. Stored SEPA files are kept for the current and the previous calendar year. See `docs/konzept-ohne-profilfelder.md` (German), section L.

Since version 6.10.0 every work entry has a status (registered, attended, excused, unexcused); only attended entries have hours and count as done.

Since version 6.5.0 invoices get fixed numbers (`2026-B-0012`, `2026-AD-0003`) under 2.0 Rechnungen erstellen (which also sets the collection date for direct debit payers since 6.6.0, replacing the former due date step) and are sent under 2.1 Rechnungen versenden; PDF output via wp-tc-lib-pdf, see `docs/konzept-rechnungen-pdf.md` (German).

Since version 6.2.0 the generated SEPA XML file is stored with its collection run (current contribution year only), can be downloaded again and shared with the treasurer via a protected, expiring download link sent by email.

Since version 6.1.0 every contribution is stored as a booking item per member, role and contribution year
(booking history). The recalculation skips roles that have already been collected in the contribution year,
charges only the difference within contribution groups (e.g. passive → active) and supports manual items
(e.g. return debit fees). SEPA files are recorded as collections that can be marked as collected with one click;
returned debits are cancelled in the member's history. See `docs/konzept-buchungshistorie.md` (German).

Online documentation is available here: https://www.admidio.org/dokuwiki/doku.php?id=de:plugins:mitgliedsbeitrag#mitgliedsbeitrag

## Change history
The [change history](https://www.admidio.org/dokuwiki/doku.php?id=de:plugins:mitgliedsbeitrag#aenderungshistorie) provides detailed information about the bug fixes and improvements in each version.
