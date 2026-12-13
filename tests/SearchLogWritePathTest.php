<?php

namespace Restruct\FourOhFourLogger\Tests;

use SearchLog;
use SilverStripe\Dev\SapphireTest;

/**
 * SearchLog::logHit() write path: a repeat search raises Count in SQL, so hits counted by
 * concurrent requests on the same row are not overwritten.
 */
class SearchLogWritePathTest extends SapphireTest
{
    protected $usesDatabase = true;

    protected static $required_extensions = [
        SearchLog::class => [SearchLogWriteSpy::class],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        SearchLogWriteSpy::reset();
    }

    protected function tearDown(): void
    {
        # Plain statics survive between tests (SapphireTest only restores config).
        SearchLogWriteSpy::reset();
        parent::tearDown();
    }

    public function testARepeatSearchDoesNotOverwriteConcurrentHits()
    {
        SearchLog::logHit('busy query');
        SearchLogWriteSpy::$concurrentHits = 10;

        $log = SearchLog::logHit('Busy Query');

        $this->assertCount(1, SearchLog::get());
        $this->assertSame(12, (int) SearchLog::get()->first()->Count, 'first hit + 10 concurrent + this one');
        # The returned row is not re-read (hot path): its Count is the value read + this hit.
        $this->assertSame(2, (int) $log->Count);
    }

    /**
     * #11: two first searches for the same term at the same time both missed the lookup and both
     * inserted, so the term got two rows (8 processes x 25 searches gave 8 rows for one term).
     * The rival's insert now wins and this request counts its hit on that row.
     */
    public function testLosingTheFirstSearchRaceCountsOnTheWinnersRow()
    {
        SearchLogWriteSpy::$raceFirstSearch = true;

        $log = SearchLog::logHit('Race Term');

        $this->assertCount(1, SearchLog::get(), 'one row for the term, not one per request');
        $row = SearchLog::get()->first();
        $this->assertSame(2, (int) $row->Count, "the rival's hit plus this one");
        $this->assertSame((int) $row->ID, (int) $log->ID, 'logHit() returns the row it counted on');
    }

    public function testRepeatSearchIsFoundByHashAndNeverInserts()
    {
        SearchLog::logHit('opening hours');
        SearchLog::logHit('Opening Hours');
        SearchLog::logHit('  OPENING HOURS ');

        $this->assertSame(1, SearchLogWriteSpy::$inserts, 'repeat searches update, they do not insert');
        $this->assertSame(3, (int) SearchLog::get()->first()->Count);
    }
}
