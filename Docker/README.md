# Docker

Two images. `tsugi-video:serve` is Apache and PHP, and it only plays video. `tsugi-video:manage` is that image plus FFmpeg, tusd, whisper.cpp, and the English `base` model. The worker container uses the manage image. MySQL is included, or point both images at a database you already run.

The app needs a database and files. The files are three directories, and this setup keeps them on two mounts:

| Mount | Container path | Directories |
| --- | --- | --- |
| Uploads | `/data/uploads` | `collections/`, `tus-staging/` |
| Published video | `/data/published` | `work/`, `media/` |
| Lock and job logs | `/var/www/video-server/var` | not video data |

`collections` is the upload tree. A spinning disk is a reasonable place for it. Partial folder uploads sit in `tus-staging` on that same mount, so a finished upload is a rename into the collection.

`work` is an encode in progress. `media` is the published HLS Apache serves at `/media/`. Publishing renames the finished `work` directory onto `media`. That rename only works when both directories are the same mount, so they share `/data/published`. Point that mount at one disk. Do not split `work` and `media` into two mounts. The encode will fail at the end.

The worker reads a collection file where it is and writes the encode on the published disk. Those two disks can be different filesystems.

An S3 mount for the finished chunks, with `work` left on a real disk, is the layout this app cannot do yet. Publish would have to copy. An S3 mount can be the whole published disk only when that mount can rename a directory from `work/` onto `media/`. Many of them cannot.

The worker lock and the job logs stay on `video-var`, a small volume on the Docker host. They do not go on the video disks.

## Start

From the repository root:

```sh
cp Docker/.env.example Docker/.env
docker compose -f Docker/docker-compose.yml up --build
```

Open <http://localhost:8081> and sign in as `dev@example.com` with the dev password (`dev`, until you change it). That address is a superuser, so it can approve a collection. Google is off until `VIDEO_GOOGLE_CLIENT_ID` is set. The address has to be a real email shape. `dev@localhost` is rejected.

<http://localhost:8080> is the public player. A dashboard URL there says the server is read-only. Watch and embed links use that host.

Change the passwords in `Docker/.env` before anything except your own machine can open the port. The bundled defaults are there so the first start has something to log in with.

The first MySQL start stores `VIDEO_MYSQL_PASSWORD` in the `video-mysql` volume. Changing the password in `.env` later does not change the user that volume already created. To start over, remove that volume.

## Disks

Leave `VIDEO_UPLOADS` and `VIDEO_PUBLISHED` unset and Compose uses two Docker volumes.

To put the files on real disks, set absolute host paths. Compose bind-mounts a path and uses a Docker volume for a name.

```sh
VIDEO_UPLOADS=/mnt/spinning
VIDEO_PUBLISHED=/mnt/video
```

Use the same path for both when one disk should hold everything. The container still sees two mounts, and each pair (`collections` with `tus-staging`, `work` with `media`) stays inside one of them, so the renames still work.

The process in the container is `www-data`, uid 33. A host directory mounted here has to be writable by that user. The manage entrypoint creates the four directories and gives them to uid 33. It will not create them on the container's own disk. If a required path is not a mount, that container exits. The serving container checks `/data/published` only.

## What is running

`serve` is the public player on port 8080. It mounts the published disk and the lock volume, and it does not have FFmpeg, Whisper, or tusd. `manage` is the dashboard and API on port 8081. It mounts the upload disk as well. `worker` is the same manage image. It encodes one job at a time, starts the next job when one finishes, and checks the queue every 60 seconds if nothing else woke it. When more than one collection has queued work, those collections take turns. One worker container is the encoder. Do not scale it.

To encode without waiting for that check:

```sh
docker compose -f Docker/docker-compose.yml exec -u www-data worker php bin/worker.php
```

`mysql` is private to the Compose network. The app reaches it as host `mysql`.

## Your own database

