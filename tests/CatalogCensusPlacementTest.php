<?php

require_once __DIR__ . '/SchemaCase.php';

/**
 * A second collection can keep a copy of a video another collection already encoded.
 * After the key is placed, the census and the file list treat that copy as handled.
 */
class CatalogCensusPlacementTest extends SchemaCase
{
    private string $slug = 'CENSUS';

    /** @var list<string> */
    private array $dirs = [];

    protected function tearDown(): void
    {
        foreach (array_reverse($this->dirs) as $dir) {
            if (is_dir($dir)) {
                $this->removeTree($dir);
            }
        }
        $this->dirs = [];
        parent::tearDown();
    }

    public function testAPlacedCopyDoesNotNeedProcessing(): void
    {
        $file = $this->borrowedCopy('same-bytes');
        $before = collection_catalog_census($this->slug);
        $this->assertSame(1, $before['new']);
        $this->assertSame(0, $before['missing']);
        $this->assertCount(1, list_collection_files($this->slug));
        $this->assertSame('None', $this->folderJob('lesson.mp4'));

        assign_placement($file['id'], $this->slug, 'intro');

        $after = collection_catalog_census($this->slug);
        $this->assertSame(0, $after['new']);
        $this->assertSame('No videos need processing.', catalog_census_text($after));
        $this->assertSame([], list_collection_files($this->slug));
        $this->assertSame('Completed', $this->folderJob('lesson.mp4'));
        $this->assertSame($file['id'], $this->folderJobId('lesson.mp4'));
    }

    public function testADifferentLengthStillNeedsProcessing(): void
    {
        $file = $this->borrowedCopy('same-bytes');
        assign_placement($file['id'], $this->slug, 'intro');
        $path = collections_root() . '/' . $this->slug . '/lesson.mp4';
        $this->assertNotFalse(file_put_contents($path, 'same-bytes-but-longer'));

        $census = collection_catalog_census($this->slug);
        $this->assertSame(1, $census['new']);
        $this->assertSame('None', $this->folderJob('lesson.mp4'));
        $this->assertCount(1, list_collection_files($this->slug));
    }

    public function testAnotherCollectionsKeyDoesNotCoverThisCopy(): void
    {
        $file = $this->borrowedCopy('same-bytes');
        assign_placement($file['id'], 'OTHER', 'intro');

        $census = collection_catalog_census($this->slug);
        $this->assertSame(1, $census['new']);
        $this->assertSame('None', $this->folderJob('lesson.mp4'));
    }

    public function testYamlKeyCasingStillFindsTheStoredPlacement(): void
    {
        $file = $this->borrowedCopy('same-bytes');
        assign_placement($file['id'], $this->slug, 'intro');
        $yaml = "entries:\n  lesson.mp4:\n    logical_key: Intro\n    title: Intro\n";
        $this->assertNotFalse(file_put_contents(collections_root() . '/' . $this->slug . '/media.yaml', $yaml));

        $census = collection_catalog_census($this->slug);
        $this->assertSame(0, $census['new']);
        $this->assertSame('Completed', $this->folderJob('lesson.mp4'));
        $this->assertSame([], list_collection_files($this->slug));
    }

    public function testAnUnknownPlacementLengthDoesNotCoverAChangedCopy(): void
    {
        $file = $this->borrowedCopy('same-bytes', false);
        assign_placement($file['id'], $this->slug, 'intro');

        $census = collection_catalog_census($this->slug);
        $this->assertSame(1, $census['new']);
        $this->assertSame('None', $this->folderJob('lesson.mp4'));
        $this->assertCount(1, list_collection_files($this->slug));
        $kept = job_by_id($file['id']);
        $this->assertIsArray($kept);
        $this->assertNull($kept['source_bytes']);
    }

    public function testAReplacedLegacySourceDoesNotBackfillTheJobLength(): void
    {
        $file = $this->borrowedCopy('same-bytes', false);
        $original = tempnam(sys_get_temp_dir(), 'census-src-');
        $this->assertNotFalse($original);
        $this->files[] = $original;
        $this->assertNotFalse(file_put_contents($original, 'same-bytes-but-longer'));
        db()->prepare('UPDATE jobs SET source_path=? WHERE id=?')->execute([$original, $file['id']]);
        assign_placement($file['id'], $this->slug, 'intro');

        $census = collection_catalog_census($this->slug);
        $this->assertSame(1, $census['new']);
        $this->assertSame('None', $this->folderJob('lesson.mp4'));
        $this->assertCount(1, list_collection_files($this->slug));
        $kept = job_by_id($file['id']);
        $this->assertIsArray($kept);
        $this->assertNull($kept['source_bytes']);
    }

