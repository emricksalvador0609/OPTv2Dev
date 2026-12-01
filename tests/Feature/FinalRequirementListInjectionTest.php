<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Coverage for SEC-03: the final-requirement list took basedocnum straight
 * from the query string and pasted it into raw SQL.
 *
 * Seeds nothing: every case here must end with no rows, so the SOH/on-order
 * helpers are never called and no SAP connection is touched.
 */
class FinalRequirementListInjectionTest extends TestCase
{
    public function test_a_malformed_document_number_does_not_return_a_server_error()
    {
        // Unbalanced quote: pasted into the SQL this becomes a syntax error.
        $response = $this->getJson('/datatable_insertedisbn_finalreq_list?basedocnum=999001%27');

        $response->assertStatus(200)->assertJson(['num' => '0']);
    }

    public function test_an_injected_document_number_returns_no_rows()
    {
        $payload = rawurlencode("999001' OR '1'='1");

        $response = $this->getJson('/datatable_insertedisbn_finalreq_list?basedocnum=' . $payload . '&filter=0');

        $response->assertStatus(200)->assertJson(['num' => '0']);
    }

    public function test_an_injected_expression_cannot_reach_the_result_set()
    {
        $payload = rawurlencode("999001') OR 1=1 --");

        $response = $this->getJson('/datatable_insertedisbn_finalreq_list?basedocnum=' . $payload . '&filter=2');

        $response->assertStatus(200)->assertJson(['num' => '0']);
    }

    public function test_a_non_numeric_document_number_is_treated_as_empty()
    {
        $response = $this->getJson('/datatable_insertedisbn_finalreq_list?basedocnum=abc');

        $response->assertStatus(200)->assertJson(['num' => '0']);
    }
}
