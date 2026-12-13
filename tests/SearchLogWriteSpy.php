<?php

namespace Restruct\FourOhFourLogger\Tests;

use SearchLog;
use SilverStripe\Core\Extension;
use SilverStripe\Dev\TestOnly;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\Queries\SQLUpdate;

/**
 * TEST ONLY: stages concurrent hits on a SearchLog row between logHit()'s lookup and its write,
 * and a concurrent first search between logHit()'s lookup and its insert.
 * Applied through SearchLogWritePathTest::$required_extensions only.
 */
class SearchLogWriteSpy extends Extension implements TestOnly
{
    /**
     * When set, the next update of an existing row first raw-adds this many hits to its Count,
     * as concurrent requests counting the same query would.
     */
    public static ?int $concurrentHits = null;

    /**
     * When true, the next insert of a new row first runs SearchLog::logHit() for the same query,
     * as a concurrent request searching for it for the first time would between this request's
     * lookup and its insert (#11).
     */
    public static bool $raceFirstSearch = false;

    /** Number of INSERTs attempted (writes of a record not yet in the database). */
    public static int $inserts = 0;

    public static function reset(): void
    {
        static::$concurrentHits = null;
        static::$raceFirstSearch = false;
        static::$inserts = 0;
    }

    public function onBeforeWrite()
    {
        $owner = $this->getOwner();
        if (!$owner->isInDB()) {
            static::$inserts++;
            if (static::$raceFirstSearch) {
                # Reset first: the rival's own insert passes through here too.
                static::$raceFirstSearch = false;
                SearchLog::logHit((string) $owner->Query);
            }
            return;
        }
        if (static::$concurrentHits === null) {
            return;
        }
        $hits = static::$concurrentHits;
        static::$concurrentHits = null;
        $table = DataObject::getSchema()->tableName(SearchLog::class);
        SQLUpdate::create("\"$table\"", ['"Count"' => ['"Count" + ?' => [$hits]]], ['"ID"' => $owner->ID])->execute();
    }
}
