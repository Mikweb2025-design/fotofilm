# FotoFilm — Synology Photos as a cinema film inside Nextcloud

**Your Synology Photos year, playing like a movie, without copying a single photo.**

FotoFilm connects a Synology NAS (DSM 7+) to Nextcloud, streams album
thumbnails on demand, and turns an album + year into a fullscreen family
film: month chapters, slow Ken Burns zooms, an end-card with your photo
year in numbers. The **✨ Highlights** button plays a short director's cut
instead: favourites, the best shot of busy days, rare one-photo days and the
sharpest frames — one per month, with the reason in every caption. Works on the TV browser (TV mode) and in the photo grid below
the player. If the NAS is not configured or cannot be reached from the
Nextcloud server, FotoFilm honestly plays a built-in demo film and explains
why, instead of showing a broken page.

- Nextcloud 31–35, PHP 8.1+, AGPL-3.0-or-later
- No runtime dependencies: uses the Nextcloud HTTP client and the
  `SYNO.Foto.*` Web API (albums, items, thumbnails)

## Install

Upload the `fotofilm` folder to `custom_apps/` (or install the release ZIP
from the GitHub release) and enable it:

```sh
php occ app:enable fotofilm
```

## Configure the NAS

Open **FotoFilm** in the Nextcloud navigation, click **⚙️ Synology**, and
enter the DSM address, port (5000 HTTP / 5001 HTTPS), user and password.

Important: the address must be reachable **from the Nextcloud server**.
On a home server the LAN IP (e.g. `192.168.1.88`) works. On a cloud server
use a DDNS hostname or the Synology QuickConnect address
(e.g. `<name>.direct.quickconnect.to`, port 5001) — and, for LAN addresses,
Nextcloud's local-address guard must be relaxed on purpose by the admin:

```sh
php occ config:system:set allow_local_remote_servers --value=true
```

The NAS password is stored per Nextcloud user, kept on the server, and
never sent back to the browser.

## No albums?

Many libraries have no hand-made albums at all — everything lives in the
folder tree (e.g. `/MobileBackup/2026/2026-12`). FotoFilm lists a
**Timeline — tutte le foto** entry first and builds the film from those
folders (newest first, optional year filter). The status line reports how
many timeline photos were found.

## Test

```sh
php tests/run.php        # service logic, no Nextcloud needed
find lib appinfo templates tests -name '*.php' -print0 | xargs -0 -n1 php -l
```

## Release package

```sh
bash bin/pack.sh         # builds dist/fotofilm.zip
```

Author: Daniele Michelin (Mikweb) · Inspired by a family that never watches its photos.
