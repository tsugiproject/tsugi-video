<?php

require_once __DIR__ . '/SchemaCase.php';

/**
 * The collection that creates a job keeps it.
 *
 * Deleting that collection does not clear the owner. A job with no owner
 * stays unowned. Another collection may add its own logical key and cannot
 * change the video. The library detail page says so.
 */
class OwnershipTest extends SchemaCase
{
    public function testCreatingCollectionIsStoredOnTheJob(): void
    {
        $job = write_job_row($this->videoFile('owned-bytes'), 'py4e');

        $this->assertSame('PY4E', $job['owner_collection']);
        $this->assertSame('PY4E', job_owner_collection(job_by_id((string) $job['id'])));
    }

    public function testDeletingACollectionLeavesTheOwner(): void
    {
        $job = write_job_row($this->videoFile('owned-bytes'), 'PY4E');
        $foreign = db()->prepare(
            "SELECT CONSTRAINT_NAME
             FROM information_schema.KEY_COLUMN_USAGE
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = 'jobs'
               AND COLUMN_NAME = 'owner_collection'
               AND REFERENCED_TABLE_NAME IS NOT NULL"
        );
        $foreign->execute();
        $this->assertFalse($foreign->fetch());

        db()->prepare('DELETE FROM collection_admins WHERE slug=?')->execute(['PY4E']);
        db()->prepare('DELETE FROM collections WHERE slug=?')->execute(['PY4E']);

        $this->assertNull(collection_by_slug('PY4E'));
        $kept = job_by_id((string) $job['id']);
        $this->assertIsArray($kept);
        $this->assertSame('PY4E', job_owner_collection($kept));
    }

