# Folder uploads

The Bulk Upload tab can take a folder from the browser and store it in the collection that is already selected. That folder is `{storage}/collections/{collection}/`. There is no separate inbox directory. The name of the folder you drop is not stored. The folders inside it are. Before any bytes are sent, a file whose path is already in that folder at the same length is left out. A file of 2MB or smaller is also compared by SHA-256, and different contents are sent. That includes `media.yaml`. Upload everything without checking sends those files too. A file that is sent replaces the one at that path only after the upload finishes. A different length is a different file, so it is sent and replaces what was there. Files that are in the collection but not in this drop are left alone.

Nothing is encoded by the upload. The census on that page compares names and lengths, including keys this collection already places. Process media.yaml hashes each video and does not encode a video that already has a job. A changed captions file is copied onto that collection's key. A key that has not published its own captions still plays the captions stored with the video. Uploading the same video again is fine. Encoding it again is not.

Partial uploads live in `{storage}/tus-staging`, next to `collections` and not inside it. The scanner does not read that directory. A finished file is renamed into the collection. Staging is on the same disk as the collection so that rename does not become a copy. On the production host that disk is the EFS mount. Do not point staging at the root disk while collections are on EFS.

The browser talks to Apache. Apache proxies to tusd on `127.0.0.1`. The browser never opens the tusd port. tusd does not encode, transcribe, or write the queue.

`tus.enabled` defaults to off. The Bulk Upload tab shows the folder drop only while tusd is accepting connections on `tus.listen`. With tus off, or with tusd stopped, that drop is not shown. The Files tab has its own one-file upload into the folder that is open. That upload does not use tusd and does not queue the file. Create folder there does not use tusd either.

## What can be stored

Video files (`mp4`, `m4v`, `mov`, `webm`, `mkv`, `avi`, `mpg`, `mpeg`), `media.yaml`, `.txt` sidecars such as a whisper vocabulary or replacements file, and caption files (`.vtt`, `.srt`). Anything else in the folder is skipped. The folder `caption-sources` is skipped, including when that is the folder you drop. A path that climbs out of the collection is rejected.

Process media.yaml looks for a WebVTT that mirrors the video: `lesson-01/clip.m4v` uses `captions/lesson-01/clip.vtt`, next to the `media.yaml` for that course. When that file is present it is published as the captions and Whisper is not run. A video with no matching file is transcribed. A course that already keeps those files in `whisper/vtt` is read the same way. Vocabulary and replacement files stay in the `whisper/` folder. `.srt` and the `.txt` transcripts are stored with the folder. The player uses the WebVTT. The fields `media.yaml` uses are in `docs/media-yaml.md`. `samples/course` is a small folder you can drop here.

## macOS and MAMP

MAMP is already serving this app at the `base_url` in `config.php`, including a prefix such as `/tsugi-video` and a port such as `8888`.

1. In `config.php`, set `tus.enabled` to `true`. Leave `listen` at `127.0.0.1:1080` unless that port is taken. Leave `staging` empty to use `{storage}/tus-staging`.

2. Install what is missing and start tusd. Intel and Apple Silicon use different archives. The script picks from `uname`. A Go compiler is not required.

   ```sh
   bash bin/macos.sh
   ```

   That writes `var/tusd/tusd` if it is not there, then listens on `127.0.0.1:1080` unless something already has that port. `bash bin/install-tusd.sh` installs only the binary. A second run prints `tusd - check` and leaves the process that is already listening alone.

3. Turn on Apache's proxy modules. In MAMP's `httpd.conf` the lines are often commented:

   ```
   LoadModule proxy_module modules/mod_proxy.so
   LoadModule proxy_http_module modules/mod_proxy_http.so
   LoadModule headers_module modules/mod_headers.so
   ```

4. The app's root `.htaccess` proxies `/tus/` to `127.0.0.1:1080`, which is the default `tus.listen`. That is enough for MAMP. A 404 page from Apache means that rule is not in effect. `ProxyPass` is ignored in `.htaccess`. If you would rather proxy in the MAMP server config, for an app at `http://localhost:8888/tsugi-video` the path is `/tsugi-video/tus/`:

   ```
   ProxyPreserveHost On
   ProxyPass /tsugi-video/tus/ http://127.0.0.1:1080/tsugi-video/tus/
   ProxyPassReverse /tsugi-video/tus/ http://127.0.0.1:1080/tsugi-video/tus/
   RequestHeader unset X-Forwarded-Proto
   RequestHeader unset X-Forwarded-Host
   LimitRequestBody 0
   ProxyTimeout 600
   Timeout 600
   ```

   The `RequestHeader unset` lines drop a host the browser or another proxy already set. mod_proxy then adds it once. Setting `X-Forwarded-Host` yourself makes tusd advertise the host twice and the upload fails. If MAMP's `RequestReadTimeout` gives up on a slow chunk, raise it. A 32 MiB chunk on a slow link needs more than a few seconds. Restart Apache after a change to `httpd.conf`. The `.htaccess` proxy does not need a restart.

