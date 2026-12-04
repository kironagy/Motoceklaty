<?php

namespace App\Domain\Asfoora;

use App\Models\AsfooraAction;
use App\Models\InstallmentRequest;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Owner 2026-12-01: «عايز اقدر اتحكم ف اي حاجه ف السيستم من خلال عصفوره». One tool adds, edits or deletes
 * any business record, through the model (its hooks, logs and notifications run as from the page).
 * She prepares the change - every field old → new - and it is applied only when he says «نفّذ».
 * Passwords, permissions and the owner flag are never touched; a request's status and employee keep
 * their own tools (they message the customer and record the move).
 */
class RecordChanges
{
    public const KIND = 'record_change';

    public const MAX_OPS = 50;

    /** key => [model, label, actions, fields (null = all fillable), blocked fields] */
    public const MODELS = [
        'request' => [\App\Models\InstallmentRequest::class, 'طلب تقسيط', ['update', 'delete'], null, ['status', 'staff_id', 'pending_staff_id', 'status_updated_by']],
        'advance' => [\App\Models\EmployeeAdvanceRequest::class, 'طلب سلفة', ['create', 'update', 'delete'], null, []],
        'vacation' => [\App\Models\EmployeeVacationRequest::class, 'طلب إجازة', ['create', 'update', 'delete'], null, []],
        'attendance' => [\App\Models\Attendance::class, 'حضور وانصراف', ['create', 'update', 'delete'], null, []],
        'bonus' => [\App\Models\EmployeeBonus::class, 'مكافأة', ['create', 'update', 'delete'], null, []],
        'deduction' => [\App\Models\EmployeeDeduction::class, 'خصم', ['create', 'update', 'delete'], null, []],
        'expense' => [\App\Models\TreasuryExpense::class, 'مصروف خزنة', ['create', 'update', 'delete'], null, []],
        'expense_item' => [\App\Models\TreasuryExpenseItem::class, 'بند مصروف', ['create', 'update', 'delete'], null, []],
        'letter' => [\App\Models\Letter::class, 'جواب', ['update', 'delete'], null, []],
        'inventory_item' => [\App\Models\InventoryItem::class, 'قطعة في المخزون', ['update', 'delete'], null, ['inventory_id', 'sold_at', 'sold_by', 'returned_at']],
        'task' => [\App\Models\DailyTask::class, 'مهمة', ['create', 'update', 'delete'], null, []],
        'target' => [\App\Models\Target::class, 'تارجت', ['create', 'update', 'delete'], null, []],
        'machine' => [\App\Models\Machine::class, 'مكنة (موديل)', ['update', 'delete'], null, []],
        // owner 2026-12-01: «امسح يوزر حسام تي ورودينا» - deleting an employee too, never an owner (as the staff page)
        'staff' => [\App\Models\Staff::class, 'موظف', ['update', 'delete'], ['name', 'monthly_salary', 'attendance_time', 'departure_time', 'warehouse_id', 'branch_id',
            'can_clock_in_any_branch', 'is_showroom_employee', 'is_company_employee', 'installment_system_id', 'notify_whatsapp'], []],
    ];

    /** never written, whatever the model */
    private const NEVER = ['id', 'password', 'remember_token', 'is_hitler', 'is_super_admin', 'is_admin', 'permissions', 'role_id', 'created_at', 'updated_at', 'deleted_at'];

    public static function describe(): string
    {
        return collect(self::MODELS)->map(fn ($m, $key) => $key.' ('.$m[1].': '.implode('/', $m[2]).')')->implode('، ');
    }

    /** @return list<string> */
    public static function fields(string $key): array
    {
        [$class, , , $only, $blocked] = self::MODELS[$key];
        $fields = $only ?? (new $class)->getFillable();

        return array_values(array_diff($fields, $blocked, self::NEVER));
    }

