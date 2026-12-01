# Konzept: Beitragsstand nur noch aus der Buchungshistorie (Version 7.0)

Stand: 30.11.2026 · Ausgangsversion 6.13.0 · umgesetzt in 7.0.0 (Abschnitt 8) · Bezug: `docs/konzept-buchungshistorie.md`

## 1. Anlass

Seit der Buchungshistorie (6.x) steht jede Forderung als **Position je Mitglied, Beitragsrolle und Beitragsjahr** in
`<prefix>_plugin_membershipfee_bookings`. Daneben führt das Plugin weiter die alten **Arbeitsfelder im Profil**
(Beitrag, Beitragstext, Fälligkeit, Bezahlt, Sequenztyp). `BookingService::syncWorkFields()` hält sie nach jeder Änderung nach.

Die Felder kennen kein Beitragsjahr. Das Feld Beitrag ist die Summe *aller* offenen Positionen. Bezahlt ist *ein* Datum
je Mitglied. Am 30.11.2026 ist dadurch die Beitragsanalyse durcheinandergekommen: Eine Nachbuchung für 2026 stand im
Feld Beitrag, die Analyse für 2027 hat sie mitgezählt (`analyse_mem()`).

Dasselbe Muster gibt es an anderen Stellen: Zwei Quellen für denselben Stand, die auseinanderlaufen können. Für den
Fall „Beitrag von Hand im Profil geändert“ legt der Code deshalb eigene Ausgleichspositionen an
(„Beitrag (Profilfeld)“, „Korrektur Profilfeld Beitrag“).

## 2. Ziel und Grundsatz

- **Die Positionen sind die einzige Quelle.** Was ein Mitglied schuldet, was im Einzug ist, was bezahlt ist und wann,
  wird aus den Positionen (und Rechnungen) **berechnet**, nie gespeichert. Das entspricht der Regel der Buchhaltung:
  Salden werden nie gespeichert.
- Jede Auswertung kann **nach Beitragsjahr** filtern. **Auch der Einzug wirkt nur für das gewählte Beitragsjahr** (E10); Offenes aus anderen Jahren wird gemeldet, aber nicht mit eingezogen.
- Was zum **Mandat** gehört, bleibt im Profil: Mandatsreferenz, Mandatsdatum, IBAN, BIC, Kontoinhaber, `ORIG_*`
  (Mandatsänderung). Das sind Stammdaten des Mitglieds, keine Beitragsstände.
- Beide Buchungskreise werden gleich umgestellt: Mitgliedsbeitrag (`FEE…`) und Arbeitsdienst (`ADFEE…`).

## 3. Bestand: die Arbeitsfelder

Je Organisation (`<org>` = Organisations-ID) und Buchungskreis (`CollectionScope::field()`):

| Feld | Mitgliedsbeitrag | Arbeitsdienst | Inhalt heute | Wer schreibt |
|---|---|---|---|---|
| Beitrag | `FEE<org>` | `ADFEE<org>` | Summe offener Positionen (alle Jahre) | `syncWorkFields`, `delete_function` |
| Beitragstext | `CONTRIBUTORY_TEXT<org>` | `ADTEXT<org>` | Text aus offenen Positionen | `syncWorkFields`, `delete_function` |
| Fälligkeit | `DUEDATE<org>` | `ADDUEDATE<org>` | geplantes Einzugsdatum | `InvoiceService::setDueDate`, `paymethod.php`, `revertPaid`, `cancel`, `syncWorkFields`, `markPaid`, `delete_function` |
| Bezahlt | `PAID<org>` | `ADPAID<org>` | Datum der letzten Zahlung | `markPaid`, `revertPaid`, `syncWorkFields`, `delete_function` |
| Sequenztyp | `SEQUENCETYPE<org>` | `ADSEQUENCETYPE<org>` | FRST/RCUR/FNAL/OOFF | `InvoiceService::setDueDate`, `paymethod.php`, `markPaid`, `revertPaid`, `cancel`, `mandate_change.php` |

Gelesen werden die Felder in 29 Dateien (Abschnitt 6).

## 4. Zielmodell: woher kommt was

| Heute (Profilfeld) | Künftig (berechnet) |
|---|---|
| Beitrag | Summe der Positionen mit Status `offen` (+ `exportiert` für „im Einzug“), wahlweise je Beitragsjahr |
| Beitragstext | `ContributionPlanner::buildWorkFields()` aus den offenen Positionen (wie heute in `syncWorkFields`, nur ohne Speichern) |
| Bezahlt | Zustand je Mitglied und Beitragsjahr: *bezahlt*, wenn Positionen eingezogen sind und keine mehr offen oder exportiert sind. Datum = letztes `mfb_booking_date`. Daneben *teilweise bezahlt*, *im Einzug*, *offen*. |
| Fälligkeit | An der Rechnung (`mfi_due_date`, seit 6.6.0 ohnehin gesetzt), E1. Bei exportierten Positionen `mfb_due_date`. Ein Mitglied kann mehrere offene Rechnungen mit verschiedenen Einzugstagen haben. |
| Sequenztyp | Automatisch über `mf_auto_sequence_types()`: FRST bis zur ersten eingezogenen SEPA-Position mit dem aktuellen Mandat, danach RCUR. **Nach einem Bankwechsel FRST**, solange `ORIG_DEBTOR_AGENT = SMNDA` gesetzt ist (E5). Eine Abweichung von Hand (FNAL/OOFF) **an der Rechnung** (neue Spalte `mfi_sequence_type`). |

