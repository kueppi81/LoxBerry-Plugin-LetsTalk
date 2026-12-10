<?php
// Let's talk - MusicCast, Sonos, DLNA TTS - Einstellungsseite. Version 0.5.0
// Die Seite laedt die Konfiguration per ajax.php und baut die Tabellen mit JavaScript auf.
require_once 'loxberry_system.php';
require_once 'loxberry_web.php';
session_start();
if (empty($_SESSION['mca_token'])) $_SESSION['mca_token'] = bin2hex(random_bytes(16));
$token = $_SESSION['mca_token'];
$version = '0.5.0';
// Sprache der Oberflaeche: wie die LoxBerry, auf der Seite Einstellungen uebersteuerbar, auch durch ein eigenes Sprachpaket
$wahl = (string)(json_decode((string)@file_get_contents(LBPCONFIGDIR . '/config.json'), true)['ui_sprache'] ?? '');
$fest = ['de', 'en', 'es', 'nl', 'cs'];
$paket = preg_match('/^x_[a-z0-9_]{1,40}$/', $wahl) ? json_decode((string)@file_get_contents(LBPCONFIGDIR . "/sprachen/$wahl.json"), true) : null;
$lang = in_array($wahl, $fest, true) ? $wahl : (in_array(LBSystem::lblanguage(), $fest, true) ? LBSystem::lblanguage() : 'en');
if ($paket) $lang = 'en';
// Texte: templates/lang/language_<xx>.ini, fehlende Eintraege kommen aus der englischen Datei
$texte = [];
foreach (['en', $lang] as $l) $texte = array_merge($texte, @parse_ini_file(LBPTEMPLATEDIR . "/lang/language_$l.ini", false, INI_SCANNER_RAW) ?: []);
if ($paket) { $texte = array_merge($texte, $paket['texte'] ?? []); $lang = preg_match('/^[a-z]{2}$/', $paket['code'] ?? '') ? $paket['code'] : 'en'; }
$tabs = [];
foreach (['einbindung', 'geraete', 'gruppen', 'raeume', 'meldungen', 'sprachen', 'test', 'log', 'einstellungen'] as $k) $tabs[$k] = $texte['TAB_' . strtoupper($k)] ?? $k;
$tab = $_GET['tab'] ?? 'einbindung';
if (!isset($tabs[$tab]) && $tab !== 'einrichtung') $tab = 'einbindung';
$navbar = [];
$nr = 1;
foreach ($tabs as $k => $t) {
    $navbar[$nr++] = ['Name' => $t, 'URL' => '?tab=' . $k] + ($tab === $k ? ['active' => true] : []);
}
// Adresse der LoxBerry im Netz (nicht die Adresse aus dem Browser, die kann ein Name oder localhost sein)
$host = LBSystem::get_localip() ?: preg_replace('/:\d+$/', '', $_SERVER['HTTP_HOST'] ?? 'loxberry');
$ws = json_decode((string)@file_get_contents(LBHOMEDIR . '/config/system/general.json'), true)['Webserver']['Port'] ?? 80;
if ((int)$ws && (int)$ws !== 80) $host .= ':' . (int)$ws;
$ordner = LBPPLUGINDIR;
LBWeb::lbheader("Let's talk - MusicCast, Sonos, DLNA TTS " . $version, '', '', true);
?>
<style>
 /* Systemstandard LoxBerry 4 (components.css): lb-table, lb-input, lb-select, lb-textarea, lb-toggle, lb-btn, lb-section-title, lb-card, lb-callout.
    Die Klassen setzt ein Beobachter unten automatisch; hier nur Anpassungen fuer dichte Tabellen. */
 .mca .lb-table{margin:.5em 0 1em}
 .mca .lb-table tr:first-child th{font-weight:600;color:var(--lb-text-secondary);background:var(--lb-btn-bg);border-bottom:2px solid var(--lb-border-color);white-space:nowrap}
 .mca .lb-table td{vertical-align:middle}
 .mca .lb-table .lb-input,.mca .lb-table .lb-select,.mca .lb-table .lb-textarea{padding:6px 10px}
 .mca input[type=number]{text-align:right}
 .mca td:has(> input[type=number]){text-align:center} .mca td > input.n{display:inline-block} .mca th.z{text-align:center}
 .mca input.k{max-width:10em} .mca input.ip{width:calc(13.5ch + 22px);min-width:calc(13.5ch + 22px)} .mca input.n{max-width:6em}
 .mca .lb-btn{margin:2px}
 .mca .lb-section-title{display:flex;align-items:center;gap:12px}
 .mca .lb-section-title .lb-btn{background:transparent!important;border-color:transparent!important;color:var(--lb-text-muted)!important;font-weight:normal;font-size:12px;padding:.3em .6em;margin:0!important;align-self:center;line-height:1}
 .mca .lb-section-title .lb-btn:hover{border-color:var(--lb-border-color)!important;color:var(--lb-primary)!important}
 .mca .lb-card{margin:10px 0}
 .mca .hinweis{color:var(--lb-text-muted);font-size:.8rem;line-height:1.5}
 .mca .chip{display:inline-flex;align-items:center;gap:6px;margin:2px 4px 2px 0;padding:3px 4px 3px 10px;border:1px solid #cfe3b5;background:#eef6e4;border-radius:14px;font-size:13px;white-space:nowrap}
 .mca .chip a{color:var(--lb-text-muted);text-decoration:none;padding:0 5px;border-radius:50%} .mca .chip a:hover{color:#fff;background:var(--lb-danger,#d9534f)}
 .mca .lupe{font-size:11px;color:var(--lb-text-muted);cursor:pointer;margin-left:6px} .mca .lupe:hover,.mca .lupe.an{color:var(--lb-primary)}
 .mca th .thf{display:inline-block;width:9em;padding:3px 8px!important;font-size:12px;font-weight:normal;margin-left:6px;vertical-align:middle}
 .mca .lb-btn-group .lb-btn-primary{background:var(--lb-primary)!important;color:#fff!important;border-color:var(--lb-primary-hover)!important}
 .mca select.plus{width:auto;max-width:16em;display:inline-block}
 .mca .edit{color:var(--lb-text-muted);font-size:12px;margin-left:6px;text-decoration:none}
 .mca .edit:hover{color:var(--lb-primary)}
 .mca .tip{position:relative;display:inline-block;font-size:12px;color:var(--lb-primary);cursor:help;font-weight:normal}
 /* Name und Lautstaerke stehen eng als Paar, zwei Paare je Zeile */
 .mca .geraetepaare{display:grid;grid-template-columns:repeat(2,fit-content(18em) 15.5em);gap:8px 14px;align-items:center;justify-content:start}
 .mca .geraetepaare>div{display:contents} .mca .geraetepaare>div:nth-child(even)>span{padding-left:50px}
 @media(max-width:1100px){.mca .geraetepaare{grid-template-columns:fit-content(18em) 15.5em} .mca .geraetepaare>div:nth-child(even)>span{padding-left:0}}
 .mca .meldfuss{display:flex;gap:24px;align-items:flex-start;flex-wrap:wrap;margin-top:18px}
 .mca .pflicht{color:#dc2626;font-weight:bold} .mca .pflichtfehlt{border-color:#dc2626!important;box-shadow:0 0 0 1px #dc2626}
 .mca .wst{display:flex;gap:6px;flex-wrap:wrap;margin:8px 0 18px} .mca .wst span{padding:6px 14px;border:1px solid var(--lb-border-color);border-radius:18px;color:var(--lb-text-muted)} .mca .wst .ok{color:var(--lb-primary);border-color:#cfe3b5} .mca .wst .an{background:var(--lb-primary);border-color:var(--lb-primary);color:#fff}
 .mca .anl li{margin:6px 0;line-height:1.6}
 .mca .lox{display:grid;grid-template-columns:200px 1fr 330px;border:1px solid #bbb;border-radius:6px;overflow:hidden;background:#f4f4f4;color:#333;font-size:12px;margin:6px 0 12px;max-width:1100px} .mca .lox .lh{background:#3c3c3c;color:#eee;margin:-8px -10px 8px;padding:5px 10px} .mca .lox>div{padding:8px 10px;border-right:1px solid #ccc;line-height:1.9}
 .mca .lox .e1{padding-left:14px} .mca .lox .e2{padding-left:28px} .mca .lox .e3{padding:0 4px 0 42px} .mca .lox .e3.an{background:#69bd2c;color:#fff;border-radius:3px}
 .mca .lox .ls{background:#fff radial-gradient(#ddd 1px,transparent 1px) 0 0/12px 12px} .mca .lox .lk{display:flex;align-items:center;padding:26px 4px} .mca .lox .lk>i{flex:1;height:2px;background:#555;min-width:14px} .mca .lox .bl{border:1px solid #69bd2c;border-radius:4px;background:#fff;text-align:center;min-width:90px} .mca .lox .bl b{display:block;background:#69bd2c;color:#fff;padding:0 8px} .mca .lox .bl span{padding:0 6px} .mca .lox .bl.aus{border-color:#e07b00} .mca .lox .bl.aus b{background:#e07b00}
 .mca .lox .le td{padding:3px 6px!important;font-size:12px;background:#fff} .mca .lox .le td+td{word-break:break-all} .mca .lox .lb-table{margin:0}
 @media(max-width:1100px){.mca .lox{grid-template-columns:1fr}}
 #tipbox{display:none;position:fixed;max-width:280px;pointer-events:none;padding:8px 10px;background:#333;color:#fff;font:13px/1.4 var(--lb-font);white-space:normal;border-radius:var(--lb-radius);z-index:9999;box-shadow:0 2px 6px rgba(0,0,0,.3)}
 .mca code{font-family:Consolas,'Courier New',monospace;font-size:14px;color:var(--lb-primary-dark);background:#eef6e4;border:1px solid #cfe3b5;border-radius:4px;padding:1px 6px;word-break:break-all;text-shadow:none}
 .mca #meldung{position:fixed;top:90px;right:32px;max-width:520px;margin:0;display:none;z-index:1000;box-shadow:0 2px 10px rgba(0,0,0,.2)}
 .mca pre{background:#222;color:#ddd;padding:8px;max-height:60vh;overflow:auto;font-size:12px;border-radius:var(--lb-radius)}
</style>
<div class="mca">
<div id="meldung"></div>
<div id="inhalt">…</div>
</div>
<script src="vorlagen.js?v=<?= (int)@filemtime(__DIR__ . '/vorlagen.js') ?>"></script>
<script>
const L = <?= json_encode($texte, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>, T = (k, ...a) => (L[k] ?? k).replace(/\{(\d)\}/g, (m, i) => a[i] ?? '').replace(/~n~/g, String.fromCharCode(10));
const LANG = <?= json_encode($lang) ?>, TOKEN = <?= json_encode($token) ?>, TAB = <?= json_encode($tab) ?>, HOST = <?= json_encode($host) ?>, ORDNER = <?= json_encode($ordner) ?>;
let C = null, KI = {anbieter: 'pollinations'};
// Spaltenfilter: Lupe im Tabellenkopf, Klick oeffnet das Suchfeld daneben. F[tabelle][spalte] = Suchtext
const F = {g: {}, r: {}, l: {}, t: {}}, FN = {g: () => geraeteFiltern(), r: () => raeumeFiltern(), l: () => logFiltern(), t: () => logFiltern()};
function lupe(t, f, art) {
  const v = F[t][f] || '', offen = v !== '' || (F[t]._offen || {})[f];
  if (!offen) return `<i class="pi pi-search lupe" title="${T('FILTERN')}" onclick="lupeAuf('${t}','${f}')"></i>`;
  const feld = art === 'aktiv'
    ? `<select class="thf" onchange="F.${t}['${f}']=this.value;FN.${t}()"><option value="">${T('ALLE')}</option><option value="1" ${v === '1' ? 'selected' : ''}>${T('AKTIV')}</option><option value="0" ${v === '0' ? 'selected' : ''}>${T('INAKTIV')}</option></select>`
    : `<input type="text" class="thf" id="thf_${t}_${f}" value="${esc(v)}" oninput="F.${t}['${f}']=this.value;FN.${t}()" onkeydown="if(event.key==='Escape'){F.${t}['${f}']='';lupeZu('${t}','${f}')}">`;
  return `<i class="pi pi-search lupe an" title="${T('FILTER_SCHLIESSEN')}" onclick="F.${t}['${f}']='';lupeZu('${t}','${f}')"></i>${feld}`;
}
function lupeAuf(t, f) { (F[t]._offen = F[t]._offen || {})[f] = 1; ({g: geraete, r: raeume, l: logZeigen, t: logZeigen})[t](); const i = document.getElementById(`thf_${t}_${f}`); if (i) i.focus(); }
function lupeZu(t, f) { if (F[t]._offen) delete F[t]._offen[f]; ({g: geraete, r: raeume, l: logZeigen, t: logZeigen})[t](); }
// Schluessel nach festen Regeln: klein, Umlaute/ß umschreiben, Akzente weg (é→e), alles andere (Leerzeichen, -, /, & …) zu _
const schluesselRoh = x => String(x || '').trim().toLowerCase()
  .replace(/ä/g, 'ae').replace(/ö/g, 'oe').replace(/ü/g, 'ue').replace(/ß/g, 'ss')
  .normalize('NFD').replace(/[\u0300-\u036f]/g, '')
  .replace(/[^a-z0-9]+/g, '_').replace(/^_+|_+$/g, '');
// Wie schluesselRoh, sagt dem Anwender aber Bescheid, wenn sich etwas geaendert hat
function schluessel(x) {
  const k = schluesselRoh(x), ein = String(x || '').trim();
  if (k && k !== ein) setTimeout(() => info(`${T('DER_SCHLUESSEL_WURDE_AUTOMATISCH_A', ein, k)}`), 50);
  if (!k && ein) info(`${T('ENTHAELT_KEINE_GUELTIGEN_ZEICHEN_F', ein)}`, true);
  return k;
}
// Alle Knoepfe im LoxBerry-Stil (lb-btn), auch die per innerHTML erzeugten
// Systemstandard: LoxBerry-Klassen auf alles setzen, was per innerHTML entsteht
function lbStil() {
  const R = document.querySelector('#inhalt');
  R.querySelectorAll('button:not(.lb-btn)').forEach(b => b.classList.add('lb-btn', 'lb-btn-sm'));
  R.querySelectorAll('table:not(.lb-table)').forEach(t => t.classList.add('lb-table'));
  R.querySelectorAll('input[type=text]:not(.lb-input),input[type=number]:not(.lb-input)').forEach(i => i.classList.add('lb-input'));
  R.querySelectorAll('select:not(.lb-select)').forEach(i => i.classList.add('lb-select'));
  R.querySelectorAll('textarea:not(.lb-textarea)').forEach(i => i.classList.add('lb-textarea'));
  R.querySelectorAll('h3:not(.lb-section-title),h4:not(.lb-section-title)').forEach(h => h.classList.add('lb-section-title'));
  R.querySelectorAll('.karte:not(.lb-card)').forEach(k => k.classList.add('lb-card'));
  R.querySelectorAll('input[type=checkbox]').forEach(c => {
    if (c.parentElement.classList.contains('lb-toggle')) return;
    const l = document.createElement('label'); l.className = 'lb-toggle';
    c.replaceWith(l); l.append(c); l.insertAdjacentHTML('beforeend', '<span class="lb-toggle-slider"></span>');
  });
}
new MutationObserver(lbStil).observe(document.querySelector('#inhalt'), {childList: true, subtree: true});
// Tooltip: haengt am body, damit keine Tabelle oder Karte ihn abschneidet
const tipbox = document.body.appendChild(Object.assign(document.createElement('div'), {id: 'tipbox'}));
document.addEventListener('mouseover', e => {
  const t = e.target.closest && e.target.closest('.tip');
  if (!t) { tipbox.style.display = 'none'; return; }
  tipbox.textContent = t.dataset.tip; tipbox.style.display = 'block';
  const r = t.getBoundingClientRect(), b = tipbox.getBoundingClientRect(), rand = 8, breite = document.documentElement.clientWidth;
  tipbox.style.left = Math.max(rand, Math.min(r.left + r.width / 2 - b.width / 2, breite - b.width - rand)) + 'px';
  tipbox.style.top = (r.bottom + 6 + b.height > innerHeight ? r.top - b.height - 6 : r.bottom + 6) + 'px';
});
window.addEventListener('scroll', () => tipbox.style.display = 'none', true);
const q = s => document.querySelector(s), esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
async function api(aktion, daten = {}) {
  const r = await fetch('ajax.php', {method: 'POST', headers: {'Content-Type': 'application/json'}, body: JSON.stringify({token: TOKEN, aktion, ...daten})});
  return r.json();
}
function info(text, fehler = false) {
  const m = q('#meldung'); m.textContent = text; m.style.display = 'block';
  m.className = 'lb-callout' + (fehler ? ' lb-callout-warning' : ''); clearTimeout(m._t); m._t = setTimeout(() => m.style.display = 'none', 5000);
}
async function speichern() {
  if (q('#neuM') && !meldPruefen()) return false;
  if (q('#sprNeu') && !sprPruefen()) return false;
  const r = await api('config_speichern', {config: C});
  r.ok ? info(T('GESPEICHERT')) : info(`${T('FEHLER', fx(r.fehler))}`, true);
  return r.ok;
}
const btnSpeichern = ('<p>' + '<button class="lb-btn lb-btn-primary lb-btn-icon" onclick="speichern()">' + '<i class="pi pi-check">' + '</i>' + ' ' + T('SPEICHERN') + '</button>' + '</p>');
const sprachen = () => C.sprachen || [];
const geraeteKeys = () => Object.keys(C.geraete || {});
// Sprechende Namen: Geraete haben name, Gruppen stehen in gruppen_namen (Gruppen selbst bleiben Listen, ansage.py unveraendert)
const zielName = k => ((C.gruppen_namen || {})[k]) || ((C.geraete || {})[k] || {}).name || k;
const zielListe = () => [...Object.keys(C.gruppen || {}), ...geraeteKeys()].join(', ');

// ---------------------------------------------------------------- Loxone-Anleitung und Vorlage
const mitRaum = m => Object.values(m.texte || {}).some(t => (t.text || '').includes('{raum'));
const raumPflicht = m => mitRaum(m) && !Object.values(m.texte || {}).some(t => t.ohne_raum);
// Alle Befehle fuer Loxone: je Meldung einer, bei Meldungen mit {raum} einer je Raum
function loxBefehle() {
  const l = [], e1 = (sprachen()[0] || {}).code;
  for (const [id, m] of Object.entries(C.meldungen || {})) {
    const pfad = `/plugins/${ORDNER}/?meldung=${id}`, name = m.name || id;
    if (!raumPflicht(m)) l.push({titel: name, pfad});
    if (mitRaum(m)) Object.entries(C.raeume || {}).forEach(([k, r]) => l.push({titel: `${name} ${r[e1] || k}`, pfad: `${pfad}&raum=${k}`}));
  }
  return l;
}
function loxVorlage() {
  const l = loxBefehle();
  if (!l.length) { info(T('ES_GIBT_NOCH_KEINE_MELDUNGEN_AUS_D'), true); return; }
  const x = esc, z = l.map(b => `\t<VirtualOutCmd Title="${x(b.titel)}" Comment="" CmdOnMethod="GET" CmdOffMethod="GET" CmdOn="${x(b.pfad)}" CmdOnHTTP="" CmdOnPost="" CmdOff="" CmdOffHTTP="" CmdOffPost="" CmdAnswer="" HintText="" Analog="false" Repeat="0" RepeatRate="0"/>`);
  const xml = `\ufeff<?xml version="1.0" encoding="utf-8"?>\r\n<VirtualOut Title="Let's talk" Comment="" Address="http://${x(HOST)}" CmdInit="" HintText="" CloseAfterSend="true" CmdSep="">\r\n\t<Info templateType="3" minVersion="14000000"/>\r\n${z.join('\r\n')}\r\n</VirtualOut>\r\n`;
  const a = Object.assign(document.createElement('a'), {href: URL.createObjectURL(new Blob([xml], {type: 'text/xml'})), download: 'VO_MusicCast_Ansage.xml'});
  a.click(); URL.revokeObjectURL(a.href);
}
function loxAnleitung() {
  const id = Object.keys(C.meldungen || {}).find(k => /fenster|window|ventana|raam|okno/.test(k) && mitRaum(C.meldungen[k])) || Object.keys(C.meldungen || {}).find(k => mitRaum(C.meldungen[k])) || Object.keys(C.meldungen || {})[0] || 'fenster_10', m = (C.meldungen || {})[id] || {}, r = mitRaum(m) ? Object.keys(C.raeume || {})[0] : '';
  const pfad = `/plugins/${ORDNER}/?meldung=${id}${r ? '&raum=' + r : ''}`, n = loxBefehle().length;
  return `<ol class="anl">
  <li>${T('LADE_DIE_FERTIGE_VORLAGE_MIT_ALLEN')} <button class="lb-btn lb-btn-sm lb-btn-primary lb-btn-icon" onclick="loxVorlage()"><i class="pi pi-download"></i> ${T('LOXONE_VORLAGE_BEFEHLE', n)}</button></li>
  <li>${T('KLICKE_IN_LOXONE_CONFIG_LINKS_IN_D')}</li>
  <li>${T('ZIEHE_DEN_GEWUENSCHTEN_BEFEHL_AUF')}</li>
  <li>${T('SPEICHERE_DAS_PROGRAMM_IN_DEN_MINI')}</li></ol>
  <p class="hinweis">${T('SO_SIEHT_ES_IN_LOXONE_CONFIG_UNGEF')}</p>
  <div class="lox"><div class="lb"><div class="lh">${T('PERIPHERIE')}</div><div>${T('MINISERVER')}</div><div class="e1">${T('VIRTUELLE_AUSGAENGE')}</div><div class="e2">${T('MUSICCAST_ANSAGE')}</div><div class="e3 an">${esc(m.name || id)}</div></div>
  <div class="ls"><div class="lh">${T('PROGRAMMSEITE')}</div><div class="lk"><div class="bl">${T('EINGANG')}<span>${T('FENSTERKONTAKT')}</span></div><i></i><div class="bl">${T('EINSCHALTVERZOEGERUNG')}<span>600 s</span></div><i></i><div class="bl aus"><b>${esc(m.name || id)}</b><span>${T('VIRTUELLER_AUSGANG_BEFEHL')}</span></div></div></div>
  <div class="le"><div class="lh">${T('EIGENSCHAFTEN')}</div><table><tr><td>${T('ADRESSE')}</td><td>http://${esc(HOST)}</td></tr><tr><td>${T('BEFEHL_BEI_EIN')}</td><td>${esc(pfad)}</td></tr><tr><td>${T('ALS_DIGITALAUSGANG_VERWENDEN')}</td><td>☑</td></tr></table></div></div>
  <p class="hinweis">${T('DIE_VERZOEGERUNG_IST_NUR_EIN_BEISP')}</p>`;
}

// ---------------------------------------------------------------- Einrichtungsassistent
let WIZ = false, WS = 0;
const WSCHRITTE = [[T('SPRACHE'), () => wSprache()], [T('GERAETE'), () => wGeraete()], [T('RAEUME'), () => wRaeume()], [T('MELDUNGEN'), () => wMeldungen()], ['Test', () => wTest()], ['Loxone', () => wLoxone()]];
function wizard(s = WS) {
  WIZ = true; WS = s;
  const ende = WS === WSCHRITTE.length - 1;
  q('#inhalt').innerHTML = `<h3>${T('EINRICHTUNGSASSISTENT')}</h3>
  <div class="wst">${WSCHRITTE.map((x, i) => `<span class="${i === WS ? 'an' : i < WS ? 'ok' : ''}"><b>${i < WS ? '✓' : i + 1}</b> ${esc(x[0])}</span>`).join('')}</div>
  <div id="w" style="min-height:220px"></div>
  ${WS ? '' : `<p style="display:flex;gap:10px;align-items:center;flex-wrap:wrap"><span class="hinweis">${T('WIZ_SICHERUNG')}</span> <label class="lb-btn lb-btn-sm lb-btn-icon" style="cursor:pointer"><i class="pi pi-upload"></i> ${T('SICHERUNG_EINSPIELEN')}<input type="file" accept=".json" style="display:none" onchange="sicherungEinspielen(this)"></label></p>`}
  <p style="display:flex;gap:8px;align-items:center;border-top:1px solid var(--lb-border-color);padding-top:14px">
  ${WS ? `<button class="lb-btn lb-btn-icon" onclick="wizard(WS-1)"><i class="pi pi-arrow-left"></i> ${T('ZURUECK')}</button>` : ''}
  <button class="lb-btn lb-btn-primary lb-btn-icon" id="wweiter" onclick="wWeiter()"><i class="pi ${ende ? 'pi-check' : 'pi-arrow-right'}"></i> ${ende ? T('FERTIG') : T('WEITER')}</button>
  <span id="wstand" class="hinweis"></span>${ende ? '' : `<a href="#" class="hinweis" style="margin-left:auto" onclick="wEnde();return false">${T('ASSISTENT_BEENDEN')}</a>`}</p>`;
  WSCHRITTE[WS][1]();
}
async function wEnde() { C.eingerichtet = 1; if (await speichern()) location.href = '?tab=einbindung'; }
async function wWeiter() {
  const b = q('#wweiter'), s = WS; b.disabled = true;
  const ok = await ([wSpracheOk, wGeraeteOk, wRaeumeOk, wMeldungenOk][s] || (() => true))();
  if (ok && s === WSCHRITTE.length - 1) { await wEnde(); return; }
  if (ok && await speichern()) { wizard(s + 1); return; }
  if (q('#wweiter')) q('#wweiter').disabled = false;
}
// 1 Sprache
async function wSprache() {
  if (!sprachen().length) C.sprachen = [{code: LANG, name: dn('language', LANG), stimme: ''}];
  q('#w').innerHTML = `<p>${T('DAS_PLUGIN_SPRICHT_MELDUNGEN_AUS_L')}</p><div id="wspr"><p class="hinweis">${T('LADE_SPRACHEN')}</p></div>`;
  if (!VERF) {
    INST = (await api('stimmen_installiert')).stimmen || []; if (!Array.isArray(INST)) INST = [];
    const r = await api('stimmen_verfuegbar').catch(() => ({})); VERF = Array.isArray(r.stimmen) ? r.stimmen : [];
  }
  if (q('#wspr')) wSprZeigen();
}
function wSprZeigen() {
  const sp = sprachen(), codes = [...new Set([...VERF, ...INST].map(x => fam(x.name)))].filter(c => !sp.some(s => s.code === c)).sort((a, b) => dn('language', a).localeCompare(dn('language', b), LANG));
  q('#wspr').innerHTML = `<p>${sp.map((s, i) => `<span class="chip">${esc(dn('language', s.code))}${sp.length > 1 ? `<a href="#" onclick="C.sprachen.splice(${i},1);wSprZeigen();return false">×</a>` : ''}</span>`).join('')}</p>
  <p><select style="width:auto" onchange="if(this.value){C.sprachen.push({code:this.value,name:dn('language',this.value),stimme:''});wSprZeigen()}"><option value="">+ ${T('SPRACHE_HINZUFUEGEN')}</option>${codes.map(c => `<option value="${esc(c)}">${esc(dn('language', c))}</option>`).join('')}</select></p>
  <p class="hinweis">${T('EINE_PASSENDE_STIMME_LAEDT_DER_ASS')}</p>`;
}
// Passende Stimme: mittlere Qualitaet und ein Sprecher bevorzugt
function wStimme(code) {
  const rang = x => ({medium: 0, high: 1, low: 2, x_low: 3})[(/-([a-z_]+)$/.exec(x.name) || [])[1]] * 10 + (x.sprecher.length > 1 ? 5 : 0) + (/thorsten-medium|lessac-medium|davefx-medium/.test(x.name) ? -5 : 0);
  return (INST.filter(x => fam(x.name) === code).sort((a, b) => rang(a) - rang(b))[0]) || ((VERF || []).filter(x => fam(x.name) === code).sort((a, b) => rang(a) - rang(b))[0]);
}
async function wSpracheOk() {
  for (const s of sprachen()) {
    if (INST.some(x => x.name === String(s.stimme || '').split('#')[0])) continue;
    const st = wStimme(s.code);
    if (!st) { info(`${T('FUER_GIBT_ES_GERADE_KEINE_STIMME_D', dn('language', s.code))}`, true); return false; }
    if (!INST.includes(st)) {
      q('#wstand').textContent = `${T('LADE_STIMME_MB', stInfo(st.name).titel, st.mb)}`;
      const r = await api('stimme_laden', {name: st.name}).catch(e => ({ok: false, fehler: String(e)}));
      q('#wstand').textContent = '';
      if (!r.ok) { info(`${T('FEHLER', fx(r.fehler))}`, true); return false; }
      INST.push(st);
    }
    s.stimme = st.name;
  }
  return true;
}
// 2 Geraete
let WFUND = [];
async function wGeraete() {
  q('#w').innerHTML = `<p>${T('AUF_WELCHEN_GERAETEN_SOLL_GESPROCH')}</p><div id="wfund"><p class="hinweis"><i class="pi pi-spin pi-spinner"></i> ${T('SUCHE_MUSICCAST_GERAETE_IM_NETZ_CA')}</p></div>`;
  const r = await api('suche').catch(() => ({}));
  WFUND = (Array.isArray(r.geraete) ? r.geraete : []).map(g => ({...g, an: true}));
  if (q('#wfund')) wFundZeigen();
}
function wFundZeigen() {
  const da = Object.values(C.geraete || {}), neu = WFUND.filter(g => !da.some(x => x.ip === g.ip));
  q('#wfund').innerHTML = `<table><tr><th></th><th>${T('NAME')}</th><th>${T('MODELL')}</th><th>IP</th></tr>
  ${da.map(g => `<tr><td><i class="pi pi-check" style="color:var(--lb-primary)"></i></td><td>${esc(g.name)}</td><td class="hinweis">${T('SCHON_EINGETRAGEN')}</td><td>${esc(g.ip)}</td></tr>`).join('')}
  ${neu.map(g => { const i = WFUND.indexOf(g); return `<tr><td><input type="checkbox" ${g.an ? 'checked' : ''} onchange="WFUND[${i}].an=this.checked"></td><td><input type="text" value="${esc(g.name)}" onchange="WFUND[${i}].name=this.value"></td><td>${esc(g.modell)}${artHtml(g)}</td><td>${esc(g.ip)}</td></tr>`; }).join('')}
  ${da.length + neu.length ? '' : ('<tr>' + '<td colspan="4">' + T('KEINE_MUSICCAST_GERAETE_GEFUNDEN') + '</td>' + '</tr>')}</table>
  <p style="display:flex;gap:8px;align-items:center;flex-wrap:wrap"><span class="hinweis">${T('FEHLT_EIN_GERAET_SCHALTE_ES_EIN_UN')}</span> <button class="lb-btn lb-btn-sm lb-btn-icon" onclick="wGeraete()"><i class="pi pi-refresh"></i> ${T('NEU_SUCHEN')}</button> <input type="text" id="wip" class="ip" placeholder="192.168.…"> <button class="lb-btn lb-btn-sm lb-btn-icon" onclick="wIp()"><i class="pi pi-plus"></i> ${T('HINZUFUEGEN')}</button></p>`;
}
async function wIp() {
  const ip = q('#wip').value.trim();
  if (!/^\d{1,3}(\.\d{1,3}){3}$/.test(ip)) { info(T('DAS_IST_KEINE_GUELTIGE_IP_ADRESSE'), true); return; }
  const r = await api('pruefe_ip', {ip}).catch(() => ({}));
  if (!r.ok) { info(T('GERAET_NICHT_ERKANNT', ip), true); return; }
  if (!WFUND.some(g => g.ip === ip)) WFUND.push({...r.geraet, an: true});
  if (q('#wfund')) wFundZeigen();
}
function wGeraeteOk() {
  if (Array.isArray(C.geraete) || !C.geraete) C.geraete = {};
  if (Array.isArray(C.gruppen) || !C.gruppen) C.gruppen = {};
  WFUND.filter(g => g.an && !Object.values(C.geraete).some(x => x.ip === g.ip)).forEach(g => {
    const basis = schluesselRoh(g.name) || 'geraet';
    let k = basis; for (let i = 2; C.geraete[k] || C.gruppen[k] || k === 'alle'; i++) k = `${basis}_${i}`;
    C.geraete[k] = geraetNeu(g, (g.name || '').trim() || k);
  });
  const n = geraeteKeys();
  if (!n.length) { info(T('WAEHLE_MINDESTENS_EIN_GERAET_AUS'), true); return false; }
  if (n.length > 1 && !Object.keys(C.gruppen).length) { C.gruppen.alle = n; grName('alle', `${T('ALLE_2')}`); }
  return true;
}
// 3 Raeume
function wRaeume() {
  q('#w').innerHTML = `<p>${T('VIELE_MELDUNGEN_NENNEN_DEN_RAUM_Z')}</p><div id="loximport"></div>`;
  loxoneRaeume();
}
function wRaeumeOk() { if (q('#lx0')) loxoneNehmen(); return true; }
// 4 Meldungen
function wMeldungen() {
  const n = Object.keys(C.meldungen || {}).length;
  q('#w').innerHTML = `<p>${T('WAS_SOLL_ANGESAGT_WERDEN_WAEHLE_FE')}${n ? ` ${T('ANGELEGT_SIND_SCHON', n)}` : ''}</p><div id="vorschlag"></div>`;
  vlOeffnen();
  if (!n) ['fenster_10', 'klingel', 'waschmaschine_fertig'].forEach(k => { const c = q('#vl_' + k); if (c) c.checked = true; });
}
function wMeldungenOk() {
  vlNehmen();
  if (Object.keys(C.meldungen || {}).length) return true;
  info(T('WAEHLE_MINDESTENS_EINE_MELDUNG_AUS'), true); return false;
}
// 5 Test
function wTest() {
  q('#w').innerHTML = `<p>${T('STELLE_EIN_WIE_LAUT_JEDES_GERAET_S')}</p>
  <table><tr><th>${T('GERAET')}</th><th class="z">${T('LEISE')}</th><th class="z">${T('NORMAL')}</th><th class="z">${T('LAUT')}</th><th class="z">${T('BOOTZEIT_S')} <i class="pi pi-info-circle tip" data-tip="${esc(TIP_BOOT)}"></i></th><th></th></tr>
  ${Object.entries(C.geraete || {}).map(([k, g]) => `<tr><td>${esc(g.name || k)}</td>${STUFEN.map(s => `<td><input type="number" class="n" value="${esc((g.pegel || {})[s])}" onchange="C.geraete['${k}'].pegel=C.geraete['${k}'].pegel||{};C.geraete['${k}'].pegel['${s}']=+this.value"></td>`).join('')}
  <td><input type="number" class="n" value="${esc(g.bootzeit_s)}" onchange="C.geraete['${k}'].bootzeit_s=+this.value"></td><td style="text-align:right"><button class="lb-btn lb-btn-sm lb-btn-icon" onclick="pegelTest('${k}')"><i class="pi pi-volume-up"></i> ${T('TEST')}</button></td></tr>`).join('')}</table>
  <p class="hinweis">${T('IST_DAS_GERAET_AUS_STARTET_ES_ERST')}</p>`;
}
// 6 Loxone
function wLoxone() { q('#w').innerHTML = `<p>${T('GESCHAFFT_DAS_PLUGIN_IST_BEREIT_JE')}</p>${loxAnleitung()}`; }

// ---------------------------------------------------------------- Meldungen der Skripte (dort fest deutsch) in der Sprache der Oberfläche
const FXL = () => [[/^(.*): nicht erreichbar$/, a => `${a}: ${T('NICHT_ERREICHBAR')}`], [/^(.*): Abspielen fehlgeschlagen$/, a => `${a}: ${T('ABSPIELEN_FEHLGESCHLAGEN')}`],
  [/^Unbekannte Meldung „(.*)“$/, a => `${T('UNBEKANNTE_MELDUNG', a)}`], [/^Unbekannter Raum „(.*)“$/, a => `${T('UNBEKANNTER_RAUM', a)}`],
  [/^Kein Gerät für das Ziel „(.*)“ gefunden/, a => `${T('KEIN_GERAET_FUER_DAS_ZIEL_GEFUNDEN', a)}`], [/^Keine Sprache eingestellt$/, () => `${T('KEINE_SPRACHE_EINGESTELLT')}`],
  [/^Kein Text zum Sprechen/, () => `${T('KEIN_TEXT_ZUM_SPRECHEN')}`], [/^Ansage konnte nicht erzeugt werden/, () => `${T('ANSAGE_KONNTE_NICHT_ERZEUGT_WERDEN')}`],
  [/^Keine gültige Sicherung$/, () => T('SICHERUNG_UNGUELTIG')], [/^Zugriff nicht erlaubt$/, () => T('ZUGRIFF_NICHT_ERLAUBT')], [/^Adresse der KI fehlt$/, () => T('KI_URL_FEHLT')],
  [/^Interner Fehler: (.*)$/, a => `${T('INTERNER_FEHLER', a)}`], [/^In der LoxBerry ist kein Miniserver/, () => `${T('IN_DER_LOXBERRY_IST_KEIN_MINISERVE')}`],
  [/^Ungueltiges Token/, () => `${T('DIE_SITZUNG_IST_ABGELAUFEN_BITTE_L')}`], [/^Der Dienst antwortet nicht/, () => `${T('DER_DIENST_ANTWORTET_NICHT')}`],
  [/^(Speichern|Sicherung|Löschen) fehlgeschlagen$/, () => `${T('DIE_DATEI_KONNTE_NICHT_GEAENDERT_W')}`], [/^Lautstärketest$/, () => `${T('LAUTSTAERKETEST')}`]];
function fx(t) {
  t = String(t ?? '');
  for (const [re, f] of FXL()) { const m = re.exec(t); if (m) return f(m[1]); }
  return t;
}

// ---------------------------------------------------------------- Einbindung
function einbindung() {
  const basis = `http://${HOST}/plugins/${ORDNER}/`;
  let h = `<h3>${T('EINBINDUNG_IN_LOXONE')} <a href="?tab=einrichtung" class="lb-btn lb-btn-sm lb-btn-icon"><i class="pi pi-compass"></i> ${T('EINRICHTUNGSASSISTENT')}</a></h3>
  ${loxAnleitung()}
  <h4>${T('BEFEHLE')}</h4>
  <table><tr><th>${T('MELDUNG')}</th><th>${T('BEFEHL_BEI_EIN')}</th><th>${T('ZIEL')}</th><th>${T('LAUTSTAERKE')}</th></tr>`;
  for (const [id, m] of Object.entries(C.meldungen || {})) {
    h += `<tr><td>${esc(id)}</td><td><code>/plugins/${esc(ORDNER)}/?meldung=${esc(id)}${raumPflicht(m) ? '&amp;raum=…' : ''}</code></td><td>${esc(String(m.ziel || '').split(',').map(z => zielName(z.trim())).join(', '))}</td><td>${esc(m.pegel)}</td></tr>`;
  }
  if (!Object.keys(C.meldungen || {}).length) h += `<tr><td colspan="4">${T('NOCH_KEINE_MELDUNGEN_ANGELEGT_LEGE')}</td></tr>`;
  h += `</table>
  <h4>${T('PARAMETER')}</h4>
  <table>
  <tr><td><code>meldung</code></td><td>${T('KENNUNG_EINER_MELDUNG_REITER_MELDU')}</td></tr>
  <tr><td><code>raum</code></td><td>${T('RAUMSCHLUESSEL_REITER_RAEUME_MEHRE')}</td></tr>
  <tr><td><code>ziel</code></td><td>${T('GRUPPE_ODER_GERAET_MEHRERE_MIT_KOM', esc(zielListe()) || '–')}</td></tr>
  <tr><td><code>pegel</code></td><td>${T('LEISE_NORMAL_LAUT_JE_GERAET_ABWEIC')}</td></tr>
  <tr><td><code>text</code></td><td>${T('FREIER_TEXT_OHNE_MELDUNG_IN_DER_ER')}</td></tr>
  <tr><td><code>lautstaerke</code></td><td>${T('FESTE_LAUTSTAERKE_FUER_ALLE_GERAET')}</td></tr>
  </table>
  ${(C.zugriff || 'miniserver') === 'miniserver' ? '' : `<p>${T('BEISPIEL_IM_BROWSER_ZIEL_AMP_TEXT', esc(basis), esc(Object.keys(C.gruppen || {})[0] || geraeteKeys()[0] || 'alle'))}</p>`}`;
  q('#inhalt').innerHTML = h;
}

// ---------------------------------------------------------------- Geraete
const artName = g => ({sonos: 'Sonos', dlna: 'DLNA'})[g.typ] || '';
const artHtml = g => artName(g) ? `<br><span class="hinweis">${artName(g)} ${T('EXPERIMENTELL')}</span>` : '';
// Neues Geraet aus der Suche -> Eintrag in der Konfiguration
function geraetNeu(g, name) {
  const m = g.vol_max || 100, x = {aktiv: true, ip: g.ip, name, pegel: {leise: Math.round(m * .25), normal: Math.round(m * .35), laut: Math.round(m * .5)}, bootzeit_s: artName(g) ? 0 : 10, verzoegerung_ms: 0};
  if (artName(g)) ['typ', 'av_url', 'rc_url'].forEach(f => { if (g[f]) x[f] = g[f]; });
  return x;
}
const TIP_VERZ = T('GLEICHT_UNTERSCHIEDLICHE_PUFFERZEI');
const TIP_VERBUND = T('GERAETE_DIE_NAH_BEIEINANDER_STEHEN');
const TIP_BOOT = T('WARTEZEIT_NACH_DEM_EINSCHALTEN_AUS');
function geraete() {
  const G = C.geraete || {};
  const verbuende = [...new Set(Object.values(G).map(g => g.verbund).filter(Boolean))];
  const viele = Object.keys(G).length >= 10;
  let h = `<h3>${T('GERAETE')} <a href="#" class="lb-btn lb-btn-sm lb-btn-icon" onclick="suche();return false"><i class="pi pi-search"></i> ${T('WEITERE_GERAETE_SUCHEN')}</a></h3>
  <div id="fund"></div>
  <datalist id="verbuende">${verbuende.map(v => `<option value="${esc(v)}">`).join('')}</datalist>
  <table><tr><th style="white-space:nowrap">${T('AKTIV_2')}${viele ? lupe('g', 'a', 'aktiv') : ''}</th><th style="white-space:nowrap">${T('SCHLUESSEL')}${viele ? lupe('g', 'k') : ''}</th><th style="white-space:nowrap">${T('NAME')}${viele ? lupe('g', 'n') : ''}</th><th style="white-space:nowrap">IP${viele ? lupe('g', 'ip') : ''}</th><th class="z">${T('LEISE')}</th><th class="z">${T('NORMAL')}</th><th class="z">${T('LAUT')}</th>
  <th class="z">${T('BOOTZEIT_S')} <i class="pi pi-info-circle tip" data-tip="${esc(TIP_BOOT)}"></i></th><th class="z">${T('VERZOEGERUNG_MS')} <i class="pi pi-info-circle tip" data-tip="${esc(TIP_VERZ)}"></i></th><th style="white-space:nowrap">${T('VERBUND')} <i class="pi pi-info-circle tip" data-tip="${esc(TIP_VERBUND)}"></i>${viele ? lupe('g', 'v') : ''}</th><th></th></tr>`;

  for (const [k, g] of Object.entries(G)) {
    const p = g.pegel || {};
    h += `<tr data-a="${g.aktiv !== false ? 1 : 0}" data-k="${esc(k)}" data-n="${esc((g.name || '').toLowerCase())}" data-ip="${esc(g.ip || '')}" data-v="${esc((g.verbund || '').toLowerCase())}"><td><input type="checkbox" ${g.aktiv !== false ? 'checked' : ''} onchange="C.geraete['${k}'].aktiv=this.checked"></td>
    <td style="white-space:nowrap">${esc(k)} <a href="#" class="edit" title="${T('SCHLUESSEL_AENDERN')}" onclick="umbenennen('${k}');return false"><i class="pi pi-pencil"></i></a></td>
    <td><input type="text" value="${esc(g.name)}" onchange="C.geraete['${k}'].name=this.value">${artHtml(g)}</td>
    <td><input type="text" class="ip" maxlength="15" value="${esc(g.ip)}" onchange="C.geraete['${k}'].ip=this.value.trim()"></td>
    ${['leise', 'normal', 'laut'].map(s => `<td><input type="number" class="n" value="${esc(p[s])}" onchange="C.geraete['${k}'].pegel=C.geraete['${k}'].pegel||{};C.geraete['${k}'].pegel['${s}']=+this.value"></td>`).join('')}
    <td><input type="number" class="n" value="${esc(g.bootzeit_s)}" onchange="C.geraete['${k}'].bootzeit_s=+this.value"></td>
    <td><input type="number" class="n" value="${esc(g.verzoegerung_ms)}" onchange="C.geraete['${k}'].verzoegerung_ms=+this.value"></td>
    <td><input type="text" class="k" list="verbuende" value="${esc(g.verbund)}" onchange="if(this.value.trim())C.geraete['${k}'].verbund=this.value.trim();else delete C.geraete['${k}'].verbund;geraete()"></td>
    <td style="white-space:nowrap"><button class="lb-btn lb-btn-sm lb-btn-icon" title="${T('SAGT_DIES_IST_LEISE_NORMAL_LAUT_IN')}" onclick="pegelTest('${k}')"><i class="pi pi-volume-up"></i> ${T('TEST')}</button><button class="lb-btn lb-btn-sm lb-btn-danger lb-btn-icon" title="${T('GERAET_ENTFERNEN')}" onclick="geraetLoeschen('${k}')"><i class="pi pi-trash"></i></button></td></tr>`;
  }
  if (!Object.keys(G).length) h += `<tr><td colspan="11">${T('NOCH_KEINE_GERAETE_UEBER_WEITERE_G')}</td></tr>`;
  h += `</table>`;
  for (const v of verbuende) {
    const m = Object.keys(G).filter(k => G[k].verbund === v);
    h += `<p>${T('VERBUND_2', esc(v), esc(m.join(', ')))} <button class="lb-btn lb-btn-sm lb-btn-icon" onclick="pegelTest('${m.join(',')}')"><i class="pi pi-volume-up"></i> ${T('GEMEINSAM_TESTEN')}</button></p>`;
  }
  h += `${btnSpeichern}
  <p class="hinweis">${T('LAUTSTAERKE_JE_STUFE_IN_DER_SKALA')}<br>${T('EXPERIMENTELL_HINWEIS')}</p>`;
  q('#inhalt').innerHTML = h;
  if (viele) geraeteFiltern();
}
function geraetLoeschen(k) { if (confirm(`${T('GERAET_ENTFERNEN_2', k)}`)) { delete C.geraete[k]; geraete(); } }
// Spaltenfilter der Geraetetabelle (bleiben beim Neuaufbau der Seite erhalten)
function geraeteFiltern() {
  document.querySelectorAll('#inhalt tr[data-k]').forEach(tr => {
    const G = F.g, d = tr.dataset, ok = (!G.a || d.a === G.a) &&
      ['k', 'n', 'ip', 'v'].every(f => !(G[f] || '').trim() || d[f].includes(G[f].trim().toLowerCase()));
    tr.style.display = ok ? '' : 'none';
  });
}
async function suche() {
  q('#fund').innerHTML = ('<div class="karte">' + T('SUCHE_LAEUFT_CA_5_S') + '</div>');
  const r = await api('suche'), liste = Array.isArray(r.geraete) ? r.geraete : [];
  if (!liste.length) { q('#fund').innerHTML = ('<div class="karte">' + T('KEINE_MUSICCAST_GERAETE_GEFUNDEN') + '</div>'); return; }
  window._fund = liste;
  q('#fund').innerHTML = ('<div class="karte">' + T('GEFUNDENE_GERAETE') + '<table>' + '<tr>' + '<th>' + 'IP' + '</th>' + '<th>' + T('MODELL') + '</th>' + '<th>' + T('NAME') + '</th>' + '<th>' + T('MAX_LAUTSTAERKE') + '</th>' + '<th>' + '</th>' + '</tr>') + liste.map((g, i) => {
    const da = Object.values(C.geraete || {}).some(x => x.ip === g.ip);
    return `<tr><td>${esc(g.ip)}</td><td>${esc(g.modell)}${artHtml(g)}</td><td>${esc(g.name)}</td><td>${esc(g.vol_max)}</td><td>${da ? T('EINGETRAGEN') : `<button onclick="hinzu(${i})">${T('HINZUFUEGEN')}</button>`}</td></tr>`;
  }).join('') + '</table></div>';
}
function hinzu(i) {
  const g = window._fund[i];
  let k = prompt(T('SCHLUESSEL_FUER_DAS_GERAET_A_Z_0_9'), (g.name || 'geraet').toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^_|_$/g, ''));
  if (!k) return; k = schluessel(k);
  if ((C.geraete || {})[k]) { info(`${T('SCHLUESSEL_GIBT_ES_SCHON', k)}`, true); return; }
  if (Array.isArray(C.geraete) || !C.geraete) C.geraete = {};
  C.geraete[k] = geraetNeu(g, `${g.modell} ${g.name}`.trim());
  geraete(); info(T('HINZUGEFUEGT_LAUTSTAERKEN_PRUEFEN'));
}
// Wo ein Geraeteschluessel ueberall vorkommt (Gruppen, Ziel und Lautstaerke der Meldungen)
function verwendung(k) {
  const tok = s => String(s || '').split(',').map(x => x.trim());
  const gr = Object.keys(C.gruppen || {}).filter(g => (C.gruppen[g] || []).includes(k));
  const me = Object.keys(C.meldungen || {}).filter(id => tok(C.meldungen[id].ziel).includes(k) || tok(C.meldungen[id].pegel).some(t => t.split('=')[0] === k));
  return {gr, me};
}
async function umbenennen(alt) {
  let neu = prompt(`${T('NEUER_SCHLUESSEL_FUER_A_Z_0_9', alt)}`, alt);
  if (!neu) return; neu = schluessel(neu);
  if (!neu || neu === alt) return;
  if (C.geraete[neu]) { info(`${T('ES_GIBT_SCHON_EIN_GERAET_MIT_DEM_S', neu)}`, true); return; }
  // Geraete und Gruppen teilen sich die Namen (ziel=kueche muss eindeutig sein)
  let gruppeWeg = false;
  const gNeu = (C.gruppen || {})[neu];
  if (gNeu) {
    if (gNeu.length === 1 && gNeu[0] === alt) gruppeWeg = true;
    else { info(`${T('IST_SCHON_EINE_GRUPPE_GERAETE_UND', neu, gNeu.join(', '))}`, true); return; }
  }
  const {gr, me} = verwendung(alt);
  const txt = `${T('SCHLUESSEL_AENDERN_N_N_WIRD_IM_PLU', alt, neu, gr.join(', ') || T('KEINE'), me.join(', ') || T('KEINE'))}\n\n` +
    (gruppeWeg ? `${T('DIE_GRUPPE_ENTHAELT_NUR_DIESES_GER', neu)}

` : '') +
    `${T('NICHT_AUTOMATISCH_BEFEHLE_IN_LOXON', alt, alt)}`;
  if (!confirm(txt)) return;
  const tausch = s => String(s || '').split(',').map(t => { const [a, b] = t.split('='); return a.trim() === alt ? (b !== undefined ? neu + '=' + b : neu) : t; }).join(',');
  if (gruppeWeg) { delete C.gruppen[neu]; if (C.gruppen_namen) delete C.gruppen_namen[neu]; }
  const G = {};
  for (const [k, g] of Object.entries(C.geraete)) G[k === alt ? neu : k] = g;  // Reihenfolge behalten
  C.geraete = G;
  for (const g of Object.keys(C.gruppen || {})) C.gruppen[g] = C.gruppen[g].map(x => x === alt ? neu : x);
  for (const m of Object.values(C.meldungen || {})) { m.ziel = tausch(m.ziel); if (typeof m.pegel === 'string') m.pegel = tausch(m.pegel); }
  await speichern(); geraete();
}
async function pegelTest(ziel) {
  await speichern();
  await api('test', {ziel, pegeltest: 1});
  info(`${T('TEST_AN_GESENDET_LEISE_NORMAL_LAUT', ziel)}`);
}

// ---------------------------------------------------------------- Gruppen
const DEL = (titel, js) => `<button class="lb-btn lb-btn-sm lb-btn-danger lb-btn-icon" title="${esc(titel)}" onclick="${js}"><i class="pi pi-trash"></i></button>`;
function gruppen() {
  const G = C.gruppen || {}, gname = k => (C.geraete[k] || {}).name || k;
  let h = `<h3>${T('GRUPPEN')}</h3><table><tr><th>${T('SCHLUESSEL')}</th><th>${T('NAME')}</th><th>${T('GERAETE')}</th><th></th></tr>`;
  for (const [g, liste] of Object.entries(G)) {
    const rest = geraeteKeys().filter(k => !liste.includes(k));
    h += `<tr><td style="white-space:nowrap">${esc(g)} <a href="#" class="edit" title="${T('SCHLUESSEL_AENDERN')}" onclick="grUmbenennen('${g}');return false"><i class="pi pi-pencil"></i></a></td>
    <td><input type="text" style="min-width:12em" placeholder="${esc(g)}" value="${esc((C.gruppen_namen || {})[g])}" onchange="grName('${g}',this.value)"></td>
    <td>${liste.map(k => `<span class="chip" title="${esc(k)}">${esc(gname(k))}<a href="#" title="${T('AUS_DER_GRUPPE_ENTFERNEN')}" onclick="grSetze('${g}','${k}',false);gruppen();return false">×</a></span>`).join('')}
    ${rest.length ? `<select class="plus" onchange="if(this.value){grSetze('${g}',this.value,true);gruppen()}"><option value="">+ ${T('GERAET_HINZUFUEGEN')}</option>${rest.map(k => `<option value="${esc(k)}">${esc(gname(k))} (${esc(k)})</option>`).join('')}</select>` : ''}</td>
    <td style="white-space:nowrap;text-align:right"><button class="lb-btn lb-btn-sm lb-btn-icon" title="${T('TESTANSAGE_AN_ALLE_GERAETE_DER_GRU')}" onclick="pegelTest('${g}')"><i class="pi pi-volume-up"></i> ${T('TEST')}</button>${DEL(T('GRUPPE_LOESCHEN'), `grLoeschen('${g}')`)}</td></tr>`;
  }
  if (!Object.keys(G).length) h += `<tr><td colspan="4">${T('NOCH_KEINE_GRUPPEN')}</td></tr>`;
  h += `</table><p style="display:flex;gap:8px;align-items:center"><input type="text" id="neuGr" class="k" placeholder="${T('NEUE_GRUPPE')}"> <button class="lb-btn lb-btn-sm lb-btn-icon" onclick="neuGruppe()"><i class="pi pi-plus"></i> ${T('HINZUFUEGEN')}</button></p>${btnSpeichern}
  <p class="hinweis">${T('EINE_GRUPPE_IST_EIN_ZIEL_FUER_MELD')}</p>`;
  q('#inhalt').innerHTML = h;
}
function grName(g, v) {
  C.gruppen_namen = (C.gruppen_namen && !Array.isArray(C.gruppen_namen)) ? C.gruppen_namen : {};
  if (v.trim()) C.gruppen_namen[g] = v.trim(); else delete C.gruppen_namen[g];
}
function grSetze(g, k, an) { const l = C.gruppen[g]; const i = l.indexOf(k); if (an && i < 0) l.push(k); if (!an && i >= 0) l.splice(i, 1); }
function neuGruppe() {
  const k = schluessel(q('#neuGr').value); if (!k) return;
  if ((C.geraete || {})[k]) { info(`${T('IST_SCHON_EIN_GERAET_GRUPPEN_UND_G', k)}`, true); return; }
  if (Array.isArray(C.gruppen) || !C.gruppen) C.gruppen = {};
  C.gruppen[k] = C.gruppen[k] || []; gruppen();
}
function grNutzung(g) { return Object.keys(C.meldungen || {}).filter(id => String(C.meldungen[id].ziel || '').split(',').map(x => x.trim()).includes(g)); }
function grLoeschen(g) {
  const me = grNutzung(g);
  if (!confirm(`${T('GRUPPE_LOESCHEN_2', g)}` + (me.length ? `\n\n${T('SIE_IST_ZIEL_DIESER_MELDUNGEN_DIES', me.join(', '))}` : ''))) return;
  delete C.gruppen[g]; if (C.gruppen_namen) delete C.gruppen_namen[g]; gruppen();
}
async function grUmbenennen(alt) {
  let neu = prompt(`${T('NEUER_NAME_FUER_DIE_GRUPPE_A_Z_0_9', alt)}`, alt);
  if (!neu) return; neu = schluessel(neu);
  if (!neu || neu === alt) return;
  if (C.gruppen[neu] || (C.geraete || {})[neu]) { info(`${T('IST_SCHON_VERGEBEN_GRUPPE_ODER_GER', neu)}`, true); return; }
  const me = grNutzung(alt);
  if (!confirm(`${T('GRUPPE_UMBENENNEN_N_N_WIRD_AUTOMAT', alt, neu, me.join(', ') || T('KEINE_2'), alt)}`)) return;
  const G = {}; for (const [k, v] of Object.entries(C.gruppen)) G[k === alt ? neu : k] = v; C.gruppen = G;
  if (C.gruppen_namen && C.gruppen_namen[alt]) { C.gruppen_namen[neu] = C.gruppen_namen[alt]; delete C.gruppen_namen[alt]; }
  for (const m of Object.values(C.meldungen || {})) m.ziel = String(m.ziel || '').split(',').map(t => t.trim() === alt ? neu : t).join(',');
  await speichern(); gruppen();
}

// ---------------------------------------------------------------- Raeume
let RSPRACHE = null, PROBE_ZIEL = null;
function zielOptionen(sel) {
  const o = k => `<option value="${esc(k)}" ${k === sel ? 'selected' : ''}>${esc(zielName(k))}</option>`;
  return `<optgroup label="${T('GRUPPEN')}">${Object.keys(C.gruppen || {}).map(o).join('')}</optgroup><optgroup label="${T('GERAETE')}">${geraeteKeys().map(o).join('')}</optgroup>`;
}
// Sprachauswahl ueber der Tabelle: erste Sprache ist Vorlage, gewaehlte Sprache wird daneben bearbeitet. Zaehlt fehlende Texte.
function sprachLeiste(aktiv, fehlend, onclick) {
  return `<div class="lb-btn-group" style="margin:4px 0 8px">${sprachen().map(x => {
    const f = fehlend(x.code);
    return `<button class="lb-btn lb-btn-sm ${x.code === aktiv ? 'lb-btn-primary' : ''}" onclick="${onclick}('${x.code}')">${esc(x.name)}${f ? ' <span style="opacity:.75">(' + `${T('FEHLEN', f)}` + ')</span>' : ''}</button>`;
  }).join('')}</div>`;
}
function raeume() {
  const sp = sprachen(), R = C.raeume || {}, viele = Object.keys(R).length >= 10;
  if (PROBE_ZIEL === null) PROBE_ZIEL = geraeteKeys()[0] || '';
  if (!sp.some(x => x.code === RSPRACHE)) RSPRACHE = (sp[0] || {}).code;
  const erste = sp[0] || {code: LANG, name: dn('language', LANG)}, akt = sp.find(x => x.code === RSPRACHE) || erste;
  const spalten = akt.code === erste.code ? [erste] : [erste, akt];
  let h = `<h3>${T('RAEUME')} <a href="#" class="lb-btn lb-btn-sm lb-btn-icon" onclick="loxoneRaeume();return false"><i class="pi pi-download"></i> ${T('RAEUME_AUS_LOXONE_UEBERNEHMEN')}</a> <a href="#" class="lb-btn lb-btn-sm lb-btn-icon" onclick="vsOeffnen('r');return false"><i class="pi pi-globe"></i> ${T('UEBERSETZEN')}</a></h3>
  <div id="loximport"></div><div id="vorschlag"></div>
  ${sp.length > 1 ? sprachLeiste(akt.code, c => Object.values(R).filter(r => !(r[c] || '').trim()).length, 'raumSprache') : ''}
  <table><tr><th style="white-space:nowrap">${T('SCHLUESSEL')}${viele ? lupe('r', 'k') : ''}</th>${spalten.map(x => `<th style="white-space:nowrap">${esc(x.name)}${x.code === erste.code && spalten.length > 1 ? (' ' + '<span class="hinweis">' + T('VORLAGE') + '</span>') : ''}${viele ? lupe('r', x.code) : ''}</th>`).join('')}<th></th></tr>`;

  for (const [k, r] of Object.entries(R)) {
    const such = spalten.map(x => `data-${x.code}="${esc((r[x.code] || '').toLowerCase())}"`).join(' ');
    h += `<tr data-k="${esc(k)}" ${such}><td style="white-space:nowrap">${esc(k)} <a href="#" class="edit" title="${T('SCHLUESSEL_AENDERN')}" onclick="raumUmbenennen('${k}');return false"><i class="pi pi-pencil"></i></a></td>
      ${spalten.map(x => `<td><input type="text" value="${esc(r[x.code])}" placeholder="${x.code === erste.code ? T('Z_B_IN_DER_KUECHE') : esc(r[erste.code] || '')}" onchange="C.raeume['${k}']['${x.code}']=this.value.trim()"></td>`).join('')}
      <td style="white-space:nowrap;text-align:right"><button class="lb-btn lb-btn-sm lb-btn-icon" title="${T('SPRICHT_DEN_RAUMNAMEN_IN_ALLEN_SPR')}" onclick="raumProbe('${k}')"><i class="pi pi-volume-up"></i> ${T('TEST')}</button>${DEL(T('RAUM_LOESCHEN'), `raumLoeschen('${k}')`)}</td></tr>`;
  }
  if (!Object.keys(R).length) h += `<tr><td colspan="${spalten.length + 2}">${T('NOCH_KEINE_RAEUME_UEBER_RAEUME_AUS')}</td></tr>`;
  h += `</table><p style="display:flex;gap:8px;align-items:center;flex-wrap:wrap"><input type="text" id="neuR" class="k" placeholder="${T('NEUER_RAUM')}"> <button class="lb-btn lb-btn-sm lb-btn-icon" onclick="neuRaum()"><i class="pi pi-plus"></i> ${T('HINZUFUEGEN')}</button>
  <span style="margin-left:auto" class="hinweis">${T('TEST_AUSGEBEN_AUF')}</span> <select style="width:auto" onchange="PROBE_ZIEL=this.value">${zielOptionen(PROBE_ZIEL)}</select></p>${btnSpeichern}
  <p class="hinweis">${T('SO_KLINGT_DER_RAUM_IM_SATZ_Z_B_IN')}</p>`;
  q('#inhalt').innerHTML = h;
  if (viele) raeumeFiltern();
}
function raumSprache(c) { RSPRACHE = c; raeume(); }
// Deutscher Vorschlag "in der Kueche" / "im Bad" aus dem Loxone-Raumnamen (ohne Geschosskuerzel)
function raumVorschlag(name, sprache) {
  const n = name.replace(/^(AU|EG|OG|KG|UG|DG|ZE)\s+/i, '').trim(), w = n.split(/\s/)[0].split('-').pop().toLowerCase();
  if (sprache !== 'de') return ({en: 'in the ', es: 'en ', nl: 'in de ', fr: 'dans '}[sprache] || '') + n;
  const der = /(e|ei|ung|heit|keit|schaft|ion|ie|ik)$/.test(w) || ['garage', 'küche', 'terrasse', 'diele', 'werkstatt', 'auffahrt', 'einfahrt', 'garderobe', 'speisekammer', 'loggia', 'sauna'].includes(w);
  const sonder = {terrasse: 'auf der ', dachterrasse: 'auf der ', balkon: 'auf dem ', dachboden: 'auf dem ', speicher: 'auf dem ', auffahrt: 'an der ', einfahrt: 'an der ', hof: 'im '};
  return (sonder[w] || (der ? 'in der ' : 'im ')) + n;
}
async function loxoneRaeume() {
  q('#loximport').innerHTML = ('<div class="karte">' + T('LESE_RAEUME_AUS_DEM_MINISERVER') + '</div>');
  const r = await api('loxone_raeume');
  if (!r.ok) { q('#loximport').innerHTML = `<div class="karte">${T('FEHLER', esc(fx(r.fehler)))}</div>`; return; }
  const erste = (sprachen()[0] || {}).code || 'de';
  const rel = r.raeume.filter(x => !/nicht zugeordnet|zentral/i.test(x.name));
  const neu = rel.map(x => ({...x, k: schluesselRoh(x.name)})).filter(x => x.k && !(C.raeume || {})[x.k]);
  window._lox = neu;
  if (!neu.length) { q('#loximport').innerHTML = `<div class="karte">${T('ALLE_RAEUME_AUS_SIND_SCHON_IM_PLUG', rel.length, esc(r.miniserver))} <a href="#" onclick="q('#loximport').innerHTML='';return false">${T('SCHLIESSEN')}</a></div>`; return; }
  q('#loximport').innerHTML = `<div class="karte">${T('RAEUME_AUS_FEHLEN_IM_PLUGIN', neu.length, esc(r.miniserver))}
    <table><tr><th></th><th>${T('LOXONE_RAUM')}</th><th>${T('SCHLUESSEL')}</th><th>${T('VORSCHLAG_BITTE_PRUEFEN', esc((sprachen()[0] || {}).name || dn('language', LANG)))}</th></tr>
    ${neu.map((x, i) => `<tr><td><input type="checkbox" checked id="lx${i}"></td><td>${esc(x.name)}</td><td><code>${esc(x.k)}</code></td>
    <td><input type="text" id="lxt${i}" value="${esc(raumVorschlag(x.name, erste))}"></td></tr>`).join('')}</table>
    ${WIZ ? '' : `<button class="lb-btn lb-btn-sm lb-btn-primary lb-btn-icon" onclick="loxoneUebernehmen()"><i class="pi pi-check"></i> ${T('AUSGEWAEHLTE_UEBERNEHMEN')}</button>
    <button class="lb-btn lb-btn-sm" onclick="q('#loximport').innerHTML=''">${T('ABBRECHEN')}</button>
    <p class="hinweis">${T('DIE_ANDEREN_SPRACHEN_BLEIBEN_LEER')}</p>`}</div>`;
}
function loxoneNehmen() {
  const erste = (sprachen()[0] || {}).code || LANG;
  if (Array.isArray(C.raeume) || !C.raeume) C.raeume = {};
  let n = 0;
  window._lox.forEach((x, i) => { if (q('#lx' + i).checked) { C.raeume[x.k] = {[erste]: q('#lxt' + i).value.trim()}; n++; } });
  return n;
}
function loxoneUebernehmen() { const n = loxoneNehmen(); raeume(); info(`${T('RAEUME_UEBERNOMMEN_BITTE_PRUEFEN_U', n)}`); }
function raeumeFiltern() {
  document.querySelectorAll('#inhalt tr[data-k]').forEach(tr => {
    tr.style.display = Object.entries(F.r).filter(([f]) => f !== '_offen').every(([f, v]) => !(v || '').trim() || (tr.dataset[f] || '').includes(v.trim().toLowerCase())) ? '' : 'none';
  });
}
function neuRaum() {
  const k = schluessel(q('#neuR').value); if (!k) return;
  if (Array.isArray(C.raeume) || !C.raeume) C.raeume = {};
  if (C.raeume[k]) { info(`${T('DEN_RAUM_GIBT_ES_SCHON', k)}`, true); return; }
  C.raeume[k] = {}; raeume();
}
function raumLoeschen(k) {
  if (!confirm(`${T('RAUM_LOESCHEN_N_N_BEFEHLE_IN_LOXON', k, k)}`)) return;
  delete C.raeume[k]; raeume();
}
async function raumUmbenennen(alt) {
  let neu = prompt(`${T('NEUER_SCHLUESSEL_FUER_DEN_RAUM', alt)}`, alt);
  if (!neu) return; neu = schluessel(neu);
  if (!neu || neu === alt) return;
  if (C.raeume[neu]) { info(`${T('DEN_RAUM_GIBT_ES_SCHON', neu)}`, true); return; }
  if (!confirm(`${T('RAUM_UMBENENNEN_N_N_ACHTUNG_LOXONE', alt, neu, alt, alt, neu)}`)) return;
  const R = {}; for (const [k, v] of Object.entries(C.raeume)) R[k === alt ? neu : k] = v; C.raeume = R;
  await speichern(); raeume();
}
async function raumProbe(k) {
  const r = C.raeume[k] || {}, sp = sprachen();
  if (!PROBE_ZIEL) { info(T('KEIN_GERAET_ZUM_ANHOEREN_VORHANDEN'), true); return; }
  if (!sp.some(x => (r[x.code] || '').trim())) { info(T('FUER_DIESEN_RAUM_GIBT_ES_NOCH_KEIN'), true); return; }
  if (!await speichern()) return;
  await api('test', {ziel: PROBE_ZIEL, raumtest: k, pegel: 'leise'});
  info(`${T('RAUM_WIRD_AUF_GESPROCHEN', k, zielName(PROBE_ZIEL))}`);
}

// ---------------------------------------------------------------- Meldungen
let MSPRACHE = null, TEST_ZIEL = '', PRUEF = false;
// Pflichtfeld: "Text" in der ersten Sprache. Fehlt er, wird nicht gespeichert, die Meldung aufgeklappt und das Feld rot umrandet.
const textFehlt = m => !(((m.texte || {})[(sprachen()[0] || {}).code] || {}).text || '').trim();
function meldPruefen() {
  const f = Object.keys(C.meldungen || {}).filter(id => textFehlt(C.meldungen[id]));
  PRUEF = f.length > 0;
  if (!PRUEF) return true;
  f.forEach(id => OFFEN[id] = 1); meldungen();
  const t = q('.pflichtfehlt'); if (t) { t.scrollIntoView({block: 'center'}); t.focus(); }
  info(`${T('NICHT_GESPEICHERT_ES_FEHLT_DER_TEX', f.join(', '))}`, true);
  return false;
}
const OFFEN = {};  // aufgeklappte Meldungen
const STUFEN = ['leise', 'normal', 'laut'], stn = x => ({leise: T('LEISE'), normal: T('NORMAL'), laut: T('LAUT')})[x] || x;
// "normal,buero=leise" <-> {basis:'normal', aus:{buero:'leise'}}
function pegelLesen(p) { const r = {basis: 'normal', aus: {}}; String(p || 'normal').split(',').forEach(t => { const [a, b] = t.split('=').map(x => (x || '').trim()); if (b) r.aus[a] = b; else if (a) r.basis = a; }); return r; }
function pegelSchreiben(r) { return [r.basis, ...Object.entries(r.aus).map(([k, v]) => k + '=' + v)].join(','); }
const FELDER = [['text', T('TEXT'), T('MIT_FUER_DEN_RAUM_Z_B_DAS_FENSTER')], ['mehrere', T('MEHRERE_RAEUME'), T('OPTIONAL_TEXT_WENN_MEHRERE_RAEUME')], ['ohne_raum', T('OHNE_RAUM'), T('OPTIONAL_TEXT_WENN_LOXONE_KEINEN_R')]];
// Betriebsmodi aus Loxone, je Meldung: nicht ausgeben oder erst nach dem Ende ausgeben
let BM = null, BMFEHLER = '';
async function bmLaden() {
  if (BM) return; BM = [];
  const r = await api('betriebsmodi').catch(e => ({ok: false, fehler: String(e)}));
  if (r.ok) BM = r.modi || []; else BMFEHLER = r.fehler || '?';
  if (TAB === 'meldungen') meldungen();
}
function bmSetze(id, f, name, an) {
  const m = C.meldungen[id], l = new Set(m[f] || []);
  an ? l.add(name) : l.delete(name);
  if (l.size) m[f] = [...l]; else delete m[f];
  meldungen();
}
function bmFeld(id, m, f, titel, tip) {
  const l = m[f] || [];
  return `<div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin:6px 0"><span style="min-width:23em">${titel} <i class="pi pi-info-circle tip" data-tip="${esc(tip)}"></i></span>
  ${l.map((n, j) => `<span class="chip">${esc(n)}<a href="#" title="${T('BM_ENTFERNEN')}" onclick="bmSetze('${id}','${f}',C.meldungen['${id}']['${f}'][${j}],false);return false">×</a></span>`).join('')}
  <select style="width:auto" onchange="if(this.value!=='')bmSetze('${id}','${f}',BM[+this.value],true)"><option value="">${T('BM_WAEHLEN')}</option>${(BM || []).map((n, j) => l.includes(n) ? '' : `<option value="${j}">${esc(n)}</option>`).join('')}</select></div>`;
}
function meldungen() {
  const sp = sprachen(), M = C.meldungen || {};
  if (!BM && Object.keys(M).some(k => OFFEN[k])) bmLaden();
  if (!sp.some(x => x.code === MSPRACHE)) MSPRACHE = (sp[0] || {}).code;
  const erste = sp[0] || {code: LANG, name: dn('language', LANG)}, akt = sp.find(x => x.code === MSPRACHE) || erste;
  const spalten = akt.code === erste.code ? [erste] : [erste, akt];
  const fehlt = c => Object.values(M).filter(m => !((m.texte || {})[c] || {}).text).length;
  let h = `<h3>${T('MELDUNGEN')} <a href="#" class="lb-btn lb-btn-sm lb-btn-icon" onclick="vlOeffnen();return false"><i class="pi pi-list"></i> ${T('AUS_VORLAGE')}</a> <a href="#" class="lb-btn lb-btn-sm lb-btn-icon" onclick="vsOeffnen('m');return false"><i class="pi pi-globe"></i> ${T('UEBERSETZEN')}</a></h3><div id="vorschlag"></div>${sp.length > 1 ? sprachLeiste(akt.code, fehlt, 'meldSprache') : ''}
  <table><tr><th>${T('SCHLUESSEL')}</th><th>${T('ZIEL')}</th><th>${T('LAUTSTAERKE')}</th><th>${esc(akt.name)}</th><th></th></tr>`;
  for (const [id, m] of Object.entries(M)) {
    m.texte = m.texte || {};
    const pg = pegelLesen(m.pegel), auf = OFFEN[id];
    h += `<tr><td style="white-space:nowrap"><a href="#" style="color:inherit;text-decoration:none" onclick="OFFEN['${id}']=!OFFEN['${id}'];meldungen();return false" title="${auf ? T('ZUKLAPPEN') : T('TEXTE_BEARBEITEN')}"><i class="pi ${auf ? 'pi-chevron-down' : 'pi-chevron-right'}" style="font-size:11px"></i> ${esc(id)}</a> <a href="#" class="edit" title="${T('SCHLUESSEL_AENDERN')}" onclick="meldUmbenennen('${id}');return false"><i class="pi pi-pencil"></i></a></td>
    <td><select style="width:auto" onchange="C.meldungen['${id}'].ziel=this.value;meldungen()">${zielOptionen(m.ziel)}</select></td>
    <td style="white-space:nowrap"><select style="width:6.5em" onchange="pgSetze('${id}',null,this.value)">${STUFEN.map(x => `<option value="${x}" ${x === pg.basis ? 'selected' : ''}>${stn(x)}</option>`).join('')}</select>
      ${Object.entries(pg.aus).map(([k, v]) => `<span class="chip">${esc(zielName(k))}: ${esc(stn(v))}<a href="#" title="${T('WIEDER_SO_LAUT_WIE_DIE_ANDEREN')}" onclick="pgSetze('${id}','${k}','');return false">×</a></span>`).join('')}
</td>
    <td class="hinweis" style="max-width:28em;overflow:hidden;text-overflow:ellipsis;white-space:nowrap">${esc(((m.texte[akt.code] || {}).text) || ('– ' + T('KEIN_TEXT')))}</td>
    <td style="white-space:nowrap;text-align:right"><button class="lb-btn lb-btn-sm lb-btn-icon" title="${T('MELDUNG_ABSPIELEN')}" onclick="testMeldung('${id}')"><i class="pi pi-volume-up"></i> ${T('TEST')}</button>${DEL(T('MELDUNG_LOESCHEN'), `meldLoeschen('${id}')`)}</td></tr>`;
    if (auf) {
      h += `<tr><td colspan="5"><div class="karte">
      <table><tr><th></th>${spalten.map(x => `<th>${esc(x.name)}${spalten.length > 1 && x.code === erste.code ? (' ' + '<span class="hinweis">' + T('VORLAGE') + '</span>') : ''}</th>`).join('')}</tr>
      ${FELDER.map(([f, titel, tip]) => `<tr><td style="white-space:nowrap;width:1%">${titel}${f === 'text' ? ' <span class="pflicht">*</span>' : ''} <i class="pi pi-info-circle tip" data-tip="${esc(tip)}"></i></td>${spalten.map(x => `<td><textarea rows="3" ${PRUEF && f === 'text' && x.code === erste.code && textFehlt(m) ? 'class="pflichtfehlt"' : ''} oninput="this.classList.remove('pflichtfehlt')" placeholder="${x.code === erste.code ? '' : esc(((m.texte[erste.code] || {})[f]) || '')}" onchange="mSetze('${id}','${x.code}','${f}',this.value)">${esc((m.texte[x.code] || {})[f])}</textarea></td>`).join('')}</tr>`).join('')}
      </table>
      <div class="meldfuss"><div style="flex:1 1 400px;min-width:0">${pegelJeGeraet(id, m, pg)}</div>
      <div style="display:flex;gap:8px;align-items:center"><span class="hinweis" style="white-space:nowrap">${T('TEST_MIT_RAUM')}</span> <select style="width:auto" id="raum_${id}"><option value="">${T('OHNE_RAUM_2')}</option>${Object.keys(C.raeume || {}).map(k => `<option value="${esc(k)}">${esc(((C.raeume[k] || {})[erste.code]) || k)}</option>`).join('')}</select></div></div>
      <div style="margin-top:12px"><div style="margin:0 0 4px">${T('BM_TITEL')}</div>
      ${bmFeld(id, m, 'nicht_bei', T('BM_NICHT'), T('BM_TIP_NICHT'))}${bmFeld(id, m, 'spaeter_bei', T('BM_SPAETER'), T('BM_TIP_SPAETER'))}
      <p class="hinweis" style="margin:4px 0 0">${BMFEHLER ? esc(T('BM_FEHLER', BMFEHLER)) + ' ' : ''}${T('BM_HINWEIS')}</p></div>
      </div></td></tr>`;
    }
  }
  if (!Object.keys(M).length) h += `<tr><td colspan="5">${T('NOCH_KEINE_MELDUNGEN')}</td></tr>`;
  h += `</table><p style="display:flex;gap:8px;align-items:center"><input type="text" id="neuM" class="k" placeholder="${T('NEUE_MELDUNG')}"> <button class="lb-btn lb-btn-sm lb-btn-icon" onclick="neuMeldung()"><i class="pi pi-plus"></i> ${T('HINZUFUEGEN')}</button>
  <span style="margin-left:auto" class="hinweis">${T('TEST_AUSGEBEN_AUF')}</span> <select style="width:auto" onchange="TEST_ZIEL=this.value"><option value="">${T('ZIEL_LT_KONFIGURATION')}</option>${zielOptionen(TEST_ZIEL)}</select></p>${btnSpeichern}
  <p class="hinweis"><span class="pflicht">*</span> ${T('PFLICHTFELD_IN_FEHLT_DER_TEXT_IN_E', esc(erste.name))}</p>`;
  q('#inhalt').innerHTML = h;
}
// Lautstaerke je Geraet: alle Geraete im Ziel, jedes kann von der Lautstaerke der Meldung abweichen
// Bis 10 Geraete zweispaltig, darueber stehen dort nur die Ausnahmen, weitere kommen ueber "+ Ausnahme hinzufuegen" dazu
const PGNEU = {};
function pgNeu(id, k) { if (!k) return; delete PGNEU[id]; pgSetze(id, k, STUFEN.find(x => x !== pegelLesen(C.meldungen[id].pegel).basis)); }
function pegelJeGeraet(id, m, pg) {
  const ziel = (C.gruppen || {})[m.ziel] || ((C.geraete || {})[m.ziel] ? [m.ziel] : []);
  const alle = [...new Set([...ziel, ...Object.keys(pg.aus)])];
  if (alle.length < 2 && !Object.keys(pg.aus).length) return '';
  const viele = alle.length > 10, ausn = Object.keys(pg.aus), raster = viele ? 'display:grid;grid-template-columns:fit-content(20em) 15.5em auto;justify-content:start;gap:14px;align-items:center;margin:4px 0' : '';
  const stufen = k => STUFEN.map(x => `<option value="${x}" ${pg.aus[k] === x ? 'selected' : ''}>${stn(x)}</option>`).join('');
  const zeile = (k, optionen, ende = '') => `<div style="${raster}"><span>${esc(zielName(k))}${ziel.includes(k) ? '' : (' ' + '<span class="hinweis">' + T('NICHT_IM_ZIEL') + '</span>')}</span>
    <select style="width:100%" onchange="pgSetze('${id}','${k}',this.value)">${optionen}</select>${ende}</div>`;
  return `<div style="margin:0 0 4px">${T('LAUTSTAERKE_JE_GERAET')}</div>
  <p class="hinweis" style="margin:0 0 8px">${T('DIE_MELDUNG_LAEUFT_UEBERALL_IN_SOL', esc(stn(pg.basis)), viele ? `${T('FUEGE_ES_HIER_ALS_AUSNAHME_HINZU')}` : `${T('STELLE_ES_HIER_EIN')}`)}</p>
  ${viele ? '' : '<div class="geraetepaare">' + alle.map(k => zeile(k, `<option value="">${T('WIE_MELDUNG', esc(stn(pg.basis)))}</option>${stufen(k)}`)).join('') + '</div>'}${!viele ? '' :
    ausn.map(k => zeile(k, stufen(k), DEL(T('AUSNAHME_ENTFERNEN'), `pgSetze('${id}','${k}','')`))).join('') +
    (PGNEU[id] ? `<div style="${raster}"><select style="width:100%" onchange="pgNeu('${id}',this.value)"><option value="">${T('GERAET_WAEHLEN')}</option>${alle.filter(k => !pg.aus[k]).map(k => `<option value="${esc(k)}">${esc(zielName(k))}</option>`).join('')}</select>
      <a href="#" onclick="delete PGNEU['${id}'];meldungen();return false">${T('ABBRECHEN')}</a></div>`
    : ausn.length < alle.length ? `<button class="lb-btn lb-btn-sm lb-btn-icon" onclick="PGNEU['${id}']=1;meldungen()"><i class="pi pi-plus"></i> ${T('AUSNAHME_HINZUFUEGEN')}</button>` : '')}`;
}
function meldSprache(c) { MSPRACHE = c; meldungen(); }
function pgSetze(id, k, v) {
  const m = C.meldungen[id], r = pegelLesen(m.pegel);
  if (k === null) r.basis = v; else if (v) r.aus[k] = v; else delete r.aus[k];
  m.pegel = pegelSchreiben(r); meldungen();
}
function mSetze(id, code, f, v) { const t = C.meldungen[id].texte; t[code] = t[code] || {}; if (v.trim()) t[code][f] = v.trim(); else delete t[code][f]; }
function neuMeldung() {
  const k = schluessel(q('#neuM').value); if (!k) return;
  if (Array.isArray(C.meldungen) || !C.meldungen) C.meldungen = {};
  if (C.meldungen[k]) { info(`${T('DIE_MELDUNG_GIBT_ES_SCHON', k)}`, true); return; }
  C.meldungen[k] = {ziel: Object.keys(C.gruppen || {})[0] || geraeteKeys()[0] || '', pegel: 'normal', texte: {}}; OFFEN[k] = 1; meldungen();
}
function meldLoeschen(id) {
  if (!confirm(`${T('MELDUNG_LOESCHEN_N_N_BEFEHLE_IN_LO', id, id)}`)) return;
  delete C.meldungen[id]; meldungen();
}
async function meldUmbenennen(alt) {
  let neu = prompt(`${T('NEUER_SCHLUESSEL_FUER_DIE_MELDUNG', alt)}`, alt);
  if (!neu) return; neu = schluessel(neu);
  if (!neu || neu === alt) return;
  if (C.meldungen[neu]) { info(`${T('DIE_MELDUNG_GIBT_ES_SCHON', neu)}`, true); return; }
  if (!confirm(`${T('MELDUNG_UMBENENNEN_N_N_ACHTUNG_LOX', alt, neu, alt, neu)}`)) return;
  const M = {}; for (const [k, v] of Object.entries(C.meldungen)) M[k === alt ? neu : k] = v; C.meldungen = M;
  if (OFFEN[alt]) { OFFEN[neu] = 1; delete OFFEN[alt]; }
  await speichern(); meldungen();
}
async function testMeldung(id) {
  const r = q('#raum_' + id), raum = r ? r.value : '';
  if (!await speichern()) return;
  const ok = await api('test', {meldung: id, raum, ziel: TEST_ZIEL, sofort: 1});
  ok.ok ? info(`${T('MELDUNG_WIRD_ABGESPIELT_AUF', id, zielName(TEST_ZIEL || C.meldungen[id].ziel))}`) : info(`${T('FEHLER', fx(ok.fehler))}`, true);
}

// ---------------------------------------------------------------- Sprachen & Stimmen
let INST = [], VERF = null, STFILTER = '';
const dn = (art, code) => { try { return new Intl.DisplayNames([LANG], {type: art}).of(code) || code; } catch (e) { return code; } };
const fam = name => String(name || '').split('_')[0];
const QUALI = {x_low: T('QUALI_0'), low: T('QUALI_1'), medium: T('QUALI_2'), high: T('QUALI_3')};
// "de_DE-thorsten-medium" -> {titel: 'Thorsten', land: 'Deutschland', quali: 'mittel'}
function stInfo(name) {
  const m = /^([a-z]{2,3})_([A-Z]{2})-(.+)-(x_low|low|medium|high)$/.exec(name) || [];
  return m[3] ? {titel: m[3].replace(/_/g, ' ').replace(/^./, c => c.toUpperCase()), land: dn('region', m[2]), quali: QUALI[m[4]]} : {titel: name, land: '', quali: ''};
}
const PROBESATZ = {de: 'Hallo, so klinge ich bei einer Ansage.', en: 'Hello, this is how I sound.', es: 'Hola, así suena mi voz.', fr: 'Bonjour, voici ma voix.', it: 'Ciao, questa è la mia voce.', nl: 'Hallo, zo klink ik.', pt: 'Olá, esta é a minha voz.', pl: 'Cześć, tak brzmi mój głos.', da: 'Hej, sådan lyder jeg.', sv: 'Hej, så här låter jag.', no: 'Hei, slik høres jeg ut.', fi: 'Hei, tältä ääneni kuulostaa.', cs: 'Ahoj, takhle zním.', sk: 'Ahoj, takto zniem.', hu: 'Szia, így hangzik a hangom.', ro: 'Bună, așa sună vocea mea.', tr: 'Merhaba, sesim böyle.', el: 'Γεια, έτσι ακούγομαι.', ru: 'Привет, так звучит мой голос.', vi: 'Xin chào, đây là giọng nói của tôi.', ca: 'Hola, així sona la meva veu.', zh: '你好，这是我的声音。', uk: 'Привіт, так звучить мій голос.'};
async function sprachenTab() {
  const fertig = api('stimmen_verfuegbar').catch(() => ({}));
  INST = (await api('stimmen_installiert')).stimmen || [];
  if (!Array.isArray(INST)) INST = [];
  sprachenZeigen();
  if (!VERF) { const r = await fertig; VERF = Array.isArray(r.stimmen) ? r.stimmen : []; sprachenZeigen(); }
}
function sprachenZeigen() {
  if (PROBE_ZIEL === null) PROBE_ZIEL = geraeteKeys()[0] || '';
  const sp = sprachen(), n = sp.length;
  const stimmeVon = s => INST.find(x => x.name === String(s.stimme || '').split('#')[0]);
  const mitSprecher = sp.some(s => (stimmeVon(s) || {sprecher: []}).sprecher.length > 1);
  let h = `<h3>${T('SPRACHEN')}</h3><table><tr><th style="width:1%;white-space:nowrap">${T('REIHENFOLGE')}</th><th>${T('SPRACHE')}</th><th>${T('STIMME')}</th>${mitSprecher ? ('<th>' + T('SPRECHER') + '</th>') : ''}<th></th></tr>`;
  sp.forEach((s, i) => {
    const passend = INST.filter(x => fam(x.name) === s.code), st = stimmeVon(s), sprecher = (st || {sprecher: []}).sprecher, nr = String(s.stimme || '').split('#')[1] || '0';
    const pfeil = (d, icon, titel) => `<button class="lb-btn lb-btn-sm lb-btn-icon" title="${titel}" ${i + d < 0 || i + d >= n ? 'disabled style="visibility:hidden"' : ''} onclick="sprSchieben(${i},${d})"><i class="pi ${icon}"></i></button>`;
    h += `<tr><td style="white-space:nowrap">${pfeil(-1, 'pi-arrow-up', T('FRUEHER_ANSAGEN'))}${pfeil(1, 'pi-arrow-down', T('SPAETER_ANSAGEN'))}</td>
    <td>${esc(s.name)} <span class="hinweis">(${esc(s.code)}${i === 0 && n > 1 ? (', ' + T('VORLAGE_2')) : ''})</span></td>
    <td>${passend.length ? `<select ${st ? '' : 'class="pflichtfehlt"'} onchange="stSetze(${i},this.value,'');sprachenZeigen()">${st ? '' : ('<option value="">' + T('STIMME_WAEHLEN') + '</option>')}${[...passend, ...(st && !passend.includes(st) ? [st] : [])].map(x => { const a = stInfo(x.name); return `<option value="${esc(x.name)}" ${x === st ? 'selected' : ''}>${esc(a.titel)} (${esc([a.land, a.quali && (T('QUALITAET') + ' ') + a.quali].filter(Boolean).join(', '))})</option>`; }).join('')}</select>`
      : `<span class="pflicht">${T('NOCH_KEINE_STIMME')}</span> <a href="#stimmen" onclick="stFilter('${esc(s.code)}')">${T('UNTEN_EINE_LADEN')}</a>`}</td>
    ${mitSprecher ? `<td>${sprecher.length > 1 ? `<select style="width:auto" onchange="stSetze(${i},null,this.value)">${sprecher.map((x, k) => `<option value="${k}" ${String(k) === nr ? 'selected' : ''}>${esc(x)}</option>`).join('')}</select>` : ''}</td>` : ''}
    <td style="white-space:nowrap;text-align:right">${st ? `<button class="lb-btn lb-btn-sm lb-btn-icon" onclick="stProbe('${esc(st.name)}',sprachen()[${i}].stimme)"><i class="pi pi-volume-up"></i> ${T('TEST')}</button>` : ''}${DEL(T('SPRACHE_ENTFERNEN'), `sprLoeschen(${i})`)}</td></tr>`;
  });
  if (!n) h += ('<tr>' + '<td colspan="4">' + T('NOCH_KEINE_SPRACHE_FUEGE_UNTEN_DEI') + '</td>' + '</tr>');
  const codes = [...new Set([...(VERF || []), ...INST].map(x => fam(x.name)))].sort((a, b) => dn('language', a).localeCompare(dn('language', b), LANG));
  const frei = codes.filter(c => !sp.some(s => s.code === c));
  h += `</table><p style="display:flex;gap:8px;align-items:center;flex-wrap:wrap"><select id="sprNeu" style="width:auto" onchange="sprNeu(this.value)"><option value="">+ ${T('SPRACHE_HINZUFUEGEN')}</option>${frei.map(c => `<option value="${esc(c)}">${esc(dn('language', c))}</option>`).join('')}</select>
  ${VERF === null ? ('<span class="hinweis">' + T('LADE_SPRACHEN') + '</span>') : ''}
  <span style="margin-left:auto" class="hinweis">${T('TEST_AUSGEBEN_AUF')}</span> <select style="width:auto" onchange="PROBE_ZIEL=this.value">${zielOptionen(PROBE_ZIEL)}</select></p>
  ${n > 1 ? `<p>${T('PAUSE_ZWISCHEN_DEN_SPRACHEN')} <input type="number" step="0.1" min="0" max="10" class="n" value="${esc(C.pause_zwischen_sprachen_s ?? 0.8)}" onchange="C.pause_zwischen_sprachen_s=Math.max(0,Math.min(10,+this.value||0))"> s</p>` : ''}${btnSpeichern}
  <p class="hinweis">${T('JEDE_ANSAGE_WIRD_IN_ALLEN_SPRACHEN')}</p>
  <h3 id="stimmen">${T('STIMMEN')}</h3><p style="display:flex;gap:8px;align-items:center"><span>${T('ANZEIGEN')}</span> <select style="width:auto" onchange="stFilter(this.value)"><option value="">${T('INSTALLIERTE_STIMMEN', INST.length)}</option>
    ${sp.length ? `<optgroup label="${T('DEINE_SPRACHEN')}">${sp.map(s => `<option value="${esc(s.code)}" ${STFILTER === s.code ? 'selected' : ''}>${esc(s.name)}</option>`).join('')}</optgroup>` : ''}
    <optgroup label="${T('WEITERE_SPRACHEN')}">${frei.map(c => `<option value="${esc(c)}" ${STFILTER === c ? 'selected' : ''}>${esc(dn('language', c))}</option>`).join('')}</optgroup></select></p>
  <div id="stliste">${stListe()}</div>
  <p class="hinweis">${T('DIE_STIMMEN_SIND_KOSTENLOS_UND_LAU')}</p>`;
  q('#inhalt').innerHTML = h;
}
function stListe() {
  const liste = !STFILTER ? INST : [...INST.filter(x => fam(x.name) === STFILTER), ...(VERF || []).filter(x => fam(x.name) === STFILTER && !INST.some(y => y.name === x.name))];
  if (STFILTER && VERF && !VERF.length) return ('<p class="hinweis">' + T('DIE_LISTE_DER_STIMMEN_IST_GERADE_N') + '</p>');
  if (!liste.length) return `<p class="hinweis">${STFILTER && VERF === null ? T('LADE_LISTE') : T('KEINE_STIMMEN')}</p>`;
  return `<table><tr><th>${T('STIMME')}</th><th>${T('LAND')}</th><th>${T('QUALITAET')}</th><th>${T('SPRECHER')}</th><th>${T('GROESSE')}</th><th></th></tr>${liste.map(x => {
    const a = stInfo(x.name), da = INST.some(y => y.name === x.name), benutzt = sprachen().filter(s => String(s.stimme).split('#')[0] === x.name);
    return `<tr><td>${esc(a.titel)} ${benutzt.length ? `<span class="chip">${esc(benutzt.map(s => s.name).join(', '))}</span>` : ''}</td><td>${esc(a.land)}</td><td>${esc(a.quali)}</td><td>${Math.max(1, x.sprecher.length)}</td><td style="white-space:nowrap">${x.mb} MB</td>
    <td style="white-space:nowrap;text-align:right">${da ? `<button class="lb-btn lb-btn-sm lb-btn-icon" onclick="stProbe('${esc(x.name)}')"><i class="pi pi-volume-up"></i> ${T('TEST')}</button>${DEL(T('STIMME_LOESCHEN'), `stLoeschen('${esc(x.name)}')`)}`
      : `<button class="lb-btn lb-btn-sm lb-btn-icon" onclick="stLaden('${esc(x.name)}',this)"><i class="pi pi-download"></i> ${T('LADEN')}</button>`}</td></tr>`;
  }).join('')}</table>`;
}
function stFilter(c) { STFILTER = c; sprachenZeigen(); q('#stimmen').scrollIntoView({block: 'start'}); return false; }
function sprSchieben(i, d) {
  const sp = C.sprachen;
  sp.splice(i + d, 0, sp.splice(i, 1)[0]); sprachenZeigen();
  if (i === 0 || i + d === 0) info(`${T('IST_JETZT_DIE_VORLAGE_IHRE_TEXTE_B', sp[0].name)}`);
}
function sprNeu(c) {
  if (!c) return;
  const da = INST.find(x => fam(x.name) === c);
  C.sprachen = [...sprachen(), {code: c, name: dn('language', c), stimme: da ? da.name : ''}];
  if (da) sprachenZeigen(); else { stFilter(c); info(`${T('JETZT_NOCH_EINE_STIMME_FUER_LADEN', dn('language', c))}`); }
}
function sprLoeschen(i) {
  const s = sprachen()[i];
  if (sprachen().length < 2) { info(T('MINDESTENS_EINE_SPRACHE_MUSS_BLEIB'), true); return; }
  if (!confirm(`${T('SPRACHE_ENTFERNEN_N_N_ANSAGEN_KOMM', s.name)}`)) return;
  C.sprachen.splice(i, 1); sprachenZeigen();
}
function sprPruefen() {
  const f = sprachen().filter(s => !INST.some(x => x.name === String(s.stimme || '').split('#')[0])).map(s => s.name || s.code);
  if (!f.length) return true;
  sprachenZeigen();
  info(`${T('NICHT_GESPEICHERT_ES_FEHLT_DIE_STI', f.join(', '))}`, true);
  return false;
}
function stSetze(i, st, sp) {
  const [a, b] = String(C.sprachen[i].stimme || '').split('#');
  st = st ?? a; sp = sp ?? b; C.sprachen[i].stimme = st + (sp ? '#' + sp : '');
}
async function stProbe(name, stimme) {
  if (!PROBE_ZIEL) { info(T('KEIN_GERAET_ZUM_TESTEN_VORHANDEN'), true); return; }
  const r = await api('test', {ziel: PROBE_ZIEL, text: PROBESATZ[fam(name)] || stInfo(name).titel, stimme: stimme || name, pegel: 'leise'});
  r.ok ? info(`${T('STIMME_WIRD_AUF_GESPROCHEN', stInfo(name).titel, zielName(PROBE_ZIEL))}`) : info(`${T('FEHLER', fx(r.fehler))}`, true);
}
async function stLaden(n, b) {
  b.disabled = true; b.innerHTML = ('<i class="pi pi-spin pi-spinner">' + '</i>' + ' ' + T('LAEDT'));
  const r = await api('stimme_laden', {name: n}).catch(e => ({ok: false, fehler: String(e)}));
  if (!r.ok) { info(`${T('FEHLER', fx(r.fehler))}`, true); sprachenTab(); return; }
  const s = sprachen().find(x => x.code === fam(n) && !x.stimme);
  if (s) s.stimme = n;
  await sprachenTab();
  s ? info(`${T('STIMME_GELADEN_UND_BEI_EINGESTELLT', stInfo(n).titel, s.name)}`) : info(`${T('STIMME_GELADEN', stInfo(n).titel)}`);
}
async function stLoeschen(n) {
  if (sprachen().some(s => String(s.stimme).split('#')[0] === n)) { info(T('DIE_STIMME_WIRD_NOCH_VON_EINER_SPR'), true); return; }
  // Auch den gespeicherten Stand pruefen: eine dort benutzte Stimme zu loeschen wuerde alle Ansagen stoppen
  const g = await api('config_laden');
  if (((g.config || {}).sprachen || []).some(s => String(s.stimme).split('#')[0] === n)) { info(T('DIE_STIMME_IST_NOCH_IM_EINSATZ_BIT'), true); return; }
  if (!confirm(`${T('STIMME_LOESCHEN_DU_KANNST_SIE_JEDE', stInfo(n).titel)}`)) return;
  await api('stimme_loeschen', {name: n}); sprachenTab();
}

// ---------------------------------------------------------------- Test
function test() {
  const sp = sprachen();
  if (PROBE_ZIEL === null) PROBE_ZIEL = geraeteKeys()[0] || '';
  q('#inhalt').innerHTML = `<h3>${T('FREIE_TESTANSAGE')}</h3><table>
  <tr><td style="width:1%;white-space:nowrap">${T('AUSGEBEN_AUF')}</td><td><select id="tz" style="width:auto" onchange="PROBE_ZIEL=this.value;testBefehl()">${zielOptionen(PROBE_ZIEL)}</select></td></tr>
  <tr><td>${T('LAUTSTAERKE')}</td><td><select id="tp" style="width:6.5em" onchange="testBefehl()">${STUFEN.map(x => `<option value="${x}" ${x === 'normal' ? 'selected' : ''}>${stn(x)}</option>`).join('')}</select></td></tr>
  ${sp.map((s, i) => `<tr><td style="white-space:nowrap">${T('TEXT_2', esc(s.name))}${i ? '' : ' <span class="pflicht">*</span>'}</td><td><textarea class="tt" data-code="${esc(s.code)}" rows="2" maxlength="300" ${i ? `placeholder="${T('LEER_LASSEN_WENN_NICHT_GESPROCHEN', esc(s.name))}"` : ''} oninput="this.classList.remove('pflichtfehlt');testBefehl()">${i ? '' : esc(PROBESATZ[s.code] || 'Test')}</textarea></td></tr>`).join('')}
  </table>
  <p><button class="lb-btn lb-btn-primary lb-btn-icon" onclick="testFrei()"><i class="pi pi-volume-up"></i> ${T('TEST')}</button></p>
  <h4>${T('DIESELBE_ANSAGE_AUS_LOXONE')}</h4>
  <p style="display:flex;gap:8px;align-items:center"><input type="text" id="tbefehl" readonly onclick="this.select()" style="flex:1;font-family:monospace"> <button class="lb-btn lb-btn-sm lb-btn-icon" onclick="testKopieren()"><i class="pi pi-copy"></i> ${T('KOPIEREN')}</button></p>
  <p class="hinweis">${T('DIESEN_BEFEHL_KANNST_DU_IN_LOXONE')}</p>
  <h3>${T('ZWISCHENSPEICHER')}</h3><p><span id="cinfo">${T('WIRD_ERMITTELT')}</span></p><button class="lb-btn lb-btn-sm lb-btn-icon" onclick="cacheLeeren()"><i class="pi pi-trash"></i> ${T('ZWISCHENSPEICHER_LEEREN')}</button>
  <p class="hinweis">${T('FERTIGE_ANSAGEN_WERDEN_ALS_MP3_AUF')}</p>`;
  testBefehl(); cacheInfo();
}
const testTexte = () => Object.fromEntries([...document.querySelectorAll('.tt')].map(t => [t.dataset.code, t.value.trim()]).filter(x => x[1]));
function testBefehl() {
  const t = testTexte(), c1 = (sprachen()[0] || {}).code, e = encodeURIComponent;
  q('#tbefehl').value = `/plugins/${ORDNER}/?ziel=${e(q('#tz').value)}&pegel=${q('#tp').value}` + Object.entries(t).map(([c, x]) => `&${c === c1 ? 'text' : 'text_' + c}=${e(x)}`).join('');
}
function testKopieren() {
  const i = q('#tbefehl'); i.focus(); i.select();  // navigator.clipboard gibt es nur mit https
  document.execCommand('copy') ? info(T('BEFEHL_KOPIERT')) : info(T('KOPIEREN_GING_NICHT_DER_BEFEHL_IST'), true);
}
async function testFrei() {
  const t = testTexte(), c1 = (sprachen()[0] || {}).code, f = q('.tt');
  if (!t[c1]) { if (f) { f.classList.add('pflichtfehlt'); f.focus(); } info(f ? `${T('ES_FEHLT_DER_TEXT_IN_PFLICHTFELD', sprachen()[0].name)}` : T('BITTE_ZUERST_EINE_SPRACHE_ANLEGEN'), true); return; }
  if (!q('#tz').value) { info(T('KEIN_GERAET_ZUM_TESTEN_VORHANDEN'), true); return; }
  const r = await api('test', {ziel: q('#tz').value, texte: t, pegel: q('#tp').value});
  r.ok ? info(`${T('ANSAGE_LAEUFT_AUF', zielName(q('#tz').value))}`) : info(`${T('FEHLER', fx(r.fehler))}`, true);
}
async function cacheInfo() {
  const r = await api('cache_info'), n = r.anzahl || 0;
  if (q('#cinfo')) q('#cinfo').textContent = n ? `${T('GESPEICHERTE_ANSAGEN_MB', n, (r.bytes / 1e6).toLocaleString(LANG, {maximumFractionDigits: 1}))}` : T('KEINE_ANSAGEN_GESPEICHERT');
}
async function cacheLeeren() {
  if (!confirm(T('ALLE_GESPEICHERTEN_ANSAGEN_LOESCHE'))) return;
  const r = await api('cache_leeren'); info(`${T('GELOESCHTE_DATEIEN', r.geloescht)}`); cacheInfo();
}

// ---------------------------------------------------------------- Vorschlaege (Uebersetzungen per KI) und Vorlagen
// VS = {art:'r'|'m', code, alle, posten:[{id,quelle,von}], ergebnis:{id:text}}
let VS = null;
const vsName = x => { const land = (/_([A-Z]{2})/.exec(x.stimme || '') || [])[1]; return dn('language', x.code) + (land ? ' (' + dn('region', land) + ')' : ''); };
// Quelltext: erste Sprache, sonst die naechste, in der es den Text gibt
function vsQuelle(texte, ziel) {
  for (const c of [...sprachen().map(x => x.code), 'de', 'en', ...Object.keys(texte)]) if (c !== ziel && (texte[c] || '').trim()) return {von: c, quelle: texte[c].trim()};
  return null;
}
function vsPosten(art, code, alle) {
  const p = [], dazu = (id, texte) => { if (!alle && (texte[code] || '').trim()) return; const s = vsQuelle(texte, code); if (s) p.push({id, ...s}); };
  if (art === 'r') Object.entries(C.raeume || {}).forEach(([k, r]) => dazu('raum:' + k, r));
  else Object.entries(C.meldungen || {}).forEach(([k, m]) => FELDER.forEach(([f]) => dazu(`meldung:${k}:${f}`, Object.fromEntries(Object.entries(m.texte || {}).map(([c, t]) => [c, (t || {})[f] || ''])))));
  return p;
}
function vsOeffnen(art) {
  const sp = sprachen();
  if (sp.length < 2) { info(T('VORSCHLAEGE_UEBERSETZEN_DEINE_TEXT'), true); return; }
  const akt = art === 'r' ? RSPRACHE : MSPRACHE, fehlen = x => vsPosten(art, x.code, false).length;
  const z = (akt !== sp[0].code && sp.find(x => x.code === akt)) || sp.find(fehlen) || sp[1];
  VS = {art, code: z.code, alle: !fehlen(z), posten: [], ergebnis: null};
  vsZeigen();
}
function vsZu() { VS = null; if (q('#vorschlag')) q('#vorschlag').innerHTML = ''; }
function vsAnleitung(posten) {
  const x = sprachen().find(s => s.code === VS.code), en = (() => { try { return new Intl.DisplayNames(['en'], {type: 'language'}).of(VS.code); } catch (e) { return VS.code; } })();
  const land = (/_([A-Z]{2})/.exec(x.stimme || '') || [])[1];
  return `You translate short texts for spoken smart home announcements.

Target language: ${en}${land ? ' as spoken in ' + land : ''}

Rules:
- Translate every value under "texte" so that it sounds natural when spoken, not word for word.
- Keep the placeholder {raum} unchanged. It is replaced later by a room text that already contains the preposition, e.g. "in the kitchen". The sentence must be grammatically correct with it.
- Entries starting with "raum:" are such room texts. Translate them including the preposition.
- Do not change the keys and do not leave out any entry.
- Answer only with the JSON in the same structure, without any explanation.

${JSON.stringify({sprache: VS.code, texte: Object.fromEntries(posten.map(p => [p.id, p.quelle]))}, null, 1)}
`;
}
function vsZeigen() {
  const sp = sprachen(), x = sp.find(s => s.code === VS.code);
  VS.posten = vsPosten(VS.art, VS.code, VS.alle);
  const n = VS.posten.length, aus = n ? '' : 'disabled';
  q('#vorschlag').innerHTML = `<div class="karte"><p style="margin-top:0">${T('UEBERSETZUNGEN_VORSCHLAGEN_LASSEN')}</p>
  <p style="display:flex;gap:8px 16px;align-items:center;flex-wrap:wrap"><span>${T('SPRACHE')}</span> <select style="width:16em" onchange="VS.code=this.value;vsZeigen()">${sp.map(s => `<option value="${esc(s.code)}" ${s.code === VS.code ? 'selected' : ''}>${esc(vsName(s))}</option>`).join('')}</select>
  <label style="display:inline-flex;gap:6px;align-items:center"><input type="checkbox" ${VS.alle ? 'checked' : ''} onchange="VS.alle=this.checked;vsZeigen()"> ${T('AUCH_VORHANDENE_TEXTE_NEU_VORSCHLA')}</label>
  <span class="hinweis">${n ? `${T('ZU_UEBERSETZENDE_TEXTE', n)}` : `${T('IN_FEHLT_NICHTS', esc(x.name))}`}</span></p>
  <table><tr><th>${KI.anbieter === 'pollinations' ? T('WEG_1_KOSTENLOSE_ONLINE_KI') : T('WEG_1_EIGENE', esc(kiName()))}</th><th>${T('WEG_2_DEINE_EIGENE_KI_CHATGPT_CLAU')}</th></tr><tr>
  <td style="width:40%;vertical-align:top"><p><button class="lb-btn lb-btn-sm lb-btn-primary lb-btn-icon" id="vsOnline" ${aus} onclick="vsOnline()"><i class="pi pi-bolt"></i> ${T('VORSCHLAEGE_ERZEUGEN')}</button> <span id="vsStand" class="hinweis"></span></p>
    <p class="hinweis">${KI.anbieter === 'pollinations' ? T('OHNE_KONTO_DABEI_GEHEN_DIE_TEXTE_A') : T('KI_EIGENE_HINWEIS', esc(kiName()))} <a href="?tab=einstellungen">${T('TAB_EINSTELLUNGEN')}</a></p></td>
  <td style="vertical-align:top"><p><b>1.</b> <button class="lb-btn lb-btn-sm lb-btn-icon" ${aus} onclick="vsKopieren()"><i class="pi pi-copy"></i> ${T('ANLEITUNG_KOPIEREN')}</button> <button class="lb-btn lb-btn-sm lb-btn-icon" ${aus} onclick="vsDatei()"><i class="pi pi-download"></i> ${T('ALS_DATEI')}</button> <span class="hinweis">${T('UND_DER_KI_GEBEN')}</span></p>
    <p style="margin-bottom:4px">${T('2_ANTWORT_DER_KI_HIER_EINFUEGEN')} <label class="lb-btn lb-btn-sm lb-btn-icon" style="cursor:pointer"><i class="pi pi-upload"></i> ${T('DATEI_WAEHLEN')}<input type="file" accept=".json,.txt" style="display:none" onchange="vsHochladen(this)"></label></p>
    <textarea id="vsAntwort" rows="3" ${aus}></textarea>
    <p><button class="lb-btn lb-btn-sm lb-btn-icon" ${aus} onclick="vsEinlesen(q('#vsAntwort').value)"><i class="pi pi-check"></i> ${T('EINLESEN')}</button></p></td></tr></table>
  <div id="vsErgebnis"></div>
  <p><button class="lb-btn lb-btn-sm" onclick="vsZu()">${T('SCHLIESSEN')}</button></p></div>`;
}
async function vsKopieren() {
  const t = vsAnleitung(VS.posten);
  try { await navigator.clipboard.writeText(t); }
  catch (e) { const a = document.body.appendChild(Object.assign(document.createElement('textarea'), {value: t})); a.select(); document.execCommand('copy'); a.remove(); }
  info(T('ANLEITUNG_KOPIERT_FUEGE_SIE_BEI_DE'));
}
function vsDatei() {
  const a = Object.assign(document.createElement('a'), {href: URL.createObjectURL(new Blob([vsAnleitung(VS.posten)], {type: 'text/plain'})), download: `letstalk-translation-${VS.code}.txt`});
  a.click(); URL.revokeObjectURL(a.href);
}
async function vsHochladen(el) { if (el.files[0]) vsEinlesen(await el.files[0].text()); el.value = ''; }
// Antwort der KI lesen, auch mit Erklaerung oder Code-Block drumherum -> {sprache, texte} oder null
function vsLesen(t) {
  const a = t.indexOf('{'), b = t.lastIndexOf('}');
  if (a < 0 || b <= a) return null;
  try { const j = JSON.parse(t.slice(a, b + 1)); return j && typeof j === 'object' ? (j.texte && typeof j.texte === 'object' ? j : {texte: j}) : null; } catch (e) { return null; }
}
function vsEinlesen(t) {
  const j = vsLesen(t);
  if (!j) { info(T('DARIN_STECKT_KEINE_LESBARE_ANTWORT'), true); return; }
  if (j.sprache && j.sprache !== VS.code) {
    if (!sprachen().some(x => x.code === j.sprache)) { info(`${T('DIE_ANTWORT_IST_FUER_DIE_SPRACHE_D', j.sprache)}`, true); return; }
    VS.code = j.sprache; VS.alle = true; vsZeigen();
  }
  VS.ergebnis = j.texte; vsErgebnis();
}
async function vsOnline() {
  const ich = VS, b = q('#vsOnline'), stand = t => { if (q('#vsStand')) q('#vsStand').textContent = t; };
  b.disabled = true; VS.ergebnis = {};
  const teile = []; for (let i = 0; i < VS.posten.length; i += 30) teile.push(VS.posten.slice(i, i + 30));
  for (let i = 0; i < teile.length; i++) {
    let j = null, warum = '';
    const frei = KI.anbieter === 'pollinations';
    for (let v = 0; v < (frei ? 3 : 2) && !j; v++) {
      stand(`${T('UEBERSETZE_VON', i + 1, teile.length)}`);
      if (v) await new Promise(f => setTimeout(f, frei ? 16000 : 2000));  // der Dienst erlaubt ohne Konto etwa eine Anfrage je 15 s
      let r = {}; try { r = await api('ki_vorschlag', {text: vsAnleitung(teile[i])}); } catch (e) {}
      if (VS !== ich) return;
      if (r.ok) j = vsLesen(r.antwort || ''); else warum = fx(r.fehler);
    }
    if (!j) { stand(''); b.disabled = false; info(frei ? T('DER_KOSTENLOSE_DIENST_ANTWORTET_GE') : T('FEHLER', warum), true); if (!Object.keys(VS.ergebnis).length) return; break; }
    Object.assign(VS.ergebnis, j.texte);
  }
  stand(''); b.disabled = false; vsErgebnis();
}
function vsErgebnis() {
  const l = VS.liste = VS.posten.map(p => ({...p, neu: VS.ergebnis[p.id]})).filter(p => typeof p.neu === 'string' && p.neu.trim());
  if (!l.length) { info(T('DIE_ANTWORT_ENTHAELT_KEINE_PASSEND'), true); return; }
  const fehlt = VS.posten.length - l.length;
  q('#vsErgebnis').innerHTML = `<p>${T('VORSCHLAEGE', l.length)} <span class="hinweis">${T('BITTE_PRUEFEN_DU_KANNST_JEDEN_TEXT')}${fehlt ? ` ${T('TEXTE_OHNE_ANTWORT', fehlt)}` : ''}</span></p>
  <table><tr><th></th><th>${VS.art === 'r' ? T('RAUM') : T('MELDUNG')}</th><th>${T('VORLAGE_2')}</th><th style="width:48%">${T('VORSCHLAG')}</th></tr>
  ${l.map((p, i) => { const [, k, f] = p.id.split(':'), lueke = p.quelle.includes('{raum}') && !p.neu.includes('{raum}'), titel = (FELDER.find(x => x[0] === f) || [])[1];
    return `<tr><td><input type="checkbox" id="vs${i}" ${lueke ? '' : 'checked'}></td><td style="white-space:nowrap">${esc(k)}${titel && f !== 'text' ? `<br><span class="hinweis">${esc(titel)}</span>` : ''}</td><td class="hinweis">${esc(p.quelle)}</td>
    <td>${VS.art === 'r' ? `<input type="text" id="vst${i}" value="${esc(p.neu.trim())}">` : `<textarea rows="2" id="vst${i}">${esc(p.neu.trim())}</textarea>`}${lueke ? ('<span style="color:#dc2626;font-size:.8rem">' + T('DER_PLATZHALTER_FEHLT') + '</span>') : ''}</td></tr>`; }).join('')}</table>
  <p><button class="lb-btn lb-btn-sm lb-btn-primary lb-btn-icon" onclick="vsUebernehmen()"><i class="pi pi-check"></i> ${T('AUSGEWAEHLTE_UEBERNEHMEN')}</button> <span class="hinweis">${T('GESPEICHERT_WIRD_ERST_MIT_SPEICHER')}</span></p>`;
  q('#vsErgebnis').scrollIntoView({block: 'nearest'});
}
function vsUebernehmen() {
  let n = 0; const art = VS.art, code = VS.code;
  VS.liste.forEach((p, i) => {
    const [, k, f] = p.id.split(':'), t = q('#vst' + i).value.trim();
    if (!q('#vs' + i).checked || !t) return;
    if (art === 'r') { if (!C.raeume[k]) return; C.raeume[k][code] = t; }
    else { if (!C.meldungen[k]) return; mSetze(k, code, f, t); }
    n++;
  });
  VS = null;
  if (art === 'r') { RSPRACHE = code; raeume(); } else { MSPRACHE = code; meldungen(); }
  info(`${T('UEBERNOMMENE_TEXTE_BITTE_NOCH_SPEI', n)}`);
}
// Fertige Meldungen aus vorlagen.js
function vlOeffnen() {
  VS = null;
  const sp = sprachen(), erste = (sp[0] || {}).code || 'de', l = VORLAGEN.filter(v => !(C.meldungen || {})[v[0]]);
  const text = v => v[3][erste] || v[3].en;
  q('#vorschlag').innerHTML = `<div class="karte"><p style="margin-top:0">${T('MELDUNGEN_AUS_VORLAGE')}</p>${l.length ? `<table><tr><th></th><th>${T('MELDUNG')}</th><th>${T('SCHLUESSEL')}</th><th>${T('TEXT')}</th></tr>
  ${l.map(v => `<tr><td><input type="checkbox" class="vl" value="${v[0]}" id="vl_${v[0]}"></td><td style="white-space:nowrap"><label for="vl_${v[0]}">${T('VL_' + v[0].toUpperCase())}</label></td><td><code>${v[0]}</code></td><td class="hinweis">${esc(text(v).text)}</td></tr>`).join('')}</table>
  ${WIZ ? '' : `<button class="lb-btn lb-btn-sm lb-btn-primary lb-btn-icon" onclick="vlUebernehmen()"><i class="pi pi-check"></i> ${T('AUSGEWAEHLTE_UEBERNEHMEN')}</button>`}` : ('<p>' + T('DU_HAST_SCHON_ALLE_VORLAGEN_UEBERN') + '</p>')}
  ${WIZ ? '' : `<button class="lb-btn lb-btn-sm" onclick="vsZu()">${T('SCHLIESSEN')}</button>
  <p class="hinweis">${T('ALLES_LAESST_SICH_DANACH_ANPASSEN')}${['de', 'en', 'es', 'nl', 'cs'].includes(erste) ? '' : ` ${T('DIE_VORLAGEN_GIBT_ES_NICHT_IN_NACH', esc(sp[0].name))}`}</p>`}</div>`;
}
function vlNehmen() {
  const w = [...document.querySelectorAll('.vl:checked')].map(x => x.value), codes = sprachen().map(x => x.code);
  if (!w.length) return 0;
  if (Array.isArray(C.meldungen) || !C.meldungen) C.meldungen = {};
  VORLAGEN.filter(v => w.includes(v[0])).forEach(v => {
    const t = {}; codes.forEach(c => { if (v[3][c]) t[c] = {...v[3][c]}; });
    if (!codes.some(c => v[3][c])) t.en = {...v[3].en};  // Quelle fuer die Uebersetzung
    C.meldungen[v[0]] = {name: T('VL_' + v[0].toUpperCase()), ziel: Object.keys(C.gruppen || {})[0] || geraeteKeys()[0] || '', pegel: v[2], texte: t};
  });
  return w.length;
}
function vlUebernehmen() {
  const n = vlNehmen();
  if (!n) { info(T('WAEHLE_MINDESTENS_EINE_MELDUNG_AUS'), true); return; }
  meldungen(); info(`${T('MELDUNGEN_UEBERNOMMEN_BITTE_ZIEL_P', n)}`);
}

// ---------------------------------------------------------------- Log
let VERLAUF = [], LOGTEXT = '', LOGUHR = null;
const LSTATUS = {ok: ['pi-check-circle', 'var(--lb-primary)', T('GESPROCHEN')], teil: ['pi-exclamation-triangle', '#d97706', T('MIT_PROBLEMEN')], fehler: ['pi-times-circle', '#dc2626', T('NICHT_GESPROCHEN')], laeuft: ['pi-spin pi-spinner', 'var(--lb-text-muted)', T('LAEUFT')], zusammen: ['pi-link', 'var(--lb-text-muted)', T('IN_ANDERER_ANSAGE_ENTHALTEN')], abbruch: ['pi-times-circle', '#dc2626', T('ABGEBROCHEN')], unterdrueckt: ['pi-ban', 'var(--lb-text-muted)', T('LS_UNTERDRUECKT')], spaeter: ['pi-clock', 'var(--lb-text-muted)', T('LS_SPAETER')]};
async function log() {
  clearTimeout(LOGUHR);
  const r = await api('log');
  VERLAUF = r.verlauf || []; LOGTEXT = r.log || '';
  // Beim Tippen im Filter nicht neu zeichnen
  if (!document.activeElement || !document.activeElement.classList.contains('thf')) logZeigen();
  if (VERLAUF.some(v => v.status === 'laeuft')) LOGUHR = setTimeout(log, 3000);
}
// Gerät statt IP anzeigen
const ipName = t => Object.entries(C.geraete || {}).reduce((x, [k, g]) => x.split(g.ip + ':').join(zielName(k) + ':'), String(t));
const LOGSTUFEN = {normal: [T('NORMAL'), T('NUR_FEHLER')], detailliert: [T('DETAILLIERT'), T('FEHLER_UND_WICHTIGE_MELDUNGEN')], debug: ['Debug', T('JEDER_SCHRITT_UND_JEDE_ANFRAGE_FUE')]};
let ALLE = false;
const FE = String.fromCharCode(70) + 'ehler';  // so steht die Stufe in der Protokolldatei
// Protokollzeile "Zeit <Tab> Art <Tab> Vorgang <Tab> Text", ältere Zeilen ohne Tab
function logZeilen() {
  const z = [];
  LOGTEXT.split('\n').forEach(l => {
    const t = l.split('\t'), alt = /^(\d{4}-\d\d-\d\d \d\d:\d\d:\d\d) (.*)$/.exec(l);
    if (t.length >= 4) z.push({zeit: t[0], art: t[1], nr: t[2], text: t.slice(3).join(' ').replace(/ ⏎ /g, '\n')});
    else if (alt) z.push({zeit: alt[1], art: /fehler|fehlgeschlagen|ungueltig|unbekannt/i.test(alt[2]) ? FE : 'Info', nr: '', text: alt[2]});
    else if (l.trim() && z.length) z[z.length - 1].text += '\n' + l;
  });
  return z.reverse();
}
const logZeit = d => (d.toDateString() === new Date().toDateString() ? T('HEUTE') : d.toLocaleDateString(LANG, {day: '2-digit', month: '2-digit'})) + ' ' + d.toLocaleTimeString(LANG);
const logDaten = o => Object.entries(o).map(([k, x]) => `data-${k}="${esc(String(x).toLowerCase())}"`).join(' ');
function logZeigen() {
  const P = logZeilen(), viele = VERLAUF.length >= 10, vieleP = P.length >= 10, stufe = LOGSTUFEN[C.log_stufe] ? C.log_stufe : 'normal';
  const kopf = (tab, an, t, f) => `<th style="white-space:nowrap">${t}${an ? lupe(tab, f) : ''}</th>`;
  const rollen = q('#protokoll') ? q('#protokoll').scrollTop : 0;
  let h = `<h3>${T('LETZTE_ANSAGEN')} <a href="#" class="lb-btn lb-btn-sm lb-btn-icon" onclick="log();return false"><i class="pi pi-refresh"></i> ${T('AKTUALISIEREN')}</a></h3>
  <table><tr>${[[T('ZEIT'), 'z'], [T('AUSLOESER'), 'q'], [T('ANSAGE'), 'a'], [T('GERAETE'), 'g'], [T('ERGEBNIS'), 'e']].map(x => kopf('l', viele, ...x)).join('')}</tr>`;
  VERLAUF.forEach(v => {
    const zeit = logZeit(new Date(v.zeit * 1000));
    const [icon, farbe, titel] = LSTATUS[v.status] || LSTATUS.abbruch, ger = (v.ziele || []).map(zielName).join(', '), fehler = (v.fehler || []).map(fx).map(ipName).join(' · ');
    const was = v.meldung ? v.meldung + (v.raum ? ' (' + v.raum + ')' : '') : '';
    h += `<tr class="lz" ${logDaten({z: zeit, q: v.quelle || '', a: was + ' ' + (v.text || ''), g: ger, e: titel + ' ' + fehler})}><td style="white-space:nowrap">${esc(zeit)}</td><td style="white-space:nowrap">${esc(v.quelle || '')}</td>
    <td>${was ? `<b>${esc(was)}</b><br>` : ''}<span class="hinweis">${esc(fx(v.text || ''))}</span></td><td>${esc(ger)}</td>
    <td><i class="pi ${icon}" style="color:${farbe}"></i> ${esc(titel)}${fehler ? `<br><span class="hinweis">${esc(fehler)}</span>` : ''}</td></tr>`;
  });
  if (!VERLAUF.length) h += ('<tr>' + '<td colspan="5">' + T('NOCH_KEINE_ANSAGEN_AUFGEZEICHNET') + '</td>' + '</tr>');
  h += `</table><p style="display:flex;gap:8px">${VERLAUF.length > 10 ? `<button class="lb-btn lb-btn-sm" onclick="ALLE=!ALLE;logZeigen()">${ALLE ? T('NUR_DIE_LETZTEN_10') : `${T('ALLE_ANZEIGEN', VERLAUF.length)}`}</button>` : ''}
  ${VERLAUF.length ? `<button class="lb-btn lb-btn-sm lb-btn-icon" onclick="logLoeschen('verlauf')"><i class="pi pi-trash"></i> ${T('VERLAUF_LOESCHEN')}</button>` : ''}</p>
  <p class="hinweis">${T('HIER_STEHT_JEDER_AUFRUF_AUCH_WENN')}</p>
  <h3>${T('TECHNISCHES_PROTOKOLL')}</h3>
  <p style="display:flex;gap:8px;align-items:center;flex-wrap:wrap"><span>${T('PROTOKOLLSTUFE')}</span> <select style="width:9em" onchange="logStufe(this.value)">${Object.entries(LOGSTUFEN).map(([k, x]) => `<option value="${k}" ${k === stufe ? 'selected' : ''}>${x[0]}</option>`).join('')}</select> <span class="hinweis">${LOGSTUFEN[stufe][1]}</span>
  <span style="margin-left:auto"></span><button class="lb-btn lb-btn-sm lb-btn-icon" onclick="logLaden()"><i class="pi pi-download"></i> ${T('HERUNTERLADEN')}</button>
  <button class="lb-btn lb-btn-sm lb-btn-danger lb-btn-icon" onclick="logLoeschen('protokoll')"><i class="pi pi-trash"></i> ${T('PROTOKOLL_LOESCHEN')}</button></p>
  <div id="protokoll" style="max-height:60vh;overflow:auto"><table><tr>${[[T('ZEIT'), 'z'], [T('STUFE'), 's'], [T('VORGANG'), 'n'], [T('MELDUNG'), 't']].map(x => kopf('t', vieleP, ...x)).join('')}</tr>
  ${P.map(x => { const zeit = logZeit(new Date(x.zeit.replace(' ', 'T'))), farbe = {[FE]: '#dc2626', Error: '#dc2626', Debug: 'var(--lb-text-muted)'}[x.art]; return `<tr class="lt" ${logDaten({z: zeit, s: x.art, n: x.nr, t: x.text + ' ' + ipNamen(x.text)})}><td style="white-space:nowrap">${esc(zeit)}</td><td style="${farbe ? 'color:' + farbe : ''}">${x.art === FE || x.art === 'Error' ? T('FEHLER_2') : esc(x.art)}</td><td>${esc(x.nr)}</td><td style="white-space:pre-wrap;overflow-wrap:anywhere">${esc(ipNamen(x.text))}</td></tr>`; }).join('')}
  ${P.length ? '' : `<tr><td colspan="4">${stufe === 'normal' ? T('KEINE_FEHLER_AUFGEZEICHNET') : T('NOCH_KEINE_EINTRAEGE')}</td></tr>`}</table></div>
  <p class="hinweis">${T('NEUESTE_EINTRAEGE_STEHEN_OBEN_EINT')}</p>`;
  q('#inhalt').innerHTML = h;
  q('#protokoll').scrollTop = rollen;
  logFiltern();
}
// "192.168.1.5: ..." -> "Gerätename (192.168.1.5): ..."
const ipNamen = t => Object.entries(C.geraete || {}).reduce((x, [k, g]) => g.ip && x.startsWith(g.ip + ':') ? zielName(k) + ' (' + g.ip + ')' + x.slice(g.ip.length) : x, String(t));
function logFiltern() {
  const passt = (tr, G) => Object.entries(G).filter(([f]) => f !== '_offen').every(([f, w]) => !(w || '').trim() || (tr.dataset[f] || '').includes(w.trim().toLowerCase()));
  const gefiltert = Object.entries(F.l).some(([f, w]) => f !== '_offen' && (w || '').trim());
  document.querySelectorAll('#inhalt tr.lz').forEach((tr, i) => tr.style.display = passt(tr, F.l) && (ALLE || gefiltert || i < 10) ? '' : 'none');
  document.querySelectorAll('#inhalt tr.lt').forEach(tr => tr.style.display = passt(tr, F.t) ? '' : 'none');
}
async function logStufe(s) {
  C.log_stufe = s;
  if (await speichern()) info(`${T('PROTOKOLLSTUFE_SIE_GILT_AB_DER_NAE', LOGSTUFEN[s][0])}`);
  logZeigen();
}
async function logLoeschen(was) {
  if (!confirm(was === 'verlauf' ? T('DIE_LISTE_DER_LETZTEN_ANSAGEN_LOES') : T('DAS_TECHNISCHE_PROTOKOLL_LOESCHEN'))) return;
  const r = await api('log_loeschen', {was});
  r.ok ? info(was === 'verlauf' ? T('VERLAUF_GELOESCHT') : T('PROTOKOLL_GELOESCHT')) : info(`${T('FEHLER', fx(r.fehler))}`, true);
  log();
}
function logLaden() {
  const a = Object.assign(document.createElement('a'), {href: URL.createObjectURL(new Blob([LOGTEXT], {type: 'text/plain'})), download: 'letstalk.log'});
  a.click(); URL.revokeObjectURL(a.href);
}

// ---------------------------------------------------------------- Einstellungen
const KIANB = {pollinations: () => T('KI_FREI'), openai: () => 'OpenAI (ChatGPT)', gemini: () => 'Google Gemini', anthropic: () => 'Anthropic (Claude)', eigene: () => T('KI_ANDERE')};
const KIMODELL = {openai: 'gpt-5-mini', gemini: 'gemini-flash-latest', anthropic: 'claude-haiku-5-5', eigene: 'llama3.2'};
const KISEITE = {openai: 'https://platform.openai.com/api-keys', gemini: 'https://aistudio.google.com/apikey', anthropic: 'https://console.anthropic.com/settings/keys'};
const kiName = () => (KIANB[KI.anbieter] || KIANB.pollinations)();
let EINFO = {miniserver: [], pakete: []};
async function einstellungen() {
  EINFO = await api('zugriff_info').catch(() => EINFO);
  einstZeigen();
}
function einstZeigen() {
  const z = C.zugriff || 'miniserver', ms = (EINFO.miniserver || []).map(m => `${m.name} (${m.ip})`).join(', ') || '–';
  const radio = (wert, titel, text) => `<label style="display:flex;gap:10px;margin:8px 0;align-items:flex-start"><input type="radio" name="zugriff" value="${wert}" ${z === wert ? 'checked' : ''} onchange="zugriffWahl(this.value)" style="margin-top:4px"><span><b>${titel}</b><br><span class="hinweis">${text}</span></span></label>`;
  const opt = (w, t, akt) => `<option value="${esc(w)}" ${w === akt ? 'selected' : ''}>${esc(t)}</option>`;
  const ui = C.ui_sprache || '', zeile = (t, f) => `<div style="display:grid;grid-template-columns:11em minmax(0,30em);gap:8px;align-items:center;margin:8px 0"><span>${t}</span><span>${f}</span></div>`;
  q('#inhalt').innerHTML = `<h3>${T('ZUGRIFF_TITEL')}</h3><p>${T('ZUGRIFF_FRAGE')}</p>
  ${radio('miniserver', T('ZUGRIFF_MS'), T('ZUGRIFF_MS_T', esc(ms)))}
  ${radio('liste', T('ZUGRIFF_LISTE'), T('ZUGRIFF_LISTE_T'))}
  ${z === 'liste' ? `<textarea rows="4" style="max-width:30em;margin-left:28px" placeholder="192.168.1.20" onchange="C.zugriff_liste=this.value.split(/[\s,;]+/).filter(Boolean)">${esc((C.zugriff_liste || []).join(String.fromCharCode(10)))}</textarea>` : ''}
  ${radio('netz', T('ZUGRIFF_NETZ'), T('ZUGRIFF_NETZ_T'))}
  ${z === 'netz' ? `<div class="lb-callout lb-callout-warning" style="max-width:60em">${T('ZUGRIFF_WARNUNG')}</div>` : ''}
  ${btnSpeichern}<p class="hinweis">${T('ZUGRIFF_HINWEIS')}</p>

  <h3>${T('SPRACHE')}</h3>
  ${zeile(T('UI_SPRACHE'), `<select onchange="C.ui_sprache=this.value">${opt('', T('UI_WIE_LOXBERRY'), ui)}${['de', 'en', 'es', 'nl', 'cs'].map(c => opt(c, new Intl.DisplayNames([c], {type: 'language'}).of(c), ui)).join('')}${(EINFO.pakete || []).map(p => opt(p.id, p.name, ui)).join('')}</select>`)}
  ${zeile(T('LOG_SPRACHE'), `<select onchange="C.log_sprache=this.value">${opt('de', 'Deutsch', logSprache())}${opt('en', 'English', logSprache())}</select>`)}
  <p><button class="lb-btn lb-btn-primary lb-btn-icon" onclick="spracheSpeichern()"><i class="pi pi-check"></i> ${T('SPEICHERN')}</button></p>
  <h4>${T('PAKET_TITEL')}</h4><p>${T('PAKET_TEXT')}</p>
  <p style="display:flex;gap:8px;flex-wrap:wrap"><button class="lb-btn lb-btn-sm lb-btn-icon" onclick="paketVorlage()"><i class="pi pi-download"></i> ${T('PAKET_VORLAGE')}</button>
  <label class="lb-btn lb-btn-sm lb-btn-icon" style="cursor:pointer"><i class="pi pi-upload"></i> ${T('PAKET_EINLESEN')}<input type="file" accept=".csv,.txt" style="display:none" onchange="paketLesen(this)"></label></p>
  ${(EINFO.pakete || []).length ? `<table><tr><th>${T('SPRACHE')}</th><th>${T('PAKET_TEXTE')}</th><th></th></tr>${EINFO.pakete.map(p => `<tr><td>${esc(p.name)}</td><td>${p.anzahl}</td><td style="text-align:right;white-space:nowrap"><button class="lb-btn lb-btn-sm lb-btn-icon" onclick="paketVorlage('${esc(p.id)}')"><i class="pi pi-download"></i> ${T('PAKET_BEARBEITEN')}</button> ${DEL(T('PAKET_LOESCHEN'), `paketLoeschen('${esc(p.id)}')`)}</td></tr>`).join('')}</table>` : ''}

  <h3>${T('SICHERUNG_TITEL')}</h3><p>${T('SICHERUNG_TEXT')}</p>
  <p style="display:flex;gap:8px;flex-wrap:wrap"><button class="lb-btn lb-btn-icon" onclick="sicherungLaden()"><i class="pi pi-download"></i> ${T('SICHERUNG_SICHERN')}</button>
  <label class="lb-btn lb-btn-icon" style="cursor:pointer"><i class="pi pi-upload"></i> ${T('SICHERUNG_EINSPIELEN')}<input type="file" accept=".json" style="display:none" onchange="sicherungEinspielen(this)"></label></p>

  <h3>${T('KI_TITEL')}</h3><p>${T('KI_TEXT')}</p><div id="kiform"></div>

  <h3>${T('INFO_TITEL')}</h3><p>${T('INFO_TEXT')}</p><p class="hinweis">${T('EXPERIMENTELL_HINWEIS')}<br>${T('INFO_MARKEN')}</p>`;
  kiZeigen();
}
const logSprache = () => C.log_sprache || (LANG === 'de' ? 'de' : 'en');
function zugriffWahl(w) {
  if (w === 'netz' && !confirm(T('ZUGRIFF_FRAGE_NETZ'))) { einstZeigen(); return; }
  C.zugriff = w; einstZeigen();
}
async function spracheSpeichern() {
  C.log_sprache = logSprache();
  if (await speichern()) location.href = '?tab=einstellungen';
}
// Komplette Konfiguration als Datei sichern und wieder einspielen (auch zum Umzug auf eine andere LoxBerry)
async function sicherungLaden() {
  const r = await api('sicherung_laden');
  if (!r.ok) { info(T('FEHLER', fx(r.fehler)), true); return; }
  const a = Object.assign(document.createElement('a'), {href: URL.createObjectURL(new Blob([JSON.stringify(r.sicherung, null, 1)], {type: 'application/json'})), download: `letstalk-config-${new Date().toISOString().slice(0, 10)}.json`});
  a.click(); URL.revokeObjectURL(a.href);
}
async function sicherungEinspielen(el) {
  const datei = el.files[0]; el.value = '';
  if (!datei) return;
  let d = null; try { d = JSON.parse(await datei.text()); } catch (e) {}
  if (!d || d.format !== 'letstalk-config' || !d.config) { info(T('SICHERUNG_UNGUELTIG'), true); return; }
  const c = d.config, n = x => Object.keys(x || {}).length;
  if (!confirm(T('SICHERUNG_FRAGE', n(c.geraete), n(c.raeume), n(c.meldungen)))) return;
  const r = await api('sicherung_einspielen', {sicherung: d});
  if (!r.ok) { info(T('FEHLER', fx(r.fehler)), true); return; }
  // Stimmen stecken nicht in der Sicherung: fehlende gleich laden
  const da = ((await api('stimmen_installiert').catch(() => ({}))).stimmen || []), hat = Array.isArray(da) ? da.map(x => x.name) : [];
  const fehlen = [...new Set((c.sprachen || []).map(x => String(x.stimme || '').split('#')[0]).filter(n => n && !hat.includes(n)))], nicht = [];
  for (let i = 0; i < fehlen.length; i++) {
    q('#inhalt').innerHTML = `<div class="karte"><i class="pi pi-spin pi-spinner"></i> ${T('STIMME_WIRD_GELADEN', esc(fehlen[i]), i + 1, fehlen.length)}</div>`;
    const l = await api('stimme_laden', {name: fehlen[i]}).catch(() => ({ok: false}));
    if (!l.ok) nicht.push(fehlen[i]);
  }
  alert(T('SICHERUNG_FERTIG') + (nicht.length ? String.fromCharCode(10, 10) + T('STIMME_NICHT_GELADEN', nicht.join(', ')) : '')); location.href = '?tab=geraete';
}
// KI-Zugang. Der gespeicherte Schluessel kommt nie zurueck in den Browser.
function kiZeigen(a = KI.anbieter) {
  const eig = a !== 'pollinations', gleich = a === KI.anbieter;
  const zeile = (t, f) => `<div style="display:grid;grid-template-columns:11em minmax(0,30em);gap:8px;align-items:center;margin:8px 0"><span>${t}</span><span>${f}</span></div>`;
  q('#kiform').innerHTML = zeile(T('KI_ANBIETER'), `<select id="kia" onchange="kiZeigen(this.value)">${Object.entries(KIANB).map(([k, f]) => `<option value="${k}" ${k === a ? 'selected' : ''}>${esc(f())}</option>`).join('')}</select>`) +
  (a === 'eigene' ? zeile(T('KI_URL'), `<input type="text" id="kiu" value="${esc(gleich ? KI.url : '')}" placeholder="http://192.168.1.50:11434/v1">`) : '') +
  (eig ? zeile(T('KI_MODELL'), `<input type="text" id="kim" value="${esc(gleich ? KI.modell : '')}" placeholder="${KIMODELL[a]}">`) +
    zeile(T('KI_KEY'), `<input type="password" id="kik" autocomplete="off" placeholder="${gleich && KI.hat_key ? T('KI_KEY_DA') : ''}">`) +
    `<div class="lb-callout lb-callout-warning" style="max-width:60em">${T('KI_WARNUNG')}${KISEITE[a] ? ` <a href="${KISEITE[a]}" target="_blank" rel="noopener noreferrer">${T('KI_KEY_HOLEN')}</a>` : ''}</div>` : '') +
  `<p style="display:flex;gap:8px;align-items:center"><button class="lb-btn lb-btn-primary lb-btn-icon" onclick="kiSpeichern()"><i class="pi pi-check"></i> ${T('SPEICHERN')}</button> <button class="lb-btn lb-btn-icon" onclick="kiTest(this)"><i class="pi pi-bolt"></i> ${T('TEST')}</button> <span id="kistand" class="hinweis"></span></p>`;
}
async function kiSpeichern() {
  const w = id => (q(id) || {}).value || '';
  const r = await api('ki_speichern', {anbieter: w('#kia'), url: w('#kiu'), modell: w('#kim'), key: w('#kik')});
  if (!r.ok) { info(T('FEHLER', fx(r.fehler)), true); return false; }
  KI = r.ki; kiZeigen(); info(T('GESPEICHERT')); return true;
}
async function kiTest(b) {
  if (!await kiSpeichern()) return;
  q('#kistand').textContent = '…';
  const r = await api('ki_vorschlag', {text: 'Answer only with the word OK.'}).catch(() => ({ok: false, fehler: 'Der Dienst antwortet nicht'}));
  if (q('#kistand')) q('#kistand').textContent = r.ok ? T('KI_OK') : T('FEHLER', fx(r.fehler));
}
// Eigene Sprachpakete: CSV mit Schluessel, englischem Text und Uebersetzung
async function paketVorlage(id = '') {
  const r = await api('paket_vorlage', {id}), p = r.paket || {}, t = p.texte || {}, z = x => '"' + String(x ?? '').replace(/"/g, '""') + '"';
  const l = [['Key', 'English', 'Translation'], ['_NAME', 'Name of your language, e.g. Français', p.name || ''], ['_CODE', 'Two-letter language code for dates and numbers, e.g. fr', p.code || ''],
    ...Object.entries(r.englisch).map(([k, e]) => [k, e, t[k] || ''])];
  const a = Object.assign(document.createElement('a'), {href: URL.createObjectURL(new Blob(['\ufeff' + l.map(x => x.map(z).join(';')).join('\r\n') + '\r\n'], {type: 'text/csv'})), download: `letstalk-language${p.name ? '-' + schluesselRoh(p.name) : ''}.csv`});
  a.click(); URL.revokeObjectURL(a.href);
}
function csvLesen(t) {
  t = t.replace(/^\ufeff/, '');
  const kopf = t.slice(0, t.search(/[\r\n]|$/)), d = [';', '\t', ','].sort((a, b) => kopf.split(b).length - kopf.split(a).length)[0];
  const zeilen = []; let z = [], f = '', inq = false;
  for (let i = 0; i < t.length; i++) {
    const c = t[i];
    if (inq) { if (c === '"') { if (t[i + 1] === '"') { f += '"'; i++; } else inq = false; } else f += c; }
    else if (c === '"' && f === '') inq = true;
    else if (c === d) { z.push(f); f = ''; }
    else if (c === '\n') { z.push(f.replace(/\r$/, '')); zeilen.push(z); z = []; f = ''; }
    else f += c;
  }
  if (f || z.length) { z.push(f); zeilen.push(z); }
  return zeilen;
}
async function paketLesen(el) {
  const datei = el.files[0]; el.value = '';
  if (!datei) return;
  const roh = await datei.arrayBuffer();
  let t; try { t = new TextDecoder('utf-8', {fatal: true}).decode(roh); } catch (e) { t = new TextDecoder('windows-1252').decode(roh); info(T('PAKET_UTF8'), true); }
  const texte = {}; csvLesen(t).forEach(x => { if (x.length > 2 && (x[2] || '').trim()) texte[x[0].trim()] = x[2].trim(); });
  let name = texte._NAME || ''; const code = (texte._CODE || '').toLowerCase();
  delete texte._NAME; delete texte._CODE; delete texte.Key;
  if (!Object.keys(texte).length) { info(T('PAKET_LEER'), true); return; }
  if (!name) name = prompt(T('PAKET_NAME')) || '';
  if (!name.trim()) return;
  const r = await api('paket_speichern', {name, code, texte});
  if (!r.ok) { info(T('FEHLER', fx(r.fehler)), true); return; }
  EINFO.pakete = r.pakete; C.ui_sprache = r.id; einstZeigen();
  if (r.verworfen.length) alert(T('PAKET_VERWORFEN', r.verworfen.join(', ')));
  info(T('PAKET_FERTIG', name, r.anzahl, r.gesamt));
}
async function paketLoeschen(id) {
  const p = EINFO.pakete.find(x => x.id === id);
  if (!confirm(T('PAKET_LOESCHEN_FRAGE', p ? p.name : id))) return;
  const r = await api('paket_loeschen', {id}); EINFO.pakete = r.pakete || [];
  if (C.ui_sprache === id) { C.ui_sprache = ''; await speichern(); location.href = '?tab=einstellungen'; return; }
  einstZeigen();
}

(async () => {
  const r = await api('config_laden');
  if (!r.ok) { q('#inhalt').textContent = `${T('FEHLER', fx(r.fehler))}`; return; }
  C = r.config; KI = r.ki || KI;
  (C.sprachen || []).forEach(s => { if (s.code) s.name = dn('language', s.code); });
  // Beim ersten Start fuehrt der Assistent durch die Einrichtung
  if (TAB === 'einrichtung' || (TAB === 'einbindung' && !C.eingerichtet && !geraeteKeys().length)) { wizard(0); return; }
  ({einbindung, geraete, gruppen, raeume, meldungen, sprachen: sprachenTab, test, log, einstellungen})[TAB]();
})();
</script>
<?php
LBWeb::lbfooter();
// Plugin-Symbol im Seitentitel und unten anstelle des LoxBerry-Logos (nur auf den Seiten dieses Plugins)
$icon = "/system/images/icons/$ordner/icon_256.png";
$icon .= '?v=' . (int)@filemtime(LBHOMEDIR . "/webfrontend/html$icon");  // neues Symbol trotz Browser-Zwischenspeicher
?>
<script>
(() => {
  const bild = <?= json_encode($icon) ?>, titel = document.querySelector('.lb-header-title'), fuss = document.querySelector('.lb-footer-logo');
  if (titel) { titel.insertAdjacentHTML('afterbegin', `<img src="${bild}" alt="" style="height:40px;width:40px;margin-right:10px;vertical-align:middle">`); }
  if (fuss) { fuss.src = bild; fuss.alt = "Let's talk"; fuss.style.height = '96px'; fuss.style.width = 'auto'; }
})();
</script>
