# IMAP Cleaner 2.0

Wir entwickeln auf `feature/continuous-cleaner`. Der Ausgangspunkt ist
`c7a0348` (geplanter Tag `v2.0.0-alpha.0`). Jeder Schritt ergibt einen
lauffähigen Stand. Vor jedem Tag prüfen wir einen frischen Checkout, alle
bisherigen Regressionstests und die Abnahmekriterien des Schritts. Für
IMAP-Tests verwenden wir ausschließlich zurücksetzbare Testpostfächer.
Persönliche Daten und Zugangsdaten bleiben außerhalb des Repositorys.

## Fundament

### 1. Modernisierung und Testinfrastruktur · v2.0.0-alpha.1

- PHP, Symfony, Composer-Abhängigkeiten und Docker Compose aktualisieren.
- IMAP-Anbindung evaluieren. PHPUnit, PHPStan und einen Formatter einrichten.
- Lokalen IMAP-Server, Beispielkonfiguration und synthetische Nachrichten bereitstellen.
- Bestehendes Verhalten durch automatisierte Tests dokumentieren.

**Abnahme** — Aus einem frischen Checkout lassen sich Testpostfach und
Dashboard starten. Alle drei CLI-Befehle funktionieren. Die Tests können das
Postfach befüllen, zurücksetzen und wiederholt erfolgreich durchlaufen.

### 2. Stabilisierung und Fehlerbehebung · v2.0.0-alpha.2

- Dry-Mode für Postfach und Regeln schreibgeschützt machen. Fremde
  Löschmarkierungen beim Schließen und Verschieben erhalten.
- Schleifenindex und Verschieben nach einer Wildcard-Entscheidung korrigieren.
- Domains normalisieren, Wildcards an Labelgrenzen prüfen und öffentliche
  Suffixe wie `co.uk` anhand der Public Suffix List erkennen. Seit Beta 9
  weist die Oberfläche auf die Reichweite hin und erlaubt die Regel.
- Februarstatistik, fehlerhafte Header, fehlgeschlagene IMAP-Operationen,
  Verbindungsabbrüche, Wiederholungen und Fehlermeldungen behandeln.

**Abnahme** — Regressionstests belegen unveränderte Daten im Dry-Mode,
gezielte Verschiebungen, korrekte Statistiken und Regeln auch für tiefe
Subdomains. Nach einer simulierten Unterbrechung läuft der Cleaner weiter.

### 3. Geschäftslogik trennen · v2.0.0-alpha.3

- IMAP-Client hinter einem Interface kapseln. Nachrichten, Adressen und
  Header-Parser von der Verarbeitung trennen.
- Regeln, Matcher, Klassifizierung, Entscheidungsoptionen und Ausführung in
  eigenständige Komponenten auslagern. Die CLI übernimmt Ein- und Ausgabe.
- Dateibasierte Listen einschließlich VCF vorerst weiterverwenden.

**Abnahme** — Klassifizierung und alle Entscheidungen sind ohne Terminal
und ohne echten IMAP-Server testbar. Der interaktive Modus und vorhandene
Dateiformate bestehen die bisherigen Tests.

## Kernprodukt

### 4. SQLite und Persistenz · v2.0.0-alpha.4

- Migrationen und Repositories für Konten, Regeln, Nachrichten, Prüfungen,
  Aktionen, Ereignisse und Statistiken einführen. Passwörter extern halten.
- Nachrichten über Konto, Ordner, UIDVALIDITY und UID referenzieren.
- Manuelle und dynamische Regeln, VCF und Statistiken mit Herkunft importieren.
  Export, Backup und Wiederherstellung vorsehen.

**Abnahme** — Wiederholte Importe erzeugen keine Duplikate und verändern
die Quelldateien nicht. CLI-Regeln und Statistiken bleiben nach Neustart
und Wiederherstellung verfügbar.

### 5. Background Worker und Quarantäne · v2.0.0-alpha.5

- Worker vom Webserver entkoppeln. Unbekannte Nachrichten in einen
  konfigurierbaren Ordner verschieben und dort dauerhaft referenzieren.
