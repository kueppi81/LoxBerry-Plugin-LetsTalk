#!/usr/bin/env python3
"""Let's talk - MusicCast, Sonos, DLNA TTS - LoxBerry-Plugin
Sprachansagen auf Yamaha MusicCast (und experimentell Sonos und DLNA), lokal mit Piper, ohne Cloud.

Ablauf: Text(e) -> Piper (WAV je Sprache) -> ffmpeg (eine MP3, normalisiert, Cache) ->
Yamaha Extended Control (einschalten, Lautstaerke, Eingang server, Bootzeit) ->
DLNA AVTransport (SetAVTransportURI an alle, Play gleichzeitig, je Geraet verzoegert) ->
Zustand wiederherstellen (Lautstaerke, Eingang, Musik fortsetzen, Standby).

Aufruf:
  ansage.py --meldung <id> [--raum r1,r2] [--ziel ...] [--pegel leise|normal|laut]
  ansage.py --ziel <gruppe|geraet>[,...] --text "..." [--text2 "..."] [--pegel ...] [--lautstaerke N]
  ansage.py --nur-erzeugen ...   (nur MP3 bauen, nichts abspielen)
  ansage.py --nachholen          (zurueckgestellte Meldungen sprechen, wenn der Betriebsmodus beendet ist; laeuft jede Minute)
Version 0.5.0
"""
import argparse, re, fcntl, hashlib, json, os, socket, subprocess, sys, threading, time, traceback, urllib.parse, urllib.request
from xml.sax.saxutils import escape, unescape
import loxone


class _KeineUmleitung(urllib.request.HTTPRedirectHandler):
    """Geraete im Netz duerfen die LoxBerry nicht per Umleitung an eine andere Adresse schicken"""
    def redirect_request(self, *a, **k):
        return None


urllib.request.install_opener(urllib.request.build_opener(_KeineUmleitung))

VERSION = "0.5.0"
LBHOME = os.environ.get("LBHOMEDIR", "REPLACELBHOMEDIR")
ORDNER = os.path.basename(os.path.dirname(os.path.abspath(__file__)))
CFG_DATEI = f"{LBHOME}/config/plugins/{ORDNER}/config.json"
DATEN = f"{LBHOME}/data/plugins/{ORDNER}"
CACHE = f"{LBHOME}/webfrontend/html/plugins/{ORDNER}/cache"
LOG = f"{LBHOME}/log/plugins/{ORDNER}/ansage.log"
PIPER = f"{DATEN}/venv/bin/piper"
STIMMEN = f"{DATEN}/stimmen"
LOCK = f"/tmp/{ORDNER}.lock"

CFG = json.load(open(CFG_DATEI, encoding="utf-8"))
CACHE_MAX = 500  # so viele fertige Ansagen bleiben hoechstens liegen


def web_port():
    """Port der LoxBerry-Weboberflaeche (Standard 80)"""
    try:
        return int(json.load(open(f"{LBHOME}/config/system/general.json", encoding="utf-8"))["Webserver"]["Port"])
    except Exception:
        return 80


def cache_aufraeumen():
    """Die aeltesten Ansagen entfernen, damit viele verschiedene Texte nicht die Karte fuellen"""
    try:
        f = sorted((os.path.join(CACHE, n) for n in os.listdir(CACHE) if n.endswith(".mp3")), key=os.path.getmtime)
        for p in f[:-CACHE_MAX]:
            if time.time() - os.path.getmtime(p) > 3600:
                os.remove(p)
    except OSError:
        pass


# Protokoll: "normal" nur Fehler, "detailliert" auch wichtige Meldungen, "debug" jeder einzelne Schritt
STUFE = {"normal": 1, "detailliert": 2, "debug": 3}.get(str(CFG.get("log_stufe", "normal")), 1)


def _log_sprache():
    w = CFG.get("log_sprache")
    if w in ("de", "en"):
        return w
    try:
        return "de" if json.load(open(f"{LBHOME}/config/system/general.json", encoding="utf-8"))["Base"]["Lang"] == "de" else "en"
    except Exception:
        return "en"


