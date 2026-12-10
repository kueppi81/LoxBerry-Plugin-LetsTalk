#!/usr/bin/env python3
"""Let's talk - Lesezugriff auf den Miniserver (Betriebsmodi). Zugangsdaten kommen aus der LoxBerry und werden nie ausgegeben.
Version 0.5.0
"""
import base64, json, os, ssl, urllib.parse, urllib.request

LBHOME = os.environ.get("LBHOMEDIR", "REPLACELBHOMEDIR")


class _KeineUmleitung(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *a, **k):
        return None


def _miniserver():
    try:
        liste = json.load(open(f"{LBHOME}/config/system/general.json", encoding="utf-8")).get("Miniserver") or {}
    except (OSError, ValueError):
        return None
    for k in sorted(liste):
        if liste[k].get("Ipaddress"):
            return liste[k]
    return None


def hol(pfad, timeout=5):
    """Antwort des ersten Miniservers als JSON. Fehler als Ausnahme."""
    ms = _miniserver()
    if not ms:
        raise OSError("In der LoxBerry ist kein Miniserver eingetragen.")
    https = str(ms.get("Preferhttps", "")).lower() in ("1", "true")
    host = ms["Ipaddress"]
    host = f"[{host}]" if ":" in host and not host.startswith("[") else host
    port = (ms.get("Porthttps") if https else ms.get("Port")) or (443 if https else 80)
    req = urllib.request.Request(f"{'https' if https else 'http'}://{host}:{port}{pfad}")
    zugang = f"{ms.get('Admin_raw', ms.get('Admin', ''))}:{ms.get('Pass_raw', ms.get('Pass', ''))}"
    req.add_unredirected_header("Authorization", "Basic " + base64.b64encode(zugang.encode()).decode())
    handler = [_KeineUmleitung]
    if https:
        handler.append(urllib.request.HTTPSHandler(context=ssl._create_unverified_context()))
    with urllib.request.build_opener(*handler).open(req, timeout=timeout) as r:
        return json.loads(r.read().decode("utf-8", "replace"))


def betriebsmodi():
    """Namen aller Betriebsmodi, eigene zuerst"""
    modi = hol("/data/LoxAPP3.json", 15).get("operatingModes") or {}
    def nr(k):
        try:
            return int(k)
        except ValueError:
            return 0
    eigene = sorted((n for k, n in modi.items() if nr(k) < 0), key=str.lower)
    feste = [n for k, n in sorted(modi.items(), key=lambda x: nr(x[0])) if nr(k) >= 0]
    return [n for n in eigene + feste if isinstance(n, str) and n.strip()]


def aktiv(name):
    """True/False, oder None wenn der Miniserver nicht antwortet oder den Modus nicht kennt"""
    try:
        w = hol("/jdev/sps/io/" + urllib.parse.quote(str(name), safe="") + "/state", 4)["LL"]["value"]
        return float(str(w).replace(",", ".")) != 0
    except Exception:
        return None
