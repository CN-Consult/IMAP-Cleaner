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
  Suffixe wie `co.uk` anhand der Public Suffix List ausschließen.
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

### 10. Docker und Coolify · v2.0.0-rc.1

- Multi-Stage-Image mit Webserver und überwachtem Worker in einem Container
  ohne Root-Rechte bereitstellen. Healthchecks für beide einrichten.
- Umgebungsvariablen, persistentes Volume unter `/data`, Migrationen,
  Anmeldung, Session-Schutz, Backup und Restore prüfen.
- Coolify-Deployment dokumentieren und Builds und Tests über GitHub Actions automatisieren.

**Abnahme** — Deployment aus Git, Updates, Neustarts, Fehlererholung und
Wiederherstellung funktionieren ohne Datenverlust. Keine Zugangsdaten im Image.

## Weiterentwicklung

### 11. Praxistest und Komfort · v2.0.0

Nach dem Praxistest priorisieren wir optionale Verbesserungen wie
Regelvorschläge, Zusammenführen redundanter Regeln, Tastatursteuerung,
Rückgängig-Funktion, Benachrichtigungen, Statistikbereinigung,
IMAP IDLE, vertrauenswürdige Authentifizierungsergebnisse und Dark Mode.
Endgültiges Löschen bleibt eine separate, ausdrücklich aktivierte Funktion
mit Aufbewahrungsfrist.

**Abnahme** — Der Dauerbetrieb ist im Praxistest stabil. Für jede ausgewählte
Erweiterung gibt es einen reproduzierbaren Test. Ungewählte Ideen bleiben
im Backlog und blockieren die Freigabe nicht.
