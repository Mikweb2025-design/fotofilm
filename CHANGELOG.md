# Changelog

## 1.5.0 — 2026-12-20

- **✨ Highlights reel**: a second play button builds the short director's cut of the year instead of an even sample — your favourites first, then the best shot of each busy day, the only photo of rare days and the sharpest frames, always with one moment per month so the story stays complete. The player captions say why each shot earned its place (★ preferita, ✦ giorno intenso, unico scatto del giorno, ✦ alta definizione). Works in demo mode too, and share links can carry `highlights=1`.

## 1.4.0 — 2026-12-19

- **Scroll now always works**: the app forces its own scroll container even if Nextcloud's layout or a stale stylesheet clips it, on desktop and touch; floating "▶ Film" and "⬆ Su" shortcuts appear once you scroll into the gallery
- **Month filter**: choose a month together with album and year for both the gallery and the film (e.g. "giugno 2026")
- **⭐ Favorites**: star photos from the grid or the lightbox (saved per Nextcloud user) and filter gallery/film with "Solo preferiti"; share links include month and favorites
- **Lightbox upgrades**: download the full photo and swipe left/right on touch screens
- **Player audio**: mute/unmute button (or M key) for the soundtrack

## 1.3.0 — 2026-12-19

- **Infinite-scroll gallery**: the photo grid now pages through the whole selection as you scroll down (with a "Mostra altre foto" fallback button), instead of showing only the film's sampled photos; the app area now scrolls properly inside Nextcloud 35's clipped layout
- **Music fallback without errors**: a missing playlist folder (like the default `Music`) silently falls back to the built-in track instead of returning a 404
- **Page loads in parallel**: status, albums, settings and gallery no longer block each other, and the music suggestions scan is limited to the Music folder — on large homes the gallery now appears right away instead of waiting behind slow calls
- **Scroll inside the film**: mouse wheel / trackpad and touch swipe move through the photos; clicking the progress bar jumps; 🖼 button exits to the gallery; cursor and controls fade when idle
- **Better built-in music**: three generated tracks (Calma / Allegra / Notturna) to choose from, and folder playlists fall back to the built-in track when the folder has no audio; the music controls now hide the fields that don't apply to the selected mode
- Floating "⬇ Foto" button jumps straight to the gallery from anywhere on the page

## 1.2.1 — 2026-12-19

- **Music folder picker**: choose the playlist folder (or the single audio file) by browsing your Nextcloud folders in a picker dialog — no more typing paths by hand
- **Photo grid always there**: the film photos section now shows loading placeholders immediately and is tall enough to scroll to at once; album/year/limit changes reload it automatically

## 1.2.0 — 2026-12-19

- **Browse the film photos by scrolling**: the photo grid now loads by itself when you pick an album/year (no need to press play first), with film stats chips (photos in film/archive, months, top day) and a "Vedi le foto" jump button
- **Better music**: besides the built-in track and a single file of your choice (now with suggestions from your audio files), you can pick a **whole folder as a playlist** — the film plays through your music folder in order (or shuffled, if random is on)
- **Player upgrades**: click a progress segment to jump to that point, 🔀 button reshuffles the running film on the spot, cursor and controls fade away after 2.5s idle (TV mode)
- **Lightbox navigation**: previous/next buttons and arrow keys when viewing a photo full-screen, with position counter

## 1.1.0 — 2026-12-19

- **Whole-photo presentation**: photos are shown uncropped (`contain`) over a blurred ambient backdrop by default; the slow zoom is now an option, as is full-screen crop mode
- **HEIC/AVIF thumbnails**: size fallback (xl → m → sm when a preview is missing) plus server-side HEIC/AVIF → JPEG conversion via Imagick, so HEIC photos no longer show as broken images
- **Film music**: built-in generated ambient track, or your own audio file from Nextcloud Files (path in the player options); looped during playback with a volume-friendly level
- **Player preferences** (saved per user): number of photos (12–150), seconds per photo, zoom on/off, fit mode, shuffle order
- **Random/shuffle mode** for the film, and a **copyable share link** (`#album&year&limit&shuffle&autoplay`) that opens the same film for family members
- 15 unit tests

## 1.0.4 — 2026-12-19

- Settings are now **tested against DSM before saving**: a wrong password or unreachable host is rejected and the previously stored (working) password is kept — this is what caused the DSM autoblock incident
- Timeline item lists are cached locally for one hour per user/year, so replaying a year film on huge libraries is instant after the first generation

## 1.0.3 — 2026-12-19

- **Anti-autoblock backoff**: after a failed DSM login FotoFilm pauses retries (30s, then 5min from the third strike) and says so in the UI, instead of hammering DSM on every page load until DSM autoblocks the source IP (error 407)
- Reuses the DSM trusted-device id (`did`) across logins
- Clearer message for DSM error 407 with the unblock path

## 1.0.2 — 2026-12-19

- **Timeline mode** (new default entry): libraries without hand-made albums now work — photos are read from the Synology folder tree (e.g. `/MobileBackup/2026/2026-12`), newest first, with year pruning; the status line reports the timeline photo count

## 1.0.1 — 2026-12-19

- HTTPS scheme also for port 443 (QuickConnect relay / reverse proxy)
- NAS password marked sensitive so it never appears in Nextcloud stack traces/logs

## 1.0.0 — 2026-12-19

- First release: Synology Photos albums streamed into Nextcloud
- Cinematic year-film player (month chapters, Ken Burns, stats end-card, TV/fullscreen mode)
- Album photo grid with fullscreen lightbox
- Per-user DSM connection settings with live reachable check
- Built-in demo film with a clear reason banner when the NAS is not configured/reachable
- Unit tests for the slide builder and the Synology Photos client