Neue zentrale Stelle: **`classes/Bookings/MemberAccount.php`** (Name offen). Sie liefert je Mitglied, Buchungskreis und
optional Beitragsjahr: offen, im Einzug, eingezogen, storniert, Bezahlt-Datum, Zustand, Text, Fälligkeit und Sequenztyp.
Es gibt eine **Massenabfrage** für Listen (eine SQL-Abfrage für alle Mitglieder, kein N+1). Die Rechenlogik ist frei von
Admidio-Klassen und mit PHPUnit getestet.

## 5. Offene Entscheidungen

| # | Frage | Vorschlag |
|---|---|---|
| E1 | Wo steht der Einzugstag (Fälligkeit)? | **Entschieden 30.11.2026: nur an der Rechnung** (`mfi_due_date`). In den SEPA-Einzug kommt, wer eine offene Rechnung mit Zahlart Lastschrift und Einzugstag hat – ohne Rechnung kein Einzug. **Neue Positionen nach dem Erstellen einer Rechnung kommen in eine weitere Rechnung** mit eigenem Einzugstag; eine bestehende Rechnung wird nicht erweitert (so arbeitet `InvoicePlanner::plan()` schon heute: nur offene Positionen ohne Rechnungsnummer). Erneuter Einzug nach Rücklastschrift: gleiche Rechnung, neuer Einzugstag an der Rechnung. |
| E2 | Profilfelder ganz löschen oder als reine Anzeige behalten? | **Entschieden 30.11.2026: ganz löschen** – sie haben neben den Positionen keinen eigenen Zweck. Im Profil zeigt die Registerkarte „Beiträge“ (`profile_addin.php`) die Positionen (nur für die Zugriffsrolle des Plugins), das Mitglied selbst sieht seinen Stand über die Kachel `membership_fee_overview.php` (T-F2). Vor dem Löschen eigene Admidio-Listen und Mailvorlagen prüfen (T-I4). |
| E3 | „Bezahlt“ je Beitragsjahr oder gesamt? | **Entschieden 30.11.2026: je Beitragsjahr.** Der Zustand wird nicht gespeichert, sondern aus den Positionen berechnet: *offen*, *im Einzug*, *teilweise bezahlt*, *bezahlt am …* (letztes `mfb_booking_date`), *–* (keine Forderung). Beitragszahlungen und Analyse zeigen das gewählte Beitragsjahr, dazu eine Spalte „offen aus anderen Jahren“, damit Nachforderungen nicht untergehen. Eine Nachforderung fürs Vorjahr setzt den laufenden Beitrag nicht mehr auf „offen“. |
| E4 | Sequenztyp von Hand (FNAL, OOFF) noch nötig? | **Entschieden 30.11.2026 (wie Vorschlag):** Standard automatisch (FRST bis zur ersten eingezogenen Lastschrift mit dem Mandat bzw. nach Bankwechsel, sonst RCUR); eine Abweichung von Hand bleibt möglich und steht **an der Rechnung** (`mfi_sequence_type`, T-A3), nicht mehr im Profil. Leer = automatisch. |
| E5 | Mandatsänderung mit Bankwechsel setzt heute FRST (`mandate_change.php`). | **Entschieden 30.11.2026: FRST bleibt** (einfacher Weg; seit dem SEPA-Regelwerk 2016 nehmen die Banken nach Bankwechsel FRST wie RCUR an). Kein neues Feld: FRST, solange `ORIG_DEBTOR_AGENT = SMNDA` gesetzt ist; `markPaid()` leert es nach dem ersten Einzug wie heute. |
| E6 | Beitragstext (Verwendungszweck) von Hand überschreiben? | **Entschieden 30.11.2026: nein.** Der Text wird immer aus den Positionen zusammengesetzt (Präfix + Positionstexte + ggf. Name bei abweichendem Kontoinhaber, `ContributionPlanner::buildWorkFields()`) und stimmt so immer mit der Rechnung überein. Ändern nur über den Text einer manuellen Position, solange sie auf keiner Rechnung steht. `recalculation_edit.php` ist nirgends mehr verlinkt und wird gelöscht. |
| E7 | Arbeitsdienst gleichzeitig umstellen? | **Entschieden 30.11.2026: ja.** Gleiche Klasse und gleiche Regeln, nur mit `CollectionScope::work()`; die Felder `ADFEE/ADTEXT/ADDUEDATE/ADSEQUENCETYPE/ADPAID` entfallen in denselben Etappen wie die des Mitgliedsbeitrags (Abschnitt G). |
| E8 | Was passiert mit „Löschen am Jahresende“ (`delete.php`)? | **Entschieden 30.11.2026: entfernen; was die Funktion erledigt hat, geschieht automatisch.** Profilfelder leeren entfällt (es gibt keine mehr). Bezahlt-Zustand und Sequenztyp werden berechnet, Einzugstag steht an der Rechnung, die Mandatsänderungsfelder `ORIG_*` leert `markPaid()` schon heute nach dem ersten Einzug. Offene Positionen alter Jahre werden **nicht** automatisch gelöscht oder storniert (keine stillen Ausbuchungen), sondern automatisch gemeldet: Spalte „offen aus anderen Jahren“ (E3) und neue Prüfung (T-F8). Ausbuchen nur gezielt per Storno/Nachlass an der Position. |
| E9 | Beitragsjahr umschalten, ohne die Einstellung für alle zu ändern | **Entschieden 30.11.2026:** Der Kassier soll Buchungen des aktuellen Jahres und des Folgejahres nebeneinander bearbeiten können. Jahresauswahl im Seitenkopf (wie Buchhaltung, `YearSelection`), gilt je Sitzung; `beitrag_jahr` im Setup ist nur noch der Startwert. **Das Jahr gilt je Buchungskreis:** Mitgliedsbeitrag = Beitragsjahr (wird im Voraus berechnet, z. B. im November 2026 für 2027), Arbeitsdienst = Leistungsjahr (wird nachträglich abgerechnet, z. B. im November 2026 für 2026). Beispiel Live-Instanz 30.11.2026: Rechnungen 2027-B-0001 und 2026-AD-0001 für dasselbe Mitglied. Siehe Abschnitt L. **Korrektur eines anderen Jahres:** oben auf das Jahr umschalten, korrigieren, zurückschalten – wirkt nur in der eigenen Sitzung; einzelne Positionen (Storno, Nachlass, Ändern) wirken ohnehin auf ihr eigenes Jahr, ohne Umschalten. |
| E10 | Einzug je Beitragsjahr; zwei Rechnungen eines Mitglieds mit demselben Einzugstag | **Entschieden 30.11.2026 (korrigiert 19:55):** Es bleibt bei Sammellastschriften (eine SEPA-Datei je Einzugstermin für alle Mitglieder), aber **nur mit Rechnungen des gewählten Beitragsjahres**. Innerhalb der Datei **wie bisher ein Posten je Mitglied und Einzugstag** (Summe der offenen Positionen des Jahres, alle Rechnungsnummern im Verwendungszweck); EndToEnd-ID unverändert. Nachforderungen rechnet der Kassier immer separat ab (eigener Einzugstag), der Fall „zwei Rechnungen am selben Tag“ ist damit die Ausnahme. |

