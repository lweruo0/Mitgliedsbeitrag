# Rechnungen der Mitglieder auf der WordPress-Seite

Stand: 01.12.2026 (Mitgliedsbeitrag 7.0.0)

## Ziel

Das angemeldete Mitglied sieht auf der Vereinsseite seine Beitrags- und Arbeitsdienstrechnungen als Karten (wie die
Rundschreiben) und kann jeden Beleg als PDF öffnen. Admidio bleibt die einzige Ablage:

1. Admidio liefert über WpUserSync die Liste: `GET /mf/users/{uuid}/invoices`.
2. WordPress fragt die Liste bei jedem Anzeigen frisch ab, mit der UUID des angemeldeten Benutzers (User-Meta `uuid`).
3. Das PDF kommt bei jedem Klick aus Admidio (`GET /mf/users/{uuid}/invoices/{type}/{number}`). WordPress reicht es
   nur durch; es wird nichts kopiert und nichts doppelt aufbewahrt.

## Entscheidung: Durchreichen statt ablaufender Link

Geplant war ein Link je Beleg, der nach wenigen Minuten abläuft. Die signierten Links von wp-tc-lib-pdf gelten aber
tageweise (`expires` = Datum, gültig bis Tagesende); minutengenaue Links hätten ein neues Signaturverfahren gebraucht.
Umgesetzt ist deshalb: WordPress verlinkt auf `admin-post.php?action=bfv_rechnung&typ=…&nr=…&_wpnonce=…`. Bei jedem
Klick prüft WordPress Anmeldung und Nonce, holt das PDF signiert (HMAC) aus Admidio und gibt es mit `no-store` aus.

- Der Link funktioniert nur für den angemeldeten Benutzer (Nonce an die Sitzung gebunden); weitergegeben ist er wertlos.
- Admidio-Adressen und Dateinamen erscheinen nicht im Browser.
- Admidio prüft zusätzlich, dass der Beleg zur UUID gehört (sonst `404 document_not_found`).

## Admidio (dieses Plugin)

`classes/Invoices/MemberInvoicesApi.php`, Aufruf durch WpUserSync (`classes/Service/MemberInvoiceService.php`):

- `listInvoices($uuid)`: alle Rechnungen des Mitglieds (aktuelle Organisation), neueste zuerst. Je Rechnung Nummer,
  Art (`beitrag`, `arbeitsdienst`), Jahr, Datum, Fälligkeit, Betrag, offener Betrag, Status (`offen`, `im_einzug`,
  `bezahlt`, `storniert`), Zahlungsart, `payment` (`sepa` oder `transfer`, tatsächlicher Zahlweg nach Verschieben/Mahnung;
  bei `sepa` ist `due_date` der Einzugstag), `dunning` (Mahnung läuft) und die Belege:
  - `rechnung` – die ausgestellte Rechnung (vor 7.0.0 stornierte Rechnungen ohne Stornorechnung: Fassung mit Vermerk),
  - `mahnung` – nach Rücklastschrift (Datum, Frist),
  - `storno` – je Stornorechnung (Nummer, Datum, Betrag negativ, Grund).
- `document($uuid, $type, $number)`: die in Admidio abgelegte Datei als Base64 mit SHA-256. Fehlt sie, wird sie wie in
  `system/invoice_file.php` erzeugt und abgelegt.

Fehler als `WorkApiException` (WpUserSync setzt sie in die API-Antwort um): `user_not_found`, `document_not_found`,
`validation_failed`, `pdf_missing`, `pdf_failed`.

Rechte: Die Anfrage ist über das HMAC-Geheimnis von WpUserSync abgesichert; welches Mitglied fragt, entscheidet
WordPress. Ältere Rechnungen ohne Eintrag in `adm_plugin_membershipfee_invoices` (Zeit vor den Rechnungen) erscheinen
nicht.

## WordPress (Plugin BFV Verein, Modul `rechnungen`)

- Ressourcen `mitglied.rechnungen` und `mitglied.rechnung_pdf` (nur angemeldet, nur eigene UUID, kein Cache).
- Shortcode `[bfv_rechnungen]` (Alias `[ihre_rechnungen]`): eine Karte je Rechnung mit Status-Schild, offener Betrag
  und Fälligkeit; Mahnung und Stornorechnungen als Links unter der Karte.
- Download `admin-post.php?action=bfv_rechnung` (Gäste werden zur Anmeldung geleitet).

## Getestet (01.12.2026, backup.bfv-ehingen.de + wptest)

- Liste für ein Mitglied mit Rechnung, Mahnung und Stornorechnung (2027-B-0026, 2027-BS-0003).
- PDFs aller drei Belegarten, Prüfsumme stimmt; fremde Belege `404`, unbekannte Art `422`.
- Shortcode als Mitglied und als Gast, Download mit gültiger und falscher Nonce.
