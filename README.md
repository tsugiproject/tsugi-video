# Video Server

Standalone PHP + MySQL video processing, captioning, HLS publishing and iframe player. **No Tsugi dependencies.** Each person works in their own collection. Finished video stays public. First target: `video.tsugi.org` on Ubuntu/Apache/EFS; also designed for macOS/USB volumes.

## Included

- Google sign-in, collection applications, and a dashboard scoped to the selected collection. An empty `google_client_id` uses a dev login instead
- Session API for that dashboard, plus one operator Bearer token or Basic password for curl
- MySQL queue; PHP CLI worker claims one job at a time using a portable `flock()` lock. Collections take turns, and the oldest queued job in the chosen collection is next
- FFmpeg HLS ladder at the configured heights that fit the source. A single compatible H.264/AAC rung can be stream-copied
- FFmpeg progress reporting, `ffprobe` metadata, Whisper WebVTT captions
- Atomic publication of complete HLS files (working directory renamed within configured storage root)
- Static media via Apache Alias; public watch and iframe embed pages using local hls.js when installed
- Example Apache vhost, Cloudflare cache notes, Ubuntu cron, macOS launchd, OS dependency installers and diagnostic script

## Collections

Sign-in is Google when `google_client_id` is set. Each login stores the account. Emails in `super_users` are the operators, and they approve names on the People page. Anyone else can sign in and apply for a collection. They see no videos until that name is approved. The folder is `{storage}/collections/{collection}/`. An administrator never supplies a server path. The applicant is the owner. A superuser, or anyone who already administers the collection, can add other people who have signed in. Those people can upload and manage it too. The owner stays.

The dashboard starts with the collection. A collection that contains `media.yaml` is driven by that file: the page shows a name-and-length census, including keys already placed in that collection, and a Process button. The census does not hash the videos. Process does. Process scans that folder in the background and the page polls until it finishes. A yaml entry that names a different collection is skipped. A collection with no `media.yaml` has one form. Choose a video and an optional title. Leave the logical key blank and a logical key already written in `media.yaml` for that file is used. Otherwise the key is the file path without its suffix, with every other non-letter and non-number turned into an underscore. The upload stores the file in the collection and queues it. If that logical key already plays a finished video, that video stays on the key until the new encode finishes.

The jobs table follows the selected collection, including for a superuser. No selection means an empty list. Opening the dashboard lands on Library. Library, Files, Bulk Upload, Jobs, and People are separate pages that share the tab strip. Each request builds only that page. The library lists the selected collection, and opening a video keeps the collection on the way back. An administrator sees the collections they administer. A superuser can see all of them.

The browser calls `/api/` with the session cookie, and those calls stay inside the collections that account administers. `api_token` and the admin Basic password are one operator. That caller can name any approved collection. Do not give the token to a tenant.

Watch, embed, a collection playlist, a JSON Catalog, HLS, and caption files need no login.

## Automated playback checks

Send `X-Tsugi-Media-QA: 1` on automated requests, including iframe navigations and
direct `POST /watch/{id}/view` calls. Only the exact string `1` excludes usage.
A marked player page omits the view URL so the first play sends no telemetry.
A marked view POST still returns 204 for a completed video and 404 for an
invalid, missing, or unfinished video, without incrementing views.

The header applies per request. It grants no access and leaves authentication,
media delivery, and diagnostic and error logging unchanged.

## Quick start

