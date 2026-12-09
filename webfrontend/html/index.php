<?php
// Let's talk - MusicCast, Sonos, DLNA TTS - oeffentliche Schnittstelle fuer Loxone (virtueller Ausgang, HTTP GET). Version 0.4.2
// Feste Meldung: http://<loxberry>/plugins/letstalk/?meldung=fenster_30&raum=kueche,bad
// Freier Text:   http://<loxberry>/plugins/letstalk/?ziel=alle&text=Hallo&text2=Hola&pegel=leise
setlocale(LC_CTYPE, 'C.UTF-8');
header('Content-Type: text/plain; charset=utf-8');
$ordner = basename(__DIR__);
$lbhome = getenv('LBHOMEDIR') ?: 'REPLACELBHOMEDIR';
$cfg = json_decode(@file_get_contents("$lbhome/config/plugins/$ordner/config.json"), true) ?: [];

// Wer Ansagen ausloesen darf (Seite Einstellungen): nur die Miniserver (Standard), zusaetzlich eine Liste, oder alle im Heimnetz
function erlaubt(string $ip, array $cfg, string $lbhome): bool {
    $ip = preg_replace('/^::ffff:/', '', $ip);
    // die LoxBerry selbst, auch ueber ihre eigene Netzadresse
    if ($ip === '127.0.0.1' || $ip === '::1' || ($ip !== '' && $ip === preg_replace('/^::ffff:/', '', (string)($_SERVER['SERVER_ADDR'] ?? '')))) return true;
    $modus = $cfg['zugriff'] ?? 'miniserver';
    if ($modus === 'netz') return (bool)preg_match('/^(10\.|192\.168\.|172\.(1[6-9]|2\d|3[01])\.|f[cd][0-9a-f]{2}:|fe80:)/', $ip);
    $liste = array_column(json_decode((string)@file_get_contents("$lbhome/config/system/general.json"), true)['Miniserver'] ?? [], 'Ipaddress');
    if ($modus === 'liste') $liste = array_merge($liste, (array)($cfg['zugriff_liste'] ?? []));
    foreach ($liste as $p) {
        $p = strtolower(trim((string)$p));
        if ($p === '') continue;
        if ($p === $ip) return true;
        if (substr($p, -1) === '.') { if (strpos($ip, $p) === 0) return true; }                         // Netz "192.168.1."
        elseif (preg_match('/^([0-9a-f]{2}[:-]){5}[0-9a-f]{2}$/', $p)) {                                // MAC-Adresse
            foreach (@file('/proc/net/arp') ?: [] as $z) {
                $f = preg_split('/\s+/', trim($z));
                if (($f[0] ?? '') === $ip && strtolower($f[3] ?? '') === str_replace('-', ':', $p)) return true;
            }
        }
        elseif (!filter_var($p, FILTER_VALIDATE_IP) && preg_match('/[a-z]/', $p) && in_array($ip, gethostbynamel($p) ?: [], true)) return true;  // Netzwerkname
    }
    return false;
}
// Abgelehnte Aufrufe erscheinen auf der Seite Log: je Adresse hoechstens einmal pro Minute, begrenzt gegen Ueberfluten
function abgelehnt(string $ip, string $lbhome, string $ordner): void {
    $m = sys_get_temp_dir() . "/{$ordner}_abgelehnt_" . (crc32($ip) % 64);
    $log = "$lbhome/log/plugins/$ordner/verlauf.jsonl";
    if (time() - (int)@filemtime($m) > 60 && (int)@filesize($log) < 1000000) {
        @touch($m);
        $z = json_encode(['id' => sprintf('%.3f-%d', microtime(true), getmypid()), 'zeit' => time(), 'quelle' => $ip, 'status' => 'fehler', 'fehler' => ['Zugriff nicht erlaubt']]);
        @file_put_contents($log, $z . "\n", FILE_APPEND | LOCK_EX);
    }
    http_response_code(403);
    exit("verboten\n");
}
// Ueber einen Proxy ist die wahre Herkunft unbekannt, und fremde Webseiten duerfen im Browser keine Ansage ausloesen
foreach (['HTTP_X_FORWARDED_FOR', 'HTTP_FORWARDED', 'HTTP_X_REAL_IP'] as $k) { if (!empty($_SERVER[$k])) { http_response_code(403); exit("verboten\n"); } }
if (($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '') === 'cross-site') { http_response_code(403); exit("verboten\n"); }
if (!erlaubt($_SERVER['REMOTE_ADDR'] ?? '', $cfg, $lbhome)) abgelehnt($_SERVER['REMOTE_ADDR'] ?? '', $lbhome, $ordner);

// Nicht mehr als 40 gleichzeitige Ansagen, sonst legt eine Schleife die LoxBerry lahm
if ((int)shell_exec('pgrep -fc ' . escapeshellarg("plugins/$ordner/[a]nsage.py")) > 40) { http_response_code(429); exit("zu viele Ansagen\n"); }

$g = fn($k) => trim((string)($_GET[$k] ?? ''));
$meldung = preg_replace('/[^a-z0-9_]/', '', strtolower($g('meldung')));
$ziel    = preg_replace('/[^a-z0-9_,]/', '', strtolower($g('ziel')));
$raum    = preg_replace('/[^a-z0-9_,]/', '', strtolower($g('raum')));
$pegel   = preg_replace('/[^a-z0-9_,=]/', '', strtolower($g('pegel')));
$text    = mb_substr($g('text'), 0, 300);
$text2   = mb_substr($g('text2'), 0, 300);
$texte   = [];  // weitere Sprachen: text_es=..., text_en=...
foreach ($_GET as $k => $v) {
    if (is_string($v) && trim($v) !== '' && preg_match('/^text_([a-z]{2,3})$/', (string)$k, $m)) $texte[$m[1]] = mb_substr(trim($v), 0, 300);
}

$arg = ' --quelle=' . escapeshellarg($_SERVER['REMOTE_ADDR'] ?? '');
$starten = fn($a) => exec('nohup python3 ' . escapeshellarg("$lbhome/bin/plugins/$ordner/ansage.py") . $a . ' > /dev/null 2>&1 &');
if ($meldung !== '') {
    if (!isset($cfg['meldungen'][$meldung])) { $starten("$arg --meldung " . escapeshellarg($meldung)); http_response_code(400); exit("unbekannte meldung\n"); }  // Aufruf erscheint im Log
    $arg .= ' --meldung=' . escapeshellarg($meldung);
    if ($raum !== '') $arg .= ' --raum=' . escapeshellarg($raum);
} else {
    if ($ziel === '' || $text === '') { $starten($arg); http_response_code(400); exit("meldung oder ziel+text noetig\n"); }
    $arg .= ' --text=' . escapeshellarg($text);
    if ($texte) $arg .= ' --texte=' . escapeshellarg(json_encode($texte, JSON_UNESCAPED_UNICODE));
    if ($text2 !== '') $arg .= ' --text2=' . escapeshellarg($text2);
}
if ($ziel !== '')  $arg .= ' --ziel=' . escapeshellarg($ziel);
if ($pegel !== '') $arg .= ' --pegel=' . escapeshellarg($pegel);
if (isset($_GET['lautstaerke']) && $_GET['lautstaerke'] !== '') $arg .= ' --lautstaerke ' . max(0, min(200, intval($_GET['lautstaerke'])));
$starten($arg);
echo "ok\n";
