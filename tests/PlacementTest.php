<?php

require_once __DIR__ . '/SchemaCase.php';

/**
 * A finished logical key keeps playing until the replacement encode finishes.
 */
class PlacementTest extends SchemaCase
{
    public function testAReplacementWaitsAndTheFinishedKeyKeepsPlaying(): void
    {
        $old = $this->finishedJob('old-lecture');
        $new = $this->queuedJob('new-lecture');
        assign_placement($old, 'PY4E', 'intro');

        $moved = assign_placement($new, 'PY4E', 'intro');

        $this->assertTrue($moved['replaced']);
        $this->assertTrue($moved['pending']);
        $slot = placement_slot('PY4E', 'intro');
        $this->assertIsArray($slot);
        $this->assertSame($old, $slot['job_id']);
        $this->assertSame($new, $slot['next_job_id']);
        $playing = placement_job('PY4E', 'intro');
        $this->assertIsArray($playing);
        $this->assertSame($old, $playing['id']);
        $this->assertSame('completed', $playing['status']);
        $this->assertSame(['intro'], job_keys_in_collection($new, 'PY4E'));
        $playlist = collection_playlist('PY4E');
        $this->assertIsArray($playlist);
        $this->assertSame($old, $playlist['videos'][0]['id'] ?? null);
    }

    public function testReassigningTheCurrentVideoClearsAWaitingReplacement(): void
    {
        $old = $this->finishedJob('old-lecture');
        $new = $this->queuedJob('new-lecture');
        assign_placement($old, 'PY4E', 'intro');
        assign_placement($new, 'PY4E', 'intro');

        assign_placement($old, 'PY4E', 'intro');

        $slot = placement_slot('PY4E', 'intro');
        $this->assertIsArray($slot);
        $this->assertSame($old, $slot['job_id']);
        $this->assertNull($slot['next_job_id']);
    }

    public function testTheKeyMovesOnlyWhenTheWaitingJobFinishes(): void
    {
        $old = $this->finishedJob('old-lecture');
        $new = $this->queuedJob('new-lecture');
        assign_placement($old, 'PY4E', 'intro');
        assign_placement($new, 'PY4E', 'intro');

        promote_finished_job($new);
        $slot = placement_slot('PY4E', 'intro');
        $this->assertIsArray($slot);
        $this->assertSame($old, $slot['job_id']);
        $this->assertSame($new, $slot['next_job_id']);

        $this->markCompleted($new);
        promote_finished_job($new);

        $slot = placement_slot('PY4E', 'intro');
        $this->assertIsArray($slot);
        $this->assertSame($new, $slot['job_id']);
        $this->assertNull($slot['next_job_id']);
        $playing = placement_job('PY4E', 'intro');
        $this->assertIsArray($playing);
        $this->assertSame($new, $playing['id']);
    }

    public function testAFinishedJobWithNoWaiterLeavesTheKeyAlone(): void
    {
        $old = $this->finishedJob('old-lecture');
        assign_placement($old, 'PY4E', 'intro');

        promote_finished_job($old);

        $slot = placement_slot('PY4E', 'intro');
        $this->assertIsArray($slot);
        $this->assertSame($old, $slot['job_id']);
        $this->assertNull($slot['next_job_id']);
    }

    public function testALaterUploadOverwritesTheWaitingJob(): void
    {
        $old = $this->finishedJob('old-lecture');
        $first = $this->queuedJob('first-replacement');
        $second = $this->queuedJob('second-replacement');
        assign_placement($old, 'PY4E', 'intro');
        assign_placement($first, 'PY4E', 'intro');
        assign_placement($second, 'PY4E', 'intro');

        $this->markCompleted($first);
        promote_finished_job($first);

        $slot = placement_slot('PY4E', 'intro');
        $this->assertIsArray($slot);
        $this->assertSame($old, $slot['job_id']);
        $this->assertSame($second, $slot['next_job_id']);

        $this->markCompleted($second);
        promote_finished_job($second);

        $slot = placement_slot('PY4E', 'intro');
        $this->assertIsArray($slot);
        $this->assertSame($second, $slot['job_id']);
        $this->assertNull($slot['next_job_id']);
    }