LOG_SPRACHE = _log_sprache()
# Protokolltexte englisch (Seite Einstellungen), Muster -> Ersatz
ENGLISCH = [(re.compile(m), e) for m, e in (
    (r"^Anfrage ", "Request "), (r"^Antwort ", "Response "), (r"^UPnP-Anfrage ", "UPnP request "), (r"^UPnP-Antwort ", "UPnP response "),
    (r": Befehl (\S+) abgelehnt, Code", r": command \1 rejected, code"), (r": Anfrage (\S+) fehlgeschlagen", r": request \1 failed"),
    (r": nicht erreichbar$", ": not reachable"), (r": Abspielen fehlgeschlagen$", ": playback failed"), (r": (\w+) fehlgeschlagen: ", r": \1 failed: "),
    (r"Adresse (\S+) gehoert nicht zum Geraet", r"address \1 does not belong to the device"), (r"^Sprachausgabe fertig nach", "Speech output finished after"),
    (r"^Sprachausgabe ", "Speech output "), (r"^(MP3 \S+) neu erzeugt", r"\1 created"), (r"^(MP3 \S+) aus dem Zwischenspeicher", r"\1 taken from cache"),
    (r"^(\S+) vorher: (.*), Eingang (.*), Lautstärke (.*), Wiedergabe ", r"\1 before: \2, input \3, volume \4, playback "), (r"^(\S+) vorher: (.*), Lautstärke ", r"\1 before: \2, volume "),
    (r": Lautstärke für die Ansage", ": announcement volume"), (r"^Warte (\S+) s auf die Geräte", r"Waiting \1 s for the devices"), (r"^Warte (\S+) s auf weitere Räume", r"Waiting \1 s for more rooms"),
    (r"^Fertig, alter Zustand wiederhergestellt:", "Done, previous state restored:"), (r": Ansage wurde nicht angenommen$", ": announcement was not accepted"),
    (r": Start der Wiedergabe fehlgeschlagen$", ": starting playback failed"), (r"^Wiedergabe gestartet \((.*?)\) auf", r"Playback started (\1) on"),
    (r": vorherige Wiedergabe wird von einer App gesteuert und kann nicht fortgesetzt werden", ": previous playback is controlled by an app and cannot be resumed"),
    (r"^Aufruf von Kommandozeile:", "Call from command line:"), (r"^Aufruf von (\S+):", r"Call from \1:"), (r"^Aufruf ", "Call "), (r"^(Call from .*?:) Meldung ", r"\1 message "),
    (r"^(Call from .*?:) freie Ansage", r"\1 free announcement"), (r"^(Call from .*) Raum (\S+)$", r"\1 room \2"),
    (r"^Keine Sprache eingestellt", "No language configured"), (r"^Kein Gerät für das Ziel „(.*?)“ gefunden", r"No device found for target “\1”"), (r"^Unbekannte Meldung „(.*)“", r"Unknown message “\1”"),
    (r"^Unbekannter Raum „(.*)“", r"Unknown room “\1”"), (r"^Kein Text zum Sprechen", "No text to speak"),
    (r"^Meldung (\S+) für (.*) wird mit einer wartenden Ansage zusammengefasst", r"Message \1 for \2 is merged with a waiting announcement"), (r"^Geräte: (.*) Lautstärke: ", r"Devices: \1 Volume: "))]


def _schreiben(art, *a):
    """Zeile: Zeit <Tab> Art <Tab> Vorgang (Prozessnummer) <Tab> Text"""
    text = " ".join(str(x) for x in a).strip().replace("\t", " ").replace("\n", " ⏎ ")
    if LOG_SPRACHE == "en":
        art = {"Fehler": "Error"}.get(art, art)
        for muster, ersatz in ENGLISCH:
            text = muster.sub(ersatz, text)
    zeile = f"{time.strftime('%Y-%m-%d %H:%M:%S')}\t{art}\t{os.getpid()}\t{text}"
    print(zeile, flush=True)
    try:
        os.makedirs(os.path.dirname(LOG), exist_ok=True)
        if os.path.exists(LOG) and os.path.getsize(LOG) > 1_000_000:
            os.replace(LOG, LOG + ".1")
        with open(LOG, "a", encoding="utf-8") as f:
            f.write(zeile + "\n")
    except OSError:
        pass


def fehler(*a):
    _schreiben("Fehler", *a)


def log(*a):
    if STUFE >= 2:
        _schreiben("Info", *a)


def debug(*a):
    if STUFE >= 3:
        _schreiben("Debug", *a)


VERLAUF = f"{os.path.dirname(LOG)}/verlauf.jsonl"
LAUF = f"{time.time():.3f}-{os.getpid()}"
PROBLEME = []  # Fehler dieser Ansage fuer die Seite Log


def problem(text):
    if text not in PROBLEME:
        PROBLEME.append(text)
        fehler(text)


def verlauf(**felder):
    """Eine Zeile fuer die Seite Log. Spaetere Zeilen mit gleicher id ergaenzen fruehere."""
    try:
        os.makedirs(os.path.dirname(VERLAUF), exist_ok=True)
        if os.path.exists(VERLAUF) and os.path.getsize(VERLAUF) > 500_000:
            os.replace(VERLAUF, VERLAUF + ".1")
        with open(VERLAUF, "a", encoding="utf-8") as f:
            f.write(json.dumps({"id": LAUF, **felder}, ensure_ascii=False) + "\n")
    except OSError:
        pass


def abbruch(text, *details):
    fehler(text, *details)
    verlauf(status="fehler", fehler=[text])
    sys.exit(2)


def yxc(ip, pfad):
    t0 = time.time()
    debug("Anfrage", ip, pfad)
    try:
        r = json.load(urllib.request.urlopen(f"http://{ip}/YamahaExtendedControl/v1{pfad}", timeout=5))
        debug("Antwort", ip, f"{(time.time() - t0) * 1000:.0f} ms", json.dumps(r, ensure_ascii=False)[:600])
        if r.get("response_code") != 0:
            fehler(f"{ip}: Befehl {pfad} abgelehnt, Code {r.get('response_code')}")
        return r
    except Exception as e:
        # je Geraet und Ansage nur der erste Ausfall als Fehler, sonst fuellt ein ausgeschaltetes Geraet das Protokoll
        (debug if f"{ip}: nicht erreichbar" in PROBLEME else fehler)(f"{ip}: Anfrage {pfad} fehlgeschlagen: {e}")
        problem(f"{ip}: nicht erreichbar")
        return {}


