#!/bin/bash
SICH="$5/data/plugins/$3.upgrade"
if [ -d "$SICH" ]; then
  cp -p -r "$SICH/config/." "$5/config/plugins/$3/"
  rm -rf "$5/data/plugins/$3"
  mv "$SICH/data" "$5/data/plugins/$3"
  rm -rf "$SICH"
fi
mkdir -p "$5/webfrontend/html/plugins/$3/cache"
: > "$5/webfrontend/html/plugins/$3/cache/index.html"
exit 0
