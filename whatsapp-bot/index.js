const makeWASocket = require('@whiskeysockets/baileys').default;
const {
    useMultiFileAuthState,
    DisconnectReason,
    fetchLatestBaileysVersion,
    fetchLatestWaWebVersion,
    downloadMediaMessage,
    generateMessageIDV2,
    Browsers,
    proto,
} = require('@whiskeysockets/baileys');

const pino = require('pino');
const asfooraMention = require('./asfoora-mention');
const axios = require('axios');
const express = require('express');
const QRCode = require('qrcode');
const fs = require('fs');
const path = require('path');
const { fetchUntilAnswered } = require('./auto-start');
const { createSpool } = require('./spool');
const { createSentRegistry } = require('./sent-registry');
const { createHumanPacing, createAttention, cairoHour } = require('./human-pacing');
const { createContactBook } = require('./contact-book');
const { buildProxy, createProxyStore } = require('./proxy-store');
const https = require('https');

require('dotenv').config();

const app = express();
app.use(express.json({ limit: '200mb' }));

const sessions = {};
const latestQr = {};
const statuses = {};
const starting = {};
const handledMessages = new Set();
const chatQueues = {};

/*
 * Laravel processes replies async (a queue worker, seconds later), so by
 * the time it tells us "quote this one" via /send-message it can't hand us
 * back the original Baileys message object - it only ever saw the id. Kept
 * here in memory (same process the message arrived on) so /send-message
 * can look it up and pass it straight to sock.sendMessage's `quoted` option.
 */
const recentRawMessages = new Map();

/*
 * Ids of messages this process sent itself. Baileys echoes every own send
 * back through messages.upsert as fromMe - the same shape as staff typing
 * on the phone (DEC-17) - and the echo can reach Laravel before the
 * /send-message caller has recorded the id, so Laravel stored bot photos
 * as "[staff] [media]" and then hit a duplicate-key error. The id is
 * generated before the send, so the echo is always recognisable.
 */
const botSentIds = new Set();

const PORT = process.env.PORT || 3080;
const LARAVEL_TIMEOUT = Number(process.env.LARAVEL_TIMEOUT || 30000);
const LOG_LEVEL = process.env.LOG_LEVEL || 'debug';

/*
 * Anti-ban pacing. WhatsApp restricted the number for bursts of replies:
 * twenty customers writing at once got twenty replies in the same second,
 * each after exactly one second of "typing". Every send on a number now
 * waits its turn behind a randomised gap and a per-minute cap, and the
 * typing time follows the length of the reply.
 */
// Owner 2026-11-10: 20 a minute let a number send 300-600 an hour and WhatsApp unlinked it.
// Owner 2026-11-13: still 5+ a minute - ONE message per number, then a random 1-2 minutes before
// the next one.
// Owner 2026-11-18: that held a number to ~40 messages an hour (a reply is 3-4 bubbles), so 8-25
// customers an hour and 5-20 minute waits, and bot 93 was banned anyway (by late re-answers, not
// speed). Now a person's rhythm: the bubbles of one reply to the SAME customer a few seconds apart,
// and a longer random gap when the number moves on to ANOTHER customer. The floors below are hard:
// an env value can only make a number slower, never faster. Laravel's hourly/daily customer caps
// (config/agent.php delivery.*) still apply.
const HARD_SAME_CHAT_MIN_MS = 3000;
const HARD_SAME_CHAT_MAX_MS = 10000;
const HARD_SWITCH_MIN_MS = 20000;
const HARD_SWITCH_MAX_MS = 30000;
const SAME_CHAT_MIN_MS = Math.max(HARD_SAME_CHAT_MIN_MS, Number(process.env.SEND_SAME_CHAT_MIN_MS) || 0);
const SAME_CHAT_MAX_MS = Math.max(HARD_SAME_CHAT_MAX_MS, SAME_CHAT_MIN_MS, Number(process.env.SEND_SAME_CHAT_MAX_MS) || 0);
// default 30-45 s between customers (owner 2026-11-18: 40-60 s left ~90 new customers an hour waiting
// 3 hours on bot 93; "faster, but not enough to get banned"), env can only slow it
const SWITCH_MIN_MS = Math.max(HARD_SWITCH_MIN_MS, Number(process.env.SEND_SWITCH_MIN_MS) || 30000);
const SWITCH_MAX_MS = Math.max(HARD_SWITCH_MAX_MS, SWITCH_MIN_MS, Number(process.env.SEND_SWITCH_MAX_MS) || 45000);
// a bubble of the same reply counts as "same chat" only this soon after the last send there
const SAME_CHAT_WINDOW_MS = 5 * 60000;
const SEND_MAX_PER_MINUTE = 6;
/*
 * Owner 2026-10-04: the wait belongs before the "seen", not after it. A
 * message is NOT marked read when it lands - Laravel starts on it at once,
 * and the read receipt goes out only when the reply is ready to send
 * (flushReads), followed by a short "typing". The customer sees seen ->
 * typing -> reply in a few seconds instead of seen, then half a minute of
 * nothing. A turn that never gets a reply (handoff, a closing "تمام") is
 * marked read after READ_FALLBACK_MS.
 * Owner 2026-11-18: that fallback was 2 minutes, and with replies 5-20 minutes late customers saw
 * "seen" and then nothing. Now it is 6 hours: a message is seen when its reply goes out.
 */
const READ_FALLBACK_MS = Math.max(6 * 3600000, Number(process.env.READ_FALLBACK_MS) || 0);

/** botId|jid -> { keys: [], timer } - customer messages not marked read yet. */
const pendingReads = new Map();

function readKeys(botId, jids) {
    return [...new Set(jids.filter(Boolean).flatMap(jid => [`${botId}|${jid}`, `${botId}|${String(jid).split('@')[0].split(':')[0]}`]))];
}

function queueRead(sock, botId, jids, key, chars = 0) {
    const keys = readKeys(botId, jids);
    const entry = keys.map(k => pendingReads.get(k)).find(Boolean) || { keys: [], timer: null, mapKeys: [], firstAt: Date.now(), chars: 0, held: false };

    entry.keys.push(key);
    entry.chars += chars;
    entry.mapKeys = [...new Set([...entry.mapKeys, ...keys])];
    keys.forEach(k => pendingReads.set(k, entry));

    clearTimeout(entry.timer);
    entry.timer = setTimeout(() => flushReads(sock, botId, jids), READ_FALLBACK_MS);
}

/** Marks the customer's waiting messages read; the waiting entry when there were any, else false. */
async function flushReads(sock, botId, jids) {
    const entry = readKeys(botId, jids).map(k => pendingReads.get(k)).find(Boolean);

    if (!entry) return false;

    clearTimeout(entry.timer);
    entry.mapKeys.forEach(k => pendingReads.delete(k));

    try {
        await sock.readMessages(entry.keys);
    } catch {}

    return entry;
}

/*
 * Human pacing (see human-pacing.js). A reply is: wait like a person who is not staring at this
 * chat (humanWait) -> take this number's attention (one chat at a time) -> seen -> read -> type ->
 * send. Only the first bubble of a turn has unread customer messages, so only it waits.
 */
const pacing = createHumanPacing();
// Owner 2026-11-15: each number's own proxy (proxy-store.js); botId -> { agent, dispatcher, label }
const proxyStore = createProxyStore({ dir: process.env.PROXY_DIR || path.join(__dirname, 'proxies') });
const proxies = {};

/**
 * The WhatsApp Web version the bots announce. 2026-12-01 WhatsApp started refusing the version
 * Baileys lists in its repository (every bot closed with 405 Connection Failure), so the live
 * version is read from web.whatsapp.com first; the Baileys list is only the fallback.
 */
