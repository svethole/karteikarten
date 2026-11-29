<?php
// Test des gemeinsamen Lernstands: Trainer (echtes sync.php über HTTP) und Karteikarten-App lernen abwechselnd.
//   php tests/lernstand.php [pfad/zum/italienisch-trainer]   (Standard: ../italienisch neben diesem Repo)
// Baut alles in einem Testordner auf (Trainer-Inhalte verlinkt, eigene data/), ändert an den Repos nichts.
declare(strict_types=1);

$trainer = rtrim($argv[1] ?? dirname(__DIR__, 2) . '/italienisch', '/');
if (!is_file("$trainer/sync.php") || !is_file("$trainer/tools/lernstand-lib.php")) { fwrite(STDERR, "Trainer mit tools/lernstand-lib.php nicht gefunden: $trainer\n"); exit(2); }
$T = sys_get_temp_dir() . '/kk-lernstand-' . getmypid();
$kk = "$T/karteikarten";
$it = "$T/italienisch";
@mkdir("$kk/data", 0777, true);
@mkdir("$it/data", 0777, true);
@mkdir("$it/tools", 0777, true);
symlink(dirname(__DIR__) . '/lib', "$kk/lib");
foreach (scandir($trainer) as $x) {
    if (in_array($x, ['.', '..', '.git', 'data', 'tools', 'sync.php'], true)) continue;
    symlink("$trainer/$x", "$it/$x");
}
copy("$trainer/sync.php", "$it/sync.php");
copy("$trainer/tools/lernstand-lib.php", "$it/tools/lernstand-lib.php");
file_put_contents("$it/lernstand.config.php", '<?php return ' . var_export(['karteikarten' => $kk], true) . ';');
file_put_contents("$kk/config.php", '<?php return ' . var_export([
    'datenbank' => "$kk/data/karteikarten.sqlite", 'medien' => "$kk/data/medien", 'quellen' => ['it' => $it],
    'admins' => ['svetho'], 'standard_benutzer' => 'svetho', 'entwicklung' => true,
], true) . ';');
putenv("KARTEIKARTEN_CONFIG=$kk/config.php");
$_SERVER['REMOTE_USER'] = 'svetho';
require __DIR__ . '/../lib/basis.php';
require __DIR__ . '/../lib/notiztypen.php';
require __DIR__ . '/../lib/projekte.php';
require __DIR__ . '/../lib/lernen.php';
require __DIR__ . '/../lib/bearbeiten.php';
require __DIR__ . '/../lib/import/gemeinsam.php';

$fehler = 0;
function pruefe(bool $ok, string $was): void { global $fehler; echo ($ok ? '✓ ' : '✗ ') . $was . "\n"; if (!$ok) $fehler++; }

// Trainer-Server starten (sync.php mit Basic-Auth-Benutzer wie in nginx)
$port = 8300 + getmypid() % 500;
$server = proc_open(['php', '-S', "127.0.0.1:$port", '-t', $it], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
usleep(400000);
function sync(string $methode, ?array $daten = null): ?array {
    global $port;
    $ch = curl_init("http://127.0.0.1:$port/sync.php");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_USERPWD => 'svetho:x', CURLOPT_CUSTOMREQUEST => $methode]);
    if ($daten !== null) curl_setopt_array($ch, [CURLOPT_POSTFIELDS => json_encode($daten), CURLOPT_HTTPHEADER => ['Content-Type: application/json']]);
    $r = json_decode((string) curl_exec($ch), true);
    return $r;
}

