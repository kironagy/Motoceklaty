<?php

namespace App\Domain\Asfoora;

use App\Filament\Resources\DeliveryResource;
use App\Models\InstallmentRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Owner 2026-11-26: the tools «عصفورة» answers with. All of them only read. The common questions
 * (how many requests, whose, which are stuck and why, what happened to request X) have their own
 * tools with the right joins; anything else goes through run_sql (ReadOnlyQuery).
 */
class AsfooraTools
{
    /** what the AI gets of a list (the Excel export runs it again in full, up to EXPORT_ROWS) */
    private const LIST_LIMIT = 200;

    private const LIST_DEFAULT = 30;

    public const EXPORT_ROWS = 20000;

    /** the chat being answered - its uploaded sheet is the one the sheet tools read */
    public static ?int $chatId = null;

    /** the answer being made - a request is filed only after a summary shown in an earlier answer */
    public static ?int $answerId = null;

    public static function uploadedFile(): ?array
    {
        if (! self::$chatId) {
            return null;
        }
        $meta = \App\Models\AsfooraMessage::where('asfoora_chat_id', self::$chatId)->where('role', 'user')
            ->where('meta', 'like', '%"file"%')->latest('id')->value('meta');
        $meta = is_string($meta) ? json_decode($meta, true) : $meta;

        return $meta['file'] ?? null;
    }

