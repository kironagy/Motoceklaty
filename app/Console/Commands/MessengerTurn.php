<?php

namespace App\Console\Commands;

use App\Domain\Messenger\MessengerBridge;
use Illuminate\Console\Command;

/**
 * Called by MotoGate Social (same server) for each Messenger turn:
 * JSON {psid, name, text, resume} on stdin, JSON result on stdout between
 * markers (anything else the app prints is ignored by the caller).
 */
class MessengerTurn extends Command
{
    protected $signature = 'messenger:turn {--bots : list the WhatsApp bots that may answer Messenger}';

    protected $description = 'Run one Facebook Messenger customer turn through the WhatsApp agent (JSON in/out).';

    public const START = '<<<MESSENGER_TURN';

    public const END = 'MESSENGER_TURN>>>';

    public function handle(MessengerBridge $bridge): int
    {
        if ($this->option('bots')) {
            $bots = MessengerBridge::choosableBots()->map(fn ($b) => ['id' => $b->id, 'name' => $b->name, 'staff' => $b->staff?->name])->values();
            $this->line(self::START.json_encode(['bots' => $bots], JSON_UNESCAPED_UNICODE).self::END);

            return self::SUCCESS;
        }

        $input = json_decode((string) stream_get_contents(STDIN), true);

        if (! is_array($input) || empty($input['psid']) || trim((string) ($input['text'] ?? '')) === '') {
            $this->line(self::START.json_encode(['error' => 'BAD_INPUT']).self::END);

            return self::FAILURE;
        }

        try {
            $result = $bridge->turn(
                (string) $input['psid'],
                isset($input['name']) ? (string) $input['name'] : null,
                (string) $input['text'],
                (bool) ($input['resume'] ?? false),
                isset($input['bot_id']) ? (int) $input['bot_id'] : null,
            );
        } catch (\Throwable $e) {
            report($e);
            $result = ['reply' => [], 'media' => [], 'handed_off' => false, 'error' => mb_substr($e->getMessage(), 0, 300)];
        }

        $this->line(self::START.json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES).self::END);

        return self::SUCCESS;
    }
}
