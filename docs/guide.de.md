# Anleitung

Wie Paperless Sync funktioniert, was es braucht, wie du es installierst und einrichtest, was es tut, wie du es verwendest und was jeder Teil seiner Konfiguration bedeutet. Die Bilder zeigen Nextcloud auf Deutsch, mit den Dokumenten eines erfundenen Haushalts in Paperless, deren Namen englisch sind.

--8<-- "README.de.md:how-it-works"

--8<-- "README.de.md:requirements"

--8<-- "README.de.md:quick-start-section"

Der Testlauf und die erste Synchronisation des Schnellstarts:

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/de/dry-run-dark.gif">
  <img alt="Die Einstellungen von Paperless Sync: Testlauf starten listet die Dokumente auf, die ein Lauf exportieren würde, dann exportiert Jetzt synchronisieren sie, und der Status wechselt zu abgeschlossen" src="images/de/dry-run.gif">
</picture>

--8<-- "README.de.md:features"

--8<-- "README.de.md:usage"

Das Archiv in Dateien, ein Ordner je Korrespondent, Dokumenttyp und Jahr:

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/de/archive-dark.png">
  <img alt="Nextcloud Dateien mit dem Ordnerbaum des Archivs, geöffnet bis City Utilities, Invoice, 2026, mit zwei Stromrechnungen, benannt nach Datum, Titel und Paperless-ID, mit ihren Tags von Paperless, Electricity und Paid, als Tags von Nextcloud" src="images/de/archive-light.png">
</picture>

--8<-- "README.de.md:configuration"

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/de/settings-checklist-dark.png">
  <img alt="Die Verbindungs-Checkliste nach Verbindung testen: Paperless-ngx antwortet, das Konto sieht die Dokumente, Korrespondenten, Dokumenttypen und Speicherpfade, der Papierkorb hat einen Hinweis, dass das Konto ein Dokument eines anderen Eigentümers sieht, das der Papierkorb von Paperless auslässt, und die Tags, das Hochladen aus dem Eingang und die Tags des Eingangs sind fehlgeschlagen, jeweils mit den Berechtigungen, die in Paperless zu vergeben sind" src="images/de/settings-checklist-light.png">
</picture>

--8<-- "README.de.md:configuration-checklist"

## Die Einstellungen, Abschnitt für Abschnitt

