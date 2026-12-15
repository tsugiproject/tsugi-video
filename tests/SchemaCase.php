<?php

/**
 * Shared MySQL fixture.
 *
 * Each test runs inside a transaction and rolls it back.
 * The database is tsugi_video_test, never the one named in config.php.
 */
abstract class SchemaCase extends \PHPUnit\Framework\TestCase
{
    private static bool $booted = false;

    /** @var list<string> */
    protected array $files = [];

    protected int $userId = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $mysql = $this->testMysql();
        if ($mysql === null) {
            $this->markTestSkipped('Set config.php or VIDEO_TEST_MYSQL_DSN to run database tests.');
        }
        $this->boot($mysql);
        $pdo = db();
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $pdo->beginTransaction();
        $this->files = [];
        unset($GLOBALS['video_operator']);
        $_SESSION = [];
        $this->buildFixture();
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        $this->files = [];
        if (isset($GLOBALS['video_mysql'])) {
            $pdo = db();
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
        $_SESSION = [];
        parent::tearDown();
    }

    /**
     * @param array{dsn:string,user:mixed,password:mixed} $mysql
     */
    protected function boot(array $mysql): void
    {
        if (self::$booted) {
            return;
        }
        $this->ensureDatabase($mysql);
        $GLOBALS['video_mysql'] = $mysql;
        db();
        self::$booted = true;
    }

    /**
     * @return array{dsn:string,user:mixed,password:mixed}|null
     */
    protected function testMysql(): ?array
    {
        try {
            $application = $this->applicationMysql();
            $fromEnv = getenv('VIDEO_TEST_MYSQL_DSN');
            if (is_string($fromEnv) && $fromEnv !== '') {
                $user = getenv('VIDEO_TEST_MYSQL_USER');
                $password = getenv('VIDEO_TEST_MYSQL_PASSWORD');
                $mysql = [
                    'dsn' => $fromEnv,
                    'user' => is_string($user) && $user !== '' ? $user : 'tsugi_video',
                    'password' => is_string($password) ? $password : '',
                ];
            } elseif ($application === null) {
                return null;
            } else {
                $mysql = [
                    'dsn' => video_test_dsn($application['dsn']),
                    'user' => $application['user'],
                    'password' => $application['password'],
                ];
            }
            $target = video_test_database_name($mysql['dsn']);
            if ($target !== 'tsugi_video_test') {
                throw new InvalidArgumentException('Tests only open the database tsugi_video_test.');
            }
            if ($application !== null && video_dsn_database_name($application['dsn']) === $target) {
                throw new InvalidArgumentException('Refusing to run tests against the database named in config.php.');
            }
            return $mysql;
        } catch (InvalidArgumentException $error) {
            $this->markTestSkipped($error->getMessage());
        }
    }

    /**
     * @param array{dsn:string,user:mixed,password:mixed} $mysql
     */
    protected function ensureDatabase(array $mysql): void
    {
        $name = video_test_database_name($mysql['dsn']);
        $server = preg_replace('/dbname=[^;]*;?/', '', $mysql['dsn'], 1);
        if (!is_string($server) || !str_starts_with($server, 'mysql:')) {
            $this->markTestSkipped('MySQL DSN could not be opened without a database name.');
        }
        try {
            $pdo = new PDO($server, (string) $mysql['user'], (string) $mysql['password'], [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            ]);
            $pdo->exec(
                'CREATE DATABASE IF NOT EXISTS `' . str_replace('`', '``', $name) . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
            );
        } catch (PDOException) {
            // The database may already exist when this account cannot create one.
        }
    }

    /**
     * @return array{dsn:string,user:mixed,password:mixed}|null
     */
    protected function applicationMysql(): ?array
    {
        $path = dirname(__DIR__) . '/config.php';
        if (!is_file($path)) {
            return null;
        }
        $config = require $path;
        $mysql = is_array($config) ? ($config['mysql'] ?? null) : null;
        if (!is_array($mysql) || !is_string($mysql['dsn'] ?? null) || !isset($mysql['user'], $mysql['password'])) {
            return null;
        }
        return $mysql;
    }

    protected function buildFixture(): void
    {
        $statement = db()->prepare('INSERT INTO users (google_sub, email, name, is_super) VALUES (?,?,?,0)');
        $statement->execute(['video-test-user', 'video-test@example.com', 'Video Test']);
        $this->userId = (int) db()->lastInsertId();
        $insert = db()->prepare('INSERT INTO collections (slug, owner_id) VALUES (?,?)');
        $admin = db()->prepare('INSERT INTO collection_admins (slug, user_id) VALUES (?,?)');
        foreach (['PY4E', 'OTHER'] as $slug) {
            $insert->execute([$slug, $this->userId]);
            $admin->execute([$slug, $this->userId]);
        }
        $_SESSION['user_id'] = $this->userId;
    }

    /**
     * @return array{destination:string,stamp:array{size:int,mtime:int,inode:int},id:string,original:string,title:string,captions:bool,wroteFile:bool}
     */
    protected function videoFile(string $bytes): array
    {
        $path = tempnam(sys_get_temp_dir(), 'video-own-');
        if ($path === false || file_put_contents($path, $bytes) === false) {
            $this->fail('Could not create a temporary file');
        }
        $this->files[] = $path;
        $stamp = collection_file_stamp($path);
        $hash = hash_file('sha256', $path);
        if ($stamp === null || $hash === false) {
            $this->fail('Could not read the temporary file');
        }
        return [
            'destination' => $path,
            'stamp' => $stamp,
            'id' => $hash,
            'original' => 'lecture.mp4',
            'title' => 'Lecture',
            'captions' => true,
            'wroteFile' => false,
        ];
    }
}

// The database the suite will open. Its name is pasted into CREATE DATABASE,
// so it has to be a plain identifier. The application database is not.
function video_test_database_name(string $dsn): string
{
    $name = video_dsn_database_name($dsn);
    if (!preg_match('/^[A-Za-z0-9_]+$/', $name)) {
        throw new InvalidArgumentException('MySQL DSN database name is not a plain identifier.');
    }
    return $name;
}

// One database name from a DSN. MySQL allows a hyphen here. A second dbname
// would be the one PDO connects to, so that DSN is rejected.
function video_dsn_database_name(string $dsn): string
{
    $count = preg_match_all('/dbname=([^;]*)/', $dsn, $matches);
    if ($count !== 1) {
        throw new InvalidArgumentException($count === 0
            ? 'MySQL DSN has no database name.'
            : 'MySQL DSN must name only one database.');
    }
    return $matches[1][0];
}

// config.php keeps its own database. Tests always use tsugi_video_test on that server.
function video_test_dsn(string $dsn): string
{
    if (video_dsn_database_name($dsn) === 'tsugi_video_test') {
        throw new InvalidArgumentException('config.php names tsugi_video_test. Tests will not open that database.');
    }
    $test = preg_replace('/dbname=[^;]*/', 'dbname=tsugi_video_test', $dsn, 1);
    if (!is_string($test)) {
        throw new InvalidArgumentException('MySQL DSN has no database name.');
    }
    return $test;
}
