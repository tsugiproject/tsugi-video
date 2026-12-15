<?php

require_once __DIR__ . '/SchemaCase.php';

class TestDsnTest extends \PHPUnit\Framework\TestCase
{
    public function testConfigFallbackLeavesTheApplicationDatabaseAlone(): void
    {
        $dsn = 'mysql:host=127.0.0.1;port=3306;dbname=video_testimonials;charset=utf8mb4';

        $this->assertSame(
            'mysql:host=127.0.0.1;port=3306;dbname=tsugi_video_test;charset=utf8mb4',
            video_test_dsn($dsn)
        );
        $this->assertSame('video_testimonials', video_test_database_name($dsn));
        $this->assertSame('tsugi_video_test', video_test_database_name(video_test_dsn($dsn)));
    }

    public function testADatabaseAlreadyNamedForTestsIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        video_test_dsn('mysql:host=127.0.0.1;dbname=tsugi_video_test');
    }

    public function testAHyphenatedApplicationNameStillSelectsTheTestDatabase(): void
    {
        $dsn = 'mysql:host=127.0.0.1;dbname=video-prod;charset=utf8mb4';

        $this->assertSame('video-prod', video_dsn_database_name($dsn));
        $this->assertSame(
            'mysql:host=127.0.0.1;dbname=tsugi_video_test;charset=utf8mb4',
            video_test_dsn($dsn)
        );
    }

    public function testTheOpenedDatabaseMustBeAPlainIdentifier(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('plain identifier');
        video_test_database_name('mysql:host=127.0.0.1;dbname=video-prod');
    }

    public function testADsnMayNameOnlyOneDatabase(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('only one database');
        video_test_database_name('mysql:host=127.0.0.1;dbname=tsugi_video_test;dbname=tsugi_video');
    }
}