## 6. TODO-Liste

Kennzeichen: **[L]** liest Felder, **[S]** schreibt Felder.

### A. Grundlagen

- [x] **T-A1** *(6.15.0, Beitrag/Text/Bezahlt)* Klasse `Bookings\MemberAccount` (oder `AccountState`): Zustand je Mitglied/Buchungskreis/Jahr aus Positionen und Rechnungen; Massenabfrage `forUsers(array $usrIds, ?int $year)`.
- [x] **T-A2** *(6.15.0, Beitrag/Text/Bezahlt)* Reine Rechenlogik (ohne Admidio) testen: offen/exportiert/eingezogen/storniert, Gutschriften (negative Beträge), Nachlass (`NACHLASS-…`), Teilzahlung, mehrere Jahre, Storno mit erneutem Einzug.
- [x] **T-A3** *(7.0.0)* Schema: Spalte `mfi_sequence_type` an der Rechnung (E4).
- [x] **T-A4** *(7.0.0)* Fälligkeit nur an der Rechnung (E1): `InvoiceService::setDueDate()` schreibt `mfi_due_date` (+ `mfi_sequence_type`) statt Profil.
- [x] **T-A5** *(7.0.0)* `CollectionScope`: `FIELD_FEE/TEXT/DUEDATE/PAID/SEQUENCETYPE` entfernen bzw. als veraltet markieren; `tests/CollectionScopeTest.php` anpassen.
- [x] **T-A6** *(6.15.0, Beitrag/Text/Bezahlt)* `list_members()` (`common_function.php`): Sonderfall `normalize_fee()` für `FEE<org>` entfernen.

### B. SEPA-Einzug