def soap(ip, url, dienst, aktion, body):
    """UPnP-Aufruf. Antworttext oder None bei Fehler."""
    env = ('<?xml version="1.0" encoding="utf-8"?><s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/" '
           's:encodingStyle="http://schemas.xmlsoap.org/soap/encoding/"><s:Body>'
           f'<u:{aktion} xmlns:u="urn:schemas-upnp-org:service:{dienst}:1">{body}</u:{aktion}></s:Body></s:Envelope>')
    t0 = time.time()
    debug("UPnP-Anfrage", ip, aktion, body)
    try:
        # nur Adressen auf dem Geraet selbst aufrufen, nicht was ein fremdes Geraet als Adresse angibt
        if urllib.parse.urlsplit(url).hostname != ip:
            raise ValueError(f"Adresse {url} gehoert nicht zum Geraet")
        req = urllib.request.Request(url, data=env.encode(), headers={"Content-Type": 'text/xml; charset="utf-8"',
                                     "SOAPACTION": f'"urn:schemas-upnp-org:service:{dienst}:1#{aktion}"'})
        antwort = urllib.request.urlopen(req, timeout=5).read(200_000).decode("utf-8", "replace")
        debug("UPnP-Antwort", ip, f"{(time.time() - t0) * 1000:.0f} ms", antwort[:600])
        return antwort
    except Exception as e:
        fehler(f"{ip}: {aktion} fehlgeschlagen: {e}")
        return None


def wert(xml, feld):
    """Inhalt eines XML-Feldes aus einer UPnP-Antwort"""
    m = re.search(rf"<(?:\w+:)?{feld}(?:\s[^>]*)?>(.*?)</(?:\w+:)?{feld}>", xml or "", re.S)
    return unescape(m.group(1), {"&quot;": '"', "&apos;": "'"}) if m else ""


class MusicCast:
    """Yamaha MusicCast: Extended Control fuer Einschalten, Lautstaerke und Eingang, DLNA fuer die Wiedergabe"""
    mindestwartezeit = 2

    def __init__(self, g):
        self.g, self.ip, self.key = g, g["ip"], g["key"]

    def merken(self):
        self.vorher = yxc(self.ip, "/main/getStatus")
        self.play_vorher = yxc(self.ip, "/netusb/getPlayInfo").get("playback")
        v = self.vorher
        log(f"{self.key} vorher: {v.get('power')}, Eingang {v.get('input')}, Lautstärke {v.get('volume')}, Wiedergabe {self.play_vorher}")

    def wecken(self):
        yxc(self.ip, "/main/setPower?power=on")

    def bereit(self):
        return yxc(self.ip, "/main/getStatus").get("power") == "on"

    def bootzeit(self):
        return min(60.0, max(0.0, float(self.g.get("bootzeit_s", 5)))) if self.vorher.get("power") != "on" else 0

    def lautstaerke(self, v):
        yxc(self.ip, f"/main/setVolume?volume={v}")

    def eingang(self):
        yxc(self.ip, "/main/setInput?input=server")

    def av(self, aktion, body):
        return soap(self.ip, f"http://{self.ip}:49154/AVTransport/ctrl", "AVTransport", aktion, body) is not None

    def laden(self, url, meta):
        return self.av("SetAVTransportURI", f"<InstanceID>0</InstanceID><CurrentURI>{escape(url)}</CurrentURI><CurrentURIMetaData>{meta}</CurrentURIMetaData>")

    def play(self):
        return self.av("Play", "<InstanceID>0</InstanceID><Speed>1</Speed>")

    def spielt(self):
        return yxc(self.ip, "/netusb/getPlayInfo").get("playback") == "play"

    def zurueck(self):
        v = self.vorher
        if not v:
            return
        yxc(self.ip, f"/main/setVolume?volume={v.get('volume')}")
        yxc(self.ip, f"/main/setInput?input={v.get('input')}")
        if self.play_vorher == "play":
            time.sleep(1)
            yxc(self.ip, "/netusb/setPlayback?playback=play")
        if v.get("power") != "on":
            yxc(self.ip, f"/main/setPower?power={v.get('power')}")