Remove the `mysql` service and the `depends_on` blocks, and set the DSN to a host the containers can reach:

```sh
VIDEO_MYSQL_DSN=mysql:host=10.1.2.3;port=3306;dbname=tsugi_video;charset=utf8mb4
VIDEO_MYSQL_USER=tsugi_video
VIDEO_MYSQL_PASSWORD=secret
```

Create the database and user first. The app creates the tables.

## Your own config.php

Mount a file at `/config/config.php` and the entrypoint uses it instead of writing one. It still has to use the container paths, because the Apache alias is fixed:

- `paths.storage` = `/data/published`
- `paths.collections` = `/data/uploads/collections`
- `paths.required_mount` = `/data/published`
- `tus.staging` = `/data/uploads/tus-staging`
- `paths.lock_file` = `/var/www/video-server/var/worker.lock`
- `tus.binary` = `/usr/local/bin/tusd`
- `tus.hook_url` = `http://127.0.0.1/api/tus/hook`

`www-data` has to be able to read the file. `hook_url` stays on port 80 inside the container even when `base_url` is a public URL with another port. `base_url` is an origin with no path. Both containers serve the app at `/`. On the serving container, leave `paths.collections` and `tus.staging` empty and leave `tus.enabled` false. That container does not mount the upload disk.

Outside Docker, an empty `paths.collections` keeps uploads at `{storage}/collections`, which is the previous layout.

## Folder upload

Set `VIDEO_TUS=1` and start again. The manage container runs tusd on `127.0.0.1:1080` and Apache proxies `/tus/` to it. The browser does not open that port. The serving container does not proxy it.

## Captions

`VIDEO_CAPTIONS` defaults to `1`. A job with captions extracts audio and runs Whisper with `/var/www/video-server/models/ggml-base.en.bin`. Set `VIDEO_CAPTIONS=0` to publish without transcription. A prepared WebVTT next to the video is used as-is, and Whisper is not run for that file. Process media.yaml again after that file changes and, when that collection owns the video, the new captions replace the published track. The video is not encoded again. `base.en` is the small English model. A larger one is a different file and more RAM, and this image does not download it.

## HTTPS

Apache in this container speaks HTTP. Put TLS on a proxy in front, and set `VIDEO_BASE_URL` to the public `https://` origin. The session cookie is marked Secure only when Apache itself sees HTTPS, which it does not behind that proxy.

## Environment

| Variable | Default | Purpose |
| --- | --- | --- |
| `VIDEO_PORT` | `8080` | Public player port |
| `VIDEO_MANAGE_PORT` | `8081` | Dashboard port |
| `VIDEO_BASE_URL` | `http://localhost:8080` | Public origin |
| `VIDEO_MANAGE_URL` | `http://localhost:8081` | Dashboard origin |
| `VIDEO_SUPER_USERS` | `dev@example.com` | Comma-separated |
| `VIDEO_DEV_PASSWORD` | `dev` | Dev login, used while Google is unset |
| `VIDEO_ADMIN_USER` | `admin` | Operator Basic auth |
| `VIDEO_ADMIN_PASSWORD` | `admin` | Operator Basic auth |
| `VIDEO_API_TOKEN` | `local-dev-token` | Bearer token |
| `VIDEO_MYSQL_DSN` | host `mysql`, database `tsugi_video` | App connection |
| `VIDEO_MYSQL_USER` | `tsugi_video` | App user |
| `VIDEO_MYSQL_PASSWORD` | `video` | App password |
| `MYSQL_ROOT_PASSWORD` | `root` | Bundled server only |
| `VIDEO_TUS` | `0` | `1` turns on folder upload |
| `VIDEO_CAPTIONS` | `1` | `0` skips Whisper |
| `VIDEO_THREADS` | `2` | ffmpeg threads |
| `VIDEO_UPLOADS` | Docker volume | Host path for the upload disk |
| `VIDEO_PUBLISHED` | Docker volume | Host path for work and media |