    /** @return list<array{name: string, description: string, parameters: array}> */
    public static function declarations(): array
    {
        $statuses = array_keys(DeliveryResource::STATUS_LABELS);
        $filters = [
            'from' => ['type' => 'string', 'description' => 'First day, YYYY-MM-DD (Cairo). Leave out for no lower bound.'],
            'to' => ['type' => 'string', 'description' => 'Last day included, YYYY-MM-DD (Cairo).'],
            'date_field' => ['type' => 'string', 'enum' => ['created_at', 'status_updated_at'], 'description' => 'created_at = when the request was uploaded (default); status_updated_at = when its status last changed.'],
            'statuses' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => $statuses], 'description' => 'Only these status codes.'],
            'staff' => ['type' => 'string', 'description' => 'The request\'s owner: the employee\'s number (best, from the staff list), or part of their name or login email.'],
            'installment_type' => ['type' => 'string', 'description' => 'Part of the installment system name (أمان، حالا، مايلو ...).'],
            'search' => ['type' => 'string', 'description' => 'Part of the customer\'s name, phone or national id.'],
            'reason' => ['type' => 'string', 'description' => 'Words in the reason (Aman\'s words, the employee\'s note), e.g. «غير مقيم». Every word must appear, in any order (spelling ة/ه ى/ي alike); «|» separates alternatives, e.g. «مرفوض قبل|طلب سابق».'],
            'source' => ['type' => 'string', 'enum' => ['bot', 'staff'], 'description' => 'bot = made by the WhatsApp bot (request_type bot); staff = entered by an employee. Test requests (fake) are always left out.'],
            'offset' => ['type' => 'integer', 'description' => 'Skip this many (paging through more than 200).'],
        ];

        return [
            [
                'name' => 'requests_report',
                'description' => 'Counts installment requests (الطلبات) with filters, grouped by employee, status, installment system, day or machine. Use for "how many / whose / per employee" questions.',
                'parameters' => ['type' => 'object', 'properties' => $filters + [
                    'group_by' => ['type' => 'string', 'enum' => ['staff', 'status', 'installment_type', 'day', 'machine'], 'description' => 'Default staff.'],
                    'compare' => ['type' => 'boolean', 'description' => 'Also count the period of the same length right before from..to (needs both), with the change for each group.'],
                ]],
            ],
            [
                'name' => 'staff_load',
                'description' => 'How many requests an employee has NOW («حبيبة معاها كام طلب»، «على يوزرها كام»، «معاه إيه دلوقتي»): the open ones (still worked on) by status, apart from the finished ones (canceled, delivered, rejected) that stay on the name. The one source for this question - always the same numbers, no period.',
                'parameters' => ['type' => 'object', 'properties' => ['staff' => ['type' => 'string', 'description' => 'The employee\'s number from the staff list.']], 'required' => ['staff']],
            ],
            [
                'name' => 'list_requests',
                'description' => 'Lists installment requests with filters: id, customer name, national id and phones, status, employee, system, machine, reason (سبب) and notes, dates. Newest first, at most 200.',
                'parameters' => ['type' => 'object', 'properties' => $filters + [
                    'limit' => ['type' => 'integer', 'description' => 'At most 200, default 30. When the user wants the whole list pass 200 and page with offset until shown reaches total_matching - never stop at the default. The Excel export always has all of them.'],
                ]],
            ],
            [
                'name' => 'requests_with_history',
                'description' => 'Requests with the story of who held them: who uploaded it, every employee it moved between, who it was taken from (the last real employee before a parking account such as «متوقف»/«مرفوض»), who has it now, whether it is still with its employee, Aman\'s own words (aman_reason), the employee\'s note (staff_note), and how many times its data was edited (edits; edited_by = who and how often - an edit by an earlier holder is not the current one\'s; last_edit = who and when; summary.edited / summary.edited_by count over all matching). Use it for stuck / rejected / approved request reports and for "who uploaded / who took it" questions. Same filters as list_requests, or ids.',
                'parameters' => ['type' => 'object', 'properties' => $filters + [
                    'ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'Only these request numbers.'],
                    'limit' => ['type' => 'integer', 'description' => 'At most 100. Up to 100 matching come all at once; more: summary counts cover all of them and the Excel export has every one.'],
                ]],
            ],
            [
                'name' => 'make_report_files',
                'description' => 'After YOU have read the requests (requests_with_history) and decided, sorts them into groups. Many requests: call it several times, a batch of up to 80 ids each - a group with the same title collects every batch.  - e.g. «الطلبات الميتة» and «طلبات ينفع نقاوح فيها» - each group becomes its own Excel file (with every column of requests_with_history plus your note on each request) and its own download button. Can colour rows. Nothing in the system is changed.',
                'parameters' => ['type' => 'object', 'properties' => [
                    'groups' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                        'title' => ['type' => 'string', 'description' => 'The file\'s name, e.g. «المرفوض الميت - نوفمبر».'],
                        'ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'Every request number in this group.'],
                        'notes' => ['type' => 'array', 'description' => 'Why each request is in this group, a few words each.', 'items' => ['type' => 'object', 'properties' => [
                            'id' => ['type' => 'integer'], 'note' => ['type' => 'string'],
                        ], 'required' => ['id', 'note']]],
                    ], 'required' => ['title', 'ids']]],
                    'highlight' => ['type' => 'array', 'description' => 'Colour the rows whose column equals a value, e.g. status = «متوقف امان» in yellow.', 'items' => ['type' => 'object', 'properties' => [
                        'column' => ['type' => 'string', 'enum' => ['status', 'current_staff', 'taken_from', 'uploaded_by']],
                        'value' => ['type' => 'string'],
                        'color' => ['type' => 'string', 'enum' => ['yellow', 'red', 'green', 'orange', 'blue']],
                    ], 'required' => ['column', 'value', 'color']]],
                ], 'required' => ['groups']],
            ],
            [
                'name' => 'sort_requests',
                'description' => 'Every request lands in exactly one group, so besides the groups he asked for always add one for the rest (e.g. «باقي المرفوض - رفض عادي») - «محتاج مراجعة» is added for you, only for what is unclear. Sorts MANY requests (any number) into groups by reading each one\'s Aman reason and employee note - e.g. «الميتة» / «ينفع نقاوح فيها» / «محتاج مراجعة». Give the filters and each group with its rule; the requests are read in batches for you and every group becomes its own Excel file with a note on each request. Use it instead of reading the requests yourself when there are more than ~40.',
                'parameters' => ['type' => 'object', 'properties' => $filters + [
                    'groups' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                        'title' => ['type' => 'string', 'description' => 'The file\'s name, e.g. «المرفوض الميت - نوفمبر».'],
                        'rule' => ['type' => 'string', 'description' => 'Which requests belong here, in plain words.'],
                    ], 'required' => ['title', 'rule']]],
                    'highlight' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                        'column' => ['type' => 'string', 'enum' => ['status', 'current_staff', 'taken_from', 'uploaded_by']],
                        'value' => ['type' => 'string'],
                        'color' => ['type' => 'string', 'enum' => ['yellow', 'red', 'green', 'orange', 'blue']],
                    ], 'required' => ['column', 'value', 'color']]],
                ], 'required' => ['groups']],
            ],
            [
                'name' => 'read_sheet',
                'description' => 'Reads the Excel/CSV sheet the owner uploaded in this chat: its sheets, their headers and row counts, and rows (up to 100 from offset).',
                'parameters' => ['type' => 'object', 'properties' => [
                    'sheet' => ['type' => 'string', 'description' => 'Which sheet (default the first).'],
                    'offset' => ['type' => 'integer'], 'limit' => ['type' => 'integer'],
                ]],
            ],
            [
                'name' => 'aman_sheet_changes',
                'description' => 'For Aman\'s sheet the owner uploaded (customer, showroom, Aman request number, status, amount, comment): finds the showroom\'s requests and their status changes - Active = استلم المكنة, Rejected = رفض, Canceled = ملغي, توقيع = موافقة (not taken the machine yet), what Aman wants = متوقف امان, a row with only Aman\'s request number (empty status) = تحت الاستعلام (only for a request not yet past it), with Aman\'s comment as the reason. apply=true CHANGES them now (when he asks to update/change the statuses); without it only a preview with a «نفّذ» button (when he only asks to compare/check). Returns counts and a few examples.',
                'parameters' => ['type' => 'object', 'properties' => [
                    'apply' => ['type' => 'boolean', 'description' => 'true = change the statuses now. He asked to change/update them.'],
                    'showroom' => ['type' => 'string', 'description' => 'Only rows of this showroom (default «موتوجيت»).'],
                    'sheets' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Only these sheets (e.g. one month). Default all.'],
                ]],
            ],
            [
                'name' => 'change_status',
                'description' => 'CHANGES the status of requests now, as if the owner did it from the request page: the customer gets the usual WhatsApp message of the new status (with the reason), the log shows the owner. For "غيّر حالة الطلب ده لـ..." or a sheet of request numbers he wants set to a status (read it with read_sheet first). A list where requests have their own status or reason («3999 الرقم غلط / 3885 مغلق») goes in ONE call as items, each request with its own words - never one reason joined for all, never a first call with a guessed reason. At most 500 per call.',
                'parameters' => ['type' => 'object', 'properties' => [
                    'items' => ['type' => 'array', 'description' => 'Each request with its own status and reason, as he wrote them. Use instead of ids/status/reason.', 'items' => ['type' => 'object', 'properties' => [
                        'id' => ['type' => 'integer'], 'status' => ['type' => 'string', 'enum' => $statuses], 'reason' => ['type' => 'string'],
                        'reason_from' => ['type' => 'string', 'enum' => ['aman', 'staff'], 'description' => 'aman = this reason is Aman\'s reply (a line of an Aman sheet); staff = the showroom\'s note.'],
                    ], 'required' => ['id', 'status']]],
                    'ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'Request numbers (all the same status and reason).'],
                    'status' => ['type' => 'string', 'enum' => $statuses],
                    'reason' => ['type' => 'string', 'description' => 'The reason / note (the limit for موافقة, what is missing for متوقف, why for رفض).'],
                    'reason_from' => ['type' => 'string', 'enum' => ['aman', 'staff'], 'description' => 'aman = the reason is Aman\'s reply (رد أمان); staff = the showroom\'s note (default).'],
                    'notify_customers' => ['type' => 'boolean', 'description' => 'Required when any request becomes رفض (rejected) or الطلب ملغي (canceled): true = the customers get the reject / cancel WhatsApp message, false = the status changes quietly. Only what the owner said - ASK him first («أبعت للعملا رسالة الرفض/الإلغاء ولا لأ؟») unless his message already says it. Never guess.'],
                ]],
            ],
            [
                'name' => 'transfer_requests',
                'description' => 'MOVES requests to another employee now ("حوّل الطلب ده لفلان"، "حوّل طلبات فلان المتوقفة لعلان"): get the numbers first (list_requests / run_sql), then call with them. The log shows the owner moved them. At most 500 per call.',
                'parameters' => ['type' => 'object', 'properties' => [
                    'ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'Request numbers.'],
                    'to_staff' => ['type' => 'string', 'description' => 'The employee named in THIS message: his name as in the staff list (e.g. «sama» when he wrote «لسما») or his number. Read it from this message every time - never reuse the employee of an earlier transfer.'],
                    'as_written' => ['type' => 'string', 'description' => 'The employee\'s name exactly as the owner wrote it in his message («سما», «حبيبه»). It is checked against his message.'],
                    'from_as_written' => ['type' => 'string', 'description' => 'Only when he said to take them from an employee: that employee\'s name exactly as he wrote it. Without it, requests held by real employees are not moved - «20 طلب متوقف» without a name come from the parking account «متوقف».'],
                ], 'required' => ['ids', 'to_staff', 'as_written']],
            ],
            [
                'name' => 'add_deduction',
                'description' => 'ADDS a salary deduction (خصم) for an employee now ("نزّل خصم على فلان يوم / 200 جنيه"). Give days, or amount in pounds (turned into days of his salary).',
                'parameters' => ['type' => 'object', 'properties' => [
                    'staff' => ['type' => 'integer', 'description' => 'The employee\'s number from the staff list.'],
                    'days' => ['type' => 'number'],
                    'amount' => ['type' => 'number', 'description' => 'Pounds, when he says an amount instead of days.'],
                    'reason' => ['type' => 'string'],
                    'date' => ['type' => 'string', 'description' => 'YYYY-MM-DD, default today.'],
                ], 'required' => ['staff', 'reason']],
            ],
            [
                'name' => 'cancel_deduction',
                'description' => 'CANCELS (deletes) a salary deduction («الغي الخصم اللي على فلان»). Give deduction_id when you know it (add_deduction returned it, or a previous call of this listed it); otherwise give staff (+ date) and, when exactly one deduction matches, it is cancelled; when several match nothing is cancelled and they are listed - ask him which one.',
                'parameters' => ['type' => 'object', 'properties' => [
                    'deduction_id' => ['type' => 'integer'],
                    'staff' => ['type' => 'integer', 'description' => 'The employee\'s number from the staff list.'],
                    'date' => ['type' => 'string', 'description' => 'YYYY-MM-DD, the deduction\'s date (default: any in the last 31 days).'],
                ]],
            ],
            [
                'name' => 'find_customers',
                'description' => 'Finds the requests of a list of customer NAMES at once - a sheet, a photo of an Aman sheet, a list he typed. Spelling differences (ة/ه، أ/ا، «عبد الستار»/«عبدالستار») and a misread letter are handled. For each name: match (sure: one request) or candidates (unsure or several - ask him) or not in the system. Use this, never list_requests search one name at a time, for more than one name.',
                'parameters' => ['type' => 'object', 'properties' => [
                    'names' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'The full names as written (up to 100).'],
                ], 'required' => ['names']],
            ],
            [
                'name' => 'record_change',
                'description' => 'PREPARES adding, editing or deleting records anywhere in the system («عدّل رقم العميل في طلب 6919»، «وافق على سلفة فلان»، «سجّل حضور فلان 9 الصبح»، «ضيف مكافأة»، «غيّر سعر المكنة»، «امسح الجواب»، «ضيف مهمة لفلان»، «عدّل التارجت»). Nothing changes until he confirms with «نفّذ» - tell him the preview. Models: '.RecordChanges::describe().'. A wrong field name returns the allowed ones. Look up ids and current values first (run_sql). Several operations can go together (an expense, then its items with treasury_expense_id "@0" = the id op 0 creates). A request\'s status: change_status; its employee: transfer_requests; a deduction alone: add_deduction / cancel_deduction; a machine to another showroom: move_machine.',
                'parameters' => ['type' => 'object', 'properties' => [
                    'operations' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                        'model' => ['type' => 'string', 'enum' => array_keys(RecordChanges::MODELS)],
                        'action' => ['type' => 'string', 'enum' => ['create', 'update', 'delete']],
                        'id' => ['type' => 'integer'],
                        'ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'The same change on several records.'],
                        'fields' => ['type' => 'object', 'description' => 'column => new value (column names as in the database; dates YYYY-MM-DD, times YYYY-MM-DD HH:MM).'],
                    ], 'required' => ['model', 'action']]],
                ], 'required' => ['operations']],
            ],
            [
                'name' => 'move_machine',
                'description' => 'MOVES an unsold machine (piece) to another showroom now, recorded like the inventory page\'s transfer («انقل المكنة شاسيه 5172390 لمعرض العمرانية»). Find the piece id (inventory_items) and the showroom id (warehouses) first.',
                'parameters' => ['type' => 'object', 'properties' => [
                    'inventory_item_id' => ['type' => 'integer'],
                    'to_warehouse_id' => ['type' => 'integer'],
                    'note' => ['type' => 'string'],
                ], 'required' => ['inventory_item_id', 'to_warehouse_id']],
            ],
            [
                'name' => 'live_alerts',
                'description' => 'Instant alerts, the moment something happens (not on a schedule): «أي موظف يبصم ابعتلي» = event attendance - every clock-in and clock-out reaches him at once as a push and a WhatsApp message (on this WhatsApp chat when he asks from WhatsApp). Optionally only some employees. Stop it with watch_stop (its id) or on=false.',
                'parameters' => ['type' => 'object', 'properties' => [
                    'event' => ['type' => 'string', 'enum' => ['attendance']],
                    'staff' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'Only these employees (numbers from the staff list). Leave out = everyone.'],
                    'on' => ['type' => 'boolean', 'description' => 'false = stop it. Default true.'],
                ], 'required' => ['event']],
            ],
            [
                'name' => 'watch_start',
                'description' => 'Starts a background watch in this chat (each call = one more report on his phone; to change a running one pass its id in replaces) that keeps sending him news with a push to his phone until he stops it: new requests every hour ("ابعتلي الطلبات الجديدة كل ساعة") - it also says when there is nothing new - or any question repeated on a schedule.',
                'parameters' => ['type' => 'object', 'properties' => [
                    'kind' => ['type' => 'string', 'enum' => ['new_requests', 'question'], 'description' => 'new_requests = the requests that came since the last look; question = your answer to his question each time.'],
                    'question' => ['type' => 'string', 'description' => 'For kind=question: what to answer each time.'],
                    'every_minutes' => ['type' => 'integer', 'description' => 'Default 60, at least 15.'],
                    'at' => ['type' => 'string', 'description' => 'A daily report at a set time, 24h "HH:MM" Cairo time («كل يوم الساعة 1 الصبح» = "01:00", «الساعة 11 بالليل» = "23:00"). every_minutes is then ignored; each run covers the day since the last one.'],
                    'keep_others' => ['type' => 'boolean', 'description' => 'true only after he answered that the running reports stay as well.'],
                    'replaces' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'Ids of running watches to stop first - after he chose that, or when he plainly changes one (he changed the timing or what it reports: «خليه كل 20 دقيقة»، «ده غير ...»). They are stopped. Every new watch is one more message on his phone, so a change is never a second watch.'],
                    'source' => ['type' => 'string', 'enum' => ['bot', 'staff'], 'description' => 'new_requests: only the bot\'s / only the employees\'.'],
                    'statuses' => ['type' => 'array', 'items' => ['type' => 'string']],
                ], 'required' => ['kind']],
            ],
            [
                'name' => 'watch_stop',
                'description' => 'Stops a watch ("خلاص وقف"، "بطّلي تبعتي"): by id, or every watch of this chat when no id.',
                'parameters' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']]],
            ],
            [
                'name' => 'whatsapp_alerts',
                'description' => 'Sets the WhatsApp numbers (up to 3) that get your watch reports and the daily report as WhatsApp messages too ("ابعتلي التقارير على الواتساب 010... و 011...") - they show on a locked phone. Give the full list each time (it replaces the old one); an empty list stops them.',
                'parameters' => ['type' => 'object', 'properties' => ['phones' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Egyptian mobiles, e.g. ["01012345678", "01198765432"]. Empty = stop.']], 'required' => ['phones']],
            ],
            [
                'name' => 'whatsapp_send',
                'description' => 'Sends a message to his WhatsApp numbers (the ones set with whatsapp_alerts) right now: «ابعتهولي على الواتساب»، «ابعتلي تقرير عالواتساب». Write the full text to send (your report); tables become a short block per row. Only when he asks in his message.',
                'parameters' => ['type' => 'object', 'properties' => ['text' => ['type' => 'string', 'description' => 'The message, as you would answer him (markdown).']], 'required' => ['text']],
            ],
            [
                'name' => 'remember',
                'description' => 'Saves something the owner told you to keep in mind from now on ("افتكري إن ..."، "من هنا ورايح ..."): a rule, a preference, how he sorts requests. It is in your instructions in every later question. Only when he asks you to remember.',
                'parameters' => ['type' => 'object', 'properties' => ['content' => ['type' => 'string', 'description' => 'The rule in his words, short and complete.']], 'required' => ['content']],
            ],
            [
                'name' => 'forget',
                'description' => 'Deletes a saved memory by its number, when he says to forget it or it is replaced.',
                'parameters' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']], 'required' => ['id']],
            ],
            [
                'name' => 'system_actions',
                'description' => 'What happened on the requests in a time window, from the log, each action labelled: تحويل (moved from one employee to another, with from/to names), تغيير حالة (old → new status), تعديل (the fields changed), إنشاء طلب, العميل عدّل. Also: transfer batches (who moved how many to whom, at what minute) and per receiving employee how many different requests reached him, how many were moved away again inside the window, and how many he still holds now. Use it for every "what happened / الحركات الجديدة / مين حوّل / اتحوّل لفلان كام / عمل إيه في اللي اتحوّله" question instead of writing SQL on activity_log.',
                'parameters' => ['type' => 'object', 'properties' => [
                    'from' => ['type' => 'string', 'description' => 'Start, "YYYY-MM-DD" or "YYYY-MM-DD HH:MM" (Cairo). Default: today 00:00.'],
                    'to' => ['type' => 'string', 'description' => 'End, same format (a bare day = to its end). Default: now.'],
                    'kind' => ['type' => 'string', 'enum' => ['all', 'transfer', 'status', 'edit', 'created'], 'description' => 'Only this kind of action. Default all.'],
                    'by_staff' => ['type' => 'string', 'description' => 'Who did it (causer): number, or part of name / email.'],
                    'to_staff' => ['type' => 'string', 'description' => 'Transfers to this employee only (number, name or email).'],
                    'from_staff' => ['type' => 'string', 'description' => 'Transfers away from this employee only.'],
                    'ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'Only these request numbers.'],
                ]],
            ],
            [
                'name' => 'extension_uploads',
                'description' => 'The Aman extension («كنترول الإكستنشن»): which requests each employee worked on through it in a time window and how each ended - uploaded to Aman (with Aman\'s number), held (stopped, request paused), rejected before on Aman, error, released, canceled, or still in hand. Counts per employee and per result, and the rows; plus status_changes = every request status each of them changed in the window (with the extension or by hand: from ← to, how many requests). Use it for every «رفع كام من الإكستنشن / مين رفع على أمان» question - requests_report does not know the extension.',
                'parameters' => ['type' => 'object', 'properties' => [
                    'from' => ['type' => 'string', 'description' => 'Start, "YYYY-MM-DD" or "YYYY-MM-DD HH:MM" (Cairo). Default: today 00:00.'],
                    'to' => ['type' => 'string', 'description' => 'End, same format (a bare day = to its end). Default: now.'],
                    'staff' => ['type' => 'string', 'description' => 'Only this employee: number, or part of name / email.'],
                    'status' => ['type' => 'string', 'enum' => ['uploaded', 'held', 'rejected_before', 'error', 'released', 'canceled', 'claimed'], 'description' => 'Only this result.'],
                ]],
            ],
            [
                'name' => 'showroom_actions',
                'description' => 'Everything employees did in the showroom section (إدارة المعرض) in a time window, from every part of it at once: الجوابات (sale letters), المخزون (machines/pieces), الخزنة (expenses and their items), نقل مكن بين المعارض. Each row: the section, the item, added/edited/deleted, who, when, and the fields changed (old → new). Also a count per employee per section. The owner says «الخزنة» for this whole section: for «مين عدّل في الخزنة / المعرض / الجوابات / المخزون» call this ONCE, without guessing which part, and answer with every employee it lists. Never write SQL on activity_log for the showroom.',
                'parameters' => ['type' => 'object', 'properties' => [
                    'from' => ['type' => 'string', 'description' => 'Start, "YYYY-MM-DD" or "YYYY-MM-DD HH:MM" (Cairo). Default: today 00:00.'],
                    'to' => ['type' => 'string', 'description' => 'End, same format (a bare day = to its end). Default: now.'],
                    'by_staff' => ['type' => 'string', 'description' => 'Only what this employee did (number, part of name or email).'],
                    'section' => ['type' => 'string', 'enum' => ['all', 'letters', 'inventory', 'treasury', 'transfers'], 'description' => 'Only one part, when he names it precisely («الجوابات» = letters, «المصروفات» = treasury). Default all - «الخزنة» alone means all.'],
                ]],
            ],
            [
                'name' => 'request_draft',
                'description' => 'The request he is filing through you in this chat ("عايز أرفع طلب"): what is filled, the photos he sent (already read: what each one is, where it went, what is on it), what is missing, warnings, blockers, complete. Call it to start one, after every change, and before you show him the summary. new=true starts a fresh one (drops the open one); cancel=true drops it.',
                'parameters' => ['type' => 'object', 'properties' => [
                    'new' => ['type' => 'boolean'],
                    'cancel' => ['type' => 'boolean'],
                ]],
            ],
            [
                'name' => 'request_draft_update',
                'description' => 'Writes what he told you into the request: fields by column name, photos moved to another place or removed, and the employee it is filed for (default: him). Values are checked; errors come back per field - tell him.',
                'parameters' => ['type' => 'object', 'properties' => [
                    'fields' => ['type' => 'object', 'description' => 'Column => value. Columns: '.implode(', ', array_map(fn ($k, $l) => "{$k} ({$l})", array_keys(RequestDraft::FIELDS), RequestDraft::FIELDS)).'. machine_id takes the machine name or number; installment_type the system name; work_status employee|pension|self_employed|no_income_proof (موظف/صاحب معاش/صاحب نشاط/دخل حر). An empty value clears it.'],
                    'files' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                        'media_id' => ['type' => 'integer'],
                        'slot' => ['type' => 'string', 'description' => 'One of: '.implode(', ', array_map(fn ($k, $v) => "{$k} ({$v[0]})", array_keys(RequestDraft::SLOTS), RequestDraft::SLOTS)).', or remove.'],
                    ], 'required' => ['media_id', 'slot']]],
                    'staff' => ['type' => 'string', 'description' => 'The employee the request is filed for, when he names one (number or name).'],
                ]],
            ],
            [
                'name' => 'request_draft_submit',
                'description' => 'FILES the request now, as if he filed it from the requests page (the customer gets the usual «طلبك قيد المراجعة» SMS). Only when his latest message confirms the summary you showed him in your previous answer («ارفع»، «تمام ارفعه») - never in the same answer that shows the summary, never from a watch.',
                'parameters' => ['type' => 'object', 'properties' => new \stdClass],
            ],
            [
                'name' => 'send_request_documents',
                'description' => 'Sends the photos of one request\'s documents as WhatsApp images (owner 2026-12-17: «ابعتيلي صورة بطاقة العميل بتاع طلب 5113»): the customer\'s national ID (front/back), the guarantor\'s, salary slip, pension statement, ... In a WhatsApp chat they go to that chat; from the page, to his WhatsApp numbers. Only when he asks in his message, for a request number he wrote or a tool returned - never a number you guessed. Say exactly what the result says was sent and what is missing.',
                'parameters' => ['type' => 'object', 'properties' => [
                    'id' => ['type' => 'integer', 'description' => 'The request number.'],
                    'documents' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => array_keys(self::DOCUMENTS)],
                        'description' => 'Which: id_front/id_back = the customer\'s national ID (default both), guarantor_id_front/back, salary_slip, pension, commercial_reg, tax_card, medical_card, price_offer, selfie, income_proof, place, all.'],
                ], 'required' => ['id']],
            ],
            [
                'name' => 'request_details',
                'description' => 'Everything about one request by its number: its fields, the customer, the employee, and its log (who changed what and when).',
                'parameters' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']], 'required' => ['id']],
            ],
            [
                'name' => 'guide',
                'description' => 'Reads the detailed instructions of one or more topics (listed in your instructions) - read the topic before working on something it covers, when it is not already in your instructions.',
                'parameters' => ['type' => 'object', 'properties' => ['topics' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => array_keys(AsfooraGuides::TOPICS)]]], 'required' => ['topics']],
            ],
            [
                'name' => 'table_columns',
                'description' => 'The columns of the tables you name (from the table list in your instructions) - before writing run_sql on a table whose columns you have not seen in this answer.',
                'parameters' => ['type' => 'object', 'properties' => ['tables' => ['type' => 'array', 'items' => ['type' => 'string']]], 'required' => ['tables']],
            ],
            [
                'name' => 'run_sql',
                'description' => 'Runs ONE read-only SQL SELECT (or WITH ... SELECT) on the system database and returns up to 300 rows. Use it for anything the other tools do not cover. Only the tables in your instructions exist (their columns: table_columns). Use literal dates, never NOW()/CURDATE().',
                'parameters' => ['type' => 'object', 'properties' => ['query' => ['type' => 'string']], 'required' => ['query']],
            ],
        ];
    }

    public static function call(string $name, array $args): array
    {
        // Owner 2026-11-28: what she changes shows in the request's log as done through her
        if (in_array($name, ['change_status', 'transfer_requests', 'add_deduction', 'aman_sheet_changes'], true)) {
            return InstallmentRequest::viaAsfoora(fn () => self::run($name, $args));
        }

        return self::run($name, $args);
    }

    private static function run(string $name, array $args): array
    {
        try {
            return match ($name) {
                'requests_report' => self::report($args),
                'list_requests' => self::list($args),
                'staff_load' => self::staffLoad($args),
                'requests_with_history' => self::historySummary($args),
                'make_report_files' => self::groups($args),
                'read_sheet' => self::readSheet($args),
                'watch_start' => self::watchStart($args),
                'watch_stop' => self::watchStop($args),
                'live_alerts' => self::liveAlerts($args),
                'sort_requests' => self::sortRequests($args),
                'aman_sheet_changes' => self::amanChanges($args),
                'change_status' => self::changeStatus($args),
                'transfer_requests' => self::transfer($args),
                'add_deduction' => self::deduction($args),
                'cancel_deduction' => self::cancelDeduction($args),
                'record_change' => self::recordChange($args),
                'find_customers' => NameMatch::find((array) ($args['names'] ?? [])),
                'move_machine' => self::moveMachine($args),
                // her own notebook - the only thing she writes, and never the system's data
                'whatsapp_alerts' => self::whatsappAlerts($args),
                'whatsapp_send' => self::whatsappSend($args),
                'remember' => ['saved' => \App\Models\AsfooraMemory::create(['content' => mb_substr(trim((string) ($args['content'] ?? '')), 0, 1000), 'created_by' => auth()->id()])->id],
                'forget' => ['deleted' => (bool) \App\Models\AsfooraMemory::whereKey((int) ($args['id'] ?? 0))->delete()],
                'request_details' => self::details((int) ($args['id'] ?? 0)),
                'send_request_documents' => self::sendDocuments($args),
                'system_actions' => self::actions($args),
                'extension_uploads' => self::extensionUploads($args),
                'showroom_actions' => self::showroomActions($args),
                'request_draft' => self::draft($args),
                'request_draft_update' => self::draftUpdate($args),
                'request_draft_submit' => self::draftSubmit(),
                'run_sql' => ReadOnlyQuery::run((string) ($args['query'] ?? '')),
                'guide' => AsfooraGuides::read((array) ($args['topics'] ?? [])),
                'table_columns' => ReadOnlyQuery::columnsOf((array) ($args['tables'] ?? [])),
                default => ['error' => "Unknown tool {$name}"],
            };
        } catch (\InvalidArgumentException $e) {
            return ['error' => $e->getMessage()];
        } catch (\Throwable $e) {
            return ['error' => 'Query failed: '.mb_substr($e->getMessage(), 0, 400)];
        }
    }

    /**
     * Live 2026-12-12: «العميل ليه طلب مرفوض قبل كده» came out 23 and then 242 - the real number was 224.
     * checks_report is JSON with its Arabic stored as \\u escapes, so the words were never found there, and
     * «طلب مرفوض قبل» missed Aman's «لدية طلب مرفوض من قبل». Every word must be in the reason (in any
     * order, ة/ه ى/ي أ/ا alike); words joined by «|» are alternatives.
     */
    public static function reasonFilter($query, string $reason)
    {
        $alternatives = array_values(array_filter(array_map('trim', explode('|', $reason))));

        return $query->where(function ($any) use ($alternatives) {
            foreach ($alternatives as $alternative) {
                $words = array_values(array_filter(preg_split('/\s+/u', $alternative), fn ($w) => mb_strlen($w) > 1 && ! in_array($w, self::REASON_STOP_WORDS, true)));
                if ($words === []) {
                    continue;
                }
                $any->orWhere(function ($all) use ($words) {
                    foreach ($words as $word) {
                        $all->where(function ($w) use ($word) {
                            foreach (self::spellings($word) as $spelling) {
                                $escaped = str_replace('\\', '\\\\', trim(json_encode($spelling), '"'));
                                $w->orWhere('r.checks_report', 'like', '%'.$spelling.'%')
                                    ->orWhere('r.checks_report', 'like', '%'.$escaped.'%')
                                    ->orWhere('r.aman_check_text', 'like', '%'.$spelling.'%')
                                    ->orWhere('r.notes', 'like', '%'.$spelling.'%');
                            }
                        });
                    }
                });
            }
        });
    }

    private const REASON_STOP_WORDS = ['من', 'في', 'على', 'علي', 'عن', 'ده', 'دي', 'كده', 'كدا', 'بسبب', 'سبب', 'العميل', 'عميل', 'ليه', 'له', 'عنده', 'عندها', 'اللي'];

    /** «لدية» / «لديه», «علي» / «على», «إ» / «ا»: Aman and the staff spell them both ways */
    private static function spellings(string $word): array
    {
        $base = preg_replace(['/[أإآ]/u', '/ة$/u', '/ى$/u'], ['ا', 'ه', 'ي'], $word);
        $variants = [$word, $base, preg_replace('/ه$/u', 'ة', $base), preg_replace('/ي$/u', 'ى', $base)];
        if (str_starts_with($base, 'ا')) {
            $variants[] = 'أ'.mb_substr($base, 1);
            $variants[] = 'إ'.mb_substr($base, 1);
        }

        return array_values(array_unique($variants));
    }

    private static function base(array $args)
    {
        $field = ($args['date_field'] ?? '') === 'status_updated_at' ? 'r.status_updated_at' : 'r.created_at';

        return DB::table('installment_requests as r')
            ->leftJoin('staff as s', 's.id', '=', 'r.staff_id')
            ->whereNull('r.deleted_at')
            // test requests are never part of a report
            ->where(fn ($q) => $q->whereNull('r.request_type')->orWhere('r.request_type', '!=', 'fake'))
            ->when(($args['source'] ?? null) === 'bot', fn ($q) => $q->where('r.request_type', 'bot'))
            ->when(($args['source'] ?? null) === 'staff', fn ($q) => $q->where(fn ($w) => $w->whereNull('r.request_type')->orWhere('r.request_type', '!=', 'bot')))
            ->when(filled($args['from'] ?? null), fn ($q) => $q->where($field, '>=', Carbon::parse($args['from'])->startOfDay()))
            ->when(filled($args['to'] ?? null), fn ($q) => $q->where($field, '<=', Carbon::parse($args['to'])->endOfDay()))
            // live: she searched «غير مقيم» in the names - the words of the reason are searched here
            ->when(filled($args['reason'] ?? null), fn ($q) => self::reasonFilter($q, (string) $args['reason']))
            // an exact moment (a watch: what came since its last look)
            ->when(filled($args['since'] ?? null), fn ($q) => $q->where('r.created_at', '>', Carbon::parse($args['since'])))
            ->when(! empty($args['statuses']), fn ($q) => $q->whereIn('r.status', (array) $args['statuses']))
            ->when(filled($args['staff'] ?? null), fn ($q) => self::staffFilter($q, (string) $args['staff']))
            ->when(filled($args['installment_type'] ?? null), fn ($q) => $q->where('r.installment_type', 'like', '%'.$args['installment_type'].'%'))
            ->when(filled($args['search'] ?? null), fn ($q) => $q->where(fn ($w) => $w
                ->where('r.applicant_name', 'like', '%'.$args['search'].'%')
                ->orWhere('r.applicant_phone', 'like', '%'.$args['search'].'%')
                ->orWhere('r.applicant_phone_2', 'like', '%'.$args['search'].'%')
                ->orWhere('r.applicant_national_id', 'like', '%'.$args['search'].'%')));
    }

    private static function report(array $args): array
    {
        if (! empty($args['compare']) && filled($args['from'] ?? null) && filled($args['to'] ?? null)) {
            $from = Carbon::parse($args['from'])->startOfDay();
            $to = Carbon::parse($args['to'])->startOfDay();
            $days = $from->diffInDays($to) + 1;
            $before = ['from' => $from->copy()->subDays($days)->toDateString(), 'to' => $from->copy()->subDay()->toDateString(), 'compare' => false];
            $now = self::report(['compare' => false] + $args);
            $prev = collect(self::report($before + $args)['groups'])->pluck('count', 'group');
            $now['groups'] = array_map(fn ($g) => $g + ['previous' => (int) ($prev[$g['group']] ?? 0), 'change' => $g['count'] - (int) ($prev[$g['group']] ?? 0)], $now['groups']);
            foreach ($prev as $group => $count) {
                if (! in_array($group, array_column($now['groups'], 'group'), true)) {
                    $now['groups'][] = ['group' => $group, 'count' => 0, 'previous' => (int) $count, 'change' => -(int) $count];
                }
            }

            return $now + ['previous_period' => $before['from'].' → '.$before['to'], 'previous_total' => (int) $prev->sum()];
        }

        $group = $args['group_by'] ?? 'staff';
        $query = self::base($args);
        $dayField = ($args['date_field'] ?? '') === 'status_updated_at' ? 'r.status_updated_at' : 'r.created_at';

        $label = match ($group) {
            'status' => 'r.status',
            'installment_type' => 'r.installment_type',
            'day' => "date({$dayField})",
            'machine' => "coalesce(m.name, '')",
            default => "coalesce(s.name, 'من غير موظف')",
        };

        if ($group === 'machine') {
            $query->leftJoin('machines as m', 'm.id', '=', 'r.machine_id');
        }

        $rows = $query->selectRaw("count(*) as total, {$label} as label")->groupByRaw($label)
            ->orderByDesc('total')->get()
            ->map(fn ($r) => [
                'group' => $group === 'status' ? (DeliveryResource::STATUS_LABELS[$r->label] ?? $r->label) : ($r->label ?: '—'),
                'count' => (int) $r->total,
            ])->all();

        $out = ['total' => array_sum(array_column($rows, 'count')), 'groups' => $rows];
        $ids = self::staffIds($args['staff'] ?? null);
        if ($ids !== null && count($ids) === 1 && empty($args['statuses'])) {
            $out['staff_load_now'] = self::load($ids[0]) + ['note' => '«معاه كام طلب» is answered from staff_load_now (open), not from total: total counts canceled, delivered and rejected ones too.'];
        }

        return $out;
    }

    /** finished: nobody works on it any more, though it stays on the employee's name */
    private const REJECTED = ['rejected', 'ticket', 'not_found', 'credit_rejected', 'iscore_rejected', 'criminal_rejected'];

    private const FINISHED = ['canceled', 'delivered', 'delivered_elsewhere', ...self::REJECTED];

    private static function staffLoad(array $args): array
    {
        $ids = self::staffIds($args['staff'] ?? null) ?? [];
        if (count($ids) !== 1) {
            throw new \InvalidArgumentException('Give one employee\'s number from the staff list.');
        }

        return self::load($ids[0]);
    }

    /**
     * Owner 2026-12-19: «مرة حبيبة معاها 101 طلب ومرة 50» - one was everything ever left on her name (58 of
     * them canceled), the other what was uploaded this month. What she has = what is open, and it is
     * counted here, not by whichever filters the AI picks.
     */
    private static function load(int $staffId): array
    {
        $counts = self::base(['staff' => (string) $staffId])->selectRaw('r.status, count(*) as n')->groupBy('r.status')->orderByDesc('n')->pluck('n', 'status')->map(fn ($n) => (int) $n);
        $named = fn ($c) => $c->mapWithKeys(fn ($n, $s) => [DeliveryResource::STATUS_LABELS[$s] ?? $s => $n])->all();
        [$finished, $open] = $counts->partition(fn ($n, $s) => in_array($s, self::FINISHED, true));

        return ['employee' => \App\Models\Staff::whereKey($staffId)->value('name'), 'open' => $open->sum(), 'open_by_status' => $named($open),
            'finished' => $finished->sum(), 'finished_by_status' => $named($finished)];
    }

    /**
     * Owner 2026-11-26: his report of stuck requests says who uploaded each one, who it was taken
     * from and who has it now. Every change of staff_id is in activity_log; requests parked in the
     * status accounts (InstallmentRequest::PARKING_ACCOUNTS: «متوقف»، «متوقف امان»، «مرفوض»، «موافقه»)
     * were "taken from" the last real employee before the parking account.
     */
    private static function history(array $args, int $cap = self::LIST_LIMIT): array
    {
        $limit = max(1, min($cap, (int) ($cap === self::LIST_LIMIT ? ($args['limit'] ?? self::LIST_DEFAULT) : $cap)));
        $query = self::base($args)->when(! empty($args['ids']), fn ($q) => $q->whereIn('r.id', array_map('intval', (array) $args['ids'])));
        $total = (clone $query)->count();
        $requests = $query->orderByDesc('r.id')->offset(max(0, (int) ($args['offset'] ?? 0)))->limit($limit)->get([
            'r.id', 'r.applicant_name', 'r.applicant_phone', 'r.created_at', 'r.status', 'r.staff_id', 's.name as staff',
            'r.checks_report', 'r.aman_check_text', 'r.notes', 'r.status_updated_at',
        ]);

        $parking = \App\Models\Staff::whereIn('email', array_column(\App\Models\InstallmentRequest::PARKING_ACCOUNTS, 0))->pluck('id')->map(fn ($id) => (int) $id)->all();
        $moves = DB::table('activity_log')->where('subject_type', 'like', '%InstallmentRequest')
            ->whereIn('subject_id', $requests->pluck('id'))->where('properties', 'like', '%staff_id%')
            ->orderBy('id')->get(['subject_id', 'event', 'properties'])->groupBy('subject_id');
        $names = DB::table('staff')->pluck('name', 'id');
        // Live 2026-12-01: «فيه طلب من الـ60 اللي مع محمود اتعدل؟» - she had only who held each request,
        // guessed from one note and needed a second ask. Every edit of its data (not a move, a status or
        // its creation) is counted on the row, with who made the last one and when.
        $plain = ['staff_id', 'status', 'status_updated_at', 'status_updated_by', 'updated_at'];
        $edits = DB::table('activity_log')->where('subject_type', 'like', '%InstallmentRequest')
            ->whereIn('subject_id', $requests->pluck('id'))->where('event', 'updated')
            ->orderBy('created_at')->orderBy('id')->get(['subject_id', 'causer_id', 'properties', 'created_at'])
            ->filter(fn ($l) => array_diff(array_keys((json_decode((string) $l->properties, true) ?: [])['attributes'] ?? []), $plain) !== [])
            ->groupBy('subject_id');

        $rows = $requests->map(function ($r) use ($moves, $names, $parking, $cap, $edits) {
            $chain = [];
            foreach ($moves[$r->id] ?? [] as $move) {
                $p = json_decode((string) $move->properties, true) ?: [];
                if (! array_key_exists('staff_id', $p['attributes'] ?? [])) {
                    continue;
                }
                if ($chain === [] && isset($p['old']['staff_id'])) {
                    $chain[] = (int) $p['old']['staff_id'];
                }
                $chain[] = (int) $p['attributes']['staff_id'];
            }
            // the log starts after some requests were made: the current holder is the whole story
            if ($chain === [] && $r->staff_id) {
                $chain[] = (int) $r->staff_id;
            }
            $chain = array_values(array_filter($chain));
            $collapsed = [];
            foreach ($chain as $id) {
                if (end($collapsed) !== $id) {
                    $collapsed[] = $id;
                }
            }
            $real = array_values(array_filter($collapsed, fn ($id) => ! in_array($id, $parking, true)));
            $current = (int) $r->staff_id;
            $parked = in_array($current, $parking, true);

            $parts = is_string($r->checks_report) ? (json_decode($r->checks_report, true) ?? $r->checks_report) : $r->checks_report;
            // the AI reads 200 requests at a time: each reason is cut to its first 220 characters
            // (the Excel export, $cap above LIST_LIMIT, has them whole)
            $cut = fn ($t) => $t !== null && $cap <= self::LIST_LIMIT && mb_strlen((string) $t) > 220 ? mb_substr((string) $t, 0, 220).'…' : $t;
            $aman = is_array($parts) ? ($parts['aman'] ?? null) : null;
            $staffNote = is_array($parts) ? implode("\n", array_filter(\Illuminate\Support\Arr::except($parts, ['aman']), 'is_string')) : (string) $parts;

            // the order of his own report (and of the Excel columns)
            return [
                'id' => $r->id,
                'customer' => $r->applicant_name,
                'phone' => $r->applicant_phone,
                'created_at' => substr((string) $r->created_at, 0, 10),
                'taken_from' => $parked ? ($names[end($real) ?: 0] ?? null) : null,
                'current_staff' => $r->staff,
                'aman_reason' => $cut(self::tidy($aman ?: ($r->aman_check_text ?: null))),
                'staff_note' => $cut(self::tidy(implode("\n", array_filter([$staffNote, $r->notes ? strip_tags((string) $r->notes) : null])), true)),
                'uploaded_by' => $names[$real[0] ?? $collapsed[0] ?? $current] ?? null,
                // oldest first; read right to left: «مريم ← beso ← متوقف»
                'owners' => implode(' ← ', array_map(fn ($id) => $names[$id] ?? "#{$id}", $collapsed)),
                'status' => DeliveryResource::STATUS_LABELS[$r->status] ?? $r->status,
                'still_with_employee' => ! $parked,
                'edits' => count($edits[$r->id] ?? []),
                // «Mahmoud×2، العميل×1» - an edit by whoever held it before is not his
                'edited_by' => collect($edits[$r->id] ?? [])->countBy(fn ($l) => $l->causer_id ? ($names[$l->causer_id] ?? '#'.$l->causer_id) : 'العميل')
                    ->sortDesc()->map(fn ($n, $who) => $who.'×'.$n)->implode('، ') ?: null,
                'last_edit' => ($last = collect($edits[$r->id] ?? [])->last())
                    ? ($last->causer_id ? ($names[$last->causer_id] ?? '#'.$last->causer_id) : 'العميل').' '.Carbon::parse($last->created_at)->format('Y-m-d h:i A')
                    : null,
            ];
        })->all();

        return ['total_matching' => $total, 'shown' => count($rows), 'requests' => $rows];
    }

    /**
     * Live 2026-11-26: sorting 485 rejected requests had the AI read them all in its own
     * conversation and the call broke. Here they are read 60 at a time, each batch a short separate
     * call that only labels (id → group + a few words why), and the groups become the files.
     */
    private static function sortRequests(array $args): array
    {
        $groups = array_values(array_filter(array_map(fn ($g) => ['title' => mb_substr(trim((string) ($g['title'] ?? '')), 0, 60), 'rule' => trim((string) ($g['rule'] ?? ''))], (array) ($args['groups'] ?? [])), fn ($g) => $g['title'] !== ''));
        if ($groups === []) {
            return ['error' => 'Give at least one group with a title and a rule.'];
        }
        // her own «… مراجعة» group is the one for the unclear (live: a second one was added next to it)
        $titles = array_column($groups, 'title');
        $review = collect($titles)->first(fn ($t) => str_contains($t, 'مراجع')) ?? 'محتاج مراجعة';
        if (! in_array($review, $titles, true)) {
            $groups[] = ['title' => $review, 'rule' => 'مش واضح من الكلام المكتوب يروح فين.'];
            $titles[] = $review;
        }

        $rows = self::history(['offset' => 0] + array_diff_key($args, ['groups' => 1, 'highlight' => 1]), self::EXPORT_ROWS)['requests'];
        $memories = \App\Models\AsfooraMemory::orderBy('id')->pluck('content')->implode("\n- ");
        $system = "إنت بتفرز طلبات تقسيط موتوسيكلات (جهة التمويل أمان) لصاحب المعرض. لكل طلب اختار مجموعة واحدة بالظبط من دول حسب قاعدتها:\n"
            .collect($groups)->map(fn ($g) => "- {$g['title']}: {$g['rule']}")->implode("\n")
            .($memories !== '' ? "\nقواعد صاحب المعرض الثابتة:\n- ".$memories : '')
            ."\nلكل سطر: k، والمجموعة باسمها بالظبط، وملاحظة قصيرة (أقل من 10 كلمات) بالعامية بتقول ليه. ما تسيبش ولا سطر. رد JSON بس.";
        $ai = app(\App\Agent\Providers\AiProvider::class);
        $labels = [];

        // Live 2026-11-26: 477 rejected requests in batches of 60 - every call ran past 30 s and was cut.
        // Most share their words («لديه طلب مرفوض من قبل»، «وظيفه مرفوضه»): each different reason is
        // sorted once (40 to a call) and its group goes to every request that has it.
        // Live 2026-12-12: «(رقم طلب أمان: 2611…)» made every Aman reason different - hundreds of calls, some
        // failed, and 205 «لدية طلب مرفوض من قبل» landed in «محتاج مراجعة». Numbers are not the reason.
        $keyOf = fn ($r) => preg_replace('/[^\p{L}]+/u', '', mb_substr((string) ($r['aman_reason'] ?? ''), 0, 200).'|'.mb_substr((string) ($r['staff_note'] ?? ''), 0, 160));
        $reasons = [];
        foreach ($rows as $r) {
            $reasons[$keyOf($r)] ??= ['status' => $r['status'], 'aman' => mb_substr((string) ($r['aman_reason'] ?? 'مفيش رد مكتوب'), 0, 200), 'staff' => mb_substr((string) ($r['staff_note'] ?? '-'), 0, 160)];
        }
        $keys = array_keys($reasons);

        // Live 2026-12-06: 1652 rejected requests took 15 min at 40 a call (and held the AI keys the
        // customers' bot needs) - 80 different reasons go in a call.
        foreach (array_chunk($keys, 80) as $chunk) {
            $lines = implode("\n", array_map(fn ($k) => array_search($k, $keys, true).' | '.$reasons[$k]['status'].' | أمان: '.$reasons[$k]['aman'].' | الموظف: '.$reasons[$k]['staff'], $chunk));
            // a batch the provider dropped is tried once more before its requests go to «مراجعة»
            for ($try = 1; $try <= 2; $try++) {
                try {
                    $response = $ai->chat(new \App\Agent\Providers\AiRequest(
                        purpose: 'asfoora', label: 'asfoora-sort', system: $system,
                        contents: [['role' => 'user', 'parts' => [['type' => 'text', 'text' => "كل سطر رقمه (k) وبعده سبب أمان وملاحظة الموظف:\n".$lines]]]],
                        toolMode: 'none', temperature: 0.0, maxOutputTokens: 8000, thinkingLevel: 'low', timeoutSeconds: 120,
                        responseSchema: ['type' => 'object', 'properties' => ['items' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                            'k' => ['type' => 'integer'], 'group' => ['type' => 'string', 'enum' => $titles], 'note' => ['type' => 'string'],
                        ], 'required' => ['k', 'group', 'note']]]], 'required' => ['items']],
                    ));
                    $text = trim(preg_replace('/^```(?:json)?|```$/m', '', implode('', $response->textParts)));
                    foreach ((array) (json_decode($text, true)['items'] ?? []) as $item) {
                        $key = $keys[(int) ($item['k'] ?? -1)] ?? null;
                        if ($key !== null && in_array($item['group'] ?? null, $titles, true)) {
                            $labels[$key] = ['group' => $item['group'], 'note' => (string) ($item['note'] ?? '')];
                        }
                    }
                    break;
                } catch (\Throwable $e) {
                    report($e);
                }
            }
        }
        $labels = collect($rows)->mapWithKeys(fn ($r) => [(int) $r['id'] => $labels[$keyOf($r)] ?? null])->filter()->all();

        // a request no batch labelled is never silently dropped
        $sorted = ['groups' => array_map(fn ($t) => ['title' => $t, 'ids' => [], 'notes' => []], $titles), 'highlight' => (array) ($args['highlight'] ?? [])];
        foreach ($rows as $r) {
            $label = $labels[(int) $r['id']] ?? ['group' => $review, 'note' => 'ما اتفرزش - راجعه بنفسك'];
            $at = array_search($label['group'], $titles, true);
            $sorted['groups'][$at]['ids'][] = (int) $r['id'];
            $sorted['groups'][$at]['notes'][] = ['id' => (int) $r['id'], 'note' => $label['note']];
        }
        $sorted['groups'] = array_values(array_filter($sorted['groups'], fn ($g) => $g['ids'] !== []));
        $result = self::groups($sorted);

        return [
            'total' => count($rows),
            'files' => $result['files'],
            'examples' => collect($sorted['groups'])->mapWithKeys(fn ($g) => [$g['title'] => array_slice($g['notes'], 0, 4)])->all(),
            '_tables' => $result['_tables'],
        ];
    }

    private static function watchStart(array $args): array
    {
        $chat = self::$chatId ? \App\Models\AsfooraChat::find(self::$chatId) : null;
        if (! $chat) {
            return ['error' => 'No chat.'];
        }
        $kind = ($args['kind'] ?? '') === 'question' ? 'question' : 'new_requests';
        if ($kind === 'question' && blank($args['question'] ?? null)) {
            return ['error' => 'A question watch needs the question.'];
        }
        // owner 2026-11-28: a watch's own run started more watches; only he starts one, in the chat
        self::actor();
        $every = max(15, min(1440, (int) ($args['every_minutes'] ?? 60)));
        $at = null;
        if (filled($args['at'] ?? null)) {
            if (! preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', trim((string) $args['at']), $t)) {
                return ['error' => 'at must be "HH:MM" (24h), e.g. "01:00".'];
            }
            $at = sprintf('%02d:%02d', $t[1], $t[2]);
            $every = 1440;
        }

        // owner 2026-11-28: «يسألني أوقف الأول ولا أخلي الاتنين شغالين وأنا أحدد»
        $running = \App\Models\AsfooraWatch::where('asfoora_chat_id', $chat->id)->where('is_active', true)->where('kind', '!=', LiveAlerts::ATTENDANCE)->get();
        if ($running->isNotEmpty() && empty($args['replaces']) && empty($args['keep_others'])) {
            return ['started' => null, 'running' => $running->map(fn ($w) => ['id' => $w->id, 'what' => $w->describe()])->values()->all(),
                'note' => 'Nothing started yet. Show him the reports already running and ask: stop them (or which of them) first, or keep them running too? Then call again with replaces = the ids to stop, or keep_others = true.'];
        }
        $replaced = [];
        if (! empty($args['replaces'])) {
            $old = \App\Models\AsfooraWatch::where('asfoora_chat_id', $chat->id)->where('is_active', true)->whereIn('id', array_map('intval', (array) $args['replaces']))->get();
            $replaced = $old->map(fn ($w) => $w->id.': '.$w->describe())->all();
            \App\Models\AsfooraWatch::whereIn('id', $old->pluck('id'))->update(['is_active' => false]);
        }
        $watch = \App\Models\AsfooraWatch::create([
            'asfoora_chat_id' => $chat->id, 'staff_id' => $chat->staff_id, 'kind' => $kind,
            'question' => $kind === 'question' ? mb_substr((string) $args['question'], 0, 500) : null,
            'filters' => array_filter(['source' => $args['source'] ?? null, 'statuses' => $args['statuses'] ?? null]) ?: null,
            'every_minutes' => $every, 'last_checked_at' => now(), 'next_run_at' => now()->addMinutes($every),
        ]);
        if ($at) {
            $first = now()->setTimeFromTimeString($at);
            if ($first->lte(now())) {
                $first->addDay();
            }
            // the first daily report covers the whole day before it
            $watch->update(['filters' => ['at' => $at] + (array) ($watch->filters ?? []), 'next_run_at' => $first, 'last_checked_at' => $first->copy()->subDay()]);
        }

        $others = \App\Models\AsfooraWatch::where('asfoora_chat_id', $chat->id)->where('is_active', true)->whereKeyNot($watch->id)->get()
            ->map(fn ($w) => ['id' => $w->id, 'what' => $w->describe(), 'question' => $w->question])->all();

        return ['started' => $watch->id, 'what' => $watch->describe(), 'first_at' => $watch->next_run_at->format('h:i A'), 'replaced' => $replaced,
            'still_running' => $others,
            'note' => 'Tell him it runs in the background with a push each time - nothing new is said too - until he says stop here.'
                .($others ? ' Tell him which other reports still run (each is its own message) - if one of them was meant to be replaced, stop it now with watch_stop.' : '')];
    }

    /** Owner 2026-12-01: «أي موظف يبصم تبعتلي تقولي فلان بصم» */
    private static function liveAlerts(array $args): array
    {
        $actor = self::actor();
        if (! self::$chatId) {
            throw new \InvalidArgumentException('No chat.');
        }
        $running = \App\Models\AsfooraWatch::where('asfoora_chat_id', self::$chatId)->where('kind', LiveAlerts::ATTENDANCE)->where('is_active', true);
        if (($args['on'] ?? true) === false) {
            $stopped = $running->get()->map->describe()->all();
            $running->update(['is_active' => false]);

            return ['stopped' => $stopped];
        }
        $ids = array_values(array_filter(array_map('intval', (array) ($args['staff'] ?? []))));
        if ($ids && \App\Models\Staff::whereIn('id', $ids)->count() !== count($ids)) {
            throw new \InvalidArgumentException('Some of those employee numbers do not exist - check the staff list.');
        }
        // one live alert per chat: a new ask replaces the old one
        $running->update(['is_active' => false]);
        $watch = \App\Models\AsfooraWatch::create(['asfoora_chat_id' => self::$chatId, 'staff_id' => $actor->id, 'kind' => LiveAlerts::ATTENDANCE,
            'filters' => ['staff_ids' => $ids], 'every_minutes' => 0, 'next_run_at' => null, 'is_active' => true]);

        return ['started' => $watch->describe(), 'id' => $watch->id, 'note' => 'Live from now on: each clock-in/out reaches him as it happens, until he stops it.'];
    }

    private static function watchStop(array $args): array
    {
        self::actor();
        $q = \App\Models\AsfooraWatch::where('asfoora_chat_id', self::$chatId)->where('is_active', true)
            ->when(! empty($args['id']), fn ($q) => $q->whereKey((int) $args['id']));
        $stopped = $q->get()->map(fn ($w) => $w->describe())->all();
        $q->update(['is_active' => false]);

        return ['stopped' => $stopped];
    }

    private static function readSheet(array $args): array
    {
        $file = self::uploadedFile();
        if (! $file) {
            return ['error' => 'No sheet was uploaded in this chat - ask him to attach it (📎).'];
        }
        $sheets = SheetFile::read($file['path']);
        $name = (string) ($args['sheet'] ?? '') ?: array_key_first($sheets);
        $sheet = $sheets[$name] ?? null;
        if (! $sheet) {
            return ['error' => 'No sheet named '.$name, 'sheets' => array_keys($sheets)];
        }
        $offset = max(0, (int) ($args['offset'] ?? 0));

        return [
            'file' => $file['name'],
            'sheets' => array_map(fn ($s) => count($s['rows']).' rows', $sheets),
            'sheet' => $name,
            'headers' => $sheet['headers'],
            'rows' => array_slice($sheet['rows'], $offset, max(1, min(100, (int) ($args['limit'] ?? 50)))),
        ];
    }

    private static function amanChanges(array $args): array
    {
        $file = self::uploadedFile();
        if (! $file || ! self::$chatId) {
            return ['error' => 'No sheet was uploaded in this chat - ask him to attach Aman\'s sheet (📎).'];
        }
        $p = AmanSheetSync::prepare(self::$chatId, $file['path'], (string) ($args['showroom'] ?? '') ?: 'موتوجيت', (array) ($args['sheets'] ?? []));
        // Owner 2026-11-27: «غيّر الحالات» - she changes them herself
        if (! empty($args['apply']) && $p['summary']['action_id']) {
            $applied = AmanSheetSync::apply(\App\Models\AsfooraAction::findOrFail($p['summary']['action_id']), self::actor()->id);
            $p['summary']['applied'] = ['changed' => $applied['done'], 'skipped_status_changed_meanwhile' => count($applied['skipped']), 'failed' => count($applied['failed'])];
        }
        $tables = [
            ['title' => 'التغييرات اللي هتتنفذ', 'rows' => array_map(fn ($c) => array_diff_key($c, ['from_code' => 1, 'to_code' => 1]), $p['changes']), 'group' => true],
            ['title' => 'محتاج مراجعة', 'rows' => $p['review'], 'group' => true],
            ['title' => 'مش لاقيه عندنا', 'rows' => $p['not_found'], 'group' => true],
        ];

        // the AI gets the counts and a few examples; the files and the «نفّذ» button carry the rest
        return $p['summary'] + [
            'examples_changes' => array_slice(array_map(fn ($c) => array_diff_key($c, ['from_code' => 1, 'to_code' => 1]), $p['changes']), 0, 12),
            'examples_review' => array_slice($p['review'], 0, 8),
            'examples_not_found' => array_slice($p['not_found'], 0, 5),
            '_tables' => array_values(array_filter($tables, fn ($t) => $t['rows'] !== [])),
            '_action' => $p['summary']['action_id'],
        ];
    }

    private static function whatsappAlerts(array $args): array
    {
        $actor = self::actor();
        $raw = array_values(array_filter(array_map('trim', array_map('strval', (array) ($args['phones'] ?? $args['phone'] ?? [])))));
        $phones = [];
        foreach ($raw as $p) {
            $ok = \App\Domain\Conversations\DirectWhatsapp::phone($p);
            if (! $ok) {
                throw new \InvalidArgumentException("«{$p}» is not an Egyptian mobile number - ask him for it again (01xxxxxxxxx).");
            }
            $phones[$ok] = '0'.substr($ok, 2);
        }
        if (count($phones) > \App\Jobs\SendOwnerWhatsapp::MAX_NUMBERS) {
            throw new \InvalidArgumentException('At most '.\App\Jobs\SendOwnerWhatsapp::MAX_NUMBERS.' numbers.');
        }
        $before = \App\Jobs\SendOwnerWhatsapp::numbers($actor->notify_whatsapp);
        $actor->forceFill(['notify_whatsapp' => $phones ? implode(',', $phones) : null])->save();
        // a first message to each new number
        foreach (array_diff(array_keys($phones), $before) as $new) {
            \App\Jobs\SendOwnerWhatsapp::dispatch($actor->id, '🐦 عصفورة: من هنا ورايح تقارير المتابعة والتقرير اليومي هيوصلوا هنا كمان. ما تردش على الرقم ده، البوت مش هيرد هنا.', 'hello:'.$new.':'.now()->timestamp, $new)->afterCommit();
        }

        return ['whatsapp' => array_values($phones), 'note' => $phones ? 'A first message was sent to each new number now.' : 'Stopped.'];
    }

    /** Owner 2026-11-27: «ابعتلي تقرير عالواتساب» - now, not only the scheduled reports */
    private static function whatsappSend(array $args): array
    {
        $actor = self::actor();
        $text = trim((string) ($args['text'] ?? ''));
        if ($text === '') {
            throw new \InvalidArgumentException('The text to send is empty.');
        }
        $phones = \App\Jobs\SendOwnerWhatsapp::numbers($actor->notify_whatsapp);
        if ($phones === []) {
            throw new \InvalidArgumentException('No WhatsApp number is set. Ask him for the number, then whatsapp_alerts.');
        }
        \App\Jobs\SendOwnerWhatsapp::to($actor, '🐦 '.\App\Jobs\SendOwnerWhatsapp::plain($text), 'send:'.md5($text).':'.now()->timestamp);

        return ['sent_to' => array_map(fn ($p) => '0'.substr($p, 2), $phones), 'note' => 'Queued now; it arrives within a minute.'];
    }

    /** Owner 2026-11-27: actions run as him, from his chat only - never from a background watch. */
    private static function actor(): \App\Models\Staff
    {
        $actor = InstallmentRequest::currentActor();
        if (! $actor?->is_hitler) {
            throw new \InvalidArgumentException('Actions run only from the owner\'s chat, not from a watch or a report. Tell him to ask in the chat.');
        }

        return $actor;
    }

    /** @return list<int> */
    private static function ids(array $args): array
    {
        $ids = array_values(array_unique(array_map('intval', (array) ($args['ids'] ?? []))));
        if ($ids === [] || count($ids) > 500) {
            throw new \InvalidArgumentException($ids === [] ? 'No request numbers.' : 'At most 500 requests per call - split them.');
        }

        return $ids;
    }

    private static function changeStatus(array $args): array
    {
        self::actor();
        // Live 2026-12-02/04: «3999 الرقم غلط / 3885 مغلق» became one call with «الرقم غلط؛ الهاتف مغلق» on all three,
        // and «7060 لعدم الرد / 7206 ائتمانية» a first call rejecting all four «لعدم الرد» - the customers hear that
        // reason. Each request takes its own status and reason in one call.
        if (! empty($args['items'])) {
            $groups = [];
            foreach ((array) $args['items'] as $it) {
                // Live 2026-12-06: an Aman sheet's reasons came as reason_from aman on each item and were saved
                // as the showroom's note - each item's own source counts first.
                $from = ($it['reason_from'] ?? $args['reason_from'] ?? 'staff') === 'aman' ? 'aman' : 'staff';
                $key = ($it['status'] ?? '').'|'.trim((string) ($it['reason'] ?? '')).'|'.$from;
                $groups[$key] ??= ['ids' => [], 'status' => $it['status'] ?? '', 'reason' => trim((string) ($it['reason'] ?? '')), 'reason_from' => $from];
                $groups[$key]['ids'][] = (int) ($it['id'] ?? 0);
            }
            $sum = ['changed' => 0, 'customers_messaged' => 0, 'already_that_status' => [], 'not_found' => [], 'failed' => [], 'changed_ids' => [], 'by_status' => [],
                'status_changed' => [], 'reason_only' => [], 'no_whatsapp_chat' => [], 'quiet' => []];
            // Owner 2026-12-11: a reject / cancel message goes only when he said so - asked before anything changes
            self::notifyChosen($args, array_column($groups, 'status'));
            foreach ($groups as $g) {
                $r = self::changeStatus($g + array_intersect_key($args, ['notify_customers' => true]));
                foreach (['changed', 'customers_messaged'] as $k) {
                    $sum[$k] += $r[$k];
                }
                foreach (['already_that_status', 'not_found', 'failed', 'changed_ids', 'status_changed', 'reason_only', 'no_whatsapp_chat', 'quiet'] as $k) {
                    $sum[$k] = array_merge($sum[$k], $r[$k]);
                }
                $sum['by_status'][] = $r['to'].($g['reason'] !== '' ? ' ('.$g['reason'].')' : '').': '.implode('، ', $g['ids']);
            }

            return $sum;
        }
        if (empty($args['ids']) || blank($args['status'] ?? null)) {
            throw new \InvalidArgumentException('Give items (each request with its status and reason), or ids with one status.');
        }
        if (count(self::ids($args)) > 1 && preg_match('/[؛;]|\s\/\s/u', (string) ($args['reason'] ?? ''))) {
            throw new \InvalidArgumentException('That reason joins several reasons for several requests - send items, each request with its own reason.');
        }
        $status = (string) ($args['status'] ?? '');
        if (! isset(DeliveryResource::STATUS_LABELS[$status])) {
            throw new \InvalidArgumentException("Unknown status {$status}.");
        }
        self::notifyChosen($args, [$status]);
        $quiet = in_array($status, \App\Observers\InstallmentRequestObserver::QUIET_STATUSES, true) && ! $args['notify_customers'];
        $note = trim((string) ($args['reason'] ?? ''));
        $done = $same = $missing = $failed = $messaged = [];
        foreach (self::ids($args) as $id) {
            $r = InstallmentRequest::find($id);
            if (! $r) {
                $missing[] = $id;

                continue;
            }
            if ($r->status === $status && $note === '') {
                $same[] = $id;

                continue;
            }
            try {
                if ($note !== '') {
                    $parts = $r->checks_report;
                    $parts = is_array($parts) ? $parts : (filled($parts) ? ['staff' => (string) $parts] : []);
                    $r->checks_report = array_merge($parts, [($args['reason_from'] ?? 'staff') === 'aman' ? 'aman' : 'staff' => $note]);
                }
                $moved = $r->status !== $status;
                $r->status = $status;
                if ($quiet) {
                    $r->notifyCustomer = false;
                }
                $r->save();
                $done[] = $id;
                if ($moved) {
                    $messaged[] = $id;
                }
            } catch (\Throwable $e) {
                report($e);
                $failed[] = $id;
            }
        }

        // Live 2026-12-06: «اتغير 6 طلب، وصل واتساب لـ 0» - they were approved already (only the limit was
        // written) and four have no WhatsApp chat. What moved, what only got its reason, and who can't
        // be messaged are told apart.
        $notifiable = in_array($status, \App\Observers\InstallmentRequestObserver::NOTIFIABLE_STATUSES, true) && ! $quiet;
        $withChat = $messaged === [] ? [] : InstallmentRequest::whereIn('id', $messaged)->whereNotNull('whatsapp_conversation_id')->pluck('id')->map(fn ($i) => (int) $i)->all();

        return ['changed' => count($done), 'to' => DeliveryResource::STATUS_LABELS[$status], 'customers_messaged' => $notifiable ? count($withChat) : 0,
            'status_changed' => $messaged,
            'quiet' => $quiet && $messaged !== [] ? $messaged : [],
            'reason_only' => array_values(array_diff($done, $messaged)),
            'no_whatsapp_chat' => $notifiable ? array_values(array_diff($messaged, $withChat)) : [],
            'note_only' => array_values(array_diff($done, $messaged)),
            'already_that_status' => $same, 'not_found' => $missing, 'failed' => $failed, 'changed_ids' => array_slice($done, 0, 50)];
    }

    /**
     * Owner 2026-12-11: «خلي عصفوره تسالني الاول اذا كنت عايز ابعت رسايل ولا لا» - a reject or cancel
     * waits for his yes / no on the customers' message.
     */
    private static function notifyChosen(array $args, array $statuses): void
    {
        if (array_intersect($statuses, \App\Observers\InstallmentRequestObserver::QUIET_STATUSES) && ! is_bool($args['notify_customers'] ?? null)) {
            throw new \InvalidArgumentException('Nothing changed. Ask the owner first: «أبعت للعملا رسالة الرفض/الإلغاء ولا لأ؟» - then call again with notify_customers true or false as he answers.');
        }
    }

    private static function transfer(array $args): array
    {
        $actor = self::actor();
        // Live 2026-12-04: «حوّلي 20 كمان لسما» right after 20 to Habiba went to Habiba again - the number
        // from the last call was reused. The name he wrote is matched here, spelling evened out.
        $to = self::transferTarget((string) ($args['to_staff'] ?? ''));
        self::namedInHisMessage((string) ($args['as_written'] ?? ''), $to);
        $ids = self::ids($args);
        self::asHeAsked($ids, $to, (string) ($args['as_written'] ?? ''), (string) ($args['from_as_written'] ?? ''));
        $done = $same = $missing = $refused = [];
        $from = $statuses = [];
        foreach ($ids as $id) {
            $r = InstallmentRequest::find($id);
            if (! $r) {
                $missing[] = $id;

                continue;
            }
            if ((int) $r->staff_id === $to->id) {
                $same[] = $id;

                continue;
            }
            $holder = $r->staff?->name ?? '—';
            $label = DeliveryResource::STATUS_LABELS[$r->status] ?? $r->status;
            $r->forceFill(['staff_id' => $to->id, 'pending_staff_id' => null, 'transfer_requested_by' => null, 'transfer_requested_at' => null])->save();
            // the model puts the employee back silently when a move is not allowed: only what really moved is said
            if ((int) InstallmentRequest::whereKey($id)->value('staff_id') !== $to->id) {
                $refused[] = $id;

                continue;
            }
            $from[$holder] = ($from[$holder] ?? 0) + 1;
            $statuses[$label] = ($statuses[$label] ?? 0) + 1;
            $done[] = $id;
        }

        return ['moved' => count($done), 'to' => $to->name, 'by' => $actor->name, 'moved_from' => $from, 'moved_statuses' => $statuses,
            'already_his' => $same, 'not_found' => $missing, 'refused_by_system' => $refused, 'now_has' => self::load($to->id)];
    }

    /**
     * Owner 2026-12-19: «حولي 20 طلب متوقف على حبيبة» took 20 from other employees; then «من يوزر متوقف» took
     * the newest 20 on that account whatever their status: 6 stuck, 11 rejected, 3 waiting. Requests SHE
     * picked (he did not write their numbers) must be in the status he named, and are taken from a
     * working employee only when he named that employee. One that is not stops the whole transfer.
     */
    private static function asHeAsked(array $ids, \App\Models\Staff $to, string $toWritten, string $fromWritten): void
    {
        $parking = \App\Models\Staff::whereIn('email', array_column(InstallmentRequest::PARKING_ACCOUNTS, 0))->pluck('id')->map(fn ($id) => (int) $id)->all();
        if (! self::$answerId || in_array($to->id, $parking, true)) {
            return;
        }
        $messages = \App\Models\AsfooraMessage::where('asfoora_chat_id', self::$chatId)->where('id', '<', self::$answerId)->where('content', '!=', '')
            ->latest('id')->limit(8)->get(['role', 'content']);
        $his = $messages->where('role', 'user')->take(2)->pluck('content')->values();
        // the message he answers is quoted in his: its numbers are his choice, its words are not
        $own = $his->map(fn ($t) => preg_replace('/\[بيرد .*$/su', '', $t))->values();
        if ($own->isEmpty() || preg_match('/(?<!\p{L})[وف]?رجع/u', NameMatch::normalize($own[0]))) {
            return; // «رجعهم زي ما كانوا»: whatever they are now, they go back
        }
        $numbers = function ($texts) {
            preg_match_all('/\d+/', $texts->implode(' '), $m);

            return array_map('intval', $m[0]);
        };
        $picked = InstallmentRequest::with('staff')->whereIn('id', array_diff($ids, $numbers($his)))->where('staff_id', '!=', $to->id)->get();
        if ($picked->isEmpty()) {
            return;
        }

        // «آه حوّل» alone: what it is about is in his message before it
        $without = fn (string $t) => $toWritten === '' ? $t : str_replace($toWritten, ' ', $t);
        $wanted = self::statusesIn($without($own[0]));
        if ($wanted === [] && mb_strlen($own[0]) <= 30 && isset($own[1])) {
            $wanted = self::statusesIn($without($own[1]));
        }
        $label = fn ($s) => DeliveryResource::STATUS_LABELS[$s] ?? $s;
        $list = fn ($rows, $by) => $rows->groupBy($by)->map(fn ($g, $k) => "{$k} ".$g->count().' (#'.$g->pluck('id')->take(30)->implode('، #').')')->implode(' | ');
        $wrong = $wanted === [] ? collect() : $picked->reject(fn ($r) => in_array($r->status, $wanted, true));
        if ($wrong->isNotEmpty()) {
            throw new \InvalidArgumentException('Nothing was moved: he asked for «'.implode('، ', array_map($label, $wanted)).'» but these are not: '.$list($wrong, fn ($r) => $label($r->status))
                .'. An account called «متوقف» also holds requests in other statuses. Call list_requests again with statuses ['.implode(', ', $wanted).'] (and staff = the account) for the number he asked, then transfer those. Fewer than he asked for? Move what there is and tell him how many.');
        }

        // a list he already saw in this chat («حوّليهم لسما») is his choice too
        $seen = $numbers($messages->pluck('content'));
        $owners = \App\Models\Staff::where('is_hitler', true)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $taken = $picked->filter(fn ($r) => $r->staff_id && ! in_array((int) $r->staff_id, [...$parking, ...$owners], true) && ! in_array($r->id, $seen, true));
        $fromNorm = mb_strtolower(NameMatch::normalize($fromWritten));
        $named = $fromNorm !== '' && self::statusesIn($fromWritten) === [] && $fromNorm !== mb_strtolower(NameMatch::normalize($toWritten))
            && str_contains(mb_strtolower(NameMatch::normalize($own->implode("\n"))), $fromNorm);
        if ($taken->isNotEmpty() && ! $named) {
            throw new \InvalidArgumentException('Nothing was moved: these are with employees he did not say to take from: '.$list($taken, fn ($r) => $r->staff?->name ?? '—')
                .'. Take them from the parking accounts instead (staff = the number of the account «متوقف»/«مرفوض»… with the statuses he asked for). If he did name the employee, send the name in from_as_written; if it is not clear, ask him «من مين؟».');
        }
    }

    /**
     * The statuses his words name («20 طلب متوقف»، «المرفوضة»); [] = none. «مش المرفوض» names nothing.
     *
     * @return list<string>
     */
    public static function statusesIn(string $text): array
    {
        $t = NameMatch::normalize($text);
        $has = fn (string $stem, string $in) => preg_match('/(?<!\p{L})[وفبل]{0,2}(?:ال|ل)?(?:'.$stem.')/u', $in) === 1;
        $found = $has('يستدل|غير مقيم', $t) ? ['not_found', 'rejected'] : [];
        $t = preg_replace('/(?<!\p{L})(?:مش|غير|بدون|ماعدا|عدا)\s+(?:من\s+)?\p{L}+/u', ' ', $t);
        foreach (['ائتمان|ايتمان' => 'credit_rejected', 'ايسكور|اي سكور|اسكور' => 'iscore_rejected', 'جنايي' => 'criminal_rejected', 'تيكت' => 'ticket'] as $stem => $status) {
            if ($has($stem, $t)) {
                $found[] = $status;
            }
        }
        if ($found === [] && $has('مرفوض', $t)) {
            $found = self::REJECTED;
        }
        if ($has('متوقف\p{L}*\s+امان', $t)) {
            $found[] = 'paused_aman';
        } elseif ($has('متوقف', $t)) {
            array_push($found, 'paused', 'paused_aman');
        }
        foreach (['موافقه|موافقات|موافق عليه' => ['approved'], 'ملغي|لاغي' => ['canceled'], 'انتظار' => ['new'], 'جديد|جداد' => ['new', 'new_request'], 'تحت الاستعلام' => ['pending', 'work_check']] as $stem => $statuses) {
            if ($has($stem, $t)) {
                array_push($found, ...$statuses);
            }
        }

        return array_values(array_unique($found));
    }

    /**
     * Live 2026-11-29 / 12-04: requests went to Habiba when he wrote «لسما», and 10 were moved that he
     * never asked to move. A transfer goes only to an employee named in his last two messages.
     */
    private static function namedInHisMessage(string $asWritten, \App\Models\Staff $to): void
    {
        if (! self::$answerId) {
            return;
        }
        $said = \App\Models\AsfooraMessage::where('asfoora_chat_id', self::$chatId)->where('role', 'user')
            ->where('id', '<', self::$answerId)->latest('id')->limit(2)->pluck('content')->implode("\n");
        if (trim($said) === '') {
            return;
        }
        $norm = fn (string $t) => mb_strtolower(NameMatch::normalize($t));
        $w = trim(ltrim(trim($asWritten), '#'));
        if ($w === '' || ! str_contains($norm($said), $norm($w))) {
            throw new \InvalidArgumentException("Nothing was moved: «{$asWritten}» is not in his message. Move requests only to the employee he names in this message - if he did not name one, ask him who.");
        }
        // «سما» may not match «sama» by spelling - only a name that clearly is someone else stops it
        try {
            $named = ctype_digit($w) ? null : self::transferTarget($w);
        } catch (\InvalidArgumentException) {
            $named = null;
        }
        if ($named && $named->id !== $to->id) {
            throw new \InvalidArgumentException("Nothing was moved: he wrote «{$w}» but to_staff is {$to->name}. Find «{$w}» in the staff list and call again.");
        }
    }

    private static function transferTarget(string $who): \App\Models\Staff
    {
        $who = trim(ltrim(trim($who), '#'));
        if (ctype_digit($who)) {
            return \App\Models\Staff::find((int) $who) ?? throw new \InvalidArgumentException('No employee with that number - check the staff list.');
        }
        // «لسما» / «لحبيبه»: the Arabic «ل» (to) glued to the name
        $names = array_unique(array_filter([$who, preg_replace('/^ل(?=\p{L}{3,})/u', '', $who)]));
        $hits = \App\Models\Staff::get(['id', 'name', 'email'])->filter(function ($s) use ($names) {
            foreach ($names as $n) {
                [$k, $name] = [mb_strtolower(NameMatch::normalize($n)), mb_strtolower(NameMatch::normalize((string) $s->name))];
                if ($k !== '' && ($name === $k || str_starts_with(mb_strtolower((string) $s->email), mb_strtolower($n).'@')
                    || NameMatch::score($k, $name) >= 1 || NameMatch::score($name, $k) >= 1)) {
                    return true;
                }
            }

            return false;
        });
        if ($hits->count() !== 1) {
            throw new \InvalidArgumentException($hits->isEmpty()
                ? "No employee called «{$who}» - find him in the staff list (Arabic/English spelling) and call again with his number."
                : "«{$who}» is more than one employee: ".$hits->map(fn ($s) => "#{$s->id} {$s->name}")->implode('، ').' - ask which.');
        }

        return $hits->first();
    }

    private static function deduction(array $args): array
    {
        self::actor();
        $staff = \App\Models\Staff::find((int) ($args['staff'] ?? 0));
        if (! $staff) {
            throw new \InvalidArgumentException('No employee with that number - check the staff list.');
        }
        $rate = \App\Models\EmployeeDeduction::dayRate($staff);
        $amount = isset($args['amount']) ? round((float) $args['amount'], 2) : null;
        $days = isset($args['days']) ? (float) $args['days'] : null;
        if ($days === null && $amount !== null) {
            if ($rate <= 0) {
                throw new \InvalidArgumentException("{$staff->name} has no monthly salary in the system, so an amount can't be turned into days - ask him to set the salary or give days.");
            }
            $days = round($amount / $rate, 2);
        }
        if (! $days || $days <= 0 || $days > 31) {
            throw new \InvalidArgumentException('Give days (up to 31) or an amount.');
        }
        $d = \App\Models\EmployeeDeduction::create([
            'staff_id' => $staff->id, 'days' => $days, 'reason' => mb_substr(trim((string) $args['reason']), 0, 500),
            'deduction_date' => filled($args['date'] ?? null) ? Carbon::parse($args['date'])->toDateString() : now()->toDateString(),
        ]);
        if ($amount !== null && ! isset($args['days'])) {
            $d->forceFill(['amount' => $amount])->save(); // exactly what he said
        }
        RecordChanges::log($d->fresh(), 'created', self::actor()->id, $d->fresh()->getAttributes(), []);

        return ['deduction_id' => $d->id, 'employee' => $staff->name, 'days' => (float) $d->days, 'amount' => (float) $d->fresh()->amount, 'date' => $d->deduction_date->toDateString(), 'reason' => $d->reason];
    }

    /** Owner 2026-12-01: «اتحكم ف اي حاجه ف السيستم» - prepared, applied on his «نفّذ» */
    private static function recordChange(array $args): array
    {
        self::actor();
        if (! self::$chatId) {
            throw new \InvalidArgumentException('No chat.');
        }

        return RecordChanges::prepare(array_values((array) ($args['operations'] ?? [])), self::$chatId);
    }

    private static function moveMachine(array $args): array
    {
        self::actor();
        $item = \App\Models\InventoryItem::with('inventory.product')->find((int) ($args['inventory_item_id'] ?? 0));
        $machineId = $item?->inventory?->product?->machine_id;
        if (! $item || ! $machineId) {
            throw new \InvalidArgumentException('No such piece in the inventory.');
        }
        $t = app(\App\Domain\Inventory\InventoryStock::class)->transfer(['machine_id' => (int) $machineId, 'inventory_item_id' => $item->id,
            'to_warehouse_id' => (int) ($args['to_warehouse_id'] ?? 0), 'note' => mb_substr((string) ($args['note'] ?? ''), 0, 1000) ?: null]);
        $names = DB::table('warehouses')->pluck('name', 'id');

        return ['moved' => true, 'piece' => $item->id, 'chassis' => $item->chassis_number, 'from' => $names[$t->from_warehouse_id] ?? null, 'to' => $names[$t->to_warehouse_id] ?? null];
    }

    /** «نفّذ» on any prepared action: a record change, or the Aman sheet's statuses */
    public static function applyAction(\App\Models\AsfooraAction $action, int $staffId): array
    {
        return $action->kind === RecordChanges::KIND
            ? RecordChanges::apply($action, $staffId)
            : \App\Models\InstallmentRequest::viaAsfoora(fn () => AmanSheetSync::apply($action, $staffId));
    }

    /** Owner 2026-12-01: «الغي الخصم» - she could add one but not take it back */
    private static function cancelDeduction(array $args): array
    {
        $actor = self::actor();
        $q = \App\Models\EmployeeDeduction::query();
        if (! empty($args['deduction_id'])) {
            $q->whereKey((int) $args['deduction_id']);
        } elseif (! empty($args['staff'])) {
            $q->where('staff_id', (int) $args['staff'])
                ->when(filled($args['date'] ?? null),
                    fn ($q) => $q->whereDate('deduction_date', Carbon::parse($args['date'])->toDateString()),
                    fn ($q) => $q->whereDate('deduction_date', '>=', now()->subDays(31)->toDateString()));
        } else {
            throw new \InvalidArgumentException('Give deduction_id, or staff (and date).');
        }
        $found = $q->latest('id')->limit(10)->get();
        $describe = fn ($d) => ['deduction_id' => $d->id, 'employee' => \App\Models\Staff::whereKey($d->staff_id)->value('name'), 'days' => (float) $d->days,
            'amount' => (float) $d->amount, 'date' => $d->deduction_date?->toDateString(), 'reason' => $d->reason];
        if ($found->isEmpty()) {
            return ['cancelled' => null, 'note' => 'No such deduction - nothing was cancelled.'];
        }
        if ($found->count() > 1) {
            return ['cancelled' => null, 'matches' => $found->map($describe)->all(), 'note' => 'Several deductions match - nothing was cancelled. Ask him which one, then call again with its deduction_id.'];
        }
        $d = $found->first();
        $row = $describe($d);
        // kept in the log: there is no other copy once it is gone
        \Illuminate\Support\Facades\Log::info('Asfoora cancelled a deduction', ['by' => $actor->id, 'row' => $d->getAttributes()]);
        $d->delete();
        RecordChanges::log($d, 'deleted', $actor->id, [], $d->getAttributes());

        return ['cancelled' => $row];
    }

    /** The groups the AI sorted the requests into: counts back to it, the tables to the Excel export. */
    public static function groups(array $args): array
    {
        $out = [];
        $tables = [];
        foreach (array_slice((array) ($args['groups'] ?? []), 0, 6) as $group) {
            $ids = array_values(array_unique(array_map('intval', (array) ($group['ids'] ?? []))));
            $notes = collect((array) ($group['notes'] ?? []))->filter(fn ($n) => isset($n['id']))->mapWithKeys(fn ($n) => [(string) (int) $n['id'] => (string) ($n['note'] ?? '')])->all();
            $rows = $ids === [] ? [] : self::history(['ids' => $ids], self::EXPORT_ROWS)['requests'];
            $found = array_column($rows, 'id');
            $title = mb_substr(trim((string) ($group['title'] ?? 'مجموعة')) ?: 'مجموعة', 0, 60);

            $out[] = ['title' => $title, 'count' => count($rows), 'not_found' => array_values(array_diff($ids, $found))];
            $tables[] = ['title' => $title, 'rows' => self::withNotes($rows, $notes), 'notes' => $notes,
                'source' => ['tool' => 'requests_with_history', 'args' => ['ids' => $ids]], 'highlight' => (array) ($args['highlight'] ?? []), 'group' => true];
        }

        return ['files' => $out, '_tables' => $tables];
    }

    /** the AI's note on each request as the first column after the number */
    public static function withNotes(array $rows, array $notes): array
    {
        if ($notes === []) {
            return $rows;
        }

        return array_map(fn ($r) => ['id' => $r['id'], 'verdict' => $notes[(string) $r['id']] ?? null] + $r, $rows);
    }

    /**
     * Live 2026-11-26: a report of 479 stuck requests had the AI page through all of them (200 at a
     * time) - 40k tokens a round, and the provider dropped the call. It now gets the numbers over
     * every matching request (per status, holder, who it was taken from, Aman's commonest reasons)
     * and one page of rows; the Excel export has them all.
     */
    private static function historySummary(array $args): array
    {
        $all = self::history(['offset' => 0] + $args, self::EXPORT_ROWS)['requests'];
        $offset = max(0, (int) ($args['offset'] ?? 0));
        // one page is for examples - the counts and the file cover the rest
        // Live 2026-12-01: 60 requests came back 50 and she could not say «none of them»: up to 100 are all shown
        $limit = max(1, min(100, (int) ($args['limit'] ?? (count($all) <= 100 ? 100 : self::LIST_DEFAULT))));
        $cut = fn ($t) => $t !== null && mb_strlen((string) $t) > 220 ? mb_substr((string) $t, 0, 220).'…' : $t;
        $page = array_map(fn ($r) => ['aman_reason' => $cut($r['aman_reason']), 'staff_note' => $cut($r['staff_note'])] + $r, array_slice($all, $offset, $limit));
        $top = fn (string $key, int $n) => collect($all)->map(fn ($r) => $r[$key] ? mb_substr(preg_replace('/\s+/u', ' ', (string) $r[$key]), 0, 70) : '(فاضي)')
            ->countBy()->sortDesc()->take($n)->all();

        return [
            'total_matching' => count($all),
            'summary' => [
                'by_status' => collect($all)->countBy('status')->sortDesc()->all(),
                'by_current_staff' => collect($all)->countBy('current_staff')->sortDesc()->all(),
                'by_taken_from' => collect($all)->whereNotNull('taken_from')->countBy('taken_from')->sortDesc()->all(),
                'still_with_their_employee' => collect($all)->where('still_with_employee', true)->count(),
                'edited' => collect($all)->where('edits', '>', 0)->count(),
                // requests each one edited (one request edited by two counts for both)
                'edited_by' => collect($all)->flatMap(fn ($r) => $r['edited_by'] ? array_map(fn ($p) => preg_replace('/×\d+$/u', '', $p), explode('، ', $r['edited_by'])) : [])->countBy()->sortDesc()->all(),
                'by_uploaded_by' => collect($all)->countBy('uploaded_by')->sortDesc()->take(15)->all(),
                'top_aman_reasons' => $top('aman_reason', 8),
                'top_staff_notes' => $top('staff_note', 5),
            ],
            'shown' => count($page),
            'offset' => $offset,
            'requests' => $page,
            'note' => 'Counts above are over ALL matching requests. The Excel file has every one of them - do not page through them for a report.',
        ];
    }

    public static function exportHistory(array $args): array
    {
        return self::history($args, self::EXPORT_ROWS)['requests'];
    }

    /**
     * Owner 2026-11-26: "الشيت ملعبك ومش مفهوم". Aman's words came twice («وظيفة مرفوضه» and
     * «رد أمان: وظيفة مرفوضه»), and the employee's note was buried under the system's own lines
     * («اتقدم من رابط الفورم…»، «العميل عدّل من…»). Each line once, without those.
     */
    public static function tidy(?string $text, bool $staffNote = false): ?string
    {
        $seen = [];
        $lines = [];
        foreach (preg_split('/\R/u', (string) $text) as $line) {
            $line = trim(preg_replace('/\s+/u', ' ', $line));
            if ($staffNote && preg_match('/^(اتقدم من رابط الفورم|العميل عد[ّ]?ل|العميل رج[ّ]?ع)/u', $line)) {
                continue;
            }
            $line = trim(preg_replace(['/^(رد أمان|رد امان|أمان قال|امان قال)\s*:\s*/u', '/\s*—\s*الموظف كتب رقم طلب أمان:\s*\d+/u'], '', $line));
            $key = preg_replace('/[^\p{L}\p{N}]+/u', '', $line);
            if ($line === '' || $line === '-' || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $lines[] = $line;
        }

        return $lines === [] ? null : implode("\n", $lines);
    }

    /** The whole list for the Excel export. */
    public static function exportList(array $args): array
    {
        return self::list(['limit' => self::EXPORT_ROWS] + $args, self::EXPORT_ROWS)['requests'];
    }

    private static function list(array $args, int $cap = self::LIST_LIMIT): array
    {
        $limit = max(1, min($cap, (int) ($cap === self::LIST_LIMIT ? ($args['limit'] ?? self::LIST_DEFAULT) : $cap)));
        $query = self::base($args)->leftJoin('machines as m', 'm.id', '=', 'r.machine_id');
        $byStatus = (clone $query)->selectRaw('r.status, count(*) as n')->groupBy('r.status')->orderByDesc('n')->pluck('n', 'status')
            ->mapWithKeys(fn ($n, $s) => [DeliveryResource::STATUS_LABELS[$s] ?? $s => (int) $n])->all();
        $total = array_sum($byStatus);

        $rows = $query->orderByDesc('r.id')->offset(max(0, (int) ($args['offset'] ?? 0)))->limit($limit)->get([
            'r.id', 'r.applicant_name', 'r.applicant_national_id', 'r.applicant_phone', 'r.applicant_phone_2', 'r.status', 's.name as staff',
            'r.installment_type', 'm.name as machine', 'r.months', 'r.checks_report', 'r.notes', 'r.created_at', 'r.status_updated_at',
        ])->map(fn ($r) => [
            'id' => $r->id,
            'customer' => $r->applicant_name,
            'national_id' => $r->applicant_national_id,
            'phone' => $r->applicant_phone,
            'phone_2' => $r->applicant_phone_2,
            'status' => DeliveryResource::STATUS_LABELS[$r->status] ?? $r->status,
            'staff' => $r->staff,
            'system' => $r->installment_type,
            'machine' => $r->machine,
            'months' => $r->months,
            'reason' => DeliveryResource::reasonText($r->checks_report),
            'notes' => $r->notes ? mb_substr(strip_tags((string) $r->notes), 0, 200) : null,
            'created_at' => $r->created_at,
            'status_updated_at' => $r->status_updated_at,
        ])->all();

        return ['total_matching' => $total, 'by_status' => $byStatus, 'shown' => count($rows), 'requests' => $rows];
    }

    private static function details(int $id): array
    {
        $r = DB::table('installment_requests as r')
            ->leftJoin('staff as s', 's.id', '=', 'r.staff_id')
            ->leftJoin('machines as m', 'm.id', '=', 'r.machine_id')
            ->where('r.id', $id)
            ->first(['r.*', 's.name as staff_name', 'm.name as machine_name']);

        if (! $r) {
            return ['error' => "No request #{$id}."];
        }

        // images and files are paths - not useful in a chat
        $fields = collect((array) $r)->reject(fn ($v, $k) => $v === null || $v === '' || preg_match('/image|_file$|_images$|video/', $k))->all();
        $fields['status'] = DeliveryResource::STATUS_LABELS[$r->status] ?? $r->status;
        $fields['checks_report'] = DeliveryResource::reasonText($r->checks_report);

        $log = DB::table('activity_log as a')
            ->leftJoin('staff as c', fn ($j) => $j->on('c.id', '=', 'a.causer_id')->where('a.causer_type', 'like', '%Staff'))
            ->where('a.subject_type', 'like', '%InstallmentRequest')->where('a.subject_id', $id)
            ->orderByDesc('a.id')->limit(40)
            ->get(['a.created_at', 'a.description', 'a.event', 'a.properties', 'c.name as by'])
            ->map(fn ($a) => [
                'at' => $a->created_at,
                'by' => $a->by ?? 'غير معروف',
                'what' => $a->description ?: $a->event,
                'details' => mb_substr((string) $a->properties, 0, 400),
            ])->all();

        return ['request' => $fields, 'log' => $log];
    }

    /** what he can ask for => [the request's column, what it is called, the bot's document type, party] */
    public const DOCUMENTS = [
        'id_front' => ['applicant_id_image', 'بطاقة العميل (وش)', 'national_id_front', 'applicant'],
        'id_back' => ['applicant_id_back_image', 'بطاقة العميل (ضهر)', 'national_id_back', 'applicant'],
        'guarantor_id_front' => ['guarantor_id_image', 'بطاقة الضامن (وش)', 'national_id_front', 'guarantor'],
        'guarantor_id_back' => ['guarantor_id_back_image', 'بطاقة الضامن (ضهر)', 'national_id_back', 'guarantor'],
        'salary_slip' => ['salary_slip_file', 'مفردات المرتب', 'salary_slip', 'applicant'],
        'pension' => ['pension_statement_file', 'بيان المعاش', 'pension_statement', 'applicant'],
        'commercial_reg' => ['commercial_reg_file', 'السجل التجاري', 'commercial_register', 'applicant'],
        'tax_card' => ['tax_card_file', 'البطاقة الضريبية', 'tax_card', 'applicant'],
        'medical_card' => ['medical_card_image', 'كارت الميديكال', null, 'applicant'],
        'price_offer' => ['price_offer_image', 'عرض السعر', null, 'applicant'],
        'selfie' => ['selfie_image', 'صورة العميل (سيلفي)', null, 'applicant'],
        'income_proof' => ['free_income_proof_images', 'إثبات الدخل', null, 'applicant'],
        'place' => ['place_video', 'صور مكان الشغل', null, 'applicant'],
        'all' => [null, 'كل المستندات', null, null],
    ];

    /**
     * Owner 2026-12-17: «ابعتيلي صورة بطاقة العميل» about a request - the photos themselves on WhatsApp.
     * From the request's own columns; one the bot collected but never copied there, from the bot's
     * application. Only what was really found is said sent.
     */
    private static function sendDocuments(array $args): array
    {
        $actor = self::actor();
        $id = (int) ($args['id'] ?? 0);
        $request = InstallmentRequest::withTrashed()->find($id);
        if (! $request) {
            throw new \InvalidArgumentException("No request #{$id}. Do not guess a number: ask him which request.");
        }
        $wanted = array_values(array_unique(array_filter((array) ($args['documents'] ?? []), fn ($d) => isset(self::DOCUMENTS[$d]))));
        if ($wanted === [] || in_array('all', $wanted, true)) {
            $wanted = $wanted === [] ? ['id_front', 'id_back'] : array_keys(array_diff_key(self::DOCUMENTS, ['all' => 1]));
        }
        $all = (array) ($args['documents'] ?? []) !== [] && in_array('all', (array) $args['documents'], true);

        $public = \Illuminate\Support\Facades\Storage::disk('public');
        $items = [];
        $missing = [];
        foreach ($wanted as $key) {
            [$column, $label, $type, $party] = self::DOCUMENTS[$key];
            $paths = array_values(array_filter(array_map(fn ($p) => is_string($p) ? trim($p) : null, (array) ($request->{$column} ?? []))));
            $found = 0;
            foreach (array_slice($paths, 0, 6) as $i => $path) {
                if (! $public->exists($path)) {
                    continue;
                }
                $items[] = self::mediaItem(asset('storage/'.$path), $path, "طلب #{$request->id} - {$label}".(count($paths) > 1 ? ' '.($i + 1) : ''));
                $found++;
            }
            if ($found === 0 && $type && ($media = self::botDocument($request->id, $type, $party))) {
                $items[] = self::mediaItem(...self::publicCopy($media), caption: "طلب #{$request->id} - {$label}");
                $found++;
            }
            if ($found === 0 && ! $all) {
                $missing[] = $label;
            }
        }
        $sent = array_map(fn ($i) => $i['caption'], $items);
        if ($items === []) {
            return ['error' => "طلب #{$request->id} مالوش صور متسجلة من دول: ".implode('، ', $missing ?: [self::DOCUMENTS['all'][1]]).'. ما اتبعتش حاجة.', 'missing' => $missing];
        }

        $chat = \App\Models\AsfooraChat::find(self::$chatId);
        if ($chat && filled($chat->whatsapp_jid) && $chat->whatsapp_bot_id) {
            if (! AsfooraWhatsapp::sendMedia((int) $chat->whatsapp_bot_id, $chat->whatsapp_jid, $items, 'asf_docs_'.(self::$answerId ?? 0).'_'.$request->id.'_'.md5(implode('|', $sent)))) {
                return ['error' => 'رقم الواتساب ما قبلش الصور دلوقتي (سيرفر الواتساب). ما اتبعتش حاجة - جرّب تاني كمان شوية.'];
            }
            $to = 'المحادثة دي';
        } else {
            $phones = \App\Jobs\SendOwnerWhatsapp::numbers($actor->notify_whatsapp);
            if ($phones === []) {
                throw new \InvalidArgumentException('No WhatsApp number is set for him. Ask him for the number, then whatsapp_alerts.');
            }
            \App\Jobs\SendOwnerWhatsapp::to($actor, '', 'docs:'.$request->id.':'.md5(implode('|', $sent)).':'.now()->timestamp, null, $items);
            $to = implode('، ', array_map(fn ($p) => '0'.substr($p, 2), $phones));
        }

        return ['request' => $request->id, 'customer' => $request->applicant_name, 'sent' => $sent, 'missing' => $missing, 'sent_to' => $to]
            + ($request->trashed() ? ['note' => 'الطلب ده محذوف من السيستم.'] : []);
    }

    private static function mediaItem(string $url, string $path, string $caption): array
    {
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $pdf = $ext === 'pdf';

        return ['url' => $url, 'path' => $path, 'type' => $pdf ? 'document' : 'image', 'mime' => ['pdf' => 'application/pdf', 'png' => 'image/png', 'webp' => 'image/webp'][$ext] ?? 'image/jpeg',
            'filename' => basename($path), 'caption' => $caption];
    }

    /** the photo the bot collected for this request's application, of this type and party */
    private static function botDocument(int $requestId, string $type, string $party): ?\App\Models\MessageMedia
    {
        $doc = \App\Models\ApplicationDocument::query()
            ->whereIn('application_id', \App\Models\Application::where('installment_request_id', $requestId)->pluck('id'))
            ->where('party', $party)
            ->where(fn ($q) => $q->where('detected_type_key', $type)->orWhere('expected_type_key', $type))
            ->whereNotNull('media_id')->latest('id')->first();
        $media = $doc?->media;

        return $media && \Illuminate\Support\Facades\Storage::disk($media->disk ?: 'local')->exists($media->path) ? $media : null;
    }

    /** a private photo copied where the worker can fetch it (the reports folder is emptied after two days) */
    private static function publicCopy(\App\Models\MessageMedia $media): array
    {
        $disk = $media->disk ?: 'local';
        if ($disk === 'public') {
            return [asset('storage/'.$media->path), $media->path];
        }
        $ext = pathinfo($media->path, PATHINFO_EXTENSION) ?: 'jpg';
        $path = \App\Jobs\SendOwnerWhatsapp::REPORTS_DIR.'/'.\Illuminate\Support\Str::random(32).'.'.$ext;
        \Illuminate\Support\Facades\Storage::disk('public')->put($path, \Illuminate\Support\Facades\Storage::disk($disk)->get($media->path));

        return [asset('storage/'.$path), $path];
    }

    /** Owner 2026-11-30: a request filed through her - see RequestDraft. */
    private static function draft(array $args): array
    {
        $chat = \App\Models\AsfooraChat::find(self::$chatId);
        if (! $chat) {
            return ['error' => 'No chat'];
        }
        $draft = RequestDraft::current($chat->id);
        if (($args['cancel'] ?? false) || ($args['new'] ?? false)) {
            $draft?->update(['status' => 'cancelled']);
            if ($args['cancel'] ?? false) {
                return ['cancelled' => (bool) $draft];
            }
            $draft = null;
        }
        $draft ??= RequestDraft::open($chat->id, $chat->staff_id);

        return RequestDraft::state($draft);
    }

    private static function draftUpdate(array $args): array
    {
        $chat = \App\Models\AsfooraChat::find(self::$chatId);
        if (! $chat) {
            return ['error' => 'No chat'];
        }
        $draft = RequestDraft::open($chat->id, $chat->staff_id);
        $result = RequestDraft::update($draft, (array) ($args['fields'] ?? []), (array) ($args['files'] ?? []), $args['staff'] ?? null);

        return $result + ['state' => RequestDraft::state($draft->fresh(), false)];
    }

    private static function draftSubmit(): array
    {
        $actor = self::actor();
        $draft = RequestDraft::current((int) self::$chatId);
        if (! $draft) {
            return ['error' => 'مفيش طلب مفتوح في المحادثة دي'];
        }

        return RequestDraft::submit($draft, $actor);
    }

    /** a staff argument (number, name or email) to the ids it matches */
    public const UPLOAD_STATUS = ['uploaded' => 'اترفع على أمان', 'held' => 'اتوقف (الطلب بقى متوقف)', 'rejected_before' => 'مرفوض قبل كده على أمان',
        'error' => 'حصل خطأ', 'released' => 'اتساب من غير رفع', 'canceled' => 'اتلغى', 'claimed' => 'لسه شغال عليه'];

    /**
     * Owner 2026-12-01: «احمد وليد وشادي رفعو كام طلب انهارده من كنترول الإكستنشن» - she counted the
     * requests they created (0 and 0) and was called a liar: Shady had put 3 on Aman. The extension's own
     * record (aman_uploads) is what answers it.
     */
    private static function extensionUploads(array $args): array
    {
        $at = fn (?string $v, bool $end) => blank($v) ? null
            : (preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($v)) ? ($end ? Carbon::parse($v)->endOfDay() : Carbon::parse($v)->startOfDay()) : Carbon::parse($v));
        $from = $at($args['from'] ?? null, false) ?? now()->startOfDay();
        $to = $at($args['to'] ?? null, true) ?? now();
        $staff = self::staffIds($args['staff'] ?? null);

        $rows = DB::table('aman_uploads as u')->leftJoin('installment_requests as r', 'r.id', '=', 'u.installment_request_id')
            ->leftJoin('staff as s', 's.id', '=', 'u.staff_id')
            ->whereBetween('u.created_at', [$from, $to])
            ->when($staff !== null, fn ($q) => $q->whereIn('u.staff_id', $staff ?: [0]))
            ->when(filled($args['status'] ?? null), fn ($q) => $q->where('u.status', $args['status']))
            ->orderBy('u.id')
            ->limit(10000)
            ->get(['u.installment_request_id', 'r.applicant_name', 's.name as staff', 'u.status', 'u.aman_ref', 'u.message', 'u.created_at', 'u.finished_at']);

        $label = fn ($s) => self::UPLOAD_STATUS[$s] ?? $s;

        // Owner 2026-12-01: «المفروض بيغيروا في حالات الطلبات» - the statuses they changed in the same window,
        // with the extension or by hand (Ahmed Walead's 6 today were all by hand). Those named, else everyone
        // who used it in the window (aman_extension_enabled is on for every employee by default).
        $people = $staff ?? DB::table('aman_uploads')->whereBetween('created_at', [$from, $to])->distinct()->pluck('staff_id')
            ->map(fn ($id) => (int) $id)->all();
        $statusLabel = fn ($s) => DeliveryResource::STATUS_LABELS[$s] ?? (string) $s;
        $names = DB::table('staff')->pluck('name', 'id');
        $changes = collect(DB::table('activity_log')->where('subject_type', InstallmentRequest::class)->where('event', 'updated')
            ->whereBetween('created_at', [$from, $to])->whereIn('causer_id', $people ?: [0])
            ->orderBy('id')->get(['subject_id', 'causer_id', 'properties']))
            ->map(function ($l) {
                $p = json_decode((string) $l->properties, true) ?: [];

                return array_key_exists('status', $p['attributes'] ?? []) && ($p['old']['status'] ?? null) !== $p['attributes']['status']
                    ? ['who' => (int) $l->causer_id, 'id' => (int) $l->subject_id, 'from' => $p['old']['status'] ?? null, 'to' => $p['attributes']['status']] : null;
            })->filter();
        $status = $changes->groupBy('who')->mapWithKeys(fn ($g, $who) => [$names[$who] ?? '#'.$who => [
            'requests' => $g->pluck('id')->unique()->count(),
            'changes' => $g->countBy(fn ($c) => $statusLabel($c['from']).' ← '.$statusLabel($c['to']))->sortDesc()->all(),
            'ids' => $g->pluck('id')->unique()->values()->take(100)->all(),
        ]])->all();

        return [
            'from' => $from->format('Y-m-d H:i'), 'to' => $to->format('Y-m-d H:i'),
            'total' => $rows->count(),
            'requests' => $rows->pluck('installment_request_id')->unique()->count(),
            'by_status' => $rows->countBy(fn ($r) => $label($r->status))->sortDesc()->all(),
            'by_staff' => $rows->groupBy(fn ($r) => $r->staff ?? 'غير معروف')
                ->map(fn ($g) => $g->countBy(fn ($r) => $label($r->status))->sortDesc()->all())->all(),
            // every status they changed, with the extension or by hand
            'status_changes' => $status,
            'rows' => $rows->take(200)->map(fn ($r) => [
                'request' => (int) $r->installment_request_id, 'customer' => $r->applicant_name ? trim($r->applicant_name) : null,
                'staff' => $r->staff, 'result' => $label($r->status), 'aman_ref' => $r->aman_ref,
                'note' => $r->message ? mb_substr((string) $r->message, 0, 160) : null,
                'at' => substr((string) $r->created_at, 0, 16),
            ])->values()->all(),
        ];
    }

    private static function staffIds(?string $staff): ?array
    {
        $staff = trim(ltrim(trim((string) $staff), '#'));
        if ($staff === '') {
            return null;
        }
        if (ctype_digit($staff)) {
            return [(int) $staff];
        }

        return \App\Models\Staff::where('name', 'like', '%'.$staff.'%')->orWhere('email', 'like', '%'.$staff.'%')->pluck('id')->all();
    }

    /**
     * Owner 2026-11-30: she counted «محمود اتحوّله 10» then «30» when he had got 25 - every time a
     * different hand-written SQL window, and the log calls a transfer just «updated». Here every
     * log row is labelled, and transfers are counted per receiver: different requests, the ones
     * moved away again (a mistake undone), and the ones he still holds.
     */
    /** Owner 2026-12-01: «مين عدّل في الخزنة» found one part of the showroom per guess - this reads all of it */
    private const SHOWROOM = [
        \App\Models\Letter::class => ['letters', 'الجوابات', 'جواب'],
        \App\Models\InventoryItem::class => ['inventory', 'المخزون', 'قطعة'],
        \App\Models\Inventory::class => ['inventory', 'المخزون', 'مخزون موديل'],
        \App\Models\TreasuryExpense::class => ['treasury', 'الخزنة (المصروفات)', 'صرف'],
        \App\Models\TreasuryExpenseItem::class => ['treasury', 'الخزنة (المصروفات)', 'بند صرف'],
    ];

    private const SHOWROOM_FIELDS = [
        'customer_name' => 'اسم العميل', 'phone' => 'التليفون', 'national_id' => 'الرقم القومي', 'address' => 'العنوان', 'cash' => 'الكاش',
        'limit' => 'الليمت', 'admin_fees' => 'المصاريف الإدارية', 'paid' => 'المدفوع', 'remaining' => 'المتبقي', 'chassis_number' => 'الشاسيه',
        'engine_number' => 'الماتور', 'color' => 'اللون', 'status' => 'الحالة', 'sold_at' => 'وقت البيع', 'sold_by' => 'البائع',
        'returned_at' => 'المرتجع', 'is_returned' => 'مرتجع', 'warehouse_id' => 'المعرض', 'inventory_id' => 'المخزون', 'letter_image' => 'صورة الجواب',
        'customer_id_image' => 'صورة البطاقة', 'total_amount' => 'الإجمالي', 'amount' => 'المبلغ', 'expense_item' => 'البند', 'expense_date' => 'التاريخ',
        'notes' => 'ملاحظات', 'note' => 'ملاحظة', 'staff_id' => 'الموظف',
    ];

    private static function showroomActions(array $args): array
    {
        $at = fn (?string $v, bool $end) => blank($v) ? null
            : (preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($v)) ? ($end ? Carbon::parse($v)->endOfDay() : Carbon::parse($v)->startOfDay()) : Carbon::parse($v));
        $from = $at($args['from'] ?? null, false) ?? now()->startOfDay();
        $to = $at($args['to'] ?? null, true) ?? now();
        $by = self::staffIds($args['by_staff'] ?? null);
        $section = in_array($args['section'] ?? 'all', ['letters', 'inventory', 'treasury', 'transfers'], true) ? $args['section'] : 'all';
        $types = array_keys(array_filter(self::SHOWROOM, fn ($t) => $section === 'all' || $t[0] === $section));
        $names = \App\Models\Staff::pluck('name', 'id');
        $name = fn ($id) => $id === null || $id === '' ? 'غير مسجل' : ($names[(int) $id] ?? '#'.$id);
        $event = ['created' => 'إضافة', 'updated' => 'تعديل', 'deleted' => 'حذف'];

        $rows = [];
        if ($types !== []) {
            $logs = DB::table('activity_log')->whereIn('subject_type', $types)->whereBetween('created_at', [$from, $to])
                ->when($by !== null, fn ($q) => $q->whereIn('causer_id', $by ?: [0]))
                ->orderBy('created_at')->orderBy('id')->limit(20000)
                ->get(['subject_type', 'subject_id', 'causer_id', 'event', 'properties', 'created_at']);
            // a cut list must say so: «ماحدش عدّل» from a window read halfway is a lie (Live 2026-12-04, system_actions)
            $cut = $logs->count() === 20000 ? 'Only the first 20000 log rows of this window were read: the counts are partial - ask for a shorter window, never say something did not happen.' : null;
            foreach ($logs as $log) {
                [, $label, $item] = self::SHOWROOM[$log->subject_type];
                $p = json_decode((string) $log->properties, true) ?: [];
                $new = (array) ($p['attributes'] ?? []);
                $old = (array) ($p['old'] ?? []);
                $changes = [];
                if ($log->event === 'updated') {
                    foreach ($new as $field => $value) {
                        if (in_array($field, ['updated_at', 'created_at'], true) || ($old[$field] ?? null) == $value) {
                            continue;
                        }
                        $show = fn ($v) => is_scalar($v) ? mb_substr((string) $v, 0, 60) : '…';
                        $changes[] = (self::SHOWROOM_FIELDS[$field] ?? $field).': '.$show($old[$field] ?? '').' ← '.$show($value);
                    }
                }
                $rows[] = ['القسم' => $label, 'العنصر' => $item.' #'.$log->subject_id, 'الحركة' => $event[$log->event] ?? (string) $log->event,
                    'الموظف' => $name($log->causer_id).(($p['via'] ?? null) === 'asfoora' ? ' بواسطة عصفورة' : ''), 'الوقت' => Carbon::parse($log->created_at)->format('Y-m-d h:i A'), 'اللي اتغير' => implode(' | ', array_slice($changes, 0, 8))];
            }
        }
        // a machine moved between showrooms is its own table, not in the log
        if (in_array($section, ['all', 'transfers'], true) && \Illuminate\Support\Facades\Schema::hasTable('inventory_transfers')) {
            $warehouses = DB::table('warehouses')->pluck('name', 'id');
            foreach (DB::table('inventory_transfers')->whereBetween('created_at', [$from, $to])
                ->when($by !== null, fn ($q) => $q->whereIn('staff_id', $by ?: [0]))->orderBy('created_at')->limit(1000)->get() as $t) {
                $rows[] = ['القسم' => 'نقل مكن بين المعارض', 'العنصر' => 'قطعة #'.$t->inventory_item_id, 'الحركة' => 'نقل',
                    'الموظف' => $name($t->staff_id), 'الوقت' => Carbon::parse($t->created_at)->format('Y-m-d h:i A'),
                    'اللي اتغير' => ($warehouses[$t->from_warehouse_id] ?? '#'.$t->from_warehouse_id).' ← '.($warehouses[$t->to_warehouse_id] ?? '#'.$t->to_warehouse_id)];
            }
            usort($rows, fn ($a, $b) => strcmp(Carbon::parse($a['الوقت'])->toDateTimeString(), Carbon::parse($b['الوقت'])->toDateTimeString()));
        }

        $per = [];
        foreach ($rows as $r) {
            $per[$r['الموظف']][$r['القسم']] = ($per[$r['الموظف']][$r['القسم']] ?? 0) + 1;
        }

        return [
            'window' => ['from' => $from->toDateTimeString(), 'to' => $to->toDateTimeString()],
            'total' => count($rows),
            'per_employee' => collect($per)->map(fn ($sections, $who) => ['الموظف' => $who, 'الإجمالي' => array_sum($sections), 'حسب القسم' => $sections])->values()->all(),
            'rows' => array_slice($rows, 0, 300),
            'note' => count($rows) > 300 ? 'Only the first 300 rows are listed; the counts cover all.' : null,
            'cut' => $cut ?? null,
        ];
    }

    private static function actions(array $args): array
    {
        $at = fn (?string $v, bool $end) => blank($v) ? null
            : (preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($v)) ? ($end ? Carbon::parse($v)->endOfDay() : Carbon::parse($v)->startOfDay()) : Carbon::parse($v));
        $from = $at($args['from'] ?? null, false) ?? now()->startOfDay();
        $to = $at($args['to'] ?? null, true) ?? now();
        $kind = $args['kind'] ?? 'all';
        $by = self::staffIds($args['by_staff'] ?? null);
        $toStaff = self::staffIds($args['to_staff'] ?? null);
        $fromStaff = self::staffIds($args['from_staff'] ?? null);

        // Live 2026-12-04: «حوّلتلهم 20 و20» from Nov 1 read only the window's first 5000 log rows (up to
        // Nov 19), so the transfers she had made an hour before «weren't recorded» and she took back the
        // truth. The kind and the employees are filtered in SQL now, and a cut list says so.
        $staffOf = fn (string $side) => "CAST(JSON_UNQUOTE(JSON_EXTRACT(properties, '$.{$side}.staff_id')) AS UNSIGNED)";
        $query = DB::table('activity_log')
            ->where('subject_type', InstallmentRequest::class)
            ->whereBetween('created_at', [$from, $to])
            ->when($by !== null, fn ($q) => $q->whereIn('causer_id', $by ?: [0]))
            ->when(! empty($args['ids']), fn ($q) => $q->whereIn('subject_id', array_map('intval', (array) $args['ids'])))
            ->when($kind === 'transfer' || $toStaff !== null || $fromStaff !== null, fn ($q) => $q->whereRaw("JSON_EXTRACT(properties, '$.attributes.staff_id') IS NOT NULL")
                ->whereRaw("JSON_EXTRACT(properties, '$.old.staff_id') IS NOT NULL"))
            ->when($toStaff !== null, fn ($q) => $q->whereIn(DB::raw($staffOf('attributes')), $toStaff ?: [0]))
            ->when($fromStaff !== null, fn ($q) => $q->whereIn(DB::raw($staffOf('old')), $fromStaff ?: [0]))
            ->when($kind === 'status', fn ($q) => $q->whereRaw("JSON_EXTRACT(properties, '$.attributes.status') IS NOT NULL"))
            ->when($kind === 'created', fn ($q) => $q->where('event', 'created'));
        $found = (clone $query)->count();
        $logs = $query->orderBy('created_at')->orderBy('id')
            ->limit(20000)
            ->get(['id', 'subject_id', 'causer_id', 'description', 'event', 'properties', 'created_at']);

        $names = \App\Models\Staff::pluck('name', 'id');
        $name = fn ($id) => $id === null || $id === '' ? 'غير مسجل' : ($names[(int) $id] ?? '#'.$id);
        $statusLabel = fn ($s) => DeliveryResource::STATUS_LABELS[$s] ?? (string) $s;

        $rows = [];
        $transfers = [];
        foreach ($logs as $log) {
            $p = json_decode((string) $log->properties, true) ?: [];
            $new = $p['attributes'] ?? [];
            $old = $p['old'] ?? [];
            $moved = array_key_exists('staff_id', $new) && array_key_exists('staff_id', $old) && (int) $new['staff_id'] !== (int) $old['staff_id'];
            $statusChanged = $log->event !== 'created' && array_key_exists('status', $new) && ($old['status'] ?? null) !== $new['status'];

            $details = [];
            if ($log->event === 'created' && isset($new['status'])) {
                $details[] = 'اتعمل بحالة '.$statusLabel($new['status']).(isset($new['staff_id']) ? ' على '.$name($new['staff_id']) : '');
            }
            if ($moved) {
                $details[] = 'تحويل من '.$name($old['staff_id']).' لـ '.$name($new['staff_id']);
                $transfers[] = ['log' => (int) $log->id, 'request' => (int) $log->subject_id, 'at' => (string) $log->created_at, 'by' => $log->causer_id, 'from' => (int) $old['staff_id'], 'to' => (int) $new['staff_id']];
            }
            if ($statusChanged) {
                $details[] = 'تغيير حالة من '.$statusLabel($old['status'] ?? '').' لـ '.$statusLabel($new['status']);
            }
            $fields = array_values(array_filter(array_map(fn ($f) => \App\Domain\Requests\CustomerEditLog::LABELS[$f] ?? null,
                array_diff(array_keys($new), ['staff_id', 'status', 'status_updated_at', 'status_updated_by', 'updated_at']))));
            $type = $log->event === 'created' ? 'إنشاء طلب'
                : ($moved ? 'تحويل' : ($statusChanged ? 'تغيير حالة' : ($log->causer_id === null && ! in_array($log->description, ['updated', 'created'], true) ? 'العميل عدّل' : 'تعديل')));
            if ($fields && $log->event !== 'created') {
                $details[] = 'عدّل: '.implode('، ', $fields);
            }
            if (! in_array($log->description, ['updated', 'created', 'deleted'], true)) {
                $details[] = mb_substr((string) $log->description, 0, 200);
            }

            $wanted = match ($kind) {
                'transfer' => $moved,
                'status' => $statusChanged,
                'created' => $log->event === 'created',
                'edit' => ! $moved && ! $statusChanged && $log->event !== 'created',
                default => true,
            };
            if ($moved && (($toStaff !== null && ! in_array((int) $new['staff_id'], $toStaff, true)) || ($fromStaff !== null && ! in_array((int) $old['staff_id'], $fromStaff, true)))) {
                $wanted = false;
            } elseif (! $moved && ($toStaff !== null || $fromStaff !== null)) {
                $wanted = false;
            }
            if (! $wanted) {
                continue;
            }

            $rows[] = [
                'رقم الطلب' => (int) $log->subject_id,
                'الوقت' => (string) $log->created_at,
                'الموظف' => $name($log->causer_id),
                'الحركة' => $type,
                'التفاصيل' => implode(' - ', $details) ?: $type,
                'عن طريق عصفورة' => ($p['via'] ?? null) === 'asfoora' ? 'أيوه' : '',
            ];
        }

        $transfers = array_values(array_filter($transfers, fn ($t) => ($toStaff === null || in_array($t['to'], $toStaff, true))
            && ($fromStaff === null || in_array($t['from'], $fromStaff, true))));

        // one click of «حوّل» = one batch: same doer, same receiver, same minute
        $batches = collect($transfers)->groupBy(fn ($t) => $t['by'].'|'.$t['to'].'|'.substr($t['at'], 0, 16))
            ->map(fn ($g) => [
                'الوقت' => substr($g->first()['at'], 0, 16),
                'اللي حوّل' => $name($g->first()['by']),
                'اتحوّلوا لـ' => $name($g->first()['to']),
                'من' => $g->groupBy('from')->map(fn ($x, $f) => $name($f).' '.$x->count())->implode('، '),
                'العدد' => $g->pluck('request')->unique()->count(),
                'الطلبات' => $g->pluck('request')->unique()->values()->all(),
            ])->values()->all();

        // per receiver: different requests, moved away again later in the window, still his now
        $all = DB::table('activity_log')->where('subject_type', InstallmentRequest::class)->whereBetween('created_at', [$from, $to])
            ->whereIn('subject_id', collect($transfers)->pluck('request')->unique()->all() ?: [0])
            ->whereRaw("json_extract(properties, '$.attributes.staff_id') is not null")
            ->orderBy('id')->get(['id', 'subject_id', 'properties']);
        $current = InstallmentRequest::withTrashed()->whereIn('id', collect($transfers)->pluck('request')->unique()->all() ?: [0])
            ->get(['id', 'staff_id', 'status'])->keyBy('id');
        $received = collect($transfers)->groupBy('to')->map(function ($g, $to) use ($all, $current, $name, $statusLabel) {
            $ids = $g->pluck('request')->unique()->values();
            $movedAway = $ids->filter(function ($id) use ($g, $all, $to) {
                $lastIn = $g->where('request', $id)->max('log');

                return $all->where('subject_id', $id)->contains(fn ($l) => (int) $l->id > $lastIn
                    && (int) (json_decode((string) $l->properties, true)['attributes']['staff_id'] ?? 0) !== (int) $to);
            })->values();
            $still = $ids->filter(fn ($id) => (int) ($current[$id]->staff_id ?? 0) === (int) $to)->values();

            return [
                'الموظف' => $name($to),
                'طلبات مختلفة اتحوّلتله' => $ids->count(),
                'اتنقلت منه تاني في نفس الفترة' => $movedAway->count(),
                'أرقام اللي اتنقلت منه تاني' => $movedAway->all(),
                'لسه معاه دلوقتي' => $still->count(),
                'حالة اللي معاه دلوقتي' => $still->groupBy(fn ($id) => $statusLabel($current[$id]->status))->map->count()->all(),
            ];
        })->values()->all();

        return [
            'from' => $from->format('Y-m-d H:i'),
            'to' => $to->format('Y-m-d H:i'),
            'cut' => $found > 20000 ? "Only the first 20000 of {$found} log rows were read: the counts are partial - ask for a shorter window, never say something did not happen." : null,
            'total_actions' => count($rows),
            'by_kind' => collect($rows)->countBy('الحركة')->all(),
            'transfer_batches' => $batches,
            'received_by_staff' => $received,
            'rows' => array_slice($rows, 0, self::LIST_LIMIT),
        ];
    }

    /** Owner 2026-11-26: «محمود» is hefny (mahmoud@...) - a number, a name or a login email all find him. */
    private static function staffFilter($query, string $staff): void
    {
        $staff = trim(ltrim(trim($staff), '#'));
        if (ctype_digit($staff)) {
            $query->where('r.staff_id', (int) $staff);

            return;
        }
        $query->where(fn ($w) => $w->where('s.name', 'like', '%'.$staff.'%')->orWhere('s.email', 'like', '%'.$staff.'%'));
    }
}