class Dlna:
    """Experimentell: beliebiger DLNA-Lautsprecher (MediaRenderer) ueber die Adressen aus seiner Geraetebeschreibung"""
    mindestwartezeit = 0

    def __init__(self, g):
        self.g, self.ip, self.key = g, g["ip"], g["key"]
        self.av_url, self.rc_url = g.get("av_url") or "", g.get("rc_url") or ""

    def av(self, aktion, body=""):
        return soap(self.ip, self.av_url, "AVTransport", aktion, "<InstanceID>0</InstanceID>" + body)

    def rc(self, aktion, body=""):
        return soap(self.ip, self.rc_url, "RenderingControl", aktion, "<InstanceID>0</InstanceID><Channel>Master</Channel>" + body)

    def merken(self):
        zustand = self.av("GetTransportInfo")
        self.da = zustand is not None
        if not self.da:
            problem(f"{self.ip}: nicht erreichbar")
        self.zustand = wert(zustand, "CurrentTransportState")
        medien = self.av("GetMediaInfo") if self.da else None
        self.uri, self.meta = wert(medien, "CurrentURI"), wert(medien, "CurrentURIMetaData")
        stelle = self.av("GetPositionInfo") if self.da else None
        self.titel, self.zeit = wert(stelle, "Track"), wert(stelle, "RelTime")
        self.laut = wert(self.rc("GetVolume"), "CurrentVolume") if self.da else ""
        self.stumm = wert(self.rc("GetMute"), "CurrentMute") if self.da else ""
        log(f"{self.key} vorher: {self.zustand}, Lautstärke {self.laut}, {self.uri}")

    def wecken(self):
        if self.da and self.stumm == "1":
            self.rc("SetMute", "<DesiredMute>0</DesiredMute>")

    def bereit(self):
        return True

    def bootzeit(self):
        return 0

    def lautstaerke(self, v):
        if self.da:
            self.rc("SetVolume", f"<DesiredVolume>{max(0, min(100, int(v)))}</DesiredVolume>")

    def eingang(self):
        pass

    def uri_setzen(self, uri, meta):
        return self.av("SetAVTransportURI", f"<CurrentURI>{escape(uri)}</CurrentURI><CurrentURIMetaData>{meta}</CurrentURIMetaData>") is not None

    def laden(self, url, meta):
        return self.da and self.uri_setzen(url, meta)

    def play(self):
        return self.da and self.av("Play", "<Speed>1</Speed>") is not None

    def spielt(self):
        return self.da and wert(self.av("GetTransportInfo"), "CurrentTransportState") in ("PLAYING", "TRANSITIONING")

    def springen(self, art, ziel):
        self.av("Seek", f"<Unit>{art}</Unit><Target>{escape(ziel)}</Target>")

    def zurueck(self):
        if not self.da:
            return
        self.av("Stop")
        if self.laut.isdigit():
            self.lautstaerke(int(self.laut))
        if self.stumm == "1":
            self.rc("SetMute", "<DesiredMute>1</DesiredMute>")
        self.quelle_zurueck()

    def quelle_zurueck(self):
        # nur was vorher wirklich lief, die eigene Ansage nie als "vorherige" Quelle behandeln
        if not self.uri or f"/plugins/{ORDNER}/cache/" in self.uri:
            return
        if self.uri_setzen(self.uri, escape(self.meta)):
            if re.fullmatch(r"\d+:\d\d:\d\d", self.zeit) and self.zeit != "0:00:00" and self.zustand == "PLAYING":
                self.springen("REL_TIME", self.zeit)
            if self.zustand == "PLAYING":
                self.play()


class Sonos(Dlna):
    """Experimentell: Sonos-Lautsprecher im Heimnetz (UPnP, Port 1400)"""
    def __init__(self, g):
        super().__init__(g)
        self.av_url = f"http://{self.ip}:1400/MediaRenderer/AVTransport/Control"
        self.rc_url = f"http://{self.ip}:1400/MediaRenderer/RenderingControl/Control"

    def merken(self):
        super().merken()
        # Teil einer Sonos-Gruppe: fuer die Ansage herausloesen, danach wieder einfuegen
        self.in_gruppe = self.uri.startswith("x-rincon:")

    def wecken(self):
        super().wecken()
        if self.da and self.in_gruppe:
            self.av("BecomeCoordinatorOfStandaloneGroup")

    def quelle_zurueck(self):
        u = self.uri
        if not u or f"/plugins/{ORDNER}/cache/" in u:
            return
        if u.startswith("x-sonos-vli:"):  # von einer anderen App gesteuert (z. B. Spotify Connect), laesst sich nicht fortsetzen
            log(f"{self.key}: vorherige Wiedergabe wird von einer App gesteuert und kann nicht fortgesetzt werden")
            return
        if not self.uri_setzen(u, escape(self.meta)) or self.in_gruppe:
            return
        if u.startswith("x-rincon-queue:"):
            if self.titel.isdigit() and self.titel != "0":
                self.springen("TRACK_NR", self.titel)
            if re.fullmatch(r"\d+:\d\d:\d\d", self.zeit) and self.zeit != "0:00:00":
                self.springen("REL_TIME", self.zeit)
        if self.zustand == "PLAYING":
            self.play()


def geraet(g):
    return {"sonos": Sonos, "dlna": Dlna}.get(g.get("typ"), MusicCast)(g)


def eigene_ip(ziel_ip):
    """IP der LoxBerry, unter der das Geraet sie erreicht"""
    s = socket.socket(socket.AF_INET, socket.SOCK_DGRAM)
    try:
        s.connect((ziel_ip, 80))
        return s.getsockname()[0]
    finally:
        s.close()


def stimme_modell(stimme):
    """'de_DE-thorsten-medium' oder 'de_DE-thorsten_emotional-medium#3' -> (pfad, sprecher)"""
    name, _, sprecher = stimme.partition("#")
    return f"{STIMMEN}/{name}.onnx", (sprecher or None)


