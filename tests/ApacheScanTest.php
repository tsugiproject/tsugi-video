<?php

class ApacheScanTest extends \PHPUnit\Framework\TestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        parent::setUp();
        $root = sys_get_temp_dir() . '/video-apache-' . bin2hex(random_bytes(4));
        if (!mkdir($root) && !is_dir($root)) {
            $this->fail('Could not create a temporary directory');
        }
        $this->root = $root;
    }

    protected function tearDown(): void
    {
        if ($this->root !== '') {
            $this->remove($this->root);
        }
        parent::tearDown();
    }

    public function testADirectoryKeepsCurrentAccessLogsFromEitherLayout(): void
    {
        foreach (['apache_access.log', 'access.log', 'video-access.log', 'other_vhosts_access.log'] as $name) {
            file_put_contents($this->root . '/' . $name, "hit\n");
        }
        file_put_contents($this->root . '/apache_error.log', "nope\n");
        file_put_contents($this->root . '/error.log', "nope\n");
        file_put_contents($this->root . '/access.log.1', "old\n");
        file_put_contents($this->root . '/access.log.gz', "old\n");
        file_put_contents($this->root . '/php_error.log', "nope\n");

        $files = apache_access_logs_in($this->root);

        $this->assertSame(
            [
                'access.log',
                'apache_access.log',
                'other_vhosts_access.log',
                'video-access.log',
            ],
            array_map(static fn (string $path): string => basename($path), $files)
        );
        $this->assertSame($files, apache_access_log_resolve($this->root));
        $this->assertSame([], apache_access_logs_in($this->root . '/missing'));
    }

    public function testConfiguredFileIsUsedEvenWhenTheNameIsCustom(): void
    {
        $path = $this->root . '/custom.log';
        file_put_contents($path, "hit\n");

        $this->assertSame([$path], apache_access_log_resolve($path));
        $this->assertSame([], apache_access_log_resolve($this->root . '/absent.log'));
    }

    public function testScanGroups404sAnd500sFromCombinedAndCommonLines(): void
    {
        $linux = $this->root . '/access.log';
        $mamp = $this->root . '/apache_access.log';
        file_put_contents($linux, implode("\n", [
            '127.0.0.1 - - [16/Dec/2026:05:01:00 -0500] "GET /ok HTTP/1.1" 200 12 "-" "curl"',
            '127.0.0.1 - - [16/Dec/2026:05:02:00 -0500] "GET /missing?token=secret HTTP/1.1" 404 9 "-" "curl"',
            '127.0.0.1 - - [16/Dec/2026:05:03:00 -0500] "GET /missing?other=1 HTTP/1.1" 404 9 "-" "curl"',
            '127.0.0.1 - - [16/Dec/2026:05:04:00 -0500] "POST /boom HTTP/1.1" 500 20 "-" "curl"',
            'not a log line',
            '',
        ]) . "\n");
        file_put_contents($mamp, implode("\n", [
            '127.0.0.1 - frank [16/Dec/2026:05:05:00 -0500] "GET /denied HTTP/1.0" 403 4',
            '127.0.0.1 - frank [16/Dec/2026:05:06:00 -0500] "GET /down HTTP/1.0" 502 4',
            '127.0.0.1 - frank [16/Dec/2026:05:07:00 -0500] "GET /missing HTTP/1.0" 404 4',
        ]) . "\n");

        $scan = apache_scan_files([$linux, $mamp]);

        $this->assertSame([404 => 3, 500 => 1, 502 => 1], $scan['by_status']);
        $this->assertSame(1, $scan['unparsed']);
        $this->assertSame(
            [
                [502, 'GET', '/down', 1],
                [500, 'POST', '/boom', 1],
                [404, 'GET', '/missing', 3],
            ],
            array_map(
                static fn (array $hit): array => [$hit['status'], $hit['method'], $hit['path'], $hit['count']],
                $scan['groups']
            )
        );
        $this->assertSame('16/Dec/2026:05:07:00 -0500', $scan['groups'][2]['last']);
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