- Offene Fälle und IMAP-Aktionen speichern. Nach Entscheidungen alle passenden
  offenen Fälle neu bewerten. Änderungen durch andere Mailclients beachten.
- Kontrolliertes Beenden und Wiederaufnahme ermöglichen. CLI-Befehle
  `review:list`, `review:interactive` und `review:process` ergänzen.

**Abnahme** — Der Worker läuft unbeaufsichtigt. Nach Neustart oder Abbruch
bleiben Fälle verfügbar, ohne Aktionen doppelt auszuführen. Freigabe und
Sammelverarbeitung durch eine Wildcard funktionieren über die CLI.

### 6. Klassifizierung im Browser · v2.0.0-beta.1 · MVP

- Geschützte Web-UI und API für offene Fälle mit Gruppierung nach Absender
  und Domain, Betreff, Empfangszeit, Anzahl und sicherer Textvorschau bauen.
- Adresse oder Domain erlauben, blockieren oder grau einstufen. Wildcards
  mit Trefferzahl vorschlagen. Einmalig freigeben, als Spam behandeln oder
  später entscheiden. Keine externen E-Mail-Inhalte laden.
- Mobile Bedienung, nächste Gruppe, Rückmeldungen und konkurrierende
  Entscheidungen berücksichtigen.

**Abnahme** — Alle CLI-Entscheidungen funktionieren im Browser und auf
dem Smartphone. Sie überleben einen Reload. Der Worker läuft parallel weiter.

## Produktivbetrieb

Endgültiges Löschen bleibt eine separate, ausdrücklich aktivierte Funktion
mit Aufbewahrungsfrist.

### 7. Regelverwaltung · v2.0.0-beta.2

- Suchen, filtern, anlegen, bearbeiten, deaktivieren und löschen.
- Konto in der Regelliste und beim Bearbeiten anzeigen. Regeln und offene
  Prüffälle nach Konto filtern. Beim Anlegen und Importieren das Zielkonto
  wählen und bei nur einem Konto vorauswählen.
- Herkunft, Priorität, Konflikte, Trefferzahl und letzten Treffer anzeigen.
- Import, Export, VCF und eine Testfunktion für Absender bereitstellen.

**Abnahme** — Der Worker übernimmt Änderungen ohne Neustart. Die Oberfläche
erklärt die wirksame Regel und erlaubt Korrekturen ohne Dateibearbeitung.
Bei zwei gespeicherten Konten bleiben Regeln, Treffer, Vorschauen und
Entscheidungen auch für identische Absender getrennt.

### 8. Dashboard und Protokollierung · v2.0.0-beta.3

- Worker-Zustand, letzte Verbindung, Fehler, offene Fälle und Spamquote
  getrennt von Tages-, Monats- und Jahresstatistiken darstellen.
- Häufige Domains und wirksame Wildcards zeigen. Durchsuchbare Ereignisse
  mit Entscheidungsgrund, Datensparsamkeit und Aufbewahrungsfrist ergänzen.

**Abnahme** — Testdaten und Kennzahlen stimmen überein. Ausfälle und
Einzelentscheidungen sind nachvollziehbar. Alte Protokolle werden bereinigt.

### 9. Multi-Account-Betrieb des Workers · v2.0.0-beta.4

- Mehrere IMAP-Konten in einer Installation konfigurieren. Zugangsdaten
  extern halten und bestehende Einzelkonto-Konfigurationen unterstützen.
- Scans, Quarantäne und Aktionen je Konto unabhängig planen. Ein langsames
  oder ausgefallenes Konto darf andere Konten nicht blockieren.
- Status, letzten erfolgreichen Scan, Wiederholungen und Statistiken je
  Konto im Dashboard ausweisen. Offene Aktionen nach Neustart fortsetzen.

**Abnahme** — Zwei synthetische Postfächer mit identischen Absendern und
unterschiedlichen Regeln werden gleichzeitig überwacht. Bei Ausfall eines
Kontos läuft das andere weiter. Nach Wiederverbindung und Neustart gibt es
weder vertauschte Nachrichten noch doppelt ausgeführte Aktionen.