def mp3_erzeugen(teile):
    """teile = [(text, stimme), ...] -> Dateiname im Cache, Dauer in s"""
    schluessel = "|".join(f"{st}:{t}" for t, st in teile)
    if len(teile) > 1:  # geaenderte Pause muss neu erzeugt werden
        schluessel += f"|pause={CFG.get('pause_zwischen_sprachen_s', 0.8)}"
    name = hashlib.sha1(schluessel.encode()).hexdigest()[:16] + ".mp3"
    ziel = os.path.join(CACHE, name)
    if not os.path.exists(ziel):
        os.makedirs(CACHE, exist_ok=True)
        wavs = []
        for n, (text, stimme) in enumerate(teile):
            modell, sprecher = stimme_modell(stimme)
            wav = f"/tmp/{ORDNER}_{os.getpid()}_{n}.wav"
            cmd = [PIPER, "-m", modell, "-f", wav] + (["-s", sprecher] if sprecher else [])
            debug("Sprachausgabe", " ".join(cmd), "Text:", text)
            t0 = time.time()
            subprocess.run(cmd, input=text.encode(), check=True, capture_output=True)
            debug(f"Sprachausgabe fertig nach {time.time() - t0:.1f} s")
            wavs.append(wav)
        pause = min(10.0, max(0.0, float(CFG.get("pause_zwischen_sprachen_s", 0.8))))
        inp, f = [], ""
        for n, w in enumerate(wavs):
            inp += ["-i", w]
            f += f"[{n}]aresample=44100,aformat=channel_layouts=mono,apad=pad_dur={pause if n < len(wavs) - 1 else 1}[a{n}];"
        f += "".join(f"[a{n}]" for n in range(len(wavs))) + \
            f"concat=n={len(wavs)}:v=0:a=1,adelay=700,loudnorm=I=-14:TP=-1[out]"
        debug("ffmpeg, Filter:", f)
        subprocess.run(["ffmpeg", "-loglevel", "error", "-y"] + inp + ["-filter_complex", f, "-map", "[out]",
                        "-ar", "44100", "-ac", "2", "-b:a", "128k", ziel], check=True)
        for w in wavs:
            os.remove(w)
        log(f"MP3 {name} neu erzeugt: {schluessel}")
        cache_aufraeumen()
    else:
        debug(f"MP3 {name} aus dem Zwischenspeicher")
        os.utime(ziel)
    dauer = subprocess.run(["ffprobe", "-v", "error", "-show_entries", "format=duration", "-of", "csv=p=0", ziel],
                           capture_output=True, text=True).stdout.strip()
    return name, float(dauer or 10)


def pegel_aufloesen(pegel):
    """'normal' oder 'normal,buero=leise' oder {'*':'normal','buero':'leise'} -> dict"""
    if isinstance(pegel, dict):
        return pegel
    d = {"*": "normal"}
    for teil in str(pegel or "normal").split(","):
        teil = teil.strip()
        if "=" in teil:
            k, v = teil.split("=", 1)
            d[k.strip()] = v.strip()
        elif teil:
            d["*"] = teil
    return d


def lautstaerke_fuer(g, pegel):
    stufe = pegel.get(g["key"], pegel.get("*", "normal"))
    p = g.get("pegel", {})
    return int(p.get(stufe, p.get("normal", 30)))


def raeume_text(keys, sprache, von=False):
    namen = []
    for k in keys:
        r = CFG.get("raeume", {}).get(k)
        if r:
            namen.append(r.get(f"{sprache}_von") if von and r.get(f"{sprache}_von") else r.get(sprache, k))
    if len(namen) <= 1:
        return "".join(namen)
    und = CFG.get("und", {}).get(sprache, {"de": " und ", "es": " y ", "en": " and ", "nl": " en ", "cs": " a ", "fr": " et ", "it": " e ", "pt": " e ", "pl": " i ",
                                              "da": " og ", "no": " og ", "nb": " og ", "sv": " och ", "fi": " ja ", "sk": " a ", "hu": " és ", "ca": " i "}.get(sprache, ", "))
    return ", ".join(namen[:-1]) + und + namen[-1]


def ansage(ziele, teile, pegel, lautstaerke_override=None):
    ablauf(ziele, [(teile, pegel)], lautstaerke_override)


def ablauf(ziele, abschnitte, lautstaerke_override=None):
    """Geraete einmal wecken, dann die Abschnitte nacheinander abspielen (je Abschnitt eigene Lautstaerke), danach zuruecksetzen."""
    geraete = [geraet(dict(CFG["geraete"][g], key=g)) for g in ziele]
    dateien = [mp3_erzeugen(teile) for teile, _ in abschnitte]
    port = web_port()
    # jedes Geraet bekommt die Adresse der LoxBerry, unter der es sie erreicht
    for g in geraete:
        g.basis = f"http://{eigene_ip(g.ip)}{'' if port == 80 else f':{port}'}/plugins/{ORDNER}/cache/"
    for g in geraete:
        g.merken()
    for g in geraete:
        g.wecken()
    if any(isinstance(g, MusicCast) for g in geraete):
        for _ in range(30):
            time.sleep(1)
            if all(g.bereit() for g in geraete):
                break
    warten = max([g.bootzeit() for g in geraete] + [g.mindestwartezeit for g in geraete])

    def lautstaerke(pegel):
        for g in geraete:
            vol = lautstaerke_override if lautstaerke_override is not None else lautstaerke_fuer(g.g, pegel)
            debug(f"{g.key}: Lautstärke für die Ansage {vol}")
            g.lautstaerke(vol)

    lautstaerke(abschnitte[0][1])
    for g in geraete:
        g.eingang()
    debug(f"Warte {warten:g} s auf die Geräte")
    time.sleep(warten)
    for n, ((name, dauer), (_, pegel)) in enumerate(zip(dateien, abschnitte)):
        if n:
            lautstaerke(pegel)
        abspielen(geraete, name, dauer)
    for g in geraete:
        g.zurueck()
    log("Fertig, alter Zustand wiederhergestellt:", ", ".join(g.key for g in geraete))