- [x] **T-B1** *(7.0.0)* `system/sepa_create.php` [L]: Kandidaten = offene Lastschrift-Rechnungen **des gewählten Beitragsjahres** mit Einzugstag statt `DUEDATE/FEE/PAID/SEQUENCETYPE`. Je Mitglied und Einzugstag ein Posten (E10), Betrag = offene Positionen des gewählten Jahres.
- [ ] ~~**T-B8**~~ entfällt (E10 korrigiert: EndToEnd-ID bleibt je Mitglied und Einzugstag).
- [ ] ~~**T-B9**~~ entfällt (ein Posten je Mitglied und Einzugstag).
- [x] **T-B10** *(7.0.0)* Vorabinformation (`pre_notification.php`) nur für Rechnungen des gewählten Jahres; Betrag = offene Positionen des Jahres.
- [x] **T-B2** *(7.0.0)* `system/sepa_export.php` [L]: Betrag = Summe der offenen Positionen **des gewählten Jahres** je Mitglied und Einzugstag, Text aus diesen Positionen, Fälligkeit/Sequenztyp aus der Rechnung. Positionen ohne Rechnung werden nicht eingezogen (Hinweis „erst Rechnung erstellen“).
- [x] **T-B3** *(7.0.0)* `system/sepa_export_pain.008.001.08.php` [L]: wie T-B2.
- [x] **T-B4** *(7.0.0)* `system/sepa_control_file.php` [L]: Spalte Beitragstext aus den Positionen.
- [x] **T-B5** *(7.0.0)* `BookingService::registerSepaExport()`: Ausgleich „Korrektur Profilfeld Beitrag“ entfällt. Betrag der Lastschrift ist genau die Summe der exportierten Positionen. `mfb_due_date`/`mfb_sequence_type` aus der Rechnung.
- [x] **T-B6** *(7.0.0)* `mf_sepa_duedate_overview()` (`common_function.php`) [L] und Fälligkeitsübersicht in `system/membership_fee.php` (Zeilen 60–100) [L]: Fälligkeiten und FRST/RCUR/FNAL/OOFF-Zählung aus Rechnungen.
- [x] **T-B7** *(7.0.0)* `system/runs.php`: prüfen, dass nichts mehr am Profil hängt (nutzt `mf_sepa_duedate_overview`).

### C. Rechnungen und Vorabinformation

- [x] **T-C1** *(7.0.0)* `classes/Invoices/InvoiceService.php` [L/S]: `userData()` liest die Fälligkeit nicht mehr aus dem Profil, `setDueDate()` schreibt an die Rechnung (T-A4).
- [x] **T-C2** *(7.0.0)* `system/paymethod.php` [L/S]: Verschieben SEPA ↔ Überweisung setzt bzw. leert die Fälligkeit an der Rechnung statt im Profil.
- [x] **T-C3** *(7.0.0)* `system/pre_notification.php` [L]: SQL-Filter über `usd_value` der Fälligkeit (Zeilen 100–125, 545–565) und Spalten (Zeilen 215–230) auf Rechnungen/Positionen umstellen.
- [x] **T-C4** *(6.15.0, Beitrag/Text/Bezahlt)* `system/pre_notification_export.php` [L]: Fälligkeit, Beitrag, Text berechnet.
- [x] **T-C5** *(6.15.0, Beitrag/Text/Bezahlt)* `system/bill_export.php` [L]: Beitrag und Text berechnet (Summe ebenso).
- [x] **T-C6** *(6.15.0, Beitrag/Text/Bezahlt)* `replace_emailparameter()` (`common_function.php`) [L]: Platzhalter `#fee#`, `#due_day#`, `#membership_fee_text#` berechnet befüllen. Die Mailtexte selbst bleiben unverändert.
- [x] **T-C7** *(7.0.0)* `system/bill.php`: prüfen, ob nach T-C1 noch etwas an den Feldern hängt.

### D. Zahlungen, Storno, Neuberechnung

- [x] **T-D1** *(7.0.0)* `BookingService::syncWorkFields()` [S] entfällt. Ebenso die Aufrufe in `applyOps()`, `markPaid()` und `cancel()`.
- [x] **T-D2** *(7.0.0)* `BookingService::markPaid()` [L/S]: Bei Zahlung ohne SEPA wird nicht mehr gegen das Profilfeld Beitrag ausgeglichen; eingezogen werden die offenen Positionen. Teilzahlung entscheiden (eigener Fall oder Nachlass).
- [x] **T-D3** *(7.0.0)* `BookingService::revertPaid()` [L/S]: Das Bezahlt-Datum kommt aus `mfb_booking_date`, das Wiederherstellen der Profilfelder entfällt. `ORIG_*` wie bisher.
- [x] **T-D4** *(7.0.0)* `BookingService::cancel()` [S]: Fälligkeit leeren bzw. neu setzen an der Rechnung. FRST nach zurückgegangener Erstlastschrift ergibt sich automatisch (T-A1/E4).
- [x] **T-D5** *(7.0.0)* `system/payments.php` [L]: Filter „mit/ohne Bezahlt-Datum“ (SQL über `usd_value`, Zeilen 190–215) auf den Zustand umstellen; Spalten statt Profilfeldern; „Datum speichern/löschen“ ruft nur noch `markPaid`/`revertPaid`.
- [x] **T-D6** *(6.15.0, Beitrag/Text/Bezahlt)* `system/recalculation.php` [L]: „Beitrag vorher“ aus den offenen Positionen.
- [x] **T-D7** *(7.0.0)* `system/recalculation_edit.php` löschen (E6, nirgends verlinkt), ebenso `unset($_SESSION['pMembershipFee']['recalculation_user'])` in `membership_fee.php` und die Sprachtexte `PLG_MEMBERSHIPFEE_FEE_PREVIOUS`, `…_CONTRIBUTORY_TEXT_PREVIOUS`, `…_CONTRIBUTORY_TEXT_NEW`, falls sonst unbenutzt.
- [x] **T-D8** *(7.0.0)* Konstanten `LABEL_PROFILE_FEE`/`LABEL_PROFILE_CORRECTION`: nur noch für vorhandene Positionen anzeigen, keine neuen anlegen.