    public function testAFailedWaiterStaysOnNextAndTheCurrentVideoKeepsPlaying(): void
    {
        $old = $this->finishedJob('old-lecture');
        $new = $this->queuedJob('new-lecture');
        assign_placement($old, 'PY4E', 'intro');
        assign_placement($new, 'PY4E', 'intro');
        db()->prepare("UPDATE jobs SET status='failed', stage='failed' WHERE id=?")->execute([$new]);

        promote_finished_job($new);

        $slot = placement_slot('PY4E', 'intro');
        $this->assertIsArray($slot);
        $this->assertSame($old, $slot['job_id']);
        $this->assertSame($new, $slot['next_job_id']);
        $playing = placement_job('PY4E', 'intro');
        $this->assertIsArray($playing);
        $this->assertSame($old, $playing['id']);
    }

    public function testAnAlreadyFinishedReplacementTakesTheKeyImmediately(): void
    {
        $old = $this->finishedJob('old-lecture');
        $new = $this->finishedJob('new-lecture');
        assign_placement($old, 'PY4E', 'intro');

        $moved = assign_placement($new, 'PY4E', 'intro');

        $this->assertTrue($moved['replaced']);
        $this->assertFalse($moved['pending']);
        $slot = placement_slot('PY4E', 'intro');
        $this->assertIsArray($slot);
        $this->assertSame($new, $slot['job_id']);
        $this->assertNull($slot['next_job_id']);
    }

    public function testAKeyWithNoFinishedVideoMovesImmediately(): void
    {
        $first = $this->queuedJob('first-lecture');
        $second = $this->queuedJob('second-lecture');
        assign_placement($first, 'PY4E', 'intro');

        $moved = assign_placement($second, 'PY4E', 'intro');

        $this->assertTrue($moved['replaced']);
        $this->assertFalse($moved['pending']);
        $slot = placement_slot('PY4E', 'intro');
        $this->assertIsArray($slot);
        $this->assertSame($second, $slot['job_id']);
        $this->assertNull($slot['next_job_id']);
    }

    public function testDeletingTheWaitingJobLeavesTheCurrentVideo(): void
    {
        $old = $this->finishedJob('old-lecture');
        $new = $this->queuedJob('new-lecture');
        assign_placement($old, 'PY4E', 'intro');
        assign_placement($new, 'PY4E', 'intro');

        release_job_placements($new);

        $slot = placement_slot('PY4E', 'intro');
        $this->assertIsArray($slot);
        $this->assertSame($old, $slot['job_id']);
        $this->assertNull($slot['next_job_id']);
    }

    public function testDeletingTheCurrentJobHandsTheKeyToTheWaiter(): void
    {
        $old = $this->finishedJob('old-lecture');
        $new = $this->queuedJob('new-lecture');
        assign_placement($old, 'PY4E', 'intro');
        assign_placement($new, 'PY4E', 'intro');

        release_job_placements($old);

        $slot = placement_slot('PY4E', 'intro');
        $this->assertIsArray($slot);
        $this->assertSame($new, $slot['job_id']);
        $this->assertNull($slot['next_job_id']);
    }

    public function testRecoveryPromotesAFinishedWaiter(): void
    {
        $old = $this->finishedJob('old-lecture');
        $new = $this->queuedJob('new-lecture');
        assign_placement($old, 'PY4E', 'intro');
        assign_placement($new, 'PY4E', 'intro');
        $this->markCompleted($new);

        promote_ready_placements();

        $slot = placement_slot('PY4E', 'intro');
        $this->assertIsArray($slot);
        $this->assertSame($new, $slot['job_id']);
        $this->assertNull($slot['next_job_id']);
    }

    private function queuedJob(string $name): string
    {
        $id = hash('sha256', $name);
        $statement = db()->prepare(
            'INSERT INTO jobs (id, title, original_name, source_path, captions, owner_collection, status)
             VALUES (?,?,?,?,1,?,\'queued\')'
        );
        $statement->execute([$id, $name, $name . '.mp4', '/tmp/' . $name . '.mp4', 'PY4E']);
        return $id;
    }

    private function finishedJob(string $name): string
    {
        $id = $this->queuedJob($name);
        $this->markCompleted($id);
        return $id;
    }

    private function markCompleted(string $id): void
    {
        db()->prepare("UPDATE jobs SET status='completed', stage='completed', progress=100 WHERE id=?")->execute([$id]);
    }
}
