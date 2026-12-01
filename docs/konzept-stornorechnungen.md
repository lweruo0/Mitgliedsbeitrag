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
  - „Nachlass zurücknehmen“: Stornorechnung über den negativen Nachlass (der Betrag steigt wieder).
- **Keine** Stornorechnung bekommen: Positionen ohne Rechnungsnummer, Positionen mit **„Erneut einziehen“** (die
  Forderung bleibt auf derselben Rechnung), Positionen, die schon auf einer Stornorechnung stehen.
- Die **Rechnung bleibt unverändert**. Ihr PDF wird nur noch neu erzeugt, wenn sie neue Positionen bekommt (erneuter
  Einzug, Rücklastschriftgebühr, Reduzieren per Nachlass), nicht mehr bei einem reinen Storno.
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
- Rücklastschriftgebühr und Nachlass verändern die Rechnung weiterhin (neues PDF mit gleicher Nummer); sauberer wäre
  eine Nachforderung als eigene Rechnung.
- Rechnungen und Stornorechnungen für Mitglieder auf der WordPress-Seite (API über `wpusersync`, kurzlebige Links).
- Buchhaltung: Stornorechnungen als Beleg übernehmen.