Die Einstellungen stehen unter **Administrationseinstellungen → Paperless Sync**. Bis der erste Lauf erfolgreich war, führt [Erste Schritte](guide.de.md#getting-started-in-the-settings) unter dem Titel durch die ersten Schritte.

- **Über den Abschnitten** zeigt der [Status](guide.de.md#status-bericht-und-protokoll), wie der letzte Lauf endete und wann der nächste kommt, mit den Fehlern des letzten Laufs, wenn er welche hatte.
- **Unten im Fenster** hält eine Leiste die Knöpfe, die die Einstellungen speichern, einen Testlauf oder einen Lauf starten und Paperless trennen, mit dem Ergebnis jeder Aktion. [Speichern, pausieren und trennen](guide.de.md#speichern-pausieren-und-trennen) erklärt sie.
- **Der Link *Hilfe* jedes Abschnitts** führt zu seinem Teil dieser Anleitung, auf Deutsch, wenn Nextcloud mit dir Deutsch spricht, sonst auf Englisch. Ebenso der Link einer Warnung unter *Administration → Übersicht*.

**1 · Verbindung und Eigentümer:**

- die Adresse von Paperless und sein API-Token
- der Nextcloud-Benutzer, dem das Archiv gehört, ausgewählt aus den [Benutzern von Nextcloud](guide.de.md#zielbenutzer-und-tags), und der Basisordner in den Dateien dieses Benutzers, mit [Namen in der Sprache von Nextcloud](guide.de.md#ordnernamen)
- ob Paperless [in deinem lokalen Netzwerk](guide.de.md#paperless-im-lokalen-netzwerk) läuft, unter einer Adresse, die Nextcloud sonst ablehnt
- die [Paperless-Adresse im Browser](guide.de.md#the-address-of-paperless-in-the-browser), wenn Browser es unter einer anderen Adresse erreichen als der Server
- wer die Dokumente erhält: der Zielbenutzer alle, oder [jeder Benutzer die, die ihm in Paperless gehören](guide.de.md#eigentum-je-benutzer)
- die [Tags, die ein Benutzer sehen darf](guide.de.md#tags-that-a-user-may-see), mit denen einige Benutzer nur die Dokumente mit einem ihrer Tags erhalten

**Verbindung testen** darunter prüft diese Einstellungen, ohne sie zu speichern, und listet jede Paperless-Berechtigung auf, die die eingeschalteten Module brauchen, wie [Verbindungs-Checkliste](guide.de.md#verbindungs-checkliste) beschreibt.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/de/settings-connection-dark.png">
  <img alt="Der Abschnitt Verbindung und Eigentümer: Paperless-Adresse, Paperless-API-Token, Nextcloud-Zielbenutzer-ID und Basisordner" src="images/de/settings-connection-light.png">
</picture>

**Ein Konto für die App in Paperless anlegen**, darunter zugeklappt, legt das Konto der App mit dem API-Token eines Paperless-Superusers an, das du einmal eingibst: einen Benutzer, der kein Superuser ist, `nextcloud-sync`, wenn du keinen anderen Namen wählst, mit den Berechtigungen, die die Module des Formulars brauchen. **Konto anlegen und speichern** speichert die Einstellungen mit dem Token dieses Kontos und zeigt seine Verbindungs-Checkliste, wie *Das Konto der App* oben beschreibt.

<!-- Das Bild kommt aus tests/e2e/screenshots.mjs, mit einem synthetischen Token. -->
<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/de/settings-account-dark.png">
  <img alt="Ein Konto für die App in Paperless anlegen, aufgeklappt: was die Einrichtung tut, das API-Token eines Paperless-Superusers, eingegeben und verborgen, der Benutzername des Kontos, nextcloud-sync, und die Schaltfläche Konto anlegen und speichern" src="images/de/settings-account-light.png">
</picture>

**2 · Zeitplan und Module:** die geplante Synchronisation, der Export nach Nextcloud und der Import aus dem Eingang, jedes für sich, das [Intervall](guide.de.md#hintergrundjobs), von 5 Minuten bis zu einem Tag, und die meisten Änderungen eines Laufs.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/de/settings-schedule-dark.png">
  <img alt="Der Abschnitt Zeitplan und Module: Schalter für die geplante Synchronisation, den Archivexport und den Import aus dem Eingang, das Intervall in Minuten und die maximalen Änderungen je Modul und Lauf" src="images/de/settings-schedule-light.png">
</picture>

**3 · Strukturiertes Archiv:**

- der Archivordner und die [Dateikonflikt-Regel](guide.de.md#dateikonflikt-regel) für eine Datei im Weg
- die [Pfadvorlage](guide.de.md#variablen-der-pfadvorlage), mit einem Knopf für jede ihrer Variablen und den Pfaden der neuesten Dokumente mit ihr, während du tippst, oder die [Speicherpfade von Paperless](guide.de.md#speicherpfade-von-paperless)
- die Archivversion oder das Original jedes Dokuments
- [welche Dokumente draußen bleiben](guide.de.md#welche-dokumente-das-archiv-spiegelt): die im Posteingang von Paperless, die mit einem ausgeschlossenen Tag und, mit Tags zum Spiegeln, die ohne jeden davon
- ob die Läufe die [Metadaten neben dem Archiv](guide.de.md#metadaten-neben-dem-archiv) schreiben und ob die Kopien die [Tags von Paperless als Tags von Nextcloud](guide.de.md#tags-in-nextcloud) tragen

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/de/settings-archive-dark.png">
  <img alt="Der Abschnitt Strukturiertes Archiv: Archivordner, Dateikonflikt-Regel, Archiv-Pfadvorlage, die Wahl der Archivversion, das Überspringen von Posteingangsdokumenten, die ausgeschlossenen Tags, die Tags zum Spiegeln und die Schalter Metadaten neben das Archiv schreiben und Paperless-Tags als Nextcloud-Tags zeigen" src="images/de/settings-archive-light.png">
</picture>

**4 · Nextcloud-Eingang:**

- der [Eingangsordner](guide.de.md#nextcloud-inbox), seine Unterordner, der Fehlerordner und ob eine importierte Datei den Eingang verlässt; Videos, Programme und Archive bleiben immer dort
- die [Tags des Eingangs](guide.de.md#tags-des-eingangs): einer für jeden Unterordner, Tags für jeden Import, und ob die App die anlegt, die Paperless fehlen
- der [Eigentümer importierter Dokumente](guide.de.md#eigentümer-importierter-dokumente) in Paperless: das Konto der App oder niemand
- die Gruppe, deren Mitglieder [Dateien aus Dateien an Paperless senden](guide.de.md#aus-dateien-senden) dürfen

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/de/settings-inbox-dark.png">
  <img alt="Der Abschnitt Nextcloud-Eingang: Eingangsordner, Fehlerordner, die Schalter für das Durchsuchen der Unterordner, das Entfernen der Quelldatei nach einem erfolgreichen Import, Unterordner als Tags, was an ist, und das Anlegen fehlender Tags, und das Feld der Tags für jeden Import" src="images/de/settings-inbox-light.png">
</picture>

**5 · Papierkorb und Löschsicherheit:** was ein Dokument im Papierkorb von Paperless mit seiner Kopie macht, der Gelöscht-Ordner, die Scans, bevor ein fehlendes Dokument als weg gilt, und die Schalter des endgültigen Löschens.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/de/settings-deletion-dark.png">
  <img alt="Der Abschnitt Papierkorb und Löschsicherheit: Verhalten beim Paperless-Papierkorb, Gelöscht-Ordner, erforderliche aufeinanderfolgende Läufe ohne das Dokument und die Schalter des endgültigen und des direkten Löschens und der leeren Ordner" src="images/de/settings-deletion-light.png">
</picture>

**6 · Änderungen in Sekunden:** die Adresse des Webhooks, den ein Arbeitsablauf von Paperless aufruft, wenn er ein Dokument hinzufügt oder ändert, sein Geheimnis, das die Seite nach **Geheimnis erstellen** einmal zeigt, der letzte Aufruf und was daraus wurde, ob ein Aufruf sein Dokument sofort spiegelt, und die Schritte in Paperless, wie [Änderungen in Sekunden](guide.de.md#änderungen-in-sekunden) sie beschreibt und zeigt.

## Der Bericht eines Laufs

Jeder Lauf endet mit seinem Bericht, auch ein Testlauf: wie viele Dokumente jede Art von Änderung betraf, und eine Zeile für jede Datei, die der Lauf schreibt, verschiebt oder löscht, oder es würde. [Status, Bericht und Protokoll](guide.de.md#status-bericht-und-protokoll) erklärt jeden Teil davon.

Dieser Testlauf kommt ein paar Tage nach der ersten Synchronisation. Paperless hat zwei neue Dokumente, einen neuen Titel, ein Dokument in seinem Papierkorb, eines mit dem ausgeschlossenen Tag *Private* und einen abgeschlossenen Import:

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/de/report-dark.png">
  <img alt="Der Bericht eines Testlaufs unter der Überschrift Testlauf – nichts wurde geändert, mit dem Knopf Bericht kopieren: die Zahlen der Änderungen, die nicht 0 sind, die unveränderten Dokumente in einem Satz, ein Filter für jede Art von Änderung und eine Liste mit einem farbigen Abzeichen, dem Dokument und der Datei jeder Änderung" src="images/de/report-light.png">
</picture>

## Status, Bericht und Protokoll

--8<-- "README.de.md:status"

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/de/status-error-dark.png">
  <img alt="Der Status von Paperless Sync nach einem Lauf mit einem Fehler: der Zustand Mit Fehlern abgeschlossen in Rot, die Zeiten des letzten Laufs, des letzten erfolgreichen Laufs und des nächsten geplanten Laufs, und darunter ein Kasten, der das Dokument nennt, dessen Herunterladen gescheitert ist" src="images/de/status-error-light.png">
</picture>

--8<-- "README.de.md:status-report"

<a id="look-up-a-document"></a>

### Ein Dokument nachschlagen

--8<-- "README.de.md:look-up"

### Aktivität

--8<-- "README.de.md:activity"

<a id="being-notified"></a>

### Benachrichtigungen

--8<-- "README.de.md:notifications"

<a id="command-line"></a>

## Kommandozeile

--8<-- "README.de.md:command-line"

## FAQ und Fehlerbehebung

Die [FAQ](faq.de.md) beantworten die häufigen Fragen, etwa was mit einer Bearbeitung einer gespiegelten Datei geschieht, wohin gelöschte Dateien gehen und wie lange die erste Synchronisation dauert. Die [Fehlerbehebung](troubleshooting.de.md) führt von einer Fehlermeldung, einem Lauf, der scheitert, oder einer Datei, die fehlt, zu ihrer Ursache und ihrer Lösung.

--8<-- "README.de.md:help"
