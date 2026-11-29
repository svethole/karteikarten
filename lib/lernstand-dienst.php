<?php
// Gemeinsamer Lernstand: Die Datenbank der Karteikarten-App ist die einzige Stelle für den FSRS-Lernstand der Sprachtrainer.
//
// Benützt von
//  - der Karteikarten-App selbst (Abgleich, lib/import/sprachen.php) und
//  - den Trainern (tools/lernstand-lib.php → sync.php): beim Laden (laden) und Speichern (speichern) der Fortschrittsdatei.
// Deshalb eigener Namensraum und keine Abhängigkeit von lib/basis.php: Die Datei wird auch in fremden PHP-Prozessen eingebunden.
//
// Regel für Konflikte (wie zwischen den Geräten in den Trainern): je Karte gewinnt der neuere Zeitstempel t (ms).
// Kartenschlüssel = Karten-IDs der Trainer; eigene Karten heißen im Trainer u:<id>, hier u:<trainerbenutzer>/<id>.
// Siehe KONZEPT-LERNSTAND.md.
declare(strict_types=1);

namespace Karteikarten\Lernstand;

use PDO;

final class Dienst
{
    private const TAG_MS = 86400000;
    private array $kartenCache = [];

    /** $eigeneTransaktion = false, wenn der Aufrufer schon in einer Transaktion steckt (Abgleich der App) */
    public function __construct(private PDO $db, private array $cfg, private bool $eigeneTransaktion = true)
    {
    }

