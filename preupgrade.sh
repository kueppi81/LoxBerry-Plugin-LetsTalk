#!/bin/bash
# Einstellungen und Daten (venv, Stimmen) vor dem Upgrade sichern. mv innerhalb von $5/data, nicht /tmp (tmpfs).
SICH="$5/data/plugins/$3.upgrade"
rm -rf "$SICH"; mkdir -p "$SICH"
cp -p -r "$5/config/plugins/$3" "$SICH/config"
cp -p -r "$5/log/plugins/$3" "$SICH/log" 2>/dev/null
mv "$5/data/plugins/$3" "$SICH/data"
exit 0
