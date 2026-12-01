<?php

namespace App\Domain\Asfoora;

use App\Models\AsfooraChat;
use App\Models\AsfooraWatch;
use App\Models\Attendance;
use App\Models\Staff;

/**
 * Owner 2026-12-01: «عايز أي موظف يبصم تبعتلي تقولي فلان بصم» - she could only report on a schedule.
 * A live alert is a watch with no schedule (next_run_at stays empty, so the watcher never runs it): the
 * moment an employee clocks in or out, every owner who asked gets a push, and a WhatsApp message on the
 * chat he asked from (her own number's private chat or the group) or on his report numbers.
 */
class LiveAlerts
{
    public const ATTENDANCE = 'live_attendance';

    /** what this save adds, noted before it (the points hook saves the row again, which resets its originals) */
    private static ?\WeakMap $pending = null;

    /** Attendance::saving */
    public static function noteAttendance(Attendance $a): void
    {
        $events = [];
        if ($a->check_in_at && $a->isDirty('check_in_at') && ! $a->getOriginal('check_in_at')) {
            $events[] = 'in';
        }
        if ($a->check_out_at && $a->isDirty('check_out_at') && ! $a->getOriginal('check_out_at')) {
            $events[] = 'out';
        }
        self::$pending ??= new \WeakMap;
        if ($events !== []) {
            self::$pending[$a] = array_values(array_unique(array_merge(self::$pending[$a] ?? [], $events)));
        }
    }

    /** Attendance::saved */
    public static function attendance(Attendance $a): void
    {
        $events = self::$pending[$a] ?? [];
        if (self::$pending) {
            unset(self::$pending[$a]);
        }
        if ($events === []) {
            return;
        }
        $watches = AsfooraWatch::where('kind', self::ATTENDANCE)->where('is_active', true)->get()
            ->filter(fn (AsfooraWatch $w) => empty($w->filters['staff_ids']) || in_array((int) $a->staff_id, array_map('intval', $w->filters['staff_ids']), true));
        if ($watches->isEmpty()) {
            return;
        }
        $name = Staff::whereKey($a->staff_id)->value('name') ?? 'موظف';
        $time = fn ($t) => \App\Jobs\SendOwnerWhatsapp::twelveHour(\Carbon\Carbon::parse($t)->timezone('Africa/Cairo')->format('H:i'));
        $texts = [];
        foreach ($events as $event) {
            $texts[] = $event === 'in'
                ? "🟢 {$name} بصم حضور الساعة ".$time($a->check_in_at).((int) $a->late_minutes > 0 ? ' (متأخر '.(int) $a->late_minutes.' دقيقة)' : '')
                : "🔴 {$name} بصم انصراف الساعة ".$time($a->check_out_at);
        }
        $key = $a->id.':'.implode(',', $events);

        // after the response: his clock-in never waits for the messages
        dispatch(function () use ($watches, $texts, $key) {
            foreach ($watches as $watch) {
                foreach ($texts as $i => $text) {
                    self::send($watch, $text, $key.':'.$i);
                }
            }
        })->afterResponse();
    }

    private static function send(AsfooraWatch $watch, string $text, string $key): void
    {
        $staff = Staff::find($watch->staff_id);
        // once per clock-in, however often the save repeats
        if (! $staff || ! \Illuminate\Support\Facades\Cache::add('asfoora-live:'.$watch->id.':'.$key, 1, now()->addDay())) {
            return;
        }
        try {
            \App\Models\Notification::create(['user_id' => $staff->id, 'title' => 'بصمة 🐦', 'message' => $text, 'is_read' => false]);
            app(\App\Services\PushNotificationService::class)->sendToUser(userId: $staff->id, title: 'بصمة 🐦', body: $text, url: null, tag: 'attendance-'.$key);
        } catch (\Throwable $e) {
            report($e);
        }
        // the WhatsApp chat he asked from, else his report numbers
        $chat = AsfooraChat::find($watch->asfoora_chat_id);
        if ($chat?->whatsapp_jid && $chat->whatsapp_bot_id) {
            AsfooraWhatsapp::say((int) $chat->whatsapp_bot_id, $chat->whatsapp_jid, $text, 'asf_live_'.$watch->id.':'.$key);
        } elseif (filled($staff->notify_whatsapp)) {
            \App\Jobs\SendOwnerWhatsapp::to($staff, '🐦 '.$text, 'live:'.$watch->id.':'.$key);
        }
    }
}
