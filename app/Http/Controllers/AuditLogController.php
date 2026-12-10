<?php

namespace App\Http\Controllers;

use App\Models\OPTv2Logs;
use App\Services\LoginGuard;
use App\Services\PasswordAudit;
use App\Services\SignInAudit;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class AuditLogController extends Controller
{
    /**
     * LOGTYPE => text shown in the Event column.
     */
    private const EVENTS = [
        PasswordAudit::LOG_TYPE => 'Password Changed',
        SignInAudit::FAILED => 'Sign-in Failed',
        SignInAudit::LOCKED => 'Sign-in Locked',
        SignInAudit::SUCCESS => 'Signed In',
        SignInAudit::LOGOUT => 'Signed Out',
        SignInAudit::UNLOCKED => 'Lockout Cleared',
    ];

    /**
     * DataTables column index => OPTV2LOGS column. Integer keys are the
     * indexes sent by the browser; only these may reach the ORDER BY.
     */
    private const ORDER_COLUMNS = [
        1 => 'REFERENCE',
        2 => 'LOGTYPE',
        3 => 'REMARKS',
        4 => 'DOCDATE',
    ];

    /**
     * Dropdown groups. An unknown value means "all".
     */
    private const GROUPS = [
        'signin' => [SignInAudit::SUCCESS],
        'failure' => [SignInAudit::FAILED, SignInAudit::LOCKED, SignInAudit::UNLOCKED],
        'signout' => [SignInAudit::LOGOUT],
        'account' => [PasswordAudit::LOG_TYPE],
    ];

    private const DEFAULT_WINDOW_DAYS = 90;

    private const MAX_PAGE = 1000;

    public function index(Request $request)
    {
        return $this->guard($request) ?? view('audit_log');
    }

    public function data(Request $request, SignInAudit $signIns)
    {
        $blocked = $this->guard($request);
        if ($blocked) {
            return $blocked;
        }

        $draw = (int) $request->input('draw', 0);
        $start = max(0, (int) $request->input('start', 0));
        $length = (int) $request->input('length', 10);
        $length = $length < 1 ? self::MAX_PAGE : min($length, self::MAX_PAGE);
        $search = trim((string) $request->input('search.value', ''));

        $types = self::GROUPS[(string) $request->input('group', 'all')] ?? array_keys(self::EVENTS);

        $query = OPTv2Logs::query()->whereIn('LOGTYPE', $types);
        $this->applyWindow($query, $request);

        $total = (clone $query)->count();

        if ($search !== '') {
            $like = '%' . $search . '%';
            $query->where(function ($inner) use ($like) {
                $inner->where('REFERENCE', 'like', $like)
                    ->orWhere('USERID', 'like', $like)
                    ->orWhere('REMARKS', 'like', $like)
                    ->orWhere('LOGTYPE', 'like', $like);
            });
        }

        $filtered = (clone $query)->count();

        $column = self::ORDER_COLUMNS[(int) $request->input('order.0.column', 4)] ?? 'DOCDATE';
        $direction = strtolower((string) $request->input('order.0.dir', 'desc')) === 'asc' ? 'asc' : 'desc';

        $entries = $this->pageEntries($request, $types, $search, $column, $direction, $start, $length);

        $unlocked = $signIns->unlockIndex();

        $rows = [];
        $number = $start;
        foreach ($entries as $entry) {
            $type = (string) $entry->LOGTYPE;
            $username = trim((string) $entry->REFERENCE);
            $ip = $signIns->ipFromRemarks($entry->REMARKS);
            // Only the lock row can be cleared; a single failure is not a lock.
            $isLockEvent = $type === SignInAudit::LOCKED;
            // A lock ends on its own after LOCK_MINUTES; after that there is
            // nothing to clear, so the row must stop offering the action.
            $withinWindow = $entry->DOCDATE
                && Carbon::parse($entry->DOCDATE)->greaterThan(now()->subMinutes(LoginGuard::LOCK_MINUTES));

            $rows[] = [
                'num' => ++$number,
                'reference' => $entry->REFERENCE,
                'event' => self::EVENTS[$type] ?? Str::headline($type),
                'remarks' => $this->details($type, (string) $entry->REMARKS, $ip),
                'ip' => $ip,
                'unlock' => $isLockEvent && $ip !== null && $withinWindow
                    && ($unlocked[$username]['all'] ?? 0) < (int) $entry->id
                    && ($unlocked[$username][$ip] ?? 0) < (int) $entry->id,
                'docdate' => $entry->DOCDATE
                    ? Carbon::parse($entry->DOCDATE)->format('d M Y, g:i:s A')
                    : '',
                'timestamp' => $entry->DOCDATE
                    ? Carbon::parse($entry->DOCDATE)->format('Y-m-d H:i:s')
                    : '',
            ];
        }

        return response()->json([
            'draw' => $draw,
            'recordsTotal' => $total,
            'recordsFiltered' => $filtered,
            'data' => $rows,
        ]);
    }

    /**
     * Human line for the Details column. The stored remark stays machine
     * readable (`ip=…;` is parsed for the action), and the event column already
     * names the event, so the detail must not repeat it.
     */
    private function details(string $type, string $remarks, ?string $ip): string
    {
        $address = $ip === null ? '' : 'IP = ' . $ip;
        $suffix = $address === '' ? '' : '; ' . $address;

        switch ($type) {
            case SignInAudit::FAILED:
                $attempt = preg_match('/#(\d+)/', $remarks, $match) ? $match[1] : '1';

                return 'Failure #' . $attempt . $suffix;

            case SignInAudit::LOCKED:
                return 'Locked for ' . LoginGuard::LOCK_MINUTES . ' minutes' . $suffix;

            case SignInAudit::SUCCESS:
                return $address;

            case SignInAudit::LOGOUT:
                return '';

            case SignInAudit::UNLOCKED:
                $by = preg_match('/unlocked by ([^;]+);/', $remarks, $match) ? trim($match[1]) : 'audit screen';

                return 'Cleared by ' . ucfirst($by) . $suffix;

            case PasswordAudit::LOG_TYPE:
                return '';

            default:
                return Str::headline($remarks);
        }
    }

    /**
     * Clear a lockout by writing an unlock marker. History is never deleted.
     */
    public function unlock(Request $request, SignInAudit $audit)
    {
        $blocked = $this->guard($request);
        if ($blocked) {
            return $blocked;
        }

        $data = $request->validate([
            'username' => 'required|string|max:50',
            'ip' => 'nullable|ip',
        ]);

        $username = trim((string) $data['username']);
        $ip = trim((string) ($data['ip'] ?? ''));
        $ip = $ip === '' ? null : $ip;

        // Nothing is locked any more: do not add a marker for a lock that
        // already expired, and say so in a way the screen can show.
        if ($ip !== null && !app(LoginGuard::class)->isLocked($username, $ip)) {
            $message = 'No active lock for ' . $username . ' at ' . $ip . '.';

            if ($request->expectsJson()) {
                return response()->json(['cleared' => false, 'message' => $message]);
            }

            return back()->with('successmessage', $message);
        }

        $audit->unlocked($username, $ip, 'audit screen');
        $message = 'Lockout cleared for ' . $username . '.';

        if ($request->expectsJson()) {
            return response()->json(['cleared' => true, 'message' => $message]);
        }

        return back()->with('successmessage', $message);
    }

    /**
     * One page of rows without OFFSET/FETCH.
     *
     * The live SQL Server rejects `OFFSET … FETCH`, which Laravel 8 emits for
     * any page after the first. ROW_NUMBER works on every supported version.
     *
     * @return array<int, object>
     */
    private function pageEntries(Request $request, array $types, string $search, string $column, string $direction, int $start, int $length): array
    {
        [$from, $to] = $this->bounds($request);

        $sql = 'select * from (select *, row_number() over (order by ['
            . $column . '] ' . $direction . ', [id] ' . $direction . ') as row_num'
            . ' from [OPTV2LOGS] where [LOGTYPE] in (' . implode(',', array_fill(0, count($types), '?')) . ')'
            . ' and [DOCDATE] >= ?';

        $bindings = array_values($types);
        $bindings[] = $from->startOfDay()->format('Y-m-d H:i:s');

        if ($to) {
            $sql .= ' and [DOCDATE] <= ?';
            $bindings[] = $to->endOfDay()->format('Y-m-d H:i:s');
        }

        if ($search !== '') {
            $like = '%' . $search . '%';
            $sql .= ' and ([REFERENCE] like ? or [USERID] like ? or [REMARKS] like ? or [LOGTYPE] like ?)';
            array_push($bindings, $like, $like, $like, $like);
        }

        $sql .= ') ranked where row_num between ? and ?';
        $bindings[] = $start + 1;
        $bindings[] = $start + $length;

        // Raw queries use the default connection, and live defaults to a
        // different database. Always pin to the table's own connection.
        $connection = (new OPTv2Logs())->getConnectionName();

        return \DB::connection($connection)->select($sql, $bindings);
    }

    /**
     * Default window keeps the query bounded. Both bounds are optional and
     * ignored when unreadable, so a bad query string cannot empty the screen.
     */
    private function applyWindow($query, Request $request): void
    {
        [$from, $to] = $this->bounds($request);

        $query->where('DOCDATE', '>=', $from->startOfDay()->format('Y-m-d H:i:s'));

        if ($to) {
            $query->where('DOCDATE', '<=', $to->endOfDay()->format('Y-m-d H:i:s'));
        }
    }

    /**
     * @return array{0: Carbon, 1: Carbon|null}
     */
    private function bounds(Request $request): array
    {
        $from = $this->date($request->input('from')) ?? now()->subDays(self::DEFAULT_WINDOW_DAYS);
        $to = $this->date($request->input('to'));

        return [$from, $to];
    }

    private function date($value): ?Carbon
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * Admins only. Returns a response to send back, or null when the request may continue.
     */
    private function guard(Request $request)
    {
        if (!$request->session()->has('staff')) {
            return redirect()->route('login_page');
        }

        if (trim((string) $request->session()->get('rank')) !== 'ADMIN') {
            abort(403);
        }

        return null;
    }
}