### E. Mandate

- [x] **T-E1** *(7.0.0)* `system/mandate_change.php` [S]: Zeile `SEQUENCETYPE = FRST` entfällt; FRST ergibt sich aus `ORIG_DEBTOR_AGENT = SMNDA` (E5), das schon heute gesetzt wird. In `MemberAccount` bzw. `mf_auto_sequence_types()` diese Regel ergänzen und testen.
- [x] **T-E2** *(6.15.0, Beitrag/Text/Bezahlt)* `system/create_mandate_id.php` [L]: Auswahl „Mitglieder mit Beitrag“ = Mitglieder mit offenen Positionen.
- [x] **T-E3** *(6.15.0, Beitrag/Text/Bezahlt)* `check_mandate_management()` (`common_function.php`) [L]: wie T-E2.
- [x] **T-E4** *(7.0.0)* `system/mandates.php` und `system/membership_fee.php` (Mandatsreferenz-Einstellungen, Zeilen 1125–1140): Ausschlussliste der Profilfelder bereinigen.

### F. Anzeigen und Auswertungen

- [x] **T-F1** *(6.15.0, Beitrag/Text/Bezahlt)* `analyse_mem()` (`common_function.php`) [L] und `system/analysis.php`: je Beitragsjahr aus Positionen (mit/ohne IBAN, Beitrag, bezahlt, offen). **Behebt den Anlass.**
- [x] **T-F2** *(6.15.0, Beitrag/Text/Bezahlt)* `system/membership_fee_overview.php` [L] (Kachel für das Mitglied selbst): Beitrag, Text, Bezahlt, Fälligkeit berechnet.
- [x] **T-F3** *(7.0.0)* Spaltenkonfiguration `columnconfig` (`system/configdata.php`, Zeilen 150–175): `payments_fields`/`duedates_fields` enthalten die Profilfelder. Feste berechnete Spalten einführen und gespeicherte Konfigurationen beim Upgrade bereinigen.
- [x] **T-F4** *(7.0.0)* „Löschen am Jahresende“ ganz entfernen (E8): `system/delete.php`, `system/delete_function.php`, Menüeintrag in `system/membership_fee.php` (Zeile 1546, `'link' => 'delete.php'`), Sprachtexte `PLG_MEMBERSHIPFEE_DELETE…`, Hilfe/Doku. Alte Links auf `delete.php` auf die Übersicht umleiten.
- [x] **T-F8** *(7.0.0)* Neue Prüfung (Menü 1.0 Prüfungen, Muster `classes/Checks/OneTimeRoleCheck.php`): **offene oder exportierte Positionen aus früheren Beitragsjahren** je Mitglied mit Betrag, Rechnung und Alter; Hinweis auf Storno/Nachlass. Ersetzt das bisherige Leeren am Jahresende.
- [ ] **T-F9** Prüfen, dass alles, was `delete_function.php` bisher erledigt hat, ohne sie stimmt: Bezahlt (berechnet), Fälligkeit (Rechnung), Sequenztyp (berechnet), `ORIG_*` (`markPaid()`), offene Positionen (T-F8). Test: Jahreswechsel ohne Löschen, neues Jahr neu berechnen, Vorjahr bleibt korrekt.
- [x] **T-F5** *(7.0.0)* `delete_without_BEITRAG()` / `delete_with_BEZAHLT()` (`common_function.php`) [L]: werden nirgends mehr aufgerufen, entfernen.
- [x] **T-F6** *(7.0.0)* Prüfungen (`classes/Checks`, Menü 1.0) auf Profilfeld-Bezüge durchsehen.
- [ ] **T-F7** Profil-Addin (`profile_addin.php`, `ProfileAddin`): Stand je Beitragsjahr (offen, im Einzug, bezahlt am) über der Positionsliste anzeigen, ersetzt die Profilfelder im Profil (E2).

### G. Arbeitsdienst

- [x] **T-G1** *(7.0.0)* `classes/Work/WorkProfileFields.php`: `ADFEE/ADTEXT/ADDUEDATE/ADSEQUENCETYPE/ADPAID` nicht mehr anlegen, beim Upgrade entfernen.
- [ ] **T-G2** Alle Punkte B–F mit `CollectionScope::work()` testen (Einzug, Rechnung, Zahlung, Analyse).