    /**
     * Checks every operation and saves them as one pending action - nothing changes yet.
     *
     * @param  list<array{model: string, action: string, id?: int, ids?: list<int>, fields?: array}>  $ops
     */
    public static function prepare(array $ops, int $chatId): array
    {
        if ($ops === [] || count($ops) > self::MAX_OPS) {
            throw new \InvalidArgumentException('Give 1-'.self::MAX_OPS.' operations.');
        }
        $items = [];
        foreach (array_values($ops) as $i => $op) {
            $key = (string) ($op['model'] ?? '');
            if (! isset(self::MODELS[$key])) {
                throw new \InvalidArgumentException("Unknown model «{$key}». Use one of: ".implode(', ', array_keys(self::MODELS)).'. Other things have their own tools or cannot be changed.');
            }
            [$class, $label, $actions] = self::MODELS[$key];
            $action = (string) ($op['action'] ?? '');
            if (! in_array($action, $actions, true)) {
                throw new \InvalidArgumentException("{$label} allows only: ".implode(', ', $actions).'.');
            }
            $fields = (array) ($op['fields'] ?? []);
            $allowed = self::fields($key);
            if ($bad = array_values(array_diff(array_keys($fields), $allowed))) {
                $hint = $key === 'request' && array_intersect($bad, ['status', 'staff_id']) ? ' A request\'s status: change_status; its employee: transfer_requests.' : '';
                throw new \InvalidArgumentException('Not a field you can set on '.$label.': '.implode(', ', $bad).'. Allowed: '.implode(', ', $allowed).'.'.$hint);
            }
            if ($action !== 'delete' && $fields === []) {
                throw new \InvalidArgumentException('Give the fields to set.');
            }
            if ($action === 'create') {
                $items[] = ['op' => $i, 'model' => $key, 'action' => 'create', 'id' => null, 'before' => [], 'after' => $fields];

                continue;
            }
            $ids = array_values(array_unique(array_map('intval', (array) ($op['ids'] ?? (isset($op['id']) ? [$op['id']] : [])))));
            if ($ids === []) {
                throw new \InvalidArgumentException('Give the id (or ids) of the '.$label.' to '.$action.'.');
            }
            $found = $class::query()->whereKey($ids)->get()->keyBy(fn ($m) => (int) $m->getKey());
            if ($missing = array_values(array_diff($ids, $found->keys()->all()))) {
                throw new \InvalidArgumentException("No {$label} with id ".implode(', ', $missing).' - look it up first.');
            }
            foreach ($ids as $id) {
                $record = $found[$id];
                if ($action === 'delete') {
                    self::mayDelete($key, $record);
                }
                $before = $action === 'delete' ? self::summary($record) : collect($fields)->keys()->mapWithKeys(fn ($f) => [$f => self::plain($record->getAttribute($f))])->all();
                if ($action === 'delete' && $key === 'staff') {
                    $before = ['الاسم' => (string) $record->name, 'هيتمسح معاه' => self::staffCascade((int) $id)];
                }
                $items[] = ['op' => $i, 'model' => $key, 'action' => $action, 'id' => $id, 'before' => $before, 'after' => $action === 'delete' ? [] : $fields];
            }
        }
        if (count($items) > self::MAX_OPS) {
            throw new \InvalidArgumentException('That is more than '.self::MAX_OPS.' records in one go - split it.');
        }
        // live 2026-12-01: four identical deletes piled up waiting - the newest replaces the ones before it
        AsfooraAction::where('asfoora_chat_id', $chatId)->where('kind', self::KIND)->where('status', 'pending')->update(['status' => 'cancelled']);
        $action = AsfooraAction::create(['asfoora_chat_id' => $chatId, 'kind' => self::KIND, 'payload' => ['items' => $items, 'answer_id' => AsfooraTools::$answerId], 'status' => 'pending']);

        return [
            '_action' => $action->id,
            'prepared' => count($items),
            'preview' => array_map(fn ($it) => self::line($it), $items),
            'note' => 'Nothing changed yet. Tell him exactly what will change (the preview) and that it runs when he presses «نفّذ» (on WhatsApp: replies «نفّذ»).',
        ];
    }

