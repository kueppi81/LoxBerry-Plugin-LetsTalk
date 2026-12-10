#!/usr/bin/env python3
"""Let's talk - MusicCast, Sonos, DLNA TTS - Hilfswerkzeuge fuer die Weboberflaeche. Ausgabe immer JSON.
  werkzeuge.py suche                 Lautsprecher im Netz finden (SSDP): MusicCast, Sonos, DLNA
  werkzeuge.py pruefe <ip>           ein Geraet anhand seiner IP-Adresse erkennen
  werkzeuge.py stimmen_installiert   installierte Piper-Stimmen
  werkzeuge.py stimmen_verfuegbar    Liste aller Piper-Stimmen (Hugging Face, 1 Tag Cache)
  werkzeuge.py stimme_laden <name>   Stimme herunterladen, z. B. de_DE-thorsten-medium
  werkzeuge.py stimme_loeschen <name>
  werkzeuge.py loxone_raeume         Raumliste aus dem Miniserver (nur lesen)
  werkzeuge.py betriebsmodi          Namen der Betriebsmodi aus dem Miniserver (nur lesen)
Version 0.5.0
"""
import html, ipaddress, json, os, re, socket, sys, time, urllib.parse, urllib.request
from concurrent.futures import ThreadPoolExecutor


class _KeineUmleitung(urllib.request.HTTPRedirectHandler):
    """Geraete im Netz duerfen die LoxBerry nicht per Umleitung an eine andere Adresse schicken"""
    def redirect_request(self, *a, **k):
        return None


LOKAL = urllib.request.build_opener(_KeineUmleitung)  # fuer Geraete im Heimnetz

LBHOME = os.environ.get("LBHOMEDIR", "REPLACELBHOMEDIR")
ORDNER = os.path.basename(os.path.dirname(os.path.abspath(__file__)))
DATEN = f"{LBHOME}/data/plugins/{ORDNER}"
STIMMEN = f"{DATEN}/stimmen"
HF = "https://huggingface.co/rhasspy/piper-voices/resolve/main"


def aus(x):
    print(json.dumps(x, ensure_ascii=False))


def ssdp(ziele):
    """{ip: {location, ...}} aller Antworten"""
    s = socket.socket(socket.AF_INET, socket.SOCK_DGRAM)
    s.settimeout(3)
    for st in ziele:
        s.sendto(f'M-SEARCH * HTTP/1.1\r\nHOST: 239.255.255.250:1900\r\nMAN: "ssdp:discover"\r\nMX: 2\r\nST: {st}\r\n\r\n'.encode(), ("239.255.255.250", 1900))
    gefunden, ende = {}, time.time() + 4
    try:
        while time.time() < ende:
            d, a = s.recvfrom(4096)
            m = re.search(rb"(?im)^location:\s*(\S+)", d)
            gefunden.setdefault(a[0], set())
            if m:
                gefunden[a[0]].add(m.group(1).decode("ascii", "replace"))
    except socket.timeout:
        pass
    return gefunden


def holen(url, ip, sek=3):
    """Text vom Geraet, nur wenn die Adresse wirklich zu diesem Geraet gehoert"""
    if urllib.parse.urlsplit(url).hostname != ip:
        raise ValueError("fremde Adresse")
    return LOKAL.open(url, timeout=sek).read(300_000).decode("utf-8", "replace")


def feld(xml, name):
    m = re.search(rf"<{name}>(.*?)</{name}>", xml, re.S)
    return html.unescape(m.group(1).strip()) if m else ""


def musiccast(ip):
    basis = f"http://{ip}/YamahaExtendedControl/v1/system/"
    try:
        info = json.loads(holen(basis + "getDeviceInfo", ip))
        netz = json.loads(holen(basis + "getNetworkStatus", ip))
        feat = json.loads(holen(basis + "getFeatures", ip))
        if info.get("response_code") != 0:
            return None
    except Exception:
        return None
    vmax = next((r.get("max") for z in feat.get("zone", []) if z.get("id") == "main"
                 for r in z.get("range_step", []) if r.get("id") == "volume"), None)
    return {"ip": ip, "typ": "musiccast", "modell": info.get("model_name"), "name": netz.get("network_name"), "vol_max": vmax}


def sonos(ip):
    try:
        x = holen(f"http://{ip}:1400/xml/device_description.xml", ip)
    except Exception:
        return None
    if "Sonos" not in feld(x, "manufacturer"):
        return None
    return {"ip": ip, "typ": "sonos", "modell": feld(x, "modelName"), "name": feld(x, "roomName") or feld(x, "friendlyName"), "vol_max": 100}


