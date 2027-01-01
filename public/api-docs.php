<?php
// API examples. Playback pages are public; these calls are not.

require_once dirname(__DIR__) . '/src/bootstrap.php';

$base = api_base_url();
$play = public_base_url();
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Video Server · API</title>
    <?php favicon_tags(); ?>
    <link rel="stylesheet" href="<?= e(url_path('/assets/style.css')) ?>?v=<?= (int) filemtime(__DIR__ . '/assets/style.css') ?>">
    <style>
        .example{background:#101820;border-radius:10px;overflow:hidden;margin:10px 0 8px}
        .tabs{display:flex;gap:2px;padding:8px 8px 0;background:#1b2836}
        .tabs button{background:transparent;color:#c5d0dc;border-radius:6px 6px 0 0;padding:6px 12px;font-size:.85rem}
        .tabs button[aria-selected=true]{background:#101820;color:#fff}
        .example pre{margin:0;padding:14px 16px;color:#e7eef6;font:13px/1.5 ui-monospace,SFMono-Regular,Menlo,monospace;overflow:auto}
        .example code{font:inherit;white-space:pre}
        nav a{margin-right:12px}
    </style>
</head>
<body>
<main>
    <header>
        <h1>Video Server API</h1>
        <a href="<?= e(url_path('/')) ?>">Dashboard</a>
    </header>

    <section>
        <p>Every <code>/api/</code> call needs the admin user and password, or a Bearer token from <code>config.php</code>. These examples use the token. curl and Python do not send an Origin header, which is what the write check expects. A browser on another site cannot call the write endpoints with the admin password. When <code>manage_url</code> is a different host, open these examples on that host. The public host serves watch pages, embed pages, collection playlists, and JSON Catalogs only.</p>
        <p>The API queues work. Cron starts the worker. A request handled by Apache does not start one, because an Apache restart would kill it. The same file uploaded again is the same job. A new file uploaded with an existing collection and logical key becomes the video at that key after that encode finishes. Until then the finished video already at that key keeps playing.</p>
        <nav>
            <a href="#setup">Setup</a>
            <a href="#list">List</a>
            <a href="#one">One job</a>
            <a href="#upload">Upload</a>
            <a href="#import">Server path</a>
            <a href="#captions">Captions</a>
            <a href="#suggest">Names</a>
            <a href="#catalog">Collections</a>
            <a href="#log">Log</a>
            <a href="#retry">Retry</a>
            <a href="#poke">Poke</a>
            <a href="#delete">Delete</a>
            <a href="#play">Watch</a>
        </nav>
    </section>

    <section id="setup">
        <h2>Setup</h2>
        <p>Set the base URL and token once. Later examples assume these names exist. <code>call</code> returns JSON, or the raw text of the worker log.</p>
        <?php example(
            <<<SH
            BASE="$base"
            TOKEN="YOUR_TOKEN"
            SH,
            <<<'PY'
            import json
            import urllib.request

            BASE = "BASE_URL"
            TOKEN = "YOUR_TOKEN"

            def call(method, path, body=None, content_type=None):
                headers = {"Authorization": f"Bearer {TOKEN}"}
                if content_type:
                    headers["Content-Type"] = content_type
                request = urllib.request.Request(
                    BASE + path, data=body, headers=headers, method=method
                )
                with urllib.request.urlopen(request) as response:
                    payload = response.read().decode()
                    if "json" in response.headers.get("Content-Type", ""):
                        return json.loads(payload)
                    return payload
            PY
        ); ?>
    </section>

    <section id="list">
        <h2>List jobs</h2>
        <p><code>GET /api/jobs</code> returns one collection. <code>collection</code> is required. Leave it out and the call is rejected. <code>limit</code> and <code>offset</code> page through that collection, at most 200 at a time. <code>q</code> searches the title, filename, collection, logical key, tags, and any part of the SHA-256. <code>sort</code> is <code>key</code>, <code>created</code>, <code>title</code>, <code>collection</code>, <code>status</code>, or <code>views</code>, and <code>dir</code> is <code>asc</code> or <code>desc</code>. <code>key</code> is the logical key in that collection. It runs ascending when <code>dir</code> is left out. The other sorts run descending. <code>views</code> counts plays. <code>last_viewed_at</code> is when the latest play was recorded, or null when none has been recorded. The player records both with <code>POST /watch/{id}/view</code>, the only POST the public host accepts. <code>display_title</code> is the title, or the filename when the title is blank. <code>counts</code> is that collection's queue, not just this page. A signed-in administrator can name a collection they administer. The operator token can name any approved collection.</p>
        <?php example(
            <<<'SH'
            curl -sS -H "Authorization: Bearer $TOKEN" \
              "$BASE/api/jobs?collection=PY4E"
            SH,
            <<<'PY'
            jobs = call("GET", "/api/jobs?collection=PY4E")
            for job in jobs["jobs"]:
                print(job["id"], job["status"], job["title"])
            PY
        ); ?>
    </section>

    <section id="one">
        <h2>Read one job</h2>
        <p><code>GET /api/jobs/{id}</code>. The id is the SHA-256 of the original file. <code>source_path</code> is not included.</p>
        <?php example(
            <<<'SH'
            curl -sS -H "Authorization: Bearer $TOKEN" \
              "$BASE/api/jobs/$ID"
            SH,
            <<<'PY'
            job = call("GET", "/api/jobs/" + job_id)
            print(job["status"], job["stage"], job["progress"], job["log_line"])
            PY
        ); ?>
    </section>

    <section id="upload">
        <h2>Upload a file</h2>
        <p><code>POST /api/uploads</code> as multipart form data. <code>collection</code> is required. <code>logical_key</code> is optional. Leave it out and a <code>logical_key</code> in <code>media.yaml</code> for that file name is used. When the catalog has none, the file's base name is the key, without its suffix. A directory in the upload name is ignored, and any other character that is not a letter or number becomes an underscore, so <code>ABC-123.m4v</code> becomes <code>ABC_123</code>. A key you send can also use dots and hyphens, as in <code>01_02_Intro</code>. Omit <code>captions</code> to skip Whisper. The file is stored in that collection's folder. A finished copy of the same bytes comes back with <code>status</code> <code>completed</code> instead of being queued again.</p>
        <?php example(
            <<<'SH'
            curl -sS -H "Authorization: Bearer $TOKEN" \
              -F "file=@00-01-Intro.m4v" \
              -F "title=Intro" \
              -F "collection=PY4E" \
              -F "logical_key=01_02_Intro" \
              -F "captions=1" \
              "$BASE/api/uploads"
            SH,
            <<<'PY'
            import mimetypes
            import uuid

            path = "00-01-Intro.m4v"
            filename = path.rsplit("/", 1)[-1]
            mime = mimetypes.guess_type(filename)[0] or "application/octet-stream"
            boundary = uuid.uuid4().hex

            def field(name, value):
                return (
                    f"--{boundary}\r\n"
                    f'Content-Disposition: form-data; name="{name}"\r\n\r\n'
                    f"{value}\r\n"
                ).encode()

            body = b"".join([
                field("title", "Intro"),
                field("collection", "PY4E"),
                field("logical_key", "01_02_Intro"),
                field("captions", "1"),
                (
                    f"--{boundary}\r\n"
                    f'Content-Disposition: form-data; name="file"; filename="{filename}"\r\n'
                    f"Content-Type: {mime}\r\n\r\n"
                ).encode(),
                open(path, "rb").read(),
                f"\r\n--{boundary}--\r\n".encode(),
            ])
            job = call("POST", "/api/uploads", body, f"multipart/form-data; boundary={boundary}")
            print(job["id"], job["placements"])
            PY
        ); ?>
    </section>

    <section id="import">
        <h2>Enqueue a file already in a collection</h2>
        <p>When the collection has a <code>media.yaml</code>, that same <code>GET</code> includes <code>census</code>. <code>new</code> is videos named in <code>media.yaml</code> that have no queued, processing, or completed job at that path with the same length, and whose logical key is not already placed in this collection on a job of that same length. <code>missing</code> is names with no file. It compares names and lengths and does not read the video. Two different files of the same length look the same until Process hashes them. <code>POST /api/collections/{collection}/files</code> stores a file in that collection and does not queue it. Send the file as <code>file</code>. An optional <code>path</code> is the folder it lands in, and that folder has to already exist. Leave <code>path</code> out and the file is stored at the top of the collection. A video, <code>media.yaml</code>, a text sidecar, or a caption file is accepted. The file then appears in <code>GET /api/collections/{collection}/files</code> until a video has a job or this collection already places that key on a job of the same length. <code>POST /api/jobs</code> queues a video that is already under <code>collections/{collection}/</code>. <code>source</code> is the path relative to that folder. The file stays where it is. <code>logical_key</code> is optional. A key you send is used as given. Leave it out and a <code>logical_key</code> in <code>media.yaml</code> for that path is used. When the catalog has none, the key is that path without its suffix, with every other non-letter and non-number turned into an underscore, so <code>XYZ123/ABC-123.m4v</code> becomes <code>XYZ123_ABC_123</code>. An empty <code>title</code> uses the title from <code>media.yaml</code> when that file names the video, otherwise the file name. Copying a file into the folder does not queue it.</p>
        <p><code>POST /api/collections/{collection}/queue</code> starts a scan of <code>media.yaml</code> in that collection and returns immediately. A JSON <code>path</code> names one <code>media.yaml</code>, and the scan uses that file's folder. Leave <code>path</code> out to scan the collection. <code>GET</code> the same path for <code>running</code> and the scan output. A queued, processing, or failed job is left alone. A completed video is not encoded again. A captions file with a different SHA-256 is copied onto that collection's key. A key that has not published its own captions still plays the captions stored with the video. Another collection can add a key and cannot change the video. The collection that created the job keeps it. This is the same scan as <code>php bin/start-media-scan.php collections/{collection} --enqueue</code>.</p>
        <p>When <code>tus.enabled</code> is on and tusd is listening, the Bulk Upload tab shows a folder drop. The files land in the collection that is already selected and are not queued. The <code>caption-sources</code> folder is not stored. If tusd is not listening, the drop is not shown. The Files tab uploads one file into the folder that is open and does not queue it. <code>POST /api/collections/{collection}/folders</code> with <code>{"path":"lesson-01/captions"}</code> creates that folder. The parent folder has to already exist. Process media.yaml is still what encodes a folder upload. <code>/api/tus/hook</code> is called by tusd on this machine. It is not a curl endpoint. See <code>docs/browser-uploads.md</code>.</p>
        <p>The same <code>GET</code> includes <code>stored</code>, every file in the collection folder, including videos that already have a job. <code>path</code> asks for one folder, returned as <code>folder</code>. Each entry has <code>job</code>, <code>job_state</code>, and <code>job_id</code>. <code>job_id</code> is set for a completed video. A video is None, Queued, Processing, Completed, Failed, or Changed. A key already placed in this collection counts as that job. Changed means the file's length does not match its job. A folder is Queued, Processing, or Has jobs. <code>GET /api/collections/{collection}/file?path=lesson-01/captions.srt</code> shows a text file such as yaml, txt, srt, or vtt. A video, or <code>download=1</code>, is sent as a download. <code>DELETE /api/collections/{collection}/files</code> with <code>{"path":"lesson-01/lecture.mp4"}</code> removes that file. <code>{"path":"lesson-01","folder":true}</code> removes that folder and everything inside it. A published video stays. A file a queued or processing job is using is left in place.</p>
        <?php example(
            <<<'SH'
            curl -sS -H "Authorization: Bearer $TOKEN" \
              -H "Content-Type: application/json" \
              -d '{"source":"lesson-01/lecture.mp4","title":"Lecture 1","collection":"DJ4E","logical_key":"02_03_Lesson","captions":true}' \
              "$BASE/api/jobs"
            SH,
            <<<'PY'
            body = json.dumps({
                "source": "lesson-01/lecture.mp4",
                "title": "Lecture 1",
                "collection": "DJ4E",
                "logical_key": "02_03_Lesson",
                "captions": True,
            }).encode()
            job = call("POST", "/api/jobs", body, "application/json")
            PY
        ); ?>
    </section>

    <section id="captions">
        <h2>Upload captions</h2>
        <p><code>POST /api/jobs/{id}/captions</code> as multipart form data on a published video. <code>language</code> is a 2 or 3 letter code. <code>en</code> replaces <code>captions.vtt</code>. Any other code is saved as <code>captions-es.vtt</code> and becomes another track on the same video. The file must be WebVTT and at most 2 MB. <code>collection</code> and <code>key</code> publish the track on that key. Leave them out to change the captions stored with the video. <code>DELETE /api/jobs/{id}/captions/{language}</code> removes that track. The same <code>collection</code> and <code>key</code> choose the key.</p>
        <?php example(
            <<<'SH'
            curl -sS -H "Authorization: Bearer $TOKEN" \
              -F "language=es" \
              -F "file=@captions-es.vtt" \
              "$BASE/api/jobs/$ID/captions"
            curl -sS -X DELETE -H "Authorization: Bearer $TOKEN" \
              -H "Content-Type: application/json" \
              "$BASE/api/jobs/$ID/captions/es"
            SH,
            <<<'PY'
            import uuid

            path = "captions-es.vtt"
            boundary = uuid.uuid4().hex

            def field(name, value):
                return (
                    f"--{boundary}\r\n"
                    f'Content-Disposition: form-data; name="{name}"\r\n\r\n'
                    f"{value}\r\n"
                ).encode()

            body = b"".join([
                field("language", "es"),
                (
                    f"--{boundary}\r\n"
                    f'Content-Disposition: form-data; name="file"; filename="captions-es.vtt"\r\n'
                    f"Content-Type: text/vtt\r\n\r\n"
                ).encode(),
                open(path, "rb").read(),
                f"\r\n--{boundary}--\r\n".encode(),
            ])
            tracks = call("POST", "/api/jobs/" + job_id + "/captions", body, f"multipart/form-data; boundary={boundary}")
            print(tracks["tracks"])
            call("DELETE", "/api/jobs/" + job_id + "/captions/es", b"{}", "application/json")
            PY
        ); ?>
    </section>

    <section id="suggest">
        <h2>Look up collection and key names</h2>
        <p><code>GET /api/collections?q=py</code> and <code>GET /api/keys?collection=PY4E&amp;q=01</code> return at most eight prefix matches. These are the lists the upload form uses. <code>GET /api/keys?collection=PY4E&amp;key=01_02_Intro</code> looks up that exact key. <code>placement</code> is the video it points at now, or <code>null</code>. Queuing a different file with that key makes the new file the video at the key.</p>
        <?php example(
            <<<'SH'
            curl -sS -H "Authorization: Bearer $TOKEN" \
              --get "$BASE/api/collections" --data-urlencode "q=py"
            curl -sS -H "Authorization: Bearer $TOKEN" \
              --get "$BASE/api/keys" \
              --data-urlencode "collection=PY4E" --data-urlencode "q=01"
            SH,
            <<<'PY'
            from urllib.parse import urlencode

            collections = call("GET", "/api/collections?" + urlencode({"q": "py"}))
            keys = call("GET", "/api/keys?" + urlencode({"collection": "PY4E", "q": "01"}))
            print(collections["collections"], keys["keys"])
            PY
        ); ?>
    </section>

    <section id="catalog">
        <h2>List collections</h2>
        <p><code>GET /api/collections</code> with no <code>q</code> returns every collection name. <code>GET /api/collections/{collection}</code> returns every logical key in that collection and the video it points at. <code>next_job_id</code> is a replacement that is still encoding, or null. An unknown collection is 404. The name match ignores capitalization.</p>
        <?php example(
            <<<'SH'
            curl -sS -H "Authorization: Bearer $TOKEN" \
              "$BASE/api/collections"
            curl -sS -H "Authorization: Bearer $TOKEN" \
              "$BASE/api/collections/PY4E"
            SH,
            <<<'PY'
            from urllib.parse import quote

            names = call("GET", "/api/collections")
            print(names["collections"])
            course = call("GET", "/api/collections/" + quote("PY4E"))
            for item in course["items"]:
                print(item["logical_key"], item["status"], item["title"])
            PY
        ); ?>
    </section>

    <section id="log">
        <h2>Read the worker log</h2>
        <p><code>GET /api/jobs/{id}/log</code> is plain text, the same file as <code>var/logs/{id}.log</code>. The response is 404 until the worker has written a line.</p>
        <?php example(
            <<<'SH'
            curl -sS -H "Authorization: Bearer $TOKEN" \
              "$BASE/api/jobs/$ID/log"
            SH,
            <<<'PY'
            print(call("GET", "/api/jobs/" + job_id + "/log"))
            PY
        ); ?>
    </section>

    <section id="retry">
        <h2>Retry a failed job</h2>
        <p><code>POST /api/jobs/{id}/retry</code>. Only a job whose status is <code>failed</code>. Send a JSON content type. A job left in <code>processing</code> is not retried here.</p>
        <?php example(
            <<<'SH'
            curl -sS -X POST -H "Authorization: Bearer $TOKEN" \
              -H "Content-Type: application/json" \
              -d '{}' \
              "$BASE/api/jobs/$ID/retry"
            SH,
            <<<'PY'
            job = call("POST", "/api/jobs/" + job_id + "/retry", b"{}", "application/json")
            PY
        ); ?>
    </section>

    <section id="poke">
        <h2>Poke the worker</h2>
        <p><code>POST /api/worker/poke</code> asks a worker to start and returns immediately. From Apache it does not start a process. Cron does. A poke from the command line starts one worker. If a worker is already running, the new process sees the lock and exits. If the queue is empty, it exits after reporting that. Send a JSON content type. <code>queued</code> is how many jobs were waiting at the moment of the poke.</p>
        <?php example(
            <<<'SH'
            curl -sS -X POST -H "Authorization: Bearer $TOKEN" \
              -H "Content-Type: application/json" \
              -d '{}' \
              "$BASE/api/worker/poke"
            SH,
            <<<'PY'
            print(call("POST", "/api/worker/poke", b"{}", "application/json"))
            PY
        ); ?>
    </section>

    <section id="delete">
        <h2>Delete a job</h2>
        <p><code>DELETE /api/jobs/{id}</code> removes the original, the rendered files, the queue row, the log, and any collection key that points at it. Send a JSON content type. Deleting a job that is <code>processing</code> returns 409.</p>
        <?php example(
            <<<'SH'
            curl -sS -X DELETE -H "Authorization: Bearer $TOKEN" \
              -H "Content-Type: application/json" \
              "$BASE/api/jobs/$ID"
            SH,
            <<<'PY'
            print(call("DELETE", "/api/jobs/" + job_id, b"{}", "application/json"))
            PY
        ); ?>
    </section>

    <section id="play">
        <h2>Watch and embed</h2>
        <p>Playback URLs are public. <code>watch_url</code> and <code>embed_url</code> on the job always address that exact file. Each entry in <code>placements</code> addresses the collection and key, and follows whatever video you upload to that key next.</p>
        <p><code><?= e($play) ?>/watch/PY4E</code> is the collection playlist. Finished videos are listed by logical key. Choosing a title plays that video in the page. <code><?= e($play) ?>/watch/PY4E.json</code> is the same list. Each video has its <code>logical_key</code>, <code>embed_url</code>, and the job columns: <code>id</code>, <code>title</code>, <code>description</code>, <code>tags</code>, <code>display_title</code>, <code>original_name</code>, <code>status</code>, <code>stage</code>, <code>progress</code>, <code>duration</code>, <code>captions</code>, <code>error</code>, <code>created_at</code>, <code>started_at</code>, <code>finished_at</code>, <code>updated_at</code>, <code>views</code>, and <code>last_viewed_at</code>. <code>tags</code> is the list of comma-separated tags from <code>media.yaml</code>. A browser on another site can read the JSON. An unknown collection is 404.</p>
        <p><code><?= e($play) ?>/watch/PY4E/catalog.json</code> is the collection's JSON Catalog. The content type is <code>application/feed+json</code>. It is a JSON Feed 1.1 document used for resource discovery, described in <code>docs/json-catalog.md</code>. The fields it returns are JSON Feed fields. A Tsugi-only property would be under <code>_tsugi</code>, which is omitted while there is nothing to put there. Finished videos are in the same logical-key order. Each item's <code>id</code> and <code>url</code> are the embed link an author copies into a lesson. <code>content_text</code> is the description, or an empty string. <code>tags</code> is included when the video has tags. A collection with no finished videos has an empty <code>items</code> array. Queued, processing, and failed videos are left out. No login is required. An unknown collection is 404. The Library page links to this URL for the selected collection.</p>
        <?php example(
            <<<SH
            curl -sS -D - "$play/watch/PY4E/catalog.json"
            SH,
            <<<PY
            import json
            import urllib.request

            with urllib.request.urlopen("$play/watch/PY4E/catalog.json") as response:
                catalog = json.load(response)
            print(response.headers.get("Content-Type"))
            for item in catalog["items"]:
                print(item["title"], item["url"])
            PY
        ); ?>
        <?php example(
            <<<SH
            curl -sS "$play/watch/PY4E.json"
            SH,
            <<<PY
            import json
            import urllib.request

            with urllib.request.urlopen("$play/watch/PY4E.json") as response:
                playlist = json.load(response)
            for video in playlist["videos"]:
                print(video["logical_key"], video["title"], video["embed_url"])
            PY
        ); ?>
        <?php example(
            <<<SH
            curl -sS -H "Authorization: Bearer \$TOKEN" "\$BASE/api/jobs/\$ID"
            # watch_url is the file. placements[].watch_url is the collection key.
            # $play/watch/PY4E/01_02_Intro
            # $play/embed/PY4E/01_02_Intro
            SH,
            <<<'PY'
            job = call("GET", "/api/jobs/" + job_id)
            print(job["watch_url"])
            for place in job["placements"]:
                print(place["collection"], place["logical_key"], place["watch_url"])
            PY
        ); ?>
        <p class="muted">Writes return 400 for a bad name or path, 409 when a file is already processing or a delete or retry is not allowed, 413 when the upload is over the configured limit, and 401 when the token or password is wrong.</p>
    </section>
</main>
<script>
const stored = localStorage.getItem('api-doc-lang') || 'curl';
function show(lang) {
    localStorage.setItem('api-doc-lang', lang);
    document.querySelectorAll('.example').forEach(example => {
        example.querySelectorAll('[data-lang]').forEach(button => {
            const on = button.dataset.lang === lang;
            button.setAttribute('aria-selected', on ? 'true' : 'false');
        });
        example.querySelectorAll('[data-pane]').forEach(pane => {
            pane.hidden = pane.dataset.pane !== lang;
        });
    });
}
document.querySelectorAll('.example [data-lang]').forEach(button => {
    button.addEventListener('click', () => show(button.dataset.lang));
});
show(stored);
</script>
</body>
</html>
<?php
function example(string $curl, string $python): void
{
    global $base;
    $python = str_replace('BASE_URL', $base, $python);
    echo '<div class="example">';
    echo '<div class="tabs" role="tablist">';
    echo '<button type="button" data-lang="curl" aria-selected="true">curl</button>';
    echo '<button type="button" data-lang="python" aria-selected="false">Python</button>';
    echo '</div>';
    echo '<pre data-pane="curl"><code>' . e(trim($curl)) . '</code></pre>';
    echo '<pre data-pane="python" hidden><code>' . e(trim($python)) . '</code></pre>';
    echo '</div>';
}
