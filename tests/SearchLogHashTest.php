<?php

namespace Restruct\FourOhFourLogger\Tests;

use SearchLog;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\DB;
use SilverStripe\ORM\Queries\SQLInsert;

/**
 * SearchLog.QueryHash (#11): the UNIQUE lookup key that stops concurrent first searches for one
 * term from creating a row each, and the fallback to rows logged before it existed.
 */
class SearchLogHashTest extends SapphireTest
{
    protected $usesDatabase = true;

    /**
     * A row as logged before 3.5: no QueryHash. Raw SQL, so the ORM does not touch the
     * timestamps. Not lower-cased here on purpose: rows from before 3.0 were not.
     */
    public static function insertLegacyRow(string $query, int $count, string $created = '2019-01-01 10:00:00', string $edited = '2020-01-01 10:00:00'): int
    {
        $table = DataObject::getSchema()->tableName(SearchLog::class);
        SQLInsert::create("\"$table\"", [
            '"ClassName"' => SearchLog::class,
            '"Created"' => $created,
            '"LastEdited"' => $edited,
            '"Query"' => $query,
            '"Count"' => $count,
        ])->execute();

        return (int) DB::get_generated_id($table);
    }

    public function testSchemaHasHashColumn()
    {
        $this->assertArrayHasKey('QueryHash', DB::field_list('SearchLog'));
    }

    /**
     * The lookup column carries a UNIQUE index, in the declaration and in the built table.
     */
    public function testQueryHashHasAUniqueIndex()
    {
        $indexes = DataObject::getSchema()->databaseIndexes(SearchLog::class);
        $this->assertArrayHasKey('QueryHash', $indexes);
        $this->assertSame('unique', $indexes['QueryHash']['type']);
        $this->assertSame(['QueryHash'], $indexes['QueryHash']['columns']);

        $found = false;
        foreach (DB::get_schema()->indexList('SearchLog') as $spec) {
            # indexList() keys columns by position and on Silverstripe 6 appends the direction.
            $columns = array_map(function ($column) {
                return preg_replace('/ (ASC|DESC)$/', '', $column);
            }, array_values($spec['columns'] ?? []));
            if ($columns === ['QueryHash'] && ($spec['type'] ?? '') === 'unique') {
                $found = true;
            }
        }
        $this->assertTrue($found, 'SearchLog has a unique index on QueryHash in the database');
    }

    /**
     * dev/build must not fail on a table that already holds duplicates: the new column is NULL on
     * every old row, and a UNIQUE index accepts any number of NULLs.
     */
    public function testUniqueIndexAcceptsManyNullHashes()
    {
        static::insertLegacyRow('dup', 1);
        static::insertLegacyRow('dup', 1);
        static::insertLegacyRow('DUP', 1);

        $this->assertSame(3, SearchLog::get()->filter('QueryHash', null)->count());
    }

    public function testFirstSearchStoresTheHashOfTheNormalisedQuery()
    {
        SearchLog::logHit('  Opening Hours ');

        $row = SearchLog::get()->first();
        $this->assertSame('opening hours', $row->Query);
        $this->assertSame(SearchLog::queryHash('opening hours'), $row->QueryHash);
        $this->assertSame(SearchLog::queryHash('opening hours'), SearchLog::queryHash('OPENING HOURS'), 'the hash is case-insensitive');
        $this->assertSame(40, strlen((string) $row->QueryHash));
    }

    /**
     * A row from before 3.5 is still found, counted, and given its hash, so the index finds it
     * from then on and no second row is created for the term.
     */
    public function testLegacyRowIsFoundCountedAndBackfilled()
    {
        $id = static::insertLegacyRow('opening hours', 4);

        SearchLog::logHit('Opening Hours');
        SearchLog::logHit('opening hours');

        $this->assertCount(1, SearchLog::get());
        $row = SearchLog::get()->byID($id);
        $this->assertSame(6, (int) $row->Count);
        $this->assertSame(SearchLog::queryHash('opening hours'), $row->QueryHash);
    }

    public function testLongQueryHashesTheStoredValue()
    {
        $query = str_repeat('word ', 100);

        SearchLog::logHit($query);
        SearchLog::logHit($query . 'more');

        $this->assertCount(1, SearchLog::get(), 'both cut to the same 255 characters');
        $row = SearchLog::get()->first();
        $this->assertSame(SearchLog::queryHash($row->Query), $row->QueryHash);
    }
}
