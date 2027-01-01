<?php

require_once __DIR__ . '/SchemaCase.php';

/**
 * Captions can belong to a collection key. A key with none of its own still
 * plays the captions stored with the video.
 */
class PlacementCaptionTest extends SchemaCase
{
    /** @var list<string> */
    private array $dirs = [];

    protected function tearDown(): void
    {
        foreach (['PY4E', 'OTHER'] as $collection) {
            foreach (['intro', 'review', 'week_2'] as $key) {
                $dir = placement_caption_dir($collection, $key);
                if (is_dir($dir)) {
                    $this->removeTree($dir);
                }
            }
        }
        foreach (array_reverse($this->dirs) as $dir) {
            if (is_dir($dir)) {
                $this->removeTree($dir);
            }
        }
        $this->dirs = [];
        parent::tearDown();
    }

    public function testAKeyWithoutItsOwnCaptionsPlaysTheJobCaptions(): void
    {
        $id = $this->publishedJob('fallback-bytes', "WEBVTT\n\njob captions\n");
        assign_placement($id, 'PY4E', 'intro');

        $playback = playback_captions($id, 'PY4E', 'intro');

        $this->assertFalse($playback['own']);
        $this->assertSame(['en'], array_column($playback['tracks'], 'language'));
        $this->assertStringContainsString('/media/', $playback['tracks'][0]['href']);
        $this->assertTrue(published_caption_text_matches($id, "WEBVTT\n\njob captions\n"));
    }

    public function testAnotherCollectionCanPublishCaptionsForItsOwnKey(): void
    {
        $id = $this->publishedJob('shared-bytes', "WEBVTT\n\njob captions\n");
        assign_placement($id, 'PY4E', 'intro');
        assign_placement($id, 'OTHER', 'week_2');

        save_placement_caption_track($id, 'OTHER', 'week_2', 'en', "WEBVTT\n\nother captions\n");

        $other = playback_captions($id, 'OTHER', 'week_2');
        $owner = playback_captions($id, 'PY4E', 'intro');
        $hash = playback_captions($id);

        $this->assertTrue($other['own']);
        $this->assertFalse($owner['own']);
        $this->assertFalse($hash['own']);
        $this->assertStringContainsString('/captions/OTHER/week_2/captions.vtt', $other['tracks'][0]['href']);
        $this->assertStringContainsString('/media/', $owner['tracks'][0]['href']);
        $this->assertTrue(published_caption_text_matches($id, "WEBVTT\n\njob captions\n"));
        $this->assertTrue(published_placement_caption_matches('OTHER', 'week_2', "WEBVTT\n\nother captions\n"));
        $this->assertSame('PY4E', job_owner_collection(job_by_id($id)));
    }

    public function testTwoKeysCanKeepDifferentCaptionsForTheSameVideo(): void
    {
        $id = $this->publishedJob('two-keys', "WEBVTT\n\njob captions\n");
        assign_placement($id, 'PY4E', 'intro');
        assign_placement($id, 'PY4E', 'review');

        save_placement_caption_track($id, 'PY4E', 'intro', 'en', "WEBVTT\n\nintro captions\n");
        save_placement_caption_track($id, 'PY4E', 'review', 'en', "WEBVTT\n\nreview captions\n");

        $this->assertTrue(published_placement_caption_matches('PY4E', 'intro', "WEBVTT\n\nintro captions\n"));
        $this->assertTrue(published_placement_caption_matches('PY4E', 'review', "WEBVTT\n\nreview captions\n"));
        $this->assertTrue(published_caption_text_matches($id, "WEBVTT\n\njob captions\n"));
    }

    public function testTheFirstKeyUploadKeepsTheOtherJobTracks(): void
    {
        $id = $this->publishedJob('keep-spanish', "WEBVTT\n\njob captions\n");
        $media = content_dir('media', $id);
        $this->assertNotFalse(file_put_contents($media . '/captions-es.vtt', "WEBVTT\n\nspanish\n"));
        assign_placement($id, 'OTHER', 'week_2');

        save_placement_caption_track($id, 'OTHER', 'week_2', 'en', "WEBVTT\n\nother captions\n");

        $tracks = playback_captions($id, 'OTHER', 'week_2')['tracks'];
        $this->assertSame(['en', 'es'], array_column($tracks, 'language'));
        $this->assertTrue(is_file(placement_caption_dir('OTHER', 'week_2') . '/captions-es.vtt'));
        $this->assertTrue(is_file($media . '/captions-es.vtt'));
    }