### 9a. Historische Daten über die Weboberfläche übernehmen · v2.0.0-beta.5

- Unter „Import & Export“ das Zielkonto auswählen, alte JSON-Monatsdateien
  einzeln oder gesammelt einlesen und bestehende Regellisten übernehmen.
- Vor der Bestätigung Zeitraum, Tageswerte, Summen, Duplikate und auffällige
  Jahreszahlen anzeigen. Jahreskorrekturen nur auf ausdrückliche Auswahl anwenden.
- Bestehende Daten schützen und Kontostatistiken separat exportieren.

**Abnahme** — Die Vorschau verändert keine Daten. Wiederholte Importe zählen
nichts doppelt. Fehlerhafte Dateien hinterlassen keine Teilimporte. Die
Statistiken anderer Konten und die laufenden Worker-Zähler bleiben erhalten.

### 10. Account-Verwaltung und Einstellungen in der Web-UI · v2.0.0-beta.6

- Die Weboberfläche auch ohne konfiguriertes Postfach starten. Konten
  anlegen, bearbeiten, pausieren, aktivieren und entfernen. Die bestehende
  INI-Konfiguration weiterhin unterstützen.
- IMAP-Verbindung testen, Ordner abrufen und Zielordner auswählen.
  Scan-Intervall und Dry-Run-Modus pro Konto konfigurieren.
- IMAP-Passwörter verschlüsselt in SQLite speichern. Das separate
  Verschlüsselungspasswort zur Laufzeit als Umgebungsvariable bereitstellen
  und getrennt von der Datenbank sichern.
- Neue Konten zunächst pausieren. Regeln und Statistiken vor dem ersten
  Scan importieren und den produktiven Betrieb ausdrücklich aktivieren.

**Abnahme** — Zwei Testkonten lassen sich vollständig im Browser einrichten
und unabhängig steuern. Ein Dry Run verändert keine Mails. Ein Neustart
erhält Einstellungen und Aktivierungszustand. Bei fehlendem oder falschem
Verschlüsselungspasswort bleiben die gespeicherten Zugangsdaten intakt
und die betroffenen Worker greifen nicht auf die Postfächer zu.

### 11. Performance und große Postfächer · v2.0.0-beta.7

- Pro Konto alle ungelesenen Mails, die letzten X Tage, ein Startdatum
  oder nur neue Mails ab Aktivierung auswählen.
- Header gebündelt abrufen und Absender pro Konto, Ordner, UIDVALIDITY
  und UID in SQLite speichern. Bei weiteren Scans nur fehlende Header
  laden und geänderte Regeln lokal anwenden.
- Den Fortschritt im Dashboard anzeigen. Im Dry Run den gesamten gewählten
  Bereich auswerten. Im aktiven Betrieb die Verschiebungen weiter begrenzen.

**Abnahme** — Ein Test mit 15.000 ungelesenen Mails liefert im Dry Run
vollständige Zahlen und verändert keine Mails. Ein Neustart oder eine
Regeländerung erfordert keinen erneuten Abruf bekannter Header. Neue Mails
und ein Wechsel der UIDVALIDITY werden erkannt. Die Grenzen der vier Modi
werden pro Konto geprüft.

**Spätere Option** — Bereits als gelesen markierte Jahrgänge auf Wunsch
nachträglich prüfen. Alle vier Modi in Schritt 11 berücksichtigen nur
ungelesene Mails.

### 12. Produktionsimage für Docker und Coolify · v2.0.0-beta.8

- Coolify baut das Image aus dem Git-Repository mit dem Dockerfile.
  Ein schlankes Multi-Stage-Image enthält die Weboberfläche, den Worker
  Manager und die Konto-Worker. Alle Prozesse laufen ohne Root-Rechte.
  Testserver, Testdaten und Zugangsdaten bleiben außerhalb des Images.
- Den Dienst im Homelab über einen internen DNS-Namen mit HTTPS hinter
  dem Reverse Proxy betreiben. Zugriff nur im LAN oder per VPN vorsehen.
  Die Wahl des Webservers bleibt offen.
