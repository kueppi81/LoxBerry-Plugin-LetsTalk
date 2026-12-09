# Let's talk - MusicCast, Sonos, DLNA TTS – LoxBerry plugin

Version 0.4.1

Spoken announcements from Loxone on your network speakers. The speech is generated locally on the LoxBerry (Piper), no cloud and no account needed. After the announcement the speaker returns to what it was doing before (volume, input, playback).

## What it does

- Your Miniserver calls one address, the plugin speaks: `http://<loxberry>/plugins/letstalk/index.php?meldung=waschmaschine&raum=keller`
- Messages, rooms and free text in several languages, spoken one after another
- Volume per device and per message (quiet / normal / loud), groups of devices, synchronous start
- Backup and restore of the complete configuration (also for moving to another LoxBerry)
- Setup wizard, device search, 21 message templates, ready-made Loxone template (Virtual Output) for import
- User interface in German, English, Spanish, Dutch and Czech; you can add your own language pack (CSV template on the Settings page)
- Optional translation suggestions for your texts by an AI (free service without account, your own API key, or a local model such as Ollama)

## Supported speakers

| Speakers | Status |
|---|---|
| Yamaha MusicCast | tested daily by the developer |
| Sonos | **experimental**, untested on real hardware |
| Other DLNA / UPnP speakers (MediaRenderer) | **experimental**, untested on real hardware |
| Chromecast, AirPlay | planned for a later version |

The developer owns no Sonos or generic DLNA devices. If you try them, please report in the LoxForum whether it works and what needs to change. A log at level "Debug" (Log page) helps a lot.

## Requirements

- LoxBerry 3 or 4 on a 64-bit system (Piper needs 64 bit)
- The speakers and the LoxBerry in the same network

## Installation

In LoxBerry open *Plugin management* and install from this address (always the latest version):

`https://github.com/kueppi81/LoxBerry-Plugin-LetsTalk/releases/latest/download/letstalk.zip`

Or download the ZIP from the [releases page](https://github.com/kueppi81/LoxBerry-Plugin-LetsTalk/releases/latest) and upload it. The wizard starts on first opening. Updates arrive through LoxBerry's plugin update function (release and pre-release channel).

## Security

- By default only the Miniserver registered in your LoxBerry and the LoxBerry itself may trigger announcements. On the Settings page you can add single devices or, with a warning, open it for the whole home network.
- Calls through proxies and from foreign web pages are rejected. Never expose the LoxBerry to the internet.
- An API key for an AI provider is stored only on the LoxBerry and is never sent back to the browser.

## Contact

Questions, bugs and wishes: please contact **kueppi81** in the [LoxForum](https://www.loxforum.com). No support by e-mail (the address in the plugin data, `use.loxforum@for.contact`, is only this hint).

Private project, not affiliated with Yamaha, Sonos or Loxone. All names belong to their owners.
