#!/bin/bash
# Let's talk - MusicCast, Sonos, DLNA TTS - laeuft als Benutzer loxberry
# $1 Temp-Name, $2 Plugin-Name, $3 Ordner, $4 Version, $5 LBHOMEDIR
DATA="$5/data/plugins/$3"
CONF="$5/config/plugins/$3"
BIN="$5/bin/plugins/$3"
mkdir -p "$DATA/stimmen" "$5/log/plugins/$3" "$5/webfrontend/html/plugins/$3/cache"
chmod 755 "$BIN"/*.py

case "$(uname -m)" in x86_64|aarch64) ;; *) echo "<FAIL> Die Sprachausgabe Piper braucht ein 64-Bit-System (gefunden: $(uname -m))"; exit 2;; esac

# Python-Umgebung mit Piper (nur wenn noch nicht vorhanden, z. B. nach Upgrade erhalten)
# Bei einem Upgrade liegt die vorhandene Umgebung in $DATA.upgrade und kommt danach zurueck
if [ ! -x "$DATA/venv/bin/piper" ] && [ ! -x "$DATA.upgrade/data/venv/bin/piper" ]; then
  echo "<INFO> Richte Python-Umgebung mit Piper ein (dauert einige Minuten) ..."
  python3 -m venv "$DATA/venv" || { echo "<FAIL> python3-venv fehlt"; exit 2; }
  "$DATA/venv/bin/pip" install -q --upgrade pip
  "$DATA/venv/bin/pip" install -q piper-tts==1.9.0 || { echo "<FAIL> pip install piper-tts fehlgeschlagen"; exit 2; }
  echo "<OK> Piper installiert"
fi

# Verhindert, dass der Webserver die Liste der fertigen Ansagen anzeigt. Die Stimme laedt der Einrichtungsassistent.
: > "$5/webfrontend/html/plugins/$3/cache/index.html"
exit 0
