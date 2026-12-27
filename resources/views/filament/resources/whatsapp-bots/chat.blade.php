{{-- the chat viewer of the activity and leads tabs --}}
<div class="ba-card ba-chat" id="ba-chat">
    @if ($chat)
        <div class="ba-chat-head">
            <div>
                <h3>{{ $selected['name'] ?? ($selected['phone'] ?? 'محادثة #'.$chat) }}</h3>
                <p>
                    @if ($selected)
                        <span dir="ltr">{{ $selected['phone'] }}</span> · {{ $selected['messages'] }} رسالة في اليوم ده
                        @if ($selected['ai_calls'] ?? 0) · {{ $selected['ai_calls'] }} طلب AI ({{ $fmt($selected['tokens']) }} توكن) @endif
                    @else
                        المحادثة كاملة
                    @endif
                </p>
            </div>
            <button type="button" class="ba-x" wire:click="closeChat" title="قفل"><x-filament::icon icon="heroicon-m-x-mark" /></button>
        </div>

        <div class="ba-canvas" id="ba-canvas" x-data x-init="$el.scrollTop = $el.scrollHeight" x-on:bot-chat-opened.window="$nextTick(() => $el.scrollTop = $el.scrollHeight)">
            @php $lastDate = null; @endphp
            @forelse ($chatMessages as $m)
                @php
                    $kind = $m->direction === 'incoming' ? 'in' : ($m->sender_type === 'system' ? 'sys' : 'out');
                    $isStaff = $kind === 'out' && $m->sender_type !== 'bot';
                    $text = trim((string) ($m->text ?: $m->message));
                    $media = $activity->mediaFor($m);
                    $date = $m->created_at?->toDateString();
                @endphp
                @if ($date && $date !== $lastDate)
                    <div class="ba-divider">{{ $m->created_at->isToday() ? 'النهارده' : ($m->created_at->isYesterday() ? 'امبارح' : $m->created_at->copy()->locale('ar')->translatedFormat('j F Y')) }}</div>
                    @php $lastDate = $date; @endphp
                @endif
                <div class="ba-row {{ $kind }} {{ $isStaff ? 'staff' : '' }}" wire:key="msg-{{ $m->id }}">
                    <div class="ba-bubble">
                        @if ($kind === 'out')
                            <div class="ba-who">
                                @if ($isStaff)<x-filament::icon icon="heroicon-m-user" /> موظف @else<x-filament::icon icon="heroicon-m-sparkles" /> البوت @endif
                            </div>
                        @endif

                        @foreach ($media as $item)
                            <div class="ba-media">
                                @if ($item['type'] === 'image' || str_starts_with($item['mime'], 'image/'))
                                    <a href="{{ $item['url'] }}" target="_blank"><img src="{{ $item['url'] }}" loading="lazy" alt="صورة"></a>
                                @elseif ($item['type'] === 'video' || str_starts_with($item['mime'], 'video/'))
                                    <video src="{{ $item['url'] }}" controls preload="none"></video>
                                @elseif ($item['type'] === 'audio' || str_starts_with($item['mime'], 'audio/'))
                                    <audio src="{{ $item['url'] }}" controls preload="none"></audio>
                                @else
                                    <a class="ba-file" href="{{ $item['url'] }}" target="_blank"><x-filament::icon icon="heroicon-m-paper-clip" class="h-4 w-4" /> {{ $item['name'] ?? 'ملف' }}</a>
                                @endif
                            </div>
                        @endforeach

                        @if ($text !== '' && $text !== '[media]')
                            <div class="ba-text">{{ $text }}</div>
                        @elseif (empty($media) && ! $m->transcript)
                            <div style="color: var(--muted)">{{ $activity->preview($m) }}</div>
                        @endif

                        @if ($m->transcript)
                            <div class="ba-transcript">🎙️ {{ $m->transcript }}</div>
                        @endif

                        <div class="ba-time">
                            {{ $m->created_at?->format('h:i A') }}
                            @if ($kind === 'out')
                                @if (in_array($m->delivery_status, ['read', 'played'], true))
                                    <x-filament::icon icon="heroicon-m-check-badge" style="color:#3b82f6" />
                                @elseif (in_array($m->delivery_status, ['failed', 'error'], true))
                                    <x-filament::icon icon="heroicon-m-exclamation-circle" style="color:#e11d48" />
                                @else
                                    <x-filament::icon icon="heroicon-m-check" />
                                @endif
                            @endif
                        </div>
                    </div>
                </div>
            @empty
                <div class="ba-empty">مفيش رسايل في المحادثة دي</div>
            @endforelse
        </div>
    @else
        <div class="ba-empty">
            <span class="ba-empty-ico"><x-filament::icon icon="heroicon-o-chat-bubble-bottom-center-text" /></span>
            <div>اختار محادثة من القايمة<br><span style="font-weight:600;font-size:13px">وهتشوف الشات بين العميل والبوت زي ما هو بالظبط</span></div>
        </div>
    @endif
</div>
