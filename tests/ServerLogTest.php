<?php

class ServerLogTest extends \PHPUnit\Framework\TestCase
{
    private string $root = '';

    private string $outside = '';

    protected function setUp(): void
    {
        parent::setUp();
        $root = sys_get_temp_dir() . '/video-logs-' . bin2hex(random_bytes(4));
        if (!mkdir($root) && !is_dir($root)) {
            $this->fail('Could not create a temporary directory');
        }
        $this->root = $root;
    }

    protected function tearDown(): void
    {
        if ($this->outside !== '' && is_file($this->outside)) {
            unlink($this->outside);
        }
        if ($this->root !== '') {
            $this->remove($this->root);
        }
        parent::tearDown();
    }

    public function testNewestLogIsFirstAndKindsStayApart(): void
    {
        $hash = str_repeat('ab', 32);
        mkdir($this->root . '/logs');
        file_put_contents($this->root . '/cron.log', "old\n");
        file_put_contents($this->root . '/tusd.log', "tus\n");
        file_put_contents($this->root . '/inbox-PY4E.log', "scan\n");
        file_put_contents($this->root . '/notes.log', "other\n");
        file_put_contents($this->root . '/logs/' . $hash . '.log', "job\n");
        file_put_contents($this->root . '/inbox.lock', '123');
        mkdir($this->root . '/phpstan');
        file_put_contents($this->root . '/phpstan/cache.log', "hidden\n");
        file_put_contents($this->root . '/logs/not-a-job.log', "skip\n");
        touch($this->root . '/cron.log', 1_000);
        touch($this->root . '/tusd.log', 1_500);
        touch($this->root . '/inbox-PY4E.log', 2_000);
        touch($this->root . '/notes.log', 2_000);
        touch($this->root . '/logs/' . $hash . '.log', 3_000);

        $logs = server_logs_in($this->root);

        $this->assertSame(
            [
                ['job', 'job', $hash . '.log'],
                ['process', 'scan', 'inbox-PY4E.log'],
                ['process', 'process', 'notes.log'],
                ['process', 'tusd', 'tusd.log'],
                ['process', 'cron', 'cron.log'],
            ],
            array_map(
                static fn (array $log): array => [$log['group'], $log['kind'], $log['name']],
                $logs
            )
        );
        $this->assertSame($hash, server_log_job_id($logs[0]));
        $this->assertSame('logs/' . $hash . '.log', server_log_relative($logs[0]));
        $this->assertSame('PY4E', server_log_heading($logs[1], null));
        $this->assertSame('Media scan', server_log_kind_label($logs[1]));
        $this->assertSame(
            'Lecture',
            server_log_heading($logs[0], [
                'id' => $hash,
                'title' => 'Lecture',
                'original_name' => 'lecture.mp4',
                'status' => 'completed',
                'owner_collection' => 'PY4E',
            ])
        );
    }

    public function testASymlinkIsNotALog(): void
    {
        $this->outside = $this->root . '-secret.log';
        file_put_contents($this->outside, "nope\n");
        symlink($this->outside, $this->root . '/tusd.log');
        file_put_contents($this->root . '/cron.log', "real\n");

        $names = array_column(server_logs_in($this->root), 'name');

        $this->assertSame(['cron.log'], $names);
        $this->assertNull(server_log_path('process', 'tusd.log', $this->root));
        $this->assertSame(realpath($this->root . '/cron.log'), server_log_path('process', 'cron.log', $this->root));
    }

    public function testALogPathCannotLeaveTheDirectory(): void
    {
        $hash = str_repeat('c', 64);
        mkdir($this->root . '/logs');
        file_put_contents($this->root . '/logs/' . $hash . '.log', "job\n");

        $this->assertNull(server_log_path('process', '../secret.log', $this->root));
        $this->assertNull(server_log_path('process', 'logs/' . $hash . '.log', $this->root));
        $this->assertNull(server_log_path('job', 'not-a-hash.log', $this->root));
        $this->assertNull(server_log_path('nope', 'cron.log', $this->root));
        $this->assertSame(
            realpath($this->root . '/logs/' . $hash . '.log'),
            server_log_path('job', $hash . '.log', $this->root)
        );
    }

    public function testALongLogPreviewStartsOnALine(): void
    {
        $line = "0123456789\n";
        $path = $this->root . '/cron.log';
        file_put_contents($path, str_repeat($line, 40));

        $whole = server_log_excerpt($path, 1000);
        $tail = server_log_excerpt($path, 50);

        $this->assertFalse($whole['truncated']);
        $this->assertSame(str_repeat($line, 40), $whole['text']);
        $this->assertTrue($tail['truncated']);
        $this->assertSame(strlen(str_repeat($line, 40)), $tail['bytes']);
        $this->assertLessThan(50, strlen($tail['text']));
        $this->assertStringStartsWith("0123456789\n", $tail['text']);
    }

