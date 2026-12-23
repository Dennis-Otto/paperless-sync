<!-- MkDocs nests a list within a list only from four spaces on. -->
<!-- markdownlint-configure-file { "MD007": { "indent": 4 } } -->
# Anleitung

Wie Paperless Sync funktioniert, was es braucht, wie du es installierst und einrichtest, was es tut, wie du es verwendest und was jeder Teil seiner Konfiguration bedeutet. Die Bilder zeigen Nextcloud auf Deutsch, mit den Dokumenten eines erfundenen Haushalts in Paperless, deren Namen englisch sind.

<!-- --8<-- [start:how-it-works] -->

## So funktioniert es

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/diagrams/how-paperless-sync-moves-documents.de.dark.svg">
  <img src="images/diagrams/how-paperless-sync-moves-documents.de.svg" alt="Wie Paperless Sync Dokumente bewegt: Paperless Sync liest die fertigen Dokumente und den Papierkorb von Paperless-ngx über seine REST-API. Es schreibt, benennt und verschiebt ihre Dateien im Ordner Archiv von Nextcloud, nach Korrespondent, Typ und Jahr, und spiegelt den Papierkorb nach Archiv/_Gelöscht. In der Gegenrichtung holt es die Dateien des Ordners Eingang ab und lädt sie als neue Dokumente zu Paperless-ngx hoch; ein fehlgeschlagener Import kommt in den Ordner Fehler. Paperless-ngx ist grün, die Ordner von Nextcloud sind blau.">
</picture>

Alle paar Minuten, im Intervall, das du einstellst, startet Nextcloud einen Lauf der App:

- **Von Paperless zu Nextcloud:** Der Lauf liest die fertigen Dokumente und schreibt jedes in das Archiv, in den Dateien eines Nextcloud-Benutzers, des *Zielbenutzers*. Der Pfad kommt aus einer Vorlage und den Metadaten des Dokuments. Andere sehen das Archiv, sobald der Zielbenutzer es mit ihnen teilt.
- **Wenn sich etwas ändert:** Neue Metadaten verschieben die Datei, und ein Dokument im Papierkorb von Paperless verschiebt seine Kopie nach `_Gelöscht`.
- **Von Nextcloud zu Paperless:** Eine Datei in `Eingang` geht als neues Dokument zu Paperless.

<!-- --8<-- [end:how-it-works] -->

<a id="requirements"></a>

## Voraussetzungen

<!-- On the website, the hook in .github/mkdocs_project.py writes the versions of appinfo/info.xml into the fields. -->