    /**
     * Deleting an employee deletes his rows with him (the database cascades) - she says what before he confirms.
     * Live 2026-12-01: attendance, advances, bonuses, deductions, vacations, treasury expenses, his WhatsApp bot.
     */
    public static function staffCascade(int $staffId): string
    {
        $gone = ['attendances' => 'يوم حضور', 'employee_advance_requests' => 'سلفة', 'employee_bonuses' => 'مكافأة', 'employee_deductions' => 'خصم',
            'employee_vacation_requests' => 'إجازة', 'daily_tasks' => 'مهمة'];
        $parts = [];
        foreach ($gone as $table => $label) {
            $column = $table === 'daily_tasks' ? 'assigned_to' : 'staff_id';
            $n = \Illuminate\Support\Facades\Schema::hasTable($table) ? DB::table($table)->where($column, $staffId)->count() : 0;
            if ($n) {
                $parts[] = $n.' '.$label;
            }
        }
        // live 2026-12-01: a request deleted in September was counted as his - only the live ones
        $requests = DB::table('installment_requests')->where('staff_id', $staffId)->whereNull('deleted_at')->count();

        $bots = DB::table('whatsapp_bots')->where('staff_id', $staffId)->pluck('name')->all();

        return ($parts ? implode('، ', $parts) : 'مفيش')
            .($bots ? ' - وبوته ('.implode('، ', $bots).') مش هيتمسح: هيتنقل باسمك بعملائه ومحادثاته' : '')
            .($requests ? ' - و'.$requests.' طلب عليه هيفضلوا من غير موظف (حوّلهم الأول لو عايزهم مع حد)' : '');
    }

    /** what the pages also refuse to delete */
    private static function mayDelete(string $key, Model $record): void
    {
        if ($key === 'staff' && ($record->is_hitler || (int) $record->getKey() === (int) auth('filament')->id())) {
            throw new \InvalidArgumentException("{$record->name} is an owner (or you) - an owner is never deleted.");
        }
        // the treasury's history would go with him (the database cascades) - not through a chat
        if ($key === 'staff' && ($n = DB::table('treasury_expenses')->where('staff_id', $record->getKey())->count())) {
            throw new \InvalidArgumentException("{$record->name} recorded {$n} treasury expenses - deleting him deletes them. Tell the owner; it is not done from here.");
        }
        // live 2026-12-05: «امسحهم» on four tricycle models - the database would have taken 72 installment
        // requests with them (cascade) and refused over their applications. A model in use is switched off instead.
        if ($key === 'machine') {
            $reqs = DB::table('installment_requests')->where('machine_id', $record->getKey())->count();
            $apps = DB::table('applications')->where('machine_id', $record->getKey())->count();
            if ($reqs || $apps) {
                throw new \InvalidArgumentException("{$record->name} is on {$reqs} installment requests and {$apps} applications - deleting it would delete those requests. It is not deleted; offer to switch it off instead (update is_active=false), which hides it from new requests.");
            }
        }
        if ($key === 'inventory_item' && $record->sold_at && ! $record->returned_at) {
            throw new \InvalidArgumentException('That piece is sold (its letter holds the sale) - delete the letter, or return it first.');
        }
    }

    /** runs a pending action as the owner who confirmed it */
    public static function apply(AsfooraAction $action, int $staffId): array
    {
        $done = 0;
        $skipped = [];
        $failed = [];
        $created = [];
        foreach ((array) ($action->payload['items'] ?? []) as $it) {
            $label = self::MODELS[$it['model']][1] ?? $it['model'];
            try {
                InstallmentRequest::viaAsfoora(function () use ($it, $staffId, &$done, &$skipped, &$created) {
                    DB::transaction(function () use ($it, $staffId, &$done, &$skipped, &$created) {
                        [$class] = self::MODELS[$it['model']];
                        $fields = self::resolve((array) $it['after'], $created);
                        if ($it['action'] === 'create') {
                            $record = new $class;
                            $record->fill($fields);
                            self::reviewed($record, $staffId);
                            $record->save();
                            self::log($record, 'created', $staffId, $record->getAttributes(), []);
                            $created[$it['op']] = $record->getKey();
                            $done++;

                            return;
                        }
                        $record = $class::query()->lockForUpdate()->find($it['id']);
                        // changed by someone since she showed it: left alone, he sees it
                        if (! $record || ($it['action'] === 'update' && collect($it['before'])->contains(fn ($v, $f) => self::plain($record->getAttribute($f)) !== $v))) {
                            $skipped[] = $it['model'].' #'.$it['id'];

                            return;
                        }
                        if ($it['action'] === 'delete') {
                            // live 2026-12-01: deleting Hossam T took his WhatsApp bot, and with it its customers and
                            // their applications (the database cascades). His numbers stay: they move to the owner.
                            if ($it['model'] === 'staff') {
                                DB::table('whatsapp_bots')->where('staff_id', $record->getKey())->update(['staff_id' => $staffId]);
                            }
                            \Illuminate\Support\Facades\Log::info('Asfoora deleted a record', ['by' => $staffId, 'model' => $it['model'], 'row' => $record->getAttributes()]);
                            $record->delete();
                            self::log($record, 'deleted', $staffId, [], $record->getAttributes());
                        } else {
                            $record->fill($fields);
                            self::reviewed($record, $staffId);
                            $old = array_intersect_key($record->getOriginal(), $record->getDirty());
                            $new = $record->getDirty();
                            $record->save();
                            self::log($record, 'updated', $staffId, $new, $old);
                        }
                        $done++;
                    });
                });
            } catch (\Throwable $e) {
                report($e);
                // a raw SQL error told him nothing - say what it means
                $why = str_contains($e->getMessage(), '1451') ? 'مربوط بسجلات تانية في السيستم فما اتمسحش' : mb_substr($e->getMessage(), 0, 150);
                $failed[] = $label.' #'.($it['id'] ?? 'جديد').': '.$why;
            }
        }
        $result = ['done' => $done, 'skipped' => $skipped, 'failed' => $failed, 'created' => array_values($created)];
        $action->update(['status' => 'applied', 'applied_by' => $staffId, 'applied_at' => now(), 'result' => $result]);

        return $result;
    }

