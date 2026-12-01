<?php

namespace App\Http\Controllers\Api;

use App\Domain\Conversations\IngestionService;
use App\Http\Controllers\Controller;
use App\Models\WhatsappBot;
use Illuminate\Http\Request;

class WhatsappBotController extends Controller
{
    public function incomingMessage(Request $request, IngestionService $ingestion)
    {
        if ($request->header('X-BOT-TOKEN') !== config('services.whatsapp.bot_token')) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        // Owner 2026-12-01: «عصفورة»'s own number never talks to customers - its private chats are not conversations
        if (\App\Domain\Asfoora\AsfooraWhatsapp::isAsfooraBot($request->input('bot_id'))) {
            // only the numbers listed on her bot are answered; anyone else gets nothing
            return response()->json(['ok' => true, 'asfoora' => \App\Domain\Asfoora\AsfooraWhatsapp::receivePrivate($request->all())]);
        }

        $result = $ingestion->ingest($request->all());

        if (! $result['ok'] && isset($result['errors'])) {
            return response()->json(['ok' => false, 'errors' => $result['errors']], 422);
        }

        return response()->json([
            'ok' => true,
            'duplicate' => $result['duplicate'] ?? false,
        ]);
    }

    /** Owner 2026-12-01: a group message that mentions «عصفورة» (or replies to her), from her number */
    public function asfooraMention(Request $request)
    {
        if ($request->header('X-BOT-TOKEN') !== config('services.whatsapp.bot_token')) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }
        $data = $request->validate([
            'bot_id' => ['required'], 'chat_jid' => ['required', 'string', 'max:100'], 'wa_message_id' => ['required', 'string', 'max:200'],
            'sender_phone' => ['nullable', 'string', 'max:40'], 'push_name' => ['nullable', 'string', 'max:200'],
            'text' => ['nullable', 'string', 'max:8000'], 'quoted' => ['nullable', 'array'], 'media' => ['nullable', 'array', 'max:15'],
        ]);

        return response()->json(['ok' => true, 'result' => \App\Domain\Asfoora\AsfooraWhatsapp::receive($data)]);
    }

    public function latestActiveBotId(Request $request)
    {
        if ($request->header('X-BOT-TOKEN') !== config('services.whatsapp.bot_token')) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $bot = WhatsappBot::where('is_active', true)->where('mode', '!=', \App\Domain\Asfoora\AsfooraWhatsapp::MODE)->latest('id')->first()
            ?? WhatsappBot::latest('id')->first();

        return response()->json([
            'ok' => (bool) $bot,
            'bot_id' => $bot?->id,
            // Node starts every active bot it has a linked session for, so a
            // restart doesn't pick an unlinked newer bot over the live one.
            'active_bot_ids' => WhatsappBot::where('is_active', true)->orderByDesc('id')->pluck('id')->all(),
        ]);
    }

    /**
     * Placeholder for the new agent runtime. T17 replaces this with the
     * real TurnProcessor-driven pipeline; this just keeps the return shape
     * the queue worker understands until then.
     */
    public function processQueuedWhatsappJob(object $job): array
    {
        return ['reply' => null, 'image' => null, 'images' => []];
    }
}