let waVersionCache = null;
async function waWebVersion() {
    if (waVersionCache && Date.now() - waVersionCache.at < 30 * 60 * 1000) return waVersionCache.version;
    for (const lookup of [fetchLatestWaWebVersion, fetchLatestBaileysVersion]) {
        try {
            const { version, isLatest } = await lookup();
            if (isLatest && Array.isArray(version)) {
                waVersionCache = { version, at: Date.now() };
                return version;
            }
        } catch (error) {
            console.error('WhatsApp version lookup failed:', error?.message || error);
        }
    }
    return waVersionCache?.version || (await fetchLatestBaileysVersion()).version;
}

function loadProxy(botId) {
    try {
        proxies[botId] = buildProxy(proxyStore.get(botId));
    } catch (error) {
        console.error(`🌐 bot ${botId} proxy ignored:`, error?.message || error);
        proxies[botId] = null;
    }

    return proxies[botId];
}

/** The address WhatsApp sees for this proxy (null without one); throws when it does not work. */
function publicIpThrough(proxy, timeoutMs = 15000) {
    return new Promise((resolve, reject) => {
        const req = https.get('https://api.ipify.org', { agent: proxy?.agent, timeout: timeoutMs }, res => {
            let body = '';
            res.on('data', c => (body += c));
            res.on('end', () => (res.statusCode === 200 ? resolve(body.trim()) : reject(new Error(`ipify ${res.statusCode}`))));
        });
        req.on('timeout', () => req.destroy(new Error('proxy timed out')));
        req.on('error', reject);
    });
}
const contactBook = createContactBook({ file: process.env.CONTACT_BOOK_FILE || path.join(__dirname, 'sent-items', 'saved-contacts.json') });

/*
 * Owner 2026-11-15 (Baileys rc14): WhatsApp tells a number when it may not message new chats
 * (reachout timelock) and how much of its new-chat quota is used (message capping). Kept per bot
 * and shown on /status, so Laravel holds the number's turns instead of sending into a restriction.
 */
const restrictions = {};

function restrictionOf(botId) {
    const r = restrictions[botId] || {};
    const lockedUntil = r.timelock?.isActive ? new Date(r.timelock.timeEnforcementEnds || Date.now() + 60000).getTime() : 0;
    const locked = lockedUntil > Date.now();
    const capped = String(r.capping?.capping_status || '') === 'CAPPED'
        && (!r.capping?.cycle_end_timestamp || Number(r.capping.cycle_end_timestamp) * 1000 > Date.now());

    // Owner 2026-11-15: how hard WhatsApp is leaning on this number, worst first. Laravel slows the
    // number down on a warning and stops it on a lock or a reached cap, until "until".
    const cycleEnd = r.capping?.cycle_end_timestamp ? Number(r.capping.cycle_end_timestamp) * 1000 : 0;
    const capStatus = cycleEnd && cycleEnd < Date.now() ? 'NONE' : String(r.capping?.capping_status || 'NONE');
    const level = locked ? 'timelock'
        : capped ? 'capped'
        : capStatus === 'SECOND_WARNING' ? 'second_warning'
        : capStatus === 'FIRST_WARNING' ? 'first_warning'
        : null;
    const until = locked ? new Date(lockedUntil).toISOString() : (level && cycleEnd ? new Date(cycleEnd).toISOString() : null);

    return {
        limit_level: level,
        limit_until: until,
        restricted: locked || capped,
        reachout_timelock: locked ? { until: new Date(lockedUntil).toISOString(), type: r.timelock.enforcementType || null } : null,
        new_chat_cap: r.capping ? {
            status: r.capping.capping_status || null,
            used: r.capping.used_quota ?? null,
            total: r.capping.total_quota ?? null,
            cycle_end: r.capping.cycle_end_timestamp ? new Date(Number(r.capping.cycle_end_timestamp) * 1000).toISOString() : null,
        } : null,
    };
}
const attention = createAttention();
/** botId|jid -> when we last sent there; botId -> jid of the chat this number is in. */
const lastSentAt = new Map();
const openChat = {};

function noteSent(botId, jid) {
    lastSentAt.set(`${botId}|${jid}`, Date.now());

    if (lastSentAt.size > 5000) {
        lastSentAt.delete(lastSentAt.keys().next().value);
    }
}

/** Before the chat is opened: the customer's message stays unread for a human amount of time. */
async function humanWait(botId, jid, replyText = null) {
    const entry = readKeys(botId, [jid]).map(k => pendingReads.get(k)).find(Boolean);

    if (!entry || entry.held) return;

    entry.held = true;

    const delay = pacing.replyDelayMs({
        waitedMs: Date.now() - entry.firstAt,
        hot: Date.now() - (lastSentAt.get(`${botId}|${jid}`) || 0) < Number(process.env.HUMAN_HOT_CHAT_MS || 120000),
        cairoHour: cairoHour(),
        // Owner 2026-11-15: the wait follows the reply's length (20-90 s from the customer's message).
        replyChars: replyText === null ? null : cleanReplyText(replyText).length,
    });

    if (delay > 0) {
        console.log(`⏳ human pacing: bot ${botId} opens ${jid} in ${Math.round(delay / 1000)}s`);
        await sleep(delay);
    }
}

/** Runs one reply with this number's attention: no typing in two chats at once. */
function withAttention(botId, jid, job) {
    return attention.run(botId, async () => {
        if (openChat[botId] && openChat[botId] !== jid) {
            await sleep(pacing.switchChatMs());
        }

        await waitForTurn(botId, jid);

        openChat[botId] = jid;

        try {
            return await job();
        } finally {
            noteSent(botId, jid);
        }
    });
}

/** Right before the first thing we send: seen, read what he wrote, then typing/send. */
async function seenBeforeReply(sock, botId, jid) {
    const entry = await flushReads(sock, botId, [jid]);

    if (entry) {
        await sleep(pacing.readingMs(entry.chars));
    }
}

const sendLimiters = {};
/** botId -> reconnects in a row since the last open connection. */
const reconnectAttempts = {};
const reconnectTimers = {};
const lastSocket = {};

async function fetchLatestActiveBotId() {
    try {
        const webhookUrl = process.env.LARAVEL_WEBHOOK_URL || '';
        const baseUrl = webhookUrl.replace(/\/whatsapp\/incoming-message\/?$/, '');

        if (!baseUrl) return { latest: null, active: [] };

        const response = await axios.get(`${baseUrl}/whatsapp/latest-active-bot`, {
            headers: { 'X-BOT-TOKEN': process.env.BOT_TOKEN },
            timeout: LARAVEL_TIMEOUT,
        });

        return {
            latest: response.data?.bot_id ? String(response.data.bot_id) : null,
            active: (response.data?.active_bot_ids || []).map(String),
        };
    } catch (error) {
        console.error('fetch latest active bot id error:', error?.message || error);
        return null; // unknown, not "no bots": the caller asks again
    }
}

/*
 * A restart used to start only the newest active bot - bot 86, never
 * linked, sat on a QR while the linked bot 85 stayed down and customers got
 * no replies. A bot counts as linked when its saved creds carry `me`.
 */
function isLinkedSession(botId) {
    try {
        const creds = JSON.parse(fs.readFileSync(path.join(__dirname, 'sessions', botId, 'creds.json'), 'utf8'));
        return Boolean(creds?.me?.id);
    } catch {
        return false;
    }
}

function sleep(ms) {
    return new Promise(resolve => setTimeout(resolve, ms));
}

function randomBetween(min, max) {
    return min + Math.random() * Math.max(0, max - min);
}

/** The gap before the next send on this number: short within one reply, longer to another customer. */
function nextGapFor(limiter, jid) {
    if (limiter.nextGap != null && limiter.nextGapJid === jid) return limiter.nextGap;

    const sameChat = jid && limiter.lastJid === jid && Date.now() - limiter.lastAt < SAME_CHAT_WINDOW_MS;
    limiter.nextGap = sameChat ? randomBetween(SAME_CHAT_MIN_MS, SAME_CHAT_MAX_MS) : randomBetween(SWITCH_MIN_MS, SWITCH_MAX_MS);
    limiter.nextGapJid = jid;

    return limiter.nextGap;
}