### H. Installation, Konfiguration, Deinstallation

- [x] **T-H1** *(7.0.0)* `system/install_db.php`: die Arbeitsfelder nicht mehr anlegen.
- [x] **T-H2** *(7.0.0)* `ConfigTable` (Zeilen 285–295): Prüfliste der Profilfelder ohne die Arbeitsfelder.
- [x] **T-H3** *(7.0.0)* `system/uninstall.php`: alte Felder weiterhin mit entfernen (für Installationen vor 7.0).

### I. Umstellung bestehender Installationen

- [x] **T-I1** *(6.15.0, Beitrag/Text/Bezahlt)* **Abgleichbericht** vor der Umstellung (eigener Menüpunkt oder Prüfung): je Mitglied Profilfeld gegen berechneten Wert für Beitrag, Bezahlt, Fälligkeit, Sequenztyp; Abweichungen auflisten.
- [ ] **T-I2** Abweichungen übernehmen: Beitrag im Profil ohne passende Positionen → manuelle Position anlegen (wie heute „Beitrag (Profilfeld)“); Fälligkeit im Profil ohne Rechnung → Hinweis.
- [x] **T-I3** *(7.0.0)* Umstellung nur **ohne laufenden Einzug** zulassen (keine Positionen `exportiert`), sonst Hinweis und Abbruch.
- [x] **T-I4** *(7.0.0)* Admidio-Listen (`adm_list_columns`) und eigene Mailvorlagen auf die Feld-IDs prüfen und melden, bevor die Felder gelöscht werden.
- [x] **T-I5** *(7.0.0)* Felder ganz löschen (E2, beide Buchungskreise, alle Organisationen): Werte in `adm_user_data` und die Felddefinitionen in `adm_user_fields`. Die Änderungshistorie in `adm_log_changes` bleibt.
- [ ] **T-I6** Probe auf der Backup-Instanz: Abgleichbericht ohne Abweichung, kompletter Durchlauf Neuberechnung → Rechnung → Vorabinformation → SEPA-Datei → eingezogen → Storno → erneuter Einzug, für beide Buchungskreise. SEPA-XML vorher/nachher vergleichen.

### J. Andere Plugins

- [ ] **T-J1** **winner-import**: prüfen, ob der Mitgliederimport `FEE/PAID/DUEDATE…` schreibt. Der Journalimport lässt die Profilfelder laut Konzept unverändert.
- [ ] **T-J2** **buchhaltung** (`Repository\MembershipFeeSource`): liest nur Rechnungen und Positionen, kein Handlungsbedarf. Gegenprüfen.
- [ ] **T-J3** **WpUserSync** / `WorkHoursApi`: prüfen, dass nichts an `AD…`-Feldern hängt.

### L. Beitragsjahr umschalten (E9)

Stand 6.14.0 (30.11.2026): Beitragsjahr je Sitzung (`mf_selected_year()`, Parameter `mf_year`, Klasse `Bookings\YearChoice`), Schaltflächen auf allen Seiten des Mitgliedsbeitrags und auf den gemeinsamen Einzugsseiten im Buchungskreis Mitgliedsbeitrag. Arbeitsdienst-Seiten merken das gewählte Leistungsjahr (`mf_work_page_year()`); ohne Wahl bleibt jede Seite bei ihrem Startjahr (Erfassen/Sollstunden: laufendes Jahr, Abrechnen: Regel bis 30.06. Vorjahr). Gespeicherte SEPA-Dateien: Aufbewahrung nach Kalenderjahr (laufendes und Vorjahr), damit eine Jahreswahl keine Dateien löscht. **Noch nicht:** Auf den gemeinsamen Einzugsseiten im Buchungskreis Arbeitsdienst gibt es keine Jahreswahl; der Seitenkopf zeigt dort weiter die Jahre der offenen AD-Positionen, weil diese Seiten alle offenen Positionen verarbeiten (folgt mit T-L3/T-L7).

