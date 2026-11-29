# Gemeinsamer Lernstand: Trainer und Karteikarten-App

Stand 29.11.2026, vereinbart mit SveTho. Schritt 1 ist umgesetzt, Schritt 2 ist für später geplant.

## Ziel

Egal, ob Du eine Italienisch-Karte im Italienisch-Trainer oder in der Karteikarten-App lernst: Es gibt **einen** Lernstand.
Die ITS-Karteikarten auf inti.svetho.net sind vorerst ausgenommen (eigene Anmeldung, Lernstand nur im Browser).

## Ausgangslage

- Die Trainer speichern den ganzen Fortschritt eines Benutzers in **einer** Datei (`data/u-<name>.json`), die `sync.php` liest und schreibt.
  Der Browser holt sie beim Start und beim Zurückkehren in den Tab, führt sie mit seinem Stand zusammen und schickt danach immer die ganze Datei.
- Jede Karte (`fc[<karten-id>]`) trägt den Zeitstempel `t` ihrer letzten Bewertung. Beim Zusammenführen gewinnt je Karte der neuere Stand
  (`Store.merge` in den Trainern). Eselsbrücken (`notes`) ebenso.
- Die Karteikarten-App verwendet dieselben Karten-IDs und dasselbe FSRS-5 – die Zustände sind direkt austauschbar.

## Schritt 1: Die Datenbank der App ist die einzige Stelle für den Lernstand

```
 Trainer (Browser)                         Karteikarten-App (Browser)
   │  GET/POST ganze Datei                    │  Lernpaket / Bewertungen
   ▼                                          ▼
 sync.php ──► tools/lernstand-lib.php ──► lib/lernstand-dienst.php ──► karteikarten.sqlite ◄── api.php
   │  (Rest: Lektionen, Spiele, Einstellungen, Übungen)
   ▼
 data/u-<name>.json
```

- **`lib/lernstand-dienst.php`** (in dieser App, Namensraum `Karteikarten\Lernstand`): die ganze Logik, nur einmal vorhanden.
  - `laden(quelle, trainerbenutzer, daten)`: mischt in die Trainer-Daten
    - `fc`: zentraler Zustand, wenn neuer;
    - `notes`: Eselsbrücken;
    - `fclog`: neue Karten heute aus beiden Apps → gemeinsames Tageslimit;
    - `settings.fc…newPerDay`: Limit aus den Projekteinstellungen der App.
  - `speichern(quelle, trainerbenutzer, daten)`:
    - übernimmt neuere `fc`-Stände;
    - schreibt je neuer Bewertung eine Protokollzeile (Note geschätzt: mehr Fehler = „Nochmal“, sonst „Gut“; `cid` = `trainer:<q>:<karte>:<t>`, daher nie doppelt);
    - übernimmt Eselsbrücken;
    - schaltet abgeschlossene Lektionen sofort frei.
- **Trainer:** `tools/lernstand-lib.php` (gleich in allen drei Trainern) findet die App unter `/var/www/karteikarten`.
  - `sync.php` ruft beim Laden `lernstand_laden()` und nach dem Speichern `lernstand_speichern()` auf.
  - Die Datei `u-<name>.json` bleibt vollständig erhalten. Sie dient als Rückfall, falls die App fehlt, und hält Karten, die die App noch nicht kennt.
- **App:** Bewertungen gehen wie bisher in `zustand` und `wiederholungen`. Der Trainer sieht sie beim nächsten Laden oder Tab-Wechsel.
- **Abgleich (alle 15 Min.):** ruft `speichern()` mit der Trainer-Datei auf, laufend statt einmalig. So kommen auch Stände an, die `sync.php`
  noch keiner Karte zuordnen konnte (z. B. Inhalte, die neu im Trainer sind).
- **Konflikte:** je Karte gewinnt der neuere Zeitstempel. Ein lange offener Trainer-Tab mit altem Stand überschreibt nichts Neueres.
- **Umstieg:** Der erste Lauf führt die seit der ersten Übernahme getrennt gelernten Stände zusammen (der neuere gewinnt).
- **Ausfallsicher:** Ist die App nicht da oder tritt ein Fehler auf, arbeitet der Trainer wie bisher; Fehler landen nur im PHP-Protokoll.
  Abschalten je Trainer: `lernstand.config.php` → `['aus' => true]`.

### Bewusste Grenzen

- **Tageslimit:** Der Trainer zählt neue Karten je Karteikasten (z. B. Assimil, Dieci), die App je Projekt. Beide zählen die neuen Karten der
  jeweils anderen App mit, das Limit stammt aus der App. Darum kann der Trainer je Kasten bis zum Limit gehen.
- **Zurücksetzen in der App** wird nicht an die Trainer weitergegeben (der Trainer hätte sonst einen „leeren“ Zustand zu verarbeiten).
- **Pausieren und Markieren** gibt es nur in der App.
- Die claude.ai-Fassung des Tschechisch-Trainers bleibt für sich (kein Zugriff auf den Server).

### Prüfen

`php tests/lernstand.php ../italienisch` baut Trainer und App in einem Testordner auf und spielt durch:
- abwechselndes Lernen in beiden Apps;
- den alten, offenen Trainer-Tab;
- das Protokoll;
- Tageszähler und Tageslimit;
- den Abgleich ohne doppelte Zeilen;
- das Abschalten.

## Schritt 2 (später): Karteikasten der Trainer ablösen

Wenn sich Schritt 1 bewährt hat, ersetzt die App nach und nach den Karteikasten der Trainer. Ein Beispiel ist „Lektion abgeschlossen → jetzt lernen“
direkt ins passende Deck der App. Vorher braucht die App, was die Trainer dort zusätzlich bieten: die Ansicht „Alle Karten“ als Galerie und Overlay,
die Spiele, die den Lernstand verwenden, und die Wörter-Seite mit Lernstand. Wird gesondert geplant.