- Prozessüberwachung und Healthchecks für Weboberfläche und Worker
  einrichten. Den Ausfall eines IMAP-Kontos getrennt vom Zustand des
  Containers behandeln.
- Das persistente Volume unter `/data`, Umgebungsvariablen, Anmeldung,
  Session-Schutz, Migrationen, Backup und Wiederherstellung prüfen.
  Einrichtung und Updates in Coolify dokumentieren.

**Abnahme** — Coolify kann das Image aus Git bauen und starten. Nach Update,
Neustart und Wiederherstellung bleiben Konten, Regeln, Statistiken und
offene Aktionen erhalten. Ein langsamer IMAP-Verbindungstest blockiert
weder das Dashboard noch den Healthcheck.

### 13. Review Queue im Dry Run

- Nach einem abgeschlossenen Dry Run die unbekannten Mails je Konto
  gruppiert nach Absender oder Domain anzeigen. Vorschauen erst bei Bedarf
  schreibgeschützt aus dem Posteingang laden.
- Vor dem Speichern die Anzahl betroffener Mails anzeigen. Dauerhafte Regeln
  für Absender, Domains und Wildcards sofort in der Simulation anwenden.
- Simulierte und echte Fälle getrennt halten. Einmalaktionen bleiben der
  echten Quarantäne vorbehalten.

**Abnahme** — Auch bei großen Postfächern lassen sich Regeln vor der Aktivierung
anhand echter Mails verfeinern. Ordner, Lesestatus, Trefferstatistiken und
vorgemerkte Verschiebungen bleiben unverändert. Der aktive Worker verwendet
die gespeicherten Regeln beim nächsten Scan.

## Triage und MCP

### 14. Triage in der Weboberfläche · v2.0.0-beta.13

- Neue und bestehende offene Mails starten mit `needs-triage`. Im Dry Run
  und in der Quarantäne lassen sich einzelne Mails auf `in-triage` oder
  `needs-manual-triage` setzen und wieder zurückstellen.
- Status, Begründung, Bearbeiter und Zeitpunkt je Konto und Mail speichern.
  Die Review Queue nach Status filtern und die Anzahlen im Dashboard zeigen.

**Abnahme** — Der gesamte Ablauf lässt sich manuell durchspielen. Scans und
Neustarts erhalten den Status. Statusänderungen erzeugen weder Regeln noch
Verschiebungen und verändern den Lesestatus nicht.

### 15. MCP-Server mit Lesezugriff · v2.0.0-beta.14

- Streamable HTTP im bestehenden Container anbieten. MCP bleibt bis zur
  Freigabe deaktiviert. In Settings API-Keys mit Kontofreigaben erzeugen
  und widerrufen, nur Hashes speichern und die Einrichtung für Codex und
  Claude Code anzeigen. Zugriffe ohne Schlüssel oder Mailtexte protokollieren.
- Mit `list_accounts`, `get_triage_stats`, `get_triage_batch` und
  `get_message_preview` freigegebene Mails untersuchen. Für mehrere
  Vorschauen eine IMAP-Verbindung nutzen.
- Mit `get_domain_summary`, `get_sender_history` und `preview_rule` die
  Verteilung und die Auswirkungen möglicher Regeln prüfen.

**Abnahme** — Ein MCP-Client analysiert 500 Testmails in Gruppen und schlägt
Regeln vor. Kontogrenzen und Widerruf werden geprüft. Postfach, Triage und
Regeln bleiben unverändert.

### 16. Autonome KI-Triage · v2.0.0-beta.15

- Schreibrechte je Schlüssel und Konto für Whitelist, Graylist und Blacklist
  getrennt nach Absender, Domain und Wildcard vergeben. Nur zu vorliegenden
  Fällen passende Regeln erlauben, breite Wildcards gesondert absichern und
  Konflikte prüfen.
