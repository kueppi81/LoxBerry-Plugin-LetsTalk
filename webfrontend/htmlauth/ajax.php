<?php
// Let's talk - MusicCast, Sonos, DLNA TTS - Aktionen der Einstellungsseite (JSON). Version 0.5.0
require_once 'loxberry_system.php';
session_start();
header('Content-Type: application/json; charset=utf-8');
setlocale(LC_CTYPE, 'C.UTF-8');

function antwort($x, int $code = 200) { http_response_code($code); echo json_encode($x, JSON_UNESCAPED_UNICODE); exit; }
function werkzeug(string ...$args) {
    $cmd = 'python3 ' . escapeshellarg(LBPBINDIR . '/werkzeuge.py');
    foreach ($args as $a) $cmd .= ' ' . escapeshellarg($a);
    $out = shell_exec($cmd . ' 2>&1');
    $j = json_decode((string)$out, true);
    return $j ?? ['ok' => false, 'fehler' => trim((string)$out)];
}

$ein = json_decode(file_get_contents('php://input'), true) ?: [];
if (empty($_SESSION['mca_token']) || !hash_equals($_SESSION['mca_token'], (string)($ein['token'] ?? ''))) {
    antwort(['ok' => false, 'fehler' => 'Ungueltiges Token, Seite neu laden.'], 403);
}
$datei = LBPCONFIGDIR . '/config.json';
$kidatei = LBPCONFIGDIR . '/ki.json';       // eigener KI-Zugang, der Schluessel verlaesst den Server nie Richtung Browser
$paketdir = LBPCONFIGDIR . '/sprachen';     // eigene Sprachpakete der Oberflaeche

function ki_lesen(): array { global $kidatei; return (json_decode((string)@file_get_contents($kidatei), true) ?: []) + ['anbieter' => 'pollinations', 'modell' => '', 'url' => '', 'key' => '']; }
function ki_info(): array { $k = ki_lesen(); $k['hat_key'] = $k['key'] !== ''; unset($k['key']); return $k; }
function englisch(): array { return @parse_ini_file(LBPTEMPLATEDIR . '/lang/language_en.ini', false, INI_SCANNER_RAW) ?: []; }
function pakete(): array {
    global $paketdir;
    $l = [];
    foreach (glob("$paketdir/x_*.json") ?: [] as $f) {
        $d = json_decode((string)file_get_contents($f), true);
        if (isset($d['name'])) $l[] = ['id' => basename($f, '.json'), 'name' => $d['name'], 'code' => $d['code'] ?? 'en', 'anzahl' => count($d['texte'] ?? [])];
    }
    return $l;
}
// Ein Text aus einem Sprachpaket: nur HTML, das auch im englischen Original steht, und dieselben Platzhalter. Sonst null.
function paket_text(string $v, string $en): ?string {
    $v = trim(preg_replace('/\s+/u', ' ', mb_substr($v, 0, 2000)) ?? '');
    if ($v === '') return null;
    preg_match_all('/<[^>]*>/', $en, $m);
    $teile = preg_split('/(' . ($m[0] ? implode('|', array_map(fn($t) => preg_quote($t, '/'), array_unique($m[0]))) : '(?!)') . ')/', $v, -1, PREG_SPLIT_DELIM_CAPTURE);
    $neu = '';
    foreach ($teile as $i => $t) $neu .= in_array($t, $m[0], true) ? $t : str_replace(['<', '>', '"', '`'], ['‹', '›', '”', '’'], preg_replace('/&(?!amp;)/', '&amp;', $t));
    preg_match_all('/\{\w+\}/', $en, $a); preg_match_all('/\{\w+\}/', $neu, $b);
    $a = array_unique($a[0]); $b = array_unique($b[0]); sort($a); sort($b);
    return $a === $b ? $neu : null;
}
// Anfrage an die eingestellte KI -> [Antwort oder '', Fehlertext]
function ki_fragen(string $text): array {
    $k = ki_lesen();
    $kopf = ['Content-Type: application/json', 'User-Agent: LoxBerry'];
    $frage = [['role' => 'user', 'content' => $text]];
    switch ($k['anbieter']) {
        case 'openai':    $url = 'https://api.openai.com/v1/chat/completions'; $std = 'gpt-5-mini'; break;
        case 'gemini':    $url = 'https://generativelanguage.googleapis.com/v1beta/openai/chat/completions'; $std = 'gemini-flash-latest'; break;
        case 'anthropic': $url = 'https://api.anthropic.com/v1/messages'; $std = 'claude-haiku-5-5'; break;
        case 'eigene':    $url = rtrim($k['url'], '/') . '/chat/completions'; $std = ''; break;
        default:          $url = 'https://text.pollinations.ai/openai'; $std = 'openai-fast';
    }
    $daten = ['model' => $k['modell'] !== '' && $k['anbieter'] !== 'pollinations' ? $k['modell'] : $std, 'messages' => $frage];
    if ($k['anbieter'] === 'anthropic') {
        $daten['max_tokens'] = 8000;
        $kopf[] = 'x-api-key: ' . $k['key'];
        $kopf[] = 'anthropic-version: 2023-06-01';
    } elseif ($k['anbieter'] !== 'pollinations' && $k['key'] !== '') $kopf[] = 'Authorization: Bearer ' . $k['key'];
    if (!preg_match('#^https?://#', $url)) return ['', 'Adresse der KI fehlt'];
    $a = @file_get_contents($url, false, stream_context_create(['http' => ['method' => 'POST', 'timeout' => 120, 'ignore_errors' => true, 'follow_location' => 0,
        'header' => implode("\r\n", $kopf), 'content' => json_encode($daten)]]));
    if ($a === false) return ['', 'Der Dienst antwortet nicht'];
    $j = json_decode($a, true);
    $t = $j['choices'][0]['message']['content'] ?? '';
    if ($k['anbieter'] === 'anthropic') $t = implode('', array_map(fn($b) => ($b['type'] ?? '') === 'text' ? $b['text'] : '', $j['content'] ?? []));
    if (is_string($t) && $t !== '') return [$t, ''];
    $f = $j['error']['message'] ?? $j['error'] ?? '';
    if (!is_string($f) || $f === '') return ['', 'Der Dienst antwortet nicht'];
    return ['', mb_substr($k['key'] !== '' ? str_replace($k['key'], '…', $f) : $f, 0, 300)];
}
$aktion = (string)($ein['aktion'] ?? '');