1. Install PHP 8.1+ with `pdo_mysql`, FFmpeg, FFprobe, whisper.cpp and a Whisper model. See install notes below. Create a MySQL database and set `mysql` in `config.php`.
2. `cp config.example.php config.php` and **edit** `base_url`, `manage_url`, credentials, MySQL, storage, and binary paths. Use a unique random password and API token. Don't keep `CHANGE_ME` placeholders. Leave `google_client_id` empty for a dev login that asks for an email and `dev_password`. Set the client id and secret to require Google, register `{base_url}/login.php` as a redirect URI, and list operator emails in `super_users`. When `manage_url` is a different host, register that host's `/login.php` too, because sign-in uses the host you opened. `base_url` is the public cached host (`https://video.tsugi.org`). `manage_url` is the same app on `https://video-manage.tsugi.org`; leave that DNS record unproxied so Cloudflare does not cache it and the name shows the server address. Copied watch and embed links always use `base_url`. Omit `manage_url`, or set it to the same value, when there is only one host. When `manage_url` is a different host, that host is where sign-in, the dashboard, and the API are accepted. The public host serves watch, embed, playlist, and JSON Catalog responses only. Any other URL there says the server is read-only, unless `redirect_to` is set, in which case the public host redirects there. The public response never names the management host. Opening a watch or embed URL on the management host redirects to the public host.
3. Set `paths.required_mount` to `/Volumes/VideoDrive` on macOS or `/efs` on Ubuntu; this is checked on install, enqueue, worker startup, and publication. For local filesystem testing use `null`.
4. `php bin/install.php`; `php bin/doctor.php`.
5. `bash bin/install-hlsjs.sh` to install a local copy of hls.js (the player will not contact an external CDN).
6. Local development: `php -S localhost:8080 -t public public/router.php` and set `base_url` to `http://localhost:8080`. Visit that address and sign in. With Google configured, that is Google. With an empty client id, the page asks for an email and `dev_password`. A superuser email can approve a collection. Anyone else applies and waits.
7. Upload a short MP4 and run `php bin/worker.php` in another shell. Visit the completed watch/embed URL.
8. For production, configure the Apache example, DNS/HTTPS, access permissions, and cron. Serve ONLY `public/` plus the separate `/media/` Alias. Never publish `config.php` or work directories. When serving and admin are on two hosts, the Cloudflare proxy, cache rule, and request-header rule are in `deploy/cloudflare.md`.

### Ubuntu

`sudo bash bin/ubuntu.sh` installs the packages, Apache modules, tusd, Uppy, hls.js, and whisper.cpp. Run it as root. apt and Apache stay root, and the script uses `sudo -u www-data` for the files the site will own, including the application tree. Run it again any time. A piece that is already usable prints `name - check`. The run finishes with `php bin/doctor.php`. A piece this run had to add prints `name - installed`, `built`, `linked`, or `enabled`. tusd is the release binary, so no Go compiler is installed. Copy `config.example.php` to `config.php` and create the database from the comments in that file if you want the same run to create the tables. `paths.whisper` stays `whisper-cli`, and the model is `models/ggml-base.en.bin`. For `medium`, choose `medium`/`medium.en` and budget additional CPU time and RAM.

### macOS

`bash bin/macos.sh` checks Homebrew, PHP, FFmpeg, tusd, Uppy, hls.js, and whisper.cpp, installs what is missing, and finishes with `php bin/doctor.php`. When those checks pass and `tus.enabled` is on, tusd listens on the address in `config.php` (`127.0.0.1:1080` unless that is changed), and doctor then confirms that it is accepting connections. If `tus.enabled` is off, the run stops with `tusd - set tus.enabled in config.php` and does not launch it. A second run prints `tusd - check` and leaves the one that is listening alone. MAMP stays the web server. The lines match the Ubuntu installer: `name - check` when it is already there, and `installed`, `built`, `linked`, or `started` when this run had to add it. MySQL and the worker lock stay on the internal disk. `deploy/mac-launchd.plist.example` is an optional launchd schedule.

### PHP upload limits

Adjust `upload_max_filesize`, `post_max_size`, `max_execution_time`, `max_input_time`, and potentially Apache `LimitRequestBody` for API uploads that go through PHP. A video already in a collection folder can be queued without uploading it again.

Folder upload uses tus and does not go through those PHP limits. It stores files in the collection and does not encode them. `tus.enabled` turns it on. See `docs/browser-uploads.md`.

## JSON Catalog

Each collection has a public catalog at `{base_url}/watch/{collection}/catalog.json`. The content type is `application/feed+json`. Finished videos are listed in the same logical-key order as the collection playlist. An item's `url` is the embed link an author copies into a lesson. A collection with nothing ready to play has an empty `items` array. Queued, processing, and failed videos are left out. The catalog address stays the same as videos are added, removed, reordered, or replaced.

The Library page has a **JSON Catalog** link for the selected collection. Open it, or copy that URL into another application. The catalog title is the collection name. Item tags are the tags already stored from `media.yaml`. There is no collection description and no thumbnail, so those optional fields are omitted. Every property in the document is a JSON Feed field. A future Tsugi-only property would be grouped under `_tsugi` on the catalog or on an item, and that object is left out when it would be empty.

