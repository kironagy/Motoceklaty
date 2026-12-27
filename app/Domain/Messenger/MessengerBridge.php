<?php

namespace App\Domain\Messenger;

use App\Domain\Simulation\ConversationSimulator;
use App\Models\Customer;
use App\Models\Staff;
use App\Models\WhatsappBot;
use App\Models\WhatsappConversation;
use Illuminate\Support\Str;

/**
 * Facebook Messenger customers (MotoGate Social, mgsc) talk to the same
 * agent as WhatsApp: same instructions, tools, catalog and prices. The turn
 * runs through the simulator path (stored like a delivered reply, nothing
 * posted to the WhatsApp worker); mgsc posts the returned texts and photos
 * on Messenger itself.
 *
 * mgsc picks which WhatsApp bot answers Messenger (the owner switches it
 * daily). Each picked bot gets its own inactive "ماسنجر - <bot>" twin with
 * the same staff, so no worker ever picks these chats up, and a request
 * submitted from Messenger counts for that staff member (SubmissionService
 * takes the staff from the conversation's bot). A customer stays with the
 * bot he first talked to, like on WhatsApp.
 */
class MessengerBridge
{
    public const BOT_KEY = 'facebook-messenger';

    public function __construct(private readonly ConversationSimulator $simulator)
    {
    }

    /** WhatsApp bots that may answer Messenger (real, not archived, not a twin or a test bot). */
    public static function choosableBots()
    {
        return WhatsappBot::with('staff:id,name')
            ->whereNull('archived_at')
            ->where('is_active', true)
            ->where('whatsapp_phone_number_id', 'not like', self::BOT_KEY.'%')
            ->whereNotIn('whatsapp_phone_number_id', [ConversationSimulator::BOT_KEY, ConversationSimulator::CHECK_BOT_KEY])
            ->orderBy('name')
            ->get(['id', 'name', 'staff_id']);
    }

    public function bot(?int $forBotId = null): WhatsappBot
    {
        $source = $forBotId ? self::choosableBots()->firstWhere('id', $forBotId) : null;

        if (! $source) {
            $staff = Staff::firstOrCreate(
                ['email' => 'messenger@local.test'],
                ['name' => 'ماسنجر فيسبوك', 'password' => Str::random(32)]
            );

            return WhatsappBot::firstOrCreate(
                ['whatsapp_phone_number_id' => self::BOT_KEY],
                ['staff_id' => $staff->id, 'name' => 'ماسنجر فيسبوك', 'is_active' => false]
            );
        }

        $twin = WhatsappBot::firstOrCreate(
            ['whatsapp_phone_number_id' => self::BOT_KEY.'-'.$source->id],
            ['staff_id' => $source->staff_id, 'name' => 'ماسنجر - '.$source->name, 'is_active' => false]
        );

        // the bot's staff may have changed since the twin was made
        if ($twin->staff_id !== $source->staff_id) {
            $twin->update(['staff_id' => $source->staff_id]);
        }

        return $twin;
    }

    public function conversation(string $psid, ?string $name, ?int $forBotId = null): WhatsappConversation
    {
        $phone = 'fb-'.preg_replace('/\D/', '', $psid);

        $existing = WhatsappConversation::where('phone', $phone)
            ->whereIn('whatsapp_bot_id', WhatsappBot::where('whatsapp_phone_number_id', 'like', self::BOT_KEY.'%')->select('id'))
            ->oldest('id')
            ->first();

        if ($existing) {
            return $existing;
        }

        $bot = $this->bot($forBotId);

        $customer = Customer::firstOrCreate(
            ['whatsapp_bot_id' => $bot->id, 'jid' => $phone.'@messenger'],
            ['phone' => $phone, 'push_name' => $name]
        );

        return WhatsappConversation::create([
            'whatsapp_bot_id' => $bot->id, 'phone' => $phone, 'status' => 'open', 'customer_id' => $customer->id,
        ]);
    }

    /**
     * @return array{reply: string[], media: array<int, array{url: string, caption: string}>, handed_off: bool, error: ?string, bot: ?string}
     */
    public function turn(string $psid, ?string $name, string $text, bool $resume = false, ?int $forBotId = null): array
    {
        $conversation = $this->conversation($psid, $name, $forBotId);

        // staff in mgsc finished with him and gave him back to the bot
        if ($resume && $conversation->status === 'awaiting_agent') {
            $this->simulator->returnToBot($conversation);
        }

        $result = $this->simulator->send($conversation, $text);

        return [
            'reply' => array_values(array_filter(array_map('trim', $result['reply']))),
            'media' => array_values(array_filter(array_map(
                fn ($m) => ($m['type'] ?? 'image') === 'image' && ! empty($m['url'])
                    ? ['url' => (string) $m['url'], 'caption' => (string) ($m['caption'] ?? '')]
                    : null,
                $result['media']
            ))),
            'handed_off' => $result['handed_off'] || $conversation->fresh()->status === 'awaiting_agent',
            'error' => $result['error'],
            'bot' => WhatsappBot::whereKey($conversation->whatsapp_bot_id)->value('name'),
        ];
    }
}
