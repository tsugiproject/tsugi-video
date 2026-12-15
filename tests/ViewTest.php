<?php

require_once __DIR__ . '/SchemaCase.php';

class ViewTest extends SchemaCase
{
    public function testQaPreservesValidationAndOnlyExactOneSkipsCounting(): void
    {
        $id = $this->videoFile('qa-playback')['id'];
        $server = $_SERVER;
        try {
            $_SERVER['HTTP_X_TSUGI_MEDIA_QA'] = '1';
            $this->assertFalse(record_view('invalid'));
            $this->assertFalse(record_view($id));

            write_job_row($this->videoFile('qa-playback'), 'PY4E');
            $this->assertFalse(record_view($id));
            db()->prepare("UPDATE jobs SET status='completed' WHERE id=?")->execute([$id]);
            $this->assertTrue(record_view($id));
            $this->assertSame(0, (int) job_by_id($id)['views']);

            unset($_SERVER['HTTP_X_TSUGI_MEDIA_QA']);
            $this->assertTrue(record_view($id));
            $views = 1;
            foreach (['0', '01', 'true', '1 ', '1, 1'] as $value) {
                $_SERVER['HTTP_X_TSUGI_MEDIA_QA'] = $value;
                $this->assertTrue(record_view($id));
                $this->assertSame(++$views, (int) job_by_id($id)['views']);
            }
        } finally {
            $_SERVER = $server;
        }
    }
}