    public function testACollectionAdminDoesNotSeeAnotherCollectionsLogs(): void
    {
        $job = $this->entry('job', 'job', str_repeat('a', 64) . '.log');
        $scan = $this->entry('process', 'scan', 'inbox-PY4E.log');
        $other = $this->entry('process', 'scan', 'inbox-OTHER.log');
        $tus = $this->entry('process', 'tusd', 'tusd.log');
        $orphan = $this->entry('job', 'job', str_repeat('b', 64) . '.log');

        $this->assertSame(['PY4E'], server_log_collections($scan, null));
        $this->assertSame([], server_log_collections($tus, null));
        $this->assertTrue(server_log_readable($job, ['PY4E'], ['PY4E'], ''));
        $this->assertTrue(server_log_readable($job, ['PY4E'], ['PY4E'], 'py4e'));
        $this->assertFalse(server_log_readable($job, ['PY4E'], ['PY4E'], 'OTHER'));
        $this->assertTrue(server_log_readable($job, ['PY4E', 'OTHER'], ['OTHER'], 'OTHER'));
        $this->assertFalse(server_log_readable($job, ['PY4E', 'OTHER'], ['OTHER'], 'PY4E'));
        $this->assertFalse(server_log_readable($job, ['PY4E'], ['OTHER'], ''));
        $this->assertTrue(server_log_readable($scan, ['PY4E'], ['PY4E'], ''));
        $this->assertFalse(server_log_readable($other, ['OTHER'], ['PY4E'], ''));
        $this->assertFalse(server_log_readable($tus, [], ['PY4E'], ''));
        $this->assertFalse(server_log_readable($orphan, [], ['PY4E'], ''));
        $this->assertSame(['PY4E'], server_log_shown_slugs(['PY4E', 'OTHER'], ['PY4E']));
    }

    public function testServerLogsStayOutOfACollection(): void
    {
        $tus = $this->entry('process', 'tusd', 'tusd.log');
        $job = $this->entry('job', 'job', str_repeat('c', 64) . '.log');

        $this->assertTrue(server_log_readable($tus, [], null, ''));
        $this->assertFalse(server_log_readable($tus, [], null, 'PY4E'));
        $this->assertTrue(server_log_readable($job, ['PY4E'], null, 'PY4E'));
        $this->assertTrue(server_log_readable($job, ['PY4E'], null, ''));
        $this->assertFalse(server_log_readable($job, [], null, 'PY4E'));
        $this->assertTrue(server_log_readable($job, [], null, ''));
    }

    public function testAKeptScanLogStaysWithItsCollection(): void
    {
        $kept = $this->entry('process', 'scan', 'inbox-DJ4E-Test~20261217-090612.log');
        $again = $this->entry('process', 'scan', 'inbox-DJ4E-Test~20261217-090612-2.log');

        $this->assertSame(['DJ4E-Test'], server_log_collections($kept, null));
        $this->assertSame(['DJ4E-Test'], server_log_collections($again, null));
        $this->assertSame('DJ4E-Test 2026-12-17 09:06:12 UTC', server_log_heading($kept, null));
        $this->assertSame('DJ4E-Test 2026-12-17 09:06:12 UTC', server_log_heading($again, null));
        $this->assertSame('scan', server_log_process_kind($kept['name']));
        $this->assertTrue(server_log_name_ok('process', $kept['name']));
    }

    public function testANewScanKeepsThePreviousRunAndOnlyAFewOlderOnes(): void
    {
        $slug = 'DJ4E-Test';
        file_put_contents($this->root . '/inbox-' . $slug . '.log', "current run\n");
        file_put_contents($this->root . '/inbox-' . $slug . '~20261217-090612.log', "same second\n");
        file_put_contents($this->root . '/inbox-DJ4E.log', "other collection\n");
        file_put_contents($this->root . '/inbox-DJ4E~20261217-090000.log', "other history\n");
        file_put_contents($this->root . '/cron.log', "cron\n");
        for ($i = 1; $i <= 6; $i++) {
            $name = sprintf('/inbox-%s~20261216-09060%d.log', $slug, $i);
            file_put_contents($this->root . $name, "old {$i}\n");
            touch($this->root . $name, 1_000 + $i);
        }

        inbox_scan_keep_previous($this->root, $slug, 5, '20261217-090612');

        $this->assertFileDoesNotExist($this->root . '/inbox-' . $slug . '.log');
        $kept = $this->root . '/inbox-' . $slug . '~20261217-090612-2.log';
        $this->assertSame("current run\n", file_get_contents($kept));
        $this->assertSame("same second\n", file_get_contents($this->root . '/inbox-' . $slug . '~20261217-090612.log'));
        $this->assertFileDoesNotExist($this->root . '/inbox-' . $slug . '~20261216-090601.log');
        $this->assertFileDoesNotExist($this->root . '/inbox-' . $slug . '~20261216-090602.log');
        $this->assertFileDoesNotExist($this->root . '/inbox-' . $slug . '~20261216-090603.log');
        $this->assertFileExists($this->root . '/inbox-' . $slug . '~20261216-090604.log');
        $this->assertSame("other collection\n", file_get_contents($this->root . '/inbox-DJ4E.log'));
        $this->assertSame("other history\n", file_get_contents($this->root . '/inbox-DJ4E~20261217-090000.log'));
        $this->assertSame("cron\n", file_get_contents($this->root . '/cron.log'));

        file_put_contents($this->root . '/inbox-' . $slug . '.log', '');
        inbox_scan_keep_previous($this->root, $slug, 5, '20261217-090700');
        $this->assertSame('', file_get_contents($this->root . '/inbox-' . $slug . '.log'));
        $this->assertFileDoesNotExist($this->root . '/inbox-' . $slug . '~20261217-090700.log');
    }

    public function testAnEmptyDirectoryHasNoLogs(): void
    {
        $this->assertSame([], server_logs_in($this->root));
        $this->assertSame([], server_logs_in($this->root . '/missing'));
    }

    /**
     * @return array{group:string,kind:string,name:string,bytes:int,mtime:int}
     */
    private function entry(string $group, string $kind, string $name): array
    {
        return ['group' => $group, 'kind' => $kind, 'name' => $name, 'bytes' => 1, 'mtime' => 1];
    }

    private function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);
            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $this->remove($path . '/' . $name);
        }
        rmdir($path);
    }
}