async function waitForSendSlot(limiter, jid) {
    // drawn once per gap, so waitForTurn (before seen/typing) and this agree on it
    const gap = nextGapFor(limiter, jid);
    const sinceLast = Date.now() - limiter.lastAt;

    if (sinceLast < gap) {
        await sleep(gap - sinceLast);
    }

    for (;;) {
        const windowStart = Date.now() - 60000;
        limiter.sentAt = limiter.sentAt.filter(t => t > windowStart);

        if (limiter.sentAt.length < SEND_MAX_PER_MINUTE) return;

        await sleep(limiter.sentAt[0] - windowStart + 50);
    }
}

/**
 * Runs `send` once this number's pacing allows it. Sends on one number
 * go out one at a time, whichever chat they are for.
 */
function throttleSend(botId, send, jid = null) {
    const limiter = sendLimiters[botId] ||= { chain: Promise.resolve(), sentAt: [], lastAt: 0, lastJid: null };

    const run = limiter.chain.then(async () => {
        await waitForSendSlot(limiter, jid);

        try {
            return await send();
        } finally {
            limiter.lastAt = Date.now();
            limiter.lastJid = jid;
            limiter.sentAt.push(limiter.lastAt);
            limiter.nextGap = null;
            limiter.nextGapJid = null;
        }
    });

    limiter.chain = run.catch(() => {});

    return run;
}

/**
 * Before seen/typing: wait until this number may send again, keeping a few seconds for the typing.
 * Otherwise the customer saw "typing..." and then nothing for up to two minutes.
 */
async function waitForTurn(botId, jid = null) {
    const limiter = sendLimiters[botId];

    if (!limiter || !limiter.lastAt) return;

    const wait = limiter.lastAt + nextGapFor(limiter, jid) - Date.now() - 8000;

    if (wait > 0) {
        console.log(`⏳ anti-ban: bot ${botId} next send in ${Math.round((wait + 8000) / 1000)}s`);
        await sleep(wait);
    }
}

/**
 * True once the HTTP caller has hung up. Laravel retries a send it gave
 * up on, so a queued send whose caller left must not go out as well.
 */
function callerGone(res) {
    let gone = false;

    res.on('close', () => {
        if (!res.writableFinished) gone = true;
    });

    return () => gone;
}

const LOCK_FILE = path.join(__dirname, 'whatsapp-bot.lock');

function isPidAlive(pid) {
    try {
        process.kill(pid, 0);
        return true;
    } catch {
        return false;
    }
}

function acquireSingleInstanceLock() {
    if (fs.existsSync(LOCK_FILE)) {
        const existingPid = parseInt(fs.readFileSync(LOCK_FILE, 'utf8').trim(), 10);

        if (existingPid && isPidAlive(existingPid)) {
            console.error(`Another whatsapp-bot instance is already running (pid ${existingPid}). Exiting.`);
            process.exit(1);
        }
    }

    fs.writeFileSync(LOCK_FILE, String(process.pid));

    const releaseLock = () => {
        try {
            if (fs.existsSync(LOCK_FILE) && fs.readFileSync(LOCK_FILE, 'utf8').trim() === String(process.pid)) {
                fs.unlinkSync(LOCK_FILE);
            }
        } catch {}
    };

    process.on('exit', releaseLock);
    process.on('SIGINT', () => { releaseLock(); process.exit(0); });
    process.on('SIGTERM', () => { releaseLock(); process.exit(0); });
}

acquireSingleInstanceLock();

function checkToken(req, res, next) {
    const token = req.headers['x-bot-token'];

    if (token !== process.env.BOT_TOKEN) {
        return res.status(401).json({ error: 'Unauthorized' });
    }

    next();
}

function normalizeBotId(botId) {
    return String(botId || '').replace(/[^a-zA-Z0-9_-]/g, '');
}

/**
 * الشات بتاع بعض العملاء بيستخدم @lid (معرّف داخلي من واتساب للخصوصية)
 * بدل رقم الموبايل الحقيقي في remoteJid. بنحاول نلاقي الرقم الحقيقي
 * (@s.whatsapp.net) من msg.key.remoteJidAlt أو من جدول lid-mapping بتاع
 * Baileys نفسه، عشان يظهر صح في الداشبورد - من غير ما نغيّر الـ JID اللي
 * بنرد بيه على العميل (ده لازم يفضل زي ما هو).
 */
async function resolveCustomerJid(sock, originalFrom, msg) {
    try {
        const alt = msg?.key?.remoteJidAlt;

        if (alt && (alt.endsWith('@s.whatsapp.net') || alt.endsWith('@c.us'))) {
            return alt;
        }

        if (originalFrom && originalFrom.endsWith('@lid') && sock?.signalRepository?.lidMapping) {
            const pn = await sock.signalRepository.lidMapping.getPNForLID(originalFrom);

            if (pn) return pn;
        }

        // Owner 2026-12-01: El Hawi wrote to «عصفورة» privately as a lid with no number - the groups
        // the number is in list each member's phone, so a group colleague is still known
        if (originalFrom && originalFrom.endsWith('@lid')) {
            const pn = await pnFromGroups(sock, msg?.botId ?? sockBotId(sock), originalFrom);

            if (pn) return pn;
        }
    } catch (error) {
        console.error('resolveCustomerJid error:', error?.message || error);
    }

    return null;
}

const pnFromGroups = asfooraMention.pnFromGroups;

function sockBotId(sock) {
    return Object.keys(sessions).find(id => sessions[id] === sock) || 'unknown';
}

function getMessageText(msg) {
    return (
        msg.message?.conversation ||
        msg.message?.extendedTextMessage?.text ||
        msg.message?.imageMessage?.caption ||
        msg.message?.videoMessage?.caption ||
        msg.message?.documentMessage?.caption ||
        ''
    ).trim();
}

function getMediaInfo(msg) {
    if (msg.message?.imageMessage) {
        return {
            type: 'image',
            mime: msg.message.imageMessage.mimetype || 'image/jpeg',
            fileName: msg.message.imageMessage.fileName || null,
        };
    }

    if (msg.message?.videoMessage) {
        return {
            type: 'video',
            mime: msg.message.videoMessage.mimetype || 'video/mp4',
            fileName: msg.message.videoMessage.fileName || null,
        };
    }

    if (msg.message?.documentMessage) {
        return {
            type: 'document',
            mime: msg.message.documentMessage.mimetype || 'application/octet-stream',
            fileName: msg.message.documentMessage.fileName || null,
        };
    }

    if (msg.message?.audioMessage) {
        return {
            type: 'audio',
            mime: msg.message.audioMessage.mimetype || 'audio/ogg; codecs=opus',
            fileName: null,
            ptt: Boolean(msg.message.audioMessage.ptt),
        };
    }

    if (msg.message?.stickerMessage) {
        return {
            type: 'sticker',
            mime: msg.message.stickerMessage.mimetype || 'image/webp',
            fileName: null,
        };
    }

    return null;
}

/**
 * Message "type" for the v2 ingestion payload (plan T04 §1). Distinct from
 * getMediaInfo()'s media_type: a location message has no media at all.
 */
function getMessageType(msg) {
    if (msg.message?.conversation || msg.message?.extendedTextMessage) return 'text';
    if (msg.message?.imageMessage) return 'image';
    if (msg.message?.videoMessage) return 'video';
    if (msg.message?.documentMessage) return 'document';
    if (msg.message?.audioMessage) return 'audio';
    if (msg.message?.stickerMessage) return 'sticker';
    if (msg.message?.locationMessage) return 'location';

    return 'unknown';
}

function getLocationInfo(msg) {
    const loc = msg.message?.locationMessage;

    if (!loc) return null;

    return {
        latitude: loc.degreesLatitude ?? null,
        longitude: loc.degreesLongitude ?? null,
        name: loc.name || null,
        address: loc.address || null,
    };
}