    /**
     * Für die Trainer: Dienst aus dem Ordner der Karteikarten-App öffnen (liest dessen config.php).
     * Gibt null zurück, wenn die App dort (noch) nicht eingerichtet ist – dann arbeitet der Trainer wie bisher.
     */
    public static function oeffnen(string $wurzel): ?self
    {
        $wurzel = rtrim($wurzel, '/');
        $cfg = is_file("$wurzel/config.php") ? include "$wurzel/config.php" : [];
        if (!is_array($cfg)) $cfg = [];
        $datei = (string) ($cfg['datenbank'] ?? "$wurzel/data/karteikarten.sqlite");
        if (!is_file($datei)) return null;
        $db = new PDO('sqlite:' . $datei, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $db->exec('PRAGMA busy_timeout = 8000; PRAGMA foreign_keys = ON;');
        if ((int) $db->query('PRAGMA user_version')->fetchColumn() < 1) return null;
        return new self($db, $cfg);
    }

    /* ---------- Hilfen ---------- */

    private function alle(string $sql, array $p = []): array
    {
        $st = $this->db->prepare($sql);
        $st->execute($p);
        return $st->fetchAll();
    }
    private function wert(string $sql, array $p = [])
    {
        $st = $this->db->prepare($sql);
        $st->execute($p);
        $w = $st->fetchColumn();
        return $w === false ? null : $w;
    }
    private function tun(string $sql, array $p = []): int
    {
        $st = $this->db->prepare($sql);
        $st->execute($p);
        return $st->rowCount();
    }
    private function jetzt(): int
    {
        return (int) floor(microtime(true) * 1000);
    }
    /** Lerntag beginnt um 4 Uhr früh (wie in den Trainern und der App) */
    private function tagesbeginn(int $ms): int
    {
        $d = new \DateTime('@' . intdiv($ms - 4 * 3600000, 1000));
        $d->setTimezone(new \DateTimeZone((string) ($this->cfg['zeitzone'] ?? 'Europe/Berlin')));
        $d->setTime(0, 0, 0);
        return $d->getTimestamp() * 1000 + 4 * 3600000;
    }
    private function tagesschluessel(int $ms): string
    {
        $d = new \DateTime('@' . intdiv($this->tagesbeginn($ms), 1000));
        $d->setTimezone(new \DateTimeZone((string) ($this->cfg['zeitzone'] ?? 'Europe/Berlin')));
        return $d->format('Y-m-d');
    }

    /**
     * Welches App-Konto und welches Projekt gehören zu einem Trainer-Benutzer?
     * Umkehrung von trainer_benutzer; sonst gleichnamiges Konto; sonst standard_benutzer (Einzelbetrieb).
     */
    public function zuordnung(string $q, string $trainerBenutzer): ?array
    {
        $pid = $this->wert('SELECT id FROM projekte WHERE quelle = ? AND geloescht = 0', [$q]);
        if (!$pid) return null;
        $konto = null;
        foreach ((array) ($this->cfg['trainer_benutzer'] ?? []) as $b => $map) {
            if ((is_string($map) && $map === $trainerBenutzer) || (is_array($map) && ($map[$q] ?? null) === $trainerBenutzer)) { $konto = (string) $b; break; }
        }
        if ($konto === null && $this->wert('SELECT 1 FROM benutzer WHERE name = ?', [$trainerBenutzer])) $konto = $trainerBenutzer;
        $konto ??= (string) ($this->cfg['standard_benutzer'] ?? 'svetho');
        // Das Konto muss das Projekt sehen dürfen
        $frei = $this->wert("SELECT 1 FROM freigaben WHERE projekt_id = ? AND (benutzer = ? OR benutzer = '*')", [$pid, $konto]);
        return $frei ? ['benutzer' => $konto, 'projekt' => (int) $pid] : null;
    }

    /** Karten des Projekts: Trainer-Schlüssel ↔ Karte, dazu Notiz und Trainer-Karteikasten (für die Tageszähler) */
    private function karten(int $projekt, string $q, string $tb): array
    {
        $k = "$projekt|$tb";
        if (isset($this->kartenCache[$k])) return $this->kartenCache[$k];
        // Deck → Karteikasten des Trainers (kurs:<id> = Kurskasten, genus, kleine-woerter, chat, eigene:<konto>:<deck>)
        $decks = [];
        foreach ($this->alle('SELECT id, eltern_id, schluessel FROM decks WHERE projekt_id = ?', [$projekt]) as $d) $decks[(int) $d['id']] = $d;
        $kasten = function (int $id) use (&$kasten, $decks, $q): ?string {
            $d = $decks[$id] ?? null;
            if (!$d) return null;
            $s = (string) $d['schluessel'];
            if (preg_match('/^kurs:(.+)$/', $s, $m)) return $m[1];
            if ($s === 'grundformen') return 'kurs';
            if ($s === 'genus') return $q === 'cz' ? 'rod' : 'genere';
            if ($s === 'kleine-woerter') return 'piccole';
            if ($s === 'chat') return 'chat';
            if (preg_match('/^eigene:[^:]+:(.+)$/', $s, $m)) return 'e_' . $m[1];
            return $d['eltern_id'] !== null ? $kasten((int) $d['eltern_id']) : null;
        };
        $nachSchluessel = [];
        $nachKarte = [];
        $kastenCache = [];
        foreach ($this->alle('SELECT k.id, k.schluessel, k.notiz_id, n.deck_id, n.schluessel AS nschluessel FROM karten k JOIN notizen n ON n.id = k.notiz_id
                              WHERE k.projekt_id = ? AND k.schluessel IS NOT NULL AND k.geloescht = 0', [$projekt]) as $r) {
            $key = (string) $r['schluessel'];
            // Eigene Karten: nur die des eigenen Trainer-Benutzers, Schlüssel ohne Benutzernamen
            if (str_starts_with($key, 'u:')) {
                if (!str_starts_with($key, "u:$tb/")) continue;
                $key = 'u:' . substr($key, strlen("u:$tb/"));
            }
            $did = (int) $r['deck_id'];
            $kastenCache[$did] ??= $kasten($did);
            $nkey = (string) $r['nschluessel'];
            if (str_starts_with($nkey, "u:$tb/")) $nkey = 'u:' . substr($nkey, strlen("u:$tb/"));
            $eintrag = ['karte' => (int) $r['id'], 'notiz' => (int) $r['notiz_id'], 'kasten' => $kastenCache[$did], 'nschluessel' => $nkey];
            $nachSchluessel[$key] = $eintrag;
            $nachKarte[(int) $r['id']] = $key;
        }
        return $this->kartenCache[$k] = ['schluessel' => $nachSchluessel, 'karte' => $nachKarte];
    }

    /** Schlüssel des Tagesprotokolls im Trainer (fclog): Tschechisch-Kurskasten ohne Präfix */
    private function logSchluessel(string $q, string $kasten, string $tag): string
    {
        return $q === 'cz' && $kasten === 'kurs' ? $tag : "$kasten:$tag";
    }
    /** Einstellungsschlüssel eines Kastens im Trainer */
    private function einstellungsSchluessel(string $q, string $kasten): string
    {
        return $q === 'cz' && $kasten === 'kurs' ? 'fc' : "fc_$kasten";
    }

    /* ---------- Laden: zentralen Stand in die Daten des Trainers mischen ---------- */

    /**
     * $daten = Inhalt der Fortschrittsdatei des Trainers (kann leer sein). Gibt die Daten mit dem zentralen Stand zurück:
     * fc (neuerer Zustand je Karte), notes (Eselsbrücken), fclog (neue Karten heute über beide Apps), Tageslimit aus der App.
     */
    public function laden(string $q, string $tb, array $daten): array
    {
        $z = $this->zuordnung($q, $tb);
        if (!$z) return $daten;
        ['benutzer' => $b, 'projekt' => $pid] = $z;
        $karten = $this->karten($pid, $q, $tb);
        $fc = is_array($daten['fc'] ?? null) ? $daten['fc'] : [];
        foreach ($this->alle('SELECT karte_id, st, s, d, faellig, zuletzt, erstmals, wdh, fehler, t FROM zustand z
                              WHERE z.benutzer = ? AND z.st IS NOT NULL AND z.karte_id IN (SELECT id FROM karten WHERE projekt_id = ?)', [$b, $pid]) as $r) {
            $key = $karten['karte'][(int) $r['karte_id']] ?? null;
            if ($key === null) continue;
            $t = (int) $r['t'];
            if (isset($fc[$key]['t']) && (int) $fc[$key]['t'] >= $t) continue;
            $fc[$key] = array_filter([
                'st' => $r['st'], 's' => round((float) $r['s'], 4), 'd' => round((float) $r['d'], 4), 'due' => (int) $r['faellig'],
                'last' => $r['zuletzt'] === null ? null : (int) $r['zuletzt'], 'first' => $r['erstmals'] === null ? null : (int) $r['erstmals'],
                'reps' => (int) $r['wdh'], 'lapses' => (int) $r['fehler'], 't' => $t,
            ], fn($v) => $v !== null);
        }
        $daten['fc'] = (object) $fc;

        // Eselsbrücken
        $notes = is_array($daten['notes'] ?? null) ? $daten['notes'] : [];
        $notizSchluessel = [];
        foreach ($karten['schluessel'] as $e) $notizSchluessel[$e['notiz']] = $e['nschluessel'];
        foreach ($this->alle("SELECT notiz_id, notiz, geaendert FROM zusaetze WHERE benutzer = ? AND notiz <> '' AND notiz_id IN (SELECT id FROM notizen WHERE projekt_id = ?)", [$b, $pid]) as $r) {
            $key = $notizSchluessel[(int) $r['notiz_id']] ?? null;
            if ($key === null) continue;
            if (isset($notes[$key]['t']) && (int) $notes[$key]['t'] >= (int) $r['geaendert']) continue;
            $notes[$key] = ['x' => $r['notiz'], 't' => (int) $r['geaendert']];
        }
        $daten['notes'] = (object) $notes;

        // Gemeinsames Tageslimit: neue Karten heute über beide Apps (Protokoll der App enthält auch die Trainer-Bewertungen)
        $jetzt = $this->jetzt();
        $tag = $this->tagesschluessel($jetzt);
        $fclog = is_array($daten['fclog'] ?? null) ? $daten['fclog'] : [];
        $neu = [];
        foreach ($this->alle('SELECT w.karte_id FROM wiederholungen w JOIN karten k ON k.id = w.karte_id
                              WHERE w.benutzer = ? AND k.projekt_id = ? AND w.zeit >= ? AND w.st_vorher IS NULL', [$b, $pid, $this->tagesbeginn($jetzt)]) as $r) {
            $key = $karten['karte'][(int) $r['karte_id']] ?? null;
            $kasten = $key !== null ? $karten['schluessel'][$key]['kasten'] : null;
            if ($kasten !== null) $neu[$kasten] = ($neu[$kasten] ?? 0) + 1;
        }
        foreach ($neu as $kasten => $n) {
            $lk = $this->logSchluessel($q, $kasten, $tag);
            $alt = is_array($fclog[$lk] ?? null) ? $fclog[$lk] : ['n' => 0, 'r' => 0];
            $fclog[$lk] = ['n' => max((int) ($alt['n'] ?? 0), $n), 'r' => (int) ($alt['r'] ?? 0)];
        }
        $daten['fclog'] = (object) $fclog;

        // Tageslimit für neue Karten aus den Projekteinstellungen der App (gilt je Karteikasten des Trainers)
        $einst = json_decode((string) $this->wert('SELECT einstellungen FROM benutzer WHERE name = ?', [$b]), true) ?: [];
        $limit = (int) ($einst['projekte'][$pid]['neu_pro_tag'] ?? $einst['neu_pro_tag'] ?? 20);
        $settings = is_array($daten['settings'] ?? null) ? $daten['settings'] : [];
        $geaendert = false;
        $kaesten = array_unique(array_filter(array_column($karten['schluessel'], 'kasten')));
        foreach ($kaesten as $kasten) {
            $sk = $this->einstellungsSchluessel($q, $kasten);
            $s = is_array($settings[$sk] ?? null) ? $settings[$sk] : [];
            if ((int) ($s['newPerDay'] ?? -1) === $limit) continue;
            $s['newPerDay'] = $limit;
            $settings[$sk] = $s;
            $geaendert = true;
        }
        if ($geaendert) {
            $daten['settings'] = $settings;
            // Neuerer Zeitstempel, damit der Browser die Einstellungen übernimmt (Store.merge vergleicht „updated“)
            $daten['updated'] = max((int) ($daten['updated'] ?? 0), $jetzt);
        }
        return $daten;
    }

    /* ---------- Speichern: neuere Stände des Trainers in die zentrale Datenbank ---------- */

    /**
     * Übernimmt aus den Trainer-Daten: Lernstände (neuerer gewinnt), Eselsbrücken, abgeschlossene Lektionen (Freischaltung).
     * $protokoll: neue Bewertungen als Zeile ins Protokoll (Statistik, Tageslimit). Gibt Zahlen für Meldungen zurück.
     */
    public function speichern(string $q, string $tb, array $daten, bool $protokoll = true): array
    {
        $z = $this->zuordnung($q, $tb);
        if (!$z) return ['zugeordnet' => false];
        ['benutzer' => $b, 'projekt' => $pid] = $z;
        $karten = $this->karten($pid, $q, $tb);
        $erg = ['zugeordnet' => true, 'benutzer' => $b, 'uebernommen' => 0, 'protokolliert' => 0, 'unbekannt' => 0, 'freigeschaltet' => 0, 'eselsbruecken' => 0];
        $jetzt = $this->jetzt();
        $this->db->exec($this->eigeneTransaktion ? 'BEGIN IMMEDIATE' : 'SAVEPOINT lernstand');
        try {
            $erg['freigeschaltet'] += $this->tun('INSERT OR IGNORE INTO freischaltungen (benutzer, projekt_id, sperre, zeit) VALUES (?,?,?,?)', [$b, $pid, 'benutzer:' . $b, $jetzt]);
            foreach ((array) ($daten['lessons'] ?? []) as $lid => $l) {
                if (!is_array($l) && $l !== true) continue;
                $erg['freigeschaltet'] += $this->tun('INSERT OR IGNORE INTO freischaltungen (benutzer, projekt_id, sperre, zeit) VALUES (?,?,?,?)',
                    [$b, $pid, 'lektion:' . $lid, (int) (is_array($l) ? ($l['at'] ?? $jetzt) : $jetzt)]);
            }

            $vorhanden = [];
            foreach ($this->alle('SELECT karte_id, st, wdh, fehler, t FROM zustand WHERE benutzer = ? AND karte_id IN (SELECT id FROM karten WHERE projekt_id = ?)', [$b, $pid]) as $r) {
                $vorhanden[(int) $r['karte_id']] = $r;
            }
            $upsert = $this->db->prepare('INSERT INTO zustand (benutzer, karte_id, st, s, d, faellig, zuletzt, erstmals, wdh, fehler, t) VALUES (?,?,?,?,?,?,?,?,?,?,?)
                ON CONFLICT(benutzer, karte_id) DO UPDATE SET st = excluded.st, s = excluded.s, d = excluded.d, faellig = excluded.faellig, zuletzt = excluded.zuletzt,
                erstmals = COALESCE(zustand.erstmals, excluded.erstmals), wdh = excluded.wdh, fehler = excluded.fehler, t = excluded.t, zurueck_bis = 0');
            $log = $this->db->prepare('INSERT OR IGNORE INTO wiederholungen (benutzer, karte_id, zeit, note, st_vorher, intervall, s, d, dauer, cid) VALUES (?,?,?,?,?,?,?,?,0,?)');
            foreach ((array) ($daten['fc'] ?? []) as $key => $s) {
                if (!is_array($s) || !in_array($s['st'] ?? '', ['learn', 'relearn', 'review'], true)) continue;
                $e = $karten['schluessel'][(string) $key] ?? null;
                if (!$e) { $erg['unbekannt']++; continue; }
                $kid = $e['karte'];
                $t = (int) ($s['t'] ?? 0);
                $alt = $vorhanden[$kid] ?? null;
                if ($alt && $alt['st'] !== null && (int) $alt['t'] >= $t) continue;
                $last = isset($s['last']) ? (int) $s['last'] : ($t > 1 ? $t : $jetzt);
                $upsert->execute([$b, $kid, $s['st'], (float) ($s['s'] ?? 1), (float) ($s['d'] ?? 5), (int) ($s['due'] ?? $jetzt), $last,
                    isset($s['first']) ? (int) $s['first'] : $last, (int) ($s['reps'] ?? 1), (int) ($s['lapses'] ?? 0), $t]);
                $erg['uebernommen']++;
                // Echte Bewertung im Trainer (t > 1; t = 1 sind die Startwerte einer abgeschlossenen Lektion) → Protokollzeile.
                // Die Note kennt der Trainer-Speicher nicht: mehr Fehler = „Nochmal“, sonst „Gut“.
                $repsAlt = $alt && $alt['st'] !== null ? (int) $alt['wdh'] : 0;
                if ($protokoll && $t > 1 && (int) ($s['reps'] ?? 0) > $repsAlt) {
                    $note = (int) ($s['lapses'] ?? 0) > ($alt ? (int) $alt['fehler'] : 0) ? 1 : 3;
                    $ivl = ($s['st'] === 'review' && isset($s['due'])) ? max(1, (int) round(((int) $s['due'] - $this->tagesbeginn($last)) / self::TAG_MS)) : null;
                    $log->execute([$b, $kid, $last, $note, $alt && $alt['st'] !== null ? $alt['st'] : null, $ivl, (float) ($s['s'] ?? 1), (float) ($s['d'] ?? 5), "trainer:$q:$key:$t"]);
                    $erg['protokolliert'] += $log->rowCount();
                }
            }

            // Eselsbrücken: Schlüssel = Notiz-Schlüssel (Karten-ID ohne Richtung)
            $notizen = [];
            foreach ($karten['schluessel'] as $e) $notizen[$e['nschluessel']] = $e['notiz'];
            foreach ((array) ($daten['notes'] ?? []) as $key => $m) {
                $nid = $notizen[(string) $key] ?? null;
                if (!$nid) continue;
                $text = trim((string) (is_array($m) ? ($m['x'] ?? '') : $m));
                $t = is_array($m) ? (int) ($m['t'] ?? 0) : 0;
                $alt = $this->wert('SELECT geaendert FROM zusaetze WHERE benutzer = ? AND notiz_id = ?', [$b, $nid]);
                if ($alt !== null && (int) $alt >= $t) continue;
                if ($alt === null && $text === '') continue;
                $this->tun('INSERT INTO zusaetze (benutzer, notiz_id, notiz, geaendert) VALUES (?,?,?,?)
                            ON CONFLICT(benutzer, notiz_id) DO UPDATE SET notiz = excluded.notiz, geaendert = excluded.geaendert',
                    [$b, $nid, mb_substr($text, 0, 8000), max($t, 1)]);
                $erg['eselsbruecken']++;
            }
            $this->db->exec($this->eigeneTransaktion ? 'COMMIT' : 'RELEASE lernstand');
        } catch (\Throwable $ex) {
            $this->db->exec($this->eigeneTransaktion ? 'ROLLBACK' : 'ROLLBACK TO lernstand');
            throw $ex;
        }
        return $erg;
    }
}
