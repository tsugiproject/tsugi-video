<?php

require_once __DIR__ . '/SchemaCase.php';

/**
 * The worker claims one queued job at a time. Collections take turns so a
 * long upload in one collection still leaves room for another collection
 * that is waiting. Inside the chosen collection the oldest job is next.
 */
class QueueClaimTest extends SchemaCase
{
    public function testAnEmptyQueueHasNoJob(): void
    {
        $this->assertNull(next_queued_job());
    }

    public function testOneCollectionKeepsOldestFirst(): void
    {
        $older = $this->queueJob('PY4E', 'py4e-older', '2026-01-01 10:00:00');
        $newer = $this->queueJob('PY4E', 'py4e-newer', '2026-01-01 10:01:00');

        $this->assertSame($older, $this->claimedId());
        $this->finishJob($older, '2026-01-01 11:00:00');
        $this->assertSame($newer, $this->claimedId());
    }

    public function testTheFirstTurnGoesToTheCollectionThatQueuedFirst(): void
    {
        $py4e = $this->queueJob('PY4E', 'py4e-first', '2026-01-01 10:00:00');
        $this->queueJob('OTHER', 'other-first', '2026-01-01 10:02:00');

        $this->assertSame($py4e, $this->claimedId());
    }

    public function testAWaitingCollectionGoesNextAfterTheOtherStarts(): void
    {
        $py4eOlder = $this->queueJob('PY4E', 'py4e-older', '2026-01-01 10:00:00');
        $py4eNewer = $this->queueJob('PY4E', 'py4e-newer', '2026-01-01 10:01:00');
        $other = $this->queueJob('OTHER', 'other-first', '2026-01-01 10:02:00');

        $this->assertSame($py4eOlder, $this->claimedId());
        $this->finishJob($py4eOlder, '2026-01-01 11:00:00');

        $this->assertSame($other, $this->claimedId());
        $this->finishJob($other, '2026-01-01 11:10:00');

        $this->assertSame($py4eNewer, $this->claimedId());
    }

    public function testACollectionThatHasNeverStartedGoesBeforeOneThatHas(): void
    {
        $done = $this->queueJob('PY4E', 'py4e-done', '2026-01-01 09:00:00');
        $this->finishJob($done, '2026-01-01 09:30:00');
        $this->queueJob('PY4E', 'py4e-waiting', '2026-01-01 10:00:00');
        $other = $this->queueJob('OTHER', 'other-new', '2026-01-01 10:05:00');

        $this->assertSame($other, $this->claimedId());
    }

    public function testThreeCollectionsRotate(): void
    {
        db()->prepare('INSERT INTO collections (slug, owner_id) VALUES (?,?)')->execute(['THIRD', $this->userId]);
        $py4eA = $this->queueJob('PY4E', 'py4e-a', '2026-01-01 10:00:00');
        $py4eB = $this->queueJob('PY4E', 'py4e-b', '2026-01-01 10:01:00');
        $otherA = $this->queueJob('OTHER', 'other-a', '2026-01-01 10:02:00');
        $otherB = $this->queueJob('OTHER', 'other-b', '2026-01-01 10:03:00');
        $thirdA = $this->queueJob('THIRD', 'third-a', '2026-01-01 10:04:00');
        $thirdB = $this->queueJob('THIRD', 'third-b', '2026-01-01 10:05:00');

        $order = [];
        foreach (['11:00:00', '11:01:00', '11:02:00', '11:03:00', '11:04:00', '11:05:00'] as $started) {
            $id = $this->claimedId();
            $order[] = $id;
            $this->finishJob($id, '2026-01-01 ' . $started);
        }

        $this->assertSame([$py4eA, $otherA, $thirdA, $py4eB, $otherB, $thirdB], $order);
    }

    public function testAPlacementInAnotherCollectionDoesNotEarnATurn(): void
    {
        $py4e = $this->queueJob('PY4E', 'py4e-owned', '2026-01-01 10:00:00');
        assign_placement($py4e, 'OTHER', 'shared');
        $other = $this->queueJob('OTHER', 'other-owned', '2026-01-01 10:01:00');

        $this->assertSame($py4e, $this->claimedId());
        $this->finishJob($py4e, '2026-01-01 11:00:00');
        $this->assertSame($other, $this->claimedId());
    }

    public function testAFailedJobStillCountsAsThatCollectionTurn(): void
    {
        $failed = $this->queueJob('PY4E', 'py4e-failed', '2026-01-01 10:00:00');
        $waiting = $this->queueJob('PY4E', 'py4e-waiting', '2026-01-01 10:01:00');
        $other = $this->queueJob('OTHER', 'other-waiting', '2026-01-01 10:02:00');
        db()->prepare("UPDATE jobs SET status='failed', stage='failed', started_at=?, finished_at=? WHERE id=?")
            ->execute(['2026-01-01 11:00:00', '2026-01-01 11:05:00', $failed]);

        $this->assertSame($other, $this->claimedId());
        $this->finishJob($other, '2026-01-01 11:10:00');
        $this->assertSame($waiting, $this->claimedId());
    }

    private function queueJob(string $collection, string $name, string $createdAt): string
    {
        $id = hash('sha256', $name);
        $statement = db()->prepare(
            'INSERT INTO jobs (id, title, original_name, source_path, captions, owner_collection, status, created_at)
             VALUES (?,?,?,?,1,?,\'queued\',?)'
        );
        $statement->execute([$id, $name, $name . '.mp4', '/tmp/' . $name . '.mp4', $collection, $createdAt]);
        return $id;
    }

    private function finishJob(string $id, string $startedAt): void
    {
        db()->prepare("UPDATE jobs SET status='completed', stage='completed', progress=100, started_at=?, finished_at=? WHERE id=?")
            ->execute([$startedAt, $startedAt, $id]);
    }

    private function claimedId(): string
    {
        $job = next_queued_job();
        $this->assertIsArray($job);
        return (string) $job['id'];
    }
}