/**
 * Quoted message reference for the v2 payload: the wa_message_id convention
 * is "<botId>_<stanzaId>", matching how we build our own ids on ingestion.
 */
function getQuotedInfo(msg, botId) {
    const contextInfo = msg.message?.extendedTextMessage?.contextInfo
        || msg.message?.imageMessage?.contextInfo
        || msg.message?.videoMessage?.contextInfo
        || msg.message?.documentMessage?.contextInfo
        || msg.message?.audioMessage?.contextInfo;

    const stanzaId = contextInfo?.stanzaId;

    if (!stanzaId) return null;

    const quotedMessage = contextInfo.quotedMessage || {};
    const type = quotedMessage.conversation || quotedMessage.extendedTextMessage
        ? 'text'
        : quotedMessage.imageMessage ? 'image'
        : quotedMessage.videoMessage ? 'video'
        : quotedMessage.documentMessage ? 'document'
        : quotedMessage.audioMessage ? 'audio'
        : 'unknown';

    return {
        wa_message_id: `${botId}_${stanzaId}`,
        type,
        text: (quotedMessage.conversation || quotedMessage.extendedTextMessage?.text || '').trim() || null,
    };
}

async function extractMediaBase64(msg, botId = null) {
    const mediaInfo = getMediaInfo(msg);

    if (!mediaInfo) return null;

    try {
        const buffer = await downloadMediaMessage(
            msg,
            'buffer',
            // incoming media downloads through the number's http proxy too
            proxies[botId]?.dispatcher ? { options: { dispatcher: proxies[botId].dispatcher } } : {},
            { logger: pino({ level: 'silent' }) }
        );

        if (!buffer?.length) return null;

        return {
            media_type: mediaInfo.type,
            mime: mediaInfo.mime,
            filename: mediaInfo.fileName,
            base64: buffer.toString('base64'),
            size: buffer.length,
        };
    } catch (error) {
        console.error('download media error:', error?.message || error);
        return null;
    }
}

// Typing in bursts (human-pacing.js typingPlan). No 'paused' after the last burst: the message
// itself ends the typing indicator, and the send may still wait in the pacing queue.
async function showTyping(sock, jid, text, pressure = 0) {
    try {
        for (const burst of pacing.typingPlan(text, { pressure })) {
            await sock.sendPresenceUpdate('composing', jid);
            await sleep(burst.composeMs);

            if (burst.pauseMs) {
                await sock.sendPresenceUpdate('paused', jid);
                await sleep(burst.pauseMs);
            }
        }
    } catch {}
}

function cleanReplyText(text) {
    return String(text || '')
        .replace(/Analyzing image/giu, 'دقيقة يا فندم، جاري مراجعة البيانات')
        .trim();
}

/**
 * Returns the sent Baileys message (so callers can read its WhatsApp id
 * and cache it for later quoting), or null on failure.
 */
async function sendTextSafely(sock, jid, text, quotedMsg = null, isCancelled = () => false, pressure = 0) {
    try {
        const cleanText = cleanReplyText(text);

        if (!cleanText) return null;

        console.log(`📨 Sending WhatsApp reply to ${jid}: ${cleanText}`);

        await showTyping(sock, jid, cleanText, pressure);

        if (isCancelled()) return null;

        try {
            const sent = await sock.sendMessage(
                jid,
                { text: cleanText },
                quotedMsg ? { quoted: quotedMsg, isCancelled } : { isCancelled }
            );

            console.log(`✅ WhatsApp reply sent with quote to ${jid}`);
            return sent;
        } catch (quoteError) {
            console.error('⚠️ send with quote failed, retry without quote:', quoteError?.message || quoteError);

            if (isCancelled()) throw quoteError;

            const sent = await sock.sendMessage(jid, { text: cleanText }, { isCancelled });

            console.log(`✅ WhatsApp reply sent without quote to ${jid}`);
            return sent;
        }
    } catch (error) {
        console.error('❌ sendTextSafely failed:', error?.message || error);
        return null;
    }
}

async function sendImageSafely(sock, jid, image, caption = '', quotedMsg = null) {
    try {
        const sent = await sock.sendMessage(
            jid,
            {
                image: { url: image },
                caption: caption || '',
            },
            quotedMsg ? { quoted: quotedMsg } : {}
        );

        return sent;
    } catch (error) {
        console.error('sendImageSafely:', error?.message || error);
        return null;
    }
}

function enqueueChat(chatKey, job) {
    if (!chatQueues[chatKey]) {
        chatQueues[chatKey] = Promise.resolve();
    }

    chatQueues[chatKey] = chatQueues[chatKey]
        .then(job)
        .catch(error => {
            console.error(`queue error for ${chatKey}:`, error?.message || error);
        });

    return chatQueues[chatKey];
}

const LARAVEL_RETRY_ATTEMPTS = Number(process.env.LARAVEL_RETRY_ATTEMPTS || 3);
const LARAVEL_RETRY_BASE_MS = Number(process.env.LARAVEL_RETRY_BASE_MS || 1000);

/*
 * Owner 2026-11-10: a history recovery posted thousands of messages at once, filled every
 * php-fpm worker (8) and took the whole site down; the 504s then came back as retries.
 * At most LARAVEL_MAX_CONCURRENT posts are in flight, the rest wait their turn here.
 */
const LARAVEL_MAX_CONCURRENT = Math.max(1, Number(process.env.LARAVEL_MAX_CONCURRENT || 3));
let laravelInFlight = 0;
const laravelWaiting = [];

async function withLaravelSlot(fn) {
    if (laravelInFlight >= LARAVEL_MAX_CONCURRENT) {
        await new Promise(resolve => laravelWaiting.push(resolve));
    }

    laravelInFlight++;

    try {
        return await fn();
    } finally {
        laravelInFlight--;
        const next = laravelWaiting.shift();
        if (next) next();
    }
}

async function postToLaravel(payload) {
    return withLaravelSlot(() => postToLaravelNow(payload));
}

async function postToLaravelNow(payload) {
    return axios.post(
        process.env.LARAVEL_WEBHOOK_URL,
        payload,
        {
            headers: {
                'X-BOT-TOKEN': process.env.BOT_TOKEN,
                'Content-Type': 'application/json',
                Accept: 'application/json',
            },
            timeout: LARAVEL_TIMEOUT,
            maxBodyLength: Infinity,
            maxContentLength: Infinity,
        }
    );
}

/**
 * Laravel's response is only ever {ok, duplicate} now - it never carries a
 * reply (T04: replies come only through /send-message and
 * /send-media-items). A network error or 5xx here is retried with
 * exponential backoff so a message isn't silently lost.
 */
async function postToLaravelWithRetry(payload) {
    let lastError = null;

    for (let attempt = 1; attempt <= LARAVEL_RETRY_ATTEMPTS; attempt++) {
        try {
            return await postToLaravel(payload);
        } catch (error) {
            lastError = error;
            const status = error?.response?.status;
            const isRetryable = !status || status >= 500;

            if (!isRetryable || attempt === LARAVEL_RETRY_ATTEMPTS) {
                break;
            }

            await sleep(LARAVEL_RETRY_BASE_MS * (2 ** (attempt - 1)));
        }
    }

    throw lastError;
}

// ERR-003: reply items already sent, by Laravel's client_id (sent-registry.js)
const sentRegistry = createSentRegistry({ file: process.env.SENT_REGISTRY_FILE || path.join(__dirname, 'sent-items', 'sent-items.json') });

// WA-002: a message Laravel could not take is kept on disk and replayed (spool.js)
const spool = createSpool({
    dir: process.env.SPOOL_DIR || path.join(__dirname, 'spool'),
    post: postToLaravel,
    maxFiles: Number(process.env.SPOOL_MAX_FILES || 500),
});

setInterval(() => {
    if (spool.files().length) spool.replay();
}, 60000).unref();

