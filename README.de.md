<!-- MkDocs nests a list within a list only from four spaces on. -->
<!-- markdownlint-configure-file { "MD007": { "indent": 4 } } -->
<!-- The German README, the twin of README.md: the same headings, snippets and diagrams, in
German, which scripts/check-project.sh compares with those of README.md. The badges read
appinfo/info.xml on main, as in README.md. An anchor such as <a id="requirements"></a>
above a heading lets an English page of the German website link to it. -->
<div align="center">

<img src="img/app.svg" alt="" width="72" height="72">

# Paperless Sync

**Dein Paperless-ngx-Archiv als stets aktueller Ordnerbaum in Nextcloud Dateien – dazu ein Eingang von Nextcloud zu Paperless.**

[![Die Version von Paperless Sync im Nextcloud App Store](https://img.shields.io/badge/dynamic/xml?url=https%3A%2F%2Fraw.githubusercontent.com%2FDennis-Otto%2Fpaperless-sync%2Fmain%2Fappinfo%2Finfo.xml&query=%2Finfo%2Fversion&prefix=v&label=App%20Store&logo=nextcloud&logoColor=white&color=0082c9)](https://apps.nextcloud.com/apps/paperless_sync)
[![Die Versionen von Nextcloud, die Paperless Sync unterstützt](https://img.shields.io/badge/dynamic/xml?url=https%3A%2F%2Fraw.githubusercontent.com%2FDennis-Otto%2Fpaperless-sync%2Fmain%2Fappinfo%2Finfo.xml&query=concat%28%2F%2Fdependencies%2Fnextcloud%2F%40min-version%2C%27%E2%80%93%27%2C%2F%2Fdependencies%2Fnextcloud%2F%40max-version%29&label=Nextcloud&logo=nextcloud&logoColor=white&color=0082c9)](#voraussetzungen)
[![Lizenz: AGPL-3.0-or-later](https://img.shields.io/badge/license-AGPL--3.0--or--later-blue)](LICENSE)
[![Dokumentation](https://img.shields.io/badge/docs-website-526cfe?logo=materialformkdocs&logoColor=white)](https://dennis-otto.github.io/paperless-sync/de/)
[![Issues: Triage durch den Issue-Assistenten](https://img.shields.io/badge/issues-triaged%20by%20issue%20assistant-blue)](https://dennis-otto.github.io/issue-assistant/)

[**Im App Store holen**](https://apps.nextcloud.com/apps/paperless_sync) · [Ausprobieren](#ausprobieren) · [Voraussetzungen](#voraussetzungen) · [Schnellstart](#schnellstart) · [Dokumentation](https://dennis-otto.github.io/paperless-sync/de/) · [FAQ](https://dennis-otto.github.io/paperless-sync/de/faq.html) · [Fehlerbehebung](https://dennis-otto.github.io/paperless-sync/de/troubleshooting.html) · [Hilfe](#hilfe-und-feedback) · [Änderungen](CHANGELOG.md) · [English](README.md)

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/images/de/archive-dark.gif">
  <img alt="Das Archiv in Nextcloud Dateien: von den Ordnern der Korrespondenten über einen Korrespondenten, einen Dokumenttyp und ein Jahr zu einem Dokument von Paperless, das sich im Viewer von Nextcloud öffnet" src="docs/images/de/archive.gif">
</picture>

</div>

Paperless Sync ist eine Nextcloud-App. Sie kopiert die fertigen Dokumente von Paperless-ngx in Ordner in Nextcloud Dateien und hält diese Kopien aktuell. Auch neue Dateien können zu Paperless gehen: Jede Datei, die du in Nextcloud in einen Eingangsordner legst, wird dort ein neues Dokument. Eine Synchronisation in beide Richtungen ist das nicht: Paperless bleibt die Quelle, und keine Änderung an einer Kopie geht zurück.

**Was du bekommst:**

- **Ein Archiv in Dateien:** Jedes Dokument ist eine Datei, in Ordnern nach Korrespondent, Dokumenttyp und Jahr oder nach deiner eigenen Vorlage.
- **Immer aktuell:** Ein neuer Titel in Paperless benennt die Datei um, und ein neuer Korrespondent verschiebt sie. Ihre Freigaben, Kommentare und Versionen bleiben bei ihr.
- **Einen Eingang:** Eine Datei, die du in den Ordner `Eingang` legst, auch ein Scan vom Handy, wird zu einem Dokument in Paperless.
- **Für einen oder für alle:** ein Archiv, das du teilst, oder ein Archiv für jeden Benutzer mit seinen eigenen Dokumenten.

**Was sie nie tut:**

<!-- --8<-- [start:never] -->

- **Sie rührt deine Dokumente in Paperless nie an.** Sie liest sie und fügt neue aus dem Eingang hinzu. Sie bearbeitet, verschiebt und löscht keines.
- **Sie schickt nie eine Änderung zurück.** Was du in Nextcloud bearbeitest, umbenennst oder löschst, bleibt in Nextcloud.
- **Sie löscht eine Kopie nie von selbst, weil ihr Dokument weg ist.** Die Kopie wandert in den Ordner `_Gelöscht` und bleibt dort, außer du schaltest das endgültige Löschen ein.
- **Sie verlangt nie ein Nextcloud-Passwort,** einen zusätzlichen Container oder die Festplatte von Paperless. Sie läuft in Nextcloud und liest Paperless über das Netzwerk.

<!-- --8<-- [end:never] -->

**Passt sie zu dir?** Du brauchst ein Nextcloud <span data-app="nextcloud">33–35</span>, das du administrierst, mit seinem System-Cron, und Paperless-ngx 2.16 oder neuer unter einer Adresse, die der Nextcloud-Server erreicht. Die Kopien belegen ihren Platz in Nextcloud ein zweites Mal. [Die Voraussetzungen](#voraussetzungen) haben die Einzelheiten, und [der Vergleich](https://dennis-otto.github.io/paperless-sync/de/alternatives.html) zeigt, wann ein Mount, ein WebDAV-Container oder ein Skript besser zu dir passt.

**Wie fängst du an?** [Probiere die Demo aus](#ausprobieren), mit einem Befehl von Docker, oder folge dem [Schnellstart](#schnellstart) in fünf Schritten. Ein Testlauf zeigt jede Änderung, bevor etwas geschrieben wird.

**Weiterlesen:**

- [Anleitung](https://dennis-otto.github.io/paperless-sync/de/guide.html): jede Einstellung, mit Bildern
- [Das Archiv nutzen](https://dennis-otto.github.io/paperless-sync/de/use.html): für alle, die Dokumente lesen, scannen und senden
- [FAQ](https://dennis-otto.github.io/paperless-sync/de/faq.html) und [Fehlerbehebung](https://dennis-otto.github.io/paperless-sync/de/troubleshooting.html), von einer Fehlermeldung zu ihrer Lösung
- [Der Vergleich](https://dennis-otto.github.io/paperless-sync/de/alternatives.html), mit Anleitungen für den Umstieg von einem Mount oder vom WebDAV-Container
- Wie sie gebaut ist, auf Englisch: [Architektur](docs/architecture.md), [Sicherheitsdesign](docs/security.md), [Automatisierung](docs/automation.md), [Entscheidungen](docs/decisions/README.md) und [Roadmap](docs/roadmap.md)

<sub>💛 Wenn Paperless Sync dir hilft, [bewerte es im App Store](https://apps.nextcloud.com/apps/paperless_sync), damit andere es finden, oder [unterstütze seine Entwicklung](https://github.com/sponsors/Dennis-Otto).</sub>

<!-- --8<-- [start:how-it-works] -->

## So funktioniert es

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/images/diagrams/how-paperless-sync-moves-documents.de.dark.svg">
  <img src="docs/images/diagrams/how-paperless-sync-moves-documents.de.svg" alt="Wie Paperless Sync Dokumente bewegt: Paperless Sync liest die fertigen Dokumente und den Papierkorb von Paperless-ngx über seine REST-API. Es schreibt, benennt und verschiebt ihre Dateien im Ordner Archiv von Nextcloud, nach Korrespondent, Typ und Jahr, und spiegelt den Papierkorb nach Archiv/_Gelöscht. In der Gegenrichtung holt es die Dateien des Ordners Eingang ab und lädt sie als neue Dokumente zu Paperless-ngx hoch; ein fehlgeschlagener Import kommt in den Ordner Fehler. Paperless-ngx ist grün, die Ordner von Nextcloud sind blau.">
</picture>

Alle paar Minuten, im Intervall, das du einstellst, startet Nextcloud einen Lauf der App:

- **Von Paperless zu Nextcloud:** Der Lauf liest die fertigen Dokumente und schreibt jedes in das Archiv, in den Dateien eines Nextcloud-Benutzers, des *Zielbenutzers*. Der Pfad kommt aus einer Vorlage und den Metadaten des Dokuments. Andere sehen das Archiv, sobald der Zielbenutzer es mit ihnen teilt.
- **Wenn sich etwas ändert:** Neue Metadaten verschieben die Datei, und ein Dokument im Papierkorb von Paperless verschiebt seine Kopie nach `_Gelöscht`.
- **Von Nextcloud zu Paperless:** Eine Datei in `Eingang` geht als neues Dokument zu Paperless.

<!-- --8<-- [end:how-it-works] -->
<!-- --8<-- [start:requirements] -->

<a id="requirements"></a>

## Voraussetzungen

<!-- On the website, the hook in .github/mkdocs_project.py writes the versions of appinfo/info.xml into the fields. -->

- **Nextcloud <span data-app="nextcloud">33–35</span>**, mit dem System-Cron für seine Hintergrundjobs, wie Nextcloud es empfiehlt: *Administrationseinstellungen → Grundeinstellungen → Hintergrundaufgaben → Cron*. Jeder Lauf der App ist einer dieser Jobs. Nextcloud hält die Tabellen der App in SQLite, MySQL oder MariaDB oder PostgreSQL; Oracle kann sie nicht aufnehmen, da es einen leeren Text als fehlenden Wert speichert.
- **PHP <span data-app="php">8.2+</span>** auf dem Nextcloud-Server.
- **Paperless-ngx 2.16 oder neuer, 3.x eingeschlossen**, unter einer Adresse, die der Nextcloud-Server über HTTP oder HTTPS erreicht.
    - Für eine Adresse deines lokalen Netzwerks, etwa `http://paperless:8000` in Docker oder `http://192.168.1.20:8000`, schalte die Einstellung [Paperless läuft in meinem lokalen Netzwerk](https://dennis-otto.github.io/paperless-sync/de/guide.html#paperless-im-lokalen-netzwerk) ein.
    - Paperless-ngx 3.5 und neuer antwortet nur unter den Hostnamen von `PAPERLESS_ALLOWED_HOSTS`, sobald `PAPERLESS_URL` gesetzt ist. Ergänze den Hostnamen der Adresse, die die App verwendet, etwa `paperless`, wie es [Meldungen und ihre Lösungen](https://dennis-otto.github.io/paperless-sync/de/troubleshooting.html#messages-and-their-fixes) sagt.
    - Die App verlangt Version 9 der Paperless-API, die alle diese Versionen bereitstellen, damit ein Update von Paperless die Antworten, die sie liest, nicht verändern kann.
- **Ein Paperless-Konto für die App**, mit einem API-Token, das kein Superuser ist. Die Einstellungen [legen es für dich an](https://dennis-otto.github.io/paperless-sync/de/guide.html#das-konto-der-app), mit nur den Berechtigungen, die es braucht. [Paperless-Verbindung](https://dennis-otto.github.io/paperless-sync/de/guide.html#paperless-verbindung) listet sie auf, und **Verbindung testen** prüft sie.
- **Platz in den Dateien des Zielbenutzers**, des Nextcloud-Benutzers, dem das Archiv gehört: Das Archiv zählt zum Kontingent dieses Benutzers.

| Getestet mit | Versionen | Wie |
| --- | --- | --- |
| Nextcloud | <span data-app="nextcloud">33–35</span>, jeweils das aktuelle Release | die End-to-End-Tests in Docker, jede Nacht und bei jeder Änderung der App, auf SQLite, PostgreSQL, MariaDB und S3-Objektspeicher, und das Update vom letzten Release auf PostgreSQL und MariaDB |
| Paperless-ngx | 2.20, das letzte Release von 2.x, und das aktuelle Release von 3.x | die [Vertragstests](https://github.com/Dennis-Otto/paperless-sync/blob/main/tests/e2e/README.md#contract-tests-against-a-real-paperless-ngx) gegen ein echtes Paperless in Docker, jede Woche und bei jeder Änderung daran, wie die App mit Paperless spricht |

<!-- --8<-- [end:requirements] -->
## Ausprobieren

<!-- --8<-- [start:try-it] -->

Sieh die App in wenigen Minuten bei der Arbeit, ohne eigenes Nextcloud und ohne eigenes Paperless-ngx. Mit Docker unter Linux oder mit Docker Desktop unter Windows oder macOS:

```sh
git clone https://github.com/Dennis-Otto/paperless-sync.git
cd paperless-sync
docker compose -f demo/compose.yaml up
```

Das startet Nextcloud und Paperless-ngx allein auf deinem Rechner, füllt Paperless mit einem erfundenen Archiv eines Haushalts, installiert die App aus dem App Store und verbindet sie, zuerst mit einem Testlauf und dann mit dem ersten Lauf. Danach nennt der Befehl die Adresse des Archivs und das Passwort, das er erzeugt hat und das in `demo/.env` bleibt. `docker compose -f demo/compose.yaml down --volumes` entfernt alles wieder.

<!-- --8<-- [end:try-it] -->

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/images/de/try-it-dark.gif">
  <img alt="Ein Terminal führt docker compose -f demo/compose.yaml up aus: Paperless-ngx und Nextcloud starten, die Einrichtung füllt Paperless mit erfundenen Dokumenten, verbindet die App, startet einen Testlauf und den ersten Lauf und nennt die Adressen der Demo. Dann zeigt Nextcloud Dateien das Archiv, von den Ordnern der Korrespondenten über einen Korrespondenten und einen Dokumenttyp bis zu einem Jahr" src="docs/images/de/try-it.gif">
</picture>

[Die README der Demo](demo/README.md) sagt auf Englisch, was du darin ausprobieren kannst.

<!-- --8<-- [start:quick-start-section] -->

## Schnellstart

<!-- --8<-- [start:quick-start] -->

1. Installiere **Paperless Sync** aus dem [Nextcloud App Store](https://apps.nextcloud.com/apps/paperless_sync) unter *Apps* oder mit `occ app:install paperless_sync`. Der System-Cron von Nextcloud muss laufen.
2. Öffne in Nextcloud **Administrationseinstellungen → Paperless Sync**.
    - Gib die Paperless-Adresse ein. Für eine in deinem Netzwerk, etwa `http://paperless:8000`, schalte **Paperless läuft in meinem lokalen Netzwerk** ein.
    - Wähle den Nextcloud-Benutzer, der das Archiv bekommt, und schalte die Module ein, die du möchtest, etwa den Eingang.
    - Lass die Synchronisation noch aus.
3. Öffne **Ein Konto für die App in Paperless anlegen**, gib das API-Token eines Paperless-Superusers ein, aus *Mein Profil* in seinem Menü, und klicke auf **Konto anlegen und speichern**.
    - Die App legt den Benutzer `nextcloud-sync` mit nur den Berechtigungen an, die er braucht, behält das Token dieses Benutzers, nie deines, und zeigt die Verbindungs-Checkliste.
    - Um dein Token aus Nextcloud herauszuhalten, lege das Konto von Hand an, wie *Das Konto der App* unter *Konfiguration* beschreibt. Gib sein Token in **Paperless-API-Token** ein und klicke auf **Verbindung testen**.
    - Wenn du möchtest, mach das Konto zum Eigentümer der Dokumente: Dann erreicht eine Löschung in Paperless das Archiv mit dem nächsten Lauf statt einige Läufe später.
4. Klicke auf **Testlauf starten** und lies den Bericht. Er listet auf, was ein Lauf ändern würde, und ändert nichts.
5. Schalte **Geplante Synchronisation aktivieren** ein und speichere. Mit den nächsten Läufen erscheinen die Dokumente in `Dokumente/Paperless/Archiv` dieses Benutzers, auf einem Nextcloud mit der Standardsprache Deutsch; sonst in `Documents/Paperless/Archive`.

<!-- --8<-- [end:quick-start] -->

<a id="getting-started-in-the-settings"></a>

### Erste Schritte in den Einstellungen

Bis der erste Lauf erfolgreich war, öffnen sich die Einstellungen mit **Erste Schritte**, den Schritten des Schnellstarts in ihrer sicheren Reihenfolge:

1. Mit Paperless verbinden, bis keine Zeile der Verbindungs-Checkliste fehlschlägt.
2. Wählen, wer die Dokumente erhält.
3. Einen Testlauf machen.
4. Die geplante Synchronisation einschalten.
5. Auf den ersten Lauf warten. Nach einem Testlauf schätzt dieser Schritt, wie lange die erste Synchronisation dauert, wie es die [FAQ](https://dennis-otto.github.io/paperless-sync/de/faq.html#wie-lange-dauert-die-erste-synchronisation) erklärt.

Jeder Schritt sagt, ob er *Erledigt*, *Als Nächstes* oder *Offen* ist, nach dem, was Nextcloud speichert, und sein Knopf führt an seine Stelle auf der Seite. Ein Screenreader hört, wenn ein Schritt erledigt ist und welcher als Nächstes kommt. Sobald der erste Lauf erfolgreich war, blendet sich die Liste aus, und **Erste Schritte zeigen** oben in den Einstellungen holt sie zurück.

Solange den Einstellungen die Adresse von Paperless, sein Token oder der Zielbenutzer fehlt, sagt *Administration → Übersicht*, dass Paperless Sync installiert, aber noch nicht eingerichtet ist, mit einem Link zu seinen Einstellungen.

<!-- Das Bild kommt aus tests/e2e/screenshots.mjs, auf einer neuen Installation, deren Verbindung gespeichert ist. -->
<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/images/de/settings-getting-started-dark.png">
  <img alt="Erste Schritte oben in den Einstellungen von Paperless Sync: Mit Paperless verbinden und Wählen, wer die Dokumente erhält, sind erledigt, mit einem Haken, Einen Testlauf machen ist als Nächstes dran und hervorgehoben, Die geplante Synchronisation einschalten und Auf den ersten Lauf warten sind noch offen, und jeder Schritt hat einen Knopf, der an seine Stelle auf der Seite führt" src="docs/images/de/settings-getting-started-light.png">
</picture>
<!-- --8<-- [end:quick-start-section] -->
<!-- --8<-- [start:features] -->

## Funktionen

### Archiv

- Ein Ordnerbaum in den Dateien des eingestellten Nextcloud-Benutzers, oder [jedes Benutzers, mit den Dokumenten, die ihm in Paperless gehören](https://dennis-otto.github.io/paperless-sync/de/guide.html#eigentum-je-benutzer) und, wenn du es wählst, [denen, die Paperless mit ihm teilt](https://dennis-otto.github.io/paperless-sync/de/guide.html#dokumente-die-paperless-teilt), nach Korrespondent, Dokumenttyp und Jahr, aus einer [Pfadvorlage](https://dennis-otto.github.io/paperless-sync/de/guide.html#variablen-der-pfadvorlage), die du ändern kannst, mit Basis-, Archiv-, Eingangs-, Fehler- und Gelöscht-Ordnern deiner Wahl
- [Tags, die ein Benutzer sehen darf](https://dennis-otto.github.io/paperless-sync/de/guide.html#tags-die-ein-benutzer-sehen-darf): Der Administrator gibt einigen Benutzern nur die Dokumente mit ihren Tags von Paperless, in einem eigenen Archiv, auch wenn der Zielbenutzer jedes Dokument erhält, und Paperless Unified Search zeigt ihnen dasselbe
- Variablen mit den Namen, die Paperless-ngx für seine eigenen Dateinamen verwendet, etwa die Archivseriennummer, der Eigentümer, die Tags, der Name des Monats und Zusatzfelder, und eine Vorschau unter der Vorlage, die schon beim Tippen zeigt, wohin die neuesten Dokumente kommen, bevor du speicherst
- Auf Wunsch kommt jedes Dokument [dorthin, wo sein Speicherpfad es in Paperless ablegt](https://dennis-otto.github.io/paperless-sync/de/guide.html#speicherpfade-von-paperless), also sind die Ordner deiner Speicherpfade auch die des Archivs
- Das Archiv-PDF jedes Dokuments oder seine Originaldatei
- Umbenennen und Verschieben, wenn sich die Metadaten in Paperless ändern, ohne leere Ordner zurückzulassen
- Jede Kopie bleibt in Nextcloud dieselbe Datei: Ein neuer Inhalt ihres Dokuments, etwa eine neue Archivversion, aktualisiert sie an Ort und Stelle, sodass ihre Freigaben, öffentlichen Links, Kommentare, Tags, Favoriten und Versionen bei ihr bleiben
- Dokumente im Posteingang von Paperless warten, bis sie fertig sind, und ein Dokument, das einen ausgeschlossenen Tag oder wieder den Posteingangs-Tag bekommt, bleibt draußen, seine Kopie wird entfernt; oder das Archiv [spiegelt nur die Dokumente mit den Tags, die du wählst](https://dennis-otto.github.io/paperless-sync/de/guide.html#welche-dokumente-das-archiv-spiegelt), etwa `Nextcloud`, oder [die einer gespeicherten Ansicht von Paperless](https://dennis-otto.github.io/paperless-sync/de/guide.html#eine-gespeicherte-ansicht-spiegeln)
- Eine feste Markierung wie `[P123]` in jedem Dateinamen, die [Paperless Unified Search](https://github.com/Dennis-Otto/paperless-unified-search) versteht
- Auf Wunsch [Metadaten neben dem Archiv](https://dennis-otto.github.io/paperless-sync/de/guide.html#metadaten-neben-dem-archiv): eine JSON-Datei für jedes Dokument mit seinen Tags, Notizen, Zusatzfeldern und Daten, und ein Verzeichnis des ganzen Archivs als CSV, sodass sich das Archiv auch ohne Paperless selbst beschreibt
- Auf Wunsch die [Tags von Paperless als Tags von Nextcloud](https://dennis-otto.github.io/paperless-sync/de/guide.html#tags-in-nextcloud) an den Kopien, die jeder Änderung in Paperless folgen, sodass Dateien das Archiv nach ihnen filtert und durchsucht; die Tags, die Leute in Nextcloud anlegen, bleiben ihre

### Eingang

- Dateien in einem Eingangsordner von Nextcloud, auf Wunsch auch in seinen Unterordnern, gehen als neue Dokumente zu Paperless
- Jede Datei kann ihre Tags mitbringen: einen für jeden ihrer Unterordner, wie es der Consume-Ordner von Paperless mit `PAPERLESS_CONSUMER_SUBDIRS_AS_TAGS` tut, und Tags für jeden Import; die App legt die Tags an, die Paperless fehlen, wenn du sie lässt. Ein Unterordner wie `Dokumenttyp=Rechnung` setzt stattdessen den Dokumenttyp oder den Korrespondenten
- Die Dokumente gehören in Paperless dem Konto der App oder [niemandem](https://dennis-otto.github.io/paperless-sync/de/guide.html#eigentümer-importierter-dokumente), sodass jeder dort, der Dokumente ansehen darf, sie sieht
- Die App verfolgt die Paperless-Aufgabe jeder Datei: Nach einem Erfolg entfernt sie die Datei oder behält sie, wie du wählst; nach einem Fehler verschiebt sie die Datei in den Fehlerordner, neben den Grund
- Kann Paperless eine Datei gerade nicht annehmen, wartet das Hochladen und versucht es erneut, nach 15 Minuten bis zu einem Tag

### Dateien

- [An Paperless senden](https://dennis-otto.github.io/paperless-sync/de/guide.html#aus-dateien-senden) im Menü einer Datei oder eines Ordners in Dateien: Die Mitglieder einer Gruppe, die du wählst, standardmäßig die Administratoren, senden sie mit den Tags des Eingangs, sie bleibt, wo sie ist, und eine Benachrichtigung sagt ihnen, sobald Paperless sie hat, mit einem Link zum neuen Dokument
- [Regeln von Flow](https://dennis-otto.github.io/paperless-sync/de/guide.html#durch-eine-regel-von-flow-senden), die Dateien von selbst senden, etwa jedes PDF, das ein Mitglied einer Gruppe hochlädt, mit eigenen Tags; nur die Administratoren legen sie an
- *In Paperless öffnen* im Menü jeder Kopie des Archivs öffnet ihr Dokument in Paperless
- [Ein Hinweis über der Liste](https://dennis-otto.github.io/paperless-sync/de/use.html#was-bearbeiten-umbenennen-und-löschen-bewirken) sagt, was ein Ordner der App tut: dass das Archiv ein Spiegel ist, wann der Eingang seine Dateien sendet und wo die Gründe fehlgeschlagener Importe stehen; auch für alle, die den Ordner über eine Freigabe erreichen
- Eine Datei, deren Inhalt Paperless schon hat, wird nicht noch einmal hochgeladen, Paperless-ngx 3.x legt also kein Duplikat an; der Absender erfährt das Dokument, das ihn hat, und ein Dokument, das nur über seine MD5 gefunden wird, wie bei Paperless-ngx 2.x, zählt nur, wenn sein Original die SHA-256 der Datei hat

### Sicherheit

- Die Synchronisation bleibt aus, bis du sie einschaltest, und ein Testlauf listet jede Änderung auf, die ein Lauf machen würde, ohne sie zu machen: Er nimmt den Plan eines Laufs, Änderung für Änderung, in derselben Batchgröße
- Der Papierkorb von Paperless wird in einen eigenen Ordner gespiegelt; endgültiges Löschen ist standardmäßig aus und wartet, wenn es an ist, auf die eingestellte Zahl vollständiger Scans von Paperless in Folge
- Eine Konfliktregel für eine Datei im Weg: ersetzen, oder überspringen und den Konflikt melden; die eigenen Kopien der App sind nie im Weg
- Keine WebDAV-Zugangsdaten und kein Passwort eines Nextcloud-Benutzers: Die App schreibt über die Dateisystem-API von Nextcloud
- Das API-Token von Paperless bleibt im Anmeldedaten-Speicher von Nextcloud, erreicht nie den Browser und geht nur an die Adresse, mit der es gespeichert wurde
- Ein Paperless in deinem lokalen Netzwerk, etwa `http://paperless:8000`, ohne den Schutz von Nextcloud gegen Server-Side Request Forgery für den ganzen Server abzuschalten, mit [seiner Adresse im Browser](https://dennis-otto.github.io/paperless-sync/de/guide.html#the-address-of-paperless-in-the-browser) für die Links zu Paperless

### Betrieb

- Der Cron von Nextcloud führt die Synchronisation im Intervall aus, das du einstellst, und die Batchgröße begrenzt die Änderungen eines Laufs
- [Änderungen in Sekunden](https://dennis-otto.github.io/paperless-sync/de/guide.html#änderungen-in-sekunden): Ein Arbeitsablauf von Paperless ruft den Webhook der App auf, wenn er ein Dokument hinzufügt oder ändert, und seine Kopie ändert sich sofort, ohne einen Container neben Paperless, seinen Medienordner oder ein Passwort von Nextcloud
- Läufe auf Abruf und Testläufe aus den Einstellungen, jeder mit einem Bericht seiner Änderungen und Fehler in der Sprache des Administrators, Fehler zuerst, mit einem Filter für jede Art von Änderung, Links zu den Dateien und einem Knopf, der ihn für einen Fehlerbericht kopiert, und mit dem Status des letzten Laufs; ein Testlauf probiert Änderungen der Einstellungen aus, bevor du sie speicherst, und ein Lauf auf Abruf läuft als Hintergrundjob, sodass kein Proxy ihn abschneidet
- [Die Einstellungen an eine Gruppe delegieren](https://dennis-otto.github.io/paperless-sync/de/guide.html#die-einstellungen-delegieren), für die Person, die Paperless betreibt, aber kein Administrator von Nextcloud ist
- [Auswahlfelder in den Einstellungen](https://dennis-otto.github.io/paperless-sync/de/guide.html#zielbenutzer-und-tags) bieten die Benutzer von Nextcloud für den Zielbenutzer und die Tags von Paperless für die ausgeschlossenen Tags, die Tags zum Spiegeln und die Tags jedes Imports an und markieren einen Benutzer oder einen Tag, den es nicht gibt, sodass sich ein Tippfehler vor dem ersten Lauf zeigt
- Der [Aktivitätenstrom](https://dennis-otto.github.io/paperless-sync/de/guide.html#aktivität) des Zielbenutzers erzählt, was jeder Lauf geändert hat, mit Links zu seinen Dateien, und jeden Import, mit einem Link zum neuen Dokument in Paperless
- Auf Englisch, Deutsch mit Du und mit Sie, Französisch, Spanisch, Niederländisch, vereinfachtem und traditionellem Chinesisch: Die Einstellungen, ihre Meldungen, der Aktivitätenstrom, die Benachrichtigungen und die Ordner, die eine neue Installation vorschlägt, folgen der Sprache von Nextcloud, die Links *Hilfe* öffnen die Anleitung auf Englisch oder Deutsch, und die Zeiten folgen dem Gebietsschema deiner persönlichen Einstellungen
- [Benachrichtigungen, Einrichtungsprüfungen, eine Zustandsprüfung und eine Status-API](https://dennis-otto.github.io/paperless-sync/de/guide.html#benachrichtigungen) sagen den Administratoren, wenn die Spiegelung immer wieder scheitert oder stehen geblieben ist, auch in Uptime Kuma oder Home Assistant, mit einem Token für die Überwachung, das sonst nichts öffnet
- [`occ`-Befehle](https://dennis-otto.github.io/paperless-sync/de/guide.html#kommandozeile) für Skripte, Cron-Jobs und Überwachung: ein Lauf oder ein Testlauf mit eigener oder ohne Batchgröße, der Status und neu geschriebene Kopien, mit JSON-Ausgabe und Exit-Codes
- Barrierefrei: Die Einstellungen, die Aktionen in Dateien und das Formular der Regel in Flow werden mit axe-core gegen WCAG 2.1 AA geprüft, ohne ernsten oder kritischen Befund, im hellen und im dunklen Design, am Computer und auf einem Telefon mit 320 Pixeln Breite, auf dem die Einstellungen und das Formular ohne seitliches Scrollen passen, und die Einstellungen lassen sich allein mit der Tastatur bedienen, mit einem sichtbaren Fokus, den die Leiste der Knöpfe nie verdeckt; die End-to-End-Tests prüfen das bei jeder Änderung der App
- Signierte Releases: dasselbe Paket im Nextcloud App Store und auf GitHub, mit einer SBOM und signierter Build-Provenienz

<!-- --8<-- [end:features] -->

## Screenshots

Nach dem Schnellstart: Ein Testlauf listet jede Datei auf, die ein Lauf schreiben, verschieben oder löschen würde, ohne etwas zu ändern, und *Jetzt synchronisieren* macht die Änderungen. Die Bilder zeigen Nextcloud auf Deutsch, mit den Dokumenten eines erfundenen Haushalts in Paperless, deren Namen englisch sind.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/images/de/dry-run-dark.gif">
  <img alt="Die Einstellungen von Paperless Sync: Testlauf starten listet die Dokumente auf, die ein Lauf exportieren würde, dann exportiert Jetzt synchronisieren sie, und der Status wechselt zu abgeschlossen" src="docs/images/de/dry-run.gif">
</picture>

Ein paar Tage später zeigt ein Testlauf jede Art von Änderung auf einmal: neue Dokumente, einen neuen Titel, ein Dokument im Papierkorb von Paperless, eines mit einem ausgeschlossenen Tag und einen abgeschlossenen Import aus dem Eingang.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/images/de/report-dark.png">
  <img alt="Der Bericht eines Testlaufs unter der Überschrift Testlauf – nichts wurde geändert, mit dem Knopf Bericht kopieren: die Zahlen der Änderungen, die nicht 0 sind, die unveränderten Dokumente in einem Satz, ein Filter für jede Art von Änderung und eine Liste mit einem farbigen Abzeichen, dem Dokument und der Datei jeder Änderung" src="docs/images/de/report-light.png">
</picture>

Das Archiv in Dateien, ein Ordner je Korrespondent, Dokumenttyp und Jahr, mit der ID jedes Dokuments im Namen:

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/images/de/archive-dark.png">
  <img alt="Nextcloud Dateien mit dem Ordnerbaum des Archivs, geöffnet bis City Utilities, Invoice, 2026, mit zwei Stromrechnungen, benannt nach Datum, Titel und Paperless-ID, mit ihren Tags von Paperless, Electricity und Paid, als Tags von Nextcloud" src="docs/images/de/archive-light.png">
</picture>

Die Einstellungen der App in den Administrationseinstellungen von Nextcloud:

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/images/de/settings-dark.png">
  <img alt="Die Einstellungen von Paperless Sync nach der ersten Synchronisation: der Status Abgeschlossen mit einem Haken und den Zeiten der Läufe, der Bericht des letzten Laufs und Ein Dokument nachschlagen, darunter die Gruppen der Einstellungen, jede zugeklappt, mit ihrem Titel und dem, worauf sie eingestellt ist" src="docs/images/de/settings-light.png">
</picture>

Drei weitere Animationen zeigen die App in Dateien bei der Arbeit: [den Eingang](https://dennis-otto.github.io/paperless-sync/de/guide.html#nextcloud-inbox), [ein Dokument, das in einen anderen Ordner wandert](https://dennis-otto.github.io/paperless-sync/de/guide.html#verwendung), und [den Papierkorb](https://dennis-otto.github.io/paperless-sync/de/guide.html#deletion-safety).

Die [Anleitung](https://dennis-otto.github.io/paperless-sync/de/guide.html#die-einstellungen-abschnitt-für-abschnitt) zeigt jeden Abschnitt der Einstellungen.

## Das Archiv nutzen

Wer Dokumente liest oder sendet, braucht nur Nextcloud, im Web, am Computer und auf dem Handy, und kein Konto von Paperless. [Das Archiv nutzen](https://dennis-otto.github.io/paperless-sync/de/use.html) ist die Seite dafür. Sie zeigt, wie du

- ein Dokument nach seinem Ordner, seinem Namen, seinem Text oder seinen Tags findest,
- mit dem Handy oder von einem Scanner im Netzwerk direkt in den Eingang scannst,
- das Archiv auf dem Computer und dem Handy offline hältst,
- es mit der Familie nur zum Lesen teilst, oder als Link mit Ablaufdatum mit einer Steuerberatung.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/images/de/phone-menu-dark.png">
  <img alt="Nextcloud Dateien im Browser eines Handys mit dem geöffneten Menü der Kopie 2026-06-30 - Electricity bill June, das In Paperless öffnen unter den Aktionen von Dateien anbietet" src="docs/images/de/phone-menu-light.png">
</picture>

Dateien sagt selbst, was jeder Ordner der App tut, auch allen, die ihn über eine Freigabe erreichen:

- **Im Archiv** sagt ein Hinweis über der Liste, dass der Ordner ein Spiegel von Paperless ist, wann er zuletzt aktualisiert wurde und dass Änderungen dort Paperless nicht erreichen.
- **Im Eingang** sagt er, wann seine Dateien an Paperless gehen.
- **Im Ordner der fehlgeschlagenen Importe** sagt er, dass der Grund jedes Fehlers in der `.error.txt` neben der Datei steht.

Jede Person kann den Hinweis ausblenden, und *Was ist das für ein Ordner?* holt ihn zurück. Die Freigabe eines einzelnen Ordners unter dem Archiv zeigt keinen Hinweis, also gib den Ordner `Archiv` selbst frei ([Entscheidung 0034](docs/decisions/0034-a-note-in-files-says-what-a-folder-of-the-app-does.md)).

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/images/de/folder-note-dark.png">
  <img alt="Nextcloud Dateien im Ordner Archiv mit einem Hinweis über der Liste: Spiegel von Paperless, aktualisiert vor 5 Minuten. Änderungen hier erreichen Paperless nicht, und die nächsten Läufe können sie rückgängig machen. Bearbeite das Dokument in Paperless. Ein Link öffnet Paperless, Fehlt ein Dokument? sagt, warum eines nicht da ist, und ein Knopf blendet den Hinweis aus. Darunter die Ordner der Korrespondenten" src="docs/images/de/folder-note-light.png">
</picture>

## Konfiguration

Die Einstellungen sind eine Seite, **Administrationseinstellungen → Paperless Sync**. Der [Schnellstart](#schnellstart) braucht nur die Verbindung und den Zielbenutzer; alles andere hat eine Voreinstellung, die nichts überraschend ändert oder löscht, und ein Testlauf zeigt, was eine Einstellung täte, bevor du sie speicherst. Der Link *Hilfe* jedes Abschnitts der Seite führt zu seinem Teil der [Anleitung](https://dennis-otto.github.io/paperless-sync/de/guide.html), und diese Liste auch. Du willst:

- **wissen, wie das Archiv aussieht und was eine Änderung in Paperless mit einer Kopie macht:** <a id="verwendung"></a>[Verwendung](https://dennis-otto.github.io/paperless-sync/de/guide.html#verwendung)
- **Paperless verbinden, auch in deinem lokalen Netzwerk:** <a id="paperless-verbindung"></a><a id="paperless-connection"></a>[Paperless-Verbindung](https://dennis-otto.github.io/paperless-sync/de/guide.html#paperless-verbindung) · <a id="das-konto-der-app"></a><a id="the-account-of-the-app"></a>[Das Konto der App](https://dennis-otto.github.io/paperless-sync/de/guide.html#das-konto-der-app) · <a id="verbindungs-checkliste"></a>[Verbindungs-Checkliste](https://dennis-otto.github.io/paperless-sync/de/guide.html#verbindungs-checkliste) · <a id="paperless-im-lokalen-netzwerk"></a>[Paperless im lokalen Netzwerk](https://dennis-otto.github.io/paperless-sync/de/guide.html#paperless-im-lokalen-netzwerk) · <a id="die-paperless-adresse-im-browser"></a><a id="the-address-of-paperless-in-the-browser"></a>[Die Paperless-Adresse im Browser](https://dennis-otto.github.io/paperless-sync/de/guide.html#die-paperless-adresse-im-browser)
- **speichern, pausieren oder trennen oder die Seite einer Gruppe überlassen:** <a id="speichern-pausieren-und-trennen"></a>[Speichern, pausieren und trennen](https://dennis-otto.github.io/paperless-sync/de/guide.html#speichern-pausieren-und-trennen) · <a id="die-einstellungen-delegieren"></a><a id="delegating-the-settings"></a>[Die Einstellungen delegieren](https://dennis-otto.github.io/paperless-sync/de/guide.html#die-einstellungen-delegieren)
- **wählen, wer die Dokumente erhält: ein Benutzer, jeder Eigentümer oder alle mit einem Tag:** <a id="zielbenutzer-und-tags"></a>[Zielbenutzer und Tags](https://dennis-otto.github.io/paperless-sync/de/guide.html#zielbenutzer-und-tags) · <a id="eigentümer-der-ordner"></a>[Eigentümer der Ordner](https://dennis-otto.github.io/paperless-sync/de/guide.html#eigentümer-der-ordner) · <a id="eigentum-je-benutzer"></a><a id="per-user-ownership"></a>[Eigentum je Benutzer](https://dennis-otto.github.io/paperless-sync/de/guide.html#eigentum-je-benutzer) · <a id="uploads-bis-sie-ihren-eigentümer-haben"></a><a id="uploads-until-they-have-their-owner"></a>[Uploads, bis sie ihren Eigentümer haben](https://dennis-otto.github.io/paperless-sync/de/guide.html#uploads-bis-sie-ihren-eigentümer-haben) · <a id="dokumente-die-auf-ihren-eigentümer-warten"></a><a id="documents-that-wait-for-their-owner"></a>[Dokumente, die auf ihren Eigentümer warten](https://dennis-otto.github.io/paperless-sync/de/guide.html#dokumente-die-auf-ihren-eigentümer-warten) · <a id="dokumente-die-paperless-teilt"></a><a id="documents-that-paperless-shares"></a>[Dokumente, die Paperless teilt](https://dennis-otto.github.io/paperless-sync/de/guide.html#dokumente-die-paperless-teilt) · <a id="tags-die-ein-benutzer-sehen-darf"></a><a id="tags-that-a-user-may-see"></a>[Tags, die ein Benutzer sehen darf](https://dennis-otto.github.io/paperless-sync/de/guide.html#tags-die-ein-benutzer-sehen-darf)
- **die Ordner und die Dateinamen gestalten:** <a id="ordnernamen"></a><a id="folder-names"></a>[Ordnernamen](https://dennis-otto.github.io/paperless-sync/de/guide.html#ordnernamen) · <a id="variablen-der-pfadvorlage"></a><a id="path-template-variables"></a>[Variablen der Pfadvorlage](https://dennis-otto.github.io/paperless-sync/de/guide.html#variablen-der-pfadvorlage) · <a id="speicherpfade-von-paperless"></a><a id="storage-paths-of-paperless"></a>[Speicherpfade von Paperless](https://dennis-otto.github.io/paperless-sync/de/guide.html#speicherpfade-von-paperless) · <a id="dateikonflikt-regel"></a><a id="conflict-policy"></a>[Dateikonflikt-Regel](https://dennis-otto.github.io/paperless-sync/de/guide.html#dateikonflikt-regel)
- **Dokumente aus dem Archiv heraushalten oder nur einen Teil spiegeln:** <a id="welche-dokumente-das-archiv-spiegelt"></a><a id="which-documents-the-archive-mirrors"></a>[Welche Dokumente das Archiv spiegelt](https://dennis-otto.github.io/paperless-sync/de/guide.html#welche-dokumente-das-archiv-spiegelt) · <a id="eine-gespeicherte-ansicht-spiegeln"></a><a id="mirror-a-saved-view"></a>[Eine gespeicherte Ansicht spiegeln](https://dennis-otto.github.io/paperless-sync/de/guide.html#eine-gespeicherte-ansicht-spiegeln) · <a id="ein-tag-der-in-paperless-umbenannt-oder-gelöscht-wird"></a>[Ein Tag, der in Paperless umbenannt oder gelöscht wird](https://dennis-otto.github.io/paperless-sync/de/guide.html#ein-tag-der-in-paperless-umbenannt-oder-gelöscht-wird)
- **auch die Metadaten und die Tags von Paperless in Nextcloud haben:** <a id="metadaten-neben-dem-archiv"></a><a id="metadata-next-to-the-archive"></a>[Metadaten neben dem Archiv](https://dennis-otto.github.io/paperless-sync/de/guide.html#metadaten-neben-dem-archiv) · <a id="tags-in-nextcloud"></a>[Tags in Nextcloud](https://dennis-otto.github.io/paperless-sync/de/guide.html#tags-in-nextcloud)
- **Dateien an Paperless senden: aus einem Ordner, aus Dateien oder durch eine Regel:** <a id="nextcloud-eingang"></a><a id="nextcloud-inbox"></a>[Nextcloud-Eingang](https://dennis-otto.github.io/paperless-sync/de/guide.html#nextcloud-eingang) · <a id="tags-des-eingangs"></a><a id="tags-of-the-inbox"></a>[Tags des Eingangs](https://dennis-otto.github.io/paperless-sync/de/guide.html#tags-des-eingangs) · <a id="eigentümer-importierter-dokumente"></a><a id="owner-of-imported-documents"></a>[Eigentümer importierter Dokumente](https://dennis-otto.github.io/paperless-sync/de/guide.html#eigentümer-importierter-dokumente) · <a id="aus-dateien-senden"></a><a id="send-from-files"></a>[Aus Dateien senden](https://dennis-otto.github.io/paperless-sync/de/guide.html#aus-dateien-senden) · <a id="durch-eine-regel-von-flow-senden"></a><a id="send-by-a-rule-of-flow"></a>[Durch eine Regel von Flow senden](https://dennis-otto.github.io/paperless-sync/de/guide.html#durch-eine-regel-von-flow-senden)
- **festlegen, was ein Löschen in Paperless in Nextcloud bewirkt:** <a id="löschsicherheit"></a><a id="deletion-safety"></a>[Löschsicherheit](https://dennis-otto.github.io/paperless-sync/de/guide.html#löschsicherheit)
- **festlegen, wann Läufe starten und wie viel jeder tut:** <a id="hintergrundjobs"></a><a id="background-jobs"></a>[Hintergrundjobs](https://dennis-otto.github.io/paperless-sync/de/guide.html#hintergrundjobs) · <a id="batchgröße"></a>[Batchgröße](https://dennis-otto.github.io/paperless-sync/de/guide.html#batchgröße) · <a id="änderungen-in-sekunden"></a><a id="changes-within-seconds"></a>[Änderungen in Sekunden](https://dennis-otto.github.io/paperless-sync/de/guide.html#änderungen-in-sekunden)
- **sehen, was ein Lauf getan hat, ein Dokument finden oder von einem Fehler erfahren:** <a id="status-bericht-und-protokoll"></a>[Status, Bericht und Protokoll](https://dennis-otto.github.io/paperless-sync/de/guide.html#status-bericht-und-protokoll) · <a id="ein-dokument-nachschlagen"></a><a id="look-up-a-document"></a>[Ein Dokument nachschlagen](https://dennis-otto.github.io/paperless-sync/de/guide.html#ein-dokument-nachschlagen) · <a id="aktivität"></a>[Aktivität](https://dennis-otto.github.io/paperless-sync/de/guide.html#aktivität) · <a id="benachrichtigungen"></a><a id="being-notified"></a>[Benachrichtigungen](https://dennis-otto.github.io/paperless-sync/de/guide.html#benachrichtigungen)
- **in einer Shell oder einem Skript arbeiten:** <a id="kommandozeile"></a><a id="command-line"></a>[Kommandozeile](https://dennis-otto.github.io/paperless-sync/de/guide.html#kommandozeile)

## FAQ und Fehlerbehebung

Die [FAQ](https://dennis-otto.github.io/paperless-sync/de/faq.html) beantworten die häufigen Fragen, etwa was mit einer Bearbeitung einer gespiegelten Datei geschieht, wohin gelöschte Dateien gehen und wie lange die erste Synchronisation dauert. Die [Fehlerbehebung](https://dennis-otto.github.io/paperless-sync/de/troubleshooting.html) führt von einer Fehlermeldung, einem Lauf, der scheitert, oder einer Datei, die fehlt, zu ihrer Ursache und ihrer Lösung.

<!-- --8<-- [start:help] -->

## Hilfe und Feedback

- **Eine Frage** zur Einrichtung, oder ob die App etwas kann: Frag in den [Q&A-Diskussionen](https://github.com/Dennis-Otto/paperless-sync/discussions/categories/q-a), wo die Antwort für die nächste Person bleibt, die fragt; Englisch hilft den meisten Lesern, Deutsch ist willkommen.
- **Ein Fehler**: Öffne einen [Fehlerbericht](https://github.com/Dennis-Otto/paperless-sync/issues/new?template=bug_report.yml) mit den Versionen der App und von Nextcloud. Melde eine Sicherheitslücke stattdessen [vertraulich](https://github.com/Dennis-Otto/paperless-sync/security/advisories/new).
- **Eine Idee**: Schlag sie in einem [Funktionswunsch](https://github.com/Dennis-Otto/paperless-sync/issues/new?template=feature_request.yml) vor.
- **Wenn die App dir hilft**: [Bewerte sie im Nextcloud App Store](https://apps.nextcloud.com/apps/paperless_sync), damit andere sie finden, gib dem [Repository](https://github.com/Dennis-Otto/paperless-sync) einen Stern oder [unterstütze seine Entwicklung](https://github.com/sponsors/Dennis-Otto).

<!-- --8<-- [end:help] -->

## Entwicklung

Beiträge sind willkommen; die verlinkten Seiten sind auf Englisch:

- [CONTRIBUTING.md](CONTRIBUTING.md) sagt, wie eine Änderung hineinkommt. Eine Prüfung, die scheitert, sagt auf dem Pull Request, was sie gefunden hat und wie man es behebt, und behebt es selbst, wo ein Befehl es kann.
- [Development](docs/development.md) zeigt, wie man die App baut, prüft und testet, und [Automation](docs/automation.md) die Bots, die sie prüfen, veröffentlichen und pflegen.
- Das Projekt folgt [GOVERNANCE.md](GOVERNANCE.md), [SUPPORT.md](SUPPORT.md) und dem [Verhaltenskodex](CODE_OF_CONDUCT.md).
- Eine Änderung an `README.md` oder an einer Seite der Website mit deutscher Fassung ändert auch die deutsche, etwa diese Datei.

**Auch Übersetzungen sind willkommen.** Die französischen, spanischen, niederländischen, vereinfacht- und traditionell-chinesischen Texte wurden mit Hilfe einer KI entworfen und warten darauf, dass Muttersprachler sie lesen: Sag in den [Diskussionen](https://github.com/Dennis-Otto/paperless-sync/discussions/categories/general), was sich falsch liest, oder korrigiere es in einem Pull Request. [Translate Paperless Sync](docs/development.md#translate-paperless-sync) zeigt, wie das geht, auch für eine Sprache, die die App noch nicht spricht. Die Website bleibt auf Englisch und Deutsch.

## Qualität und Sicherheit

[![CI](https://github.com/Dennis-Otto/paperless-sync/actions/workflows/ci.yml/badge.svg)](https://github.com/Dennis-Otto/paperless-sync/actions/workflows/ci.yml)
[![Docker E2E](https://github.com/Dennis-Otto/paperless-sync/actions/workflows/e2e.yml/badge.svg)](https://github.com/Dennis-Otto/paperless-sync/actions/workflows/e2e.yml)
[![Secret-Scan und Prüfung der Abhängigkeiten](https://github.com/Dennis-Otto/paperless-sync/actions/workflows/quick-checks.yml/badge.svg)](https://github.com/Dennis-Otto/paperless-sync/actions/workflows/quick-checks.yml)
[![CodeQL](https://github.com/Dennis-Otto/paperless-sync/actions/workflows/codeql.yml/badge.svg)](https://github.com/Dennis-Otto/paperless-sync/actions/workflows/codeql.yml)
[![SBOM](https://github.com/Dennis-Otto/paperless-sync/actions/workflows/sbom.yml/badge.svg)](https://github.com/Dennis-Otto/paperless-sync/actions/workflows/sbom.yml)
[![OpenSSF Scorecard](https://api.scorecard.dev/projects/github.com/Dennis-Otto/paperless-sync/badge)](https://scorecard.dev/viewer/?uri=github.com/Dennis-Otto/paperless-sync)
[![OpenSSF Best Practices](https://www.bestpractices.dev/projects/15277/badge)](https://www.bestpractices.dev/projects/15277)
[![REUSE](https://api.reuse.software/badge/github.com/Dennis-Otto/paperless-sync)](https://api.reuse.software/info/github.com/Dennis-Otto/paperless-sync)

Eine Änderung erreicht `main` nur, wenn die Unit-Tests, die jede Zeile der App ausführen, bestehen, zusammen mit Psalm, CodeQL, dem Secret-Scan, der Prüfung der Abhängigkeiten, der Lizenzprüfung jeder Datei und, wenn die Änderung die App betreffen kann, den End-to-End-Tests in Docker gegen jede unterstützte Version von Nextcloud. Jede Woche, und bevor eine Änderung daran, wie die App mit Paperless spricht, in `main` kommt, führen Vertragstests die App gegen ein echtes Paperless-ngx 2.x und 3.x aus, dessen aufgezeichnete Antworten die Unit-Tests lesen. Jedes Release ist signiert, mit einer SBOM und signierter Build-Provenienz, und wird danach im App Store geprüft; [Automation](docs/automation.md) zeigt jeden Workflow dahinter. Das [Sicherheitsdesign](docs/security.md) sagt, was die App schützt und wie; melde eine Sicherheitslücke [vertraulich](https://github.com/Dennis-Otto/paperless-sync/security/advisories/new).

## Lizenz

[AGPL-3.0-or-later](LICENSE)