- [x] **T-L1** *(6.14.0)* `getContributionYear()` (`common_function.php`): gewähltes Jahr aus der Sitzung (bzw. Parameter `jahr`), sonst `beitrag_jahr`, sonst laufendes Jahr. Gültig: aktuelles Jahr, Folgejahr und alle Jahre mit Positionen.
- [x] **T-L2** *(6.14.0)* Jahresauswahl als Schaltflächen wie beim Arbeitsdienst („Leistungsjahr: 2027 | 2026 | 2025“, vorhandene Funktion `mf_year_switch_html()`), auf allen Seiten des Mitgliedsbeitrags unter dem Seitentitel („Beitragsjahr: 2028 | 2027 | 2026 …“: Folgejahr, Startjahr, Vorjahr und alle Jahre mit Positionen). Anders als beim Arbeitsdienst (`?year=` gilt nur für die Seite) wird die Wahl **in der Sitzung gespeichert** und gilt seitenübergreifend, bis umgeschaltet wird oder die Sitzung endet; Arbeitsdienst-Seiten auf dasselbe Verhalten umstellen. **Je Buchungskreis ein eigenes gewähltes Jahr** (heute schon sichtbar: „Mitgliedsbeitrag 2027“ / „Arbeitsdienst 2026“).
- [x] **T-L6** *(6.14.0)* Startwerte je Buchungskreis (entschieden 30.11.2026, **keine zweite Einstellung**): Mitgliedsbeitrag = Einstellung `beitrag_jahr` („Beitragsjahr beim Start“, einmal im Jahr bewusst umstellen), sonst laufendes Jahr. Arbeitsdienst = vorhandene Regel aus `work_billing.php` (bis 30.06. Vorjahr, danach laufendes Jahr) – als gemeinsame Funktion für alle Arbeitsdienst-Seiten und den Seitenkopf; `mf_collection_year_label()` errechnet das Jahr dann nicht mehr aus offenen Positionen. Bezeichnung in der Oberfläche: „Beitragsjahr“ bzw. „Leistungsjahr“.
- [ ] **T-L7** Beitragszahlungen und Analyse: „offen aus anderen Jahren“ nur innerhalb desselben Buchungskreises; beide Buchungskreise zusammen nur in der Mitgliedersicht (Profil-Registerkarte, Kachel), dort mit Jahr und Buchungskreis je Zeile.
- [ ] **T-L3** Alle Nutzer von `getContributionYear()`/`getContributionYearCondition()` prüfen (22 Stellen in `analysis.php`, `booking_edit.php`, `booking_overview.php`, `individualcontributions.php`, `mandates.php`, `membership_fee.php`, `payments.php`, `pre_notification.php`, `recalculation.php`, `BookingService`, `common_function.php`): Wo eine **Position oder Rechnung** schon ein Jahr hat, deren Jahr nehmen statt des gewählten (z. B. `registerSepaExport()`, `markPaid()` Ausgleichsposition, Storno).
- [ ] **T-L4** Neuberechnung, Rechnungen, Vorabinformation und SEPA-Datei für das gewählte Jahr testen, während ein anderer Benutzer ein anderes Jahr gewählt hat.
- [x] **T-L5** *(6.14.0)* Setup: Feld „Beitragsjahr“ umbenennen in „Beitragsjahr beim Start“ mit Hilfetext.

### K. Doku und Version

- [ ] **T-K1** `docs/konzept-buchungshistorie.md`: Absatz „Profilfelder bleiben als Arbeitsfelder“, Tabelle „Lebenszyklus“ (Spalte Profilfelder) und Abschnitt „Abweichungen im Profilfeld Beitrag“ anpassen.
- [ ] **T-K2** `docs/datenstruktur.md`, `docs/arbeitsdienst.md`, `docs/documentation-de.html`.
- [ ] **T-K3** Sprachdateien (`languages/*.xml`): Hinweistexte, die auf die Einträge Beitrag/Bezahlt verweisen (z. B. `PLG_MEMBERSHIPFEE_MEMBERS_CONTRIBUTION_DESC`, `PLG_MEMBERSHIPFEE_ANALYSIS_WORK_DESC`).
- [x] **T-K4** *(7.0.0)* README „Change history“ und `system/version.php` auf **7.0.0** (inkompatibel: Profilfelder entfallen).

## 7. Vorgehen (entschieden 30.11.2026: zwei Schritte auf der Live-Instanz)

1. **6.14.0 – Jahresauswahl** (Abschnitt L): erledigt.
2. **6.15.0 – Lesen umstellen + Abgleichbericht** (umgesetzt 30.11.2026, auf der Backup-Instanz eingespielt): Beitrag, Beitragstext und Bezahlt-Zustand werden überall aus den Positionen
   berechnet (`Bookings\MemberAccount`). Die Profilfelder werden weiter geschrieben, aber dafür nicht mehr gelesen.
   **Fälligkeit und Sequenztyp** lesen die Seiten in 6.15 noch aus dem Profil, weil ihr neuer Platz (die Rechnung, E1/E4) erst mit
   7.0 vollständig geschrieben wird. Neue Prüfung **„Profilfelder ↔ Buchungshistorie“** (T-I1) unter 1.0 Prüfungen zeigt jede
   Abweichung. Mit 6.15 läuft auf der Live-Instanz **ein echter Einzug** (Beiträge 2027). Umsetzung: `list_members()` ersetzt die drei Felder durch `mf_work_values()`; direkte Leser (Kachel, Exporte, Mailplatzhalter, Vorabinformation) nutzen `mf_work_value()`; Beitragszahlungen filtern nach dem berechneten Stand; `markPaid()` legt keine Ausgleichsposition gegen das Profil mehr an. Der Einzug bleibt in 6.15 über alle Jahre (E10 erst mit 7.0).