    public function testAMatchingPlacementSupersedesAStalePathJob(): void
    {
        $file = $this->borrowedCopy('0123456789');
        $stale = hash('sha256', 'stale');
        $source = realpath(collections_root() . '/' . $this->slug . '/lesson.mp4');
        $this->assertNotFalse($source);
        db()->prepare(
            'INSERT INTO jobs (id, title, original_name, source_path, source_bytes, captions, owner_collection, status)
             VALUES (?,?,?,?,?,1,?,\'completed\')'
        )->execute([$stale, 'Stale', 'lesson.mp4', $source, 5, $this->slug]);
        assign_placement($file['id'], $this->slug, 'intro');

        $census = collection_catalog_census($this->slug);
        $this->assertSame(0, $census['new']);
        $this->assertSame([], list_collection_files($this->slug));
        $this->assertSame('Completed', $this->folderJob('lesson.mp4'));
        $this->assertSame($file['id'], $this->folderJobId('lesson.mp4'));
    }

    public function testABorrowedCopyStaysDeletableWhileTheOriginalJobRuns(): void
    {
        $file = $this->borrowedCopy('same-bytes');
        db()->prepare("UPDATE jobs SET status='processing' WHERE id=?")->execute([$file['id']]);
        assign_placement($file['id'], $this->slug, 'intro');

        $entry = $this->folderEntry('lesson.mp4');
        $this->assertSame('Processing', $entry['job'] ?? null);
        $this->assertFalse((bool) ($entry['busy'] ?? true));
    }

    public function testAQueuedBorrowedCopyIsCovered(): void
    {
        $file = $this->borrowedCopy('same-bytes');
        db()->prepare("UPDATE jobs SET status='queued' WHERE id=?")->execute([$file['id']]);
        assign_placement($file['id'], $this->slug, 'intro');

        $this->assertSame(0, collection_catalog_census($this->slug)['new']);
        $this->assertSame('Queued', $this->folderJob('lesson.mp4'));
        $this->assertSame([], list_collection_files($this->slug));
    }

    public function testACollectionWithoutYamlUsesThePathKey(): void
    {
        $file = $this->placedPathCopy('same-bytes', false);
        $this->assertFalse(collection_has_catalog($this->slug));
        $this->assertSame([], list_collection_files($this->slug));
        $this->assertSame('Completed', $this->folderJob('lesson.mp4'));
        $this->assertSame($file['id'], $this->folderJobId('lesson.mp4'));
    }

    public function testAVideoOutsideMediaYamlUsesThePathKey(): void
    {
        $this->borrowedCopy('same-bytes');
        $extra = $this->addOwnedJob('extra-bytes', 'extra.mp4', 'completed');
        $this->assertNotFalse(file_put_contents(collections_root() . '/' . $this->slug . '/extra.mp4', 'extra-bytes'));

        $this->assertSame('None', $this->folderJob('extra.mp4'));
        $this->assertContains('extra.mp4', array_column(list_collection_files($this->slug), 'path'));

        assign_placement($extra, $this->slug, 'extra');
        $this->assertSame('Completed', $this->folderJob('extra.mp4'));
        $this->assertNotContains('extra.mp4', array_column(list_collection_files($this->slug), 'path'));
        $this->assertSame(1, collection_catalog_census($this->slug)['new']);
    }

    public function testANestedPlacedVideoMarksItsParentFolder(): void
    {
        $root = $this->ensureCollectionsRoot();
        $dir = $root . '/' . $this->slug;
        $this->assertTrue(mkdir($dir . '/lesson-01', 0770, true));
        $this->dirs[] = $dir;
        db()->prepare('INSERT INTO collections (slug, owner_id) VALUES (?,?)')->execute([$this->slug, $this->userId]);
        db()->prepare('INSERT INTO collection_admins (slug, user_id) VALUES (?,?)')->execute([$this->slug, $this->userId]);
        $yaml = "entries:\n  lesson-01/clip.mp4:\n    logical_key: clip\n    title: Clip\n";
        $this->assertNotFalse(file_put_contents($dir . '/media.yaml', $yaml));
        $this->assertNotFalse(file_put_contents($dir . '/lesson-01/clip.mp4', 'nested-bytes'));
        $id = $this->addOwnedJob('nested-bytes', 'clip.mp4', 'completed');
        assign_placement($id, $this->slug, 'clip');

        $this->assertSame(0, collection_catalog_census($this->slug)['new']);
        $this->assertSame('Has jobs', $this->folderJob('lesson-01'));
        $this->assertSame('Completed', $this->folderJob('clip.mp4', 'lesson-01'));
    }

    public function testAPendingReplacementOfADifferentLengthCoversTheNewFile(): void
    {
        $old = $this->borrowedCopy('old-bytes');
        assign_placement($old['id'], $this->slug, 'intro');
        $path = collections_root() . '/' . $this->slug . '/lesson.mp4';
        $this->assertNotFalse(file_put_contents($path, 'replacement-bytes'));
        $next = $this->addOwnedJob('replacement-bytes', 'lesson.mp4', 'queued');
        $moved = assign_placement($next, $this->slug, 'intro');

        $this->assertTrue($moved['pending']);
        $playing = placement_job($this->slug, 'intro');
        $this->assertIsArray($playing);
        $this->assertSame($old['id'], $playing['id']);
        $this->assertSame('completed', $playing['status']);
        $this->assertSame(0, collection_catalog_census($this->slug)['new']);
        $this->assertSame('Queued', $this->folderJob('lesson.mp4'));
        $this->assertSame([], list_collection_files($this->slug));
    }

    public function testAPendingReplacementOfTheSameLengthShowsTheWaitingJob(): void
    {
        $old = $this->borrowedCopy('same-bytes');
        assign_placement($old['id'], $this->slug, 'intro');
        $next = $this->addOwnedJob('next-bytes', 'lesson.mp4', 'processing');
        db()->prepare('UPDATE jobs SET source_bytes=? WHERE id=?')->execute([strlen('same-bytes'), $next]);
        $moved = assign_placement($next, $this->slug, 'intro');

        $this->assertTrue($moved['pending']);
        $playing = placement_job($this->slug, 'intro');
        $this->assertIsArray($playing);
        $this->assertSame($old['id'], $playing['id']);
        $this->assertSame(0, collection_catalog_census($this->slug)['new']);
        $this->assertSame('Processing', $this->folderJob('lesson.mp4'));
    }

    public function testAFailedReplacementLeavesTheCompletedPlacement(): void
    {
        $old = $this->borrowedCopy('old-bytes');
        assign_placement($old['id'], $this->slug, 'intro');
        $next = $this->addOwnedJob('replacement-bytes', 'lesson.mp4', 'failed');
        assign_placement($next, $this->slug, 'intro');

        $playing = placement_job($this->slug, 'intro');
        $this->assertIsArray($playing);
        $this->assertSame($old['id'], $playing['id']);
        $this->assertSame(0, collection_catalog_census($this->slug)['new']);
        $this->assertSame('Completed', $this->folderJob('lesson.mp4'));
        $this->assertSame($old['id'], $this->folderJobId('lesson.mp4'));

        $path = collections_root() . '/' . $this->slug . '/lesson.mp4';
        $this->assertNotFalse(file_put_contents($path, 'replacement-bytes'));
        $this->assertSame(1, collection_catalog_census($this->slug)['new']);
        $this->assertSame('None', $this->folderJob('lesson.mp4'));
    }

    public function testPromotionMovesThePlacementOntoTheFinishedReplacement(): void
    {
        $old = $this->borrowedCopy('old-bytes');
        assign_placement($old['id'], $this->slug, 'intro');
        $path = collections_root() . '/' . $this->slug . '/lesson.mp4';
        $this->assertNotFalse(file_put_contents($path, 'replacement-bytes'));
        $next = $this->addOwnedJob('replacement-bytes', 'lesson.mp4', 'queued');
        assign_placement($next, $this->slug, 'intro');
        db()->prepare("UPDATE jobs SET status='completed', stage='completed', progress=100 WHERE id=?")->execute([$next]);
        promote_finished_job($next);

        $playing = placement_job($this->slug, 'intro');
        $this->assertIsArray($playing);
        $this->assertSame($next, $playing['id']);
        $this->assertSame(0, collection_catalog_census($this->slug)['new']);
        $this->assertSame('Completed', $this->folderJob('lesson.mp4'));
        $this->assertSame($next, $this->folderJobId('lesson.mp4'));
    }

    /**
     * @return array{id:string,bytes:int}
     */
    private function borrowedCopy(string $bytes, bool $recordBytes = true): array
    {
        $root = $this->ensureCollectionsRoot();
        $dir = $root . '/' . $this->slug;
        if (file_exists($dir)) {
            $this->markTestSkipped('CENSUS is already in the collections folder.');
        }
        if (!mkdir($dir, 0770) && !is_dir($dir)) {
            $this->fail('Could not create the census collection folder');
        }
        $this->dirs[] = $dir;
        db()->prepare('INSERT INTO collections (slug, owner_id) VALUES (?,?)')->execute([$this->slug, $this->userId]);
        db()->prepare('INSERT INTO collection_admins (slug, user_id) VALUES (?,?)')->execute([$this->slug, $this->userId]);

        $yaml = "entries:\n  lesson.mp4:\n    logical_key: intro\n    title: Intro\n";
        $this->assertNotFalse(file_put_contents($dir . '/media.yaml', $yaml));
        $this->assertNotFalse(file_put_contents($dir . '/lesson.mp4', $bytes));

        $id = hash('sha256', $bytes);
        $statement = db()->prepare(
            'INSERT INTO jobs (id, title, original_name, source_path, source_bytes, captions, owner_collection, status)
             VALUES (?,?,?,?,?,1,?,\'completed\')'
        );
        $statement->execute([
            $id,
            'Intro',
            'lesson.mp4',
            '/tmp/census-original-lesson.mp4',
            $recordBytes ? strlen($bytes) : null,
            'PY4E',
        ]);
        return ['id' => $id, 'bytes' => strlen($bytes)];
    }

    /**
     * @return array{id:string,bytes:int}
     */
    private function placedPathCopy(string $bytes, bool $withYaml): array
    {
        $root = $this->ensureCollectionsRoot();
        $dir = $root . '/' . $this->slug;
        if (file_exists($dir)) {
            $this->markTestSkipped('CENSUS is already in the collections folder.');
        }
        if (!mkdir($dir, 0770) && !is_dir($dir)) {
            $this->fail('Could not create the census collection folder');
        }
        $this->dirs[] = $dir;
        db()->prepare('INSERT INTO collections (slug, owner_id) VALUES (?,?)')->execute([$this->slug, $this->userId]);
        db()->prepare('INSERT INTO collection_admins (slug, user_id) VALUES (?,?)')->execute([$this->slug, $this->userId]);
        if ($withYaml) {
            $yaml = "entries:\n  lesson.mp4:\n    logical_key: intro\n    title: Intro\n";
            $this->assertNotFalse(file_put_contents($dir . '/media.yaml', $yaml));
        }
        $this->assertNotFalse(file_put_contents($dir . '/lesson.mp4', $bytes));
        $id = $this->addOwnedJob($bytes, 'lesson.mp4', 'completed');
        assign_placement($id, $this->slug, 'lesson');
        return ['id' => $id, 'bytes' => strlen($bytes)];
    }

    private function addOwnedJob(string $bytes, string $original, string $status): string
    {
        $id = hash('sha256', $bytes);
        db()->prepare(
            'INSERT INTO jobs (id, title, original_name, source_path, source_bytes, captions, owner_collection, status)
             VALUES (?,?,?,?,?,1,?,?)'
        )->execute([$id, $original, $original, '/tmp/census-' . $original, strlen($bytes), 'PY4E', $status]);
        return $id;
    }

    private function ensureCollectionsRoot(): string
    {
        $root = collections_root();
        if (!is_dir($root) && !mkdir($root, 0770, true) && !is_dir($root)) {
            $this->fail('Could not create the collections folder');
        }
        $real = realpath($root);
        if ($real === false || !is_dir($real) || !is_writable($real)) {
            $this->fail('The collections folder is not writable.');
        }
        return $real;
    }

    private function folderJob(string $name, string $path = ''): string
    {
        return (string) ($this->folderEntry($name, $path)['job'] ?? '');
    }

    private function folderJobId(string $name, string $path = ''): string
    {
        return (string) ($this->folderEntry($name, $path)['job_id'] ?? '');
    }

    /**
     * @return array<string, mixed>
     */
    private function folderEntry(string $name, string $path = ''): array
    {
        foreach (collection_folder($this->slug, $path)['entries'] as $entry) {
            if (($entry['name'] ?? '') === $name) {
                return $entry;
            }
        }
        $this->fail('The folder listing did not include ' . $name);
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