// Konfiguration pruefen und speichern (Speichern-Knopf und Einspielen einer Sicherung). Bei Fehlern endet der Aufruf mit der Meldung.
function config_schreiben($c): void {
    global $datei;
    foreach (['sprachen', 'geraete', 'gruppen', 'raeume', 'meldungen'] as $k) {
        if (!is_array($c) || !array_key_exists($k, $c)) antwort(['ok' => false, 'fehler' => "Feld $k fehlt"]);
    }
    foreach ($c['geraete'] as $k => $g) {
        if (!preg_match('/^[a-z0-9_]+$/', (string)$k) || !filter_var($g['ip'] ?? '', FILTER_VALIDATE_IP)) {
            antwort(['ok' => false, 'fehler' => "Gerät „{$k}“: Schlüssel nur a-z, 0-9, _ und eine gültige IP"]);
        }
    }
    foreach ($c['geraete'] as $k => $g) {
        if (!in_array($g['typ'] ?? 'musiccast', ['musiccast', 'sonos', 'dlna'], true)) antwort(['ok' => false, 'fehler' => "Gerät „{$k}“: unbekannte Art"]);
        foreach (['av_url', 'rc_url'] as $u) {
            if (isset($g[$u]) && parse_url((string)$g[$u], PHP_URL_SCHEME) !== 'http') antwort(['ok' => false, 'fehler' => "Gerät „{$k}“: ungültige Adresse"]);
        }
    }
    if (!preg_match('/^([a-z]{2}|x_[a-z0-9_]{1,40})?$/', (string)($c['ui_sprache'] ?? ''))) $c['ui_sprache'] = '';
    if (!in_array($c['zugriff'] ?? '', ['miniserver', 'liste', 'netz'], true)) $c['zugriff'] = 'miniserver';
    $c['zugriff_liste'] = array_values(array_filter((array)($c['zugriff_liste'] ?? []), fn($x) => is_string($x) && preg_match('/^[A-Za-z0-9.:_-]{1,80}$/', $x)));
    unset($c['erlaubte_clients']);  // bis 0.2.0
    foreach ((array)$c['gruppen'] as $k => $mitglieder) {
        foreach ((array)$mitglieder as $m) { if (!is_string($m) || !preg_match('/^[a-z0-9_]+$/', $m)) antwort(['ok' => false, 'fehler' => "Ungültiger Schlüssel „{$k}“"]); }
    }
    foreach ((array)$c['meldungen'] as $k => $m) {
        // Betriebsmodi aus Loxone: nur Namen ohne Sonderzeichen, die in HTML etwas bedeuten
        foreach (['nicht_bei', 'spaeter_bei'] as $f) {
            if (!isset($m[$f])) continue;
            $l = array_values(array_unique(array_filter((array)$m[$f], fn($x) => is_string($x) && preg_match('/^[^<>"\'&\\\\\x00-\x1f]{1,60}$/u', $x))));
            if ($l) $c['meldungen'][$k][$f] = array_slice($l, 0, 20); else unset($c['meldungen'][$k][$f]);
        }
        foreach (['ziel', 'pegel'] as $f) {
            if (isset($m[$f]) && (!is_string($m[$f]) || !preg_match('/^[a-z0-9_,=]*$/', $m[$f]))) antwort(['ok' => false, 'fehler' => "Ungültiger Schlüssel „{$k}“"]);
        }
    }
    // Zahlen begrenzen, damit eine falsche Angabe das Plugin nicht blockiert
    $grenze = fn($v, $min, $max) => max($min, min($max, is_numeric($v) ? $v + 0 : $min));
    foreach ([['pause_zwischen_sprachen_s', 0, 10], ['zusammenfassen_s', 0, 60]] as [$f, $min, $max]) { if (isset($c[$f])) $c[$f] = $grenze($c[$f], $min, $max); }
    foreach ($c['geraete'] as $k => $g) {
        foreach ([['bootzeit_s', 0, 60], ['verzoegerung_ms', 0, 5000]] as [$f, $min, $max]) { if (isset($g[$f])) $c['geraete'][$k][$f] = $grenze($g[$f], $min, $max); }
    }
    foreach (['gruppen', 'raeume', 'meldungen'] as $k) {
        foreach (array_keys((array)$c[$k]) as $s) { if (!preg_match('/^[a-z0-9_]+$/', (string)$s)) antwort(['ok' => false, 'fehler' => "Ungültiger Schlüssel „{$s}“"]); }
    }
    foreach ($c['sprachen'] as $s) {
        if (!preg_match('/^[a-z]{2,3}$/', (string)($s['code'] ?? '')) || !preg_match('/^[A-Za-z0-9_-]*(#\d+)?$/', (string)($s['stimme'] ?? ''))) antwort(['ok' => false, 'fehler' => 'Ungültige Sprache']);
    }
    foreach (['geraete', 'gruppen', 'gruppen_namen', 'raeume', 'meldungen'] as $k) { if (array_key_exists($k, $c) && empty($c[$k])) $c[$k] = new stdClass(); }  // leer als {} speichern, nicht []
    $json = json_encode($c, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    if (@copy($datei, $datei . '.bak') === false && file_exists($datei)) antwort(['ok' => false, 'fehler' => 'Sicherung fehlgeschlagen']);
    if (file_put_contents($datei . '.neu', $json) === false || !rename($datei . '.neu', $datei)) {
        antwort(['ok' => false, 'fehler' => 'Speichern fehlgeschlagen']);
    }
}
// Ein Sprachpaket pruefen und ablegen -> [id, Anzahl, verworfene Schluessel] oder null
function paket_schreiben(string $name, string $code, array $roh): ?array {
    global $paketdir;
    $name = trim(mb_substr($name, 0, 40));
    if ($name === '') return null;
    $id = 'x_' . substr(trim(preg_replace('/[^a-z0-9]+/', '_', strtolower((string)@iconv('UTF-8', 'ASCII//TRANSLIT', $name))), '_'), 0, 30);
    if ($id === 'x_') $id .= substr(md5($name), 0, 8);
    $en = englisch(); $texte = []; $verworfen = [];
    foreach ($roh as $k => $v) {
        if (!isset($en[$k]) || !is_string($v) || trim($v) === '') continue;
        $t = paket_text($v, $en[$k]);
        if ($t === null) $verworfen[] = $k; else $texte[$k] = $t;
    }
    if (!$texte) return null;
    if (!is_dir($paketdir)) mkdir($paketdir, 0755, true);
    $d = ['name' => $name, 'code' => preg_match('/^[a-z]{2}$/', $code) ? $code : 'en', 'texte' => $texte];
    if (file_put_contents("$paketdir/$id.json", json_encode($d, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)) === false) return null;
    return [$id, count($texte), $verworfen];
}

switch ($aktion) {
    case 'config_laden':
        antwort(['ok' => true, 'config' => json_decode(file_get_contents($datei), true), 'ki' => ki_info()]);

    case 'config_speichern':
        config_schreiben($ein['config'] ?? null);
        antwort(['ok' => true]);

    // Komplette Sicherung: Einstellungen und eigene Sprachpakete. Der KI-Schluessel ist bewusst nicht enthalten.
    case 'sicherung_laden':
        $pk = [];
        foreach (glob("$paketdir/x_*.json") ?: [] as $f) { $d = json_decode((string)file_get_contents($f), true); if (isset($d['name'])) $pk[] = $d; }
        antwort(['ok' => true, 'sicherung' => ['format' => 'letstalk-config', 'version' => 1, 'config' => json_decode((string)file_get_contents($datei), true), 'sprachpakete' => $pk]]);

    case 'sicherung_einspielen':
        $d = $ein['sicherung'] ?? null;
        if (!is_array($d) || ($d['format'] ?? '') !== 'letstalk-config' || !is_array($d['config'] ?? null)) antwort(['ok' => false, 'fehler' => 'Keine gültige Sicherung']);
        $n = 0;
        foreach (array_slice((array)($d['sprachpakete'] ?? []), 0, 20) as $pk) {
            if (is_array($pk) && is_array($pk['texte'] ?? null) && paket_schreiben((string)($pk['name'] ?? ''), (string)($pk['code'] ?? ''), $pk['texte'])) $n++;
        }
        // Wer Ansagen ausloesen darf, bestimmt nur diese LoxBerry selbst, nie eine eingespielte Datei
        $jetzt = json_decode((string)@file_get_contents($datei), true) ?: [];
        $d['config']['zugriff'] = $jetzt['zugriff'] ?? 'miniserver';
        $d['config']['zugriff_liste'] = $jetzt['zugriff_liste'] ?? [];
        config_schreiben($d['config']);
        antwort(['ok' => true, 'pakete' => $n]);

    case 'suche':
        antwort(['ok' => true, 'geraete' => werkzeug('suche')]);

    case 'loxone_raeume':
        // Zugang per Umgebungsvariable statt als Argument, damit er nicht in der Prozessliste steht
        $ms = [];
        foreach (LBSystem::get_miniservers() ?: [] as $m) {
            $https = in_array(strtolower((string)($m['PreferHttps'] ?? '')), ['1', 'true', 'yes', 'on'], true);
            $ms[] = ['name' => $m['Name'] ?? '', 'https' => $https, 'host' => $m['IPAddress'] ?? '', 'port' => $https ? ($m['PortHttps'] ?? 443) : ($m['Port'] ?? 80),
                     'user' => $m['Admin_RAW'] ?? '', 'pass' => $m['Pass_RAW'] ?? ''];
        }
        putenv('MCA_MINISERVER=' . json_encode($ms));
        $r = werkzeug('loxone_raeume');
        putenv('MCA_MINISERVER');
        antwort($r);

    case 'betriebsmodi':
        antwort(werkzeug('betriebsmodi'));

    case 'stimmen_installiert':
        antwort(['ok' => true, 'stimmen' => werkzeug('stimmen_installiert')]);

    case 'stimmen_verfuegbar':
        antwort(['ok' => true, 'stimmen' => werkzeug('stimmen_verfuegbar')]);

    case 'stimme_laden':
        set_time_limit(600);
        antwort(werkzeug('stimme_laden', (string)($ein['name'] ?? '')));

    case 'stimme_loeschen':
        antwort(werkzeug('stimme_loeschen', (string)($ein['name'] ?? '')));

    case 'test':
        $arg = ' --quelle Test';
        foreach (['meldung', 'raum', 'ziel', 'text', 'text2', 'pegel', 'stimme', 'raumtest'] as $k) {
            $v = trim((string)($ein[$k] ?? ''));
            if ($v !== '') $arg .= " --$k=" . escapeshellarg(mb_substr($v, 0, 300));
        }
        if (!empty($ein['texte']) && is_array($ein['texte'])) {
            $t = array_map(fn($x) => mb_substr(trim((string)$x), 0, 300), $ein['texte']);
            $arg .= ' --texte=' . escapeshellarg(json_encode($t, JSON_UNESCAPED_UNICODE));
        }
        if (($ein['lautstaerke'] ?? '') !== '') $arg .= ' --lautstaerke ' . intval($ein['lautstaerke']);
        if (!empty($ein['sofort'])) $arg .= ' --sofort';
        if (!empty($ein['pegeltest'])) $arg .= ' --pegeltest';
        exec('nohup python3 ' . escapeshellarg(LBPBINDIR . '/ansage.py') . $arg . ' > /dev/null 2>&1 &');
        antwort(['ok' => true]);

    case 'log':
        $log = LBPLOGDIR . '/ansage.log';
        $zeilen = file_exists($log) ? array_slice(file($log), -1000) : [];
        // Verlauf: je Ansage mehrere JSON-Zeilen mit gleicher id, die spaetere ergaenzt die fruehere
        $ms = json_decode((string)@file_get_contents(LBHOMEDIR . '/config/system/general.json'), true)['Miniserver'] ?? [];
        $msip = array_column($ms, 'Ipaddress');
        $v = [];
        foreach ([LBPLOGDIR . '/verlauf.jsonl.1', LBPLOGDIR . '/verlauf.jsonl'] as $d) {
            foreach (@file($d, FILE_IGNORE_NEW_LINES) ?: [] as $z) {
                $e = json_decode($z, true);
                if (isset($e['id'])) $v[$e['id']] = array_merge($v[$e['id']] ?? [], $e);
            }
        }
        $v = array_values(array_filter($v, fn($e) => isset($e['zeit'])));
        usort($v, fn($a, $b) => $b['zeit'] <=> $a['zeit']);
        $v = array_slice($v, 0, 100);
        foreach ($v as &$e) {
            if (in_array($e['quelle'] ?? '', $msip, true)) $e['quelle'] = 'Loxone';
            if (($e['status'] ?? '') === 'laeuft' && strpos((string)@file_get_contents('/proc/' . intval($e['pid'] ?? 0) . '/cmdline'), 'ansage.py') === false) $e['status'] = 'abbruch';
        }
        unset($e);
        antwort(['ok' => true, 'log' => implode('', $zeilen), 'verlauf' => $v]);

    // Uebersetzungsvorschlaege ueber die eingestellte KI (Standard: kostenlos ohne Konto bei pollinations.ai), nur auf Knopfdruck
    case 'ki_vorschlag':
        $text = substr((string)($ein['text'] ?? ''), 0, 30000);
        if ($text === '') antwort(['ok' => false, 'fehler' => 'Kein Text']);
        session_write_close();
        [$t, $f] = ki_fragen($text);
        antwort($t !== '' ? ['ok' => true, 'antwort' => $t] : ['ok' => false, 'fehler' => $f]);

    case 'ki_speichern':
        $alt = ki_lesen();
        $n = ['anbieter' => (string)($ein['anbieter'] ?? ''), 'modell' => trim((string)($ein['modell'] ?? '')), 'url' => trim((string)($ein['url'] ?? '')), 'key' => trim((string)($ein['key'] ?? ''))];
        if (!in_array($n['anbieter'], ['pollinations', 'openai', 'gemini', 'anthropic', 'eigene'], true)) antwort(['ok' => false, 'fehler' => 'unbekannte Aktion']);
        if ($n['anbieter'] === 'eigene' && !preg_match('#^https?://[^\s]+$#', $n['url'])) antwort(['ok' => false, 'fehler' => 'Adresse der KI fehlt']);
        if (preg_match('/[^\x21-\x7e]/', $n['key'])) antwort(['ok' => false, 'fehler' => 'Ungültiger Schlüssel']);
        if ($n['anbieter'] === 'pollinations') $n['key'] = '';
        // Einen gespeicherten Schluessel nur weiterbenutzen, wenn er auch an dieselbe Stelle geht
        elseif ($n['key'] === '' && $n['anbieter'] === $alt['anbieter'] && $n['url'] === $alt['url']) $n['key'] = $alt['key'];
        $um = umask(0077);
        $ok = file_put_contents($kidatei . '.neu', json_encode($n)) !== false && rename($kidatei . '.neu', $kidatei);
        umask($um);
        antwort(['ok' => $ok, 'fehler' => 'Speichern fehlgeschlagen', 'ki' => ki_info()]);

    case 'zugriff_info':
        $ms = [];
        foreach (json_decode((string)@file_get_contents(LBHOMEDIR . '/config/system/general.json'), true)['Miniserver'] ?? [] as $m) $ms[] = ['name' => $m['Name'] ?? '', 'ip' => $m['Ipaddress'] ?? ''];
        antwort(['ok' => true, 'miniserver' => $ms, 'pakete' => pakete()]);

    case 'paket_vorlage':
        $d = preg_match('/^x_[a-z0-9_]{1,40}$/', (string)($ein['id'] ?? '')) ? (json_decode((string)@file_get_contents("$paketdir/{$ein['id']}.json"), true) ?: []) : [];
        antwort(['ok' => true, 'englisch' => englisch(), 'paket' => $d]);

    case 'paket_speichern':
        if (trim((string)($ein['name'] ?? '')) === '') antwort(['ok' => false, 'fehler' => 'Name der Sprache fehlt']);
        $r = paket_schreiben((string)$ein['name'], (string)($ein['code'] ?? ''), (array)($ein['texte'] ?? []));
        if (!$r) antwort(['ok' => false, 'fehler' => 'Keine Übersetzungen gefunden']);
        antwort(['ok' => true, 'id' => $r[0], 'anzahl' => $r[1], 'gesamt' => count(englisch()), 'verworfen' => $r[2], 'pakete' => pakete()]);

    case 'paket_loeschen':
        if (preg_match('/^x_[a-z0-9_]{1,40}$/', (string)($ein['id'] ?? ''))) @unlink("$paketdir/{$ein['id']}.json");
        antwort(['ok' => true, 'pakete' => pakete()]);

    case 'pruefe_ip':
        antwort(werkzeug('pruefe', (string)($ein['ip'] ?? '')));

    case 'log_loeschen':
        $was = ($ein['was'] ?? '') === 'verlauf' ? 'verlauf.jsonl' : 'ansage.log';
        foreach (['', '.1'] as $x) { if (file_exists(LBPLOGDIR . "/$was$x")) @unlink(LBPLOGDIR . "/$was$x"); }
        antwort(['ok' => !file_exists(LBPLOGDIR . "/$was"), 'fehler' => 'Löschen fehlgeschlagen']);

    case 'cache_info':
        $f = glob(LBPHTMLDIR . '/cache/*.mp3') ?: [];
        antwort(['ok' => true, 'anzahl' => count($f), 'bytes' => array_sum(array_map('filesize', $f))]);

    case 'cache_leeren':
        $n = 0;
        foreach (glob(LBPHTMLDIR . '/cache/*.mp3') as $f) { if (@unlink($f)) $n++; }
        antwort(['ok' => true, 'geloescht' => $n]);
}
antwort(['ok' => false, 'fehler' => 'unbekannte Aktion'], 400);