try {
    // 0. Erster Abgleich legt Datenbank und Projekt an
    $r = abgleich('it');
    pruefe(!empty($r['it']['ok']), 'Abgleich legt das Italienisch-Projekt an');
    $pid = (int) qwert("SELECT id FROM projekte WHERE quelle = 'it'");
    $kid = fn(string $k) => (int) qwert('SELECT id FROM karten WHERE projekt_id = ? AND schluessel = ?', [$pid, $k]);
    $jetzt = jetzt_ms();

    // 1. Trainer: Lektion abgeschlossen (Startwerte t = 1), eine Karte gelernt, Eselsbrücke
    $blob = ['v' => 1, 'lessons' => ['a01' => ['done' => true, 'at' => $jetzt - 60000]], 'settings' => [], 'fclog' => [],
        'fc' => [
            'v:a01.1:it' => ['st' => 'review', 's' => 3.2, 'd' => 5.1, 'due' => $jetzt + 3 * 86400000, 'last' => $jetzt - 5000, 'first' => $jetzt - 5000, 'reps' => 2, 'lapses' => 0, 't' => $jetzt - 5000],
            'v:a01.3:it' => ['st' => 'review', 's' => 3.17, 'd' => 5.28, 'due' => $jetzt + 86400000, 'last' => $jetzt - 60000, 'first' => $jetzt - 60000, 'reps' => 1, 'lapses' => 0, 't' => 1],
        ],
        'notes' => ['v:a01.1' => ['x' => 'Merkhilfe aus dem Trainer', 't' => $jetzt - 4000]], 'updated' => $jetzt - 4000];
    pruefe((sync('POST', $blob)['ok'] ?? false) === true, 'Trainer speichert über sync.php');
    pruefe((bool) qwert("SELECT 1 FROM freischaltungen WHERE benutzer = 'svetho' AND projekt_id = ? AND sperre = 'lektion:a01'", [$pid]), 'Lektion sofort freigeschaltet');
    pruefe((float) qwert("SELECT s FROM zustand WHERE benutzer = 'svetho' AND karte_id = ?", [$kid('v:a01.1:it')]) === 3.2, 'Trainer-Bewertung zentral gespeichert');
    pruefe((int) qwert('SELECT COUNT(*) FROM wiederholungen WHERE karte_id = ?', [$kid('v:a01.1:it')]) === 1, 'Trainer-Bewertung im Protokoll');
    pruefe((int) qwert('SELECT COUNT(*) FROM wiederholungen WHERE karte_id = ?', [$kid('v:a01.3:it')]) === 0, 'Startwerte (t = 1) nicht im Protokoll');
    pruefe(qwert('SELECT notiz FROM zusaetze z JOIN notizen n ON n.id = z.notiz_id WHERE n.projekt_id = ? AND n.schluessel = ?', [$pid, 'v:a01.1']) === 'Merkhilfe aus dem Trainer', 'Eselsbrücke zentral');

    // 2. App: neue Karte lernen und eine Trainer-Karte wiederholen (später als der Trainer)
    $t2 = jetzt_ms() + 1000;
    wiederholungen_speichern([
        ['cid' => 'app-1', 'karte' => $kid('v:a01.2:it'), 'zeit' => $t2, 'note' => 3, 'nach' => ['st' => 'learn', 's' => 3.17, 'd' => 5.28, 'due' => $t2 + 600000, 'reps' => 1]],
        ['cid' => 'app-2', 'karte' => $kid('v:a01.1:it'), 'zeit' => $t2, 'note' => 3, 'nach' => ['st' => 'review', 's' => 9.5, 'd' => 5.0, 'due' => $t2 + 9 * 86400000, 'reps' => 3]],
    ]);

    // 3. Trainer-Tab war die ganze Zeit offen und speichert seinen alten Stand – darf nichts überschreiben
    $blob['updated'] = $jetzt - 3000;
    sync('POST', $blob);
    pruefe((float) qwert("SELECT s FROM zustand WHERE benutzer = 'svetho' AND karte_id = ?", [$kid('v:a01.1:it')]) === 9.5, 'Alter Trainer-Stand überschreibt neuere App-Bewertung nicht');

    // 4. Trainer lädt neu: bekommt die App-Bewertungen, Tageszähler und Limit
    $g = sync('GET')['data'] ?? [];
    pruefe(($g['fc']['v:a01.2:it']['st'] ?? '') === 'learn', 'Trainer sieht die in der App gelernte Karte');
    pruefe(abs(($g['fc']['v:a01.1:it']['s'] ?? 0) - 9.5) < 1e-6, 'Trainer sieht die neuere Wiederholung aus der App');
    $tag = tagesschluessel(jetzt_ms());
    pruefe((int) ($g['fclog']["assimil:$tag"]['n'] ?? 0) >= 1, 'Tageszähler neuer Karten enthält die App (assimil:' . $tag . ')');
    pruefe((int) ($g['settings']['fc_assimil']['newPerDay'] ?? 0) === 20, 'Tageslimit aus den Projekteinstellungen der App');
    pruefe(($g['notes']['v:a01.1']['x'] ?? '') === 'Merkhilfe aus dem Trainer', 'Eselsbrücke kommt zurück');
    pruefe(($g['lessons']['a01']['done'] ?? false) === true, 'Übrige Trainer-Daten bleiben erhalten');

    // 5. Danach lernt der Trainer dieselbe Karte erneut (vergessen) → neuer Stand gewinnt, „Nochmal“ im Protokoll
    $t5 = jetzt_ms() + 5000;
    $g['fc']['v:a01.2:it'] = ['st' => 'learn', 's' => 0.4, 'd' => 7, 'due' => $t5 + 60000, 'last' => $t5, 'reps' => 2, 'lapses' => 1, 't' => $t5];
    sync('POST', $g);
    pruefe((float) qwert("SELECT s FROM zustand WHERE benutzer = 'svetho' AND karte_id = ?", [$kid('v:a01.2:it')]) === 0.4, 'Neuere Trainer-Bewertung gewinnt');
    pruefe((int) qwert("SELECT note FROM wiederholungen WHERE cid LIKE 'trainer:it:v:a01.2:it:%'") === 1, 'Vergessen im Trainer = „Nochmal“ im Protokoll');

    // 6. Abgleich danach ändert nichts mehr (keine doppelten Protokollzeilen)
    $vorher = (int) qwert('SELECT COUNT(*) FROM wiederholungen');
    copy("$it/data/u-svetho.json", "$it/data/u-svetho.json.bak");
    abgleich('it');
    pruefe((int) qwert('SELECT COUNT(*) FROM wiederholungen') === $vorher, 'Abgleich protokolliert nichts doppelt');
    [, $s] = deck_baum(projekt_pruefen($pid));
    pruefe($s['heute_neu'] >= 2, 'App zählt neue Karten aus beiden Apps (' . $s['heute_neu'] . ')');

    // 7. Ohne Karteikarten-App (aus) arbeitet sync.php wie früher
    file_put_contents("$it/lernstand.config.php", "<?php return ['aus' => true];");
    $g2 = sync('GET')['data'] ?? [];
    pruefe(!isset($g2['settings']['fc_assimil']) || ($g2['settings']['fc_assimil']['newPerDay'] ?? null) === 20, 'Abgeschaltet: Datei unverändert ausgeliefert');
    pruefe((sync('POST', $g2)['ok'] ?? false) === true, 'Abgeschaltet: Speichern geht weiter');
} finally {
    proc_terminate($server);
    exec('rm -rf ' . escapeshellarg($T));
}
echo $fehler ? "\n$fehler Fehler\n" : "\nAlles gut.\n";
exit($fehler ? 1 : 0);