    /** one line for him: «طلب سلفة #12: المبلغ 500 ← 700» */
    public static function line(array $it): string
    {
        $label = self::MODELS[$it['model']][1] ?? $it['model'];
        $what = ['create' => 'إضافة', 'update' => 'تعديل', 'delete' => 'مسح'][$it['action']] ?? $it['action'];
        $head = $what.' '.$label.($it['id'] ? ' #'.$it['id'] : '');
        if ($it['action'] === 'delete') {
            return $head.' ('.collect($it['before'])->map(fn ($v, $f) => $f.': '.$v)->take(4)->implode('، ').')';
        }
        $parts = collect($it['after'])->map(fn ($v, $f) => $f.': '.(array_key_exists($f, $it['before']) ? self::plain($it['before'][$f]).' ← ' : '').self::plain($v));

        return $head.': '.$parts->implode('، ');
    }

    /**
     * Owner 2026-12-01: every change through her shows in the log as «فلان بواسطة عصفورة». Models that keep
     * their own log (requests, letters, inventory, treasury) already wrote it; the rest get one row here.
     */
    public static function log(Model $record, string $event, int $staffId, array $new, array $old): void
    {
        if (in_array(\Spatie\Activitylog\Traits\LogsActivity::class, class_uses_recursive($record), true)) {
            return;
        }
        $clean = fn (array $a) => array_diff_key($a, array_flip(['updated_at', 'created_at', 'password', 'remember_token']));
        activity()->performedOn($record)->causedBy(\App\Models\Staff::find($staffId))->event($event)
            ->withProperties(array_filter(['attributes' => $clean($new), 'old' => $clean($old), 'via' => 'asfoora']))
            ->log($event);
    }

    /** a reviewed request (advance, vacation) records who decided it */
    private static function reviewed(Model $record, int $staffId): void
    {
        if (in_array('reviewed_by', $record->getFillable(), true) && $record->isDirty('status') && in_array($record->status, ['approved', 'rejected'], true)) {
            $record->reviewed_by = $staffId;
            $record->reviewed_at = now();
        }
    }

    /** «@0» in a value = the id of the record operation 0 created (an expense, then its items) */
    private static function resolve(array $fields, array $created): array
    {
        return array_map(fn ($v) => is_string($v) && preg_match('/^@(\d+)$/', $v, $m) && isset($created[(int) $m[1]]) ? $created[(int) $m[1]] : $v, $fields);
    }

    private static function summary(Model $record): array
    {
        return collect($record->attributesToArray())->except(self::NEVER)->filter(fn ($v) => is_scalar($v) && $v !== '')->map(fn ($v) => self::plain($v))->take(8)->all();
    }

    private static function plain(mixed $v): string
    {
        if ($v instanceof \DateTimeInterface) {
            return $v->format('Y-m-d H:i');
        }
        if (is_bool($v)) {
            return $v ? '1' : '0';
        }

        return is_scalar($v) || $v === null ? mb_substr((string) $v, 0, 80) : mb_substr(json_encode($v, JSON_UNESCAPED_UNICODE), 0, 80);
    }
}