function messageTimestampSeconds(msg) {
    const ts = msg?.messageTimestamp;
    const n = ts && typeof ts === 'object' && typeof ts.toNumber === 'function' ? ts.toNumber() : Number(ts);

    return Number.isFinite(n) && n > 0 ? n : Math.floor(Date.now() / 1000);
}

/*
 * Owner 2026-11-09: numbers logged out by WhatsApp (96, 99, 101, 104) were down for hours to days;
 * what customers wrote meanwhile never reached Laravel - after the new QR it only sits on the
 * phone. On (re)link WhatsApp sends recent history (messaging-history.set): the last
 * HISTORY_RECOVER_HOURS of it goes to Laravel marked `recovered`, which stores it with its real time
 * (only when newer than anything it already has) and lets the waiting-customers sweep answer it.
 */
const HISTORY_RECOVER_HOURS = Number(process.env.HISTORY_RECOVER_HOURS || 72);
// set by POST /sessions/:botId/recover-history: a wider window for one bot (unix seconds). Kept on
// disk: the history WhatsApp sends on a new link (QR) may come after a restart.
const RECOVER_SINCE_FILE = path.join(__dirname, 'sessions', 'recover-since.json');
const historyRecoverSince = (() => {
    try { return JSON.parse(fs.readFileSync(RECOVER_SINCE_FILE, 'utf8')) || {}; } catch { return {}; }
})();
function saveRecoverSince() {
    try { fs.writeFileSync(RECOVER_SINCE_FILE, JSON.stringify(historyRecoverSince), { mode: 0o600 }); } catch (error) {
        console.error('recover-since save error:', error?.message || error);
    }
}

function recoverHistory(sock, botId, messages, syncType) {
    try {
        const cutoff = Math.min(
            Math.floor(Date.now() / 1000) - HISTORY_RECOVER_HOURS * 3600,
            historyRecoverSince[botId] || Infinity,
        );
        const recent = (messages || [])
            .filter(m => m?.message && m.key?.remoteJid && !m.key.remoteJid.endsWith('@g.us') && m.key.remoteJid !== 'status@broadcast')
            .filter(m => messageTimestampSeconds(m) >= cutoff)
            .sort((a, b) => messageTimestampSeconds(a) - messageTimestampSeconds(b));

        console.log(`🕘 Bot ${botId}: history batch (sync ${syncType}) - ${(messages || []).length} message(s), ${recent.length} in window`);

        if (!recent.length) return;

        console.log(`🕘 Bot ${botId}: recovering ${recent.length} history message(s) since ${new Date(cutoff * 1000).toISOString()} (sync ${syncType})`);

        for (const msg of recent) {
            enqueueChat(`${botId}_${msg.key.remoteJid}`, () => handleIncomingMessage(sock, botId, msg, { recovered: true }));
        }
    } catch (error) {
        console.error(`history recovery error ${botId}:`, error?.message || error);
    }
}

/** she saw it: 👀 on his message, read, and «typing…» until her answer goes out */
function asfooraOnIt(sock, botId, msg) {
    const jid = msg.key.remoteJid;
    (sock.sendInstant || sock.sendMessage)(jid, { react: { text: '👀', key: msg.key } }).catch(() => {});
    sock.readMessages([msg.key]).catch(() => {});
    startTyping(sock, botId, jid);
}

/** «typing…» in a chat until a message is sent there (or 3 minutes): WhatsApp drops it after ~10 s, so it is renewed */
const typingTimers = new Map();

function startTyping(sock, botId, jid) {
    const key = `${botId}|${jid}`;
    stopTyping(botId, jid);
    const until = Date.now() + 3 * 60 * 1000;
    const tick = () => {
        if (Date.now() > until || sessions[botId] !== sock) return stopTyping(botId, jid);
        sock.sendPresenceUpdate('composing', jid).catch(() => {});
    };
    tick();
    typingTimers.set(key, setInterval(tick, 8000));
}

function stopTyping(botId, jid) {
    const key = `${botId}|${jid}`;
    const timer = typingTimers.get(key);

    if (!timer) return;
    clearInterval(timer);
    typingTimers.delete(key);
    sessions[botId]?.sendPresenceUpdate('paused', jid).catch(() => {});
}

/**
 * Owner 2026-12-01: a group message that mentions this number or replies to it goes to Laravel,
 * which answers only when the number is «عصفورة»'s and the sender is an owner.
 */
async function forwardAsfooraMention(sock, botId, msg) {
    try {
        const hit = asfooraMention.mentionFor(msg, sock?.user);

        if (!hit) return;

        const messageId = `${botId}_${msg.key.id}`;

        if (handledMessages.has(messageId)) return;
        handledMessages.add(messageId);
        // her answer quotes it
        recentRawMessages.set(messageId, msg);

        const url = String(process.env.LARAVEL_WEBHOOK_URL || '').replace(/incoming-message\/?$/, 'asfoora-mention');
        const payload = {
            bot_id: botId,
            chat_jid: msg.key.remoteJid,
            wa_message_id: messageId,
            sender_phone: await asfooraMention.senderPhone(sock, msg),
            push_name: msg.pushName || null,
            text: getMessageText(msg) || null,
            quoted: hit.quoted,
            // Owner 2026-12-01: a photo (or PDF) for a request, or a voice note she listens to
            media: await extractMediaBase64(msg, botId).then(m => (m ? [m] : [])).catch(() => []),
        };

        console.log(`🐦 group mention ${msg.key.remoteJid} from ${payload.sender_phone || '?'}: ${payload.text || ''}`);
        const response = await axios.post(url, payload, {
            headers: { 'X-BOT-TOKEN': process.env.BOT_TOKEN, 'Content-Type': 'application/json', Accept: 'application/json' },
            timeout: 30000,
            maxBodyLength: Infinity,
            maxContentLength: Infinity,
        });

        // Owner 2026-12-01: «مش بيبان عندي أي حاجة» - she marks his message 👀 and types until her answer goes out
        if (response?.data?.result === 'asked') {
            asfooraOnIt(sock, botId, msg);
        }
    } catch (error) {
        console.error('asfoora mention error:', error?.response?.data || error?.message || error);
    }
}

async function handleIncomingMessage(sock, botId, msg, { recovered = false } = {}) {
    const originalFrom = msg.key.remoteJid;

    if (originalFrom && originalFrom.endsWith('@g.us')) {
        if (!recovered) await forwardAsfooraMention(sock, botId, msg);

        return;
    }

    if (!originalFrom || originalFrom === 'status@broadcast') {
        return;
    }

    const isFromMe = Boolean(msg.key.fromMe);

    if (isFromMe && botSentIds.has(msg.key.id)) return;
    const cleanText = getMessageText(msg);
    // an old history photo may no longer download - the text still counts
    const media = await extractMediaBase64(msg, botId).catch(() => null);
    const type = getMessageType(msg);
    const location = getLocationInfo(msg);

    if (!cleanText && !media && !location) return;

    const messageId = `${botId}_${msg.key.id}`;

    if (handledMessages.has(messageId)) return;

    handledMessages.add(messageId);

    if (handledMessages.size > 5000) {
        handledMessages.clear();
    }

    console.log(`📩 ${isFromMe ? '[fromMe] ' : ''}${originalFrom}: ${cleanText || `[${type}]`}`);

    recentRawMessages.set(messageId, msg);

    if (recentRawMessages.size > 2000) {
        recentRawMessages.clear();
    }

    try {
        const customerJid = isFromMe ? null : await resolveCustomerJid(sock, originalFrom, msg);

        // seen waits for the reply (see pendingReads)
        if (!isFromMe && !recovered) {
            queueRead(sock, botId, [originalFrom, customerJid], msg.key, getMessageText(msg).length);
        }

        if (!isFromMe) {
            contactBook.noteName(botId, [originalFrom, customerJid], msg.pushName);
            // Owner 2026-11-18: saved in the phone's contacts as soon as he writes, before any reply.
            if (!recovered) contactBook.ensureSaved(sock, botId, originalFrom, customerJid).catch(() => {});
        }

        const payload = {
            bot_id: botId,
            wa_message_id: messageId,
            chat_jid: originalFrom,
            customer_jid: customerJid,
            push_name: msg.pushName || null,
            timestamp: messageTimestampSeconds(msg),
            type,
            text: cleanText || null,
            media: media ? [media] : [],
            location,
            quoted: getQuotedInfo(msg, botId),
            // DEC-17: staff replying from the phone itself, not the bot.
            direction: isFromMe ? 'outgoing' : 'incoming',
            recovered,
        };

        console.log(`📤 Sending to Laravel (${type}):`, cleanText || `[${type}]`);

        let response;

        try {
            response = await postToLaravelWithRetry(payload);
        } catch (error) {
            // unreachable or 5xx after the retries: keep it on disk (WA-002)
            if (spool.retryable(error)) spool.add(payload);

            throw error;
        }

        console.log('📥 Laravel Response:', JSON.stringify(response.data));

        // Owner 2026-12-01: an owner writing to «عصفورة»'s own number privately
        if (response?.data?.asfoora === 'asked') asfooraOnIt(sock, botId, msg);

        // Laravel is back: send what waited
        if (spool.files().length) spool.replay();
    } catch (error) {
        console.error('Laravel Error:', error?.response?.data || error?.message || error);
    }
}

