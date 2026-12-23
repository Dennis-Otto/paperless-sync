# FAQ

[← README](https://github.com/Dennis-Otto/paperless-sync/blob/main/README.de.md) · [Anleitung](guide.de.md) · [Fehlerbehebung](troubleshooting.de.md)

Die Fragen, die aufkommen, wenn Paperless Sync auf ein echtes Archiv trifft, mit kurzen Antworten und Links zu den Einzelheiten. Eine Fehlermeldung oder ein Lauf, der scheitert, ist ein Fall für die [Fehlerbehebung](troubleshooting.de.md).

## Paperless und deine Dokumente

### Ändert Paperless Sync jemals etwas in Paperless?

An keinem Dokument, das schon da ist. Die App liest die Dokumente, ihre Dateien und Prüfsummen, den Papierkorb und die Tags, Korrespondenten, Dokumenttypen und Speicherpfade. Sie bearbeitet, taggt, verschiebt oder löscht nie ein Dokument von dir.

Sie schreibt nur dies:

- **Neue Dokumente:** die Dateien des Eingangsordners und die, die jemand aus Dateien oder durch eine Regel von Flow sendet, mit den Tags, die du für sie gewählt hast.
- **Neue Tags,** mit *Fehlende Tags anlegen*, für einen Namen, den Paperless nicht hat.
- **Den Eigentümer der Dokumente, die sie selbst hochgeladen hat,** beim [Eigentum je Benutzer](guide.de.md#eigentum-je-benutzer), damit jedes zu der Person zurückkommt, die es geschickt hat.
- **Ihr eigenes Konto,** wenn du es [von den Einstellungen anlegen](guide.de.md#the-account-of-the-app) lässt.

Ist der Eingang aus und *Gruppe, die Dateien senden darf* leer, braucht das Konto der App keine Berechtigung über das Anzeigen hinaus.

### Erreichen meine Änderungen in Nextcloud Paperless?

Nein. Paperless ist die Quelle des Archivs, und die App schickt nichts daraus zurück: keine Bearbeitung, keine Umbenennung, keine Löschung. Eine Synchronisation in beide Richtungen ist [nicht geplant](roadmap.md#not-planned). Die Wege nach Paperless sind der Eingangsordner, *An Paperless senden* in Dateien und Regeln von Flow, und jeder erzeugt ein neues Dokument.

### Was braucht das Paperless-Konto der App?

Ein eigenes Konto mit einem API-Token, das die zu spiegelnden Dokumente anzeigen und herunterladen kann. Die Einstellungen [legen es für dich an](guide.de.md#the-account-of-the-app), mit nur den Berechtigungen, die deine Module brauchen, und **Verbindung testen** nennt jede, die ihm fehlt.

- **Gehören ihm die Dokumente auch,** erreicht ihr Papierkorb den Gelöscht-Ordner sofort. Die [Anleitung](guide.de.md#paperless-verbindung) zeigt, wie das geht, ohne den Menschen, denen sie jetzt gehören, den Zugriff zu nehmen.
- **Der Eingang** braucht zusätzlich **Hinzufügen** für Dokumente und **Anzeigen** für Paperless-Aufgaben, und *Fehlende Tags anlegen* **Hinzufügen** für Tags. Das Konto findet nur Tags ohne Eigentümer, seine eigenen und die, die mit ihm geteilt sind, also teile vorhandene Tags zuerst mit ihm.
- **Nimm keinen Superuser:** Er sähe den ganzen Papierkorb, aber sein Token beherrscht ganz Paperless. Das [Sicherheitsdesign](security.md) erklärt, warum.

## Das Archiv in Nextcloud

### Was passiert, wenn ich eine gespiegelte Datei bearbeite?

Die Dateien des Archivs sind ein Spiegel von Paperless und mit Absicht nur zum Lesen da. Eine Bearbeitung bleibt, solange ihr Dokument in Paperless gleich bleibt. Ändert sich das Dokument dort, kann ein Lauf die Datei neu aus Paperless schreiben, je nach Änderung, und die [Dateikonflikt-Regel](guide.de.md#dateikonflikt-regel) entscheidet über deine Bearbeitung:

- **Synchronisierte Datei ersetzen**, der Standard: Der Lauf schreibt den Inhalt von Paperless in dieselbe Datei, sodass ihre Freigaben und Versionen bleiben. Deine Bearbeitung bleibt als frühere Version erhalten, unter *Versionen* in den Details der Datei, in jedem Lauf: *Jetzt synchronisieren* läuft als Hintergrundjob, wie ein geplanter Lauf.
- **Überspringen und Konflikt melden:** Deine Bearbeitung bleibt, und jeder Lauf meldet einen Konflikt für das Dokument, bis du die Datei löschst oder verschiebst; solange bleibt die Kopie veraltet. Eine Kopie, die niemand bearbeitet hat, ist kein Konflikt, und der Lauf aktualisiert sie.

Eine Kopie, die du umbenennst oder verschiebst, bleibt, wo du sie hingelegt hast, als eigene Datei, und der nächste Lauf schreibt das Dokument neu an seinen Pfad; eine, die du löschst, kommt auf dieselbe Weise zurück. Um eine eigene Fassung zu behalten, kopiere die Datei aus dem Archiv heraus, und bearbeite Dokumente in Paperless. Ein Hinweis über der Liste des Archivs in Dateien sagt das ebenfalls, auch denen, die es über eine Freigabe erreichen.

### Was passiert, wenn ein Dokument in Paperless eine neue Version bekommt?

Paperless-ngx 3.x hält Versionen eines Dokuments, und seine Kopie folgt der neuesten. Eine neue Datei für ein Dokument, etwa ein digital erzeugtes PDF zu einem Scan, ersetzt im nächsten Lauf den Inhalt seiner Kopie. Sie bleibt dieselbe Datei mit ihren Freigaben, und Nextcloud bewahrt den vorherigen Inhalt als Version auf. Eine Version eines anderen Typs gibt der Kopie ihre Dateiendung, etwa `.txt` für einen Text.

Führst du Dokumente als Versionen eines anderen zusammen, was Paperless-ngx 3.1 anbietet, sind die zusammengeführten Dokumente keine eigenen Dokumente mehr. Ihre Kopien zählen als fehlend und wandern nach den erforderlichen Läufen ohne das Dokument in den Gelöscht-Ordner ([Löscheinstellungen](#welche-löscheinstellungen-brauche-ich)), während die Kopie des Dokuments, das sie aufgenommen hat, ihren Inhalt erhält.

### Wohin gehen gelöschte Dateien?

Das hängt davon ab, was sie löscht:

| Was geschieht | Wohin die Kopie geht |
| --- | --- |
| Das Dokument kommt in den Papierkorb von Paperless | In den Gelöscht-Ordner, unterhalb des Datums des Papierkorbs in der Zeitzone des Zielbenutzers, etwa `_Gelöscht/2026-08-27/Beispiel GmbH/Rechnung/2026/…`, oder es bleibt mit dem Papierkorb-Verhalten *Archivdatei am Ort behalten* im Archiv |
| Es wird in Paperless wiederhergestellt | Zurück ins Archiv |
| Es wird in Paperless endgültig gelöscht | Nach der eingestellten Zahl vollständiger Scans in Nextcloud gelöscht, nur wenn *Nextcloud-Kopie löschen, nachdem Paperless das Dokument endgültig gelöscht hat* an ist; sonst bleibt es im Gelöscht-Ordner |
| Es bekommt einen ausgeschlossenen Tag oder wieder den Posteingangs-Tag | Im nächsten Lauf in Nextcloud gelöscht |
| Es verliert seinen letzten [Tag zum Spiegeln](guide.de.md#welche-dokumente-das-archiv-spiegelt) oder verlässt die [gespeicherte Ansicht](guide.de.md#eine-gespeicherte-ansicht-spiegeln), die das Archiv spiegelt | Im nächsten Lauf in Nextcloud gelöscht |
| Du löschst es in Nextcloud | In deinen Papierkorb, und der nächste Lauf schreibt es neu |
| Eine Datei des Eingangs nach ihrem Import | In Nextcloud gelöscht, wenn *Quelldatei nach erfolgreichem Import entfernen* an ist |

Jede Kopie, die die App in Nextcloud löscht, und jeder Ordner, den sie leert, nimmt diesen Weg:

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/diagrams/where-a-copy-goes-that-paperless-sync-deletes.de.dark.svg">
  <img src="images/diagrams/where-a-copy-goes-that-paperless-sync-deletes.de.svg" alt="Wohin eine Kopie geht, die Paperless Sync löscht: Eine Kopie, die Paperless Sync in Nextcloud löscht, ist endgültig weg, wenn die App Gelöschte Dateien von Nextcloud aus ist. Sonst verschiebt der Lauf sie in den Papierkorb des Zielbenutzers, der sie wiederherstellen kann, bis die Aufbewahrungszeit des Papierkorbs endet, gleich ob der Zeitplan, Jetzt synchronisieren oder occ den Lauf gestartet hat.">
</picture>

Nur der Zielbenutzer sieht diesen Papierkorb, unter *Gelöschte Dateien* in *Dateien*; mit Eigentum je Benutzer hat jeder Benutzer die Kopien seiner eigenen Dokumente in seinem. Nextcloud leert ihn nach seiner Aufbewahrungszeit, standardmäßig 30 Tage, oder früher, wenn das Kontingent des Benutzers den Platz braucht. Die [Löschsicherheit](guide.de.md#löschsicherheit) beschreibt, wann die App überhaupt löscht.

### Welche Löscheinstellungen brauche ich?

Das hängt davon ab, wie lange das Archiv eine Kopie behalten soll, die Paperless nicht mehr hat. Die Vorgaben behalten jede Kopie: Ein Dokument im Papierkorb von Paperless wandert nach `_Gelöscht`, und eine Kopie wird nie gelöscht. Drei Fragen führen zu den Einstellungen von *Wenn Paperless ein Dokument löscht*, und die [Anleitung](guide.de.md#deletion-safety) erklärt jede:

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/diagrams/which-deletion-settings-do-i-need.de.dark.svg">
  <img src="images/diagrams/which-deletion-settings-do-i-need.de.svg" alt="Welche Löscheinstellungen du brauchst: Die Gruppe Wenn Paperless ein Dokument löscht beantwortet drei Fragen. Erstens, wohin die Kopie eines Dokuments kommt, das in den Papierkorb von Paperless ging: Mit dem Verhalten beim Paperless-Papierkorb In Gelöscht-Ordner verschieben, der Vorgabe, wandert sie nach _Gelöscht, unter den Tag, an dem das Dokument in den Papierkorb kam, und kehrt zurück, wenn das Dokument wiederhergestellt wird; mit Archivdatei am Ort behalten bleibt sie, wo sie ist. Zweitens, ob die Kopie auch geht, wenn Paperless das Dokument endgültig gelöscht hat: Bleibt Nextcloud-Kopie löschen, nachdem Paperless das Dokument endgültig gelöscht hat aus, die Vorgabe, bleibt die Kopie; ist es an, kommt die Kopie nach N vollständigen Scans ohne das Dokument in den Papierkorb ihres Benutzers in Nextcloud, wobei N die Einstellung Erforderliche aufeinanderfolgende Läufe ohne das Dokument ist, drei als Vorgabe. Drittens, mit diesem Schalter an, ob auch die Kopie eines Dokuments gelöscht wird, das verschwindet, ohne dass der Papierkorb es zeigt, etwa eines im Papierkorb eines anderen Eigentümers, den das Konto der App nicht sieht: Mit Auch Kopien von Dokumenten löschen, die ohne den Paperless-Papierkorb verschwunden sind, kommt die Kopie nach N vollständigen Scans in den Papierkorb ihres Benutzers, ohne _Gelöscht, auch wenn Paperless das Dokument noch wiederherstellen kann; bleibt es aus, die Vorgabe, wandert die Kopie nach N vollständigen Scans nach _Gelöscht, oder sie bleibt mit Archivdatei am Ort behalten, wo sie ist, und wird nicht gelöscht. Die Fragen sind indigo, die sicheren Vorgaben grün, der andere Weg, Kopien zu behalten, blau und die Schalter, die Kopien löschen, bernsteinfarben.">
</picture>

### Kann ich die Pfadvorlage später ändern?

Ja. Die nächsten Läufe verschieben jede Datei an den Pfad der neuen Vorlage, ohne sie erneut herunterzuladen.

- **Probiere sie zuerst aus:** Die Vorschau unter der Vorlage zeigt die neuen Pfade der neuesten Dokumente, während du tippst, und ein Testlauf vor dem Speichern listet eine Verschiebung für jede Datei auf.
- **In einem großen Archiv dauert es eine Weile,** und es zeigt so lange das alte und das neue Schema nebeneinander: 5.000 Dokumente brauchen mit einem Batch von 100 insgesamt 50 Läufe.
- **Ordner, die die Verschiebungen leer hinterlassen,** gehen, wenn *Leere Ordner nach Verschiebungen und Löschungen entfernen* an ist, samt ihren Freigaben. Ein Ordner, der in Nextcloud leer aussieht, aber noch Dateien enthält, die Nextcloud nicht kennt, etwa über SMB gespeicherte, bleibt. Teile also den Archivordner, den die Vorlage nicht ändert, statt der Ordner darin.
- **Ein neuer Archiv- oder Basisordner** verschiebt die Dateien des Archivs ebenfalls, aber nicht die Kopien im Gelöscht-Ordner, und die alten Ordner bleiben zurück. Entferne sie, sobald die Verschiebungen fertig sind.

### Können mehrere Benutzer das Archiv sehen?

Ja, über Nextcloud: Der Zielbenutzer teilt den Ordner des Archivs mit ihnen oder mit einer Gruppe von ihnen, wie es [Entscheidung 0002](decisions/0002-the-filesystem-api-of-nextcloud.md) vorsieht. Teile es nur zum Lesen, da nichts von dort zu Paperless zurückgeht und ein Lauf eine bearbeitete Kopie ersetzen oder eine gelöschte neu schreiben kann; teile den Eingangsordner nur mit denen, die Dokumente an Paperless schicken dürfen. Mit dem [Eigentum je Benutzer](guide.de.md#eigentum-je-benutzer) erhält stattdessen jeder Benutzer ein eigenes Archiv, mit den Dokumenten, die seinem Benutzer von Paperless gehören.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/diagrams/sharing-the-archive-with-your-household.de.dark.svg">
  <img src="images/diagrams/sharing-the-archive-with-your-household.de.svg" alt="Das Archiv mit deinem Haushalt teilen: Jeder Lauf schreibt die Dokumente des Haushalts aus Paperless-ngx in den Ordner Archiv des Zielbenutzers. Der Zielbenutzer teilt den Ordner Archiv selbst, den die Pfadvorlage nicht ändert, mit der Gruppe des Haushalts in Nextcloud, Nur anzeigen, damit jedes Mitglied die Dokumente in Dateien im Web, mit dem Desktop-Client und in der Nextcloud-App auf dem Handy findet. Den Ordner Eingang teilt er mit denen, die Dokumente senden dürfen, mit der Berechtigung zum Bearbeiten, damit sie hineinscannen oder hineinspeichern, und der nächste Lauf schickt die Dateien an Paperless. Jemand ohne Konto, etwa eine Steuerberatung, erhält einen geteilten Link auf einen Ordner, Nur anzeigen, mit einem Ablaufdatum und einem Passwort. Statt eines gemeinsamen Archivs gibt das Eigentum je Benutzer jedem Mitglied ein eigenes Archiv, mit den Dokumenten, die ihm in Paperless gehören. Paperless-ngx ist grün, die Ordner von Nextcloud blau, die Menschen orange und der andere Weg indigo.">
</picture>

### Kann ich die Kopien nach ihren Tags finden?

Ja, mit den [Tags in Nextcloud](guide.de.md#tags-in-nextcloud). Jede Kopie trägt dann die Tags ihres Dokuments als kollaborative Tags von Nextcloud, also filtert Dateien das Archiv nach ihnen, in seiner Ansicht *Schlagworte*, und die Suche von Nextcloud findet die Kopien nach ihnen. Sie folgen jeder Änderung in Paperless mit dem nächsten Lauf, und nur Administratoren können sie zuweisen. Die Tags, die Leute in Nextcloud anlegen, bleiben ihre.

Die Namen dieser Tags sehen alle Benutzer von Nextcloud, auch die, die das Archiv nicht öffnen können. Schalte die Einstellung nur ein, wenn alle die Namen sehen dürfen.

### Kann jeder Benutzer seine eigenen Dokumente erhalten?

Ja, wenn die Dokumente deines Paperless Eigentümer haben: Stelle *Wer die Dokumente erhält* auf *Jeder Benutzer, die ihm in Paperless gehören*. Jeder Benutzer von Nextcloud erhält dann die Dokumente des Benutzers von Paperless mit derselben ID, oder dessen, den eine Tabelle nennt, in seinen eigenen Dateien. Die Dateien seines Eingangs werden in Paperless seine. Der Zielbenutzer erhält die Dokumente, die sonst niemand erhält.

Mit *Jeder Benutzer, die ihm in Paperless gehören oder die er ansehen darf* erhalten sie auch eine Kopie jedes Dokuments, das Paperless mit ihnen teilt, die zu ihrem Kontingent zählt. Ein Administrator verbindet Paperless weiterhin mit einem Token, dessen Konto die Dokumente jedes Benutzers sehen muss. [Eigentum je Benutzer](guide.de.md#eigentum-je-benutzer) und [Dokumente, die Paperless teilt](guide.de.md#dokumente-die-paperless-teilt) haben die Einzelheiten.

Ohne Eigentümer in Paperless gibt eine Tabelle jedem Benutzer die Dokumente [mit einigen Tags](guide.de.md#tags-die-ein-benutzer-sehen-darf) oder [aus einer gespeicherten Ansicht](guide.de.md#a-saved-view-for-one-user), etwa einer Steuerberatung die dieses Jahres, während dein Archiv vollständig bleibt.

### Kann ich den Zielbenutzer ändern?

Ja, aber die App merkt sich, was sie für jeden Zielbenutzer geschrieben hat. Ein anderer Zielbenutzer beginnt ein neues Archiv, das die Läufe neu aus Paperless schreiben, und das Archiv des vorigen Benutzers bleibt, wie es ist, ohne weitere Aktualisierung. Um ein Archiv einem anderen Benutzer zu geben, teile es stattdessen mit ihm, oder lösche das alte, sobald das neue vollständig ist.

### Zählt das Archiv zu einem Kontingent?

Ja, die Dateien gehören dem Zielbenutzer, also gilt das Kontingent dieses Benutzers. Ist es voll, hört der Lauf beim ersten Fehler auf zu schreiben und zeigt einen Hinweis, dass Nextcloud keine Dateien im Archiv speichern kann (`EXPORT STOPPED` auf der Kommandozeile); er macht weiter, sobald wieder Platz ist.

### Funktioniert es mit Objektspeicher wie S3?

Ja. Die App schreibt über die Datei-API von Nextcloud, die verbirgt, wo die Dateien liegen, also verwenden das Archiv und der Eingang den primären Speicher von Nextcloud, lokal oder Objektspeicher wie S3, wie jede andere Datei. Version 0.1.10 hat das Hochladen von Dateien des Eingangs aus Objektspeicher repariert, und die End-to-End-Tests laufen in jeder Änderung der App auch auf S3-Objektspeicher.

## Einrichtung und Betrieb

### Wie lange dauert die erste Synchronisation?

Etwa die Zahl der Dokumente geteilt durch die Batchgröße, mal das Intervall: Mit den Standardwerten, einem Batch von 100 und 5 Minuten, brauchen 5.000 Dokumente 50 Läufe, vier Stunden oder mehr. Bis der erste Lauf erfolgreich war, macht [Erste Schritte](guide.de.md#getting-started-in-the-settings) in den Einstellungen diese Schätzung nach einem Testlauf für dein Archiv. Ein größerer Batch, bis zu 1.000, macht es schneller; dann lädt jeder Lauf mehr auf einmal herunter. Jeder Lauf nimmt die Dokumente, die Paperless zuletzt hinzugefügt hat, zuerst, sodass neue Dokumente nicht hinter dem Rückstau warten, und sein Bericht zählt die Dokumente, die auf den nächsten Lauf warten, als übersprungen. Jeder spätere Lauf ändert nur, was sich in Paperless geändert hat.

Um ein großes Archiv in einem Zug zu importieren, lass die geplante Synchronisation aus und führe auf dem Server `occ paperless_sync:run --unlimited` aus: Es macht jede fällige Änderung, so lange es dauert, und die [Kommandozeile](guide.de.md#kommandozeile) erklärt den Rest.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/diagrams/the-first-synchronization.de.dark.svg">
  <img src="images/diagrams/the-first-synchronization.de.svg" alt="Die erste Synchronisation: Mit gespeicherter Verbindung und noch ausgeschalteter Synchronisation listet ein Testlauf, was der erste Lauf schreiben würde, und Erste Schritte schätzt, wie lange die erste Synchronisation dauert. Dann wird die geplante Synchronisation eingeschaltet und gespeichert. Der Cron von Nextcloud startet den Hintergrundjob der App höchstens alle fünf Minuten, und sobald das Intervall vergangen ist, exportiert ein Lauf die Dokumente, die Paperless zuletzt hinzugefügt hat, zuerst, bis zur Batchgröße, 100 als Vorgabe; sein Bericht zählt die anderen als übersprungen. Solange Dokumente übrig sind, nimmt der nächste Lauf nach dem Intervall den nächsten Batch: Mit den Standardwerten brauchen 5.000 Dokumente 50 Läufe, vier Stunden oder mehr. Dann ist das Archiv vollständig, und jeder spätere Lauf ändert nur, was sich in Paperless geändert hat. Stattdessen lässt sich ein großes Archiv auf dem Server in einem Zug importieren, mit noch ausgeschaltetem Zeitplan, mit occ paperless_sync:run --unlimited. Deine Schritte sind orange, die Fragen indigo, die Läufe blau und das vollständige Archiv grün.">
</picture>

### Wie oft läuft es?

Im Intervall der Einstellungen, standardmäßig 5 Minuten und höchstens ein Tag, als Hintergrundjob von Nextcloud, der den System-Cron braucht.

- **Sofort:** *Jetzt synchronisieren* reiht einen Lauf ein, den die nächsten Hintergrundjobs starten, innerhalb von fünf Minuten, und `occ paperless_sync:run` führt einen in der Shell aus. Das Intervall zählt dann ab ihm.
- **In Sekunden:** Mit dem [Webhook](guide.de.md#änderungen-in-sekunden) bringt ein Arbeitsablauf von Paperless jedes neue oder geänderte Dokument zwischen den Läufen.
- **Einer auf einmal:** Ein Lauf, der noch beschäftigt ist, hält den nächsten zurück. Einstellungen, die du solange speicherst, gelten ab dem nächsten Lauf.
- **Ein Testlauf** ändert nichts und verschiebt den nächsten Lauf nicht.

### Kann eine Änderung Nextcloud in Sekunden erreichen?

Ja, mit einem Arbeitsablauf von Paperless, der bei *Dokument hinzugefügt* und *Dokument aktualisiert* den Webhook der App aufruft: Die Kopie des Dokuments ändert sich dann in Sekunden, nach denselben Regeln wie in einem Lauf, ohne einen Container neben Paperless, seinen Medienordner oder ein Passwort von Nextcloud. *Wann synchronisiert wird* in den Einstellungen hat die Adresse und das Geheimnis, und [Änderungen in Sekunden](guide.de.md#änderungen-in-sekunden) die Schritte in Paperless. Dokumente im Papierkorb und gelöschte warten weiter auf die geplanten Läufe, die die fehlenden Scans zählen, die die Löschsicherheit verlangt.

### Gibt es eine Kommandozeile?

Ja: `occ paperless_sync:run`, `paperless_sync:status`, `paperless_sync:explain`, `paperless_sync:forget` und `paperless_sync:create-account`, mit JSON-Ausgabe und Exit-Codes für Skripte und Überwachung. Die [Kommandozeile](guide.de.md#kommandozeile) beschreibt sie.

### Kann ich mehrere Paperless-Instanzen verbinden?

Nein, ein Nextcloud-Server verbindet sich mit einem Paperless, mit einem Zielbenutzer, oder mit dem [Eigentum je Benutzer](guide.de.md#eigentum-je-benutzer) einem Archiv für jeden Benutzer. Ob sich mehr lohnen, ist eine Frage für einen [Funktionswunsch](https://github.com/Dennis-Otto/paperless-sync/issues/new?template=feature_request.yml).

### Funktioniert Paperless unter einem Unterpfad oder hinter einem Reverse Proxy?

Ja. Gib die Adresse ein, unter der du Paperless im Browser öffnest, mit seinem Unterpfad, etwa `https://example.com/paperless`. Der Proxy muss die Anfragen an `/api/` mit ihrem Token durchreichen, ohne eigene Anmeldung, und Uploads annehmen, die so groß sind wie die Dateien des Eingangs. Die [Fehlerbehebung](troubleshooting.de.md#hinter-einem-reverse-proxy) hat die Einzelheiten.

### Funktioniert Paperless in Docker oder in meinem Heimnetz?

Ja, mit der Einstellung **Paperless läuft in meinem lokalen Netzwerk**, die die Adresse von Paperless nur für die Anfragen dieser App erlaubt, ohne den Schutz von Nextcloud gegen Server-Side Request Forgery für alles andere abzuschalten. Die [Anleitung](guide.de.md#paperless-im-lokalen-netzwerk) erklärt sie.

## Andere Apps und Entfernen

### Wie hängt es mit Paperless Unified Search zusammen?

[Paperless Unified Search](https://github.com/Dennis-Otto/paperless-unified-search) ist eine eigene App desselben Autors, die die Volltextsuche von Paperless in die Suche von Nextcloud bringt und ein Ergebnis in der Datei des Archivs öffnet. Sie findet ein Dokument für einen Benutzer, der seine Datei öffnen kann, über die Markierung `[P123]` im Namen, also entscheiden die Freigaben des Archivs, wer was findet. Paperless Sync funktioniert ohne sie, und es schreibt die Dateien mit den Markierungen, nach denen Paperless Unified Search sucht.

### Überlebt mein Archiv Paperless?

Ja, mit den [Metadaten neben dem Archiv](guide.de.md#metadaten-neben-dem-archiv). Die Kopien sind gewöhnliche Dateien, die jedes Programm öffnet, und der Ordner `.paperless` des Archivs fügt hinzu, was Paperless über jedes Dokument weiß: eine JSON-Datei mit seinem Titel, Korrespondenten, Dokumenttyp, seinen Tags, Notizen, Zusatzfeldern und Daten, und ein Verzeichnis des ganzen Archivs als CSV, das eine Tabellenkalkulation öffnet und ein Skript liest. So behält eine Sicherung von Nextcloud allein die Dokumente mit ihren Metadaten, und ein Wechsel zu einem anderen System beginnt bei ihnen, ohne einen Export aus Paperless.

### Wie deinstalliere ich Paperless Sync?

1. Wähle in seinen Einstellungen **Webhook ausschalten** und bei der Zustandsprüfung **Token widerrufen**, wenn du sie genutzt hast, und dann **Trennen**, was das API-Token löscht und den Zeitplan ausschaltet. Die übrigen Einstellungen bleiben für eine spätere Verbindung.
2. Entferne die App unter *Apps* oder mit `occ app:remove paperless_sync`.

Paperless bleibt, wie es ist, und das Archiv bleibt als gewöhnliche Dateien in den Dateien des Zielbenutzers, die du behalten, verschieben oder löschen kannst. Eine spätere Installation macht dort weiter, wo diese aufgehört hat, da Nextcloud behält, was die App in seiner Datenbank hat.

**Um das endgültig zu entfernen,** geht ein Administrator der Datenbank nach einer Sicherung so vor:

1. Er löscht ihre sechs Tabellen: `paperless_sync_export`, `paperless_sync_import`, `paperless_sync_send`, `paperless_sync_upload`, `paperless_sync_upload_note` und `paperless_sync_held`.
2. Er löscht die Einträge, die sagen, dass es die Tabellen gibt, `DELETE FROM oc_migrations WHERE app = 'paperless_sync'`; ohne das würde eine spätere Installation das Anlegen überspringen.
3. Er löscht die Einstellungen, `DELETE FROM oc_appconfig WHERE appid = 'paperless_sync'`, und wer den Hinweis in Dateien ausgeblendet hat, `DELETE FROM oc_preferences WHERE appid = 'paperless_sync'`.

Die Namen tragen das Präfix deiner Installation, etwa `oc_`. Die [Tags der App in Nextcloud](guide.de.md#tags-in-nextcloud), wenn du sie genutzt hast, bleiben an den Kopien; lösche sie unter *Administrationseinstellungen* → *Grundeinstellungen* → *Kollaborative Schlagworte*.
