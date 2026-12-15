<?php

class CaptionPathTest extends \PHPUnit\Framework\TestCase
{
    public function testCaptionUrlUsesTheCaptionTimestamp(): void
    {
        $id = str_repeat('ab', 32);
        $this->assertSame(
            '/media/ab/ab/' . $id . '/captions.vtt?v=20261215110248',
            caption_media_path($id, 'captions.vtt', '2026-12-15 11:02:48')
        );
    }

    public function testCaptionUrlOmitsTheQueryWhenTheTimestampIsMissing(): void
    {
        $id = str_repeat('ab', 32);
        $this->assertSame(
            '/media/ab/ab/' . $id . '/captions-es.vtt',
            caption_media_path($id, 'captions-es.vtt', null)
        );
    }
}