The document shape is a proposed way to use JSON Feed 1.1 for resource discovery. See [docs/json-catalog.md](docs/json-catalog.md). No login is required. Finished video is public, as it is for watch and embed.

```sh
curl -sS https://video.tsugi.org/watch/PY4E/catalog.json
```

## API

The dashboard calls `/api/` with the session cookie. curl uses the Bearer token or HTTP Basic admin credentials. A value that still starts with `CHANGE_ME` is rejected. The cookie is limited to collections that account administers. The token and the Basic password are one operator and can name any approved collection. Browser writes also require an allowed Origin when the request sends one. Never put the token or the admin password in a player page. When `manage_url` is a different host, call the API on that host. `https://video.tsugi.org/api/` is not served.

```sh
curl -H 'Authorization: Bearer YOUR_TOKEN' -H 'Content-Type: application/json' \
  -d '{"source":"lesson-01/lecture.mp4","title":"Lecture 1","collection":"PY4E","captions":true}' \
  https://video-manage.tsugi.org/api/jobs
curl -H 'Authorization: Bearer YOUR_TOKEN' \
  'https://video-manage.tsugi.org/api/jobs?collection=PY4E'
curl -H 'Authorization: Bearer YOUR_TOKEN' https://video-manage.tsugi.org/api/jobs/VIDEO_ID
curl -H 'Authorization: Bearer YOUR_TOKEN' -H 'Content-Type: application/json' -d '{}' \
  https://video-manage.tsugi.org/api/jobs/VIDEO_ID/retry
curl -H 'Authorization: Bearer YOUR_TOKEN' -F 'file=@lecture.mp4' -F 'title=Lecture 1' \
  -F 'collection=PY4E' -F 'captions=1' \
  https://video-manage.tsugi.org/api/uploads
```

`POST /api/jobs` queues a file that is already inside `{storage}/collections/{collection}/`. `source` is the path relative to that folder. The file stays where it is. An empty `title` uses the `title` from a `media.yaml` in that collection, then the file name. `collection` is required on an upload, on that queue call, and on `GET /api/jobs`. A list with no collection is rejected. The operator token may name any approved collection. A signed-in administrator may name only a collection they administer. Enqueueing consumes disk and CPU.

## Status and processing

Job stages are queued, probe, hls, audio, whisper, publish, completed/failed. Progress percent measures FFmpeg media-time during HLS conversion; Whisper presently shows its **stage** rather than numerical percent. A conversion can finish but fail during captions; a retry reruns the job. Per-job logs remain in work directory on failure and published directory on success.

## Media scan

The dashboard button Process media.yaml runs this scan on the selected collection and queues only videos that do not already have a job. It passes `--collection=NAME`. A name that is not that collection stops the scan before any video is queued. A command-line run without that flag places keys in the collection the yaml names. Pass the folder that holds `media.yaml` and the videos it names. Entry keys are paths relative to the `media.yaml` folder, such as `lesson-01-welcome/clip.m4v`, including files in subfolders. Also put a whisper vocabulary file (`*whisper-vocabulary*`) and a replacements file (`*whisper-replacements*`, lines of `incorrect => correct`) in that same folder or in a `whisper/` subfolder. A finished caption can sit at `captions/` with the same folders and file name as the video (`lesson-01/clip.m4v` uses `captions/lesson-01/clip.vtt`). `whisper/vtt/` is read the same way. That file is published as the captions and Whisper is not run. A video with no matching WebVTT is transcribed as before. A `media.yaml` one folder down is its own course. Absolute `media_root` and `whisper_root` paths from another machine are not followed. The fields this scan reads are in `docs/media-yaml.md`. `samples/course` is a small folder you can upload.

```sh
php bin/start-media-scan.php /path/to/this/folder
php bin/start-media-scan.php /path/to/this/folder --enqueue
php bin/start-media-scan.php /path/to/this/folder --enqueue --collection=PY4E
php bin/start-media-scan.php /path/to/this/folder --limit 1 --enqueue
```

