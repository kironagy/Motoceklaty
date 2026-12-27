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
 * on Messenger itself. Each Messenger user is one conversation, keyed by
 * his page-scoped id, under its own inactive bot so no worker picks it up.
 */
class MessengerBridge
{
    public const BOT_KEY = 'facebook-messenger';

    public function __construct(private readonly ConversationSimulator $simulator)
    {
    }

    public function bot(): WhatsappBot
    {
        $staff = Staff::firstOrCreate(
            ['email' => 'messenger@local.test'],
            ['name' => 'ماسنجر فيسبوك', 'password' => Str::random(32)]
        );

        return WhatsappBot::firstOrCreate(
            ['whatsapp_phone_number_id' => self::BOT_KEY],
            ['staff_id' => $staff->id, 'name' => 'ماسنجر فيسبوك', 'is_active' => false]
        );
    }

    public function conversation(string $psid, ?string $name): WhatsappConversation
    {
        $bot = $this->bot();
        $phone = 'fb-'.preg_replace('/\D/', '', $psid);

        $customer = Customer::firstOrCreate(
            ['whatsapp_bot_id' => $bot->id, 'jid' => $phone.'@messenger'],
            ['phone' => $phone, 'push_name' => $name]
        );

        return WhatsappConversation::firstOrCreate(
            ['whatsapp_bot_id' => $bot->id, 'phone' => $phone],
            ['status' => 'open', 'customer_id' => $customer->id]
        );
    }

    /**
     * @return array{reply: string[], media: array<int, array{url: string, caption: string}>, handed_off: bool, error: ?string}
     */
    public function turn(string $psid, ?string $name, string $text, bool $resume = false): array
    {
        $conversation = $this->conversation($psid, $name);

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
        ];
    }
}