- Gruppen mit `reserve_triage_batch` zeitlich begrenzt reservieren. Mit `create_rule`,
  `mark_for_manual_triage` und `submit_triage_batch` eindeutige Fälle
  den drei Listen zuordnen und unklare Fälle mit Begründung an Menschen übergeben.
- Herkunft und Entscheidungen pro Durchlauf protokollieren, Ergebnisse
  anzeigen und neu erstellte Regeln gemeinsam deaktivierbar machen.

**Abnahme** — Ein Client arbeitet die Queue im Dry Run selbstständig ab.
Unklare Fälle bleiben zur manuellen Prüfung sichtbar. Abgebrochene
Reservierungen laufen aus. Ein Durchlauf ist nachvollziehbar und seine
neuen Regeln lassen sich deaktivieren, ohne bestehende Regeln zu verändern.

### 17. MCP-Reservierungen und Entscheidungsgrundlagen · v2.0.0-beta.16

- Eigene aktive Reservierungen mit `list_triage_runs` anzeigen und mit
  `release_triage_batch` vorzeitig freigeben. Gespeicherte Entscheidungen
  und Regeln bleiben erhalten.
- In `preview_rule` Konflikte mit Regeln, manuellen Prüfungen und anderen
  Reservierungen vor dem Speichern erkennen.
- In `get_sender_history` die wirksame Regel und weitere Treffer nach
  Priorität mit Herkunft, Zeitpunkt und verfügbaren Begründungen zeigen.
- SPF-, DKIM- und DMARC-Ergebnisse aus vertrauenswürdigen
  Authentication-Results-Headern in Vorschauen bereitstellen. Fehlende
  oder nicht vertrauenswürdige Ergebnisse kenntlich machen.

**Abnahme** — Ein Client kann einen unterbrochenen Lauf ohne Wartezeit
freigeben, Konflikte vorab erkennen und Einstufungen nachvollziehen.
Konten und Schlüssel bleiben getrennt. Vorschauen ändern den Lesestatus nicht.

### 18. Kampagnen, Glob-Regeln und Einzelentscheidungen · v2.0.0-beta.17

- Domain- und Adress-Globs mit `*` und `?` pro Domainlabel oder
  lokalem Adressteil in SQLite, Worker, Web-UI, JSON-Import und -Export
  sowie MCP unterstützen. Bestehende Wildcards behalten ihre Bedeutung.
- Vorschau mit Konflikten, Beispielen, betroffenen Absendern und Domains
  sowie verfügbaren historischen Treffern erweitern.
- Kampagnen in der Web-UI und über `find_domain_patterns` prüfen.
  `suggest_rule_consolidations` schlägt mögliche Zusammenfassungen vor.
  Bestehende Regeln werden dabei weder geändert noch gelöscht.
- MCP-Rechte je Konto und Liste für beide Glob-Typen ergänzen.
  Ein separates Recht für `spam_once` erlaubt Einzelentscheidungen
  und gemischte Batches mit Begründung ohne dauerhafte Regel.
- Migration, Trefferpriorität, Konflikte, Berechtigungen, Dry Mode,
  Quarantäne und Geschwindigkeit mit großen Datenmengen testen.

**Abnahme** — Muster lassen sich prüfen und als Regel speichern.
Spam once wirkt nur auf die reservierte Mail. Im Dry Mode bleibt das
Postfach unverändert. Bestehende Schlüssel erhalten keine neuen Schreibrechte.

### 19. Automatische Tests mit GitHub Actions

- Bei Pushes und Pull Requests PHPUnit, PHPStan und den Code-Style prüfen.
  IMAP-Integrationstests mit isolierten Dovecot-Testpostfächern ausführen.
- Die Testumgebung ohne produktive Zugangsdaten bereitstellen.
  GitHub Actions baut und veröffentlicht keine Docker-Images.
  Der Image-Build bleibt vollständig bei Coolify.

**Abnahme** — Die Prüfungen laufen auf einem frischen Checkout ohne lokale
Konfiguration. Fehler sind im jeweiligen Prüfschritt sichtbar. Der Workflow
benötigt weder Registry-Zugang noch Deployment-Zugangsdaten.
