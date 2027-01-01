# media.yaml

Process media.yaml reads this file. Uploading a folder only stores it. The scan hashes each video the file names and queues a video that does not already have a job. A queued, processing, or failed job is left alone. A completed video is not encoded again. A captions file whose SHA-256 is not the one stored for that key is copied onto the key. A key that has not published its own captions still plays the captions stored with the video.

Put `media.yaml` next to the videos it names. A `media.yaml` one folder down is its own course. The scanner does not look deeper than that.

`samples/course` is a folder you can drop on the Bulk Upload tab. It has two short videos. One has a prepared caption. The other does not. Vocabulary and replacement rules stay in `whisper/`. The entries leave `collection` blank, so they use the collection you uploaded into. Scanning that folder on disk before the upload does not queue them, because a key still needs a collection.

```
media.yaml
lesson-01/about.mp4
lesson-01/features.mp4
captions/lesson-01/about.vtt
whisper/sample-whisper-vocabulary.txt
whisper/sample-whisper-replacements.txt
```

`captions/` is finished WebVTT. `whisper/` is the vocabulary and the replacement rules. One does not replace the other.

## Entries

`entries` is a mapping. Each key is the video path relative to the `media.yaml` folder, including a subfolder. The file has to be a video (`mp4`, `m4v`, `mov`, `webm`, `mkv`, `avi`, `mpg`, `mpeg`) inside that folder.

```yaml
entries:
  lesson-01/hello.mp4:
    title: Hello
    logical_key: lesson_01_hello
    tags: sample, hello
    description: |
      A short clip.
```

These fields are read:

| Field | Use |
| --- | --- |
| `title` | The title on the job, the library, and the player. A blank title uses the file name. |
| `description` | Stored on the job and shown with the video. A block after `\|` is the usual way to write more than one line. |
| `tags` | A comma-separated list, kept in the order written. Repeated tags are dropped. The library search matches them. |
| `logical_key` | The public key for this video inside its collection, such as `lesson_01_hello`. Letters, numbers, dots, underscores, and hyphens. A blank key is built from the path: the suffix is dropped, and every other character that is not a letter or number becomes an underscore, so `lesson-01/hello.mp4` becomes `lesson_01_hello`. |
| `collection` | Where the key is placed. Leave it out when the folder is uploaded into the collection you want. The scan then uses that collection. The dashboard passes the selected collection. A name that is not that collection stops the scan before any video is queued. |
| `sha256` | Compared with the file. A mismatch is a warning. The file is still queued. |
| `size` | Compared with the file length in bytes. A mismatch is a warning. The file is still queued. |

Any other key is ignored. That includes paths from another machine, playlist ids, and hosting ids. Absolute `media_root` and `whisper_root` values are not followed.

A key needs a collection. On an upload, the collection is the one selected in the dashboard, so the entry can leave `collection` blank.

## Course files

These sit at the top of the same file. They apply to every entry in it.

| Field | Use |
| --- | --- |
| `course_hint` | A short line of course words passed to Whisper as part of its prompt, when a video is transcribed. |
| `whisper_vocabulary` | File name of the vocabulary list, in the `whisper/` folder. One term per line. Blank lines and `#` comments are skipped. A name the file does not give is found when the file name contains `whisper-vocabulary`. A file next to `media.yaml` is also found. |
| `whisper_replacements` | File name of the replacement rules, in that same `whisper/` folder. Each line is `incorrect => correct`. Tabs are rejected. The file is found the same way, with `whisper-replacements` in the name. |

Whisper's prompt is short. Terms past the limit are skipped, starting at the end of the list. After a transcription, the replacement rules are applied to the caption text. Cue times are left as they are.

Prepared captions do not use the prompt or the rules. Those files are already finished.

## Captions

A WebVTT that mirrors the video is the caption track. `lesson-01/hello.mp4` uses `captions/lesson-01/hello.vtt`, next to the same `media.yaml`. Whisper is not run for that video. The job stores the SHA-256 of that file, and so does the key being scanned. Process media.yaml copies a changed file onto that key and leaves the encode and the captions stored with the video as they are. The collection that creates the job owns it. Another collection can add its own key and cannot change the title, description, or tags. It can publish captions for its own key. The first time, when no hash is stored, a file whose text already matches the track that key is playing is recorded and not written again. After a hash is stored, a different hash is copied onto the key and the captions time is updated. A key with no captions of its own keeps playing the captions stored with the video.

A course that already stores that mirror under `whisper/vtt/` is read the same way. When both files exist, `captions/` is the one that is used. The vocabulary and replacement files stay beside that tree, in `whisper/`.

The file has to be WebVTT, start with `WEBVTT`, and be at most 2 MB. A video with no matching file is transcribed.

`.srt` files and `.txt` transcripts in the folder are stored. The player uses the WebVTT.

## Shape

Indent with spaces. A tab is an error. `#` comments and blank lines are ignored. Quote a title that contains a colon. A multi-line description uses `|`.

```yaml
course_hint: Sample course
whisper_vocabulary: sample-whisper-vocabulary.txt
whisper_replacements: sample-whisper-replacements.txt
entries:
  lesson-01/hello.mp4:
    logical_key: lesson_01_hello
    title: Hello
    tags: sample
    description: |
      A short clip with a prepared caption.
```