function archiveLoggedOutSession(botId) {
    const dir = path.join(__dirname, 'sessions', String(botId));

    if (!fs.existsSync(dir)) return;

    const stamp = new Date().toISOString().replace(/[:.]/g, '-');
    const target = path.join(__dirname, 'sessions', `${botId}.loggedout-${stamp}`);

    try {
        fs.renameSync(dir, target);
        console.warn(`Session ${botId} was logged out - credentials moved to ${target}. Start the session again to get a new QR.`);
    } catch (error) {
        console.error(`Could not archive logged-out session ${botId}:`, error?.message || error);
    }
}

async function startSession(botId) {
    botId = normalizeBotId(botId);

    if (!botId) {
        throw new Error('bot_id required');
    }

    if (starting[botId] || sessions[botId]) {
        return;
    }

    starting[botId] = true;
    statuses[botId] = 'starting';
    clearTimeout(reconnectTimers[botId]);

    const { state, saveCreds } = await useMultiFileAuthState(`./sessions/${botId}`);
    const version = await waWebVersion();
    const proxy = loadProxy(botId);

    if (proxy) console.log(`🌐 bot ${botId} connects through ${proxy.label}`);

    // never two sockets on one number: whatever the last one was, it is closed before the next opens
    if (lastSocket[botId]) {
        try { lastSocket[botId].end(undefined); } catch (_) {}
    }

    const sock = makeWASocket({
        version,
        auth: state,
        logger: pino({ level: LOG_LEVEL }),
        printQRInTerminal: false,
        // An ordinary desktop Chrome fingerprint; a custom OS name marks the
        // device as unofficial. Only read when a QR is scanned, so already
        // linked sessions are unaffected until they re-link.
        browser: Browsers.macOS('Chrome'),
        syncFullHistory: false,
        // Baileys drops EVERY history notification unless this says yes (its default follows
        // syncFullHistory): the relink history of 11-09 and on-demand recoveries never arrived.
        // recoverHistory keeps only the recent window, so accepting them costs little.
        shouldSyncHistoryMessage: () => true,
        markOnlineOnConnect: false,
        // Owner 2026-11-15: the number's own proxy - the socket and media uploads go through it
        ...(proxy ? { agent: proxy.agent, fetchAgent: proxy.agent } : {}),
    });

    const rawSendMessage = sock.sendMessage.bind(sock);
    // Owner 2026-12-01: «عصفورة»'s number talks to the owners only - no customer pacing on it
    sock.sendInstant = (jid, content, options = {}) => {
        const messageId = options.messageId || generateMessageIDV2(sock.user?.id);
        botSentIds.add(messageId);

        return rawSendMessage(jid, content, { ...options, messageId });
    };
    sock.sendMessage = (jid, content, options = {}) => {
        const { isCancelled, ...sendOptions } = options;

        return throttleSend(botId, () => {
            if (isCancelled?.()) {
                throw new Error('send cancelled: caller stopped waiting');
            }

            const messageId = sendOptions.messageId || generateMessageIDV2(sock.user?.id);

            botSentIds.add(messageId);

            if (botSentIds.size > 5000) {
                botSentIds.delete(botSentIds.values().next().value);
            }

            return rawSendMessage(jid, content, { ...sendOptions, messageId });
        }, jid);
    };

    sessions[botId] = sock;
    lastSocket[botId] = sock;

    sock.ev.on('creds.update', saveCreds);

    sock.ev.on('connection.update', async update => {
        const { connection, lastDisconnect, qr } = update;

        if (update.reachoutTimeLock) {
            (restrictions[botId] ||= {}).timelock = update.reachoutTimeLock;
            if (update.reachoutTimeLock.isActive) {
                console.warn(`🚫 bot ${botId} reachout timelock`, update.reachoutTimeLock);
            }
        }

        if (qr) {
            latestQr[botId] = await QRCode.toDataURL(qr);
            statuses[botId] = 'qr';
        }

        if (connection === 'open') {
            latestQr[botId] = null;
            statuses[botId] = 'connected';
            starting[botId] = false;
            reconnectAttempts[botId] = 0;

            console.log(`✅ Bot ${botId} connected`);

            // where this number stands with WhatsApp right after connecting (rc14)
            sock.fetchAccountReachoutTimelock?.().catch(() => {});
            sock.fetchNewChatMessageCap?.().then(info => {
                const cap = info?.xwa2_message_capping_info || info;
                if (cap && typeof cap === 'object') (restrictions[botId] ||= {}).capping = cap;
            }).catch(() => {});
        }

        if (connection === 'close') {
            // Server 2026-12-02: a socket that was already replaced (proxy change, a start that raced a
            // reconnect) must not touch the live one. Its late close used to delete the new socket from
            // sessions[] and schedule another start - two sockets on one number, and WhatsApp logs the
            // number out with «Stream Errored (conflict)» (bot 96 five times in a week).
            if (sessions[botId] && sessions[botId] !== sock) {
                console.warn(`bot ${botId}: an old connection closed (${lastDisconnect?.error?.message || 'closed'}) - the live one stays`);
                return;
            }

            starting[botId] = false;

            const statusCode = lastDisconnect?.error?.output?.statusCode;
            const attempt = reconnectAttempts[botId] || 0;
            // Back off, and stop when WhatsApp said no (403) or nobody scans the QR - see reconnectPlan.
            const plan = pacing.reconnectPlan({
                statusCode,
                message: lastDisconnect?.error?.message || '',
                attempt,
                linked: isLinkedSession(botId),
            });
            const shouldReconnect = plan.reconnect;

            console.error('WhatsApp connection closed', {
                botId,
                statusCode,
                shouldReconnect,
                attempt,
                retryInMs: plan.delayMs,
                error: lastDisconnect?.error?.message || lastDisconnect?.error || null,
            });

            delete sessions[botId];

            statuses[botId] = plan.status;
            reconnectAttempts[botId] = shouldReconnect ? attempt + 1 : 0;

            if (!shouldReconnect) {
                latestQr[botId] = null;
            }

            // Logged out = these credentials are dead. Kept as they were,
            // every restart reused them, was logged out again and never
            // showed a QR - the only visible way out was deleting the bot,
            // which cascades to every customer and application. Move them
            // aside (never deleted) so the next start asks for a new QR.
            if (plan.archive) {
                archiveLoggedOutSession(botId);
            }

            if (shouldReconnect) {
                clearTimeout(reconnectTimers[botId]);
                reconnectTimers[botId] = setTimeout(() => {
                    startSession(botId).catch(error => {
                        console.error(`restart session error ${botId}:`, error?.message || error);
                    });
                }, plan.delayMs);
            }
        }
    });

    sock.ev.on('message-capping.update', info => {
        (restrictions[botId] ||= {}).capping = info;
        console.warn(`📉 bot ${botId} new-chat message cap`, info);
    });

    sock.ev.on('messaging-history.set', ({ messages, syncType }) => recoverHistory(sock, botId, messages, syncType));

    sock.ev.on('messages.upsert', async ({ messages, type }) => {
        try {
            if (!['notify', 'append'].includes(type)) return;

            for (const msg of messages) {
                if (!msg?.message) continue;
const chatKey = `${botId}_${msg.key.remoteJid || 'unknown'}`;

enqueueChat(
    chatKey,
    () => handleIncomingMessage(sock, botId, msg)
);
            }
        } catch (error) {
            console.error('messages.upsert error:', error?.message || error);
        }
    });
}