def abspielen(geraete, name, dauer):
    for g in geraete:
        url = g.basis + name
        meta = escape('<DIDL-Lite xmlns="urn:schemas-upnp-org:metadata-1-0/DIDL-Lite/" xmlns:dc="http://purl.org/dc/elements/1.1/" '
                      'xmlns:upnp="urn:schemas-upnp-org:metadata-1-0/upnp/"><item id="1" parentID="0" restricted="1">'
                      '<dc:title>Ansage</dc:title><upnp:class>object.item.audioItem.musicTrack</upnp:class>'
                      f'<res protocolInfo="http-get:*:audio/mpeg:*">{escape(url)}</res></item></DIDL-Lite>')
        if not g.laden(url, meta):
            fehler(f"{g.key}: Ansage wurde nicht angenommen")
            problem(f"{g.ip}: Abspielen fehlgeschlagen")
    time.sleep(1.5)
    sperre = threading.Barrier(len(geraete))

    def play(g):
        sperre.wait()
        time.sleep(min(5.0, max(0.0, float(g.g.get("verzoegerung_ms", 0)) / 1000)))
        if not g.play():
            fehler(f"{g.key}: Start der Wiedergabe fehlgeschlagen")
            problem(f"{g.ip}: Abspielen fehlgeschlagen")

    th = [threading.Thread(target=play, args=(g,)) for g in geraete]
    [t.start() for t in th]
    [t.join() for t in th]
    log(f"Wiedergabe gestartet ({dauer:.1f} s) auf", ", ".join(g.key for g in geraete), name)
    # Ende abwarten: fruehestens nach der Dateilaenge (kurze "stop"-Phasen beim Puffern ignorieren), spaetestens +8 s
    start = time.time()
    frueh, ende = start + dauer, start + dauer + 8
    time.sleep(3)
    while time.time() < ende:
        if time.time() >= frueh and not any(g.spielt() for g in geraete):
            break
        time.sleep(1)


PEGELTEST = {"de": ("Dies ist leise.", "Dies ist normal.", "Dies ist laut."), "en": ("This is quiet.", "This is normal.", "This is loud."),
             "es": ("Este es el volumen bajo.", "Este es el volumen normal.", "Este es el volumen alto."),
             "nl": ("Dit is zacht.", "Dit is normaal.", "Dit is luid."), "cs": ("Toto je potichu.", "Toto je normálně.", "Toto je nahlas."),
             "fr": ("Ceci est faible.", "Ceci est normal.", "Ceci est fort."), "it": ("Questo è basso.", "Questo è normale.", "Questo è alto.")}


def ziele_aufloesen(ziel):
    ziele = []
    for z in (ziel or "").split(","):
        z = z.strip().lower()
        ziele += CFG.get("gruppen", {}).get(z, [z] if z in CFG.get("geraete", {}) else [])
    return [z for z in dict.fromkeys(ziele) if CFG["geraete"].get(z, {}).get("aktiv", True)]


def meldung_teile(m, raeume):
    teile = []
    for sp in CFG.get("sprachen", []):
        t = m.get("texte", {}).get(sp["code"], {})
        if len(raeume) > 1 and t.get("mehrere"):
            vorlage = t["mehrere"]
        elif not raeume and t.get("ohne_raum"):
            vorlage = t["ohne_raum"]
        else:
            vorlage = t.get("text")
        if vorlage:
            text = vorlage.replace("{raum_von}", raeume_text(raeume, sp["code"], von=True)) \
                          .replace("{raum}", raeume_text(raeume, sp["code"]))
            teile.append((" ".join(text.split()), sp["stimme"]))
    return teile


def lebt(pid):
    """Laeuft der Ansage-Prozess noch? Sonst wuerde eine liegengebliebene Datei alle weiteren Ansagen schlucken."""
    try:
        return b"ansage.py" in open(f"/proc/{int(pid)}/cmdline", "rb").read()
    except Exception:
        return False


class Sammler:
    """Gleiche Meldung, die mehrfach mit verschiedenen Raeumen kommt (Loxone schickt je Raum einzeln), wird eine Ansage.
    Der erste Aufruf wartet kurz und spricht alle Raeume, weitere geben nur ihren Raum ab.
    Solange noch eine andere Ansage laeuft, wird weiter gesammelt."""
    def __init__(self, kennung):
        ordner = f"/tmp/{ORDNER}_sammeln"
        os.makedirs(ordner, exist_ok=True)
        self.datei = f"{ordner}/{re.sub(r'[^a-z0-9_]', '_', kennung)}.json"

    def _gesperrt(self, f):
        with open(self.datei + ".lock", "w") as lk:
            fcntl.flock(lk, fcntl.LOCK_EX)
            return f()

    def _lesen(self):
        try:
            return json.load(open(self.datei))
        except Exception:
            return None

    def _schreiben(self, d):
        with open(self.datei, "w") as f:
            json.dump(d, f)

    def abgeben(self, raeume):
        """True: ein anderer Aufruf spricht diese Raeume mit."""
        def f():
            d = self._lesen()
            if d and lebt(d.get("pid")):
                d["raeume"] += [r for r in raeume if r not in d["raeume"]]
                self._schreiben(d)
                return True
            self._schreiben({"pid": os.getpid(), "raeume": list(raeume)})
            return False
        return self._gesperrt(f)

    def abholen(self, raeume):
        def f():
            d = self._lesen()
            try:
                os.remove(self.datei)
            except FileNotFoundError:
                pass
            return d["raeume"] if d and d.get("pid") == os.getpid() else raeume
        return self._gesperrt(f)


WARTE = f"{DATEN}/warteschlange.json"
WARTE_MAX_S = 24 * 3600  # aeltere zurueckgestellte Meldungen verfallen


