# Konzept: Stornorechnungen (Version 7.0)

Stand: 01.12.2026 · umgesetzt in 7.0.0 (Branch `v7`) · Gegenstück in wp-tc-lib-pdf: `PdfRechnungBase::prepareStorno()`,
Templates `adm_storno_beitrag` und `adm_storno_arbeitsdienst`

## Anlass

Bis 7.0 hat ein Storno die Rechnung selbst verändert: Bei Teilstornos wurde das Rechnungs-PDF neu erzeugt (andere
Positionen, anderer Betrag), bei ganzen Rechnungen entstand eine zweite Fassung `rechnung_<nr>_storniert.pdf`. Ein
versandter Beleg soll sich aber nicht mehr ändern. Außerdem sollen Mitglieder ihre Rechnungen künftig auf der
WordPress-Seite abrufen können; dort müssen Rechnung und Storno eindeutig nebeneinander stehen.

## Regeln

- Eine **Stornorechnung** ist ein eigener Beleg mit eigener Nummer: `<Jahr>-BS-<nnnn>` (Mitgliedsbeitrag) bzw.
  `<Jahr>-ADS-<nnnn>` (Arbeitsdienst). Jahr = Jahr der stornierten Rechnung, laufende Nummer je Jahr und Kreis.
- Sie entsteht beim Speichern des Stornos, **je Rechnung eine**, für alle Positionen dieser Rechnung, die dabei
  endgültig storniert werden (`CancellationPlanner::plan()`):
  - Storno in der Buchungshistorie bzw. Einzugsübersicht (`BookingService::cancel()`),
  - „Erlassen“ einer ganzen Position (`waive()` mit Restbetrag 0): Position und ihre bisherigen Nachlässe,
  - „Reduzieren“ (Nachlass): Stornorechnung über den erlassenen Betrag; die negative Nachlass-Position trägt die
    Stornonummer,
  - „Nachlass zurücknehmen“: Stornorechnung über den negativen Nachlass (der Betrag steigt wieder).
- **Keine** Stornorechnung bekommen: Positionen ohne Rechnungsnummer, Positionen mit **„Erneut einziehen“** (die
  Forderung bleibt auf derselben Rechnung), Positionen, die schon auf einer Stornorechnung stehen.
- Die **Rechnung bleibt unverändert**. Ihr PDF entsteht beim Erstellen der Rechnung; neu erzeugen nur noch
  Administratoren („neu erzeugen“, z. B. nach einem Layoutfehler).

## Rücklastschrift: Mahnung zur Überweisung

Ablauf des Vereins: Nach einer Rücklastschrift bekommt das Mitglied eine Mahnung mit Originalbetrag und
Rücklastschriftgebühr und zahlt per Überweisung. Im Storno-Formular „Wie geht es weiter?“:

| Auswahl | Wirkung |
|---|---|
| **Mahnung zur Überweisung** (Standard bei Grund „Rücklastschrift“, nur mit Rechnung) | Positionen der Lastschrift storniert und sofort wieder offen auf dieselbe Rechnung, Gebühr aus der Vorlage ebenfalls; das Mitglied zahlt für das Jahr per Überweisung (`PaymentMethodStore`, wie „Verschieben“); `mfi_dunning_date` = heute, `mfi_dunning_due` = heute + „Zahlungsziel (Tage)“; PDF `mahnung_<nr>.pdf` (Template `adm_mahnung_*`) |
| Erneut per Lastschrift einziehen | wie bisher (neuer Einzugstag an der Rechnung); kein neues Rechnungs-PDF, die Ankündigung erfolgt über die Vorabinformation |
| Forderung entfällt | Stornorechnung |

Versand: 2.1 Rechnungen versenden, Tabelle Überweisung; bei laufender Mahnung hängt die Mail die **Mahnung** statt der
Rechnung an (`InvoiceService::paymentDocument()`), die Spalte Fälligkeit zeigt die Mahnfrist, der Druckstapel nimmt
ebenfalls die Mahnung. Ab 7.0.1 eigene Vorlagen „Mahnung Mitgliedsbeitrag“ / „Mahnung Arbeitsdienst“ (`PMBMAIL_DUNNING`,
`PMBMAIL_DUNNING_AD`), wenn alle markierten Mitglieder eine laufende Mahnung haben; gemischt wird abgelehnt (getrennt
versenden). Platzhalter: `#dunning_date#`, `#dunning_due#`, `#dunning_amount#` (offener Betrag mit Gebühr),
`#dunning_link#`; Vereinskonto `#club_account_holder#`, `#club_iban#`, `#club_bic#`, `#club_bank#`.
- Der Status der Rechnung wird weiter aus den Positionen berechnet (`InvoiceStatus`); ganz stornierte Rechnungen
  zeigen als PDF die ausgestellte Rechnung, die Storno-Fassung `_storniert` gibt es nur noch für alte Rechnungen ohne
  Stornorechnung.

## Daten

- Tabelle `…_plugin_membershipfee_cancellations` (`CancellationStore`), Spalte `mfb_cancel_no` an den Positionen
  (siehe `docs/datenstruktur.md`).
- `InvoicePdfData::load()` (Version 2) liefert `stornos` je Rechnung; das Template wählt über den Parameter `snr`.
- PDF: `PdfBridge::createCancellation()` → `storno_<nummer>.pdf` im Ordner des Buchungskreises.

## Oberfläche

- Buchungshistorie und Profil-Registerkarte: bei stornierten Positionen Link „Stornorechnung 2027-BS-0001“.
- 2.0 Rechnungen erstellen: Spalte PDF zeigt unter der Rechnung ihre Stornorechnungen.
- `invoice_file.php?storno=<nummer>` liefert das PDF (Recht = Zugriffsrolle; Administratoren: neu erzeugen).

## Offen

- Versand der Stornorechnung per E-Mail (Vorlage, Platzhalter) und Druckstapel.
- ~~Eigene Mail-Vorlage „Mahnung“~~ erledigt in 7.0.1.
- „Nachlass zurücknehmen“ erzeugt eine Stornorechnung mit positivem Betrag; deren Text („erstatten wir“) passt dort
  nur bedingt.
- Rechnungen und Stornorechnungen für Mitglieder auf der WordPress-Seite (API über `wpusersync`, kurzlebige Links).
- Buchhaltung: Stornorechnungen als Beleg übernehmen.