/*
 * Owner 2026-11-10: bot 93 was logged out 11-03..11-09; ~3500 customer messages of that week reached
 * only the phone. This asks the phone for its history again (full history sync on demand - no new
 * QR) and lets recoverHistory pass everything since `since` to Laravel as recovered messages.
 */
app.post('/sessions/:botId/recover-history', checkToken, async (req, res) => {
    const botId = normalizeBotId(req.params.botId);
    const sock = sessions[botId];
    const since = Number(req.body.since);

    if (!sock || statuses[botId] !== 'connected') return res.status(409).json({ ok: false, error: 'session not connected' });
    if (!Number.isFinite(since) || since <= 0) return res.status(422).json({ ok: false, error: 'since (unix seconds) required' });

    historyRecoverSince[botId] = since;
    saveRecoverSince();
    const days = Math.min(30, Math.ceil((Date.now() / 1000 - since) / 86400) + 1);

    try {
        const requestId = await sock.sendPeerDataOperationMessage({
            peerDataOperationRequestType: proto.Message.PeerDataOperationRequestType.FULL_HISTORY_SYNC_ON_DEMAND,
            fullHistorySyncOnDemandRequest: {
                requestMetadata: { requestId: `recover-${botId}-${Date.now()}` },
                historySyncConfig: { fullSyncDaysLimit: days, recentSyncDaysLimit: days, fullSyncSizeMbLimit: 512, storageQuotaMb: 2048 },
            },
        });
        console.log(`🕘 Bot ${botId}: full history sync requested (${days} days, since ${new Date(since * 1000).toISOString()})`);

        return res.json({ ok: true, request: requestId || null, days });
    } catch (error) {
        return res.status(500).json({ ok: false, error: error?.message || 'history request failed' });
    }
});

// One chat's history before a message we know (WhatsApp on-demand history; arrives as messaging-history.set).
app.post('/sessions/:botId/fetch-chat-history', checkToken, async (req, res) => {
    const botId = normalizeBotId(req.params.botId);
    const sock = sessions[botId];
    const { jid, id, fromMe = false, timestamp, count = 50, since } = req.body || {};

    if (!sock || statuses[botId] !== 'connected') return res.status(409).json({ ok: false, error: 'session not connected' });
    if (!jid || !id || !timestamp) return res.status(422).json({ ok: false, error: 'jid, id, timestamp required' });
    if (Number(since) > 0) { historyRecoverSince[botId] = Math.min(historyRecoverSince[botId] || Infinity, Number(since)); saveRecoverSince(); }

    try {
        const ms = Number(timestamp) < 1e12 ? Number(timestamp) * 1000 : Number(timestamp);
        const requestId = await sock.fetchMessageHistory(Math.min(Number(count) || 50, 200), { remoteJid: jid, id, fromMe: !!fromMe }, ms);

        return res.json({ ok: true, request: requestId || null });
    } catch (error) {
        return res.status(500).json({ ok: false, error: error?.message || 'fetch failed' });
    }
});

/*
 * Owner 2026-11-15: set (or with an empty proxy_url remove) a number's proxy from the bots page.
 * The proxy is tried first; a live session reconnects through it.
 */
app.post('/sessions/:botId/proxy', checkToken, async (req, res) => {
    const botId = normalizeBotId(req.params.botId);
    const raw = String(req.body?.proxy_url || '').trim();

    try {
        const proxy = raw ? buildProxy(raw) : null;
        const ip = proxy ? await publicIpThrough(proxy) : null;

        proxyStore.set(botId, raw);
        loadProxy(botId);

        const reconnecting = Boolean(sessions[botId]);
        if (reconnecting) {
            sessions[botId].end(new Error('proxy changed'));
        }

        return res.json({ ok: true, bot_id: botId, proxy: proxies[botId]?.label || null, public_ip: ip, reconnecting });
    } catch (error) {
        return res.status(422).json({ ok: false, bot_id: botId, error: error?.message || 'proxy failed' });
    }
});

app.get('/sessions/:botId/proxy-test', checkToken, async (req, res) => {
    const botId = normalizeBotId(req.params.botId);

    try {
        const proxy = proxies[botId] ?? loadProxy(botId);

        return res.json({ ok: true, bot_id: botId, proxy: proxy?.label || null, public_ip: await publicIpThrough(proxy) });
    } catch (error) {
        return res.status(422).json({ ok: false, bot_id: botId, error: error?.message || 'proxy failed' });
    }
});

app.post('/sessions/start', checkToken, async (req, res) => {
    try {
        const botId = normalizeBotId(req.body.bot_id);

        // Owner 2026-11-15: Laravel sends the bot's proxy with every start
        if (req.body && Object.prototype.hasOwnProperty.call(req.body, 'proxy_url')) {
            proxyStore.set(botId, req.body.proxy_url);
        }

        await startSession(botId);

        res.json({
            success: true,
            bot_id: botId,
            status: statuses[botId] || 'starting',
            qr: latestQr[botId] || null,
        });
    } catch (error) {
        res.status(500).json({
            error: error.message || 'start failed',
        });
    }
});

app.get('/status', checkToken, (req, res) => {
    res.json({
        ok: true,
        sessions: Object.keys(statuses).map(botId => ({
            bot_id: botId,
            status: statuses[botId],
            has_qr: !!latestQr[botId],
            connected: statuses[botId] === 'connected',
            // the number linked now ("2010...:4@s.whatsapp.net" -> digits): Laravel warms up a new one
            phone: String(sessions[botId]?.user?.id || '').split(/[:@]/)[0] || null,
            proxy: proxies[botId]?.label || null,
            ...restrictionOf(botId),
        })),
    });
});

app.get('/sessions/:botId/qr', checkToken, (req, res) => {
    const botId = normalizeBotId(req.params.botId);

    res.json({
        bot_id: botId,
        status: statuses[botId] || 'not_started',
        qr: latestQr[botId] || null,
    });
});

app.get('/sessions/:botId/status', checkToken, (req, res) => {
    const botId = normalizeBotId(req.params.botId);

    res.json({
        bot_id: botId,
        status: statuses[botId] || 'not_started',
        has_qr: !!latestQr[botId],
        connected: statuses[botId] === 'connected',
    });
});

app.post('/sessions/:botId/logout', checkToken, async (req, res) => {
    const botId = normalizeBotId(req.params.botId);

    try {
        const sock = sessions[botId];
        if (sock) {
            try {
                await sock.logout();
            } catch (e) {
                try { sock.end(); } catch (_) {}
            }
        }

        clearTimeout(reconnectTimers[botId]);
        reconnectAttempts[botId] = 0;
        delete sessions[botId];
        delete latestQr[botId];
        statuses[botId] = 'logged_out';
        delete starting[botId];

        const sessionPath = path.join(__dirname, 'sessions', botId);
        if (fs.existsSync(sessionPath)) {
            fs.rmSync(sessionPath, { recursive: true, force: true });
        }

        return res.json({ ok: true, message: `Bot ${botId} logged out and session cleared` });
    } catch (error) {
        console.error(`Logout error for bot ${botId}:`, error?.message || error);
        return res.status(500).json({ ok: false, error: error?.message || 'Logout failed' });
    }
});