5. The script in step 2 leaves tusd running in the background and writes `var/tusd.log`. To watch it in this terminal instead, stop that process and run:

   ```sh
   php bin/tusd.php
   ```

   It prints the public path and the staging directory. `php bin/doctor.php` should report the binary.

6. Sign in, pick a collection, and drop a folder. Then Process media.yaml.

`php -S` cannot proxy to tusd. Use MAMP for this.

## Ubuntu and Apache

The same PHP decides the collection, the path, and the move. `sudo bash bin/ubuntu.sh` installs the Linux tusd binary along with the rest of the host. `bash bin/install-tusd.sh` installs only that binary. Either one writes `var/tusd/tusd`. A Go compiler is not required.

Run it as the Apache user so both can read staging and write the collection:

```sh
sudo cp deploy/tusd.service.example /etc/systemd/system/tusd.service
sudo systemctl daemon-reload
sudo systemctl enable --now tusd
```

Edit the paths in the unit first. `www-data` has to be able to read `config.php`.

Enable the modules and the proxy. The commented block in `deploy/apache.conf.example` is the production shape. On a host whose public path is `/tus/` (no install prefix):

```
ProxyPreserveHost On
ProxyPass /tus/ http://127.0.0.1:1080/tus/
ProxyPassReverse /tus/ http://127.0.0.1:1080/tus/
RequestHeader unset X-Forwarded-Proto
RequestHeader unset X-Forwarded-Host
LimitRequestBody 0
ProxyTimeout 600
Timeout 600
```

HTTPS stops at Apache. tusd speaks plain HTTP on localhost. Put the proxy on the management host. The public cached host does not serve the API or the upload.

`tus.hook_url` can stay empty. tusd then calls `https://127.0.0.1/.../api/tus/hook` and skips certificate name checks for that loopback call. The vhost Apache picks for `127.0.0.1` has to be this app. If it is not, set `hook_url` to `https://video-manage.tsugi.org/api/tus/hook` and make that name resolve to `127.0.0.1` on the server (so the connection is still loopback). The hook refuses every caller that is not loopback, and it refuses a request that does not carry the server's hook key. The key is not sent to the browser.

Staging and the collection directory need to be writable by `www-data`. They are mode `0770` for collection folders. Staging is created mode `0777` because tusd and PHP may briefly be different users on a dev machine. The files are not under the document root. After a file lands in the collection it is mode `0644`.

A daily cron is the backstop for a move that failed after the bytes were stored, and it deletes unfinished uploads older than `partial_hours` (168 by default, a week):

```
0 4 * * * www-data php /var/www/video-server/bin/tus-recover.php
```

## Chunks and Cloudflare

The defaults are 32 MiB chunks and 3 files at a time (`chunk_bytes` and `concurrent`). The management host is meant to stay DNS-only, so Cloudflare's proxy timeout does not sit on the upload. If that host is proxied anyway, keep chunks at 32 MiB so one request finishes inside Cloudflare's 100 second limit on a normal connection, and do not turn the chunk size up to the whole file.

## Resume

Closing the laptop and coming back continues a partial file. Reloading the page and choosing the same files again continues them too. The browser remembers an upload by the host, the signed-in person, the collection, and the file. The same file sent to two collections is two uploads. After a restart the browser may ask you to pick the original files again. Files larger than about 10 MiB are not kept in the browser's database. Picking them again is what resumes them.

## Troubleshooting

`php bin/tusd.php` says the binary is missing. Run `bash bin/install-tusd.sh`.

The dashboard says it could not start the upload. `tus.enabled` is off, the account does not own the collection, or `api_token` is still a `CHANGE_ME` placeholder.

The dashboard reports a 404, or a network error, at the start of a file. Apache is answering `/tus/` itself instead of proxying to tusd. The root `.htaccess` rule does that proxy for the default `127.0.0.1:1080`. A `ProxyPass` in the server config has to use the same trailing slash as tusd's base path. Restart Apache after enabling `proxy_http` or editing that config.

The tusd log shows `UploadCreated` and then the staging file stays empty. Look at the `url=` in that line. A host like `localhost:8888, localhost:8888` means `X-Forwarded-Host` was added twice, so the browser has nowhere to send the bytes. The `.htaccess` proxy lets mod_proxy set that header once. Remove the stuck file from the upload list and drop it again.

An upload runs and then the file is not in the collection. Read the tusd terminal. The hook has to reach Apache on this machine. `php bin/tus-recover.php` moves a finished staging file that already passed the ownership check, and prints how many it moved.

A second drop of the same folder leaves files that still have the same name and length. A file of 2MB or smaller is sent when its contents differ. Upload everything without checking replaces those paths too. Files that are not in the drop stay where they were.

`php bin/tus-self-check.php` checks path rejection and the rename into a temporary directory. It does not talk to MySQL or to a real collection.