def sonos_versteckt(ip):
    """IPs von Sonos-Geraeten, die nicht einzeln sprechen (zweite Box eines Stereopaars, Subwoofer, Surround)"""
    body = ('<?xml version="1.0"?><s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/" s:encodingStyle="http://schemas.xmlsoap.org/soap/encoding/">'
            '<s:Body><u:GetZoneGroupState xmlns:u="urn:schemas-upnp-org:service:ZoneGroupTopology:1"/></s:Body></s:Envelope>')
    try:
        r = urllib.request.Request(f"http://{ip}:1400/ZoneGroupTopology/Control", data=body.encode(),
                                   headers={"Content-Type": "text/xml", "SOAPACTION": '"urn:schemas-upnp-org:service:ZoneGroupTopology:1#GetZoneGroupState"'})
        x = html.unescape(LOKAL.open(r, timeout=4).read(500_000).decode("utf-8", "replace"))
    except Exception:
        return set()
    weg = set()
    for m in re.finditer(r"<(?:ZoneGroupMember|Satellite)\b[^>]*>", x):
        t = m.group(0)
        if 'Invisible="1"' in t or t.startswith("<Satellite"):
            o = re.search(r'Location="http://([\d.]+):', t)
            if o:
                weg.add(o.group(1))
    return weg


def dlna(ip, orte):
    for ort in sorted(orte):
        try:
            x = holen(ort, ip)
        except Exception:
            continue
        basis = feld(x, "URLBase") or ort
        url = {}
        for dienst in re.findall(r"<service>(.*?)</service>", x, re.S):
            for kurz in ("AVTransport", "RenderingControl"):
                if f":service:{kurz}:" in dienst:
                    u = urllib.parse.urljoin(basis, feld(dienst, "controlURL"))
                    if urllib.parse.urlsplit(u).hostname == ip and u.startswith("http://"):
                        url[kurz] = u
        if len(url) == 2:
            return {"ip": ip, "typ": "dlna", "modell": feld(x, "modelName"), "name": feld(x, "friendlyName"), "vol_max": 100,
                    "av_url": url["AVTransport"], "rc_url": url["RenderingControl"]}
    return None


def suche():
    f = ssdp(["urn:schemas-upnp-org:device:MediaRenderer:1", "urn:schemas-upnp-org:device:ZonePlayer:1"])
    with ThreadPoolExecutor(8) as ex:
        g = [x for x in ex.map(lambda ip: musiccast(ip) or sonos(ip) or dlna(ip, f[ip]), f) if x]
    erste = next((x["ip"] for x in g if x["typ"] == "sonos"), None)
    weg = sonos_versteckt(erste) if erste else set()
    aus(sorted((x for x in g if x["ip"] not in weg), key=lambda x: (["musiccast", "sonos", "dlna"].index(x["typ"]), tuple(int(p) for p in x["ip"].split(".")))))


def pruefe(ip):
    """Ein einzelnes Geraet anhand seiner IP-Adresse"""
    ipaddress.IPv4Address(ip)
    g = musiccast(ip) or sonos(ip)
    if not g:
        f = ssdp(["urn:schemas-upnp-org:device:MediaRenderer:1"])
        g = dlna(ip, f[ip]) if ip in f else None
    aus({"ok": bool(g), "geraet": g})


def installiert():
    os.makedirs(STIMMEN, exist_ok=True)
    liste = []
    for f in sorted(os.listdir(STIMMEN)):
        if f.endswith(".onnx") and os.path.exists(f"{STIMMEN}/{f}.json"):
            name = f[:-5]
            cfg = json.load(open(f"{STIMMEN}/{f}.json", encoding="utf-8"))
            liste.append({"name": name, "sprecher": [k for k, _ in sorted((cfg.get("speaker_id_map") or {}).items(), key=lambda x: x[1])],
                          "mb": round(os.path.getsize(f"{STIMMEN}/{f}") / 1e6)})
    aus(liste)