    public function testAPreparedCaptionThatDiffersIsCopiedOntoTheKey(): void
    {
        $id = $this->publishedJob('prepared-bytes', "WEBVTT\n\njob captions\n");
        assign_placement($id, 'OTHER', 'week_2');
        $path = $this->captionFile("WEBVTT\n\nother prepared\n");

        $this->assertSame('updated', sync_prepared_placement_captions($id, 'OTHER', 'week_2', $path, true));
        $this->assertSame('same', sync_prepared_placement_captions($id, 'OTHER', 'week_2', $path, true));
        $this->assertTrue(published_placement_caption_matches('OTHER', 'week_2', "WEBVTT\n\nother prepared\n"));
        $this->assertTrue(published_caption_text_matches($id, "WEBVTT\n\njob captions\n"));
    }

    public function testAPreparedCaptionThatMatchesTheJobStaysOnTheFallback(): void
    {
        $text = "WEBVTT\n\njob captions\n";
        $id = $this->publishedJob('same-prepared', $text);
        assign_placement($id, 'OTHER', 'week_2');
        $path = $this->captionFile($text);

        $this->assertSame('same', sync_prepared_placement_captions($id, 'OTHER', 'week_2', $path, true));
        $this->assertFalse(playback_captions($id, 'OTHER', 'week_2')['own']);
        $slot = placement_slot('OTHER', 'week_2');
        $this->assertIsArray($slot);
        $this->assertSame(hash('sha256', $text), placement_caption_sha256($slot));
    }

    public function testCaptionsStayWithTheKeyWhenTheVideoIsReplaced(): void
    {
        $old = $this->publishedJob('old-caption-video', "WEBVTT\n\nold job\n");
        $new = $this->publishedJob('new-caption-video', "WEBVTT\n\nnew job\n");
        assign_placement($old, 'OTHER', 'week_2');
        save_placement_caption_track($old, 'OTHER', 'week_2', 'en', "WEBVTT\n\nkey captions\n");

        assign_placement($new, 'OTHER', 'week_2');

        $playback = playback_captions($new, 'OTHER', 'week_2');
        $this->assertTrue($playback['own']);
        $this->assertTrue(published_placement_caption_matches('OTHER', 'week_2', "WEBVTT\n\nkey captions\n"));
    }

    private function publishedJob(string $bytes, string $captions): string
    {
        $id = hash('sha256', $bytes);
        db()->prepare(
            'INSERT INTO jobs (id, title, original_name, source_path, captions, owner_collection, status, stage, progress)
             VALUES (?,?,?,?,1,?,\'completed\',\'completed\',100)'
        )->execute([$id, $bytes, $bytes . '.mp4', '/tmp/' . $bytes . '.mp4', 'PY4E']);
        $dir = content_dir('media', $id);
        if (!is_dir($dir) && !mkdir($dir, 0770, true) && !is_dir($dir)) {
            $this->fail('Could not create the published video folder');
        }
        $this->dirs[] = $dir;
        $this->assertNotFalse(file_put_contents($dir . '/captions.vtt', $captions));
        db()->prepare('UPDATE jobs SET captions_update_at=CURRENT_TIMESTAMP WHERE id=?')->execute([$id]);
        return $id;
    }

    private function captionFile(string $text): string
    {
        $path = tempnam(sys_get_temp_dir(), 'video-cap-');
        if ($path === false || file_put_contents($path, $text) === false) {
            $this->fail('Could not write a captions file');
        }
        $this->files[] = $path;
        return $path;
    }

    private function removeTree(string $dir): void
    {
        $handle = opendir($dir);
        if ($handle === false) {
            return;
        }
        while (($name = readdir($handle)) !== false) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $path = $dir . '/' . $name;
            if (is_dir($path) && !is_link($path)) {
                $this->removeTree($path);
                continue;
            }
            unlink($path);
        }
        closedir($handle);
        rmdir($dir);
    }
}