def modi_aktiv(namen):
    """Welche dieser Loxone-Betriebsmodi sind gerade aktiv. Antwortet der Miniserver nicht, gilt der Modus als nicht aktiv."""
    aktiv = []
    for n in namen or []:
        z = loxone.aktiv(n)
        if z is None:
            problem(f"Betriebsmodus „{n}“ konnte nicht gelesen werden")
        elif z:
            aktiv.append(n)
    return aktiv


def warteschlange(aendern):
    """Liste der zurueckgestellten Meldungen unter Sperre lesen, aendern, schreiben"""
    os.makedirs(DATEN, exist_ok=True)
    with open(WARTE + ".lock", "w") as lk:
        fcntl.flock(lk, fcntl.LOCK_EX)
        try:
            liste = json.load(open(WARTE, encoding="utf-8"))
        except (OSError, ValueError):
            liste = []
        neu = aendern(liste if isinstance(liste, list) else [])
        if neu:
            with open(WARTE + ".tmp", "w", encoding="utf-8") as f:
                json.dump(neu[-200:], f, ensure_ascii=False)
            os.replace(WARTE + ".tmp", WARTE)
        elif os.path.exists(WARTE):
            os.remove(WARTE)


def betriebsmodus_pruefen(a, m, raeume):
    """True, wenn die Meldung jetzt nicht gesprochen wird (unterdrueckt oder zurueckgestellt)"""
    nicht = modi_aktiv(m.get("nicht_bei"))
    if nicht:
        log(f"Meldung {a.meldung} nicht ausgegeben, Betriebsmodus aktiv:", ", ".join(nicht))
        verlauf(status="unterdrueckt", fehler=PROBLEME, text="Betriebsmodus: " + ", ".join(nicht))
        return True
    if a.nachgeholt:
        return False
    spaeter = modi_aktiv(m.get("spaeter_bei"))
    if not spaeter:
        return False
    def dazu(liste):
        for e in liste:
            if (e.get("meldung"), e.get("ziel"), e.get("pegel"), e.get("lautstaerke")) == (a.meldung, a.ziel, a.pegel, a.lautstaerke):
                e["raum"] = sorted(set(e.get("raum") or []) | set(raeume))
                return liste
        return liste + [{"zeit": int(time.time()), "meldung": a.meldung, "raum": raeume, "ziel": a.ziel, "pegel": a.pegel, "lautstaerke": a.lautstaerke}]
    warteschlange(dazu)
    log(f"Meldung {a.meldung} zurückgestellt, bis der Betriebsmodus beendet ist:", ", ".join(spaeter))
    verlauf(status="spaeter", fehler=PROBLEME, text="Betriebsmodus: " + ", ".join(spaeter))
    return True


def nachholen():
    """Zurueckgestellte Meldungen sprechen, deren Betriebsmodi beendet sind"""
    faellig = []
    def pruefen(liste):
        rest = []
        for e in liste:
            m = CFG.get("meldungen", {}).get(e.get("meldung"))
            if not m:
                continue
            if time.time() - e.get("zeit", 0) > WARTE_MAX_S:
                log(f"Zurückgestellte Meldung {e.get('meldung')} verworfen, älter als 24 Stunden")
                continue
            zustand = [loxone.aktiv(n) for n in m.get("spaeter_bei") or []]
            (rest if any(z is None or z for z in zustand) else faellig).append(e)
        return rest
    warteschlange(pruefen)
    for e in faellig:
        cmd = [sys.executable, os.path.abspath(__file__), "--meldung", e["meldung"], "--nachgeholt", "--sofort", "--quelle", "Nachgeholt"]
        if e.get("raum"):
            cmd += ["--raum", ",".join(e["raum"])]
        for k in ("ziel", "pegel", "lautstaerke"):
            if e.get(k) not in (None, ""):
                cmd += [f"--{k}", str(e[k])]
        subprocess.run(cmd)