def verfuegbar():
    cache = f"{DATEN}/voices.json"
    if not os.path.exists(cache) or time.time() - os.path.getmtime(cache) > 86400:
        urllib.request.urlretrieve(f"{HF}/voices.json", cache + ".neu")
        os.replace(cache + ".neu", cache)
    d = json.load(open(cache, encoding="utf-8"))
    aus(sorted([{"name": k, "sprache": v["language"]["code"], "land": v["language"].get("country_english"),
                 "qualitaet": v.get("quality"), "sprecher": [x for x in (v.get("speaker_id_map") or {}) if re.fullmatch(r"[\w .-]{1,40}", str(x))],
                 "mb": round(sum(f.get("size_bytes", 0) for p, f in v.get("files", {}).items() if p.endswith(".onnx")) / 1e6)}
                for k, v in d.items() if re.fullmatch(r"[a-z]{2,3}_[A-Z]{2}-[A-Za-z0-9_]+-(x_low|low|medium|high)", k)], key=lambda x: x["name"]))


def laden(name):
    if not re.fullmatch(r"[a-z]{2,3}_[A-Z]{2}-[A-Za-z0-9_]+-(x_low|low|medium|high)", name):
        aus({"ok": False, "fehler": "ungueltiger Name"}); return
    d = json.load(open(f"{DATEN}/voices.json", encoding="utf-8")) if os.path.exists(f"{DATEN}/voices.json") else {}
    pfad = next((p for p in d.get(name, {}).get("files", {}) if p.endswith(".onnx")), None)
    if not pfad:
        lang, rest = name.split("-", 1)
        sprecher, q = rest.rsplit("-", 1)
        pfad = f"{lang.split('_')[0]}/{lang}/{sprecher}/{q}/{name}.onnx"
    os.makedirs(STIMMEN, exist_ok=True)
    for endung in (".onnx.json", ".onnx"):
        urllib.request.urlretrieve(f"{HF}/{pfad[:-5]}{endung}", f"{STIMMEN}/{name}{endung}.part")
    for endung in (".onnx.json", ".onnx"):
        os.replace(f"{STIMMEN}/{name}{endung}.part", f"{STIMMEN}/{name}{endung}")
    aus({"ok": True, "name": name})


def loeschen(name):
    for endung in (".onnx", ".onnx.json"):
        p = f"{STIMMEN}/{os.path.basename(name)}{endung}"
        if os.path.exists(p):
            os.remove(p)
    aus({"ok": True})


def loxone_raeume():
    """Raeume aus LoxAPP3.json aller Miniserver. Zugangsdaten gibt ajax.php per Umgebungsvariable mit, sie werden nie ausgegeben."""
    import base64, ssl
    liste = [m for m in json.loads(os.environ.get("MCA_MINISERVER") or "[]") if m.get("host")]
    if not liste:
        return aus({"ok": False, "fehler": "In der LoxBerry ist kein Miniserver eingetragen."})
    raeume, namen, fehler = {}, [], ""
    for ms in liste:
        https = bool(ms.get("https"))
        host = f"[{ms['host']}]" if ":" in ms["host"] and not ms["host"].startswith("[") else ms["host"]
        req = urllib.request.Request(f"{'https' if https else 'http'}://{host}:{ms.get('port') or (443 if https else 80)}/data/LoxAPP3.json")
        req.add_unredirected_header("Authorization", "Basic " + base64.b64encode(f"{ms.get('user', '')}:{ms.get('pass', '')}".encode()).decode())
        try:
            d = json.load(urllib.request.urlopen(req, timeout=15, context=ssl._create_unverified_context() if https else None))
        except Exception as e:
            fehler = f"Miniserver {ms.get('name', '')}: {e}"
            continue
        namen.append(ms.get("name", ""))
        for u, r in (d.get("rooms") or {}).items():
            raeume.setdefault(r.get("name", ""), u)
    if not namen:
        return aus({"ok": False, "fehler": fehler})
    aus({"ok": True, "miniserver": ", ".join(namen), "raeume": [{"name": n, "uuid": u} for n, u in sorted(raeume.items(), key=lambda x: x[0].lower())]})


def betriebsmodi():
    import loxone
    aus({"ok": True, "modi": loxone.betriebsmodi()})


if __name__ == "__main__":
    ohne = {"suche": suche, "stimmen_installiert": installiert, "stimmen_verfuegbar": verfuegbar, "loxone_raeume": loxone_raeume, "betriebsmodi": betriebsmodi}
    mit = {"stimme_laden": laden, "stimme_loeschen": loeschen, "pruefe": pruefe}
    b = sys.argv[1] if len(sys.argv) > 1 else ""
    try:
        if b in ohne:
            ohne[b]()
        elif b in mit and len(sys.argv) > 2:
            mit[b](sys.argv[2])
        else:
            aus({"ok": False, "fehler": "unbekannter Befehl"})
    except Exception as e:
        aus({"ok": False, "fehler": str(e)})
