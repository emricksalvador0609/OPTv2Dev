<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AuditLogTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Replace every configured connection before any query: never touch shared OPT data.
        foreach (array_keys(config('database.connections')) as $name) {
            DB::purge($name);
            config(["database.connections.$name" => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        }
        config(['database.default' => 'mysql', 'session.driver' => 'array', 'cache.default' => 'array']);
        config(['password_policy.mode' => 'enforce', 'password_policy.notice_until' => null]);

        Schema::connection('mysql')->create('OPTV2USER', function (Blueprint $table) {
            $table->increments('id');
            foreach (['USERNAME', 'PASSWORD', 'ACTIVE', 'PERNR', 'RSM', 'SSM', 'RANK', 'APLEVEL', 'DIVISION', 'FULLNAME', 'USERGROUP', 'EMAIL', 'EXPGROUP'] as $column) {
                $table->string($column)->nullable();
            }
            $table->timestamps();
        });
        Schema::connection('mysql')->create('SALESITUSERACCESS', function (Blueprint $table) {
            $table->increments('id');
            foreach (['USERID', 'MENU', 'PARENT', 'ACCESS'] as $column) {
                $table->string($column)->nullable();
            }
            $table->timestamps();
        });
        Schema::connection('mysql')->create('OPTV2LOGS', function (Blueprint $table) {
            $table->increments('id');
            foreach (['REFERENCE', 'REMARKS', 'USERID', 'DOCDATE', 'LOGTYPE', 'BASEDOCNUM'] as $column) {
                $table->string($column)->nullable();
            }
            $table->timestamps();
        });
        DB::table('OPTV2USER')->insert([
            'id' => 1, 'USERNAME' => 'ADMIN.USER', 'PASSWORD' => 'abcdefgh', 'ACTIVE' => '1',
            'PERNR' => '1000001', 'FULLNAME' => 'Admin User', 'USERGROUP' => 'admin', 'RANK' => 'ADMIN',
        ]);
        DB::table('SALESITUSERACCESS')->insert(['USERID' => 1, 'PARENT' => 'admin', 'MENU' => 'usersadmin', 'ACCESS' => 1]);
    }

    private function admin()
    {
        return $this->withSession([
            'staff' => 1, 'rank' => 'ADMIN', 'pernr' => '1000001', 'user_staff' => 'ADMIN.USER',
        ]);
    }

    private function log(string $reference, string $pernr, string $when, string $type = 'changepassword', string $remarks = 'password changed')
    {
        DB::table('OPTV2LOGS')->insert([
            'REFERENCE' => $reference, 'REMARKS' => $remarks, 'USERID' => $pernr,
            'DOCDATE' => $when, 'LOGTYPE' => $type,
        ]);
    }

    public function test_guests_are_redirected_and_non_admins_are_refused()
    {
        $this->get('/audit-log')->assertRedirect(route('login_page'));
        $this->get('/datatable_audit_log')->assertRedirect(route('login_page'));
        $this->withSession(['staff' => 1, 'rank' => 'AE'])->get('/audit-log')->assertForbidden();
        $this->withSession(['staff' => 1, 'rank' => 'AE'])->get('/datatable_audit_log')->assertForbidden();
    }

    public function test_page_renders_a_bootstrap_datatable()
    {
        $this->admin()->get('/audit-log')->assertOk()
            ->assertSee('id="audit-log-table"', false)
            ->assertSee('assets/js/features/audit_log.js', false)
            ->assertSee('assets/css/features/audit_log.css', false)
            ->assertDontSee('Employee no.')
            ->assertSee('id="audit-event"', false)
            ->assertSee('Sign-outs');
    }

    public function test_data_endpoint_returns_only_password_changes_newest_first()
    {
        $this->log('MARIA.S', '1500123', '2026-10-28 09:12:00');
        $this->log('JOSE.P', '1500456', '2026-10-28 15:40:00');
        $this->log('MARIA.S', '1500123', '2026-10-28 08:00:00', 'changeisbn', '9781234567890');

        $body = $this->admin()->getJson('/datatable_audit_log')->assertOk()->json();

        $this->assertSame(2, $body['recordsTotal']);
        $this->assertSame(2, $body['recordsFiltered']);
        $this->assertCount(2, $body['data']);
        $this->assertSame(['JOSE.P', 'MARIA.S'], array_column($body['data'], 'reference'));
        $this->assertSame([1, 2], array_column($body['data'], 'num'));
        $this->assertSame('28 Oct 2026, 3:40:00 PM', $body['data'][0]['docdate']);
        $this->assertSame('2026-10-28 15:40:00', $body['data'][0]['timestamp']);
        $this->assertSame('Password Changed', $body['data'][0]['event']);
        $this->assertSame('', $body['data'][0]['remarks']);
        $this->assertStringNotContainsString('9781234567890', json_encode($body));
    }

    public function test_data_endpoint_pages_on_the_server()
    {
        foreach (['A.ONE', 'B.TWO', 'C.THREE'] as $index => $name) {
            $this->log($name, '15000' . $index, '2026-10-2' . ($index + 1) . ' 09:00:00');
        }

        $body = $this->admin()->getJson('/datatable_audit_log?draw=7&start=1&length=1&order[0][column]=4&order[0][dir]=desc')
            ->assertOk()->json();

        $this->assertSame(7, $body['draw']);
        $this->assertSame(3, $body['recordsTotal']);
        $this->assertSame(3, $body['recordsFiltered']);
        $this->assertCount(1, $body['data']);
        $this->assertSame('B.TWO', $body['data'][0]['reference']);
        $this->assertSame(2, $body['data'][0]['num']);
        $this->assertArrayNotHasKey('userid', $body['data'][0]);
    }

    public function test_data_endpoint_searches_across_the_row()
    {
        $this->log('MARIA.S', '1500123', '2026-10-28 09:12:00');
        $this->log('JOSE.P', '1500456', '2026-10-28 15:40:00');

        $body = $this->admin()->getJson('/datatable_audit_log?search[value]=1500456')->assertOk()->json();

        $this->assertSame(2, $body['recordsTotal']);
        $this->assertSame(1, $body['recordsFiltered']);
        $this->assertSame('JOSE.P', $body['data'][0]['reference']);
    }

    public function test_data_endpoint_defaults_to_the_last_ninety_days()
    {
        $this->log('OLD.ROW', '1500001', '2026-01-05 09:00:00');
        $this->log('NEW.ROW', '1500002', '2026-11-20 09:00:00');

        $body = $this->admin()->getJson('/datatable_audit_log')->assertOk()->json();
        $this->assertSame(1, $body['recordsTotal']);
        $this->assertSame('NEW.ROW', $body['data'][0]['reference']);

        $wider = $this->admin()->getJson('/datatable_audit_log?from=2026-01-01&to=2026-11-30')->assertOk()->json();
        $this->assertSame(2, $wider['recordsTotal']);
    }

    public function test_data_endpoint_is_empty_when_nothing_is_logged()
    {
        $body = $this->admin()->getJson('/datatable_audit_log')->assertOk()->json();

        $this->assertSame(0, $body['recordsTotal']);
        $this->assertSame([], $body['data']);
    }

    public function test_paging_reads_the_audit_connection_not_the_default_one()
    {
        $this->log('A.ONE', '1500001', '2026-10-21 09:00:00');

        // Live defaults to a different database; the audit rows live on the model's connection.
        config(['database.connections.salesdata' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        config(['database.default' => 'salesdata']);

        $body = $this->admin()->getJson('/datatable_audit_log?start=0&length=10')->assertOk()->json();

        $this->assertSame(1, $body['recordsTotal']);
        $this->assertSame('A.ONE', $body['data'][0]['reference']);
    }

    public function test_the_event_group_filters_the_rows()
    {
        $this->log('PW.CHANGE', '1500001', '2026-11-20 09:00:00');
        $this->log('SIGN.IN', '1500002', '2026-11-20 10:00:00', 'login', 'signed in; ip=10.0.0.5;');
        $this->log('FAIL.ROW', '1500003', '2026-11-20 11:00:00', 'loginfailed', 'failed sign-in #1; ip=10.0.0.5;');
        $this->log('SIGN.OUT', '1500004', '2026-11-20 12:00:00', 'logout', 'signed out;');

        $all = $this->admin()->getJson('/datatable_audit_log')->json();
        $this->assertSame(4, $all['recordsTotal']);

        $cases = [
            'signin' => 'SIGN.IN',
            'failure' => 'FAIL.ROW',
            'signout' => 'SIGN.OUT',
            'account' => 'PW.CHANGE',
        ];

        foreach ($cases as $group => $expected) {
            $body = $this->admin()->getJson('/datatable_audit_log?group=' . $group)->json();
            $this->assertSame(1, $body['recordsTotal'], 'group ' . $group);
            $this->assertSame($expected, $body['data'][0]['reference'], 'group ' . $group);
        }
    }

    public function test_an_unknown_event_group_falls_back_to_everything()
    {
        $this->log('PW.CHANGE', '1500001', '2026-11-20 09:00:00');
        $this->log('SIGN.OUT', '1500004', '2026-11-20 12:00:00', 'logout', 'signed out;');

        $body = $this->admin()->getJson('/datatable_audit_log?group=whatever')->json();

        $this->assertSame(2, $body['recordsTotal']);
    }

    public function test_a_lock_row_outside_its_window_no_longer_offers_unlock()
    {
        $this->log('OLD.LOCK', '1500099', now()->subMinutes(20)->format('Y-m-d H:i:s'), 'loginlocked', 'locked; ip=10.0.0.5;');

        $rows = $this->admin()->getJson('/datatable_audit_log?from=2000-01-01')->assertOk()->json()['data'];
        $row = collect($rows)->firstWhere('event', 'Sign-in Locked');

        $this->assertNotNull($row);
        $this->assertFalse($row['unlock']);
    }

    public function test_paging_does_not_use_offset_fetch()
    {
        foreach (['A.ONE', 'B.TWO', 'C.THREE'] as $index => $name) {
            $this->log($name, '15000' . $index, '2026-10-2' . ($index + 1) . ' 09:00:00');
        }

        $captured = [];
        \DB::listen(function ($query) use (&$captured) {
            $captured[] = strtolower($query->sql);
        });

        $body = $this->admin()->getJson('/datatable_audit_log?draw=2&start=2&length=1')
            ->assertOk()->json();

        $this->assertCount(1, $body['data']);
        $this->assertSame('A.ONE', $body['data'][0]['reference']);

        foreach ($captured as $sql) {
            $this->assertStringNotContainsString(' offset ', $sql);
            $this->assertStringNotContainsString('fetch next', $sql);
        }
    }

    public function test_an_unreadable_date_falls_back_to_the_default_window()
    {
        $this->log('NEW.ROW', '1500002', '2026-11-20 09:00:00');

        $body = $this->admin()->getJson('/datatable_audit_log?from=not-a-date&to=also-not')->assertOk()->json();

        $this->assertSame(1, $body['recordsTotal']);
        $this->assertSame('NEW.ROW', $body['data'][0]['reference']);
    }
}