- **Nextcloud <span data-app="nextcloud">33–35</span>**, mit dem System-Cron für seine Hintergrundjobs, wie Nextcloud es empfiehlt: *Administrationseinstellungen → Grundeinstellungen → Hintergrundaufgaben → Cron*. Jeder Lauf der App ist einer dieser Jobs. Nextcloud hält die Tabellen der App in SQLite, MySQL oder MariaDB oder PostgreSQL; Oracle kann sie nicht aufnehmen, da es einen leeren Text als fehlenden Wert speichert.
- **PHP <span data-app="php">8.2+</span>** auf dem Nextcloud-Server.
- **Paperless-ngx 2.16 oder neuer, 3.x eingeschlossen**, unter einer Adresse, die der Nextcloud-Server über HTTP oder HTTPS erreicht.
    - Für eine Adresse deines lokalen Netzwerks, etwa `http://paperless:8000` in Docker oder `http://192.168.1.20:8000`, schalte die Einstellung [Paperless läuft in meinem lokalen Netzwerk](#paperless-im-lokalen-netzwerk) ein.
    - Paperless-ngx 3.5 und neuer antwortet nur unter den Hostnamen von `PAPERLESS_ALLOWED_HOSTS`, sobald `PAPERLESS_URL` gesetzt ist. Ergänze den Hostnamen der Adresse, die die App verwendet, etwa `paperless`, wie es [Meldungen und ihre Lösungen](troubleshooting.de.md#messages-and-their-fixes) sagt.
    - Die App verlangt Version 9 der Paperless-API, die alle diese Versionen bereitstellen, damit ein Update von Paperless die Antworten, die sie liest, nicht verändern kann.
- **Ein Paperless-Konto für die App**, mit einem API-Token, das kein Superuser ist. Die Einstellungen [legen es für dich an](#das-konto-der-app), mit nur den Berechtigungen, die es braucht. [Paperless-Verbindung](#paperless-verbindung) listet sie auf, und **Verbindung testen** prüft sie.
- **Platz in den Dateien des Zielbenutzers**, des Nextcloud-Benutzers, dem das Archiv gehört: Das Archiv zählt zum Kontingent dieses Benutzers.

| Getestet mit | Versionen | Wie |
| --- | --- | --- |
| Nextcloud | <span data-app="nextcloud">33–35</span>, jeweils das aktuelle Release | die End-to-End-Tests in Docker, jede Nacht und bei jeder Änderung der App, auf SQLite, PostgreSQL, MariaDB und S3-Objektspeicher, und das Update vom letzten Release auf PostgreSQL und MariaDB |
| Paperless-ngx | 2.20, das letzte Release von 2.x, und das aktuelle Release von 3.x | die [Vertragstests](https://github.com/Dennis-Otto/paperless-sync/blob/main/tests/e2e/README.md#contract-tests-against-a-real-paperless-ngx) gegen ein echtes Paperless in Docker, jede Woche und bei jeder Änderung daran, wie die App mit Paperless spricht |

## Schnellstart

--8<-- "README.de.md:quick-start"

<a id="getting-started-in-the-settings"></a>

### Erste Schritte in den Einstellungen

Bis der erste Lauf erfolgreich war, öffnen sich die Einstellungen mit **Erste Schritte**, den Schritten des Schnellstarts in ihrer sicheren Reihenfolge:

1. Mit Paperless verbinden, bis keine Zeile der Verbindungs-Checkliste fehlschlägt.
2. Wählen, wer die Dokumente erhält.
3. Einen Testlauf machen.
4. Die geplante Synchronisation einschalten.
5. Auf den ersten Lauf warten. Nach einem Testlauf schätzt dieser Schritt, wie lange die erste Synchronisation dauert, wie es die [FAQ](faq.de.md#wie-lange-dauert-die-erste-synchronisation) erklärt.

Jeder Schritt sagt, ob er *Erledigt*, *Als Nächstes* oder *Offen* ist, nach dem, was Nextcloud speichert, und sein Knopf führt an seine Stelle auf der Seite. Ein Screenreader hört, wenn ein Schritt erledigt ist und welcher als Nächstes kommt. Sobald der erste Lauf erfolgreich war, blendet sich die Liste aus, und **Erste Schritte zeigen** oben in den Einstellungen holt sie zurück.

Solange den Einstellungen die Adresse von Paperless, sein Token oder der Zielbenutzer fehlt, sagt *Administration → Übersicht*, dass Paperless Sync installiert, aber noch nicht eingerichtet ist, mit einem Link zu seinen Einstellungen.

<!-- Das Bild kommt aus tests/e2e/screenshots.mjs, auf einer neuen Installation, deren Verbindung gespeichert ist. -->
<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/de/settings-getting-started-dark.png">
  <img alt="Erste Schritte oben in den Einstellungen von Paperless Sync: Mit Paperless verbinden und Wählen, wer die Dokumente erhält, sind erledigt, mit einem Haken, Einen Testlauf machen ist als Nächstes dran und hervorgehoben, Die geplante Synchronisation einschalten und Auf den ersten Lauf warten sind noch offen, und jeder Schritt hat einen Knopf, der an seine Stelle auf der Seite führt" src="images/de/settings-getting-started-light.png">
</picture>

Der Testlauf und die erste Synchronisation des Schnellstarts:

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/de/dry-run-dark.gif">
  <img alt="Die Einstellungen von Paperless Sync: Testlauf starten listet die Dokumente auf, die ein Lauf exportieren würde, dann exportiert Jetzt synchronisieren sie, und der Status wechselt zu abgeschlossen" src="images/de/dry-run.gif">
</picture>

## Funktionen

### Archiv

- Ein Ordnerbaum in den Dateien des eingestellten Nextcloud-Benutzers, oder [jedes Benutzers, mit den Dokumenten, die ihm in Paperless gehören](#eigentum-je-benutzer) und, wenn du es wählst, [denen, die Paperless mit ihm teilt](#dokumente-die-paperless-teilt), nach Korrespondent, Dokumenttyp und Jahr, aus einer [Pfadvorlage](#variablen-der-pfadvorlage), die du ändern kannst, mit Basis-, Archiv-, Eingangs-, Fehler- und Gelöscht-Ordnern deiner Wahl
- [Tags, die ein Benutzer sehen darf](#tags-die-ein-benutzer-sehen-darf): Der Administrator gibt einigen Benutzern nur die Dokumente mit ihren Tags von Paperless oder [die einer gespeicherten Ansicht](#eine-gespeicherte-ansicht-für-einen-benutzer), in einem eigenen Archiv, auch wenn der Zielbenutzer jedes Dokument erhält, und Paperless Unified Search zeigt ihnen dieselben Dokumente
- Variablen mit den Namen, die Paperless-ngx für seine eigenen Dateinamen verwendet, etwa die Archivseriennummer, der Eigentümer, die Tags, der Name des Monats und Zusatzfelder, und eine Vorschau unter der Vorlage, die schon beim Tippen zeigt, wohin die neuesten Dokumente kommen, bevor du speicherst
- Auf Wunsch kommt jedes Dokument [dorthin, wo sein Speicherpfad es in Paperless ablegt](#speicherpfade-von-paperless), also sind die Ordner deiner Speicherpfade auch die des Archivs
- Das Archiv-PDF jedes Dokuments oder seine Originaldatei
- Umbenennen und Verschieben, wenn sich die Metadaten in Paperless ändern, ohne leere Ordner zurückzulassen
- Jede Kopie bleibt in Nextcloud dieselbe Datei: Ein neuer Inhalt ihres Dokuments, etwa eine neue Archivversion, aktualisiert sie an Ort und Stelle, sodass ihre Freigaben, öffentlichen Links, Kommentare, Tags, Favoriten und Versionen bei ihr bleiben
- Dokumente im Posteingang von Paperless warten, bis sie fertig sind, und ein Dokument, das einen ausgeschlossenen Tag oder wieder den Posteingangs-Tag bekommt, bleibt draußen, seine Kopie wird entfernt; oder das Archiv [spiegelt nur die Dokumente mit den Tags, die du wählst](#welche-dokumente-das-archiv-spiegelt), etwa `Nextcloud`, oder [die einer gespeicherten Ansicht von Paperless](#eine-gespeicherte-ansicht-spiegeln)
- Eine feste Markierung wie `[P123]` in jedem Dateinamen, die [Paperless Unified Search](https://github.com/Dennis-Otto/paperless-unified-search) versteht
- Auf Wunsch [Metadaten neben dem Archiv](#metadaten-neben-dem-archiv): eine JSON-Datei für jedes Dokument mit seinen Tags, Notizen, Zusatzfeldern und Daten, und ein Verzeichnis des ganzen Archivs als CSV, sodass sich das Archiv auch ohne Paperless selbst beschreibt
- Auf Wunsch die [Tags von Paperless als Tags von Nextcloud](#tags-in-nextcloud) an den Kopien, die jeder Änderung in Paperless folgen, sodass Dateien das Archiv nach ihnen filtert und durchsucht; die Tags, die Leute in Nextcloud anlegen, bleiben ihre

### Eingang

- Dateien in einem Eingangsordner von Nextcloud, auf Wunsch auch in seinen Unterordnern, gehen als neue Dokumente zu Paperless
- Jede Datei kann ihre Tags mitbringen: einen für jeden ihrer Unterordner, wie es der Consume-Ordner von Paperless mit `PAPERLESS_CONSUMER_SUBDIRS_AS_TAGS` tut, und Tags für jeden Import; die App legt die Tags an, die Paperless fehlen, wenn du sie lässt. Ein Unterordner wie `Dokumenttyp=Rechnung` oder `Projekt=Haus` setzt stattdessen den Dokumenttyp, den Korrespondenten oder ein Zusatzfeld
- Die Dokumente gehören in Paperless dem Konto der App oder [niemandem](#eigentümer-importierter-dokumente), sodass jeder dort, der Dokumente ansehen darf, sie sieht
- Die App verfolgt die Paperless-Aufgabe jeder Datei: Nach einem Erfolg entfernt sie die Datei oder behält sie, wie du wählst; nach einem Fehler verschiebt sie die Datei in den Fehlerordner, neben den Grund
- Kann Paperless eine Datei gerade nicht annehmen, wartet das Hochladen und versucht es erneut, nach 15 Minuten bis zu einem Tag

### Dateien

- [An Paperless senden](#aus-dateien-senden) im Menü einer Datei oder eines Ordners in Dateien: Die Mitglieder einer Gruppe, die du wählst, standardmäßig die Administratoren, senden sie mit den Tags des Eingangs, sie bleibt, wo sie ist, und eine Benachrichtigung sagt ihnen, sobald Paperless sie hat, mit einem Link zum neuen Dokument
- [Regeln von Flow](#durch-eine-regel-von-flow-senden), die Dateien von selbst senden, etwa jedes PDF, das ein Mitglied einer Gruppe hochlädt, mit eigenen Tags; nur die Administratoren legen sie an
- *In Paperless öffnen* im Menü jeder Kopie des Archivs öffnet ihr Dokument in Paperless
- [Ein Hinweis über der Liste](use.de.md#was-bearbeiten-umbenennen-und-löschen-bewirken) sagt, was ein Ordner der App tut: dass das Archiv ein Spiegel ist, wann der Eingang seine Dateien sendet und wo die Gründe fehlgeschlagener Importe stehen; auch für alle, die den Ordner über eine Freigabe erreichen
- Eine Datei, deren Inhalt Paperless schon hat, wird nicht noch einmal hochgeladen, Paperless-ngx 3.x legt also kein Duplikat an; der Absender erfährt das Dokument, das ihn hat, und ein Dokument, das nur über seine MD5 gefunden wird, wie bei Paperless-ngx 2.x, zählt nur, wenn sein Original die SHA-256 der Datei hat

### Sicherheit

- Die Synchronisation bleibt aus, bis du sie einschaltest, und ein Testlauf listet jede Änderung auf, die ein Lauf machen würde, ohne sie zu machen: Er nimmt den Plan eines Laufs, Änderung für Änderung, in derselben Batchgröße
- Der Papierkorb von Paperless wird in einen eigenen Ordner gespiegelt; endgültiges Löschen ist standardmäßig aus und wartet, wenn es an ist, auf die eingestellte Zahl vollständiger Scans von Paperless in Folge
- Eine Konfliktregel für eine Datei im Weg: ersetzen, oder überspringen und den Konflikt melden; die eigenen Kopien der App sind nie im Weg
- Keine WebDAV-Zugangsdaten und kein Passwort eines Nextcloud-Benutzers: Die App schreibt über die Dateisystem-API von Nextcloud
- Das API-Token von Paperless bleibt im Anmeldedaten-Speicher von Nextcloud, erreicht nie den Browser und geht nur an die Adresse, mit der es gespeichert wurde
- Ein Paperless in deinem lokalen Netzwerk, etwa `http://paperless:8000`, ohne den Schutz von Nextcloud gegen Server-Side Request Forgery für den ganzen Server abzuschalten, mit [seiner Adresse im Browser](#the-address-of-paperless-in-the-browser) für die Links zu Paperless

### Betrieb

- Der Cron von Nextcloud führt die Synchronisation im Intervall aus, das du einstellst, und die Batchgröße begrenzt die Änderungen eines Laufs
- [Änderungen in Sekunden](#änderungen-in-sekunden): Ein Arbeitsablauf von Paperless ruft den Webhook der App auf, wenn er ein Dokument hinzufügt oder ändert, und seine Kopie ändert sich sofort, ohne einen Container neben Paperless, seinen Medienordner oder ein Passwort von Nextcloud
- Läufe auf Abruf und Testläufe aus den Einstellungen, jeder mit einem Bericht seiner Änderungen und Fehler in der Sprache des Administrators, Fehler zuerst, mit einem Filter für jede Art von Änderung, Links zu den Dateien und einem Knopf, der ihn für einen Fehlerbericht kopiert, und mit dem Status des letzten Laufs; ein Testlauf probiert Änderungen der Einstellungen aus, bevor du sie speicherst, und ein Lauf auf Abruf läuft als Hintergrundjob, sodass kein Proxy ihn abschneidet
- [Die Einstellungen an eine Gruppe delegieren](#die-einstellungen-delegieren), für die Person, die Paperless betreibt, aber kein Administrator von Nextcloud ist
- [Auswahlfelder in den Einstellungen](#zielbenutzer-und-tags) bieten die Benutzer von Nextcloud für den Zielbenutzer und die Tags von Paperless für die ausgeschlossenen Tags, die Tags zum Spiegeln und die Tags jedes Imports an und markieren einen Benutzer oder einen Tag, den es nicht gibt, sodass sich ein Tippfehler vor dem ersten Lauf zeigt
- Der [Aktivitätenstrom](#aktivität) des Zielbenutzers erzählt, was jeder Lauf geändert hat, mit Links zu seinen Dateien, und jeden Import, mit einem Link zum neuen Dokument in Paperless
- Auf Englisch, Deutsch mit Du und mit Sie, Französisch, Spanisch, Niederländisch, vereinfachtem und traditionellem Chinesisch: Die Einstellungen, ihre Meldungen, der Aktivitätenstrom, die Benachrichtigungen und die Ordner, die eine neue Installation vorschlägt, folgen der Sprache von Nextcloud, die Links *Hilfe* öffnen die Anleitung auf Englisch oder Deutsch, und die Zeiten folgen dem Gebietsschema deiner persönlichen Einstellungen
- [Benachrichtigungen, Einrichtungsprüfungen, eine Zustandsprüfung und eine Status-API](#benachrichtigungen) sagen den Administratoren, wenn die Spiegelung immer wieder scheitert oder stehen geblieben ist, auch in Uptime Kuma oder Home Assistant, mit einem Token für die Überwachung, das sonst nichts öffnet
- [`occ`-Befehle](#kommandozeile) für Skripte, Cron-Jobs und Überwachung: ein Lauf oder ein Testlauf mit eigener oder ohne Batchgröße, der Status und neu geschriebene Kopien, mit JSON-Ausgabe und Exit-Codes
- Barrierefrei: Die Einstellungen, die Aktionen in Dateien und das Formular der Regel in Flow werden mit axe-core gegen WCAG 2.1 AA geprüft, ohne ernsten oder kritischen Befund, im hellen und im dunklen Design, am Computer und auf einem Telefon mit 320 Pixeln Breite, auf dem die Einstellungen und das Formular ohne seitliches Scrollen passen, und die Einstellungen lassen sich allein mit der Tastatur bedienen, mit einem sichtbaren Fokus, den die Leiste der Knöpfe nie verdeckt; die End-to-End-Tests prüfen das bei jeder Änderung der App
- Signierte Releases: dasselbe Paket im Nextcloud App Store und auf GitHub, mit einer SBOM und signierter Build-Provenienz

## Verwendung

Dieser Teil ist für die Administration, und [Das Archiv nutzen](use.de.md) für die Menschen, die das Archiv nutzen. Öffne nach der Installation **Administrationseinstellungen → Paperless Sync**. Richte die Verbindung ein, während die Synchronisation ausgeschaltet bleibt: Das Speichern prüft sie, wenn du das Token eingibst. Starte einen Testlauf, prüfe die Zusammenfassung und schalte erst dann die geplante Synchronisation ein.

Die Standard-Pfadvorlage des Archivs ist:

```text
{{ correspondent }}/{{ document_type }}/{{ created_year }}/{{ created }} - {{ title }} [P{{ id }}]{{ extension }}
```

Sie ergibt Pfade wie:

```text
Dokumente/Paperless/Archiv/Beispiel GmbH/Rechnung/2026/2026-08-26 - Beispielrechnung [P123].pdf
```

Jeder Teil der Vorlage wird zu einem Ordner. Der Basisordner enthält neben dem Archiv den Eingangsordner, mit den Dateien für Paperless, und den Fehlerordner, mit fehlgeschlagenen Importen; der Gelöscht-Ordner im Archiv enthält die Kopien der Dokumente im Papierkorb von Paperless:

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/diagrams/the-folders-of-the-default-path-template.de.dark.svg">
  <img src="images/diagrams/the-folders-of-the-default-path-template.de.svg" alt="Die Ordner der Standard-Pfadvorlage: Der Basisordner Dokumente/Paperless enthält drei Ordner: Eingang, den Eingangsordner; Archiv, den Archivordner; und Fehler, den Fehlerordner. Archiv enthält einen Ordner je Korrespondent, etwa Beispiel GmbH, und _Gelöscht, den Gelöscht-Ordner. Im Ordner eines Korrespondenten liegt ein Ordner je Dokumenttyp, etwa Rechnung, mit einem Ordner je Jahr, etwa 2026, und darin die Datei 2026-08-26 - Beispielrechnung [P123].pdf, gebildet aus created, title, der Markierung mit der id und der extension.">
</picture>

Feste Markierungen wie `[P123]` passen zur unabhängigen App [Paperless Unified Search](https://github.com/Dennis-Otto/paperless-unified-search).

Was eine Änderung in Paperless mit der Kopie macht:

- **Neue Metadaten,** etwa ein Titel, ein Tag, ein Korrespondent oder ein Typ: Die Datei wandert an ihren neuen Pfad. Sie behält ihre Freigaben, Kommentare und Versionen, und die Desktop- und Mobil-Clients benennen sie nur um.
- **Neuer Inhalt,** etwa eine neue Archivversion, nachdem Paperless das Dokument neu verarbeitet hat: Der Lauf lädt ihn in dieselbe Datei herunter, die ihre Freigaben, Kommentare und Favoriten behält. Nextcloud behält den vorigen Inhalt als Version der Datei.

Ein Lauf unterscheidet beides an Prüfsummen. Er behält die SHA-256 und die MD5 jedes Herunterladens und vergleicht sie mit der Prüfsumme, die Paperless meldet, MD5 bis Paperless-ngx 2.x und SHA-256 seit 3.0. Eine Datei, die eine frühere Version der App exportiert hat, liest er einmal in Nextcloud, um die MD5 zu ergänzen.

Ein Lauf bleibt leicht. Er fragt Paperless nur nach den Feldern, die er liest, nicht nach dem Text der Dokumente, und nach jeder Prüfsumme einmal. Ein Herunterladen geht in Stücken nach Nextcloud, sodass ein Dokument jeder Größe in den Speicher von PHP passt. Ein Lauf ohne Änderungen schreibt nichts in die Datenbank.

Paperless-ngx 3.x hält Versionen eines Dokuments: eine neue Datei, die du ihm hinzufügst, etwa ein digital erzeugtes PDF zu einem Scan, oder, seit 3.1, ein anderes Dokument, das du mit ihm zusammenführst.

- **Die Kopie folgt der neuesten Version.** Sie nimmt deren Archivversion, wenn sie eine hat, und sonst ihr Original, mit der Endung dieser Datei, etwa `.txt` für einen Text, der zu einem gescannten PDF hinzukam. Der Lauf schreibt sie in dieselbe Datei, unter ihrem neuen Namen, wenn sich der Typ geändert hat.
- **Ein zusammengeführtes Dokument ist kein eigenes mehr.** Seine Kopie zählt als fehlend und wandert nach den [Läufen ohne das Dokument](#löschsicherheit) in den Gelöscht-Ordner, während die Kopie des anderen Dokuments den zusammengeführten Inhalt erhält.
- **Das kostet eine Anfrage:** Die Felder eines solchen Dokuments beschreiben weiter seine erste Datei, also liest jeder Lauf die neueste aus seinen Metadaten.

Hier wird in Paperless ein Dokument vom Typ Letter zu einem Contract mit neuem Titel, und der nächste Lauf verschiebt seine Kopie in den Ordner des neuen Typs und benennt sie um:

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/de/move-dark.gif">
  <img alt="Nextcloud Dateien im Ordner Example Bank/Letter/2026 des Archivs mit der Kopie 2026-10-07 - Credit card terms [P190].pdf. Eine Bildunterschrift sagt, dass das Dokument in Paperless den Typ Contract und den neuen Titel Credit card agreement erhält, dann, dass der nächste Lauf die Kopie in den Ordner ihres neuen Typs verschiebt und ihr den neuen Namen gibt. Der Zeiger öffnet Example Bank, das jetzt Contract und Statement enthält und keinen Ordner Letter mehr, dann Contract und 2026, wo die Kopie 2026-10-07 - Credit card agreement [P190].pdf heißt" src="images/de/move.gif">
</picture>

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/diagrams/how-a-run-tells-new-metadata-from-new-content.de.dark.svg">
  <img src="images/diagrams/how-a-run-tells-new-metadata-from-new-content.de.svg" alt="Wie ein Lauf neue Metadaten von neuem Inhalt unterscheidet: Ein Dokument, das noch nie exportiert wurde, wird heruntergeladen. Bei einem exportierten Dokument vergleicht ein Lauf die Revision von Paperless mit der gespeicherten. Bei einer neuen Revision nimmt er die Prüfsumme der Datei, die er für diese Revision behalten hat, oder fragt Paperless danach, MD5 bis Paperless-ngx 2.x und SHA-256 seit 3.0, und behält sie mit der Revision, sodass ein Dokument, das auf einen späteren Lauf wartet, nur einmal fragt; er sucht die Prüfsumme unter der SHA-256 und der MD5, die er beim Herunterladen gespeichert hat. Ist die Revision gleich oder die Prüfsumme darunter, ist der Inhalt gleich: Die Datei bleibt, wo sie ist, oder wandert an ihren neuen Pfad. Hat eine frühere Version der App nur die SHA-256 gespeichert und meldet Paperless eine MD5, berechnet der Lauf beide Prüfsummen der gespiegelten Datei: Ist ihre SHA-256 die gespeicherte und ihre MD5 die von Paperless, ist der Inhalt ebenfalls gleich. Sonst lädt der Lauf das Dokument in eine temporäre Datei, berechnet beide Prüfsummen in einem Durchgang, schreibt es in Stücken nach Nextcloud, in die Datei des Dokuments, wenn es eine hat, die ihre ID behält und zuerst an ihren neuen Pfad wandert, und speichert die Prüfsummen. Die Fragen sind indigo, die Anfragen an Paperless-ngx grün und die Ergebnisse in Nextcloud blau.">
</picture>

Das Archiv in Dateien, ein Ordner je Korrespondent, Dokumenttyp und Jahr:

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/de/archive-dark.png">
  <img alt="Nextcloud Dateien mit dem Ordnerbaum des Archivs, geöffnet bis City Utilities, Invoice, 2026, mit zwei Stromrechnungen, benannt nach Datum, Titel und Paperless-ID, mit ihren Tags von Paperless, Electricity und Paid, als Tags von Nextcloud" src="images/de/archive-light.png">
</picture>

## Konfiguration

<a id="paperless-connection"></a>

### Paperless-Verbindung

Verwende ein eigenes Dienstkonto in Paperless, das kein Superuser ist, mit nur den Berechtigungen der Funktionen, die du nutzt. In Paperless stehen sie unter *Benutzer & Gruppen*, in den Berechtigungen des Kontos:

| Funktion | Berechtigung in Paperless | Was die App damit tut |
| --- | --- | --- |
| Immer | **Anzeigen** für Dokumente, und Zugriff auf jedes zu spiegelnde Dokument, am besten als sein Eigentümer, wie unten beschrieben | listet die Dokumente auf und lädt sie herunter |
| Archivexport | **Anzeigen** für Korrespondenten, Dokumenttypen, Speicherpfade und Tags | bildet die Pfade und überspringt die ausgeschlossenen Tags |
| Gelöscht-Ordner | Eigentum an den Dokumenten, wie unten beschrieben | sieht sie sofort im Papierkorb von Paperless |
| [`{{ owner_username }}`](#variablen-der-pfadvorlage) in der Pfadvorlage | **Anzeigen** für Benutzer | findet den Benutzernamen des Eigentümers jedes Dokuments |
| Zusatzfelder in der Pfadvorlage, oder [Metadaten neben dem Archiv](#metadaten-neben-dem-archiv) | **Anzeigen** für Zusatzfelder | liest die Namen und die Auswahlwerte der Zusatzfelder |
| [Metadaten neben dem Archiv](#metadaten-neben-dem-archiv) | **Anzeigen** für Notizen | liest die Notizen der Dokumente für ihre Begleitdateien: Paperless-ngx 3.6.2 und neuer schicken sie nur einem Konto, das Notizen ansehen darf |
| [Eine gespeicherte Ansicht](#eine-gespeicherte-ansicht-spiegeln) als Archiv oder [für einen Benutzer](#eine-gespeicherte-ansicht-für-einen-benutzer) | **Anzeigen** für gespeicherte Ansichten, und die Ansicht selbst mit dem Konto geteilt | liest die Filter der Ansicht |
| [Speicherpfade von Paperless](#speicherpfade-von-paperless) | **Anzeigen** für Benutzer und für Zusatzfelder | findet den Eigentümer und die Zusatzfelder, die die Vorlage eines Speicherpfads verwenden kann |
| Nextcloud-Eingang, oder [*An Paperless senden*](#aus-dateien-senden), standardmäßig für die Administratoren an | **Hinzufügen** für Dokumente und **Anzeigen** für Paperless-Aufgaben | lädt die Dateien hoch und erfährt, ob Paperless sie importiert hat |
| [Tags des Eingangs](#tags-des-eingangs) | **Anzeigen** für Tags, und **Hinzufügen** für Tags mit *Fehlende Tags anlegen*; **Anzeigen** für Dokumenttypen, Korrespondenten und Zusatzfelder für Ordner, die einen oder eines nennen | findet die Tags der Dateien des Eingangs und legt die an, die Paperless fehlen, und findet den Dokumenttyp, den Korrespondenten und die Zusatzfelder eines Ordners |
| [Importierte Dokumente ohne Eigentümer](#eigentümer-importierter-dokumente) | **Bearbeiten** für Dokumente | nimmt den Dokumenten, die die App gesendet hat, den Eigentümer |
| Verbindungs-Checkliste | **Anzeigen** für UI-Einstellungen | liest die Berechtigungen des Kontos, damit **Verbindung testen** die des Eingangs und das Eigentum an den Dokumenten prüfen kann |
| [Eigentum je Benutzer](#eigentum-je-benutzer) | **Anzeigen** für Benutzer, **Anzeigen** auf den Dokumenten jedes Benutzers, und mit dem Eingang **Bearbeiten** für Dokumente | findet den Eigentümer jedes Dokuments, spiegelt die Dokumente jedes Benutzers, und gibt dem Dokument eines Uploads den Benutzer von Paperless seines Benutzers |
| [Dokumente, die Paperless teilt](#dokumente-die-paperless-teilt) | was das Eigentum je Benutzer braucht, und **Anzeigen** für Gruppen | findet, wer ein Dokument über eine Gruppe ansehen darf |

Beim Eigentum je Benutzer gehören die Dokumente ihren Benutzern, nicht dem Konto der App: Gib dem Konto stattdessen die Berechtigung *Anzeigen* auf ihnen, oder nimm einen Superuser, wie [das Sicherheitsdesign](security.md#per-user-ownership) erklärt. Sonst gilt:

Der Papierkorb von Paperless zeigt einem Konto nur die Dokumente, die ihm gehören, und die ohne Eigentümer: Eine Berechtigung auf einem Dokument eines anderen zählt dort nicht. Die Synchronisation funktioniert trotzdem, nur Löschungen in Paperless kommen später an, wie das Ende dieses Abschnitts zeigt. Ein Superuser sieht den ganzen Papierkorb, aber sein Token beherrscht ganz Paperless, jedes Dokument und jeden Benutzer, also nimm keinen für diese App. Damit Löschungen mit dem nächsten Lauf ankommen, kannst du das Konto der App zum Eigentümer der Dokumente machen und den Zugriff der Menschen behalten, denen sie jetzt gehören. Das ist optional und geht nicht zusammen mit dem [Eigentum je Benutzer](#eigentum-je-benutzer), das jedes Dokument dem Benutzer gibt, dem es gehört. So geht es:

- **Neue Dokumente:** Lege in Paperless einen Arbeitsablauf mit dem Auslöser *Dokument hinzugefügt* und einer Aktion *Zuweisung* an, die das Konto der App als Eigentümer zuweist und den Benutzern oder Gruppen, denen die Dokumente jetzt gehören, Rechte zum Anzeigen und Bearbeiten gibt.
- **Vorhandene Dokumente:** Wähle sie in der Dokumentliste aus, wähle *Berechtigungen*, setze das Konto der App als Eigentümer und gib denselben Benutzern oder Gruppen Rechte zum Anzeigen und Bearbeiten. Lass *Mit bestehenden Berechtigungen zusammenführen* aus: Ist es an, behält Paperless den bisherigen Eigentümer und setzt einen nur für Dokumente ohne Eigentümer. Ist es aus, ersetzt der Dialog die Berechtigungen der ausgewählten Dokumente, also nenne jeden, der Zugriff behalten soll.

Nur der Eigentümer eines Dokuments oder ein Superuser kann seinen Eigentümer ändern. Der Papierkorb von Paperless führt diese Dokumente dann für das Konto der App und für Superuser, nicht für die Menschen, denen sie vorher gehörten.

Ohne Eigentum erreicht der Papierkorb das Archiv trotzdem, nur später: Ein Dokument im Papierkorb, das das Konto nicht sehen kann, gilt als fehlend, und seine Kopie wandert nach der eingestellten Zahl vollständiger Scans in den Gelöscht-Ordner. Lass in diesem Fall *Auch Kopien von Dokumenten löschen, die ohne den Paperless-Papierkorb verschwunden sind* aus: Ist es zusammen mit dem endgültigen Löschen an, wird eine solche Kopie dann gelöscht, obwohl sich das Dokument in Paperless noch wiederherstellen lässt. Ein Testlauf zeigt einen Hinweis, wenn Dokumente fehlen, während der Papierkorb keine führt (`TRASH EMPTY` auf der Kommandozeile), und die [Verbindungs-Checkliste](#verbindungs-checkliste) zählt die Dokumente, die das Konto sieht, ohne dass sie ihm gehören.

Das API-Token wird im Anmeldedaten-Speicher von Nextcloud gespeichert und nie an den Browser zurückgegeben. Es geht nur an die Paperless-Adresse, mit der es gespeichert wurde: Um dich mit einer anderen Adresse zu verbinden, gib das Token erneut ein. Das gilt auch, wenn sich die Adresse an der Einstellungsseite vorbei ändert, mit `occ` oder der Provisioning-API von Nextcloud; die Synchronisation wartet dann auf das Token. Speichern, **Verbindung testen**, das Einrichten des Kontos und Trennen fragen nach deinem Passwort, außer du hast es in den letzten 30 Minuten bestätigt.

<a id="the-account-of-the-app"></a>

#### Das Konto der App

**Ein Konto für die App in Paperless anlegen**, unter *Verbindung zu Paperless*, richtet das Konto der App mit dem API-Token eines Paperless-Superusers ein, das du einmal eingibst:

1. Die App nimmt die Berechtigungen, die die Module des Formulars brauchen, aus der Tabelle oben, und keine weiteren; stelle also zuerst die Module ein.
2. Sie legt den Benutzer an, `nextcloud-sync`, wenn du keinen anderen Namen wählst, als keinen Superuser, mit genau diesen Berechtigungen und einem zufälligen Passwort aus 64 Zeichen, das niemand erfährt, fragt Paperless nach dem Token dieses Benutzers und speichert die Einstellungen des Formulars damit, wie **Speichern** ein eingegebenes Token speichert.
3. Sie zeigt die Verbindungs-Checkliste des neuen Kontos. Was keine Berechtigung eines Kontos geben kann, den Zugriff auf die Dokumente anderer Eigentümer, liegt bei dir: Mach das Konto zu ihrem Eigentümer, wie unten beschrieben, oder gib ihm beim Eigentum je Benutzer **Anzeigen** auf den Dokumenten jedes Benutzers.

Einen Benutzer dieses Namens, den es schon gibt, ändert die App nur, wenn du zustimmst: Die Seite fragt zuerst, und Aktualisieren gibt ihm genau diese Berechtigungen und ein neues zufälliges Passwort und nimmt ihm *Admin*, während sein Token und die Berechtigungen seiner Gruppen gleich bleiben. Einen Superuser übernimmt sie nie. Dein Token geht nur an die Paperless-Adresse des Formulars, für diese Anfragen: Die App speichert es nirgends, protokolliert es nirgends und schickt es nie an den Browser zurück, wie [das Sicherheitsdesign](security.md#the-setup-of-the-account) erklärt.

Für eine Einrichtung per Skript tut `occ paperless_sync:create-account` dasselbe mit den gespeicherten Einstellungen und gibt die Checkliste aus. Es nimmt das Token des Superusers aus einer Datei, oder mit `--admin-token-file=-` von der Standardeingabe, nie als Argument, das die Liste der Prozesse zeigen würde:

```sh
occ paperless_sync:create-account --admin-token-file=/run/secrets/paperless-admin-token
```

Ohne ein Token eines Superusers für Nextcloud legst du das Konto selbst an: in Paperless unter *Benutzer & Gruppen*, mit den Berechtigungen der Tabelle oben, dann sein Token unter *Mein Profil*, während du als dieser Benutzer angemeldet bist. Oder führe diese Befehle auf einem Rechner von dir aus, nachdem du die ersten drei Zeilen ausgefüllt hast; sie legen das Konto mit den Berechtigungen des Archivs und des Eingangs an:

<!-- account-snippet:start -->

```sh
PAPERLESS_URL='https://paperless.example.com'
SUPERUSER_TOKEN='the API token of a superuser of Paperless'
ACCOUNT='nextcloud-sync'
PASSWORD="$(head -c 32 /dev/urandom | od -An -tx1 | tr -d ' \n')"
# The token and the password go to curl in files of a private folder, never as arguments,
# which the list of processes would show.
SECRETS="$(mktemp -d)"
printf 'Authorization: Token %s\n' "${SUPERUSER_TOKEN}" > "${SECRETS}/header"
printf '{"username": "%s", "password": "%s", "is_superuser": false, "user_permissions": ["view_document", "add_document", "view_correspondent", "view_documenttype", "view_storagepath", "view_tag", "view_paperlesstask", "view_uisettings"]}' \
  "${ACCOUNT}" "${PASSWORD}" > "${SECRETS}/user.json"
printf '{"username": "%s", "password": "%s"}' "${ACCOUNT}" "${PASSWORD}" > "${SECRETS}/login.json"
if curl --fail-with-body --silent --show-error --output "${SECRETS}/answer" \
  --header @"${SECRETS}/header" --header 'Content-Type: application/json' \
  --data @"${SECRETS}/user.json" "${PAPERLESS_URL}/api/users/"; then
  curl --fail-with-body --silent --show-error --header 'Content-Type: application/json' \
    --data @"${SECRETS}/login.json" "${PAPERLESS_URL}/api/token/"
else
  # Why Paperless refused the user, such as a username that it has already.
  cat "${SECRETS}/answer" >&2
fi
rm -rf "${SECRETS}"
```

<!-- account-snippet:end -->

Der letzte Befehl gibt `{"token":"…"}` aus: Gib dieses Token in **Paperless-API-Token** ein und klicke auf **Verbindung testen**. Für die anderen Module ergänze ihre Berechtigungen in der Liste, wie die Tabelle oben sie nennt:

- `"add_tag"` für *Fehlende Tags anlegen*
- `"view_customfield"` für Zusatzfelder in der Pfadvorlage und für Ordner des Eingangs, die eines setzen, und mit `"view_note"` für die [Metadaten neben dem Archiv](#metadaten-neben-dem-archiv)
- `"view_user"` und `"view_customfield"` für die [Speicherpfade von Paperless](#speicherpfade-von-paperless)
- `"view_user"` für `{{ owner_username }}` und für das Eigentum je Benutzer, das mit Uploads auch `"change_document"` braucht
- `"view_group"` für die Dokumente, die Paperless teilt

**Später ein anderes Konto.** Beim [Eigentum je Benutzer](#eigentum-je-benutzer) erkennt die App die Dokumente ihres Kontos am Konto des Tokens, das sie hat. Nach dem Token eines anderen Kontos, von Hand gespeichert oder mit **Konto anlegen und speichern**, sind die Dokumente, die dem früheren Konto noch gehören, die irgendeines anderen Benutzers von Paperless: Sie gehen an den Nextcloud-Benutzer dieses Kontos oder sonst an den Zielbenutzer. Die, die [auf ihren Eigentümer warten](#dokumente-die-auf-ihren-eigentümer-warten), und die der Uploads, denen die App noch folgt, gehen mit. Bevor du das Konto wechselst:

1. Warte, bis der Bericht des letzten Laufs den Hinweis `UPLOADS WAITING` nicht mehr hat, der die Uploads nennt, die ihr Dokument noch erstellen können.
2. Filtere die Dokumente in Paperless nach dem früheren Konto als Eigentümer und gib ihnen unter *Berechtigungen* ihren Eigentümer, mehreren auf einmal mit der Massenbearbeitung.
3. Speichere erst dann das neue Token.

Ist der Wechsel schon geschehen, sieh das Archiv des Zielbenutzers und das des Nextcloud-Benutzers des früheren Kontos, wenn es einen hat, nach solchen Kopien durch. Gib ihnen in Paperless ihren Eigentümer, und der nächste Lauf bringt jede Kopie in das Archiv ihres Benutzers.

#### Verbindungs-Checkliste

**Verbindung testen**, unter den Verbindungseinstellungen, prüft die Einstellungen des Formulars, ohne sie zu speichern, und listet auf, was es gefunden hat, mit dem, was für jede fehlgeschlagene Prüfung zu tun ist:

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/de/settings-checklist-dark.png">
  <img alt="Die Verbindungs-Checkliste nach Verbindung testen: Paperless-ngx antwortet, das Konto sieht die Dokumente, Korrespondenten, Dokumenttypen und Speicherpfade, der Papierkorb hat einen Hinweis, dass das Konto ein Dokument eines anderen Eigentümers sieht, das der Papierkorb von Paperless auslässt, und die Tags, das Hochladen aus dem Eingang und die Tags des Eingangs sind fehlgeschlagen, jeweils mit den Berechtigungen, die in Paperless zu vergeben sind" src="images/de/settings-checklist-light.png">
</picture>

| Zeile | Was sie prüft | Wenn sie scheitert |
| --- | --- | --- |
| Paperless | Paperless antwortet unter der Adresse mit Version 9 seiner API, wie Paperless-ngx 2.16 und neuer, und nimmt das Token an | nicht gespeichert |
| Dokumente | das Konto darf Dokumente anzeigen, und wie viele es sieht; gar keine bekommen einen Hinweis | nicht gespeichert |
| Papierkorb, Korrespondenten, Dokumenttypen, Speicherpfade, Tags | mit eingeschaltetem Archivexport: das Konto darf jede Liste anzeigen; der Papierkorb bekommt einen Hinweis, wenn das Konto Dokumente sieht, die ihm nicht gehören, oder ein Superuser ist | mit dem Fehler gespeichert |
| Hochladen aus dem Eingang | mit eingeschaltetem Eingang: das Konto hat die Berechtigungen **Hinzufügen** für Dokumente und **Anzeigen** für Paperless-Aufgaben | mit dem Fehler gespeichert |
| Gespeicherte Ansicht | mit einer [gespeicherten Ansicht](#eine-gespeicherte-ansicht-spiegeln) als Archiv: die Läufe können ihr folgen, und wie viele Dokumente sie zeigt; gar keines bekommt einen Hinweis | mit dem Fehler gespeichert |
| Tags des Eingangs | mit Tags für die Dateien des Eingangs: das Konto hat die Berechtigung **Anzeigen** für Tags, und **Hinzufügen** für Tags mit *Fehlende Tags anlegen* | mit dem Fehler gespeichert |
| Eigentümer importierter Dokumente | mit *Kein Eigentümer* für die [importierten Dokumente](#eigentümer-importierter-dokumente): das Konto hat die Berechtigung **Bearbeiten** für Dokumente | mit dem Fehler gespeichert |
| Nextcloud-Ordner | der Zielbenutzer darf Dateien im Basisordner anlegen | nicht gespeichert |

Der Hinweis des Papierkorbs hält nichts auf: Die Synchronisation funktioniert, nur Löschungen in Paperless kommen später in den Gelöscht-Ordner, nach den Läufen, die unter *Erforderliche aufeinanderfolgende Läufe ohne das Dokument* eingestellt sind, denn Paperless zeigt einem Konto im Papierkorb nur seine eigenen Dokumente und die ohne Eigentümer. Das Konto der App zum Eigentümer der Dokumente zu machen, ist optional und geht nicht zusammen mit dem Eigentum je Benutzer.

Jede Zeile hat ihren Zustand als Wort, *Bestanden*, *Hinweis* oder *Fehlgeschlagen*, neben ihrem Zeichen. Ein Fehler nennt seine Ursache und was zu tun ist, etwa bei einem Token, das Paperless ablehnt, einem Zertifikat, dem Nextcloud nicht vertraut, einer Adresse in deinem Netzwerk oder einer Adresse, die zur Anmeldeseite eines Proxys führt.

Ohne **Anzeigen** für UI-Einstellungen nennt Paperless der App die Berechtigungen des Kontos und seine ID nicht. Die Zeilen des Papierkorbs, des Hochladens und der Tags des Eingangs bekommen dann statt eines Ergebnisses einen Hinweis, der diese Berechtigung nennt.

Eine Änderung der Adresse, des Tokens, des Zielbenutzers, des Basisordners, des lokalen Netzwerks, der Module, der gespeicherten Ansicht oder der Tags des Eingangs nimmt die Checkliste weg, bis zum nächsten Test.

<a id="paperless-in-your-local-network"></a>

#### Paperless im lokalen Netzwerk

Nextcloud lehnt Verbindungen zu Adressen des lokalen Netzwerks ab, etwa `http://paperless:8000` in Docker, `http://paperless.lan` oder `http://192.168.1.20:8000`, zum Schutz gegen Server-Side Request Forgery. Läuft Paperless unter einer solchen Adresse, schalte **Paperless läuft in meinem lokalen Netzwerk** ein und speichere. Nextcloud erlaubt dann eine lokale Adresse nur für die Anfragen von Paperless Sync an die gespeicherte Paperless-Adresse. Jede andere App und jede andere Anfrage bleibt geschützt, was der Systemschalter `allow_local_remote_servers` für den ganzen Server aufheben würde.

Ohne die Einstellung sagt das Speichern, was zu tun ist:

> Nextcloud sperrt Verbindungen zu lokalen Adressen wie paperless. Wenn Paperless in deinem Netzwerk läuft, schalte „Paperless läuft in meinem lokalen Netzwerk“ ein und speichere die Einstellungen.

Die Einstellung hilft auch, wenn der Name von Paperless nur in der hosts-Datei des Servers steht, etwa mit `extra_hosts` in Docker: Ohne sie schlägt Nextcloud Namen nur im DNS nach, und das Speichern sagt, dass es keinen DNS-Eintrag für den Namen gefunden hat.

Hast du für diese App früher `allow_local_remote_servers` eingeschaltet, schalte die Einstellung ein, speichere und schalte den Schalter dann mit `occ config:system:delete allow_local_remote_servers` wieder aus. [Das Sicherheitsdesign](security.md#a-paperless-in-the-local-network) erklärt auf Englisch, was die Einstellung erlaubt.

<a id="the-address-of-paperless-in-the-browser"></a>

#### Die Paperless-Adresse im Browser

Nextcloud erreicht Paperless vielleicht unter einem Namen, den nur der Server kennt, etwa `http://paperless:8000` im Netzwerk von Docker Compose. Browser können einen solchen Link nicht öffnen. Gib die Adresse, die Browser öffnen, unter **Paperless-Adresse im Browser** ein, etwa `https://paperless.example.com`, und speichere. Lass das Feld leer, wenn Browser Paperless unter der Paperless-Adresse erreichen.

Jeder Link zu Paperless nimmt dann diese Adresse: *In Paperless öffnen* und *Paperless öffnen* in Dateien, die Benachrichtigung einer aus Dateien gesendeten Datei, der Eintrag eines Imports in der App Aktivität und die `url` der [Metadaten neben dem Archiv](#metadata-next-to-the-archive). Jede Anfrage von Nextcloud geht weiter an die Paperless-Adresse, innerhalb des Netzwerks, am Reverse Proxy und seinen Grenzen vorbei.

Die Adresse ist eine HTTP- oder HTTPS-URL, wie die Paperless-Adresse, ohne Zugangsdaten, Abfrage oder Fragment. Nextcloud schickt nie eine Anfrage an sie, also braucht sie weder das Token noch **Paperless läuft in meinem lokalen Netzwerk**, und ein Testlauf darf eine andere ausprobieren, ohne sie zu speichern. Eine neue Adresse erreicht die Begleitdateien mit dem nächsten Lauf, der jede Begleitdatei und ihre Zeile einmal neu schreibt; eine Benachrichtigung, die schon gesendet wurde, behält die Adresse, mit der sie gesendet wurde.

### Speichern, pausieren und trennen

Das Speichern prüft zuerst jede Einstellung. Ist die geplante Synchronisation an oder gibst du ein Token ein, führt es auch die [Verbindungs-Checkliste](#verbindungs-checkliste) aus, und der Knopf heißt **Verbindung testen und speichern**. Es lehnt Einstellungen ab, mit denen kein Lauf funktionieren kann, etwa ein Token, das Paperless ablehnt, oder einen Basisordner, in den der Zielbenutzer nicht schreiben kann, sodass der Zeitplan nie mit ihnen läuft. Eine Berechtigung, die nur einem Modul fehlt, etwa die für die Tags, wird mit den Einstellungen gespeichert, und die Checkliste nennt sie, damit du sie danach in Paperless vergeben kannst. Ist der Zeitplan aus und kein neues Token eingegeben, erreicht nichts Paperless, bis du einen Lauf startest, und der Knopf heißt **Speichern** und speichert die Einstellungen ohne den Test; **Verbindung testen** prüft sie dann, ohne zu speichern:

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/diagrams/what-saving-the-settings-tests.de.dark.svg">
  <img src="images/diagrams/what-saving-the-settings-tests.de.svg" alt="Was das Speichern der Einstellungen prüft: Das Speichern prüft zuerst jede Einstellung; eine ungültige wird nicht gespeichert. Ist die geplante Synchronisation an oder wurde ein Token eingegeben, führt das Speichern die Verbindungs-Checkliste aus. Ist Paperless nicht erreichbar, lehnt es das Token ab oder lässt das Konto keine Dokumente sehen, oder kann der Zielbenutzer keine Dateien im Basisordner anlegen, werden die Einstellungen nicht gespeichert; die Seite sagt, warum, und, wenn nur der Zeitplan den Test verlangt hat, dass das Ausschalten des Zeitplans die Einstellungen speichert. Fehlt nur eine Berechtigung eines Moduls, etwa die für die Tags, werden die Einstellungen gespeichert, und die Checkliste nennt die Berechtigung, die zu vergeben ist. Ist der Zeitplan aus und kein neues Token eingegeben, werden die Einstellungen ohne Test gespeichert, sodass ein Administrator eine fehlschlagende Synchronisation pausieren kann.">
</picture>

Um die Synchronisation zu pausieren, etwa solange Paperless nicht läuft, sein Token widerrufen oder der Zielbenutzer deaktiviert ist, schalte **Geplante Synchronisation aktivieren** aus und speichere. Ein Speichern, das scheitert, während der Zeitplan an ist, sagt das und setzt den Fokus auf diesen Schalter.

Nach einem Speichern zeigt das Formular die Einstellungen so, wie Nextcloud sie gespeichert hat: die Adresse ohne Schrägstrich am Ende, jeden Tag einmal und einen leeren Ersatznamen als `Unknown`. Solange das Formular Änderungen enthält, die nicht gespeichert sind, sagen die Leiste der Knöpfe und die Gruppen mit den Änderungen das, und der Browser fragt, bevor du die Seite verlässt.

**Testlauf starten** probiert solche Änderungen aus, ohne sie zu speichern, und sein Bericht sagt *Testlauf ungespeicherter Einstellungen*. So zeigen eine neue Pfadvorlage, andere Ordner oder eine andere Löschregel, was sie tun würden, bevor irgendetwas sie verwendet. Der Testlauf behält die gespeicherte Verbindung, den gespeicherten Zielbenutzer und wer die Dokumente erhält, die nur ein Speichern prüft und mit deinem Passwort bestätigt: Weicht eines davon im Formular ab, bittet er dich, zuerst zu speichern. Ein Token, das du eingibst, wartet auf das Speichern. **Jetzt synchronisieren** verwendet nur die gespeicherten Einstellungen und wartet daher, bis du speicherst.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/diagrams/what-a-dry-run-of-unsaved-settings-uses.de.dark.svg">
  <img src="images/diagrams/what-a-dry-run-of-unsaved-settings-uses.de.svg" alt="Was ein Testlauf ungespeicherter Einstellungen verwendet: Mit ungespeicherten Änderungen im Formular sendet Testlauf starten die Einstellungen des Formulars. Weichen ihre Paperless-Adresse, die Einstellung zum lokalen Netzwerk oder der Zielbenutzer von den gespeicherten ab, wird der Testlauf abgelehnt, und die Seite setzt den Fokus auf die Einstellung, die zuerst zu speichern ist. Eine ungültige Einstellung wird abgelehnt, wie es auch das Speichern täte. Sonst liest der Testlauf Paperless mit der gespeicherten Verbindung und dem gespeicherten Token und listet auf, was ein Lauf mit den Einstellungen des Formulars ändern würde, ohne die Einstellungen zu speichern oder eine Datei zu ändern; sein Bericht sagt Testlauf ungespeicherter Einstellungen.">
</picture>

**Trennen**, unter *Verbindung zu Paperless*, löscht das gespeicherte API-Token und schaltet die geplante Synchronisation und **Paperless läuft in meinem lokalen Netzwerk** aus. Die übrigen Einstellungen, die synchronisierten Dateien und ihr Zustand bleiben, wie sie sind; um dich wieder zu verbinden, gib das Token ein, schalte das lokale Netzwerk wieder ein, wenn Paperless dort läuft, und speichere.

Ergebnisse und Fehler erscheinen in der Leiste der Knöpfe, die unten im Fenster bleibt.

- **Jetzt synchronisieren** reiht den Lauf als Hintergrundjob von Nextcloud ein und antwortet sofort. Der Status sagt *In der Warteschlange*, bis die nächsten Hintergrundjobs ihn starten, innerhalb von fünf Minuten mit dem System-Cron, und die Leiste sagt, wie der Lauf endete. So kann ein Lauf dauern, so lange er braucht, und kein Proxy schneidet ihn ab.
- **Startet ihn 15 Minuten lang kein Hintergrundjob,** ohne dass ein anderer Lauf sie aufhält, sagt der Status *Nicht gestartet*, und die Leiste nennt den letzten Lauf der Hintergrundjobs, damit du prüfen kannst, ob sie laufen. `occ paperless_sync:status` sagt dasselbe.
- **Testlauf starten** antwortet mit seinem Bericht. Gibt ein Proxy oder der Webserver bei einem langen auf, etwa mit *504 Gateway Time-out*, fragt die Seite nach dem Status und folgt dem Testlauf bis zu seinem Ende.

<a id="delegating-the-settings"></a>

### Die Einstellungen delegieren

Wer Paperless betreibt, ist nicht immer Administrator von Nextcloud. Ein Administrator kann dieser Person allein diese Seite geben: Füge unter **Administrationseinstellungen → Administrationsrechte** bei **Paperless Sync** eine Gruppe hinzu, oder führe diesen Befehl aus, mit deiner Gruppe anstelle von `archive-admins`:

```sh
occ admin-delegation:add 'OCA\PaperlessSync\Settings\AdminSettings' archive-admins
```

Die Mitglieder der Gruppe haben keinen Eintrag *Administrationseinstellungen* in ihrem Benutzermenü: Sie öffnen dort **Einstellungen** und finden **Paperless Sync** im Bereich *Administration* der Seitenleiste. Sie können alles tun, was die Seite bietet, mit dem eigenen Passwort, wo die Seite danach fragt, und nichts sonst in der Administration von Nextcloud.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/diagrams/who-may-use-the-settings.de.dark.svg">
  <img src="images/diagrams/who-may-use-the-settings.de.svg" alt="Wer die Einstellungen von Paperless Sync nutzen darf: Ein Administrator von Nextcloud erreicht die Einstellungsseite von Paperless Sync und den Rest der Administration und delegiert die Seite unter Administrationsrechte an eine Gruppe. Ein Mitglied dieser Gruppe erreicht die Seite und ihre Routen, mit dem eigenen Passwort, und weder den Rest der Administration noch die Schlüssel der App-Konfiguration über die Provisioning-API von Nextcloud: Nextcloud antwortet 403. Eine Einstellung erreicht die App-Konfiguration also nur über die Routen der Seite, die jeden Wert prüfen. Jeder andere Benutzer bekommt 403 auf jeder Route der Seite.">
</picture>

Delegiere die Seite nur an Menschen, denen du die Dateien aller Benutzer und das Netzwerk des Servers anvertraust, denn das gibt sie ihnen:

- **Die Dateien aller Benutzer.** Sie wählen den Zielbenutzer oder das Eigentum je Benutzer, also wohin das Archiv geschrieben wird, und können dort das endgültige Löschen einschalten. Sie wählen auch den Eingangsordner unterhalb des Basisordners dieses Benutzers, dessen Dateien dann an Paperless gehen und, wie die Einstellungen es sagen, den Ordner verlassen.
- **Das Konto der App in Paperless.** Ihre Testläufe, Läufe und Berichte lesen Paperless mit ihrem Token und nennen Dokumente und Dateien. Sie können die Adresse und das Token ersetzen und das Geheimnis des Webhooks erstellen.
- **Das Netzwerk des Servers.** Sie können *Paperless läuft in meinem lokalen Netzwerk* einschalten und die App auf jede Adresse dort richten, sodass der Server Anfragen an Geräte sendet, die sie selbst vielleicht nicht erreichen, und Antworten im Archiv landen können.
- **Die Links zu Paperless.** Sie wählen die [Paperless-Adresse im Browser](#the-address-of-paperless-in-the-browser), die jeder Link zu einem Dokument von Paperless öffnet, für jeden Benutzer: in Dateien, in Benachrichtigungen, in der Aktivität und in den Metadaten neben dem Archiv. Sie ist eine HTTP- oder HTTPS-Adresse und führt nie ein Skript aus, kann aber zu einer anderen Seite führen.
- **Die Namen der Konten.** Die Felder des Zielbenutzers und der Gruppen bieten die Kontonamen und Anzeigenamen aller Benutzer und Gruppen von Nextcloud an, ohne ihre E-Mail-Adressen.

Alles andere bleibt bei den Administratoren, egal welche Gruppe es ist: die [Benachrichtigung über eine scheiternde Spiegelung](#benachrichtigungen), es sei denn, `notification_group` nennt die Gruppe der Mitglieder, die Einrichtungsprüfungen unter *Administration → Übersicht*, deren Warnungen die Seite auch ihnen zeigt, die Status-API, die Regeln von Flow und `occ`. Auch ein Schlüssel der Konfiguration der App lässt sich nicht an der Seite vorbei schreiben, also besteht jeder Wert dieselben Prüfungen wie bei einem Administrator. [Das Sicherheitsdesign](security.md#delegated-settings) hat die Einzelheiten.

### Zielbenutzer und Tags

Das Feld **Nextcloud-Zielbenutzer-ID** bietet die Benutzer von Nextcloud an, deren Kontoname, Anzeigename oder E-Mail-Adresse enthält, was du tippst: Wähle einen mit den Pfeiltasten und der Eingabetaste oder mit einem Klick.

- Es nimmt den Kontonamen, wie ihn *Konten* in der Administration auflistet, nicht den Anzeigenamen, und markiert ein deaktiviertes Konto als *deaktiviert*.
- Eine ID, die Nextcloud nicht hat, etwa ein Tippfehler, bekommt sofort eine Meldung, *Nextcloud hat keinen Benutzer mit der ID …*, und das Speichern lehnt sie ab. Ein gespeicherter Zielbenutzer, den es inzwischen nicht mehr gibt, bleibt, sodass sich ein Zeitplan immer pausieren lässt.
- Das Speichern schreibt den Kontonamen so, wie Nextcloud ihn schreibt, etwa `dennis` für `Dennis`.
- Ob der Zielbenutzer in die Ordner schreiben kann, prüft das Speichern nur zusammen mit der Verbindung.

Die Felder **Zusätzlich ausgeschlossene Paperless-Tags**, **Nur Dokumente mit diesen Tags spiegeln** und **Tags für jeden Import** bieten die Tags von Paperless an, sobald die Verbindung gespeichert ist: Tippe einen Teil eines Namens, um sie einzugrenzen, und wähle einen aus. Jeder Tag hat einen Knopf, der ihn entfernt, und die Rücktaste im leeren Feld entfernt den letzten.

- **Einen Tag, den Paperless nicht hat,** kannst du ebenfalls tippen, abgeschlossen mit der Eingabetaste oder einem Komma. Er wird als *nicht in Paperless* markiert, was auch einen Tippfehler zeigt.
- **Was ein solcher Tag tut:** Ein Lauf schließt die Dokumente mit ihm aus, sobald Paperless ihn hat. Ein Import bekommt ihn, sobald Paperless ihn hat, oder mit *Fehlende Tags anlegen* sofort. Ein Tag zum Spiegeln, den Paperless nicht hat, hält dagegen den Export an, wie [Welche Dokumente das Archiv spiegelt](#welche-dokumente-das-archiv-spiegelt) erklärt.
- **Groß- und Kleinschreibung spielt keine Rolle:** Ein Name, den du tippst, übernimmt die Schreibweise von Paperless.
- **Ein Name mit einem Komma** kann in keiner der Listen stehen, weil Kommas die Namen trennen, also bieten die Felder ihn nicht an.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/de/settings-tags-dark.png">
  <img alt="Die ausgeschlossenen Tags beim Tippen eines Namens: Private, und Drfat, markiert als nicht in Paperless; darunter das Feld mit dem getippten Dr und die offene Liste mit dem Tag Draft von Paperless und der Möglichkeit, Dr so hinzuzufügen, wie es ist" src="images/de/settings-tags-light.png">
</picture>

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/diagrams/where-the-pickers-of-the-settings-take-their-names-from.de.dark.svg">
  <img src="images/diagrams/where-the-pickers-of-the-settings-take-their-names-from.de.svg" alt="Woher die Auswahlfelder der Einstellungen ihre Namen nehmen: Das Feld des Zielbenutzers fragt Paperless Sync nach den Benutzern von Nextcloud, deren ID, Name oder E-Mail-Adresse das Getippte enthält, und nach der Benutzer-ID im Feld, die es markiert, wenn Nextcloud keinen solchen Benutzer hat. Die Felder der ausgeschlossenen Tags, der Tags zum Spiegeln und der Tags für jeden Import fragen Paperless Sync, das die Tags mit der gespeicherten Adresse und dem gespeicherten API-Token aus Paperless-ngx liest, wie ein Lauf es tut; das Token bleibt auf dem Server. Ein Name, zu dem Paperless keinen Tag hat, lässt sich ebenfalls hinzufügen und wird als nicht in Paperless markiert.">
</picture>

### Eigentümer der Ordner

Dem eingestellten Nextcloud-Zielbenutzer gehören die synchronisierten Ordner. Die App arbeitet über die interne Dateisystem-API von Nextcloud und braucht daher weder das Passwort dieses Benutzers noch ein App-Passwort. Andere Benutzer sehen das Archiv, wenn der Zielbenutzer seinen Ordner mit ihnen teilt oder mit einer Gruppe von ihnen; teile es nur zum Lesen, und teile den Eingangsordner nur mit denen, die Dokumente an Paperless schicken dürfen.

Die App merkt sich, was sie für jeden Zielbenutzer geschrieben hat. Ein anderer Zielbenutzer beginnt ein neues Archiv, das die Läufe neu aus Paperless schreiben, und das Archiv des vorigen bleibt, wie es ist, ohne weitere Aktualisierung.

<a id="per-user-ownership"></a>

#### Eigentum je Benutzer

Haben die Dokumente deines Paperless Eigentümer, etwa in einem Haushalt oder einem Team, in dem sich jeder bei Paperless und bei Nextcloud anmeldet, findet jede Person ihre eigenen Dokumente in ihren eigenen Dateien: Stelle **Wer die Dokumente erhält** in *Wer die Dokumente erhält* auf **Jeder Benutzer, die ihm in Paperless gehören**. Die Voreinstellung **Der Zielbenutzer, alle** lässt alles wie oben beschrieben. Ein Administrator verbindet weiterhin ein Paperless mit dem Token eines Kontos; niemand sonst gibt eine Adresse oder ein Token ein ([Entscheidung 0025](decisions/0025-each-user-gets-the-documents-they-own-through-one-account-of-the-app.md)).

- **Wer wer ist.** Zu einem Benutzer von Paperless gehört der Benutzer von Nextcloud mit derselben ID, gleich in welcher Schreibung, wie ein Single Sign-on, etwa OpenID Connect, sie vergibt: `Alice` in Paperless findet also `alice` in Nextcloud. **Paperless-Benutzer mit einer anderen Nextcloud-ID** nimmt die anderen auf, einen je Zeile, etwa `jdoe = john.doe`; eine Zeile geht vor derselben ID, und ein Speichern lehnt zwei Zeilen für einen Benutzer von Paperless ab, ebenso eine, deren Benutzer von Nextcloud es nicht gibt. **Nur Mitglieder dieser Gruppe** beschränkt es auf die Mitglieder einer Gruppe von Nextcloud. Ein Benutzer, den du in Paperless umbenennst, behält sein Archiv: Der nächste Lauf schreibt eine Zeile mit dem neuen Namen, und der Bericht sagt es. Hat Nextcloud einen anderen Benutzer mit diesem Namen, rät der Lauf nicht: Die Dokumente bleiben, wo ihre Kopien sind, und der Bericht bittet um eine Zeile, die den Benutzer nennt.
- **Keines geht verloren, nichts wird geraten.** Der Zielbenutzer erhält die Dokumente ohne Eigentümer und die, deren Eigentümer keinen Benutzer von Nextcloud hat oder nicht in der Gruppe ist. Ein Dokument, dessen Eigentümer Paperless nicht aufführt, dessen Benutzer Nextcloud nicht erreicht oder das einem von zwei Benutzern von Paperless für einen Benutzer von Nextcloud gehört, etwa `Alice` und `alice`, die keinen erhalten, bleibt, wo seine Kopie ist, bis ein Lauf es weiß.
- **Dieselben Ordner für alle.** Jeder Benutzer erhält den Archiv-, den Eingangs-, den Fehler- und den Gelöscht-Ordner unter demselben Basisordner seiner eigenen Dateien, mit derselben Pfadvorlage, und eigene Freigaben, Versionen und Suche.
- **Der Eingang macht es zu seinem.** Eine Datei im Eingang eines Benutzers geht mit dem Token der App an Paperless. Das Dokument bekommt dann den Paperless-Benutzer dieser Person als Eigentümer, also kommt es in ihr Archiv zurück. Ebenso eine Datei, die sie mit *An Paperless senden* schickt oder die eine Regel von Flow schickt. [Uploads, bis sie ihren Eigentümer haben](#uploads-bis-sie-ihren-eigentümer-haben) erzählt, was dazwischen geschieht, und [Dokumente, die auf ihren Eigentümer warten](#dokumente-die-auf-ihren-eigentümer-warten), was zu tun ist, nachdem Paperless eine Datei an ihren Barcodes geteilt hat.
- **Eine Kopie folgt ihrem Eigentümer.** Ändert sich der Eigentümer eines Dokuments in Paperless oder die Tabelle oder die Gruppe, schreibt der nächste Lauf seine Kopie in das Archiv seines neuen Benutzers und entfernt die alte, die in den Papierkorb von Nextcloud des alten Benutzers geht, wie bei einem Dokument mit einem ausgeschlossenen Tag. Das Einschalten des Eigentums je Benutzer holt die Dokumente der Benutzer ebenso aus dem Archiv des Zielbenutzers, im Rahmen der Batchgröße, und aus dem Archiv eines früheren Zielbenutzers, das ein Lauf zuvor geschrieben hat; starte also zuerst einen Testlauf: Er listet jede Änderung mit ihrem Benutzer.
- **Was jeder Benutzer sieht.** Jedes Archiv hat seinen eigenen Batch an Änderungen, seine eigenen Einträge in der Aktivität und seine eigenen Benachrichtigungen über fehlgeschlagene Importe. Der Bericht eines Laufs nennt den Benutzer jeder Zeile und zählt die Änderungen jedes Benutzers, auf der Einstellungsseite, mit `occ paperless_sync:run` und in der Status-API.

Die Verbindungs-Checkliste zeigt, wer die Dokumente von wem erhält, mit der Zahl der Dokumente jedes Benutzers von Paperless. Sie warnt, wenn die Dokumente eines Benutzers von Paperless wegen eines Fehlers der Einstellungen beim Zielbenutzer landen, und prüft den Basisordner jedes Benutzers. Das Konto des Tokens muss die Dokumente jedes Benutzers sehen, als Superuser oder mit der Berechtigung *Anzeigen* auf ihnen, und braucht *Anzeigen* für Benutzer; [das Sicherheitsdesign](security.md#per-user-ownership) erklärt, warum und wie.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/diagrams/whose-archive-a-document-goes-to.de.dark.svg">
  <img src="images/diagrams/whose-archive-a-document-goes-to.de.svg" alt="In wessen Archiv ein Dokument kommt: Beim Eigentum je Benutzer fragt ein Lauf bei jedem aktiven Dokument, wem es in Paperless gehört. Ein Dokument ohne Eigentümer kommt zum Zielbenutzer. Ein Dokument, dessen Eigentümer Paperless nicht aufgelistet hat oder das dem Konto der App gehört, während ein Upload auf seinen Eigentümer wartet, bleibt, wo seine Kopie ist. Für jeden anderen Eigentümer sucht der Lauf genau einen Benutzer von Nextcloud: den, den die Tabelle Paperless-Benutzer mit einer anderen Nextcloud-ID nennt, sonst den mit derselben ID, gleich in welcher Schreibung. Ohne solchen Benutzer oder außerhalb der Gruppe der Einstellung kommt das Dokument zum Zielbenutzer, damit keines verloren geht. Hat ein anderer Benutzer von Paperless denselben Benutzer von Nextcloud, bleibt es, wo seine Kopie ist, denn der Lauf rät nicht. Die Verbindungs-Checkliste nennt jeden Fall. Sonst kommt es zu diesem Benutzer. Seine Kopie wird im Archiv dieses Benutzers geschrieben, unter demselben Basisordner seiner eigenen Dateien. Mit der Option, die Benutzern auch gibt, was sie ansehen dürfen, fragt der Lauf dann Paperless, wer das Dokument ansehen darf. Sagt Paperless es nicht, bleibt jede andere Kopie, wo sie ist, und der Bericht zählt das Dokument. Sonst erhält jeder Benutzer von Nextcloud, dessen Benutzer von Paperless es ansehen darf, selbst oder über eine Gruppe, eine Kopie unter demselben Pfad. Dann verlässt seine Kopie jedes andere Archiv.">
</picture>

<a id="uploads-until-they-have-their-owner"></a>

##### Uploads, bis sie ihren Eigentümer haben

Paperless macht das Konto der App zum Eigentümer jedes Dokuments, das die App hochlädt. Die App gibt dem Dokument dann den Paperless-Benutzer der Person, die die Datei geschickt hat. Bis es diesen Eigentümer hat, darf das Dokument niemand anderen erreichen:

- **Die App folgt jedem Upload.** Sie führt einen Eintrag von direkt vor dem Hochladen, bis das Dokument seinen Eigentümer hat, auch wenn die Datei den Eingang schon verlassen hat. Ein Dokument, das Paperless spät erstellt, mehr als einen Tag nach dem Hochladen oder nach einer Antwort, die nie ankam, bekommt seinen Eigentümer im nächsten Lauf, der es im Bericht des Benutzers nennt.
- **Die Dokumente des Kontos warten so lange.** Die Läufe und der Webhook lassen sie, wo sie sind, solange ein Upload sein Dokument noch erstellen kann: bis zu 30 Tage, solange Paperless seine Aufgabe als nicht abgeschlossen führt, und einen Tag nach einer Antwort, die nie ankam. An diesem Tag wartet auch die Datei, statt erneut hochzugehen.
- **Ein Dokument, das Paperless schon hatte,** zählt für eine Datei nur, wenn es diesem Benutzer gehört oder nachweislich sein eigener verlorener Upload ist: eines des Kontos der App, dessen ID höher ist als die jedes Dokuments mit diesem Inhalt vor dem ersten Hochladen. Jedes andere Dokument behält seinen Eigentümer, und die Datei geht als eigenes Dokument hoch. Paperless-ngx 3.x importiert sie. 2.x lehnt sie als Duplikat ab, also kommt eine Datei des Eingangs in den Fehlerordner, und der Absender einer Datei erfährt den Grund, mit dem anderen Dokument allein über seine ID.
- **Lehnt Paperless den neuen Eigentümer ab,** aus einem Grund, der vorübergehen kann, etwa mit einem Fehler 503, versuchen es die nächsten Läufe einen Tag lang erneut. Eine Ablehnung, die sich wiederholt, etwa 403, wenn das Konto das Dokument nicht ändern darf, beendet den Import sofort. Das Dokument ist dann in Paperless und behält den Eigentümer, den es hat, und der Bericht oder die Benachrichtigung nennt den Grund.
- **Ein Benutzer ohne Benutzer von Paperless** oder außerhalb der Gruppe der Einstellung hat keinen Eingang. Eine Datei, die er sendet, behält das Konto der App als Eigentümer und geht an den Zielbenutzer, mit jedem Teil, den Paperless davon abteilt.

Jeder offene Eintrag kostet einen geplanten Lauf eine Frage nach seiner Aufgabe, oder sonst bis zu zwei Suchen nach den Prüfsummen der Datei. Erhält der Zielbenutzer alle Dokumente, führt die App keine Einträge ([Entscheidung 0571](decisions/0571-follow-every-upload-until-its-document-has-its-owner.md)).

<a id="documents-that-wait-for-their-owner"></a>

##### Dokumente, die auf ihren Eigentümer warten

Teilt Paperless eine Datei an ihren Barcodes, sagt es nicht, welche Dokumente aus ihr entstanden sind. Die App rät nicht: Sie gibt keinem Teil einen Eigentümer. Die Teile bleiben beim Konto der App, und **kein Archiv erhält sie, bis jemand in Paperless ihnen ihren Eigentümer gibt** ([Entscheidung 0622](decisions/0622-the-parts-of-a-split-upload-wait-for-their-owner.md)).

**Woran du es merkst.** Der Bericht des Laufs nennt jedes solche Dokument einmal als Fehler. Jeder spätere Lauf nennt die, die noch warten, in einem Hinweis, `DOCUMENTS WAITING` auf der Kommandozeile.

**Was zu tun ist.**

1. Öffne in Paperless das Dokument mit der ID aus dem Bericht, oder filtere die Dokumente nach dem Konto der App als Eigentümer.
2. Setze den Eigentümer unter *Berechtigungen*, oder für mehrere Dokumente mit der Massenbearbeitung der Berechtigungen. Um ein Dokument stattdessen dem Zielbenutzer zu geben, entferne seinen Eigentümer.
3. Der nächste Lauf bringt die Kopie in das Archiv dieses Benutzers.

**Welche Dokumente warten.** Jedes Dokument des Kontos der App, dessen ursprünglicher Name der einer Datei sein kann, die ein Benutzer in den letzten 30 Tagen hochgeladen hat, denn jeder Teil hat den ursprünglichen Namen seiner Datei, und jedes ohne ursprünglichen Namen. Also wartet auch ein Dokument dieses Namens, das nie dem Benutzer gehörte, auch eines, das Paperless schon vorher hatte. Nichts gibt sie von selbst frei: Sie warten auch im Papierkorb von Paperless und gehen auch an keinen Benutzer mit Tags.

**Wie lange die App nach ihnen sucht.** Sie merkt sich den Namen jedes Uploads 30 Tage lang. Beim Eigentum je Benutzer endet eine solche Notiz erst nach einem geplanten Lauf mit vollständigen Listen von Paperless, in dem kein Upload wartete und der jedes Dokument gefunden hat, für das sie steht. Also bleiben die Notizen, solange der Export oder die geplante Synchronisation aus ist, solange ein Upload wartet oder solange Paperless sein Konto nicht nennt.

**Was es braucht.** Ohne **Anzeigen** für UI-Einstellungen sagt Paperless der App nicht, welches Konto sie hat. Der Export wartet dann, solange eine Notiz oder ein wartendes Dokument eines halten kann, bis das Konto die Berechtigung hat.

**Was die App nicht erkennen kann,** sodass es wie jedes Dokument des Kontos an den Zielbenutzer geht:

- ein Teil, den Paperless erst erstellt, nachdem die Notiz abgelaufen ist, mehr als 30 Tage nach dem Hochladen, oder nachdem sein Benutzer in Nextcloud gelöscht wurde
- ein Teil eines Benutzers, der seine Dokumente nicht mehr erhält, etwa nach einer Änderung der Tabelle oder der Gruppe, wenn ihn noch kein Lauf gefunden hatte; er bleibt dort, wenn der Benutzer seine Dokumente wieder erhält
- Teile von Uploads mit einer früheren Version: 1.10.6 bis 1.10.11 gaben Teilen selbst einen Eigentümer und konnten einen dem Zielbenutzer überlassen, und in 1.10.12 konnte ein wartendes Dokument später noch dorthin gehen

Sieh nach einem Update von einer dieser Versionen das Archiv des Zielbenutzers nach Teilen von Dateien durch, die Paperless seit 1.10.6 geteilt hat, und gib ihnen in Paperless ihren Eigentümer.

<a id="documents-that-paperless-shares"></a>

#### Dokumente, die Paperless teilt

Paperless hat eigene Berechtigungen: Der Eigentümer eines Dokuments kann anderen Benutzern und Gruppen erlauben, es anzusehen, was Paperless *Mit mir geteilt* nennt. In einem Haushalt gehören Rechnungen, Versicherungen und Steuerunterlagen oft einer Person und sind mit der anderen geteilt. **Jeder Benutzer, die ihm in Paperless gehören oder die er ansehen darf** gibt jedem von ihnen eine Kopie und macht alles andere wie das Eigentum je Benutzer ([Entscheidung 0033](decisions/0033-each-user-also-gets-a-copy-of-what-paperless-shares-with-them.md)).

- **Wer eine Kopie erhält.** Der Eigentümer, oder der Zielbenutzer wie oben, und jeder Benutzer von Nextcloud, dessen Benutzer von Paperless das Dokument ansehen darf, selbst oder über eine Gruppe von Paperless. Die Tabelle und die Gruppe der Einstellungen entscheiden, wer das ist, wie bei einem Eigentümer.
- **Wer keine erhält.**
    - Ein Benutzer von Paperless ohne Benutzer von Nextcloud. Der Zielbenutzer erhält keine Kopie an seiner Stelle, denn er darf das Dokument vielleicht nicht sehen.
    - Das Konto der App, für das, was es nur ansehen darf: Es hat diese Berechtigung, damit ein Lauf die Dokumente lesen kann. Was ihm gehört, kommt weiterhin zu seinem Benutzer von Nextcloud, gib der App also ein eigenes Konto statt des Kontos einer Person.
- **Zwei eigene Fälle.** Ein Dokument ohne Eigentümer, das Paperless jedem zeigt, kommt zum Zielbenutzer und zu denen, die seine Berechtigungen nennen. Ein Superuser von Paperless erhält, was ihm gehört und was die Berechtigungen nennen, nicht alles, was Paperless ihn sehen lässt.
- **Eine eigene Kopie.** Jede Kopie liegt unter demselben Pfad der Vorlage in den Dateien ihres Benutzers, mit eigenen Freigaben, Versionen und eigener Suche, und **zählt zum Kontingent dieses Benutzers**: Ein Dokument, das mit vier Personen geteilt ist, belegt den Platz von vier Dateien. Eine Änderung an einer Kopie bleibt in dieser Kopie, wie bei jeder anderen Kopie des Archivs.
- **Eine Kopie folgt der Berechtigung.** Darf ein Benutzer ein Dokument in Paperless nicht mehr ansehen, entfernt der nächste Lauf seine Kopie, die in seinen Papierkorb geht, wie bei einem Dokument mit einem ausgeschlossenen Tag; die Kopien der anderen bleiben. Ebenso, wenn du stattdessen *Jeder Benutzer, die ihm in Paperless gehören* wählst. *Der Zielbenutzer, alle* nimmt keine Kopie weg: Jede bleibt in den Dateien ihres Benutzers und wird nicht mehr aktualisiert, auch wenn ihre Berechtigung wegfällt. Um die Kopien zurückzunehmen, wähle zuerst die Option der Eigentümer und lass einen Lauf fertig werden. Ein Testlauf listet jede Änderung mit ihrem Benutzer, starte also zuerst einen.
- **Auch hier wird nichts geraten.** Sagt die Antwort von Paperless nicht, wer ein Dokument ansehen darf, oder nennt sie eine Gruppe, die Paperless nicht aufgelistet hat, erhält der Eigentümer das Dokument, jede Kopie bleibt, wo sie ist, und der Bericht zählt diese Dokumente als Fehler. Ein Dokument, dessen Eigentümer der Lauf nicht erkennt, bleibt, wo seine Kopien sind, wer auch immer es ansehen darf. Ohne die Liste der Gruppen schlägt ein Lauf fehl, bevor sich eine Kopie ändert.
- **Was es braucht.** Das Konto des Tokens braucht auch *Anzeigen* für Gruppen und *Anzeigen* für UI-Einstellungen, das jede Einrichtung ihm gibt und das seine ID nennt: Ohne eines davon schlägt ein Lauf fehl, bevor sich eine Kopie ändert. Nur diese Option fragt Paperless nach den Berechtigungen der Dokumente, was Paperless für jedes Dokument mehr Arbeit macht.

Die Verbindungs-Checkliste zeigt, wer auch wie viele Dokumente aus dem Archiv von wem erhält und wer Dokumente anderer ansehen darf, ohne eine Kopie zu erhalten; dafür liest sie bei jedem Test einmal alle Dokumente.

<a id="tags-that-a-user-may-see"></a>

#### Tags, die ein Benutzer sehen darf

Nicht jeder in einem Haushalt soll jedes Dokument sehen. Mit **Tags, die ein Benutzer sehen darf** in *Wer die Dokumente erhält* gibt der Administrator einigen Benutzern von Nextcloud die Tags von Paperless, deren Dokumente sie sehen dürfen, in einer Tabelle mit einer Zeile pro Benutzer: **Benutzer hinzufügen** fügt einen hinzu, dessen Feld die Benutzer von Nextcloud anbietet und dessen Tags aus Paperless kommen, wie in den anderen Tag-Feldern, wobei ein Tag, den Paperless nicht hat, markiert ist ([Entscheidung 0038](decisions/0038-each-user-may-see-the-documents-with-their-tags.md)). Verlässt du das Feld eines Benutzers mit einer ID, die Nextcloud nicht kennt, sagt die Zeile es sofort. Das geht mit jeder Wahl von *Wer die Dokumente erhält*.

- **Keine Zeile, jedes Dokument, wie bisher.** Ein Benutzer ohne Zeile in der Tabelle, oder mit einer Zeile ohne Tags, sieht, was er bisher sah, ebenso der Zielbenutzer, der immer jedes Dokument erhält: Das Speichern lehnt eine Zeile für den Zielbenutzer ab, einen Benutzer zweimal und einen Benutzer, den Nextcloud nicht hat.
- **Eine Zeile, nur die Dokumente mit einem ihrer Tags.** Ein solcher Benutzer erhält jedes Dokument, das mindestens einen seiner Tags hat, unabhängig von der Groß- und Kleinschreibung der Namen, in einem eigenen Archiv unter demselben Basisordner seiner Dateien, ohne Eingang, außer er erhält auch die Dokumente seines Benutzers von Paperless; gleich, wem das Dokument in Paperless gehört oder wer es ansehen darf. Andere Dokumente erhält er nicht: auch keines, das seinem Benutzer von Paperless gehört oder das dieser ansehen darf, ohne einen der Tags, das dann der Zielbenutzer erhält, wie eines, dessen Eigentümer keinen Benutzer von Nextcloud hat. Die Tags des Archivs, *Ausgeschlossene Tags* und *Nur Dokumente mit diesen Tags spiegeln*, lassen ein Dokument weiterhin aus.
- **Eine eigene Kopie.** Jede Kopie zählt zum Kontingent ihres Benutzers, mit eigenen Freigaben, Versionen und eigener Suche, wie die Kopien der [Dokumente, die Paperless teilt](#documents-that-paperless-shares).
- **Eine Kopie folgt den Tags.** Ein Tag, den ein Dokument in Paperless erhält, gibt es mit dem nächsten Lauf den Benutzern mit diesem Tag, mit dem Webhook innerhalb von Sekunden. Verliert ein Dokument den letzten ihrer Tags, verschwindet ein Tag aus ihrer Zeile oder ihre ganze Zeile, nimmt der nächste Lauf ihre Kopie weg, in ihren Papierkorb; ein Lauf erreicht das Archiv eines Benutzers, dessen Zeile weg ist, bis jede Kopie gegangen ist, auch eines, das nur der Webhook gefüllt hat. Bis sein Papierkorb sie verfallen lässt, kann der Benutzer eine solche Kopie daraus wiederherstellen: Um sie sofort wegzunehmen, leere ihn mit `occ trashbin:cleanup robin`.
- **Ein Tag, den Paperless nicht hat, lässt das Archiv dieses Benutzers, wie es ist.** Nach einem Tippfehler, oder sobald der Tag in Paperless gelöscht ist, würde ein Lauf die Kopien der Dokumente wegnehmen, die ein Benutzer sehen darf, also lässt er sein Archiv, wie es ist, und nennt den Tag als Fehler, während der Zielbenutzer und jeder andere Benutzer ihre Dokumente erhalten. Bei Eigentum je Benutzer warten die Dokumente dieses Benutzers ohne einen anderen seiner Tags dort, wo ihre Kopien sind. **Verbindung testen** nennt einen solchen Tag auch. Ein umbenannter Tag [wirkt weiter wie bisher](#ein-tag-der-in-paperless-umbenannt-oder-gelöscht-wird).
- **Eine Freigabe von Hand zeigt weiter alles, also findet die App sie.** Angenommen, du hast den Ordner *Archiv* früher mit der Familie geteilt. Ein Benutzer mit Tags in dieser Gruppe sieht dann jedes Dokument darin, gleich, welche Tags es hat.
    - **Was zählt:** eine Freigabe des Zielbenutzers, des Basisordners, von etwas darin oder eines Ordners, der ihn enthält, mit einem Benutzer mit Tags oder mit einer Gruppe oder einem Team, in dem er ist.
    - **Wo du sie siehst:** Die Einstellungsseite listet jede solche Freigabe unter der Tabelle, die Verbindungs-Checkliste markiert sie als Fehler, und `occ paperless_sync:status` nennt sie.
    - **Was zu tun ist:** **Diese Freigaben entfernen** fragt zuerst nach und entfernt dann genau diese, für alle, die sie erreichen, nach deinem Passwort. Die App entfernt nie selbst eine Freigabe.
- **Freigaben, die die App nicht beurteilen kann.** Eine Freigabe mit einer Talk-Unterhaltung oder einem Deck-Board listet sie mit einer Warnung, als eine, die einen Benutzer mit Tags vielleicht erreicht, weil Nextcloud ihr nicht sagt, wer deren Mitglieder sind. Ein Link nennt niemanden, und eine Freigabe mit einer E-Mail-Adresse oder einem anderen Server erreicht keinen Benutzer dieser Nextcloud: Prüfe diese selbst in Dateien.
- **Paperless Unified Search zeigt ihnen dasselbe.** Es liest dieselben Zeilen und zeigt einem solchen Benutzer nur die Dokumente mit einem seiner Tags, in der Suche, im Dashboard und in seinen Benachrichtigungen. Ohne Paperless Sync hat Unified Search keine Zeilen und zeigt jedem Benutzer, was es bisher zeigte.

Ein Testlauf listet jede Änderung mit ihrem Benutzer, starte also nach einer Änderung der Tabelle einen: Der Testlauf ungespeicherter Zeilen verlangt zuerst ein Speichern, denn sie entscheiden, wessen Archive ein Lauf liest.

<a id="a-saved-view-for-one-user"></a>

#### Eine gespeicherte Ansicht für einen Benutzer

Alles für dich und ein Teil für die Steuerberatung: Eine Zeile von *Tags, die ein Benutzer sehen darf* nimmt auch eine gespeicherte Ansicht von Paperless, neben Tags oder allein. Ihr Feld bietet die gespeicherten Ansichten unter den Tags an. Der Benutzer erhält die Dokumente, die Paperless in der Ansicht zeigt, etwa die Rechnungen dieses Jahres, in einem eigenen Archiv, während das Archiv des Zielbenutzers vollständig bleibt. Kommt ein Dokument in die Ansicht, bringt der nächste Lauf seine Kopie, und verlässt es die Ansicht, geht seine Kopie wie die eines Dokuments, das den letzten seiner Tags verloren hat.

<!-- The picture comes from tests/e2e/screenshots.mjs. -->
<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/de/settings-user-view-dark.png">
  <img alt="Tags, die ein Benutzer sehen darf, aufgeklappt: eine Zeile mit dem Benutzer accountant und der gespeicherten Ansicht Tax return von Paperless und der Knopf Benutzer hinzufügen" src="images/de/settings-user-view-light.png">
</picture>

1. **Zeige dem Konto der App die Ansicht** und lass das Konto gespeicherte Ansichten anzeigen, wie es die ersten beiden Schritte von [Eine gespeicherte Ansicht spiegeln](#eine-gespeicherte-ansicht-spiegeln) sagen.
2. **Füge den Benutzer** zur Tabelle hinzu, wähle die Ansicht in seiner Zeile und speichere. Der Benutzer braucht ein Konto in Nextcloud, keines in Paperless.
3. **Starte einen Testlauf.** Sein Bericht nennt jede Kopie, die der Benutzer erhalten würde. **Verbindung testen** sagt, wie viele Dokumente die Ansicht zeigt.

Was für eine solche Ansicht gilt:

- **Sie zeigt nie mehr, als dein Archiv enthält.** Der Eingang von Paperless, ausgeschlossene Tags, Tags zum Spiegeln und eine gespeicherte Ansicht für das Archiv lassen ein Dokument für alle aus, was auch immer die Ansicht eines Benutzers zeigt.
- **Wer die Ansicht in Paperless ändern darf, entscheidet, was der Benutzer sieht,** denn die Läufe folgen ihren Filtern. Teile sie also mit dem Konto der App zum Anzeigen und mit niemandem zum Bearbeiten.
- **Keine unsichere Antwort nimmt eine Kopie weg.** Solange die Ansicht gar kein Dokument zeigt oder ihre Suche ein Dokument nicht mehr findet, etwa während Paperless seinen Suchindex neu aufbaut, bleiben die Kopien, und der Bericht sagt es. Um den Zugang eines Benutzers zu beenden, entferne seine Zeile: Die nächsten Läufe nehmen jede Kopie weg.
- **Eine Ansicht, der ein Lauf nicht folgen kann, hält nur dieses Archiv an.** Wurde die Ansicht gelöscht, ist sie nicht mehr mit dem Konto geteilt oder hat sie einen Filter, den die App nicht kennt, behält der Benutzer, was er hat, und erhält nichts Neues, und der Bericht nennt den Grund. Jedes andere Archiv geht weiter.
- **Paperless Unified Search zeigt dem Benutzer dasselbe.** In der Suche, im Dashboard und in seinen Benachrichtigungen trifft er genau die Dokumente, die die Läufe in seine Dateien gelegt haben, ein neues Dokument der Ansicht also nach dem nächsten Lauf. Eine Version davon, die gespeicherte Ansichten noch nicht kennt, hält die Ansicht für ein Tag, das kein Dokument hat, und zeigt ihm weniger, nie mehr, also aktualisiere beide Apps. In Dateien findet er sie alle.

Die Einstellung merkt sich die ID der Ansicht zwischen den Tags, etwa `accountant = Steuer, view:3`, sodass ein neuer Name in Paperless nichts ändert.

<a id="folder-names"></a>

### Ordnernamen

Eine neue Installation schlägt die Namen ihrer Ordner und die Ersatznamen für Metadaten, die einem Dokument fehlen, in der Standardsprache von Nextcloud vor, `default_language` in seiner `config.php`. Ein Nextcloud ohne Standardsprache und eine Sprache, für die die App noch keine Übersetzung hat, bekommen die englischen Namen; eine regionale Variante, etwa `de_CH`, bekommt die ihrer Sprache, und ebenso das förmliche Deutsch von `de_DE`, das für das *Sie* seiner Texte einen eigenen Katalog hat. Traditionelles Chinesisch bekommt für `zh_TW` die Namen von Taiwan und für `zh_HK` von Hongkong die englischen, da es dafür noch keinen eigenen Katalog gibt:

| Einstellung | Englisch, und jede Sprache ohne Übersetzung | Deutsch: `de`, `de_DE` und die anderen Varianten | Französisch: `fr` und seine Varianten | Spanisch: `es` und seine Varianten | Vereinfachtes Chinesisch: `zh_CN` | Traditionelles Chinesisch: `zh_TW` | Niederländisch: `nl` und seine Varianten |
| --- | --- | --- | --- | --- | --- | --- | --- |
| Basisordner | `Documents/Paperless` | `Dokumente/Paperless` | `Documents/Paperless` | `Documentos/Paperless` | `文档/Paperless` | `文件/Paperless` | `Documenten/Paperless` |
| Archivordner | `Archive` | `Archiv` | `Archives` | `Archivo` | `归档` | `封存` | `Archief` |
| Eingangsordner | `Inbox` | `Eingang` | `Boîte de réception` | `Bandeja de entrada` | `收件箱` | `收件匣` | `Inbox` |
| Fehlerordner | `Failed imports` | `Fehler` | `Imports échoués` | `Importaciones fallidas` | `导入失败` | `匯入失敗` | `Mislukte imports` |
| Gelöscht-Ordner | `_Deleted` | `_Gelöscht` | `_Supprimés` | `_Eliminados` | `_已删除` | `_已刪除` | `_Verwijderd` |
| Fehlender Korrespondent | `_No correspondent` | `_Ohne Korrespondent` | `_Sans correspondant` | `_Sin interlocutor` | `_无往来方` | `_無關聯方` | `_Geen correspondent` |
| Fehlender Dokumenttyp | `_No document type` | `_Ohne Dokumenttyp` | `_Sans type de document` | `_Sin tipo de documento` | `_无文档类型` | `_無文件類型` | `_Geen documenttype` |
| Fehlendes Datum | `_No date` | `_Ohne Datum` | `_Sans date` | `_Sin fecha` | `_无日期` | `_無日期` | `_Geen datum` |
| Fehlender Titel | `Untitled` | `Ohne Titel` | `Sans titre` | `Sin título` | `无标题` | `無標題` | `Zonder titel` |

Die Einstellungsseite zeigt die vorgeschlagenen Namen vor dem ersten Speichern, sodass du sie vor dem ersten Lauf ändern kannst, und das Speichern behält sie so, wie die Seite sie zeigt. Danach ändert sich ein Name nur, wenn du ihn änderst: Weder eine andere Standardsprache von Nextcloud noch ein Update benennt einen Ordner um. Der erste Lauf speichert die Namen, die er verwendet, also gilt das auch für eine mit `occ` eingerichtete Installation, die sie nie gespeichert hat. Die Sprache ist die von Nextcloud, nicht die des Administrators, der die Einstellungen öffnet, damit jeder Administrator und jeder geplante Lauf dieselben Namen sehen. Für die deutschen Namen auf einem Nextcloud ohne Standardsprache setze sie vor dem Speichern, mit `occ config:system:set default_language --value=de`, oder tippe die Namen ein.

Eine Installation, die auf einem französischen, spanischen, niederländischen oder chinesischen Nextcloud in Gebrauch ist, behält die englischen Namen aus den Versionen vor diesen Sprachen, auch wenn sie direkt von einer Version vor Französisch und Spanisch aktualisiert wird. Noch frühere Versionen haben in jeder Sprache die deutschen Namen vorgeschlagen. Eine Installation, die eine von ihnen eingerichtet hat, mit einem Zielbenutzer oder mit einem Lauf, der Kopien oder Importe hinterlassen hat, behält sie mit dem Update, auch die, die sie nie gespeichert hat, etwa nach einer Einrichtung mit `occ`, damit ihr Archiv bleibt, wo es ist:

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/diagrams/which-folder-names-an-installation-uses.de.dark.svg">
  <img src="images/diagrams/which-folder-names-an-installation-uses.de.svg" alt="Welche Ordnernamen eine Installation verwendet: Für jeden Ordnernamen und jeden Ersatznamen verwendet eine Installation den Namen, den ihre Einstellungen gespeichert haben, gleich in welcher Sprache. Eine Installation, die eine frühere Version eingerichtet hat, mit einem Zielbenutzer oder mit Kopien und Importen ihrer Läufe, behält für einen Namen, den sie nie gespeichert hat, den deutschen Namen dieser Versionen, etwa Archiv. Eine Installation, die auf einer Nextcloud in einer anderen Sprache als Deutsch läuft, etwa Französisch, Spanisch, Niederländisch oder Chinesisch, behält den englischen Namen aus den Versionen vor dieser Sprache. Eine neue Installation schlägt den Namen in der Standardsprache von Nextcloud vor, wenn die App einen Katalog für diese Sprache oder für ihre allgemeine Sprache hat, etwa Deutsch für de_CH, und sonst auf Englisch, etwa Archive. Das Speichern der Einstellungen behält die Namen, die die Seite zeigt, und der erste Lauf speichert einen Namen, den er verwendet, sodass danach keine andere Sprache den Ordner umbenennt. Die Fragen sind indigo und die Namen in Nextcloud blau.">
</picture>

Das Umbenennen des Basisordners oder des Archivordners eines Archivs in Gebrauch verschiebt seine Dateien in den nächsten Läufen, im Rahmen der Batchgröße, wie es eine neue [Pfadvorlage](#variablen-der-pfadvorlage) tut.

<a id="conflict-policy"></a>

### Dateikonflikt-Regel

Die *Dateikonflikt-Regel* entscheidet, was ein Lauf tut, wenn am Pfad eines Dokuments eine andere Datei als seine eigene Kopie liegt, etwa eine Datei, die jemand dort abgelegt hat, oder eine Kopie, die jemand in Nextcloud bearbeitet hat. Die Kopie, die die App geschrieben hat, ist nie im Weg: Ein neuer Inhalt ihres Dokuments geht in dieselbe Datei.

- **Synchronisierte Datei ersetzen**, der Standard: Der Lauf schreibt das Dokument aus Paperless in die Datei, die dort liegt, und sie bleibt dieselbe Datei mit ihren Freigaben. Nextcloud behält den vorigen Inhalt, etwa eine Bearbeitung, als Version der Datei. Eine Datei im Weg einer Kopie, die an einen neuen Pfad wandert, wird stattdessen gelöscht und geht dorthin, wohin die [Löschungen](#löschsicherheit) des Laufs gehen.
- **Überspringen und Konflikt melden**: Der Lauf lässt eine Datei eines anderen, wie sie ist, ebenso eine Kopie, die jemand bearbeitet hat, wenn ihr Dokument einen neuen Inhalt bekommt, auch während der Lauf diesen Inhalt herunterlädt, und meldet `Nextcloud file conflict at …` als Fehler des Dokuments, in jedem Lauf, bis die Datei weg ist, und schreibt oder verschiebt das Dokument dort nicht. Die Kopie der App, die noch den Inhalt ihres letzten Herunterladens hat, ist kein Konflikt: Der Lauf aktualisiert sie. Das gilt auch für eine Kopie, die ein Lauf geschrieben oder verschoben hat, bevor er anhielt, etwa bei einem Neustart des Servers, ohne ihren Pfad zu speichern: Ist die Kopie, die die App kennt, weg, dann ist eine Datei am Pfad mit dem Inhalt der Kopie der App oder des Dokuments, nach der Prüfsumme von Paperless, die eigene der App.

**Ein Pfad, der sich nur in Groß- und Kleinbuchstaben ändert, ist kein Konflikt,** auch auf einem Speicher, der sie nicht unterscheidet, etwa einer SMB-Freigabe oder vielen NAS: Wird aus dem Korrespondenten *ACME* *Acme*, benennt der Lauf die Kopien und ihren Ordner um.

> [!WARNING]
> Die Dateien des Archivs sind ein Spiegel von Paperless und mit Absicht nur zum Lesen da: Nichts geht von ihnen zurück zu Paperless. Der nächste Lauf schreibt eine Kopie, die du gelöscht oder umbenannt hast, neu an ihren Pfad, und wenn sich ihr Dokument in Paperless ändert, kann ein Lauf seinen neuen Inhalt über eine Kopie schreiben, die du bearbeitet hast, oder einen Konflikt für sie melden, wenn Konflikte übersprungen werden. Bearbeite Dokumente in Paperless, und kopiere eine Datei aus dem Archiv heraus, um eine eigene Fassung zu behalten.

<a id="path-template-variables"></a>

### Variablen der Pfadvorlage

Die Variablen haben die Namen, die Paperless-ngx für seine eigenen Dateinamen, `PAPERLESS_FILENAME_FORMAT`, und für seine Speicherpfade verwendet, also funktioniert eine solche Vorlage hier, sobald `{{ id }}` hinzukommt, außer sie verwendet Logik von Jinja, einen anderen Filter als `get_cf_value` der Zusatzfelder oder eine Variable, die die Tabelle unten nicht nennt; ein Dokument kann auch selbst [seinem Speicherpfad folgen](#speicherpfade-von-paperless). Für ein Dokument, das am 26. August 2026 erstellt und am 1. September hinzugefügt wurde:

| Variable | Wert | Beispiel |
| --- | --- | --- |
| `{{ id }}` | Die ID des Dokuments in Paperless | `123` |
| `{{ doc_pk }}` | Seine ID mit sieben Ziffern, wie Paperless sie schreibt | `0000123` |
| `{{ title }}` | Sein Titel | `Stromrechnung` |
| `{{ correspondent }}` | Der Name seines Korrespondenten | `Stadtwerke` |
| `{{ document_type }}` | Der Name seines Dokumenttyps | `Rechnung` |
| `{{ storage_path }}` | Der Name seines Speicherpfads in Paperless | `Haushalt` |
| `{{ owner_username }}` | Der Benutzername seines Eigentümers in Paperless | `dennis` |
| `{{ tag_list }}` | Die Namen seiner Tags, sortiert und durch Kommas getrennt | `Energie,Steuern` |
| `{{ asn }}` | Seine Archivseriennummer | `1042` |
| `{{ page_count }}` | Die Zahl seiner Seiten | `2` |
| `{{ created }}` | Das Datum des Dokuments | `2026-08-26` |
| `{{ created_year }}`, `{{ created_year_short }}` | Sein Jahr, vier- oder zweistellig | `2026`, `26` |
| `{{ created_month }}`, `{{ created_month_name }}`, `{{ created_month_name_short }}` | Sein Monat, als Zahl, mit seinem Namen oder mit seinem kurzen Namen in der Sprache von Nextcloud | `08`, `August`, `Aug` |
| `{{ created_day }}` | Sein Tag | `26` |
| `{{ added }}` | Das Datum, an dem es zu Paperless hinzugefügt wurde | `2026-09-01` |
| `{{ added_year }}`, `{{ added_year_short }}`, `{{ added_month }}`, `{{ added_month_name }}`, `{{ added_month_name_short }}`, `{{ added_day }}` | Jahr, Monat und Tag dieses Datums, wie die von `{{ created }}` | `2026`, `26`, `09`, `September`, `Sep`, `01` |
| `{{ original_filename }}`, `{{ original_name }}` | Der Name der hochgeladenen Datei, ohne ihre Endung; bei Paperless-ngx 3.x der ihrer neuesten Version | `scan` |
| `{{ extension }}` | Die Endung der exportierten Fassung, mit ihrem Punkt | `.pdf` |
| `{{ custom_fields.<name> }}` | Der Wert des Zusatzfelds dieses Namens | `{{ custom_fields.Rechnungsnummer }}`: `RE-2026-08` |

Die Vorlage muss `{{ id }}` enthalten. Eine Variable kann mit oder ohne Leerzeichen geschrieben werden, etwa `{{id}}`, und wird als `{{ id }}` gespeichert. Jeder Wert kommt als reiner Text in den Pfad, also bleibt ein `$1` oder ein `{{ title }}` in einem Titel, wie es ist.

Ein Zusatzfeld kann auch so geschrieben werden, wie Paperless es schreibt, `{{ custom_fields|get_cf_value("Rechnungsnummer") }}`, mit dem Wert von `{{ custom_fields.Rechnungsnummer }}`. Ein zweiter Text ist der Standard für ein Dokument ohne Wert: `{{ custom_fields|get_cf_value("Rechnungsnummer", "keine") }}` gibt `keine` für ein Dokument, das das Feld nicht hat oder keinen Wert darin; ein leerer Text bleibt leer, wie in Paperless. Der Name und der Standard stehen in doppelten oder einfachen Anführungszeichen und dürfen jedes Zeichen außer `{`, `}`, `/` und ihrem Anführungszeichen enthalten. Eine Vorlage mit einem anderen Filter von Jinja, etwa `{{ title|upper }}`, wird nicht gespeichert, und die Einstellungen nennen den Filter.

Wie die Werte aussehen:

- **Ein fehlender Wert** ist leer, etwa ein Eigentümer, Tags, eine Archivseriennummer oder ein Zusatzfeld, und ein Ordner, den nur ein solcher Wert benennen würde, heißt `Folder`. Ein fehlender Korrespondent, Dokumenttyp, ein fehlendes Datum oder ein fehlender Titel nimmt seinen Ersatznamen aus *Konflikte und Ersatznamen*.
- **Der Name eines Zusatzfelds** wird wie in Paperless geschrieben, mit seinen Leerzeichen und Großbuchstaben, und darf jedes Zeichen außer `{`, `}` und `/` enthalten.
- **Der Wert eines Zusatzfelds:** Ein Auswahlfeld gibt die Bezeichnung seiner Wahl, ein Dokumentlink die IDs der Dokumente, ein Ja-Nein-Feld `true` oder `false` und ein Geldfeld seinen Betrag so, wie Paperless ihn schreibt, etwa `EUR12.30`.
- **Die Namen der Monate** stehen in der Sprache, die Nextcloud erzwingt oder als Standard hat, `force_language` oder `default_language` in seiner `config.php`, und ohne beide auf Englisch, nie in der Sprache dessen, der einen Lauf startet. Die kurzen Namen haben keinen Punkt am Ende, etwa `Mär` auf Deutsch, und sind auf Englisch die ersten drei Buchstaben.
- **Was die Dateien verschiebt:** eine Änderung dieser Sprache, wie eine Änderung der Vorlage. Die Namen in der Sprache von Nextcloud brauchen die PHP-Erweiterung `intl` und sind ohne sie englisch, also verschiebt auch das Installieren oder Entfernen von `intl` die Dateien einer solchen Vorlage.

Die Benutzer und die Zusatzfelder von Paperless werden nur für eine Vorlage gelesen, die sie verwendet, und die Benutzer in jedem Lauf mit [Eigentum je Benutzer](#eigentum-je-benutzer). Für `{{ owner_username }}` braucht das Konto der App in Paperless die Berechtigung, Benutzer anzuzeigen, und für ein Zusatzfeld die Berechtigung, Zusatzfelder anzuzeigen; ohne sie scheitert der Lauf, bevor eine Datei wandert, und nennt die Berechtigung. Ein Zusatzfeld, das Paperless nicht hat, etwa eines mit einem Tippfehler oder eines, das gelöscht wurde, stoppt den Lauf ebenfalls, weil sein Wert im Pfad jedes Dokuments leer wäre.

**Ein Zusatzfeld, das in Paperless umbenannt wird, bleibt in der Vorlage:** Die App merkt sich die ID jedes genannten Felds neben seinem Namen, und der nächste Lauf schreibt den neuen Namen in die Vorlage und sagt das in seinem Bericht. Keine Datei wandert, auch wenn ein neues Feld den früheren Namen bekommt. Ein neuer Name mit einem Schrägstrich oder einer geschweiften Klammer passt in keinen Platzhalter, also hält der Lauf an, bis das Feld einen anderen hat. Die Vorlagen der [Speicherpfade](#speicherpfade-von-paperless) gehören Paperless, und niemand außer dir ändert sie.

Unter der Vorlage zeigen die Einstellungen, wohin die fünf neuesten Dokumente von Paperless mit der Vorlage kämen, die du tippst, einen Moment nachdem du aufhörst, vor dem Speichern, mit den Ersatznamen und den Schaltern der Seite und einem Hinweis für ein Dokument, das ein Lauf überspringt. Die Knöpfe unter dem Feld fügen eine Variable an der Cursorposition ein. Eine ungültige Vorlage sagt dort, warum, wie es das Speichern täte:

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/de/path-preview-dark.png">
  <img alt="Die Pfadvorlage in den Einstellungen, mit einem Knopf für jede Variable darunter und den Pfaden der fünf neuesten Dokumente von Paperless mit der getippten Vorlage, vor einem Speichern" src="images/de/path-preview-light.png">
</picture>

Jeder Dateiname behält die Markierung `[P{{ id }}]` und endet mit `{{ extension }}`: Lässt der letzte Teil der Vorlage sie weg, fügt die App sie an seinem Ende an. Die Markierung hält die Pfade zweier Dokumente auseinander und bindet jede Datei an ihr Dokument.

Jeder Teil des Pfads wird für Nextcloud, macOS und Windows bereinigt: Steuerzeichen und `< > : " / \ | ? *` werden zu `_`, mehrere Leerzeichen zu einem, Leerzeichen und Punkte an den Enden fallen weg, und die Namen von Windows-Geräten, etwa `CON`, `COM1` oder `LPT¹`, bekommen ein führendes `_`.

Nextcloud nimmt Namen mit bis zu 250 Bytes an, und ein kyrillisches Zeichen braucht zwei Bytes, ein chinesisches drei und ein Emoji vier. Also hat ein Ordnername höchstens 200 Bytes und ein Dateiname höchstens 217, was Platz für den temporären Namen eines Schreibvorgangs lässt. Ein Name, der länger wäre, wird nur in seinem Freitext gekürzt: dem Titel, dem Korrespondenten, dem Dokumenttyp, dem Speicherpfad und dem ursprünglichen Dateinamen, der längste zuerst. Der Text der Vorlage, die Daten, die Markierung und die Endung bleiben ganz:

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/diagrams/how-a-part-of-the-path-is-built.de.dark.svg">
  <img src="images/diagrams/how-a-part-of-the-path-is-built.de.svg" alt="Wie ein Teil des Pfads entsteht: Die Werte kommen als reiner Text in den Teil der Vorlage, und der Teil wird bereinigt. Solange er mehr Bytes hat, als Nextcloud erlaubt, wird der längste der Freitextwerte gekürzt, sodass der Text der Vorlage, die Daten, die Markierung und die Endung ganz bleiben. Der Dateiname endet dann mit der Endung.">
</picture>

<a id="storage-paths-of-paperless"></a>

### Speicherpfade von Paperless

Mit *Speicherpfad eines Dokuments in Paperless verwenden* in *Ordner und Dateinamen* kommt ein Dokument mit einem [Speicherpfad](https://docs.paperless-ngx.com/advanced_usage/#storage-paths) in Paperless dorthin, wo Paperless es ablegt: unterhalb des Archivordners an den Pfad der Vorlage seines Speicherpfads. Jedes andere Dokument folgt der Pfadvorlage. So ist die Ordnung deiner Speicherpfade, etwa einer für jede Art von Dokument, oder `{{ owner_username }}` vorne für einen Baum je Benutzer, auch die Ordnung des Archivs, ohne eine Pfadvorlage, die sie wiederholt. Der Schalter ist anfangs aus.

Die Vorlage eines Speicherpfads folgt den Regeln der Pfadvorlage, mit [denselben Variablen](#variablen-der-pfadvorlage), und ihr letzter Teil ist der Name der Datei: Die App fügt dort die Markierung `[P{{ id }}]` und die Endung an, so wie Paperless die Endung anfügt, also muss die Vorlage `{{ id }}` nicht nennen. Der Speicherpfad `{{ created_year }}/{{ correspondent }}/{{ title }}` legt eine Stromrechnung im Archivordner unter `2026/Stadtwerke/Stromrechnung [P123].pdf` ab. Leere Teile, etwa der in `Steuern//{{ title }}`, fallen weg.

Ein Speicherpfad, dessen Vorlage die App nicht so darstellen kann wie Paperless, lässt seine Dokumente bei der Pfadvorlage: einer mit Logik von Jinja, etwa `{% if %}`, einem anderen Filter als `get_cf_value`, einer Variable, die die Tabelle der Pfadvorlage nicht nennt, etwa `{{ tags }}`, einem Platzhalter älterer Versionen von Paperless, etwa `{created_year}`, oder einem Zusatzfeld, das Paperless nicht hat. Der Bericht jedes Laufs und jedes Testlaufs nennt solche Speicherpfade einmal, auf der Kommandozeile als `STORAGE PATHS NOT FOLLOWED`, und die Vorschau unter der Pfadvorlage nennt die der neuesten Dokumente:

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/diagrams/where-a-document-with-a-storage-path-goes.de.dark.svg">
  <img src="images/diagrams/where-a-document-with-a-storage-path-goes.de.svg" alt="Wohin ein Dokument mit einem Speicherpfad kommt: Mit Speicherpfad eines Dokuments in Paperless verwenden fragt ein Lauf bei jedem Dokument, ob es in Paperless einen Speicherpfad hat. Ein Dokument ohne einen folgt der Archiv-Pfadvorlage. Bei einem mit Speicherpfad fragt der Lauf, ob die App seine Vorlage darstellen kann: nur die Variablen der Pfadvorlage, ein Zusatzfeld, das Paperless hat, und get_cf_value als einziger Filter. Kann sie es, kommt das Dokument unterhalb des Archivordners an den Pfad dieser Vorlage, und sein Dateiname bekommt die Markierung [P123] und seine Endung. Kann sie es nicht, wegen Logik von Jinja, eines anderen Filters, einer unbekannten Variable oder eines Zusatzfelds, das Paperless fehlt, folgt das Dokument der Archiv-Pfadvorlage, und der Bericht des Laufs, der Testlauf und die Vorschau nennen den Speicherpfad einmal. Das Ein- oder Ausschalten verschiebt die Kopien wie eine neue Vorlage: Jede bleibt dieselbe Datei, mit ihren Freigaben.">
</picture>

Das Konto der App sieht nur die Speicherpfade ohne Eigentümer, seine eigenen und die, die mit ihm geteilt sind. Paperless macht die Person, die einen Speicherpfad anlegt, zu seinem Eigentümer, also teile jeden Speicherpfad mit dem Konto (oder entferne seinen Eigentümer), bevor du den Schalter einschaltest: Die Dokumente eines Speicherpfads, den das Konto nicht sieht, folgen der Pfadvorlage, und der Bericht und die Vorschau nennen ihn mit seiner ID, etwa `#9`.

Die Vorschau und ein Testlauf nehmen den Schalter der Seite schon vor dem Speichern. Das Ein- oder Ausschalten verschiebt die Kopien wie eine neue Pfadvorlage, in den folgenden Läufen und im Rahmen der Batchgröße: Jede Kopie bleibt dieselbe Datei, mit ihren Freigaben, Kommentaren und Tags. Ein Speicherpfad, der `{{ owner_username }}` oder ein Zusatzfeld verwendet, lässt einen Lauf die Benutzer oder die Zusatzfelder von Paperless lesen, für die das Konto der App die Berechtigung zum Anzeigen braucht; ohne sie scheitert der Lauf, bevor eine Datei wandert, und nennt die Berechtigung.

<a id="which-documents-the-archive-mirrors"></a>

### Welche Dokumente das Archiv spiegelt

Das Archiv spiegelt jedes Dokument, das das Konto des Tokens in Paperless sehen darf, bis auf zwei Arten, die *Welche Dokumente nach Nextcloud kommen* auslässt:

- **Dokumente im Posteingang von Paperless,** die mit einem seiner Posteingangs-Tags, nicht die Dateien des [Nextcloud-Eingangs](#nextcloud-eingang), solange *Paperless-Posteingangsdokumente überspringen* an ist, wie es das von Anfang an ist, damit ein Dokument wartet, bis es fertig ist.
- **Dokumente mit einem ausgeschlossenen Tag,** einem der *Zusätzlich ausgeschlossenen Paperless-Tags*, etwa `Private`.

**Nur Dokumente mit diesen Tags spiegeln** dreht das um, für ein Archiv eines Teils von Paperless, etwa der Dokumente, die eine Familie teilt: Mit Tags in der Liste, etwa `Nextcloud`, spiegelt das Archiv nur die Dokumente, die mindestens einen davon haben, und lässt die anderen in Paperless in Ruhe. Ein ausgeschlossener Tag und der Posteingang gehen weiter vor, sodass ein Dokument mit den Tags `Nextcloud` und `Private` draußen bleibt. Leer, wie sie es von Anfang an ist, spiegelt die Liste jedes Dokument.

Ein Dokument, das das Archiv verlässt, weil es seinen letzten Tag zum Spiegeln verloren oder einen ausgeschlossenen Tag bekommen hat, verliert seine Kopie im nächsten Lauf, den der Bericht als *Ausgeschlossen* führt: Die Kopie geht, wie es die [Löschsicherheit](#löschsicherheit) beschreibt, mit den Ordnern, die sie leert, im Rahmen der [Batchgröße](#batchgröße). Bekommt das Dokument seinen Tag wieder, exportiert es der nächste Lauf wieder. Ein Testlauf zeigt, welche Kopien eine neue Liste entfernen würde, bevor du sie speicherst, und wie viele insgesamt, wenn ein Lauf sie nicht auf einmal entfernt (`COPIES GO` auf der Kommandozeile), sodass eine Liste, die ein Archiv von Tausenden leert, nicht nach hundert aussieht. Die Vorschau unter der Pfadvorlage markiert die neuesten Dokumente, die ein Lauf überspringt.

Ein Lauf vergleicht die Namen ohne Rücksicht auf Groß- und Kleinschreibung, wie bei den ausgeschlossenen Tags, und das Feld übernimmt die Schreibweise von Paperless. Jeder Tag zum Spiegeln muss ein Tag von Paperless sein: Ein Name mit einem Tippfehler, oder einer, der in Paperless gelöscht wurde, würde sonst die Kopien jedes Dokuments entfernen, das bleiben soll. Deshalb hält der Export an, bevor sich eine Datei ändert, mit *Paperless hat keinen Tag namens „…“, den „Nur Dokumente mit diesen Tags spiegeln“ nennt*, und die Vorschau unter der Pfadvorlage sagt dasselbe schon beim Tippen; der Eingang schickt seine Dateien weiter.

<a id="mirror-a-saved-view"></a>

#### Eine gespeicherte Ansicht spiegeln

Ein Tag sagt, was ein Dokument ist, und eine gespeicherte Ansicht von Paperless sagt, welche Dokumente du willst: jeden Vertrag, der noch läuft, die Rechnungen dieses Jahres oder was eine Suche findet. **Nur die Dokumente einer gespeicherten Ansicht**, zugeklappt in *Welche Dokumente nach Nextcloud kommen*, macht eine solche Ansicht zum Archiv: Es enthält die Dokumente, die Paperless in der Ansicht zeigt, nach jedem ihrer Filter, und folgt ihnen. Kommt ein Dokument in die Ansicht, bringt der nächste Lauf seine Kopie, und verlässt es sie, geht seine Kopie wie die eines ausgeschlossenen Dokuments. Der Posteingang von Paperless, ausgeschlossene Tags und Tags zum Spiegeln lassen weiterhin Dokumente aus, und mit [Eigentum je Benutzer](#eigentum-je-benutzer) bekommt jeder weiterhin nur seine eigenen.

<!-- The picture comes from tests/e2e/screenshots.mjs. -->
<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/de/settings-saved-view-dark.png">
  <img alt="Nur die Dokumente einer gespeicherten Ansicht, aufgeklappt: die Liste der gespeicherten Ansichten von Paperless, in der Contracts and insurance gewählt ist, und was das Archiv dann enthält" src="images/de/settings-saved-view-light.png">
</picture>

1. **Zeige dem Konto der App die Ansicht.** In Paperless-ngx 3.x öffne *Gespeicherte Ansichten*, klicke neben der Ansicht auf *Berechtigungen* und lass das Konto sie anzeigen. Paperless-ngx 2.x zeigt eine gespeicherte Ansicht nur ihrem Eigentümer: Melde dich in Paperless als das Konto der App an und speichere die Ansicht dort, oder ändere ihren Eigentümer als Superuser unter `/admin/documents/savedview/` von Paperless.
2. **Lass das Konto gespeicherte Ansichten anzeigen,** mit der Berechtigung **Anzeigen** für gespeicherte Ansichten. Die App braucht sie nur für diese Einstellung.
3. **Wähle die Ansicht** und starte vor dem Speichern einen Testlauf: Sein Bericht listet die Kopien auf, die kommen und gehen würden, und sagt, wie viele insgesamt gehen, wenn ein Lauf sie nicht auf einmal entfernt.

Die Einstellung merkt sich die ID der Ansicht. Ein Skript findet sie am Ende der Adresse der Ansicht in Paperless, etwa 3 in `/view/3`, und 0 steht für alle Dokumente:

```sh
occ config:app:set paperless_sync saved_view --value=3 --type=integer --lazy
```

Was eine Änderung der Ansicht in Paperless bewirkt:

| In Paperless | In Nextcloud |
| --- | --- |
| Die Ansicht bekommt einen anderen Namen | Nichts ändert sich, und der Bericht nennt den neuen Namen einmal. |
| Ihre Filter ändern sich | Das Archiv folgt mit den nächsten Läufen, im Rahmen der [Batchgröße](#batchgröße). Wer die Ansicht ändern darf, entscheidet also, was das Archiv enthält, auch für alle, mit denen du es teilst. |
| Sie zeigt gar kein Dokument | Jede Kopie bleibt, und der Bericht sagt es, bis die Ansicht wieder ein Dokument zeigt. Eine leere Ansicht leert nie das Archiv. |
| Paperless baut seinen Suchindex neu auf | Eine Ansicht, die sucht, zeigt so lange nichts oder zu wenig. Eine Kopie geht erst, wenn die Suche von Paperless ihr Dokument überhaupt findet. |
| Die Ansicht wird gelöscht oder nicht mehr mit dem Konto geteilt | Jeder Lauf hält an, bevor sich eine Kopie ändert, und sagt, warum. |
| Ein Tag, ein Korrespondent, ein Dokumenttyp oder ein Speicherpfad ihrer Filter wird gelöscht | Dasselbe. Nimm ihn in Paperless aus der Ansicht, und die Läufe gehen weiter. |
| Sie hat einen Filter, den die App nicht kennt, oder *Ähnliche Dokumente*, deren Ergebnis sich mit jedem neuen Dokument ändert | Dasselbe, schon auf der Einstellungsseite. |

Die Ansicht zeigt, was Paperless dem *Konto der App* in ihr zeigt, und das kann weniger sein, als du siehst. Ein Archiv spiegelt eine Ansicht; wer von einem vollständigen Archiv nur einen Teil sehen soll, bekommt [eine eigene Ansicht](#eine-gespeicherte-ansicht-für-einen-benutzer) oder [Tags, die er sehen darf](#tags-die-ein-benutzer-sehen-darf) ([Entscheidung 0743](decisions/0743-the-archive-follows-a-saved-view-but-never-an-answer-that-looks-empty.md)).

#### Ein Tag, der in Paperless umbenannt oder gelöscht wird

**Ein umbenannter Tag wirkt weiter wie bisher.** Die App merkt sich zu jedem ausgeschlossenen Tag, jedem Tag zum Spiegeln, jedem [Tag, den ein Benutzer sehen darf](#tags-die-ein-benutzer-sehen-darf), und jedem der [Tags für jeden Import](#tags-des-eingangs) neben dem Namen auch die ID. Der nächste Lauf findet den Tag unter seinem neuen Namen und schreibt diesen Namen in die Einstellung. Der Bericht des Laufs und das Protokoll von Nextcloud sagen es. Einen neuen Namen mit einem Komma kann eine Einstellung nicht aufnehmen: Der Tag wirkt wie bisher, und jeder Bericht bittet um einen anderen Namen. Ein Ordner des Eingangs und eine [Regel von Flow](#durch-eine-regel-von-flow-senden) behalten den Namen, den du ihnen gegeben hast, und geben ihren Dateien weiterhin den umbenannten Tag ([Entscheidung 0727](decisions/0727-every-name-of-paperless-follows-a-rename.md)).

**Ein gelöschter Tag hält zurück, was von ihm abhing,** da Paperless nicht mehr sagt, welche Dokumente ihn hatten:

- Ein ausgeschlossener Tag: Die Dokumente ohne Kopie im Archiv warten, und die Kopien bleiben aktuell. Jeder Bericht, die Einrichtungsprüfung von Nextcloud und **Verbindung testen** sagen es.
- Ein Tag zum Spiegeln: Der Export hält an, bevor sich eine Datei ändert.
- Ein Tag, den ein Benutzer sehen darf: Das Archiv dieses Benutzers bleibt, wie es ist.

Entferne den Tag aus der Einstellung und speichere, und der nächste Lauf geht weiter. Ein neuer Tag mit demselben Namen lässt sich danach hinzufügen, sobald seine Dokumente ihn haben. Dieselbe Meldung kommt, wenn nur das Konto der App den Tag nicht mehr sieht: Lass es den Tag wieder anzeigen, mehr ist nicht nötig. Ein ausgeschlossener Tag, der kein Dokument herausgehalten hat, hält nach dem Löschen auch keines zurück.

**Ein Name, den Paperless nie hatte,** etwa ein Tippfehler, hält kein Dokument heraus, und jeder Bericht sagt es.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/diagrams/which-documents-the-archive-mirrors.de.dark.svg">
  <img src="images/diagrams/which-documents-the-archive-mirrors.de.svg" alt="Welche Dokumente das Archiv spiegelt: Ein Lauf prüft zuerst, dass Paperless jeden Tag zum Spiegeln und die gespeicherte Ansicht der Einstellungen hat; fehlt etwas davon, hält der Export an, bevor sich eine Datei ändert. Dann stellt er jedem aktiven Dokument vier Fragen. Ein Dokument im Posteingang von Paperless, solange die Einstellungen den Posteingang überspringen, bleibt draußen, ebenso ein Dokument mit einem ausgeschlossenen Tag. Nennen die Einstellungen Tags zum Spiegeln, bleibt auch ein Dokument ohne jeden davon draußen, und ebenso eines, das die gespeicherte Ansicht der Einstellungen nicht zeigt. Jedes andere Dokument wird gespiegelt. Ein Dokument, das draußen bleibt, verliert seine Kopie im Archiv, im Rahmen der Batchgröße.">
</picture>

**Archivversion oder Original:** Mit *Paperless-Archivversionen bevorzugen* an, wie es das von Anfang an ist, ist die Kopie eines Dokuments seine Archivversion, das PDF, das Paperless aus ihm macht, mit dem Text seiner Texterkennung als Ebene, die sich durchsuchen und kopieren lässt. Ausgeschaltet sind die Kopien die Originale, wie sie zu Paperless kamen: in ihren eigenen Dateitypen, etwa Bilder oder Office-Dokumente, und ein Scan ohne Textebene. Ein Dokument ohne Archivversion kommt in jedem Fall als sein Original.

<a id="metadata-next-to-the-archive"></a>

### Metadaten neben dem Archiv

Mit *Metadaten neben das Archiv schreiben* in *Welche Dokumente nach Nextcloud kommen*, das von Haus aus aus ist, schreibt jeder Lauf, was Paperless über jedes Dokument weiß, in den Ordner `.paperless` des Archivordners. Dann beschreibt sich das Archiv auch ohne Paperless selbst: wenn du zu einem anderen System wechselst, nur Nextcloud sicherst oder das Archiv jemandem ohne Konto in Paperless gibst. Dateien zeigt den Ordner, sobald *Versteckte Dateien anzeigen* in seinen Einstellungen an ist.

> [!IMPORTANT]
> Die Notizen und die Zusatzfelder der Dokumente, etwa eine private Bemerkung, eine IBAN oder eine Vertragsnummer, blieben bisher in Paperless. Mit der Einstellung kann sie in `.paperless` lesen, wer den Archivordner öffnen kann, auch über eine Freigabe oder einen öffentlichen Link des Archivordners oder eines Ordners darüber. Prüfe die Freigaben, bevor du sie einschaltest.

- **Eine Begleitdatei für jede Kopie,** `.paperless/P123.json` für das Dokument 123: sein Titel, sein Korrespondent, Dokumenttyp und Speicherpfad mit ihren Namen, seine Tags, wann es erstellt, hinzugefügt und zuletzt geändert wurde, seine Archivseriennummer, sein ursprünglicher Dateiname, MIME-Typ und seine Seitenzahl, seine Notizen mit ihren Verfassern, seine Zusatzfelder mit ihren Namen, ein Auswahlfeld mit der Bezeichnung seiner Wahl, ob die Kopie das Original oder die Archivversion ist, mit ihrer SHA-256, und die Adresse des Dokuments in Paperless.
- **Ein Verzeichnis des Archivs,** `.paperless/index.csv`, mit einer Zeile für jede Begleitdatei: die ID, der Titel, der Korrespondent, der Dokumenttyp, die Tags und die Daten, der Pfad der Kopie unterhalb des Archivordners, der Zustand des Dokuments, `active`, `trash` oder `missing`, die Adresse in Paperless und die SHA-256 der Kopie und der Begleitdatei.
    - Es ist CSV in UTF-8 mit Kommas. LibreOffice Calc öffnet es mit einem Doppelklick. In Excel nimm *Daten* → *Aus Text/CSV*, da sein Doppelklick eine Datei am Trennzeichen seiner Sprache teilt, im Deutschen am Semikolon.
    - Ein Wert, den eine Tabellenkalkulation für eine Formel halten würde, einer, der mit `=`, `+`, `-` oder `@` beginnt, beginnt im Verzeichnis mit einem Apostroph, und die Begleitdatei hat ihn, wie er ist.

Die Begleitdatei eines Dokuments, hier mit der Archivversion seiner Kopie:

```json
{
    "version": 1,
    "id": 123,
    "title": "Monthly invoice",
    "correspondent": "Example GmbH",
    "document_type": "Invoice",
    "storage_path": null,
    "tags": [
        "Electricity",
        "Paid"
    ],
    "created": "2026-08-26",
    "added": "2026-08-26T10:00:00+02:00",
    "modified": "2026-09-01T09:00:00+02:00",
    "archive_serial_number": 42,
    "original_file_name": "scan.pdf",
    "mime_type": "application/pdf",
    "page_count": 2,
    "notes": [
        {
            "note": "Paid on 1 September.",
            "created": "2026-09-01T09:00:00+02:00",
            "user": "anna"
        }
    ],
    "custom_fields": [
        {
            "name": "Invoice number",
            "type": "string",
            "value": "INV-2026-08"
        }
    ],
    "file": {
        "version": "archive",
        "sha256": "9fae5fe3947195044d068993bb1c63bd15029aab64fdc4827ee6d9e08b304d84"
    },
    "url": "https://paperless.example.com/documents/123/details"
}
```

Und seine Zeile im Verzeichnis, unter den Namen der Spalten, die Prüfsummen hier gekürzt:

```csv
id,title,correspondent,document_type,tags,created,added,modified,archive_serial_number,path,state,sha256,url,metadata_sha256
123,Monthly invoice,Example GmbH,Invoice,"Electricity, Paid",2026-08-26,2026-08-26T10:00:00+02:00,2026-09-01T09:00:00+02:00,42,Example GmbH/Invoice/2026/2026-08-26 - Monthly invoice [P123].pdf,active,9fae5fe3…,https://paperless.example.com/documents/123/details,5d41402a…
```

Ein Lauf schreibt eine Begleitdatei nur, wenn sich ihr Inhalt ändert, etwa nach einer Änderung des Dokuments in Paperless oder des Namens seines Korrespondenten: Das Verzeichnis hält die SHA-256 jeder Begleitdatei, sodass ein Lauf für alle eine Datei liest. Eine Kopie im Gelöscht-Ordner behält ihre Begleitdatei, und ihre Zeile nennt ihren Pfad dort und den Zustand ihres Dokuments. Eine Begleitdatei geht mit ihrer Kopie, nach denselben Regeln der [Löschsicherheit](#löschsicherheit): wenn ein Lauf die Kopie eines Dokuments löscht, das Paperless gelöscht hat, oder die Kopie eines Dokuments mit einem ausgeschlossenen Tag entfernt.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/diagrams/how-a-run-keeps-the-metadata-next-to-the-archive.de.dark.svg">
  <img src="images/diagrams/how-a-run-keeps-the-metadata-next-to-the-archive.de.svg" alt="Wie ein Lauf die Metadaten neben dem Archiv pflegt: Für jede Kopie, die ein Lauf exportiert, verschiebt oder unverändert vorfindet, baut er die Begleitdatei aus dem, was Paperless über das Dokument weiß, und vergleicht ihre SHA-256 mit der in index.csv. Nur eine Begleitdatei, deren Inhalt sich geändert hat, wird nach .paperless/P123.json geschrieben. Am Ende des Laufs geht die Begleitdatei eines Dokuments, dessen Kopie der Lauf nach den Regeln der Löschsicherheit gelöscht hat, mit ihrer Zeile; die Zeilen der anderen Kopien folgen ihren Pfaden und Zuständen, etwa in den Gelöscht-Ordner, und index.csv wird geschrieben, wenn es sich geändert hat.">
</picture>

Was du dazu wissen solltest:

- **Berechtigungen.** Das Konto der App braucht **Anzeigen** für Zusatzfelder: Ohne sie exportieren die Läufe die Dokumente, schreiben keine Metadaten und melden einen Fehler, `Metadata: Paperless did not list its custom fields …`. Es braucht auch **Anzeigen** für Notizen: Ohne sie schicken Paperless-ngx 3.6.2 und neuer keine Notizen, und die Begleitdateien nennen keine.
- **Wann sie geschrieben werden.** Ein Lauf schreibt höchstens so viele Begleitdateien, wie *Maximale Änderungen je Modul und Lauf* erlaubt, also schreiben nach dem Einschalten die nächsten Läufe den Rest. Ein Aufruf des [Webhooks](#änderungen-in-sekunden) schreibt die Begleitdatei und die Zeile seines Dokuments sofort. Ein Testlauf schreibt keine.
- **Lässt sich eine Begleitdatei nicht schreiben,** etwa eine gesperrte, zeigt der Bericht einen Fehler, `Metadata P123: …`, und der nächste Lauf versucht sie erneut. Kann Nextcloud keine schreiben, etwa bei vollem Kontingent, meldet der Lauf das einmal und hört damit auf; `Metadata index: …` ist ein Fehler des Verzeichnisses.
- **Um alles neu zu schreiben,** lösche `index.csv`, und die nächsten Läufe schreiben jede Begleitdatei.
- **Die Einstellung auszuschalten** lässt den Ordner, wie er ist.

### Tags in Nextcloud

Mit *Paperless-Tags als Nextcloud-Tags zeigen* in *Welche Dokumente nach Nextcloud kommen*, standardmäßig aus, gibt jeder Lauf jeder Kopie die Tags ihres Dokuments als kollaborative Tags von Nextcloud, die Dateien *Schlagworte* nennt. Dateien filtert das Archiv dann nach ihnen, in seiner Ansicht *Schlagworte* und mit dem Filter eines Ordners, und die Suche von Nextcloud findet die Kopien nach ihnen, ohne einen Besuch in Paperless.

- **Ein Tag der App für jeden Tag von Paperless,** mit demselben Namen: Alle Benutzer sehen ihn, und nur Administratoren können ihn zuweisen, damit er im Takt mit Paperless bleibt. Ein Lauf legt einen Tag an, sobald eine Kopie ihn zum ersten Mal braucht, und die App merkt sich die IDs ihrer Tags, findet sie also auch, nachdem ein Administrator einen umbenannt hat. Die Namen dieser Tags sehen alle Benutzer der Instanz, in Dateien und seiner Auswahl der Schlagworte, auch die, die das Archiv nicht öffnen können; die Dateien selbst bleiben so privat wie ihr Ordner. Schalte die Einstellung nur ein, wenn die Namen deiner Tags in Paperless für alle in deiner Nextcloud sichtbar sein dürfen.
- **Sie folgen Paperless:** Jeder Lauf vergleicht die Tags jeder Kopie, die er exportiert, verschiebt oder unverändert vorfindet, mit denen ihres Dokuments, fügt die neuen hinzu und entfernt die, die das Dokument verloren hat, auch wenn die Kopie selbst bleibt, wie sie ist. Ein Tag, den du in Paperless umbenennst, auch nur in seiner Schreibung, wird in Nextcloud umbenannt und bleibt derselbe Tag an seinen Dateien, daher wirken die Regeln weiter, die ihn nennen, etwa die von Flow oder der *Dateizugriffskontrolle*. Der Tag eines Tags, den du in Paperless löschst, geht am Ende eines Laufs über das ganze Archiv, sobald keine Datei ihn mehr hat. Eine Kopie im Gelöscht-Ordner behält die Tags, die sie hatte.
- **Fremde Tags bleiben fremd:** Ein Lauf weist nie einen Tag zu, den jemand anderes angelegt hat, und entfernt, benennt oder löscht keinen, auch keinen, den ein Benutzer an eine Kopie gehängt hat. Nextcloud hält einen Tag je Namen, gleich in welcher Schreibweise, und wenn jemand schon einen Tag mit dem Namen eines Tags von Paperless angelegt hat, etwa `Rechnung`, bleiben die Kopien ohne ihn, und der Bericht sagt es: *Nextcloud hat einen Tag namens Rechnung, den Paperless Sync nicht angelegt hat*. Benenne den Tag in Nextcloud oder in Paperless um, und der nächste Lauf gibt den Kopien ihren.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/diagrams/how-a-copy-gets-the-tags-of-its-document.de.dark.svg">
  <img src="images/diagrams/how-a-copy-gets-the-tags-of-its-document.de.svg" alt="Wie eine Kopie die Tags ihres Dokuments bekommt: Für jede Kopie, die ein Lauf exportiert, verschiebt oder unverändert vorfindet, nimmt er die Namen der Tags ihres Dokuments in Paperless. Für einen Namen ohne Tag der App legt der Lauf einen an, sichtbar für alle Benutzer und nur von Administratoren zuweisbar, es sei denn, jemand anderes hat einen Tag dieses Namens angelegt, gleich in welcher Schreibweise: Dann bleiben die Kopien ohne ihn, und der Bericht sagt es. Danach fügt der Lauf die Tags der App hinzu, die der Kopie fehlen, und entfernt die, die ihr Dokument verloren hat; Tags, die jemand anderes an die Kopie gehängt hat, bleiben. Am Ende eines Laufs über das ganze Archiv geht ein Tag der App, dessen Tag in Paperless weg ist, sobald keine Datei ihn mehr hat.">
</picture>

Der Bericht nennt jede Kopie, deren Tags sich ändern, etwa `TAGS P123: +Steuer 2026 -Eingang`, und ein Testlauf zeigt dasselbe, bevor du speicherst. Ein Lauf ändert die Tags von höchstens so vielen Kopien, wie *Maximale Änderungen je Modul und Lauf* erlaubt, also taggt der erste Lauf nach dem Einschalten so viele Kopien, und die nächsten Läufe taggen den Rest. Der Aktivitätenstrom aller, die eine Kopie öffnen können, zeigt jeden Tag, den ein Lauf hinzufügt oder entfernt, wie Nextcloud jede Änderung eines Tags zeigt; *System-Tags für eine Datei wurden geändert* in den persönlichen Einstellungen der Aktivität schaltet diese Einträge ab.

Nextcloud lässt nur Benutzer und die Kommandozeile Tags anlegen: Die Hintergrundjobs per Cron und `occ paperless_sync:run` legen sie an, ein Aufruf des [Webhooks](#änderungen-in-sekunden) und Hintergrundjobs per AJAX oder Webcron können es nicht. Ein solcher Lauf gibt den Kopien die Tags, die es schon gibt, und der Bericht nennt die, die auf den nächsten Lauf per Cron warten: *Nextcloud lässt nur Benutzer und die Kommandozeile Tags anlegen*. Die Einstellung auszuschalten lässt die Tags der Kopien, wie sie sind; ein Administrator löscht die Tags der App, und mit ihnen ihre Plätze an den Kopien, unter *Administrationseinstellungen* → *Grundeinstellungen* → *Kollaborative Schlagworte*.

<a id="nextcloud-inbox"></a>

### Nextcloud-Eingang

Dateien im Eingangsordner, und in seinen Unterordnern, wenn *Unterordner des Eingangs durchsuchen* an ist, gehen zu Paperless, in einem Lauf höchstens so viele, wie die Batchgröße erlaubt. Eine Datei bleibt im Eingang, bis ihre Paperless-Aufgabe Erfolg meldet:

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/diagrams/the-way-of-a-file-from-the-inbox-to-paperless.de.dark.svg">
  <img src="images/diagrams/the-way-of-a-file-from-the-inbox-to-paperless.de.svg" alt="Der Weg einer Datei aus dem Eingang zu Paperless: Ein Video, ein Programm oder ein Archiv bleibt im Ordner Eingang, und der Bericht jedes Laufs nennt es als beiseitegelegt. Im nächsten Lauf wird jede andere Datei im Ordner Eingang zu Paperless hochgeladen, außer Paperless hat ihren Inhalt schon: Dann gilt sie ohne Hochladen als importiert, und eine Datei, die im Eingang umbenannt oder verschoben wird, behält ihr Hochladen. Ist Paperless nicht erreichbar oder überlastet, wartet die Datei 15 Minuten, dann jedes Mal doppelt so lange, bis zu einem Tag, und wird erneut hochgeladen. Lehnt Paperless sie ab, etwa eine Datei eines nicht unterstützten Typs, bleibt sie im Eingang und wird übersprungen, bis sie neu gespeichert, umbenannt oder ersetzt wird. Nimmt Paperless sie an, verfolgen die nächsten Läufe ihre Paperless-Aufgabe, solange sie läuft: Nach Erfolg wird die Datei aus dem Eingang entfernt oder behalten, wie eingestellt; nach einem Fehler, einem Duplikat oder einer abgebrochenen Aufgabe wandert sie in den Ordner Fehler, neben eine .error.txt mit dem Grund. Einen Tag nach dem Hochladen gilt eine Datei, deren Inhalt Paperless hat, als importiert; eine Aufgabe, die Paperless noch unfertig führt, verschiebt die Datei in den Ordner Fehler, damit ein zweites Hochladen kein Duplikat erzeugen kann; und eine Aufgabe, die Paperless nicht führt, schickt die Datei ebenfalls in die Wartezeit, und sie wird erneut hochgeladen.">
</picture>

Zwei Scans im Eingang: Paperless importiert den ersten, und der zweite, den es nicht importieren konnte, wartet im Fehlerordner neben seinem Grund:

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/de/inbox-dark.gif">
  <img alt="Nextcloud Dateien im Ordner Eingang: Zwei Scans kommen an, und eine Bildunterschrift sagt, dass die nächsten Läufe sie an Paperless schicken und ein Scan den Eingang verlässt, sobald Paperless seinen Import beendet hat. Der Eingang ist wieder leer, und der Zeiger öffnet im Ordnerbaum den Ordner Fehler, der den zweiten Scan neben seiner .error.txt enthält, da Paperless ihn nicht importieren konnte" src="images/de/inbox.gif">
</picture>

**Was mit einer fehlgeschlagenen Datei geschieht.** Sie wandert in den Fehlerordner, in denselben Unterordner, neben eine `.error.txt` mit dem Grund, den Paperless genannt hat.

- **Der Grund** kann ein Dateityp sein, den Paperless nicht annimmt, oder *It is a duplicate of document #123*, unter Paperless-ngx 2.x und unter 3.x mit `PAPERLESS_CONSUMER_DELETE_DUPLICATES`. Die `.error.txt` enthält auch die ID der Paperless-Aufgabe, über die die Aufgabenliste von Paperless mehr zeigt. Eine abgebrochene Aufgabe, `REVOKED` in dieser Liste, zählt ebenfalls als fehlgeschlagen.
- **Ihr Name** verliert eine Markierung wie `[P123]`: Aus `Scan [P123].pdf` wird `Scan.pdf`. Sonst hielte [Paperless Unified Search](https://github.com/Dennis-Otto/paperless-unified-search) sie für die Kopie dieses Dokuments. Ein sehr langer Name wird gekürzt, damit die `.error.txt` Platz hat, die den ganzen alten Namen nennt.
- **Sie ersetzt nie eine andere Datei,** gleich welche [Dateikonflikt-Regel](#dateikonflikt-regel) gilt, da Paperless kein Dokument von ihr hat. Ist ein Name vergeben, etwa das `scan.pdf` eines Scanners, der jeden Scan gleich benennt, bekommt die Datei die nächste freie Nummer, `scan (2).pdf`.
- **Eine Datei, die jemand im Eingang inzwischen ersetzt hat,** etwa ein reparierter Scan mit demselben Namen, bleibt dort, auch wenn jemand sie ersetzt, während der Lauf arbeitet, und der nächste Lauf sendet den neuen Inhalt. Den Fehler des alten nennt der Bericht trotzdem.

**Was nach einem Erfolg geschieht.** Der Bericht nennt das neue Dokument: Die Einstellungsseite zeigt die Datei als *Importiert*, mit *Paperless hat die Datei als Dokument P456 importiert.*, und die Kommandozeile gibt `IMPORT SUCCESS: Dokumente/Paperless/Eingang/police.pdf -> P456` aus.

**Ist Paperless einen Tag nach dem Hochladen nicht mit einer Datei fertig,** sucht der Lauf ein Dokument mit dem Inhalt der Datei:

- **Paperless hat eines:** Der Import zählt als Erfolg.
- **Paperless führt die Aufgabe noch,** als wartend oder gestartet: Vielleicht ist sein Worker ausgefallen oder seine Warteschlange lang, also kann das Dokument noch erscheinen. Die Datei wandert in den Fehlerordner, mit einem Hinweis, der das sagt, und das Nextcloud-Protokoll hat eine Warnung. Sie wird nicht erneut hochgeladen, weil Paperless-ngx 3.x sie als zweites Dokument importieren würde.
- **Paperless führt die Aufgabe gar nicht:** Seine Warteschlange hat sie verloren, wie nach einem Neustart von Redis. Der Bericht zeigt einen Fehler, und die Datei wird nach 15 Minuten erneut hochgeladen.

Beim [Eigentum je Benutzer](#eigentum-je-benutzer) folgt die App der Aufgabe 30 Tage lang, damit auch ein spätes Dokument [seinen Eigentümer bekommt](#uploads-bis-sie-ihren-eigentümer-haben). Die Datei im Fehlerordner kann weg, sobald der Bericht dieses Dokument nennt.

**Eine Datei geht einmal an Paperless,** wo immer sie liegt. Vor jedem Hochladen fragt der Lauf Paperless nach einem Dokument mit der Prüfsumme der Datei. Gibt es eines, etwa nach einem Hochladen, dessen Antwort verloren ging, gilt die Datei als importiert: Sie verlässt den Eingang oder bleibt dort, wie eingestellt, und der Bericht nennt das Dokument.

- **Nur derselbe Inhalt zählt.** Paperless-ngx 2.x kennt ein Original nur über seine MD5, und 3.x tut es noch bei manchen Dokumenten, aber zwei verschiedene Dateien können dieselbe MD5 haben. Also zählt ein Dokument, das nur die MD5 findet, erst, wenn sein Original, das der Lauf einmal herunterlädt, die SHA-256 der Datei hat. Sonst geht die Datei hoch, und Paperless entscheidet. Solange dieses Herunterladen scheitert, wartet die Datei, und nichts wird hochgeladen oder gelöscht.
- **Mehrere Dateien mit demselben Inhalt** werden ein Dokument: Ein Lauf sendet die erste, und die anderen warten, bis Paperless sie importiert hat, auch wenn sie später kommen, aus einem anderen Ordner oder mit *An Paperless senden*. Bei Eigentum je Benutzer gilt das für die Dateien eines Benutzers.
- **Du darfst eine Datei im Eingang umbenennen oder verschieben,** während sie wartet: Ihr Hochladen geht am neuen Pfad weiter. Nur eine Datei, die Paperless abgelehnt hat, bekommt mit einem neuen Namen eine neue Chance, denn der Name kann sein, was Paperless abgelehnt hat.
- **Beim [Eigentum je Benutzer](#eigentum-je-benutzer)** zählt nur ein Dokument, das dem Benutzer des Eingangs gehört, wie [Uploads, bis sie ihren Eigentümer haben](#uploads-bis-sie-ihren-eigentümer-haben) erklärt. Eine Datei mit dem Inhalt eines fremden Dokuments geht als eigenes Dokument hoch.

**Videos, Programme und Archive gehen nie an Paperless,** das sie nicht als Dokumente verwenden kann: `mp4`, `mov` oder `mkv`, `exe`, `msi`, `dmg` oder `apk`, `zip`, `7z`, `rar`, `tar.gz` oder `iso` und dergleichen, nach der Endung des Namens. Eine solche Datei bleibt, wo sie ist, und ist kein Fehler.

Jeder Bericht nennt sie, solange sie bleibt: auf der Einstellungsseite als *Beiseitegelegt* und auf der Kommandozeile als `IMPORT SET ASIDE: Dokumente/Paperless/Eingang/urlaub.mp4: video`. Sie erreicht weder den Aktivitätenstrom noch die Benachrichtigungen. Verschiebe sie aus dem Eingang oder lösche sie, dann lässt der nächste Bericht sie weg. Die Zahl der Dateien entscheidet nichts: Ein Stapel von tausend Scans geht durch wie ein einzelner, in einem Lauf höchstens so viele, wie die Batchgröße erlaubt.

**Lehnt Paperless eine Datei sofort ab,** etwa eine eines Typs, den es nicht annimmt, eine leere oder eine, die zu groß für einen Proxy davor ist, etwa die 100 MB des kostenlosen Tarifs von Cloudflare, führt der Bericht sie einmal als *Abgelehnt*, mit dem Grund (`IMPORT REJECTED` auf der Kommandozeile). Die Datei bleibt im Eingang, und die nächsten Läufe überspringen sie, bis sie sich ändert: Speichere sie neu, benenne sie um oder ersetze sie, um sie erneut zu übergeben.

**Ist Paperless nicht erreichbar** oder scheitert es mit einem Serverfehler wie `502 Bad Gateway`, lädt der Lauf keine weiteren Dateien hoch und versucht diese später erneut: nach 15 Minuten, dann jedes Mal nach doppelt so langer Zeit, höchstens einmal am Tag. Die anderen Dateien folgen in den nächsten Läufen.

<a id="tags-of-the-inbox"></a>

#### Tags des Eingangs

Eine Datei kann ihre Tags zu Paperless mitbringen, wie es der Consume-Ordner von Paperless mit `PAPERLESS_CONSUMER_SUBDIRS_AS_TAGS` tut. Mit *Unterordner werden zu Tags* bekommt eine Datei in `Eingang/Steuern/2026` die Tags *Steuern* und *2026*, und die *Tags für jeden Import*, etwa *Gescannt* und *Nextcloud*, die das Feld [aus den Tags von Paperless anbietet](#zielbenutzer-und-tags), gehen mit jeder Datei. Beides ist aus, bis du es einschaltest. Ein Name findet den Tag von Paperless mit diesem Namen, gleich in welcher Schreibweise, also findet der Ordner `steuern` den Tag *Steuern*:

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/diagrams/which-tags-a-file-of-the-inbox-gets.de.dark.svg">
  <img src="images/diagrams/which-tags-a-file-of-the-inbox-gets.de.svg" alt="Welche Tags eine Datei des Eingangs bekommt: Eine Datei im Ordner Eingang/Steuern/2026 bekommt die Tags für jeden Import, etwa Gescannt, und mit Unterordner werden zu Tags einen für jeden Ordner unterhalb des Eingangs, der sie enthält, Steuern und 2026. Jeder Name findet den Tag von Paperless mit diesem Namen, gleich in welcher Schreibweise. Mit Fehlende Tags anlegen wird ein Name ohne Tag zu einem neuen Tag von Paperless, der sich keinem anderen Dokument zuweist; ohne die Einstellung geht die Datei ohne diesen Tag, und der Bericht des Laufs und das Nextcloud-Protokoll nennen ihn. Die Datei geht mit den IDs ihrer Tags zu Paperless, und Paperless fügt seine eigenen Posteingangs-Tags hinzu und benennt das neue Dokument nach der Datei.">
</picture>

- **Ein Ordner kann statt eines Tags den Dokumenttyp oder den Korrespondenten nennen:** Eine Datei in `Eingang/Dokumenttyp=Rechnung` kommt als *Rechnung* in Paperless an, und eine in `Eingang/Dokumenttyp=Rechnung/Korrespondent=Example GmbH` als Rechnung der *Example GmbH*, sodass ein Scanner mit einem Ordner für jede seiner Tasten seine Scans von selbst einordnet. Das geht mit *Unterordner werden zu Tags*, zusammen mit Ordnern für Tags und in jeder Sprache der App, etwa auch `Type=Invoice`. Namen werden gefunden wie die von Tags, auch nach einer Umbenennung, und von zwei Ordnern für dasselbe Feld zählt der innere. Die App legt weder einen Dokumenttyp noch einen Korrespondenten an: Eine Datei, deren Ordner einen nennt, den das Konto nicht sieht, geht ohne ihn, und der Bericht sagt es einmal (`FOLDERS UNKNOWN: …` auf der Kommandozeile).
- **Ein Ordner kann ein Zusatzfeld setzen:** Sobald Paperless ein Zusatzfeld *Projekt* hat, bekommt eine Datei in `Eingang/Projekt=Haus` darin den Wert *Haus*, neben den Tags, dem Dokumenttyp und dem Korrespondenten ihrer anderen Ordner. Der Name vor dem Gleichheitszeichen ist der des Felds, gleich in welcher Schreibweise, und findet es auch nach einer Umbenennung. Was dahinter steht, muss ein Wert des Felds sein:

    | Typ in Paperless | Im Namen des Ordners |
    | --- | --- |
    | Text, Langer Text | `Projekt=Haus`, im Typ Text höchstens 128 Zeichen |
    | Auswählen | `Priorität=Hoch`, eine der Optionen |
    | Zahl, Ganzzahl | `Seiten=12`, `Gewicht=4,25` oder `Gewicht=4.25` |
    | Währung | `Betrag=12,50` oder `Betrag=EUR12,50` |
    | Datum | `Fällig=2026-12-23` |
    | Wahrheitswert | `Bezahlt=ja` oder `Bezahlt=nein`, in jeder Sprache der App |

    Ein Wert, der keiner seines Felds ist, geht den Weg eines Namens, den Paperless nicht hat: Die Datei geht ohne ihn, und der Bericht sagt es. Eine Webadresse und ein Verweis auf ein Dokument passen in keinen Ordnernamen. Ohne ein Zusatzfeld seines Namens ist ein solcher Ordner ein Tag wie bisher, ebenso auf Paperless-ngx vor 2.19, das beim Hochladen keinen Wert annimmt, und für ein Konto ohne die Berechtigung **Anzeigen** für Zusatzfelder.
- **Das Konto der App findet nur die Tags, die es anzeigen darf:** die ohne Eigentümer, seine eigenen und die, die mit ihm geteilt sind. Paperless macht den Menschen, der einen Tag anlegt, zu seinem Eigentümer, also teile einen vorhandenen Tag mit dem Konto (oder entferne seinen Eigentümer), bevor du die Funktion einschaltest; sonst findet das Konto ihn nicht, und mit *Fehlende Tags anlegen* legt der Lauf einen zweiten Tag mit demselben Namen an.
- **Ein Name, zu dem das Konto keinen Tag findet,** hält die Datei nicht auf: Sie geht ohne diesen Tag, und der Bericht des Laufs sagt das einmal, in einem Hinweis auf der Einstellungsseite (`TAGS UNKNOWN: Paperless shows the account no tag named 2026, …` auf der Kommandozeile), mit einer Warnung im Nextcloud-Protokoll. Lege den Tag in Paperless an oder teile ihn mit dem Konto, und die nächsten Dateien bekommen ihn.
- **Ein Ordner, dessen Tag du in Paperless umbenennst,** gibt diesen Tag unter seinem neuen Namen weiter, und der Bericht sagt es einmal. Hat Paperless wieder einen Tag mit dem Namen des Ordners, gibt der Ordner diesen.
- **Solange Paperless seine Tags nicht auflistet,** etwa für ein Konto ohne die Berechtigung **Anzeigen** für Tags, warten die Dateien, die einen Tag bekommen, im Eingang und werden später erneut hochgeladen, wie nach einem fehlgeschlagenen Hochladen, und der Bericht nennt den Fehler einmal je Lauf. Eine Datei, die keinen bekommt, etwa eine direkt im Eingang ohne *Tags für jeden Import*, geht trotzdem an Paperless.
- **Mit *Fehlende Tags anlegen*** legt der Lauf einen solchen Tag zuerst an, mit dem Zuweisungsalgorithmus *Keiner*, damit Paperless ihn nicht von selbst einem anderen Dokument zuweist, und ohne Eigentümer, wie es der Consume-Ordner von Paperless tut, damit jedes Konto, das Tags anzeigen darf, ihn sieht, und der Bericht zeigt ihn als *Neuer Tag* (`NEW TAG: 2026` auf der Kommandozeile); die Einstellungsseite zeigt die Tags jedes Imports auch unter seiner Datei. Das Konto der App braucht die Berechtigung **Hinzufügen** für Tags; eine Datei, deren Tag Paperless nicht anlegt, wartet im Eingang und wird später erneut hochgeladen, wie nach einem fehlgeschlagenen Hochladen. Ein Testlauf nennt die Tags, die ein Lauf anlegen würde, und legt keine an.
- **Die Ordner bleiben.** Du kannst für jeden Tag einen vorbereiten, etwa `Rechnung`, `Brief` und `Vertrag`: Wird seine letzte Datei importiert oder geht sie in den Fehlerordner, wartet der Ordner auf die nächste. Ohne *Unterordner werden zu Tags* geht ein Ordner, den ein Import leer zurücklässt, wenn [*Leere Ordner nach Verschiebungen und Löschungen entfernen*](#deletion-safety) an ist.
- **Der Bericht nennt die Tags jeder Datei,** etwa `IMPORT: Dokumente/Paperless/Eingang/Steuern/2026/beleg.pdf (tags: Steuern, 2026)`, und Paperless fügt seine eigenen Posteingangs-Tags hinzu, wie bei jedem neuen Dokument.
- **Der Titel** des neuen Dokuments ist der Name der Datei ohne ihre Endung: Paperless nimmt ihn aus der Datei, wie bei jedem Hochladen.

Jeder, der in den Eingangsordner schreiben darf, kann seine Ordner benennen, also kann er mit *Fehlende Tags anlegen* auch Tags in Paperless anlegen. Schalte es für einen Eingang ein, in den nur Menschen schreiben, denen du vertraust, und nimm für den Rest die Tags für jeden Import.

<a id="owner-of-imported-documents"></a>

#### Eigentümer importierter Dokumente

Paperless macht das Konto, das eine Datei hochlädt, zum Eigentümer ihres Dokuments. Ein Dokument, das die App sendet, gehört also dem Konto der App, und andere Benutzer von Paperless sehen es nur, wenn es mit ihnen geteilt ist. Steht *Eigentümer importierter Dokumente*, in *Dateien an Paperless senden*, auf **Kein Eigentümer**, nimmt die App den Eigentümer weg, sobald Paperless das Dokument importiert hat.

> [!WARNING]
> Ein Dokument ohne Eigentümer sieht jeder in Paperless, der Dokumente ansehen darf, auch eine Gehaltsabrechnung oder einen Brief vom Arzt. Wähle *Kein Eigentümer* nur, wenn dort jeder alles lesen darf, was irgendjemand sendet.

- **Jede Datei, die die App sendet,** folgt der Einstellung: eine aus dem Eingang, eine von [*An Paperless senden*](#aus-dateien-senden) und eine einer [Regel von Flow](#durch-eine-regel-von-flow-senden). Das Konto der App braucht die Berechtigung **Bearbeiten** für Dokumente, die die Verbindungs-Checkliste prüft.
- **Kein anderes Dokument verliert seinen Eigentümer:** Die App ändert nur ein Dokument, das ihr eigener Upload angelegt hat und das ihrem Konto noch gehört. Ein Dokument, das Paperless schon hatte, behält seinen Eigentümer, auch wenn eine Datei mit seinem Inhalt noch einmal kommt, und ebenso eines, dem ein Arbeitsablauf von Paperless einen anderen Eigentümer gegeben hat. Die Dokumente aus der Zeit, bevor du *Kein Eigentümer* gewählt hast, bleiben, wie sie sind, und ebenso die der Dateien, die da gerade zu Paperless unterwegs waren.
- **Sobald Paperless das Dokument hat,** nimmt der nächste Lauf den Eigentümer weg, oder bei einer gesendeten Datei der nächste Hintergrundjob; bis dahin gehört das Dokument dem Konto der App. Ein Lauf, der dazwischen abbricht, überlässt das dem nächsten. Teilt Paperless einen Scan an seinen Barcodes, verliert jedes seiner Dokumente den Eigentümer, und die Datei bleibt im Eingang, bis Paperless das letzte importiert hat. Braucht Paperless länger als einen Tag, oder kam seine Antwort auf den Upload nie an, verfolgt die App den Upload 30 Tage lang.
- **Der Bericht sagt es:** `IMPORT SUCCESS: Dokumente/Paperless/Eingang/rechnung.pdf -> P456, without an owner`. Lehnt Paperless ab, etwa ohne die Berechtigung, bleibt das Konto Eigentümer des Dokuments, die Datei zählt als importiert, und der Bericht nennt den Grund als Fehler.
- **Beim [Eigentum je Benutzer](#eigentum-je-benutzer)** wirkt die Einstellung nicht, was die Seite daneben sagt: Dort bekommt jedes Dokument den Benutzer von Paperless, dessen Datei es war.

Nur für einen Teil der Dokumente lässt du die Einstellung auf *Das Konto der App* und nimmst den Eigentümer mit einem Arbeitsablauf von Paperless weg:

1. Gib diesen Dateien einen Tag: Mit [*Unterordner werden zu Tags*](#tags-des-eingangs) gibt ein Unterordner des Eingangs wie `Haushalt` seinen Dateien den Tag *Haushalt*, während die *Tags für jeden Import* jede Datei erreichen.
2. Lege in Paperless einen Arbeitsablauf mit dem Auslöser *Dokument hinzugefügt* und dem Filter *Hat beliebige dieser Tags* mit diesem Tag an.
3. Gib ihm eine Aktion vom Typ *Entfernung* und schalte unter *Eigentümer entfernen* den Schalter *Alle entfernen* ein.

<a id="send-from-files"></a>

### Aus Dateien senden

Eine Datei muss nicht über den Eingang gehen: **An Paperless senden** im Menü einer Datei oder eines Ordners in Dateien, oder einer Auswahl davon, sendet sie an Paperless, und die Datei bleibt, wo sie ist. Die Mitglieder der Gruppe in *Gruppe, die Dateien senden darf*, in *Dateien an Paperless senden*, bekommen die Aktion: standardmäßig die Administratoren, die Gruppe `admin`. Die Uploads nutzen das API-Token der App, also das Paperless-Konto, das du für sie eingerichtet hast, nicht ein Konto der Person, die sendet; wähle also eine Gruppe von Menschen, denen du dieses Konto anvertraust, etwa eine für die Menschen, die die Post scannen, und lass das Feld leer, um die Aktion auszuschalten. Das Konto braucht die Berechtigungen **Hinzufügen** für Dokumente und **Anzeigen** für Paperless-Aufgaben, die die Verbindungs-Checkliste prüft, solange das Feld eine Gruppe nennt.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/de/files-send-dark.png">
  <img alt="Nextcloud-Dateien mit der Datei Brief der Bank.pdf im Ordner Scans und ihrem geöffneten Menü, das unter den Aktionen von Dateien An Paperless senden anbietet" src="images/de/files-send-light.png">
</picture>

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/diagrams/how-a-file-goes-from-files-to-paperless.de.dark.svg">
  <img src="images/diagrams/how-a-file-goes-from-files-to-paperless.de.svg" alt="Wie eine Datei aus Dateien zu Paperless kommt: Ein Mitglied der Gruppe der Einstellung klickt auf An Paperless senden im Menü einer Datei oder eines Ordners in Dateien. Nextcloud prüft die Gruppe, dass die Person jede Datei lesen darf und dass keine im Ordner von Paperless Sync liegt, und reiht die Datei ein, oder die Dateien unterhalb des Ordners, höchstens einen Batch; Dateien mit einer Markierung wie [P123], die Paperless hat, bleiben außen vor. Mit dem nächsten Cron-Lauf fragt der Hintergrundjob Paperless nach einem Dokument mit dem Inhalt jeder Datei, und der Absender erfährt das Dokument, wenn Paperless eines hat. Sonst lädt er die Datei mit den Tags des Eingangs hoch: Paperless lehnt sie ab, oder das Hochladen scheitert und wartet 15 Minuten, dann jedes Mal doppelt so lange, bis zu sechs Uploads, oder Paperless nimmt sie an. Die nächsten Cron-Läufe verfolgen die Aufgabe des Uploads. Jedes Ende, ein neues Dokument, eines, das Paperless hatte, ein Fehler oder eine Ablehnung, erreicht den Absender als Benachrichtigung, mit einem Link zum Dokument in Paperless, wenn es eines gibt. Die Datei bleibt, wo sie ist.">
</picture>

- **Ein Klick antwortet sofort,** mit der Zahl der Dateien, die gehen, und derer, die schon unterwegs sind, und der Hintergrundjob der App sendet sie mit dem nächsten Cron-Lauf, den Nextcloud alle fünf Minuten startet. Eine Benachrichtigung sagt dem Absender, wie jeder Import geendet hat: *receipt.pdf ist jetzt in Paperless*, die das neue Dokument in Paperless öffnet, oder den Grund von Paperless, wenn es die Datei nicht importiert hat.
- **Ein Ordner sendet die Dateien unter ihm,** ohne versteckte, höchstens so viele in einem Klick, wie die Batchgröße erlaubt; sende die Unterordner eines größeren Ordners einzeln. Mit *Unterordner werden zu Tags* bekommt eine Datei in `Steuer/2026` unterhalb des gesendeten Ordners die Tags *Steuer* und *2026*, und jede Datei bekommt die *Tags für jeden Import*, wie aus dem [Eingang](#tags-des-eingangs). Ein Tag, den Paperless nicht hat, bleibt weg, wie beim Eingang, und wird genannt: Der Absender bekommt eine Benachrichtigung, *Ohne die Tags … an Paperless gesendet*, die die Dateien aufzählt, und das Nextcloud-Protokoll eine Warnung.
- **Paperless bekommt jede Datei einmal:** Der Job fragt Paperless zuerst nach einem Dokument mit dem Inhalt der Datei, über ihre Prüfsumme, und hat Paperless eines, gefunden über die SHA-256 der Datei oder bestätigt durch die seines Originals, nennt es die Benachrichtigung statt eines Uploads, den Paperless-ngx 3.x als zweites Dokument importieren würde. Eine Datei, die auf ihren Upload oder ihre Aufgabe wartet, ist schon unterwegs, und ein zweiter Klick sendet sie nicht noch einmal.
- **Dateien des Archivs bleiben außen vor:** Eine Datei, deren Name eine Markierung wie `[P123]` trägt, ist schon ein Dokument von Paperless, und die Dateien des Basisordners, etwa der Eingang und das Archiv, gehören den Läufen, beim [Eigentum je Benutzer](#eigentum-je-benutzer) die des Basisordners jedes Benutzers: Verschiebe eine Datei in den Eingang, um sie von dort zu senden. Das Menü lässt die Aktion bei Dateien mit Markierung weg; ein Klick auf eine andere Datei des Basisordners antwortet, dass die Läufe sich um sie kümmern. Nextcloud prüft jeden Klick erneut, zusammen mit der Gruppe und dass die Person jede Datei lesen und herunterladen darf: Eine Freigabe, deren Besitzer nur das Ansehen erlaubt, bleibt außen vor.
- **Kann Paperless eine Datei gerade nicht annehmen,** wartet das Hochladen 15 Minuten, dann jedes Mal doppelt so lange, und gibt nach dem sechsten auf, mit einer Benachrichtigung; eine Datei, die Paperless ablehnt, etwa eine eines Typs, den es nicht nimmt, wird nicht noch einmal hochgeladen. Eine Aufgabe, die Paperless einen Tag nach dem Upload nicht beendet hat oder dem Konto der App nicht zeigt, beendet den Import: als importiert, wenn Paperless bis dahin ein Dokument mit dem Inhalt der Datei hat, und sonst mit einer Benachrichtigung, die sagt, was zu tun ist, da Paperless das Dokument noch anlegen kann. Solange Paperless die Frage nach der Aufgabe mit einem Fehler beantwortet, wartet der Import, höchstens eine Woche. Eine Datei, die vor ihrem Upload gelöscht wurde oder deren Absender kein Konto mehr hat, endet mit einer Benachrichtigung; kann Nextcloud die Datei aus einem anderen Grund nicht nachschlagen, etwa solange ein Benutzer-Backend wie LDAP nicht antwortet, wartet die Datei auf ihren nächsten Versuch wie nach einem fehlgeschlagenen Upload.

**In Paperless öffnen** steht im Menü jeder Datei, deren Name eine Markierung wie `[P123]` trägt, etwa jeder Kopie des Archivs, für alle, die die Datei sehen, auch über eine Freigabe: Es öffnet das Dokument in Paperless, unter der [Paperless-Adresse im Browser](#the-address-of-paperless-in-the-browser), wo Paperless nach seiner eigenen Anmeldung fragt und das Dokument nur denen zeigt, denen es das erlaubt. So erfährt jeder Benutzer von Dateien diese Adresse; die [Metadaten neben dem Archiv](#metadaten-neben-dem-archiv) nennen sie auch.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/de/files-open-dark.png">
  <img alt="Nextcloud-Dateien mit der Kopie 2026-06-30 - Electricity bill June des Archivs und ihrem geöffneten Menü, das In Paperless öffnen anbietet" src="images/de/files-open-light.png">
</picture>

<a id="send-by-a-rule-of-flow"></a>

### Durch eine Regel von Flow senden

Dateien können auch von selbst zu Paperless gehen: **An Paperless senden** ist eine Aktion von Flow, den Regeln von Nextcloud unter *Verwaltung → Ablauf*, sodass eine Regel der Administratoren jede Datei sendet, die ihre Bedingungen erfüllt, etwa jedes PDF, das ein Mitglied der Gruppe *Familie* hochlädt, oder jede Datei eines Ordners, der den Tag *An Paperless* hat. Die Datei geht wie eine aus Dateien gesendete an Paperless, mit den *Tags für jeden Import* des [Eingangs](#tags-des-eingangs) und den Tags der Regel, und bleibt, wo sie ist.

1. Wähle unter *Verwaltung → Ablauf* bei den *Verfügbaren Abläufen* **An Paperless senden**.
2. Wähle, wann die Regel läuft, etwa *Datei erstellt*, und ihre Bedingungen, etwa *Datei MIME-Typ* ist *PDF-Dokumente* und *Gruppenmitgliedschaft* ist *Familie*, oder *Kollaborativer Tag an Datei* ist *An Paperless*, was auch für den Tag eines Ordners über der Datei gilt; Flow verlangt mindestens eine.
3. Tippe die Tags von Paperless für die Dateien der Regel in *Tags in Paperless*, durch Kommas getrennt, wie das Feld sie aus Paperless vorschlägt, und speichere die Regel.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/de/flow-rule-dark.png">
  <img alt="Eine Regel von Flow unter Verwaltung → Ablauf: Wenn eine Datei erstellt wird, ihr Datei MIME-Typ PDF-Dokumente ist und sie mit dem kollaborativen Tag An Paperless getaggt ist, sendet An Paperless senden sie mit den Tags Briefe und Bank aus dem Feld Tags in Paperless" src="images/de/flow-rule-light.png">
</picture>

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/diagrams/how-a-rule-of-flow-sends-a-file-to-paperless.de.dark.svg">
  <img src="images/diagrams/how-a-rule-of-flow-sends-a-file-to-paperless.de.svg" alt="Wie eine Regel von Flow eine Datei an Paperless sendet: Jemand lädt eine Datei in Nextcloud hoch, ändert, verschiebt, kopiert oder taggt sie. Flow prüft die Bedingungen der Regeln der Administratoren mit der Aktion An Paperless senden, etwa den Typ der Datei, einen Tag ihres Ordners oder die Gruppe der Person. Passt eine Regel, reiht Paperless Sync die Datei für ihren Eigentümer mit den Tags jeder passenden Regel ein, außer die App ist nicht verbunden, die Datei liegt im Ordner von Paperless Sync, hat eine Markierung wie [P123] oder wartet schon. Mit dem nächsten Cron-Lauf lädt der Hintergrundjob sie wie eine Datei aus Dateien hoch, mit den Tags für jeden Import des Eingangs und denen der Regel, und verfolgt ihre Aufgabe. Der Eigentümer erfährt von einem Import, den Paperless abgelehnt hat oder der gescheitert ist; einer, der geklappt hat, steht im Protokoll. Die Datei bleibt, wo sie ist.">
</picture>

- **Nur Administratoren legen solche Regeln an,** denn die Uploads nutzen das API-Token der App, wie aus Dateien. *Gruppe, die Dateien senden darf* ist die Gruppe der Aktion in Dateien und begrenzt keine Regel: Ihre Bedingungen wählen, wessen Dateien sie sendet. Der Hintergrundjob sendet sie mit dem nächsten Cron-Lauf, für den Eigentümer jeder Datei; eine Datei ohne Eigentümer, etwa in einem Gruppenordner, für die Person, die sie geschrieben hat. Solange die App nicht mit Paperless verbunden ist, sendet eine Regel nichts. Das Konto der App braucht dafür **Hinzufügen** für Dokumente und **Anzeigen** für Paperless-Aufgaben, auch solange der Eingang aus ist und keine Gruppe senden darf: Die Einstellungen und *Verbindung testen* kennen die Regeln von Flow nicht.
- **Wann die Regel läuft:** *Datei erstellt* und *Datei aktualisiert* senden eine neue oder geänderte Datei, *Datei umbenannt* und *Datei kopiert* eine Datei, die dorthin kommt, wo die Regel passt, und *Schlagwort zugewiesen* eine Datei in dem Moment, in dem jemand ihr einen Tag gibt. Eine Datei, die auf ihren Upload oder ihre Aufgabe wartet, wird nicht noch einmal eingereiht, weder durch ein zweites Ereignis noch durch eine zweite Regel; die Tags jeder Regel, die zum Ereignis passt, gehen mit ihr.
- **Die Tags der Regel** folgen den Einstellungen des [Eingangs](#tags-des-eingangs): Einen Tag, den Paperless nicht hat, legt *Fehlende Tags anlegen* an, sonst bleibt er weg, und der Besitzer der Dateien erfährt es in einer Benachrichtigung, die die Tags und die Dateien nennt, mit einer Warnung im Nextcloud-Protokoll, wie der Eingang es meldet. Flow speichert keinen Namen mit einem Komma oder Zeilenumbruch, die die Namen trennen, und keinen, der länger ist als die 128 Zeichen, die Paperless speichert.
- **Dateien des Archivs bleiben außen vor,** wie aus Dateien: die Dateien des Basisordners, beim Eigentum je Benutzer des Basisordners jedes Benutzers, die die Läufe schreiben, etwa die Kopien des Archivs und die Dateien des Eingangs, und jede Datei, deren Name eine Markierung wie `[P123]` hat, damit eine Regel für jedes neue PDF das Archiv nicht zurück an Paperless sendet. Eine Datei, deren Inhalt Paperless nach seiner Prüfsumme schon hat, wird nicht noch einmal hochgeladen.
- **Der Eigentümer erfährt, was ihn braucht:** eine Benachrichtigung für einen Import, den Paperless abgelehnt hat oder der gescheitert ist, nach denselben Wiederholungen wie aus Dateien. Eine Regel kann viele Dateien senden, daher kommen ein Import, der geklappt hat, ein Inhalt, den Paperless hatte, und eine Datei, die ihr Eigentümer vor ihrem Upload gelöscht hat, nur ins Protokoll von Nextcloud, auf der Stufe *info*.

<a id="deletion-safety"></a>

### Löschsicherheit

Das Verschieben von Paperless-Dokumenten in seinen Papierkorb kann in den eingestellten Ordner `_Gelöscht` gespiegelt werden, unterhalb des Datums, an dem das Dokument in den Papierkorb kam, in der Zeitzone des Zielbenutzers aus den persönlichen Einstellungen von Nextcloud oder sonst in der von Nextcloud, etwa `_Gelöscht/2026-08-27/Beispiel GmbH/Rechnung/2026/…`; behält das Papierkorb-Verhalten Archivdateien am Ort, bleibt die Kopie, wo sie ist. Das Löschen der Kopie eines Dokuments, das Paperless gelöscht hat, ist standardmäßig aus: der Schalter *Nextcloud-Kopie löschen, nachdem Paperless das Dokument endgültig gelöscht hat*. Ist es an, muss ein Dokument die eingestellte Zahl vollständiger Scans in Folge sowohl in der aktiven Paperless-API als auch in seinem Papierkorb fehlen.

Eine Kopie, die ein Lauf löscht, kommt in den Papierkorb des Zielbenutzers, *Gelöschte Dateien* in Dateien, ebenso die Ordner, die er leert. Der Zielbenutzer kann sie wiederherstellen, solange Nextcloud sie behält. Beim [Eigentum je Benutzer](#eigentum-je-benutzer) kommen die Kopien jedes Benutzers in den Papierkorb dieses Benutzers.

- **Das gilt für jeden Lauf,** wer oder was ihn auch startet: den Zeitplan, *Jetzt synchronisieren*, `occ paperless_sync:run` oder den Webhook.
- **Es gilt für jede Löschung:** eine Kopie, deren Dokument einen ausgeschlossenen Tag bekommen oder seinen Tag zum Spiegeln verloren hat, eine Datei des Eingangs nach ihrem Import und eine Datei im Weg einer Kopie, die wandert, die die [Dateikonflikt-Regel](#dateikonflikt-regel) *Synchronisierte Datei ersetzen* löscht.
- **Neuer Inhalt ist keine Löschung:** Die Kopie bleibt dieselbe Datei, und ihr voriger Inhalt wird zu einer Version von ihr.
- **Ohne die App *Gelöschte Dateien*** von Nextcloud ist jede Löschung endgültig.

**Welche leeren Ordner gehen:** *Leere Ordner nach Verschiebungen und Löschungen entfernen*, standardmäßig an, entfernt einen Ordner des Archivs, den eine Verschiebung oder Löschung leer zurücklässt, und einen Ordner des Eingangs, den ein Import leer zurücklässt, etwa einen, den ein Scanner für jeden Tag anlegt. Die Ordner des Eingangs bleiben, solange [*Unterordner werden zu Tags*](#tags-of-the-inbox) an ist, was auch immer dieser Schalter sagt. *An Paperless senden* entfernt nie einen Ordner.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/diagrams/what-happens-to-the-copy-of-a-document.de.dark.svg">
  <img src="images/diagrams/what-happens-to-the-copy-of-a-document.de.svg" alt="Was mit der Kopie eines Dokuments geschieht: Ein exportiertes Dokument liegt im Archiv. In Paperless in den Papierkorb verschoben, oder ohne den Papierkorb aus Paperless verschwunden, N vollständige Scans lang, wandert seine Kopie nach _Gelöscht; in Paperless wiederhergestellt, wandert sie zurück ins Archiv. In Paperless endgültig gelöscht, wird die Kopie in _Gelöscht nach N vollständigen Scans in Nextcloud gelöscht, wenn endgültiges Löschen an ist. Eine Kopie im Archiv, deren Dokument N vollständige Scans lang ohne den Papierkorb aus Paperless verschwunden ist, wird direkt gelöscht, wenn endgültiges und direktes Löschen an sind.">
</picture>

Eine Rechnung kommt in Paperless in den Papierkorb und kehrt zurück:

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/de/trash-dark.gif">
  <img alt="Nextcloud Dateien im Ordner City Utilities/Invoice/2026 des Archivs mit drei Stromrechnungen. Eine Bildunterschrift sagt, dass Electricity bill March in Paperless in den Papierkorb kommt; nach dem nächsten Lauf enthält der Ordner zwei Rechnungen, und der Zeiger öffnet _Gelöscht, 2026-10-25, City Utilities, Invoice und 2026, wo die Kopie der Rechnung vom März liegt. Eine Bildunterschrift sagt, dass die Rechnung in Paperless wiederhergestellt wird, und der Ordner des Archivs enthält wieder alle drei Rechnungen" src="images/de/trash.gif">
</picture>

N ist die Zahl der *Erforderlichen aufeinanderfolgenden Läufe ohne das Dokument*, standardmäßig drei. Mit dem Papierkorb-Verhalten *Archivdatei am Ort behalten* bleibt die Kopie im Archiv, statt nach `_Gelöscht` zu wandern, und wird von dort gelöscht, wenn die Regeln es erlauben. Ein Dokument, das Paperless wiederherstellt oder wieder auflistet, behält diese Kopie ohne Herunterladen.

Welche Einstellungen von *Wenn Paperless ein Dokument löscht* du brauchst, Frage für Frage:

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/diagrams/which-deletion-settings-do-i-need.de.dark.svg">
  <img src="images/diagrams/which-deletion-settings-do-i-need.de.svg" alt="Welche Löscheinstellungen du brauchst: Die Gruppe Wenn Paperless ein Dokument löscht beantwortet drei Fragen. Erstens, wohin die Kopie eines Dokuments kommt, das in den Papierkorb von Paperless ging: Mit dem Verhalten beim Paperless-Papierkorb In Gelöscht-Ordner verschieben, der Vorgabe, wandert sie nach _Gelöscht, unter den Tag, an dem das Dokument in den Papierkorb kam, und kehrt zurück, wenn das Dokument wiederhergestellt wird; mit Archivdatei am Ort behalten bleibt sie, wo sie ist. Zweitens, ob die Kopie auch geht, wenn Paperless das Dokument endgültig gelöscht hat: Bleibt Nextcloud-Kopie löschen, nachdem Paperless das Dokument endgültig gelöscht hat aus, die Vorgabe, bleibt die Kopie; ist es an, kommt die Kopie nach N vollständigen Scans ohne das Dokument in den Papierkorb ihres Benutzers in Nextcloud, wobei N die Einstellung Erforderliche aufeinanderfolgende Läufe ohne das Dokument ist, drei als Vorgabe. Drittens, mit diesem Schalter an, ob auch die Kopie eines Dokuments gelöscht wird, das verschwindet, ohne dass der Papierkorb es zeigt, etwa eines im Papierkorb eines anderen Eigentümers, den das Konto der App nicht sieht: Mit Auch Kopien von Dokumenten löschen, die ohne den Paperless-Papierkorb verschwunden sind, kommt die Kopie nach N vollständigen Scans in den Papierkorb ihres Benutzers, ohne _Gelöscht, auch wenn Paperless das Dokument noch wiederherstellen kann; bleibt es aus, die Vorgabe, wandert die Kopie nach N vollständigen Scans nach _Gelöscht, oder sie bleibt mit Archivdatei am Ort behalten, wo sie ist, und wird nicht gelöscht. Die Fragen sind indigo, die sicheren Vorgaben grün, der andere Weg, Kopien zu behalten, blau und die Schalter, die Kopien löschen, bernsteinfarben.">
</picture>

Die Kopie eines Dokuments, das aus Paperless verschwindet, ohne durch seinen Papierkorb zu gehen, wandert nach derselben Zahl von Scans in den Gelöscht-Ordner. Sie bleibt am Ort, wenn das Papierkorb-Verhalten Archivdateien am Ort behält, und wird gelöscht, wenn auch das direkte Löschen erlaubt ist.

Nur eine Kopie, die noch da ist, wird verschoben oder gelöscht: Ein Dokument, dessen Kopie schon weg ist oder das nie exportiert wurde, wird nur als im Papierkorb oder als fehlend markiert. Verschiebungen in den Gelöscht-Ordner und Löschungen zählen wie jede andere Änderung zur Batchgröße, auch wenn sie scheitern: Was nicht in einen Lauf passt, wartet auf den nächsten. Eine Kopie, die sich nicht verschieben oder löschen lässt, wird als Fehler ihres Dokuments gemeldet, und der Lauf macht mit den anderen weiter.

**Nur ein vollständiger Scan zählt.** Paperless listet seine Dokumente Seite für Seite auf, und eine Seite kann zu kurz oder leer zurückkommen, von einem Proxy vor Paperless oder einer Störung seiner Berechtigungen. Dokumente, die es noch gibt, sähen dann gelöscht aus. Also zählt ein Scan nur, wenn jede Seite voll zurückkam, mit derselben Zahl von Paperless, und der Lauf jedes Dokument erhalten hat, das Paperless aufgelistet hat.

Nach einem unvollständigen Scan zählt der Lauf kein Dokument als fehlend, der Bericht zeigt einen Hinweis (`SCAN INCOMPLETE` auf der Kommandozeile), und das Nextcloud-Protokoll hat eine Warnung. Der nächste vollständige Scan macht weiter. Ein Dokument, das ein Scan wieder auflistet, beginnt seine Zählung fehlender Scans neu.

Die Listen der Tags, Korrespondenten, Dokumenttypen und Speicherpfade werden genauso geprüft: Kommt eine von ihnen unvollständig zurück, scheitert der Lauf, bevor er etwas im Archiv ändert. So wird ein Dokument nie mangels seines ausgeschlossenen Tags exportiert und wandert nie mangels seines Korrespondenten.

**Bevor ein Dokument als fehlend zählt, fragt der Lauf Paperless nach ihm allein.** Während der Lauf die Seiten liest, kann ein Dokument gelöscht und ein anderes hinzugefügt werden. Die Zahl von Paperless bleibt dann gleich, und eine Seite kann ein Dokument auslassen, das es noch gibt.

- **Paperless hat kein solches Dokument** (`404`): Der fehlende Scan zählt.
- **Paperless hat es noch:** Seine Kopie bleibt, und seine Zählung beginnt neu.
- **Jede andere Antwort,** etwa ein Fehler oder eine Zeitüberschreitung: In diesem Lauf zählt für das Dokument nichts, und der Bericht nennt den Fehler.

So wird eine Kopie erst verschoben oder gelöscht, wenn Paperless bestätigt hat, dass ihr Dokument weg ist, auch mit nur einem erforderlichen Lauf ohne das Dokument. Ein Lauf stellt höchstens doppelt so viele Fragen, wie *Maximale Änderungen je Modul und Lauf* erlaubt, und nach der ersten, die scheitert, keine mehr; die übrigen Dokumente warten auf den nächsten Lauf.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/diagrams/when-a-document-counts-as-missing.de.dark.svg">
  <img src="images/diagrams/when-a-document-counts-as-missing.de.svg" alt="Wann ein Dokument als fehlend gilt: Jeder Lauf liest alle Seiten der Dokumente und des Papierkorbs von Paperless. Kam eine Seite zu kurz oder leer zurück, oder hat sich die Liste während des Scans geändert, meldet der Lauf SCAN INCOMPLETE und zählt kein Dokument als fehlend. Sonst beginnt ein Dokument, das in einer der Listen steht, seine Zählung neu. Nach einem Dokument, das in keiner Liste steht, fragt der Lauf Paperless allein: Hat Paperless es noch, beginnt seine Zählung neu; ein Fehler zählt in diesem Lauf nichts; antwortet Paperless 404, zählt es einen fehlenden Scan mehr, und nach N Scans in Folge wandert seine Kopie in den Gelöscht-Ordner oder wird gelöscht, wenn das erlaubt ist, im Rahmen der Batchgröße.">
</picture>

### Batchgröße

Die Batchgröße, *Maximale Änderungen je Modul und Lauf*, begrenzt die Änderungen eines Laufs: Exporte, Verschiebungen, das Entfernen ausgeschlossener Kopien, Verschiebungen in den Gelöscht-Ordner und Löschungen. Was nicht hineinpasst, wartet auf den nächsten Lauf, und der Bericht zählt es als übersprungen.

- **Eine Änderung, die scheitert, nimmt ebenfalls ihren Platz ein,** also lädt ein Lauf, der nicht schreiben kann, etwa bei vollem Kontingent, nicht mehr Dokumente herunter, als die Batchgröße erlaubt. Ein gescheiterter Export nimmt seinen Platz nur unter den Exporten ein, hält also nie die Verschiebungen von Dokumenten im Papierkorb oder von fehlenden Dokumenten auf.
- **Einen eigenen Batch** derselben Größe haben das Hochladen aus dem Eingang, die Begleitdateien der [Metadaten neben dem Archiv](#metadaten-neben-dem-archiv) und die Kopien, deren [Tags in Nextcloud](#tags-in-nextcloud) sich ändern.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/diagrams/how-a-run-spends-its-batch.de.dark.svg">
  <img src="images/diagrams/how-a-run-spends-its-batch.de.svg" alt="Wie ein Lauf seinen Batch verbraucht: Ein Dokument, das zu exportieren oder zu verschieben ist, wird übersprungen, wenn der Batch voll ist oder Nextcloud keine Dateien speichern kann. Sonst nimmt es einen Platz im Batch ein. Mit der Konfliktregel Überspringen wird eine Datei im Weg, die nicht die eigene Kopie der App ist, ohne Herunterladen als Konflikt gemeldet. Sonst wird das Dokument heruntergeladen und geschrieben oder verschoben. Ein Fehler wird gemeldet, und das Dokument wartet im nächsten Lauf hinter den anderen; ein volles Kontingent, ein schreibgeschützter oder ein nicht verfügbarer Speicher beendet außerdem die Exporte des Laufs.">
</picture>

Was ein Lauf zuerst nimmt und was ihn aufhält:

- **Die neuesten Dokumente kommen zuerst,** sodass ein neues nicht hinter einem Rückstau wartet, etwa dem ersten Export eines großen Archivs.
- **Was gescheitert ist, wartet hinter den anderen,** das am längsten gescheiterte zuerst, sodass Dokumente, die immer wieder scheitern, den Rest nicht aufhalten.
- **Kann Nextcloud gar keine Dateien speichern,** weil das Kontingent voll, das Archiv schreibgeschützt oder sein Speicher nicht verfügbar ist, hört der Lauf beim ersten Fehler auf zu exportieren und zu verschieben. Der Bericht sagt es (`EXPORT STOPPED` auf der Kommandozeile), und die anderen Dokumente folgen im nächsten Lauf. Das Entfernen von Kopien, das Platz schafft, geht weiter. Den freien Platz prüft die App vor jedem Schreiben selbst.
- **Ein Pfad, den Nextcloud von sich aus ablehnt,** etwa ein verbotener Dateiname oder ein schreibgeschützter Unterordner, betrifft nur sein Dokument.
- **Ein Konflikt kostet kein Herunterladen:** Mit *Überspringen und Konflikt melden* wird eine Datei im Weg gemeldet, bevor das Dokument heruntergeladen wird, auch in einem Testlauf. Eine Kopie, die jemand geändert hat, gilt als seine und bleibt, auch wenn ihr Dokument einen neuen Pfad bekommt. Eine Kopie, die ein gescheitertes Schreiben unvollständig hinterlassen hat, ist noch die eigene der App und bekommt den Inhalt im nächsten Lauf.

<a id="background-jobs"></a>

### Hintergrundjobs

Die App verwendet den nativen Cron-Planer von Nextcloud. Der System-Cron muss zuverlässig laufen. Das eingestellte Intervall, von 5 Minuten bis zu einem Tag, setzt die App durch; jeder Lauf begrenzt seine Änderungen in Nextcloud und sein Hochladen zu Paperless jeweils auf die eingestellte [Batchgröße](#batchgröße). Nextcloud startet den Job der App höchstens alle fünf Minuten, also kann das Intervall nicht kürzer sein; ein Intervall unter fünf Minuten, das eine frühere Version gespeichert hat, wirkt wie fünf Minuten.

Das Intervall zählt ab dem Start oder dem Ende des letzten Laufs, je nachdem, was später ist, und es zählt nur ein Lauf, der synchronisiert: ein geplanter, einer von *Jetzt synchronisieren* oder einer von `occ paperless_sync:run`. Ein Testlauf ändert nichts, also verschiebt er den nächsten Lauf nicht; nur solange er noch läuft, wartet der nächste Lauf auf ihn, da beide die Sperre der Synchronisation brauchen.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/diagrams/when-the-background-job-starts-a-run.de.dark.svg">
  <img src="images/diagrams/when-the-background-job-starts-a-run.de.svg" alt="Wann der Hintergrundjob einen Lauf startet: Der Cron von Nextcloud startet den Hintergrundjob der App höchstens alle fünf Minuten. Ist die geplante Synchronisation aus, tut er nichts. Sonst nimmt er den Start oder das Ende des letzten Laufs, der synchronisiert hat, eines geplanten oder eines von Hand, je nachdem, was später ist, und einen Testlauf nur, solange er noch läuft. Ist seitdem das Intervall vergangen, startet der Job einen Lauf; sonst wartet er auf den nächsten Hintergrundjob.">
</picture>

*Jetzt synchronisieren* reiht einmal einen zweiten Job ein, `OCA\PaperlessSync\Cron\ManualSyncJob`, den die nächsten Hintergrundjobs ausführen. Um ihn sofort zu starten, lass einen Worker von Nextcloud für ihn laufen, etwa in einem Dienst von systemd oder einem eigenen Container: `occ background-job:worker 'OCA\PaperlessSync\Cron\ManualSyncJob'`. Für einen einzelnen Lauf führt `occ background-job:worker --once 'OCA\PaperlessSync\Cron\ManualSyncJob'` den eingereihten Job aus und kehrt zurück. Jeder Job der App liest die Einstellungen so, wie sie bei seinem Start gespeichert sind: Ein Worker, der weiterläuft, übernimmt eine Änderung der Einstellungen, etwa ein neues Token oder einen neuen Zielbenutzer, mit seinem nächsten Job, ohne Neustart. Solange ein anderer Lauf die Sperre hält, etwa ein Testlauf, versucht es der Job eine Minute später erneut, mit den nächsten Hintergrundjobs.

Ein großes Archiv braucht anfangs viele Läufe: etwa die Zahl der Dokumente geteilt durch die Batchgröße, mal das Intervall. Mit den Standardwerten, einem Batch von 100 und 5 Minuten, brauchen 5.000 Dokumente 50 Läufe, vier Stunden oder mehr. Ein größerer Batch, bis zu 1.000, macht die erste Synchronisation schneller; jeder spätere Lauf ändert nur, was sich in Paperless geändert hat. Oder importiere es in einem Zug auf der [Kommandozeile](#kommandozeile), mit `occ paperless_sync:run --unlimited`.

Die erste Synchronisation, vom Testlauf bis zum vollständigen Archiv:

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/diagrams/the-first-synchronization.de.dark.svg">
  <img src="images/diagrams/the-first-synchronization.de.svg" alt="Die erste Synchronisation: Mit gespeicherter Verbindung und noch ausgeschalteter Synchronisation listet ein Testlauf, was der erste Lauf schreiben würde, und Erste Schritte schätzt, wie lange die erste Synchronisation dauert. Dann wird die geplante Synchronisation eingeschaltet und gespeichert. Der Cron von Nextcloud startet den Hintergrundjob der App höchstens alle fünf Minuten, und sobald das Intervall vergangen ist, exportiert ein Lauf die Dokumente, die Paperless zuletzt hinzugefügt hat, zuerst, bis zur Batchgröße, 100 als Vorgabe; sein Bericht zählt die anderen als übersprungen. Solange Dokumente übrig sind, nimmt der nächste Lauf nach dem Intervall den nächsten Batch: Mit den Standardwerten brauchen 5.000 Dokumente 50 Läufe, vier Stunden oder mehr. Dann ist das Archiv vollständig, und jeder spätere Lauf ändert nur, was sich in Paperless geändert hat. Stattdessen lässt sich ein großes Archiv auf dem Server in einem Zug importieren, mit noch ausgeschaltetem Zeitplan, mit occ paperless_sync:run --unlimited. Deine Schritte sind orange, die Fragen indigo, die Läufe blau und das vollständige Archiv grün.">
</picture>

<a id="changes-within-seconds"></a>

### Änderungen in Sekunden

Ein Lauf folgt dem Intervall, das mindestens 5 Minuten beträgt. Ein Arbeitsablauf von Paperless kann der App stattdessen sofort Bescheid geben: Bei *Dokument hinzugefügt* und *Dokument aktualisiert* ruft er den Webhook der App mit der ID des Dokuments auf, und die Kopie dieses Dokuments wird in Sekunden exportiert, verschoben oder entfernt, nach denselben Regeln wie in einem Lauf. Dafür läuft nichts neben Paperless, kein Container liest seinen Medienordner, und Nextcloud braucht kein Passwort: Paperless schickt die ID, und die App liest das Dokument mit ihrem eigenen Token.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/diagrams/how-a-change-in-paperless-reaches-nextcloud-within-seconds.de.dark.svg">
  <img src="images/diagrams/how-a-change-in-paperless-reaches-nextcloud-within-seconds.de.svg" alt="Wie eine Änderung in Paperless Nextcloud in Sekunden erreicht: Ein Arbeitsablauf von Paperless mit den Auslösern Dokument hinzugefügt und Dokument aktualisiert ruft den Webhook der App mit der ID des Dokuments und dem Geheimnis auf. Ein Aufruf ohne das Geheimnis wird mit 401 abgelehnt, und Nextcloud verzögert die nächsten Aufrufe von dieser Adresse. Mit dem Geheimnis liest die App dieses Dokument mit ihrem eigenen Token aus Paperless und exportiert, verschiebt oder entfernt seine Kopie nach den Regeln eines Laufs, während Paperless auf die Antwort wartet. Solange ein anderer Lauf aktiv ist, oder wenn die Einstellungen es sagen, wartet das Dokument stattdessen auf die nächsten Hintergrundjobs. Dokumente im Papierkorb und gelöschte bleiben bei den geplanten Läufen.">
</picture>

So richtest du ihn ein:

1. Klappe in den Einstellungen unter *Wann synchronisiert wird* den Teil *Änderungen in Sekunden* auf, wähle **Geheimnis erstellen** und kopiere das Geheimnis: Die Seite zeigt es nur dieses eine Mal, und Nextcloud behält nur seinen SHA-256. Kopiere auch die **Webhook-URL**, etwa `https://cloud.example.com/index.php/apps/paperless_sync/api/v1/webhook`.
2. Öffne in Paperless **Arbeitsabläufe** und füge einen Arbeitsablauf mit den Auslösern **Dokument hinzugefügt** und **Dokument aktualisiert** hinzu, mit den Filtern, die du möchtest.
3. Füge die Aktion **Webhook** hinzu: die Webhook-URL als *Webhook-URL*, *Parameter für Webhook-Inhalt verwenden* und *Webhook-Payload als JSON senden* an, und den Parameter `document` mit dem Wert `{{ doc_id }}`. Paperless-ngx 2.x kennt kein `{{ doc_id }}`: Gib ihm `{{ doc_url }}`, die Adresse des Dokuments, aus der die App die ID nimmt.
4. Füge unter *Webhook-Kopfzeilen* `Authorization` mit dem Wert `Bearer`, einem Leerzeichen und dem Geheimnis hinzu, und speichere den Arbeitsablauf.
5. Ändere in Paperless den Titel eines Dokuments: Seine Kopie wird in Sekunden verschoben, und *Änderungen in Sekunden* zeigt den letzten Aufruf, *P123 verschoben*.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/de/settings-webhook-dark.png">
  <img alt="Der aufgeklappte Teil Änderungen in Sekunden direkt nach Geheimnis erstellen: die Webhook-URL und das neue Geheimnis, jeweils mit einem Knopf Kopieren, der Hinweis, das Geheimnis jetzt zu kopieren, weil es nur dieses eine Mal angezeigt wird, die Knöpfe Neues Geheimnis erstellen und Webhook ausschalten, der Schalter Dokument während des Aufrufs spiegeln, der an ist, und die eingeklappten Schritte in Paperless" src="images/de/settings-webhook-light.png">
</picture>

Der Webhook nimmt `{"document": 123}` als JSON oder als Formular, und die Zahl darf Text oder die Adresse des Dokuments in Paperless sein. Er antwortet:

| Antwort | Wann |
| --- | --- |
| `200` mit `"result"`: `exported`, `moved`, `removed`, `unchanged` oder `excluded` | die Kopie des Dokuments ist aktuell; `excluded` für ein Dokument, das die Einstellungen auslassen, etwa eines im Posteingang von Paperless |
| `200` mit `"result": "waiting"` | bei [Eigentum je Benutzer](#eigentum-je-benutzer) erhält kein Archiv das Dokument, bis sein Eigentümer in Paperless feststeht, wie direkt nach einem Upload aus dem Eingang; dann übernimmt es ein geplanter Lauf |
| `404` mit `"result": "missing"` | Paperless zeigt dem Konto das Dokument nicht: in seinem Papierkorb, gelöscht oder neu und noch nicht gespeichert; Paperless versucht es nach etwa 1, 2 und 4 Sekunden noch einmal, was ein neues Dokument erwischt, und den Papierkorb übernehmen die geplanten Läufe |
| `202` mit `"result": "queued"` | das Dokument wartet auf die nächsten Hintergrundjobs: Ein anderer Lauf hält die Sperre, oder *Dokument während des Aufrufs spiegeln* ist aus |
| `400` | der Aufruf nennt kein Dokument |
| `401` | das Geheimnis fehlt oder ist falsch |
| `429` | Nextcloud lehnt die Adresse von Paperless bis zu 30 Minuten lang ab, nach mehr als zehn Aufrufen mit falschem Geheimnis oder nach mehr als 120 Aufrufen in einer Minute |
| `409` mit `"result": "off"` | die geplante Synchronisation oder der Export ist aus, oder Paperless ist nicht verbunden |
| `500` mit `"result": "failed"` | die Kopie ist fehlgeschlagen, etwa wegen einer Datei im Weg; einen fehlgeschlagenen Aufruf versucht Paperless noch dreimal |

Mit *Dokument während des Aufrufs spiegeln* an, dem Standard, ändert sich die Kopie, während Paperless auf die Antwort wartet. Paperless gibt nach fünf Sekunden auf, etwa bei einem großen Download, und der Lauf wird trotzdem fertig. Aus, wartet jedes Dokument auf die nächsten Hintergrundjobs, die der System-Cron alle 5 Minuten startet, im Job `OCA\PaperlessSync\Cron\DocumentSyncJob`; Nextcloud reiht ihn für jedes Dokument einmal ein, wie oft Paperless auch aufruft, und solange ein anderer Lauf aktiv ist, versucht er es eine Minute später noch einmal. Ein Aufruf ändert nichts, solange die geplante Synchronisation aus ist, so wie bevor der erste Testlauf geprüft wurde.

Der Papierkorb, gelöschte Dokumente und der Posteingang bleiben bei den geplanten Läufen, die ganz Paperless sehen: Ein Dokument, das Paperless nicht zeigt, wartet auf die fehlenden Scans, die die [Löschsicherheit](#löschsicherheit) verlangt, also lass die geplante Synchronisation an. Ein Aufruf des Webhooks ist kein Lauf des Status: Die Einstellungsseite, die Status-API und der Zeitplan behalten den letzten Lauf, sodass Aufrufe nie den geplanten Lauf zurückhalten, der Dokumente im Papierkorb findet. Der Aktivitätenstrom des Zielbenutzers, oder beim Eigentum je Benutzer der jedes Benutzers, zeigt die Änderungen eines Aufrufs wie die eines Laufs.

Der Webhook antwortet ohne Anmeldung bei Nextcloud, allein mit seinem Geheimnis, wie die [Zustandsprüfung](#benachrichtigungen) mit ihrem Token. Ein Aufruf ohne das Geheimnis bekommt `401`, und der Brute-Force-Schutz von Nextcloud verzögert die nächsten Aufrufe dieser Adresse, bis zu 25 Sekunden, bis er sie nach mehr als zehn Fehlversuchen bis zu 30 Minuten lang ablehnt. Solange die Aufrufe nur langsamer sind, beendet ein Aufruf mit dem Geheimnis die Verzögerung, und `occ security:bruteforce:reset <Adresse>` beendet eine Ablehnung sofort. **Neues Geheimnis erstellen** ersetzt das Geheimnis sofort, und **Webhook ausschalten** löscht es. [Das Sicherheitsdesign](security.md#the-webhook-of-paperless) hat die Einzelheiten.

## Die Einstellungen, Abschnitt für Abschnitt

Die Einstellungen stehen unter **Administrationseinstellungen → Paperless Sync**. Bis der erste Lauf erfolgreich war, führt [Erste Schritte](guide.de.md#getting-started-in-the-settings) unter dem Titel durch die ersten Schritte.

- **Oben** zeigt der [Status](guide.de.md#status-bericht-und-protokoll), wie der letzte Lauf endete und wann der nächste kommt. Was deine Aufmerksamkeit braucht, steht direkt darunter: die Fehler des letzten Laufs, mit einem Knopf, der zur Einstellung der Lösung führt, und die Warnungen zu den Hintergrundjobs. Der [Bericht](guide.de.md#der-bericht-eines-laufs) des letzten Laufs und [Ein Dokument nachschlagen](guide.de.md#ein-dokument-nachschlagen) folgen.
- **Die Einstellungen stehen in Gruppen,** nach dem, was du tun willst. Jede Gruppe ist zugeklappt und sagt in einer Zeile, worauf sie eingestellt ist, und ein Klick öffnet sie. Die Einstellungen, die wenige brauchen, sind am Ende ihrer Gruppe noch einmal zugeklappt. **Alle Einstellungen zeigen** öffnet alles auf einmal, und die Suche des Browsers öffnet, was sie findet.
- **Der Name einer Einstellung am Ende der Adresse,** etwa `/settings/admin/paperless_sync#included_tags`, öffnet die Seite an dieser Einstellung, für einen Link in deinen Notizen oder in einem Ticket.
- **Unten im Fenster** hält eine Leiste die Knöpfe, die die Einstellungen speichern und einen Testlauf oder einen Lauf starten, mit dem Ergebnis jeder Aktion. [Speichern, pausieren und trennen](guide.de.md#speichern-pausieren-und-trennen) erklärt sie.
- **Die Links *Hilfe*** führen zu den Teilen dieser Anleitung, auf Deutsch, wenn Nextcloud mit dir Deutsch spricht, sonst auf Englisch. Ebenso der Link einer Warnung unter *Administration → Übersicht*.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/de/settings-dark.png">
  <img alt="Die Einstellungen von Paperless Sync nach der ersten Synchronisation: der Status Abgeschlossen mit einem Haken und den Zeiten der Läufe, der Bericht des letzten Laufs und Ein Dokument nachschlagen, darunter die Gruppen der Einstellungen, jede zugeklappt, mit ihrem Titel und dem, worauf sie eingestellt ist" src="images/de/settings-light.png">
</picture>

<a id="connection-to-paperless"></a>

### Verbindung zu Paperless

- die Adresse von Paperless und ob es [in deinem lokalen Netzwerk](guide.de.md#paperless-im-lokalen-netzwerk) läuft, unter einer Adresse, die Nextcloud sonst ablehnt
- das API-Token des [Kontos der App](guide.de.md#the-account-of-the-app)
- zugeklappt: die [Paperless-Adresse im Browser](guide.de.md#the-address-of-paperless-in-the-browser), wenn Browser es unter einer anderen Adresse erreichen als der Server

**Verbindung testen** prüft diese Einstellungen, ohne sie zu speichern, und listet jede Paperless-Berechtigung auf, die die eingeschalteten Module brauchen, wie [Verbindungs-Checkliste](guide.de.md#verbindungs-checkliste) beschreibt. **Trennen** beendet die Verbindung, wie [Speichern, pausieren und trennen](guide.de.md#speichern-pausieren-und-trennen) beschreibt.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/de/settings-connection-dark.png">
  <img alt="Die Gruppe Verbindung zu Paperless: Paperless-Adresse, der Schalter Paperless läuft in meinem lokalen Netzwerk, das Paperless-API-Token, die zugeklappten Teile für das Konto der App und für die Adresse im Browser und die Knöpfe Verbindung testen und Trennen" src="images/de/settings-connection-light.png">
</picture>

**Ein Konto für die App in Paperless anlegen**, unter dem Token zugeklappt, legt das Konto der App mit dem API-Token eines Paperless-Superusers an, das du einmal eingibst: einen Benutzer, der kein Superuser ist, `nextcloud-sync`, wenn du keinen anderen Namen wählst, mit den Berechtigungen, die die Einstellungen des Formulars brauchen, wähle also die anderen Einstellungen zuerst. **Konto anlegen und speichern** speichert die Einstellungen mit dem Token dieses Kontos und zeigt seine Verbindungs-Checkliste, wie *Das Konto der App* oben beschreibt.

<!-- Das Bild kommt aus tests/e2e/screenshots.mjs, mit einem synthetischen Token. -->
<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/de/settings-account-dark.png">
  <img alt="Ein Konto für die App in Paperless anlegen, aufgeklappt: was die Einrichtung tut, das API-Token eines Paperless-Superusers, eingegeben und verborgen, der Benutzername des Kontos, nextcloud-sync, und die Schaltfläche Konto anlegen und speichern" src="images/de/settings-account-light.png">
</picture>

<a id="who-gets-the-documents"></a>

### Wer die Dokumente erhält

- der Nextcloud-Benutzer, dem das Archiv gehört, ausgewählt aus den [Benutzern von Nextcloud](guide.de.md#zielbenutzer-und-tags), und der Basisordner in den Dateien dieses Benutzers, mit [Namen in der Sprache von Nextcloud](guide.de.md#ordnernamen)
- wer die Dokumente erhält: der Zielbenutzer alle, oder [jeder Benutzer die, die ihm in Paperless gehören](guide.de.md#eigentum-je-benutzer)
- zugeklappt: die [Tags, die ein Benutzer sehen darf](guide.de.md#tags-that-a-user-may-see), mit denen einige Benutzer nur die Dokumente mit einem ihrer Tags oder aus einer [gespeicherten Ansicht](guide.de.md#a-saved-view-for-one-user) erhalten

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/de/settings-owner-dark.png">
  <img alt="Die Gruppe Wer die Dokumente erhält: die Nextcloud-Zielbenutzer-ID, der Basisordner und die Auswahl Wer die Dokumente erhält mit dem, was Jeder Benutzer bedeutet" src="images/de/settings-owner-light.png">
</picture>

<a id="when-it-synchronizes"></a>

### Wann synchronisiert wird

- die geplante Synchronisation, ihr [Intervall](guide.de.md#hintergrundjobs), von 5 Minuten bis zu einem Tag, und die [meisten Änderungen](guide.de.md#batchgröße) eines Laufs
- zugeklappt: [Änderungen in Sekunden](guide.de.md#änderungen-in-sekunden), mit der Adresse des Webhooks, den ein Arbeitsablauf von Paperless aufruft, wenn er ein Dokument hinzufügt oder ändert, seinem Geheimnis, das die Seite nach **Geheimnis erstellen** einmal zeigt, dem letzten Aufruf und was daraus wurde, ob ein Aufruf sein Dokument sofort spiegelt, und den Schritten in Paperless

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/de/settings-schedule-dark.png">
  <img alt="Die Gruppe Wann synchronisiert wird: der Schalter für die geplante Synchronisation, das Intervall in Minuten, die maximalen Änderungen je Modul und Lauf und der zugeklappte Teil Änderungen in Sekunden" src="images/de/settings-schedule-light.png">
</picture>

<a id="which-documents-come-to-nextcloud"></a>

### Welche Dokumente nach Nextcloud kommen

- der Export von Paperless nach Nextcloud als Ganzes
- [welche Dokumente draußen bleiben](guide.de.md#welche-dokumente-das-archiv-spiegelt): die im Posteingang von Paperless, die mit einem ausgeschlossenen Tag und, mit Tags zum Spiegeln, die ohne jeden davon
- zugeklappt: eine [gespeicherte Ansicht von Paperless](guide.de.md#eine-gespeicherte-ansicht-spiegeln), deren Dokumente allein das Archiv dann enthält
- zugeklappt: die Archivversion oder das Original jedes Dokuments, die [Tags von Paperless als Tags von Nextcloud](guide.de.md#tags-in-nextcloud) und die [Metadaten neben dem Archiv](guide.de.md#metadaten-neben-dem-archiv)

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/de/settings-documents-dark.png">
  <img alt="Die Gruppe Welche Dokumente nach Nextcloud kommen: die Schalter für den Archivexport und für das Überspringen der Dokumente im Posteingang von Paperless, die ausgeschlossenen Tags, mit dem Tag Private, und die Tags zum Spiegeln" src="images/de/settings-documents-light.png">
</picture>

<a id="folders-and-file-names"></a>

### Ordner und Dateinamen

- der Archivordner
- die [Pfadvorlage](guide.de.md#variablen-der-pfadvorlage), mit den Pfaden der neuesten Dokumente mit ihr, während du tippst, und einem Knopf für jede ihrer Variablen, oder die [Speicherpfade von Paperless](guide.de.md#speicherpfade-von-paperless)
- zugeklappt: die [Dateikonflikt-Regel](guide.de.md#dateikonflikt-regel) für eine Datei im Weg und die Namen für ein Dokument ohne Korrespondent, Typ, Datum oder Titel

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/de/settings-archive-dark.png">
  <img alt="Die Gruppe Ordner und Dateinamen: der Archivordner, die Archiv-Pfadvorlage mit den Pfaden der fünf neuesten Dokumente darunter, Knöpfe für ihre Variablen und der Schalter Speicherpfad eines Dokuments in Paperless verwenden" src="images/de/settings-archive-light.png">
</picture>

<a id="send-files-to-paperless"></a>

### Dateien an Paperless senden

- der [Eingangsordner](guide.de.md#nextcloud-inbox), seine Unterordner und ob sie zu [Tags](guide.de.md#tags-des-eingangs) werden oder den Dokumenttyp, den Korrespondenten oder ein Zusatzfeld nennen, und ob eine importierte Datei den Eingang verlässt; Videos, Programme und Archive bleiben immer dort
- die Gruppe, deren Mitglieder [Dateien aus Dateien an Paperless senden](guide.de.md#aus-dateien-senden) dürfen
- zugeklappt: die Tags für jeden Import, ob die App die anlegt, die Paperless fehlen, der [Eigentümer importierter Dokumente](guide.de.md#eigentümer-importierter-dokumente) in Paperless und der Fehlerordner

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/de/settings-inbox-dark.png">
  <img alt="Die Gruppe Dateien an Paperless senden: der Schalter für den Eingang, der Eingangsordner, die Schalter für das Entfernen der Quelldatei nach einem erfolgreichen Import, das Durchsuchen der Unterordner und Unterordner als Tags, was an ist, und die Gruppe, die Dateien aus Dateien senden darf" src="images/de/settings-inbox-light.png">
</picture>

<a id="when-paperless-deletes-a-document"></a>

### Wenn Paperless ein Dokument löscht

Was ein Dokument im Papierkorb von Paperless mit seiner Kopie macht, der Gelöscht-Ordner, die Scans, bevor ein fehlendes Dokument als weg gilt, und die Schalter des endgültigen Löschens und der leeren Ordner, wie [Löschsicherheit](guide.de.md#löschsicherheit) beschreibt.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/de/settings-deletion-dark.png">
  <img alt="Die Gruppe Wenn Paperless ein Dokument löscht: Verhalten beim Paperless-Papierkorb, Gelöscht-Ordner, erforderliche aufeinanderfolgende Läufe ohne das Dokument und die Schalter des endgültigen und des direkten Löschens und der leeren Ordner" src="images/de/settings-deletion-light.png">
</picture>

<a id="monitoring-and-maintenance"></a>

### Überwachung und Wartung

Die Adresse und das Token der [Zustandsprüfung](guide.de.md#benachrichtigungen) für eine Überwachung, **Alle Kopien neu schreiben** und was eine [Delegation](guide.de.md#die-einstellungen-delegieren) der Seite ihren Mitgliedern gibt.

## Der Bericht eines Laufs

Jeder Lauf endet mit seinem Bericht, auch ein Testlauf: wie viele Dokumente jede Art von Änderung betraf, und eine Zeile für jede Datei, die der Lauf schreibt, verschiebt oder löscht, oder es würde. [Status, Bericht und Protokoll](guide.de.md#status-bericht-und-protokoll) erklärt jeden Teil davon.

Dieser Testlauf kommt ein paar Tage nach der ersten Synchronisation. Paperless hat zwei neue Dokumente, einen neuen Titel, ein Dokument in seinem Papierkorb, eines mit dem ausgeschlossenen Tag *Private* und einen abgeschlossenen Import:

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/de/report-dark.png">
  <img alt="Der Bericht eines Testlaufs unter der Überschrift Testlauf – nichts wurde geändert, mit dem Knopf Bericht kopieren: die Zahlen der Änderungen, die nicht 0 sind, die unveränderten Dokumente in einem Satz, ein Filter für jede Art von Änderung und eine Liste mit einem farbigen Abzeichen, dem Dokument und der Datei jeder Änderung" src="images/de/report-light.png">
</picture>

## Status, Bericht und Protokoll

Jeder Lauf hinterlässt sein Ergebnis an fünf Stellen, auch ein geplanter Lauf, dem niemand zugesehen hat:

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/diagrams/where-the-outcome-of-a-run-goes.de.dark.svg">
  <img src="images/diagrams/where-the-outcome-of-a-run-goes.de.svg" alt="Wohin das Ergebnis eines Laufs geht: Ein Lauf, geplant, von Hand oder ein Testlauf, schreibt seinen Bericht. Der Status der App behält den Zustand, die Zeiten und den Bericht des letzten Laufs, die die Einstellungsseite bei jedem Besuch zeigt, die Fehler zuerst. Der Fehler eines Dokuments kommt als Warnung ins Nextcloud-Protokoll, wenn er zum ersten Mal auftritt oder sich ändert. Ein Lauf, der etwas geändert hat, und jeder Import, den Paperless abgeschlossen, nicht geschafft oder abgelehnt hat, fügt dem Aktivitätenstrom des Zielbenutzers einen Eintrag mit Links zu den Dateien hinzu, ein Testlauf aber keinen. Eine Spiegelung, die immer wieder scheitert, und jeder Import, der fehlgeschlagen ist oder abgelehnt wurde, schickt eine Benachrichtigung, ein Testlauf aber keine.">
</picture>

Oben auf der Einstellungsseite steht, wie der letzte Lauf endete, wann er fertig war, der letzte Lauf ohne Fehler und ungefähr der nächste geplante Lauf. *Verbindung zu Paperless* nennt das Paperless, das der letzte Lauf erreicht hat, etwa *Der letzte Lauf hat Paperless-ngx 3.3.0 über Version 9 seiner API erreicht.* Alles bleibt nach einem Neuladen, auch für einen geplanten Lauf, und die Seite folgt einem Lauf, solange er eingereiht oder aktiv ist. Solange ein Lauf arbeitet, zählt sie einmal in der Minute die Dateien, die er geschrieben, verschoben oder gesendet hat, etwa *250 Dateien bisher*.

| Zustand | Was er bedeutet |
| --- | --- |
| *In der Warteschlange* | *Jetzt synchronisieren* wartet auf die nächsten Hintergrundjobs. |
| *Nicht gestartet* | Es wartet seit 15 Minuten, während kein anderer Lauf die Sperre hält. |
| *Mit Fehlern abgeschlossen* | Der Lauf ist fertig, aber einzelne Dokumente sind gescheitert. |
| *Fehlgeschlagen* | Ein Fehler hat den Lauf gestoppt. |
| *Unterbrochen* | PHP hat den Lauf gestoppt, etwa bei einem Neustart des Servers, und er gab 15 Minuten lang kein Lebenszeichen. Der nächste Lauf macht dort weiter, wo er aufgehört hat. |

Ein Kasten unter dem Status zeigt die Fehler des letzten Laufs, den, der ihn gestoppt hat, zuerst, und wie viele Läufe nacheinander fehlgeschlagen sind. **Zur Einstellung** führt zur Einstellung, die der Fehler nennt, und ein Link zur Tabelle [Meldungen und ihre Lösungen](troubleshooting.de.md#messages-and-their-fixes). Zu einer Anfrage, die Paperless abgelehnt hat oder die es nicht erreicht hat, sagt der Kasten, was passiert ist und was zu tun ist, und nach *Details:* die Meldung des HTTP-Clients.

**Alle Kopien neu schreiben**, unter *Überwachung und Wartung*, tut, was `occ paperless_sync:forget --all` tut, für alle ohne Shell, etwa die Mitglieder einer Gruppe, an die die Seite delegiert ist: Nach einer Frage, die sagt, was es kostet, laden die nächsten Läufe jedes Dokument erneut herunter, Stapel für Stapel, und schreiben es an die Stelle seiner Kopie. Eine Kopie behält ihren Pfad, ihre Datei-ID, ihre Freigaben und ihre Versionen, und eine, die jemand in Nextcloud bearbeitet oder beschädigt hat, bekommt wieder den Inhalt von Paperless; die Bearbeitung bleibt als frühere Version erhalten. Solange ein Lauf aktiv ist, bittet die Seite, es nach seinem Ende noch einmal zu versuchen.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/de/status-error-dark.png">
  <img alt="Der Status von Paperless Sync nach einem Lauf mit einem Fehler: der Zustand Mit Fehlern abgeschlossen in Rot, die Zeiten des letzten Laufs, des letzten erfolgreichen Laufs und des nächsten geplanten Laufs, und darunter ein Kasten, der das Dokument nennt, dessen Herunterladen gescheitert ist" src="images/de/status-error-light.png">
</picture>

Der Bericht, unter dem Status zugeklappt mit seinen ersten Zahlen, sagt, was der Lauf geändert hat, oder in einem Testlauf ändern würde, dessen Überschrift *Testlauf – nichts wurde geändert* sagt. Nach einem Testlauf und nach *Jetzt synchronisieren* öffnet er sich von selbst:

- **Die Zahlen** der Arten von Änderungen, die vorkamen, und ein Satz für die Dokumente, die unverändert blieben, übersprungen wurden, etwa wegen eines ausgeschlossenen Tags, oder auf die nächsten Läufe warten, weil der Stapel voll war.
- **Eine Zeile für jede Änderung,** mit einem Abzeichen ihrer Art: rot für Fehler, fehlgeschlagene und abgelehnte Importe; bernsteinfarben für Löschungen, das Entfernen ausgeschlossener Kopien, Verschiebungen in den Gelöscht-Ordner und Hinweise; grün für abgeschlossene Importe. Die Fehler kommen zuerst, dann die Hinweise, und ein Filter über der Liste zeigt die Änderungen einer Art.
- **Links zu den Dateien,** für einen Administrator, der auch der Zielbenutzer ist und sie daher öffnen darf: Ein Klick auf einen Pfad öffnet den Ordner der Datei.
- **Bericht kopieren** kopiert die Überschrift, die Zahlen und die Zeilen auf Englisch, wie `occ paperless_sync:run` sie ausgibt, etwa `EXPORT P12: Dokumente/Paperless/…`, für einen Fehlerbericht.

Die Seite und jeder Fehler, den die App erklärt, stehen in der Sprache des Administrators. Das Protokoll und die Kommandozeile bleiben auf Englisch, und die Meldungen von Paperless und von Nextcloud in den Worten, in denen der Lauf sie bekommen hat.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/diagrams/how-the-report-shows-a-change.de.dark.svg">
  <img src="images/diagrams/how-the-report-shows-a-change.de.svg" alt="Wie der Bericht eine Änderung zeigt: Für jede Änderung schreibt ein Lauf eine Zeile auf Englisch und daneben einen Eintrag mit der Art der Änderung, der ID des Dokuments, der Datei und einem Detail, etwa dem Grund von Paperless. Die Kommandozeile und Bericht kopieren nehmen die Zeilen. Die Einstellungsseite zeigt die Einträge in der Sprache des Administrators, die Fehler zuerst, dann die Hinweise, dann die Änderungen in der Reihenfolge des Laufs; jeden mit einem farbigen Abzeichen, einem Filter für jede Art und einem Link zum Ordner der Datei in Dateien, wenn der Administrator der Zielbenutzer ist und die Datei dort liegt.">
</picture>

Der Bericht zählt jede Änderung und listet bis zu 100 Zeilen davon auf. Ein Lauf mit mehr Zeilen listet seine Fehler, Löschungen, das Entfernen ausgeschlossener Kopien, Verschiebungen in den Gelöscht-Ordner und fehlgeschlagene Importe zuerst auf, an Stelle von Exporten, Verschiebungen und Importen, und sagt, wie viele Zeilen er auslässt, sodass ein Testlauf nie eine Löschung hinter hundert Importen versteckt; die Hinweise, etwa `SCAN INCOMPLETE`, `EXPORT STOPPED` und `COPIES GO`, bleiben immer. Der Status behält die ersten 50 Fehler des Laufs und zählt die übrigen.

Das Nextcloud-Protokoll hat eine Warnung, mit der ID des Dokuments und seinem Pfad, wenn ein Fehler eines Dokuments zum ersten Mal auftritt oder sich ändert; ein Fehler, der in jedem Lauf wiederkommt, wird einmal protokolliert. Ein Lauf, der als Ganzes scheitert, wird als Fehler protokolliert.

<a id="look-up-a-document"></a>

### Ein Dokument nachschlagen

Jemand vermisst ein Dokument in Nextcloud? **Ein Dokument nachschlagen**, unter dem Status auf der Einstellungsseite, sagt, wo seine Kopien sind und warum es keine gibt. Gib seine ID ein, etwa `123` oder `P123`, oder die Adresse des Dokuments in Paperless:

- **Seine Kopien,** jede mit ihrem Benutzer und ihrem Pfad, und der Fehler des letzten Laufs, der eine nicht aktualisieren konnte.
- **Was der nächste Lauf mit ihm macht:** Er schreibt, verschiebt oder entfernt eine Kopie. Das kommt aus einem Testlauf des Dokuments allein, weicht also nie vom Lauf ab.
- **Die Einstellung, die es heraushält,** etwa ein ausgeschlossener Tag, ein Posteingangs-Tag oder ein Tag zum Spiegeln, der ihm fehlt, mit einem Knopf, der zu ihr führt.
- **Wem es gehört** bei [Eigentum je Benutzer](#eigentum-je-benutzer), oder warum die App es noch nicht weiß.
- **Warum Paperless es nicht zeigt:** Es liegt im Papierkorb von Paperless, wurde endgültig gelöscht, oder das Konto der App darf es nicht anzeigen.

Auch die ID eines Dokuments im Bericht eines Laufs schlägt es nach, ein Klick sagt also, warum der Lauf es verschoben, seine Kopie weggenommen oder nicht geschafft hat. Es liest Paperless und ändert nichts. Auf dem Server sagt `occ paperless_sync:explain 123` dasselbe.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/de/lookup-dark.png">
  <img alt="Ein Dokument nachschlagen auf der Einstellungsseite mit der ID eines Dokuments: Paperless hat es, sein Tag Private ist einer der ausgeschlossenen Tags, daher bleibt es draußen, und der nächste Lauf entfernt die Kopie des Zielbenutzers, deren Pfad genannt ist. Darunter öffnet ein Link das Dokument in Paperless" src="images/de/lookup-light.png">
</picture>

### Aktivität

Die App *Aktivität* von Nextcloud erzählt dem Zielbenutzer, oder beim [Eigentum je Benutzer](#eigentum-je-benutzer) jedem Benutzer, was Paperless Sync getan hat, in der Sprache des Benutzers, auch bei einem geplanten Lauf, dem niemand zugesehen hat:

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/diagrams/what-the-activity-stream-shows.de.dark.svg">
  <img src="images/diagrams/what-the-activity-stream-shows.de.svg" alt="Was der Aktivitätenstrom zeigt: Ein Lauf, geplant oder von Hand, der etwas geändert hat, fügt für den Zielbenutzer einen Eintrag hinzu, mit den Zahlen seiner Änderungen und Links zu seinen ersten fünf Dateien und zum Archivordner. Jede Datei des Eingangs, die Paperless importiert hat, fügt einen Eintrag mit einem Link zu ihrem neuen Dokument in Paperless hinzu, jede Datei, die Paperless nicht importieren konnte, einen mit dem Grund und einem Link zur Datei im Fehlerordner, und jede Datei, die Paperless abgelehnt hat, einen mit dem Grund, da die Datei im Eingang bleibt. Ein Testlauf und ein Lauf ohne Änderungen fügen keinen hinzu.">
</picture>

- **Ein Lauf, der etwas geändert hat,** hat einen Eintrag, der seine Änderungen zählt und seine ersten fünf Dateien verlinkt: *Paperless Sync hat 6 Dokumente hinzugefügt oder aktualisiert und 1 Dokument nach _Gelöscht verschoben: a.pdf, b.pdf, c.pdf, d.pdf, e.pdf und 2 weitere*. Ein Link führt auch dann zu seiner Datei, wenn die Datei inzwischen wieder gewandert ist. Der Eintrag öffnet den Archivordner, dessen Reiter *Aktivität* in *Dateien* die Läufe auflistet.
- **Eine Datei des Eingangs, die Paperless importiert hat,** hat einen Eintrag mit einem Link zu ihrem neuen Dokument in Paperless: *scan.pdf wurde als P123 in Paperless importiert*. Der Link beginnt mit der [Paperless-Adresse im Browser](#the-address-of-paperless-in-the-browser), oder mit der Paperless-Adresse, solange jene leer ist.
- **Eine Datei, die Paperless nicht importieren konnte,** hat einen Eintrag mit dem Grund von Paperless und einem Link zur Datei im Fehlerordner, und **eine Datei, die Paperless abgelehnt hat,** hat einmal einen mit dem Grund: Die Datei bleibt im Eingang, bis sie sich ändert.

Ein Testlauf und ein Lauf ohne Änderungen fügen keinen Eintrag hinzu. Der Filter *Paperless Sync* in der Navigation der App Aktivität zeigt nur die Einträge der App. In den persönlichen Einstellungen unter *Aktivität* kann sich jeder Benutzer sie auch per E-Mail oder als Benachrichtigungen schicken lassen, was bis dahin aus ist. Die eigenen Einträge der App *Dateien* von Nextcloud erzählen diese Geschichte nicht: Sie zeigen die Dateien eines Laufs als Änderungen eines *entfernten Kontos*.

<a id="being-notified"></a>

### Benachrichtigungen

Eine Spiegelung, die stehen bleibt, ist der schlimmste Fehler einer Sicherung, und niemand schaut jeden Tag auf die Einstellungsseite. Paperless Sync sagt es von selbst, an drei Stellen, ohne einen weiteren Dienst:

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/diagrams/when-the-administrators-hear-of-a-failing-mirror.de.dark.svg">
  <img src="images/diagrams/when-the-administrators-hear-of-a-failing-mirror.de.svg" alt="Wann die Administratoren von einer scheiternden Spiegelung erfahren: Nach jedem Lauf, der kein Testlauf ist, zählt Paperless Sync die Läufe in Folge, die fehlgeschlagen oder mit Fehlern abgeschlossen sind. Ein erfolgreicher Lauf beendet die Reihe und entfernt die Benachrichtigung. Nach dem dritten Lauf in Folge, oder sobald der erste von ihnen vor einem Tag geendet hat, bekommt jeder Administrator eine Benachrichtigung mit dem Fehler des letzten Laufs und einem Link zu den Einstellungen, einmal für die ganze Reihe. Die Einrichtungsprüfungen unter Administration, Übersicht und die Status-API zeigen denselben Zustand jederzeit.">
</picture>

- **Eine Benachrichtigung über eine scheiternde Spiegelung.** Jeder Administrator bekommt eine nach drei Läufen in Folge, die fehlgeschlagen oder mit Fehlern abgeschlossen sind, oder früher, sobald der erste von ihnen vor einem Tag geendet hat, etwa bei einem Intervall von einem Tag: *Paperless Sync ist 3 Mal in Folge fehlgeschlagen*.
    - Sie hat die ersten 200 Zeichen des Fehlers, in der Sprache des Administrators, wenn die App ihn erklärt, und einen Link zu den Einstellungen.
    - Sie kommt einmal für die ganze Reihe, auch per E-Mail oder als Push-Benachrichtigung, wo der Benutzer diese eingeschaltet hat, und der nächste erfolgreiche Lauf entfernt sie. Zwei fehlgeschlagene Läufe, etwa während eines Neustarts von Paperless, benachrichtigen niemanden, und ein Testlauf auch nicht.
- **Eine Benachrichtigung über einen fehlgeschlagenen Import** geht an den Zielbenutzer, oder beim Eigentum je Benutzer an den Benutzer, dessen Eingang die Datei hatte, mit dem Grund von Paperless. Der Eigentümer einer Datei, die eine [Regel von Flow](#durch-eine-regel-von-flow-senden) gesendet hat, bekommt ebenfalls eine.
- **Eine Benachrichtigung über einen gelöschten Zielbenutzer** geht an jeden Administrator, *Nextcloud hat paperless gelöscht, den Zielbenutzer von Paperless Sync*, bis die Einstellungen einen anderen nennen: Bis dahin schlägt jeder Lauf fehl, und ein neues Konto mit dieser ID bekäme jedes Dokument.
- **Einrichtungsprüfungen.** *Administration → Übersicht* und `occ setupchecks` zeigen zwei Prüfungen der App. *Paperless Sync* ist ein Fehler, wenn der letzte Lauf gescheitert ist, und eine Warnung, wenn er mit Fehlern abgeschlossen ist oder wenn drei Intervalle lang kein Lauf erfolgreich war, mindestens eine Stunde, etwa wenn die Hintergrundjobs stehen geblieben sind, und ein Hinweis mit einem Link zu den Einstellungen, solange ihnen die Adresse von Paperless, sein Token oder der Zielbenutzer fehlt, wie auf einer neuen Installation oder nach **Trennen**. *Hintergrundjob von Paperless Sync* warnt, wenn geplante Läufe an sind, Nextcloud seine Hintergrundjobs aber mit AJAX oder Webcron ausführt, die sie nur starten, während jemand Nextcloud benutzt. In der Übersicht nennt die erste den Fehler des letzten Laufs, in der Sprache des Administrators, wenn die App ihn erklärt, und jede Warnung verlinkt auf ihre Lösung, etwa die [Meldungen und ihre Lösungen](troubleshooting.de.md#messages-and-their-fixes). Die Einstellungsseite zeigt ihre Warnungen oben, die der Läufe, bis einer erfolgreich ist.
- **Die Zustandsprüfung** gibt einer Überwachung, etwa Uptime Kuma oder Home Assistant, den Zustand der Spiegelung, mit einem Token, das sonst nichts öffnet: keine Datei, keine Einstellung und kein Konto von Nextcloud. **Token erstellen** unter *Zustandsprüfung für eine Überwachung* auf der Einstellungsseite zeigt das Token einmal, neben der *URL der Zustandsprüfung*; ein neues Token ersetzt das bisherige sofort, und **Token widerrufen** schaltet die Zustandsprüfung aus. Hier steht das Token in der Variablen `HEALTH_TOKEN`:

```sh
curl --header "Authorization: Bearer $HEALTH_TOKEN" \
  "https://cloud.example.com/index.php/apps/paperless_sync/api/v1/health"
```

Sie antwortet:

```json
{"healthy": false, "health": "failed", "state": "failed",
  "lastSuccess": 1787900400, "failedRuns": 3, "failingSince": 1787909405}
```

Die Antwort ist 200, wie auch immer der Zustand ist, damit eine Überwachung eine scheiternde Spiegelung von einer Zustandsprüfung unterscheidet, die sie nicht erreicht. Ein Aufruf ohne das Token, oder mit einem falschen, bekommt 401, und der Brute-Force-Schutz von Nextcloud verzögert die nächsten Aufrufe dieser Adresse, wie beim Webhook. Die Zeiten sind Unix-Zeitstempel, 0 für keine.

| Feld | Bedeutung |
| --- | --- |
| `healthy` | `false`, solange `health` `failed`, `errors` oder `stale` ist |
| `health` | das Erste, das zutrifft: `unconfigured` ohne die Adresse von Paperless, sein Token oder den Zielbenutzer; `failed` oder `errors` nach einem solchen letzten Lauf, auch einem von Hand; `off`, solange geplante Läufe aus sind; `waiting` vor dem ersten erfolgreichen Lauf; `stale`, wie es die Einrichtungsprüfung nennt, aber nicht, solange ein rechtzeitig gestarteter Lauf noch arbeitet, etwa der erste eines großen Archivs; oder `ok` |
| `state` | der Zustand des letzten Laufs, auch eines Testlaufs, etwa `completed` oder `failed` |
| `lastSuccess` | das Ende des letzten Laufs ohne Fehler |
| `failedRuns`, `failingSince` | die Läufe in Folge, die gescheitert oder mit Fehlern abgeschlossen sind, und wann der erste von ihnen geendet hat |

**In Uptime Kuma** schlägt ein Monitor vom Typ *HTTP(s) - Json Query* mit dieser Adresse, dem Header `{"Authorization": "Bearer <token>"}`, der Abfrage `healthy` und dem erwarteten Wert `true` Alarm. **In Home Assistant** tut ein RESTful Binary Sensor dasselbe, mit `paperless_sync_health: Bearer <token>` in `secrets.yaml`:

```yaml
rest:
  - resource: https://cloud.example.com/index.php/apps/paperless_sync/api/v1/health
    headers:
      Authorization: !secret paperless_sync_health
    scan_interval: 300
    binary_sensor:
      - name: Paperless Sync Problem
        device_class: problem
        value_template: "{{ not value_json.healthy }}"
```

Die Status-API sagt einem Administrator mehr, für ein eigenes Skript: auch den Fehler des letzten Laufs, die Zahlen des letzten Laufs und jedes Benutzers und das Paperless, das er erreicht hat. Nur Administratoren dürfen sie lesen, mit einem App-Passwort eines Administrators, aus *Persönliche Einstellungen → Sicherheit*, das jede Datei und die Verwaltung der ganzen Nextcloud öffnet; gib einer Überwachung also stattdessen das Token der Zustandsprüfung. Hier steht das App-Passwort in der Variablen `APP_PASSWORD`:

```sh
curl --user "admin:$APP_PASSWORD" --header "OCS-APIRequest: true" \
  "https://cloud.example.com/ocs/v2.php/apps/paperless_sync/api/v1/status?format=json"
```

Sie antwortet, mit gekürzten Zahlen in `summary`:

```json
{"ocs": {"meta": {"status": "ok", "statuscode": 200, "message": "OK"}, "data": {
  "healthy": false, "health": "failed", "enabled": true, "state": "failed",
  "lastStarted": 1787911200, "lastEnded": 1787911205, "lastSuccess": 1787900400, "nextRun": 1787912100,
  "error": "Paperless refused the API token (HTTP 401). Copy a new token from My Profile in Paperless, enter it in the settings of Paperless Sync, and check that the account is active. Details: Client error: `GET https://paperless.example.com/api/documents/` resulted in a `401 Unauthorized` response:\n{\"detail\":\"Invalid token.\"}",
  "failedRuns": 3, "failingSince": 1787909405,
  "summary": {"dryRun": false, "exported": 0, "errors": 0}, "users": [],
  "paperlessVersion": "", "paperlessApiVersion": ""}}}
```

`healthy`, `health`, `state`, `lastSuccess`, `failedRuns` und `failingSince` sind die der Zustandsprüfung. `summary` enthält die Zahlen des letzten Laufs, auch eines Testlaufs, `users` mit [Eigentum je Benutzer](#eigentum-je-benutzer) die Zahlen jedes Benutzers nach seiner ID, etwa `{"alice": {"exported": 2, …}}`, und `error` den Fehler des letzten Laufs der Reihe, der gescheitert ist, auf Englisch: für eine Anfrage, die Paperless abgelehnt hat oder die es nicht erreicht hat, was passiert ist und was zu tun ist, und nach `Details:` die Meldung des HTTP-Clients.

Die Benachrichtigung einer scheiternden Spiegelung geht an die Gruppe `admin`. Eine andere Gruppe, etwa eine für die Menschen, die sich um das Archiv kümmern, bekommt sie an ihrer Stelle mit `occ config:app:set paperless_sync notification_group --value=archive-admins`; eine Gruppe, die es nicht gibt, überlässt sie den Administratoren, mit einer Warnung im Protokoll.

<a id="command-line"></a>

## Kommandozeile

Das `occ` von Nextcloud führt die App aus der Shell aus, für Skripte, eigene Cron-Jobs und Überwachung, etwa in einer Docker- oder All-in-One-Installation: `docker exec --user www-data nextcloud php occ …`, oder `docker exec --user www-data nextcloud-aio-nextcloud php occ …` für All-in-One.

| Befehl | Was er tut |
| --- | --- |
| `occ paperless_sync:run` | Ein Lauf jetzt, in der Shell, so lange er dauert, mit seinem Bericht. Er macht höchstens so viele Änderungen wie die Batchgröße der Einstellungen, wie ein geplanter Lauf. |
| `occ paperless_sync:run --dry-run` | Die Änderungen, die ein Lauf machen würde, ohne sie zu machen. |
| `occ paperless_sync:run --batch-size=1000` | Ein Lauf mit eigener Batchgröße; `--unlimited` macht jede fällige Änderung, etwa für den ersten Import eines großen Archivs. |
| `occ paperless_sync:status` | Der Status des letzten Laufs, wie ihn die Einstellungsseite zeigt, mit seinem Bericht, und ein gespeichertes Token, das er nicht lesen kann, wie nach einer Wiederherstellung mit einem anderen Geheimnis. `--exit-code` sagt mit dem Exit-Code, wie er endete, und `--health`, ob der Spiegel funktioniert: auch wenn keine Läufe mehr starten, obwohl der letzte gut endete. Für eine Überwachung ist `--health` das richtige; mit `--output=json` liest sie `healthy`, `health`, `failedRuns` und `failingSince` wie aus der [Status-API](#benachrichtigungen). |
| `occ paperless_sync:create-account --admin-token-file=FILE` | Legt das Konto der App in Paperless mit dem Token eines Superusers aus der Datei an, oder mit `-` von der Standardeingabe, mit den Berechtigungen der Module der gespeicherten Einstellungen, speichert sein Token und gibt die Verbindungs-Checkliste aus; `--username` benennt das Konto, `--update` aktualisiert einen Benutzer, den es schon gibt. Es endet mit 0, wenn jede Prüfung bestanden ist, mit 1, wenn eine Prüfung fehlschlug, und mit 2, wenn es fehlschlug, ohne gespeichertes Token. [Das Konto der App](#the-account-of-the-app) hat die Einzelheiten. |
| `occ paperless_sync:explain 123` | Wo die Kopien eines Dokuments sind, was der nächste Lauf mit ihm macht und warum es keine gibt, wie [Ein Dokument nachschlagen](#ein-dokument-nachschlagen) es sagt. Er ändert nichts. |
| `occ paperless_sync:forget 123 P124` | Die nächsten Läufe laden diese Dokumente erneut herunter und schreiben jedes an die Stelle seiner Kopie, etwa nachdem eine Kopie beschädigt wurde; `--all` für jede Kopie, etwa nach einem Vorfall des Speichers. Eine Kopie behält ihren Pfad, ihre Datei-ID, ihre Freigaben und ihre Versionen, und eine Bearbeitung in Nextcloud bekommt wieder den Inhalt von Paperless. *Alle Kopien neu schreiben* auf der Einstellungsseite tut dasselbe wie `--all`. |

`--output=json` gibt den Bericht eines Laufs oder den Status als das JSON aus, das die Einstellungsseite liest, in einer Zeile, und `--output=json_pretty` eingerückt; Meldungen über Fehler gehen auf die Standardfehlerausgabe. Ein Lauf auf der Kommandozeile zählt im Status und im Protokoll wie jeder andere Lauf und hält dieselbe Sperre, also läuft er nie neben einem geplanten Lauf oder einem von *Jetzt synchronisieren*.

| Exit-Code | `paperless_sync:run` | `paperless_sync:status --exit-code` | `paperless_sync:status --health` | `paperless_sync:forget` |
| --- | --- | --- | --- | --- |
| 0 | Der Lauf ist abgeschlossen. | Der letzte Lauf ist abgeschlossen, oder noch keiner hat geendet. | Der Spiegel funktioniert, geplante Läufe sind aus, oder noch keiner ist gelungen. | Jedes Dokument wurde vergessen. |
| 1 | Er ist mit Fehlern einzelner Dokumente oder Dateien abgeschlossen; sein Bericht listet sie auf. | Er ist mit Fehlern abgeschlossen. | Der letzte Lauf, der kein Testlauf war, ist mit Fehlern abgeschlossen. | Einige der Dokumente haben keine Kopie. |
| 2 | Er ist gescheitert oder nicht gestartet: eine ungültige Option, eine unvollständige Konfiguration oder ein unerreichbares Paperless. | Er ist gescheitert oder wurde unterbrochen. | Er ist gescheitert, oder es starten keine Läufe mehr. | Er ist gescheitert. |
| 3 | Ein anderer Lauf ist aktiv. | — | — | Ein Lauf ist aktiv. |

Der erste Import eines großen Archivs in einem Zug: Ein Lauf ohne Grenze kann Stunden dauern. Nextcloud lässt die Sperre eines Laufs nach einer Stunde verfallen (`filelocking.ttl` in `config.php`), aber der Lauf gibt jede Minute ein Lebenszeichen, das geplante Läufe und die von *Jetzt synchronisieren* davon abhält, neben ihm zu starten.

```sh
occ paperless_sync:run --dry-run --unlimited   # wie viele Änderungen fällig sind
occ paperless_sync:run --unlimited             # alle machen
```

Wie ein Lauf von Hand startet, auf der Seite und auf der Kommandozeile:

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/diagrams/how-a-run-by-hand-starts.de.dark.svg">
  <img src="images/diagrams/how-a-run-by-hand-starts.de.svg" alt="Wie ein Lauf von Hand startet: Testlauf starten auf der Einstellungsseite läuft in der Anfrage, ändert nichts, macht höchstens einen Batch an Änderungen und antwortet mit seinem Bericht. Jetzt synchronisieren reiht einen Hintergrundjob ein und antwortet sofort; die Hintergrundjobs von Nextcloud führen ihn aus, innerhalb von fünf Minuten mit dem System-Cron oder sofort mit einem Worker für den Job, so wie sie den geplanten Job ausführen. occ paperless_sync:run läuft in der Shell, so lange es dauert, und gibt seinen Bericht mit einem Exit-Code aus. Jeder Lauf nimmt dieselbe Sperre und schreibt den Status, dem die Einstellungsseite folgt.">
</picture>

## FAQ und Fehlerbehebung

Die [FAQ](faq.de.md) beantworten die häufigen Fragen, etwa was mit einer Bearbeitung einer gespiegelten Datei geschieht, wohin gelöschte Dateien gehen und wie lange die erste Synchronisation dauert. Die [Fehlerbehebung](troubleshooting.de.md) führt von einer Fehlermeldung, einem Lauf, der scheitert, oder einer Datei, die fehlt, zu ihrer Ursache und ihrer Lösung.

--8<-- "README.de.md:help"