def ende():
    verlauf(status="teil" if PROBLEME else "ok", fehler=PROBLEME)


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--meldung")
    ap.add_argument("--raum", default="")
    ap.add_argument("--ziel")
    ap.add_argument("--text")
    ap.add_argument("--text2")
    ap.add_argument("--pegel")
    ap.add_argument("--lautstaerke", type=int)
    ap.add_argument("--nur-erzeugen", action="store_true")
    ap.add_argument("--stimme", help="Stimme fuer --text statt der ersten Sprache (Test)")
    ap.add_argument("--raumtest", help="Raumnamen in allen Sprachen sprechen (Test)")
    ap.add_argument("--texte", help="JSON {sprachcode: text}")
    ap.add_argument("--quelle", default="", help="Ausloeser fuer die Seite Log")
    ap.add_argument("--sofort", action="store_true", help="nicht auf weitere Raeume warten (Test)")
    ap.add_argument("--pegeltest", action="store_true", help="Dies ist leise / normal / laut in der jeweiligen Lautstaerke")
    ap.add_argument("--nachgeholt", action="store_true", help="zurueckgestellte Meldung, nicht erneut zurueckstellen")
    ap.add_argument("--nachholen", action="store_true", help="zurueckgestellte Meldungen sprechen, deren Betriebsmodus beendet ist")
    a = ap.parse_args()
    if a.nachholen:
        nachholen(); return
    debug("Aufruf", " ".join(sys.argv[1:]))
    if not a.nur_erzeugen:
        log(f"Aufruf von {a.quelle or 'Kommandozeile'}:", f"Meldung {a.meldung}" if a.meldung else "freie Ansage", f"Raum {a.raum}" if a.raum else "")
        verlauf(zeit=int(time.time()), pid=os.getpid(), quelle=a.quelle, meldung=a.meldung or "", raum=a.raum, status="laeuft")
    sprachen = CFG.get("sprachen", [])
    if not sprachen:
        abbruch("Keine Sprache eingestellt")
    teile, ziel, pegel, sammler = [], a.ziel, a.pegel, None
    if a.pegeltest:
        ziele = ziele_aufloesen(ziel)
        if not ziele:
            abbruch(f"Kein Gerät für das Ziel „{ziel or ''}“ gefunden", vars(a))
        st = sprachen[0]["stimme"]
        abschnitte = [([(t, st)], {"*": s}) for s, t in zip(("leise", "normal", "laut"), PEGELTEST.get(sprachen[0]["code"], PEGELTEST["en"]))]
        with open(LOCK, "w") as lk:
            fcntl.flock(lk, fcntl.LOCK_EX)
            verlauf(text="Lautstärketest", ziele=ziele)
            ablauf(ziele, abschnitte)
        ende()
        return
    if a.meldung:
        m = CFG.get("meldungen", {}).get(a.meldung)
        if not m:
            abbruch(f"Unbekannte Meldung „{a.meldung}“")
        raeume = [r.strip().lower() for r in a.raum.split(",") if r.strip().lower() in CFG.get("raeume", {})]
        for r in a.raum.split(","):
            if r.strip() and r.strip().lower() not in CFG.get("raeume", {}):
                problem(f"Unbekannter Raum „{r.strip()}“")
        teile = meldung_teile(m, raeume)
        ziel = ziel or m.get("ziel")
        pegel = pegel or m.get("pegel", "normal")
        # Tests aus der Oberflaeche sprechen immer sofort
        if not a.nur_erzeugen and a.quelle != "Test" and betriebsmodus_pruefen(a, m, raeume):
            return
    elif a.raumtest:
        r = CFG.get("raeume", {}).get(a.raumtest, {})
        teile = [(r[sp["code"]], sp["stimme"]) for sp in sprachen if r.get(sp["code"])]
    elif a.texte:
        texte = {k: str(v).strip()[:300] for k, v in json.loads(a.texte).items()}
        if a.text:
            texte.setdefault(sprachen[0]["code"], a.text.strip()[:300])
        if a.text2 and len(sprachen) > 1:
            texte.setdefault(sprachen[1]["code"], a.text2.strip()[:300])
        teile = [(texte[sp["code"]], sp["stimme"]) for sp in sprachen if texte.get(sp["code"])]
    else:
        if a.text:
            teile.append((a.text.strip()[:300], a.stimme if a.stimme and re.fullmatch(r"[A-Za-z0-9_-]+(#\d+)?", a.stimme) else sprachen[0]["stimme"]))
        if a.text2 and len(sprachen) > 1:
            teile.append((a.text2.strip()[:300], sprachen[1]["stimme"]))
    if not teile:
        abbruch("Kein Text zum Sprechen", vars(a))
    if a.nur_erzeugen:
        print(mp3_erzeugen(teile)); return
    ziele = ziele_aufloesen(ziel)
    if not ziele:
        abbruch(f"Kein Gerät für das Ziel „{ziel or ''}“ gefunden", vars(a))
    verlauf(text=teile[0][0], ziele=ziele)
    wartezeit = min(60.0, max(0.0, float(CFG.get("zusammenfassen_s", 8))))
    # Nur Meldungen mit Mehrzahl-Text und nie in Stufe laut: Alarme (z. B. brand) kommen ohne Wartezeit
    if a.meldung and raeume and wartezeit > 0 and not a.sofort and "laut" not in str(pegel)             and any(t.get("mehrere") for t in (m.get("texte") or {}).values()):
        sammler = Sammler(f"{a.meldung}|{a.ziel or ''}|{a.pegel or ''}|{a.lautstaerke or ''}")
        if sammler.abgeben(raeume):
            log(f"Meldung {a.meldung} für", ", ".join(raeume), "wird mit einer wartenden Ansage zusammengefasst")
            verlauf(status="zusammen", fehler=PROBLEME, text=teile[0][0], ziele=ziele)
            return
        debug(f"Warte {wartezeit:g} s auf weitere Räume")
        time.sleep(wartezeit)
    with open(LOCK, "w") as lk:  # nur eine Ansage gleichzeitig, weitere warten
        fcntl.flock(lk, fcntl.LOCK_EX)
        debug("Geräte:", ", ".join(ziele), "Lautstärke:", pegel)
        if sammler:
            alle = sammler.abholen(raeume)
            teile = meldung_teile(m, alle)
            verlauf(text=teile[0][0], raum=",".join(alle))
        ansage(ziele, teile, pegel_aufloesen(pegel), a.lautstaerke)
    ende()


if __name__ == "__main__":
    try:
        main()
    except Exception as e:  # sonst verschwindet der Fehler, weil der Aufruf im Hintergrund laeuft
        detail = getattr(e, "stderr", None) or b""
        fehler(traceback.format_exc(), detail.decode(errors="replace") if isinstance(detail, bytes) else detail)
        was = "Ansage konnte nicht erzeugt werden (Stimme prüfen)" if isinstance(e, (subprocess.CalledProcessError, FileNotFoundError)) else f"Interner Fehler: {e}"
        verlauf(status="fehler", fehler=PROBLEME + [was])
        sys.exit(1)
