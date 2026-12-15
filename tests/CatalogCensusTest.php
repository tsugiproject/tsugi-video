<?php

class CatalogCensusTest extends \PHPUnit\Framework\TestCase
{
    public function testMissingFilesDoNotImplyExistingJobs(): void
    {
        $this->assertSame(
            'No videos need processing. 1 named file is not in the folder.',
            catalog_census_text(['new' => 0, 'missing' => 1])
        );
    }

    public function testProcessingCountDoesNotAssumeWhyAJobIsNeeded(): void
    {
        $this->assertSame('1 video needs processing.', catalog_census_text(['new' => 1]));
        $this->assertSame(
            '2 videos need processing. 3 named files are not in the folder.',
            catalog_census_text(['new' => 2, 'missing' => 3])
        );
    }
}
