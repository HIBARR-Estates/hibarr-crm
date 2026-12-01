<?php

namespace Tests\Unit\Imports;

use App\Imports\LeadImport;
use App\Jobs\ImportLeadJob;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

class LeadImportParsingTest extends TestCase
{
    private function job(): ImportLeadJob
    {
        // The constructor reads the authenticated user; the parsers under test are pure.
        return (new ReflectionClass(ImportLeadJob::class))->newInstanceWithoutConstructor();
    }

    private function call(string $method, mixed $value): mixed
    {
        $m = new \ReflectionMethod(ImportLeadJob::class, $method);
        $m->setAccessible(true);

        return $m->invoke($this->job(), $value);
    }

    /**
     * @dataProvider idCells
     */
    public function test_normalize_id_cell(mixed $input, ?string $expected): void
    {
        $this->assertSame($expected, $this->call('normalizeIdCell', $input));
    }

    public static function idCells(): array
    {
        return [
            'int' => [7, '7'],
            'float from excel' => [7.0, '7'],
            'string' => ['7', '7'],
            'string with .0 tail' => ['7.0', '7'],
            'padded' => [' 12 ', '12'],
            'leading plus' => ['+7', null],
            'scientific notation' => ['7e2', null],
            'trailing junk' => ['42oops', null],
            'zero' => ['0', null],
            'negative' => ['-3', null],
            'decimal fraction' => ['7.5', null],
            'long fractional text' => ['7.0000000000000001', null],
            'null' => [null, null],
        ];
    }

    /**
     * @dataProvider phones
     */
    public function test_clean_phone(mixed $input, ?string $expected): void
    {
        $this->assertSame($expected, $this->call('cleanPhone', $input));
    }

    public static function phones(): array
    {
        return [
            'spaces hyphens underscores' => ['+49 151-234_567', '+49151234567'],
            'plain' => ['0151 234567', '0151234567'],
            'numeric cell' => [4915123456, '4915123456'],
            'blank' => ['  ', null],
            'null' => [null, null],
        ];
    }

    public function test_blank_name_falls_back_to_email(): void
    {
        $m = new \ReflectionMethod(ImportLeadJob::class, 'resolveLeadName');
        $m->setAccessible(true);
        $job = $this->job();

        $this->assertSame('Jane Doe', $m->invoke($job, ' Jane Doe ', 'jane@example.com'));
        $this->assertSame('jane@example.com', $m->invoke($job, null, 'jane@example.com'));
        $this->assertSame('jane@example.com', $m->invoke($job, '   ', 'jane@example.com'));
        $this->assertNull($m->invoke($job, '', ''));
    }

    /**
     * @dataProvider headers
     */
    public function test_normalize_header(string $input, string $expected): void
    {
        $this->assertSame($expected, LeadImport::normalizeHeader($input));
    }

    public static function headers(): array
    {
        return [
            ['Referred By', 'referredby'],
            ['referred_by', 'referredby'],
            ['Referred-By (user ID)', 'referredby'],
            ['Lead Owner', 'leadowner'],
            ['Added By (user ID)', 'addedby'],
        ];
    }

    public function test_aliases_cover_the_owner_referrer_and_added_by_columns(): void
    {
        $aliases = LeadImport::headerAliases();

        $this->assertContains('referrer', $aliases['referred_by']);
        $this->assertContains('owner', $aliases['lead_owner']);
        $this->assertContains('createdby', $aliases['added_by']);

        // referred_by is read as a users.id, so agent-id headers must stay unmapped.
        $this->assertNotContains('referredbyagentid', $aliases['referred_by']);
        $this->assertNotContains('referredbyagent', $aliases['referred_by']);
    }
}