A run only reports unless you pass `--enqueue`. It hashes each video and leaves queued, processing, completed, and failed jobs alone. With `--enqueue`, new files are copied into storage, placed on the collection and logical key from `media.yaml`, and keep that course's vocabulary prompt and replacement rules. A blank key uses the file's path under the collection, not the short name written next to a nested `media.yaml`. A matching `captions` file is copied in with the video and used as `captions.vtt`. The scan stores the SHA-256 of that file on the job and on the key being scanned. On a later run, a changed captions file is copied onto that key and the video is not encoded again. That copy does not change the captions stored with the video. A key that has not published its own captions still plays the captions stored with the video. Another collection can point at that video and publish captions for its own key. It cannot change the video itself. The collection that created the job keeps it. Whisper receives the vocabulary as `--prompt` only when that file is absent. After transcription, the replacement rules are applied to the caption text and timestamps are left unchanged. Prepared captions are published as they are. Cron starts the worker. A finished job starts the next worker, which stops if the lock is held or the queue is empty. A worker is not started from Apache, because an Apache restart kills that process and the ffmpeg it is running. The next cron run finds the lock free and a job left in processing, and runs that job again.

## Captions

A finished video has a Captions link on the dashboard and in the library. Upload a WebVTT file there. When the page is opened from a collection key, the upload belongs to that key. English replaces `captions.vtt`. Another language, such as `es`, is stored as `captions-es.vtt` and shown as its own player track. Uploading a language that is already present replaces that track. The cue times in the file are what the player uses. A `/watch/{collection}/{key}` page plays that key's captions when the key has its own, and otherwise plays the captions stored with the video. `/watch/{sha256}` plays the captions stored with the video.

## Security and operational notes

- Watch, embed, a collection playlist, a JSON Catalog, HLS, and caption files have no authentication. Finished video is public on purpose. The catalog lists only finished videos and does not include file paths, queue state, or errors.
- The dashboard, job logs, caption editing, and `/api/` require a signed-in account or the operator token. An account sees the collections it administers. The token sees all of them.
- No viewer analytics yet. Apache access logs may still collect IP addresses by default; configure retention according to your policy.
- Production should require HTTPS and set restrictive upload limits, a private admin path or additional IP restrictions, and rate limiting. The operator Basic password is acceptable only over HTTPS. Keep `api_token` on the server.
- Prefer running cron as a dedicated service account, not root. Give it access to config, storage, and MySQL; Apache must read media files and execute PHP.
- The current server is **single-host** and single-worker. `work` and `media` must be on the same filesystem for atomic rename. Pre-encoded files for a collection live in `{storage}/collections/{collection}/`. The worker reads those files in place. Deleting a file in the collection does not remove the published video. Deleting a job removes the published video and leaves the file in the collection.
- If a worker is killed or the machine reboots mid-job, the row stays in `processing` until the next cron run. That run holds the only worker lock, so the row has no live process. It queues the job and runs it again. The partial encode is discarded and the job starts over.
- External USB drive unplugging can lead to storage errors. Check mounts before starting the worker; see `docs/CURSOR_HANDOFF.md` for follow-up requirements.
- The ladder is the even heights in `video.heights` that are not taller than the source. A shorter video keeps its own height as the top rung instead of being scaled up. One compatible H.264/AAC size is stream-copied; a ladder is transcoded so the rungs share keyframe times. Videos already published stay as they are until they are encoded again.
- Browser video upload uses PHP temp space first, so large uploads require suitable PHP temp storage and limits.

## Upgrades

Stop uploads, media scans, and the worker before replacing this code. Sign in as a superuser and open Migrate. The steps are listed in order. Each one looks at the database and can be run again. The first adds `owner_collection` on a database that does not have it yet. The second assigns an owner only when the source path and the placements name one collection, and it does not change an owner that is already set. That step does not run unless the collections folder can be read, so a missing volume cannot hide a source path. The third step can still record a choice for a video that is still unowned. The fourth makes the column required, and it checks again that every video has an owner immediately before it changes the table. A new installation already has that schema, so those four steps are already done. Opening Migrate does not change the database, and it does not run the schema updates that the other pages apply. Start uploads and the worker again after the last step is done.

The collection that creates a video owns it. Another collection can add a key and cannot change the video or its metadata. That collection can publish captions for its own key. A failed encode stays with the collection that created it.

## Checks

```sh
composer install
composer phpstan
```

That uses whatever PHP is installed locally. GitHub Actions runs the same command on PHP 8.4 and 8.5. See `ci/README.md`.

## License

Copyright (C) 2026 Charles Severance. GNU Affero General Public License version 3 or any later version; see LICENSE. hls.js and whisper.cpp are separate upstream components and keep their own licenses.
