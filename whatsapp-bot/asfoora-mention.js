/**
 * Owner 2026-12-01: «عصفورة» has her own number in the staff group. A group message is hers when it
 * mentions her number or replies to one of her messages; only those go to Laravel, which answers
 * the owners and ignores everyone else. Customer bots never handle group messages.
 */

/** 201xxx:12@s.whatsapp.net / 123:4@lid → 201xxx@s.whatsapp.net / 123@lid */
function bareJid(jid) {
    return typeof jid === 'string' && jid ? jid.replace(/:\d+@/, '@') : null;
}

/** the number's own ids: its phone jid and its lid (groups use either) */
function selfIds(user) {
    return [bareJid(user?.id), bareJid(user?.lid)].filter(Boolean);
}

function contextOf(msg) {
    const m = msg?.message || {};

    return m.extendedTextMessage?.contextInfo
        || m.imageMessage?.contextInfo
        || m.videoMessage?.contextInfo
        || m.documentMessage?.contextInfo
        || m.audioMessage?.contextInfo
        || null;
}

/**
 * @returns {null | {quoted: null | {text: string|null, from_me: boolean}}} null = not for her
 */
function mentionFor(msg, user) {
    const chat = msg?.key?.remoteJid;

    if (!chat || !chat.endsWith('@g.us') || msg.key.fromMe) return null;

    const self = selfIds(user);

    if (!self.length) return null;

    const ctx = contextOf(msg);
    const mentioned = (ctx?.mentionedJid || []).map(bareJid);
    const repliedToHer = Boolean(ctx?.stanzaId) && self.includes(bareJid(ctx?.participant));

    const mentionsHer = mentioned.some(j => self.includes(j));

    // Owner 2026-12-01: a reply to her that mentions someone else («@Hopa») is for him, not her
    if (!mentionsHer && (!repliedToHer || mentioned.length)) return null;

    const q = ctx?.quotedMessage;
    const quoted = ctx?.stanzaId
        ? {
            text: ((q?.conversation || q?.extendedTextMessage?.text || q?.imageMessage?.caption || q?.videoMessage?.caption || '').trim()) || null,
            from_me: repliedToHer,
        }
        : null;

    return { quoted };
}

/** the sender's phone digits: participantAlt (Baileys 7) or the lid mapping */
async function senderPhone(sock, msg) {
    const candidates = [msg?.key?.participantAlt, msg?.key?.participantPn, msg?.key?.participant].map(bareJid).filter(Boolean);
    let pn = candidates.find(j => j.endsWith('@s.whatsapp.net') || j.endsWith('@c.us')) || null;
    const lid = candidates.find(j => j.endsWith('@lid'));

    if (!pn && lid && sock?.signalRepository?.lidMapping?.getPNForLID) {
        pn = bareJid(await sock.signalRepository.lidMapping.getPNForLID(lid).catch(() => null));
    }

    return pn ? pn.split('@')[0] : null;
}

module.exports = { mentionFor, senderPhone, bareJid, selfIds };