app.post('/chats/archive', checkToken, async (req, res) => {
    try {
        const botId = normalizeBotId(req.body.bot_id);
        const jid = req.body.jid;
        const archive = req.body.archive !== false;

        if (!botId || !jid) {
            return res.status(422).json({ ok: false, error: 'bot_id, jid required' });
        }

        const sock = sessions[botId];

        if (!sock) {
            return res.status(404).json({ ok: false, error: 'session not found', bot_id: botId });
        }

        await sock.chatModify({ archive, lastMessages: [] }, jid);

        return res.json({ ok: true, bot_id: botId, jid, archived: archive });
    } catch (error) {
        console.error('ARCHIVE CHAT ENDPOINT ERROR:', error?.message || error);

        return res.status(500).json({ ok: false, error: error?.message || 'archive failed' });
    }
});

app.post('/send-message', checkToken, async (req, res) => {
    try {
        const botId = normalizeBotId(req.body.bot_id);
        const jid = req.body.jid;
        const text = req.body.message || req.body.text;

        if (!botId || !jid || !text) {
            return res.status(422).json({
                ok: false,
                error: 'bot_id, jid, message required',
            });
        }

        const sock = sessions[botId];

        if (!sock) {
            return res.status(404).json({
                ok: false,
                error: 'session not found',
                bot_id: botId,
            });
        }

        // Owner 2026-11-15: WhatsApp put this number on a reachout timelock - sending now only adds strikes.
        if (restrictionOf(botId).reachout_timelock) {
            return res.status(429).json({ ok: false, error: 'reachout_timelock', bot_id: botId, ...restrictionOf(botId) });
        }

        const quotedMsg = req.body.quoted_message
            ? recentRawMessages.get(req.body.quoted_message) || null
            : null;

        // ERR-003: the same reply item (client_id) is never sent twice
        const isCancelled = callerGone(res);

        const outcome = await sentRegistry.once(req.body.client_id, async () => {
            if (req.body.instant === true && sock.sendInstant) {
                stopTyping(botId, jid);
                const cleanText = cleanReplyText(text);
                let sent = null;

                try {
                    sent = await sock.sendInstant(jid, { text: cleanText }, quotedMsg ? { quoted: quotedMsg } : {});
                } catch (quoteError) {
                    sent = await sock.sendInstant(jid, { text: cleanText }).catch(() => null);
                }
                const waMessageId = sent?.key?.id ? `${botId}_${sent.key.id}` : null;

                if (sent && waMessageId) recentRawMessages.set(waMessageId, sent);

                return { status: 200, body: { ok: Boolean(sent), bot_id: botId, jid, wa_message_id: waMessageId } };
            }

            await humanWait(botId, jid, text);

            return withAttention(botId, jid, async () => {
                if (isCancelled()) {
                    return { status: 200, body: { ok: false, bot_id: botId, jid, wa_message_id: null } };
                }

                await contactBook.ensureSaved(sock, botId, jid);
                await seenBeforeReply(sock, botId, jid);

                stopTyping(botId, jid);
                const sent = await sendTextSafely(sock, jid, text, quotedMsg, isCancelled, attention.pressure(botId));
                const waMessageId = sent?.key?.id ? `${botId}_${sent.key.id}` : null;

                if (sent && waMessageId) {
                    recentRawMessages.set(waMessageId, sent);
                }

                return { status: 200, body: { ok: Boolean(sent), bot_id: botId, jid, wa_message_id: waMessageId } };
            });
        });

        return res.status(outcome.status).json(outcome.body);
    } catch (error) {
        console.error('SEND MESSAGE ENDPOINT ERROR:', error?.message || error);

        return res.status(500).json({
            ok: false,
            error: error?.message || 'send failed',
        });
    }
});
app.post('/send-media-items', checkToken, async (req, res) => {
    try {
        const botId = normalizeBotId(req.body.bot_id);
        const jid = req.body.jid;
        const mediaItems = Array.isArray(req.body.media_items) ? req.body.media_items : [];

        if (!botId || !jid || !mediaItems.length) {
            return res.status(422).json({ ok: false, error: 'bot_id, jid, media_items required' });
        }

        const sock = sessions[botId];

        if (!sock) {
            return res.status(404).json({ ok: false, error: 'session not found', bot_id: botId });
        }

        if (restrictionOf(botId).reachout_timelock) {
            return res.status(429).json({ ok: false, error: 'reachout_timelock', bot_id: botId, ...restrictionOf(botId) });
        }

        const isCancelled = callerGone(res);

        // ERR-003: the same reply item (client_id) is never sent twice
        const outcome = await sentRegistry.once(req.body.client_id, async () => {
        await humanWait(botId, jid, String(mediaItems[0]?.caption || ''));

        return withAttention(botId, jid, async () => {
        const results = [];

        await contactBook.ensureSaved(sock, botId, jid);
        await seenBeforeReply(sock, botId, jid);

        for (const item of mediaItems) {
            const url = item.url || item.media_url || item.image || item.path;
            const type = String(item.type || item.media_type || 'image').toLowerCase();
            const mime = String(item.mime || item.media_mime || '').toLowerCase();
            const caption = item.caption || '';
            const filename = item.filename || item.media_filename || 'file';

            if (!url) {
                results.push({ ok: false, error: 'missing url', item });
                continue;
            }

            let payload;

            if (type === 'audio' || mime.startsWith('audio/')) {
                payload = { audio: { url }, mimetype: mime || 'audio/ogg; codecs=opus', ptt: true };
            } else if (type === 'video' || mime.startsWith('video/')) {
                payload = { video: { url }, caption };
            } else if (type === 'document' || type === 'file' || mime.includes('pdf') || mime.startsWith('application/')) {
                payload = {
                    document: { url },
                    mimetype: mime || 'application/octet-stream',
                    fileName: filename,
                    caption,
                };
            } else {
                payload = { image: { url }, caption };
            }

            try {
                const sent = await sock.sendMessage(jid, payload, { isCancelled });
                const waMessageId = sent?.key?.id ? `${botId}_${sent.key.id}` : null;

                if (sent && waMessageId) {
                    recentRawMessages.set(waMessageId, sent);
                }

                results.push({ ok: true, url, type, filename, wa_message_id: waMessageId });
            } catch (e) {
                results.push({ ok: false, url, error: e?.message || String(e) });
            }

            // The gap between photos comes from the per-number pacing.
        }

        return { status: 200, body: {
            ok: results.some(r => r.ok),
            sent_count: results.filter(r => r.ok).length,
            total: results.length,
            wa_message_ids: results.filter(r => r.ok).map(r => r.wa_message_id),
            results,
        } };
        });
        });

        return res.status(outcome.status).json(outcome.body);
    } catch (error) {
        return res.status(500).json({
            ok: false,
            error: error?.message || 'send media items failed',
        });
    }
});
app.listen(PORT, () => {
    console.log(`🚀 WhatsApp Worker Running ${PORT}`);

    // messages spooled before a restart (WA-002)
    spool.replay();

    fetchUntilAnswered(fetchLatestActiveBotId, { sleep }).then(({ latest, active }) => {
        const linked = active.filter(isLinkedSession);
        const toStart = linked.length ? linked : (latest ? [latest] : []);

        if (!toStart.length) {
            console.log('⚠️ No active WhatsApp bot found to auto-start.');
            return;
        }

        for (const botId of toStart) {
            console.log(`🔄 Auto-starting ${linked.length ? 'linked' : 'latest active'} bot: ${botId}`);

            startSession(botId).catch(error => {
                console.error('AUTO START WHATSAPP SESSION ERROR:', error?.stack || error);
            });
        }
    });
});
