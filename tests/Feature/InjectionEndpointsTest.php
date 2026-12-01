<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * SEC-03 coverage for the remaining raw-SQL sites. A quote in the parameter
 * used to break out of the SQL string; after the fix every site must answer
 * normally with no rows, never a server error.
 */
class InjectionEndpointsTest extends TestCase
{
    private const QUOTE = '%27';

    public function test_change_isbn_list_ignores_a_quoted_document_number()
    {
        $this->getJson('/datatable_changeisbn_projection_list?basedocnum=999001' . self::QUOTE)
            ->assertStatus(200);
    }

    public function test_stockallocate_isbn_user_list_ignores_a_quoted_document_number()
    {
        $this->getJson('/datatable_stockallocate_isbn_user_list?basedocnum=999001' . self::QUOTE . '&isbn=9999999999999')
            ->assertStatus(200);
    }

    public function test_stock_allocation_list_ignores_a_quoted_document_number()
    {
        $this->getJson('/datatable_stock_allocation_list?basedocnum=999001' . self::QUOTE)
            ->assertStatus(200);
    }

    public function test_generate_allocation_isbn_ignores_a_quoted_document_number()
    {
        $this->getJson('/datatable_generate_allocation_isbn?projdocnum=999001' . self::QUOTE . '&isbn=9999999999999')
            ->assertStatus(200);
    }

    public function test_projection_details_returns_the_row_for_a_valid_document_number()
    {
        \DB::table('OPTV2PROJECTIONH')->insert([
            'BASEDOCNUM' => '999555', 'USERNAME' => 'SEC.TEST', 'APPROVER1' => null,
        ]);

        try {
            $row = projectionDetails('999555', 'SEC.TEST');
            $this->assertNotNull($row);
            $this->assertSame('999555', (string) $row->BASEDOCNUM);
        } finally {
            \DB::table('OPTV2PROJECTIONH')->where('BASEDOCNUM', '999555')->delete();
        }
    }

    public function test_projection_details_ignores_quoted_parameters()
    {
        \DB::table('OPTV2PROJECTIONH')->insert([
            'BASEDOCNUM' => '999555', 'USERNAME' => 'SEC.TEST', 'APPROVER1' => null,
        ]);

        try {
            $result = projectionDetails("999001' OR '1'='1", "NAME' OR '1'='1");
            $this->assertNull($result);
        } finally {
            \DB::table('OPTV2PROJECTIONH')->where('BASEDOCNUM', '999555')->delete();
        }
    }

    public function test_stock_allocate_helper_ignores_a_quoted_document_number()
    {
        $result = pernrqty_stockallocate_approved_isbn("999001' OR '1'='1", '9999999999999', 'TEST.USER');

        $this->assertCount(0, $result);
    }
}
