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

[**Im App Store holen**](https://apps.nextcloud.com/apps/paperless_sync) · [Ausprobieren](#ausprobieren) · [Schnellstart](#schnellstart) · [Dokumentation](https://dennis-otto.github.io/paperless-sync/de/) · [FAQ](https://dennis-otto.github.io/paperless-sync/de/faq.html) · [Fehlerbehebung](https://dennis-otto.github.io/paperless-sync/de/troubleshooting.html) · [Hilfe](#hilfe-und-feedback) · [Änderungen](CHANGELOG.md) · [English](README.md)

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/images/de/archive-dark.gif">
  <img alt="Das Archiv in Nextcloud Dateien: von den Ordnern der Korrespondenten über einen Korrespondenten, einen Dokumenttyp und ein Jahr zu einem Dokument von Paperless, das sich im Viewer von Nextcloud öffnet" src="docs/images/de/archive.gif">
</picture>

</div>

Paperless Sync ist eine Nextcloud-App. Sie kopiert die fertigen Dokumente von Paperless-ngx in Ordner in Nextcloud Dateien und hält diese Kopien aktuell. Auch neue Dateien können zu Paperless gehen: Jede Datei, die du in Nextcloud in einen Eingangsordner legst, wird dort ein neues Dokument. Eine Synchronisation in beide Richtungen ist das nicht: Paperless bleibt die Quelle, und keine Änderung an einer Kopie geht zurück.

<a id="funktionen"></a><a id="features"></a><a id="archiv"></a><a id="eingang"></a><a id="dateien"></a><a id="sicherheit"></a><a id="betrieb"></a>**Was du bekommst:**

- **Ein Archiv in Dateien:** Jedes Dokument ist eine Datei, in Ordnern nach Korrespondent, Dokumenttyp und Jahr oder nach deiner eigenen Vorlage.
- **Immer aktuell:** Ein neuer Titel in Paperless benennt die Datei um, und ein neuer Korrespondent verschiebt sie. Ihre Freigaben, Kommentare und Versionen bleiben bei ihr.
- **Einen Eingang:** Eine Datei, die du in den Ordner `Eingang` legst, auch ein Scan vom Handy, wird zu einem Dokument in Paperless. Aus Dateien geht das auch mit *An Paperless senden*.
- **Für einen, für alle oder für jemanden:** ein Archiv, das du teilst, eines für jeden Benutzer mit seinen eigenen Dokumenten oder ein Teil deines Archivs, etwa für die Steuerberatung.
- **Keine Überraschung:** Ein Testlauf listet jede Änderung auf, bevor sie geschieht, und ein Bericht sagt, was jeder Lauf getan hat.

[Alle Funktionen](https://dennis-otto.github.io/paperless-sync/de/guide.html#funktionen) stehen in der Anleitung.

**Was sie nie tut:**

<!-- --8<-- [start:never] -->

- **Sie rührt deine Dokumente in Paperless nie an.** Sie liest sie und fügt neue aus dem Eingang hinzu. Sie bearbeitet, verschiebt und löscht keines.
- **Sie schickt nie eine Änderung zurück.** Was du in Nextcloud bearbeitest, umbenennst oder löschst, bleibt in Nextcloud.
- **Sie löscht eine Kopie nie von selbst, weil ihr Dokument weg ist.** Die Kopie wandert in den Ordner `_Gelöscht` und bleibt dort, außer du schaltest das endgültige Löschen ein.
- **Sie verlangt nie ein Nextcloud-Passwort,** einen zusätzlichen Container oder die Festplatte von Paperless. Sie läuft in Nextcloud und liest Paperless über das Netzwerk.

<!-- --8<-- [end:never] -->

<a id="voraussetzungen"></a><a id="requirements"></a>**Passt sie zu dir?** Du brauchst ein Nextcloud <span data-app="nextcloud">33–35</span> mit PHP <span data-app="php">8.2+</span>, das du administrierst, mit seinem System-Cron, und Paperless-ngx 2.16 oder neuer unter einer Adresse, die der Nextcloud-Server erreicht. Die Kopien belegen ihren Platz in Nextcloud ein zweites Mal. [Die Voraussetzungen](https://dennis-otto.github.io/paperless-sync/de/guide.html#voraussetzungen) haben die Einzelheiten, und [der Vergleich](https://dennis-otto.github.io/paperless-sync/de/alternatives.html) zeigt, wann ein Mount, ein WebDAV-Container oder ein Skript besser zu dir passt.

## Schnellstart

<!-- --8<-- [start:quick-start] -->

1. Installiere **Paperless Sync** aus dem [Nextcloud App Store](https://apps.nextcloud.com/apps/paperless_sync) unter *Apps* oder mit `occ app:install paperless_sync`. Der System-Cron von Nextcloud muss laufen.
2. Öffne in Nextcloud **Administrationseinstellungen → Paperless Sync**.
    - Gib die Paperless-Adresse ein. Für eine in deinem Netzwerk, etwa `http://paperless:8000`, schalte **Paperless läuft in meinem lokalen Netzwerk** ein.
    - Wähle den Nextcloud-Benutzer, der das Archiv bekommt, und schalte die Module ein, die du möchtest, etwa den Eingang.
    - Lass die Synchronisation noch aus.
3. Öffne **Ein Konto für die App in Paperless anlegen**, gib das API-Token eines Paperless-Superusers ein, aus *Mein Profil* in seinem Menü, und klicke auf **Konto anlegen und speichern**.
    - Die App legt den Benutzer `nextcloud-sync` mit nur den Berechtigungen an, die er braucht, behält das Token dieses Benutzers, nie deines, und zeigt die Verbindungs-Checkliste.
    - Um dein Token aus Nextcloud herauszuhalten, lege das Konto von Hand an, wie es [die Anleitung](https://dennis-otto.github.io/paperless-sync/de/guide.html#das-konto-der-app) beschreibt. Gib sein Token in **Paperless-API-Token** ein und klicke auf **Verbindung testen**.
    - Wenn du möchtest, mach das Konto zum Eigentümer der Dokumente: Dann erreicht eine Löschung in Paperless das Archiv mit dem nächsten Lauf statt einige Läufe später.
4. Klicke auf **Testlauf starten** und lies den Bericht. Er listet auf, was ein Lauf ändern würde, und ändert nichts.
5. Schalte **Geplante Synchronisation aktivieren** ein und speichere. Mit den nächsten Läufen erscheinen die Dokumente in `Dokumente/Paperless/Archiv` dieses Benutzers, auf einem Nextcloud mit der Standardsprache Deutsch; sonst in `Documents/Paperless/Archive`.

<!-- --8<-- [end:quick-start] -->

<a id="erste-schritte-in-den-einstellungen"></a><a id="getting-started-in-the-settings"></a><a id="screenshots"></a>So sehen der Testlauf und der erste Lauf aus. Die Einstellungen führen dich mit [Erste Schritte](https://dennis-otto.github.io/paperless-sync/de/guide.html#erste-schritte-in-den-einstellungen) hindurch:

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/images/de/dry-run-dark.gif">
  <img alt="Die Einstellungen von Paperless Sync: Testlauf starten listet die Dokumente auf, die ein Lauf exportieren würde, dann exportiert Jetzt synchronisieren sie, und der Status wechselt zu abgeschlossen" src="docs/images/de/dry-run.gif">
</picture>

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

[Die README der Demo](demo/README.md) sagt auf Englisch, was du darin ausprobieren kannst.

## Weiterlesen

- <a id="so-funktioniert-es"></a><a id="how-it-works"></a><a id="konfiguration"></a><a id="configuration"></a>[Anleitung](https://dennis-otto.github.io/paperless-sync/de/guide.html): [wie die App funktioniert](https://dennis-otto.github.io/paperless-sync/de/guide.html#so-funktioniert-es) und jede Einstellung, mit Bildern
- <a id="das-archiv-nutzen"></a>[Das Archiv nutzen](https://dennis-otto.github.io/paperless-sync/de/use.html): für alle, die Dokumente lesen, scannen, senden und teilen, im Web, am Computer und auf dem Handy
- <a id="faq-und-fehlerbehebung"></a>[FAQ](https://dennis-otto.github.io/paperless-sync/de/faq.html), etwa was mit einer Bearbeitung einer Kopie geschieht, und [Fehlerbehebung](https://dennis-otto.github.io/paperless-sync/de/troubleshooting.html), von einer Fehlermeldung zu ihrer Lösung
- [Der Vergleich](https://dennis-otto.github.io/paperless-sync/de/alternatives.html), mit Anleitungen für den Umstieg von einem Mount oder vom WebDAV-Container
- Wie sie gebaut ist, auf Englisch: [Architektur](docs/architecture.md), [Sicherheitsdesign](docs/security.md), [Automatisierung](docs/automation.md), [Entscheidungen](docs/decisions/README.md) und [Roadmap](docs/roadmap.md)

<!-- Links zu Teilen, die einmal hier standen, führen zu dieser Liste. -->
<a id="verwendung"></a><a id="paperless-verbindung"></a><a id="paperless-connection"></a><a id="das-konto-der-app"></a><a id="the-account-of-the-app"></a><a id="verbindungs-checkliste"></a><a id="paperless-im-lokalen-netzwerk"></a><a id="die-paperless-adresse-im-browser"></a><a id="the-address-of-paperless-in-the-browser"></a><a id="speichern-pausieren-und-trennen"></a><a id="die-einstellungen-delegieren"></a><a id="delegating-the-settings"></a><a id="zielbenutzer-und-tags"></a><a id="eigentümer-der-ordner"></a><a id="eigentum-je-benutzer"></a><a id="per-user-ownership"></a><a id="uploads-bis-sie-ihren-eigentümer-haben"></a><a id="uploads-until-they-have-their-owner"></a><a id="dokumente-die-auf-ihren-eigentümer-warten"></a><a id="documents-that-wait-for-their-owner"></a><a id="dokumente-die-paperless-teilt"></a><a id="documents-that-paperless-shares"></a><a id="tags-die-ein-benutzer-sehen-darf"></a><a id="tags-that-a-user-may-see"></a><a id="ordnernamen"></a><a id="folder-names"></a><a id="variablen-der-pfadvorlage"></a><a id="path-template-variables"></a><a id="speicherpfade-von-paperless"></a><a id="storage-paths-of-paperless"></a><a id="dateikonflikt-regel"></a><a id="conflict-policy"></a><a id="welche-dokumente-das-archiv-spiegelt"></a><a id="which-documents-the-archive-mirrors"></a><a id="eine-gespeicherte-ansicht-spiegeln"></a><a id="mirror-a-saved-view"></a><a id="ein-tag-der-in-paperless-umbenannt-oder-gelöscht-wird"></a><a id="metadaten-neben-dem-archiv"></a><a id="metadata-next-to-the-archive"></a><a id="tags-in-nextcloud"></a><a id="nextcloud-eingang"></a><a id="nextcloud-inbox"></a><a id="tags-des-eingangs"></a><a id="tags-of-the-inbox"></a><a id="eigentümer-importierter-dokumente"></a><a id="owner-of-imported-documents"></a><a id="aus-dateien-senden"></a><a id="send-from-files"></a><a id="durch-eine-regel-von-flow-senden"></a><a id="send-by-a-rule-of-flow"></a><a id="löschsicherheit"></a><a id="deletion-safety"></a><a id="hintergrundjobs"></a><a id="background-jobs"></a><a id="batchgröße"></a><a id="änderungen-in-sekunden"></a><a id="changes-within-seconds"></a><a id="status-bericht-und-protokoll"></a><a id="ein-dokument-nachschlagen"></a><a id="look-up-a-document"></a><a id="aktivität"></a><a id="benachrichtigungen"></a><a id="being-notified"></a><a id="kommandozeile"></a><a id="command-line"></a>

<details>
<summary><b>Jeder Teil der Einstellungen und wo die Anleitung ihn erklärt</b></summary>

Die Einstellungen sind eine Seite, **Administrationseinstellungen → Paperless Sync**. Der Schnellstart braucht nur die Verbindung und den Zielbenutzer; alles andere hat eine Voreinstellung, die nichts überraschend ändert oder löscht. Der Link *Hilfe* jedes Abschnitts führt zu seinem Teil der Anleitung, und diese Liste auch. Du willst:

- **wissen, wie das Archiv aussieht und was eine Änderung in Paperless mit einer Kopie macht:** [Verwendung](https://dennis-otto.github.io/paperless-sync/de/guide.html#verwendung)
- **Paperless verbinden, auch in deinem lokalen Netzwerk:** [Paperless-Verbindung](https://dennis-otto.github.io/paperless-sync/de/guide.html#paperless-verbindung) · [Das Konto der App](https://dennis-otto.github.io/paperless-sync/de/guide.html#das-konto-der-app) · [Verbindungs-Checkliste](https://dennis-otto.github.io/paperless-sync/de/guide.html#verbindungs-checkliste) · [Paperless im lokalen Netzwerk](https://dennis-otto.github.io/paperless-sync/de/guide.html#paperless-im-lokalen-netzwerk) · [Die Paperless-Adresse im Browser](https://dennis-otto.github.io/paperless-sync/de/guide.html#die-paperless-adresse-im-browser)
- **speichern, pausieren oder trennen oder die Seite einer Gruppe überlassen:** [Speichern, pausieren und trennen](https://dennis-otto.github.io/paperless-sync/de/guide.html#speichern-pausieren-und-trennen) · [Die Einstellungen delegieren](https://dennis-otto.github.io/paperless-sync/de/guide.html#die-einstellungen-delegieren)
- **wählen, wer die Dokumente erhält: ein Benutzer, jeder Eigentümer oder alle mit einem Tag:** [Zielbenutzer und Tags](https://dennis-otto.github.io/paperless-sync/de/guide.html#zielbenutzer-und-tags) · [Eigentümer der Ordner](https://dennis-otto.github.io/paperless-sync/de/guide.html#eigentümer-der-ordner) · [Eigentum je Benutzer](https://dennis-otto.github.io/paperless-sync/de/guide.html#eigentum-je-benutzer) · [Uploads, bis sie ihren Eigentümer haben](https://dennis-otto.github.io/paperless-sync/de/guide.html#uploads-bis-sie-ihren-eigentümer-haben) · [Dokumente, die auf ihren Eigentümer warten](https://dennis-otto.github.io/paperless-sync/de/guide.html#dokumente-die-auf-ihren-eigentümer-warten) · [Dokumente, die Paperless teilt](https://dennis-otto.github.io/paperless-sync/de/guide.html#dokumente-die-paperless-teilt) · [Tags, die ein Benutzer sehen darf](https://dennis-otto.github.io/paperless-sync/de/guide.html#tags-die-ein-benutzer-sehen-darf) · [Eine gespeicherte Ansicht für einen Benutzer](https://dennis-otto.github.io/paperless-sync/de/guide.html#eine-gespeicherte-ansicht-für-einen-benutzer)
- **die Ordner und die Dateinamen gestalten:** [Ordnernamen](https://dennis-otto.github.io/paperless-sync/de/guide.html#ordnernamen) · [Variablen der Pfadvorlage](https://dennis-otto.github.io/paperless-sync/de/guide.html#variablen-der-pfadvorlage) · [Speicherpfade von Paperless](https://dennis-otto.github.io/paperless-sync/de/guide.html#speicherpfade-von-paperless) · [Dateikonflikt-Regel](https://dennis-otto.github.io/paperless-sync/de/guide.html#dateikonflikt-regel)
- **Dokumente aus dem Archiv heraushalten oder nur einen Teil spiegeln:** [Welche Dokumente das Archiv spiegelt](https://dennis-otto.github.io/paperless-sync/de/guide.html#welche-dokumente-das-archiv-spiegelt) · [Eine gespeicherte Ansicht spiegeln](https://dennis-otto.github.io/paperless-sync/de/guide.html#eine-gespeicherte-ansicht-spiegeln) · [Ein Tag, der in Paperless umbenannt oder gelöscht wird](https://dennis-otto.github.io/paperless-sync/de/guide.html#ein-tag-der-in-paperless-umbenannt-oder-gelöscht-wird)
- **auch die Metadaten und die Tags von Paperless in Nextcloud haben:** [Metadaten neben dem Archiv](https://dennis-otto.github.io/paperless-sync/de/guide.html#metadaten-neben-dem-archiv) · [Tags in Nextcloud](https://dennis-otto.github.io/paperless-sync/de/guide.html#tags-in-nextcloud)
- **Dateien an Paperless senden: aus einem Ordner, aus Dateien oder durch eine Regel:** [Nextcloud-Eingang](https://dennis-otto.github.io/paperless-sync/de/guide.html#nextcloud-eingang) · [Tags des Eingangs](https://dennis-otto.github.io/paperless-sync/de/guide.html#tags-des-eingangs) · [Eigentümer importierter Dokumente](https://dennis-otto.github.io/paperless-sync/de/guide.html#eigentümer-importierter-dokumente) · [Aus Dateien senden](https://dennis-otto.github.io/paperless-sync/de/guide.html#aus-dateien-senden) · [Durch eine Regel von Flow senden](https://dennis-otto.github.io/paperless-sync/de/guide.html#durch-eine-regel-von-flow-senden)
- **festlegen, was ein Löschen in Paperless in Nextcloud bewirkt:** [Löschsicherheit](https://dennis-otto.github.io/paperless-sync/de/guide.html#löschsicherheit)
- **festlegen, wann Läufe starten und wie viel jeder tut:** [Hintergrundjobs](https://dennis-otto.github.io/paperless-sync/de/guide.html#hintergrundjobs) · [Batchgröße](https://dennis-otto.github.io/paperless-sync/de/guide.html#batchgröße) · [Änderungen in Sekunden](https://dennis-otto.github.io/paperless-sync/de/guide.html#änderungen-in-sekunden)
- **sehen, was ein Lauf getan hat, ein Dokument finden oder von einem Fehler erfahren:** [Status, Bericht und Protokoll](https://dennis-otto.github.io/paperless-sync/de/guide.html#status-bericht-und-protokoll) · [Ein Dokument nachschlagen](https://dennis-otto.github.io/paperless-sync/de/guide.html#ein-dokument-nachschlagen) · [Aktivität](https://dennis-otto.github.io/paperless-sync/de/guide.html#aktivität) · [Benachrichtigungen](https://dennis-otto.github.io/paperless-sync/de/guide.html#benachrichtigungen)
- **in einer Shell oder einem Skript arbeiten:** [Kommandozeile](https://dennis-otto.github.io/paperless-sync/de/guide.html#kommandozeile)

</details>

<!-- --8<-- [start:help] -->

## Hilfe und Feedback

- **Eine Frage** zur Einrichtung, oder ob die App etwas kann: Frag in den [Q&A-Diskussionen](https://github.com/Dennis-Otto/paperless-sync/discussions/categories/q-a), wo die Antwort für die nächste Person bleibt, die fragt; Englisch hilft den meisten Lesern, Deutsch ist willkommen.
- **Ein Fehler**: Öffne einen [Fehlerbericht](https://github.com/Dennis-Otto/paperless-sync/issues/new?template=bug_report.yml) mit den Versionen der App und von Nextcloud. Melde eine Sicherheitslücke stattdessen [vertraulich](https://github.com/Dennis-Otto/paperless-sync/security/advisories/new).
- **Eine Idee**: Schlag sie in einem [Funktionswunsch](https://github.com/Dennis-Otto/paperless-sync/issues/new?template=feature_request.yml) vor.
- **Wenn die App dir hilft**: [Bewerte sie im Nextcloud App Store](https://apps.nextcloud.com/apps/paperless_sync), damit andere sie finden, gib dem [Repository](https://github.com/Dennis-Otto/paperless-sync) einen Stern oder [unterstütze seine Entwicklung](https://github.com/sponsors/Dennis-Otto).

<!-- --8<-- [end:help] -->

## Entwicklung

Beiträge und Übersetzungen sind willkommen; die verlinkten Seiten sind auf Englisch. [CONTRIBUTING.md](CONTRIBUTING.md) sagt, wie eine Änderung hineinkommt, [Development](docs/development.md), wie man die App baut, prüft und testet, und [Translate Paperless Sync](docs/development.md#translate-paperless-sync), wie du einen Text korrigierst oder eine Sprache hinzufügst: Die französischen, spanischen, niederländischen und chinesischen Texte wurden mit Hilfe einer KI entworfen und warten auf Muttersprachler. Das Projekt folgt [GOVERNANCE.md](GOVERNANCE.md), [SUPPORT.md](SUPPORT.md) und dem [Verhaltenskodex](CODE_OF_CONDUCT.md).

## Qualität und Sicherheit

[![CI](https://github.com/Dennis-Otto/paperless-sync/actions/workflows/ci.yml/badge.svg)](https://github.com/Dennis-Otto/paperless-sync/actions/workflows/ci.yml)
[![Docker E2E](https://github.com/Dennis-Otto/paperless-sync/actions/workflows/e2e.yml/badge.svg)](https://github.com/Dennis-Otto/paperless-sync/actions/workflows/e2e.yml)
[![Secret-Scan und Prüfung der Abhängigkeiten](https://github.com/Dennis-Otto/paperless-sync/actions/workflows/quick-checks.yml/badge.svg)](https://github.com/Dennis-Otto/paperless-sync/actions/workflows/quick-checks.yml)
[![CodeQL](https://github.com/Dennis-Otto/paperless-sync/actions/workflows/codeql.yml/badge.svg)](https://github.com/Dennis-Otto/paperless-sync/actions/workflows/codeql.yml)
[![SBOM](https://github.com/Dennis-Otto/paperless-sync/actions/workflows/sbom.yml/badge.svg)](https://github.com/Dennis-Otto/paperless-sync/actions/workflows/sbom.yml)
[![OpenSSF Scorecard](https://api.scorecard.dev/projects/github.com/Dennis-Otto/paperless-sync/badge)](https://scorecard.dev/viewer/?uri=github.com/Dennis-Otto/paperless-sync)
[![OpenSSF Best Practices](https://www.bestpractices.dev/projects/15277/badge)](https://www.bestpractices.dev/projects/15277)
[![REUSE](https://api.reuse.software/badge/github.com/Dennis-Otto/paperless-sync)](https://api.reuse.software/info/github.com/Dennis-Otto/paperless-sync)

Jede Änderung besteht die Unit-Tests, die jede Zeile der App ausführen, die End-to-End-Tests gegen jede unterstützte Version von Nextcloud und die Sicherheitsprüfungen, und jedes Release ist signiert, mit einer SBOM und Build-Provenienz: [Automation](docs/automation.md) zeigt jeden Workflow dahinter. Das [Sicherheitsdesign](docs/security.md) sagt, was die App schützt und wie; melde eine Sicherheitslücke [vertraulich](https://github.com/Dennis-Otto/paperless-sync/security/advisories/new).

## Lizenz

[AGPL-3.0-or-later](LICENSE)
