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

    /**
     * @return array{id:string,bytes:int}
     */
    private function borrowedCopy(string $bytes): array
    {
        $root = realpath(collections_root());
        if ($root === false || !is_dir($root) || !is_writable($root)) {
            $this->markTestSkipped('The collections folder is not writable.');
        }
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
        $statement->execute([$id, 'Intro', 'lesson.mp4', '/tmp/census-original-lesson.mp4', strlen($bytes), 'PY4E']);
        return ['id' => $id, 'bytes' => strlen($bytes)];
    }

    private function folderJob(string $name): string
    {
        return (string) ($this->folderEntry($name)['job'] ?? '');
    }

    private function folderJobId(string $name): string
    {
        return (string) ($this->folderEntry($name)['job_id'] ?? '');
    }

    /**
     * @return array<string, mixed>
     */
    private function folderEntry(string $name): array
    {
        foreach (collection_folder($this->slug)['entries'] as $entry) {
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