3. **7.0.0 – Schreiben einstellen und Felder entfernen** (Etappen 2 und 3 zusammen). Entschieden 30.11.2026: Weil mit dem Plugin noch nie ein echter Einzug lief, startet der erste echte Einzug (2027) gleich mit 7.0; Entwicklung auf Branch `v7`, Test auf der Backup-Instanz, vor dem Hochladen zur Bank Abgleich der SEPA-Datei mit Rechnungen und Analyse. Fälligkeit und Sequenztyp an der Rechnung, `syncWorkFields` entfällt, Umstellungsassistent löscht die Felder.

Die Backup-Instanz ersetzt die Live-Phase nicht (dort läuft kein echter Einzug); jede Version wird dort vorher einmal durchgeklickt.

## 8. Umsetzung 7.0.0 (30.11.2026, Branch `v7`)

- **Berechnete Spalten:** `list_members()` liefert Beitrag, Beitragstext, Fälligkeit, Sequenztyp und Bezahlt beider Buchungskreise
  unter den bisherigen Schlüsseln (`FEE<org>`, `DUEDATE<org>`, …, `CollectionScope::field()`), aber ohne Profilfeld
  (`mf_computed_field_names()`, `mf_overlay_work_fields()`, `mf_work_values()`). Alles bezieht sich auf das gewählte Jahr des Buchungskreises.
- **Lastschrift** (`MemberAccount::debit()`, getestet): offene Positionen auf Lastschrift-Rechnungen mit Einzugsdatum; je Mitglied ein
  Posten zum frühesten Einzugsdatum mit allen Rechnungen dieses Datums; Sequenztyp von Hand an der Rechnung (`mfi_sequence_type`), sonst
  FRST bei `ORIG_DEBTOR_AGENT = SMNDA` bzw. bis zur ersten eingezogenen Lastschrift mit dem Mandat, sonst RCUR. Positionen ohne Rechnung,
  auf Überweisungsrechnungen oder mit späterem Einzugsdatum bleiben offen. `mf_sepa_debits()` liefert die Lastschriften des Jahres für
  SEPA-Block, SEPA-Erzeugung und beide Exportformate; `registerSepaExport()` exportiert genau diese Positionen (ohne Ausgleichsposition)
  und bricht ab, wenn sie sich inzwischen geändert haben. Verwendungszweck: „Rechnung(en) <Nummern> <Text>“.
- **Vorabinformation:** Tabelle Lastschrift aus den Lastschriften des Jahres bzw. dem laufenden Einzug (`collection` in `mf_work_values()`),
  Überweiser nur mit Rechnungen des Jahres; Mailplatzhalter `#fee#`, `#due_day#`, `#membership_fee_text#` und der Export ebenso.
- **Rechnungen:** Einzugsdatum und Sequenztyp der Seite stehen an jeder neuen Lastschrift-Rechnung; ohne Einzugsdatum keine
  Lastschrift-Rechnung (Grund „duedate“). „Vorhandene Einzugsdaten überschreiben“ entfällt. Verschieben (Zahlart) und Storno mit erneutem
  Einzug setzen das Einzugsdatum an der Rechnung.
- **Keine Profil-Schreibzugriffe** mehr: `syncWorkFields()` entfällt; `markPaid()` (Beitragszahlungen: nur gewähltes Jahr) leert nach einem
  SEPA-Einzug nur noch `ORIG_*`; `revertPaid()` stellt nur `ORIG_*` wieder her; `mandate_change.php` setzt keinen Sequenztyp mehr.
- **Beitragszahlungen:** nur das gewählte Jahr, Hinweis „offen aus anderen Jahren“ je Mitglied.
- **Entfallen:** „Löschen am Jahresende“ (`delete.php`, `delete_function.php` und `recalculation_edit.php` leiten nur noch um),
  Anlage der Felder in `install_db.php`, `WorkProfileFields` (nur noch Sollstunden), Kategorie „Mitgliedsbeitrag“.
- **Neue Prüfung** „Offene Positionen früherer Jahre“ (`Checks\OldOpenPositionsCheck`, getestet). Der Abgleich Profilfelder ↔ Buchungshistorie
  erscheint nur noch, solange die alten Felder existieren.
- **Umstellung** (`system/migration.php`, Einstellungen → „Umstellung auf 7.0“, nur solange alte Felder da sind): zeigt Felder mit Anzahl
  Werte, sperrt bei laufendem Einzug, zeigt den Abgleich und Admidio-Listen mit diesen Spalten; löscht die Felder der Organisation mit
  `ProfileField::delete()`, die leere Kategorie und die Spalten in den Ansichtsdefinitionen. T-I2 (automatisch Positionen anlegen) ist
  nicht umgesetzt: Abweichungen klärt der Kassier gezielt.
- **Gemeinsame Einzugsseiten** zeigen jetzt auch im Buchungskreis Arbeitsdienst die Jahreswahl (Leistungsjahr).
- Offen: T-L7 (Analyse „offen aus anderen Jahren“), T-F7 (Stand je Jahr im Profil-Addin), T-J1–T-J3 (andere Plugins prüfen), T-I6 (Probe).