    public function testALaterWriteDoesNotClaimANullOwner(): void
    {
        $pdo = db();
        $pdo->rollBack();
        $pdo->exec('ALTER TABLE jobs MODIFY owner_collection VARCHAR(64) NULL');
        try {
            $this->assertFalse(function_exists('claim_job_owner'));
            $this->assertFalse(function_exists('release_job_owner'));
            $pdo->beginTransaction();
            $this->buildFixture();
            $file = $this->videoFile('unowned-bytes');
            $insert = $pdo->prepare(
                'INSERT INTO jobs (id, title, original_name, source_path, source_bytes, captions, owner_collection, description, tags, status)
                 VALUES (?,?,?,?,?,?,NULL,?,?,\'failed\')'
            );
            $insert->execute([
                $file['id'],
                'Original title',
                'lecture.mp4',
                $file['destination'],
                $file['stamp']['size'],
                1,
                'Keep this',
                'python, loops',
            ]);
            $file['title'] = 'Taken over';
            $file['captions'] = false;
            $returned = write_job_row($file, 'PY4E');
            assign_placement($file['id'], 'OTHER', 'intro');

            $kept = job_by_id($file['id']);
            $this->assertIsArray($kept);
            $this->assertNull(job_owner_collection($returned));
            $this->assertNull(job_owner_collection($kept));
            $this->assertSame('Original title', $kept['title']);
            $this->assertSame('failed', $kept['status']);
            $this->assertSame('Keep this', job_description($kept));
            $this->assertSame(['python', 'loops'], job_tags($kept));
            $this->assertFalse(job_collection_may_update($kept, 'PY4E'));
            $note = job_pointer_note('OTHER', job_keys_in_collection($file['id'], 'OTHER'), null);
            $this->assertSame(
                "This collection's key intro points at this video. This collection cannot change it.",
                $note
            );
            $this->assertStringNotContainsString('claim', strtolower($note));
            try {
                require_job_editor($kept, 'PY4E');
                $this->fail('A collection edited a video that has no owner');
            } catch (InvalidArgumentException $error) {
                $this->assertSame('This video has no owner', $error->getMessage());
            }
            $this->assertIsArray(job_by_id($file['id']));
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $pdo->exec('ALTER TABLE jobs MODIFY owner_collection VARCHAR(64) NOT NULL');
        }
    }

    public function testAnotherCollectionCanAddItsKeyAndCannotChangeTheJob(): void
    {
        $file = $this->videoFile('owned-bytes');
        $file['title'] = 'Lecture';
        $job = write_job_row($file, 'PY4E');
        $id = (string) $job['id'];
        store_job_description($id, 'Keep this');
        store_job_tags($id, 'python, loops');
        $captionHash = hash('sha256', 'captions');
        db()->prepare("UPDATE jobs SET status='failed', caption_sha256=? WHERE id=?")->execute([$captionHash, $id]);
        $before = job_by_id($id);
        $this->assertIsArray($before);
        $this->assertTrue(job_collection_may_update($before, 'py4e'));
        $this->assertFalse(job_collection_may_update($before, 'OTHER'));

        $other = $this->videoFile('other-bytes');
        $other['id'] = $id;
        $other['title'] = 'Taken over';
        $other['captions'] = false;
        $other['original'] = 'other.mp4';
        $result = commit_job($other, 'OTHER', 'intro');

        $kept = job_by_id($id);
        $this->assertIsArray($kept);
        $this->assertSame('PY4E', job_owner_collection($kept));
        $this->assertSame('Lecture', $kept['title']);
        $this->assertSame('Keep this', job_description($kept));
        $this->assertSame(['python', 'loops'], job_tags($kept));
        $this->assertSame(1, (int) $kept['captions']);
        $this->assertSame($captionHash, job_caption_sha256($kept));
        $this->assertSame($file['destination'], $kept['source_path']);
        $this->assertSame('failed', $kept['status']);
        $this->assertSame('intro', $result['placement']['logical_key']);
        $this->assertSame(['intro'], job_keys_in_collection($id, 'OTHER'));
        $this->assertSame(
            "This collection's key intro points at a video owned by PY4E. This collection cannot change it.",
            job_pointer_note('OTHER', job_keys_in_collection($id, 'OTHER'), job_owner_collection($kept))
        );
        try {
            require_job_editor($kept, 'OTHER');
            $this->fail('Another collection retried or deleted the job');
        } catch (InvalidArgumentException $error) {
            $this->assertSame('Owned by PY4E', $error->getMessage());
        }
        $still = job_by_id($id);
        $this->assertIsArray($still);
        $this->assertSame('failed', $still['status']);
    }

    public function testTheOwningCollectionCanReviseAFailedJob(): void
    {
        $file = $this->videoFile('owned-bytes');
        $job = write_job_row($file, 'PY4E');
        db()->prepare("UPDATE jobs SET status='failed' WHERE id=?")->execute([$job['id']]);
        $file['title'] = 'Lecture, revised';
        $file['captions'] = false;
        $updated = write_job_row($file, 'py4e');

        $this->assertSame('Lecture, revised', $updated['title']);
        $this->assertSame(0, (int) $updated['captions']);
        $this->assertSame('queued', $updated['status']);
        $this->assertSame('PY4E', job_owner_collection($updated));
        $this->assertSame('PY4E', require_job_editor($updated, 'py4e'));
    }

    public function testLibraryDetailNamesKeysAndTheOwner(): void
    {
        $job = write_job_row($this->videoFile('owned-bytes'), 'PY4E');
        $id = (string) $job['id'];
        assign_placement($id, 'OTHER', 'week_2');
        assign_placement($id, 'OTHER', 'intro');
        assign_placement($id, 'PY4E', 'lecture');

        $keys = job_keys_in_collection($id, 'OTHER');
        $owner = job_owner_collection(job_by_id($id));
        $this->assertSame(['intro', 'week_2'], $keys);
        $this->assertSame(
            "This collection's keys intro, week_2 point at a video owned by PY4E. This collection cannot change it.",
            job_pointer_note('OTHER', $keys, $owner)
        );
        $this->assertSame('', job_pointer_note('PY4E', job_keys_in_collection($id, 'PY4E'), $owner));
        $this->assertSame('', job_pointer_note('py4e', ['lecture'], 'PY4E'));
        $this->assertSame('', job_pointer_note('OTHER', [], 'PY4E'));
    }
}
