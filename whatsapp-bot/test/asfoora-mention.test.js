const test = require('node:test');
const assert = require('node:assert');
const { mentionFor, senderPhone, pnFromGroups } = require('../asfoora-mention');

const user = { id: '201100000000:7@s.whatsapp.net', lid: '99887766:7@lid' };
const group = (message, key = {}) => ({ key: { remoteJid: '1203630@g.us', id: 'A1', participant: '5551@lid', ...key }, message });

test('a mention of her lid in a group is hers, with the message he replied to', () => {
    const hit = mentionFor(group({ extendedTextMessage: { text: '@99887766', contextInfo: {
        mentionedJid: ['99887766@lid'], stanzaId: 'Q1', participant: '4441@lid', quotedMessage: { conversation: 'الشباب عملت ايه انهارده؟' },
    } } }), user);
    assert.deepStrictEqual(hit, { quoted: { text: 'الشباب عملت ايه انهارده؟', from_me: false } });
});

test('a mention of her phone jid counts too', () => {
    assert.ok(mentionFor(group({ extendedTextMessage: { text: 'x', contextInfo: { mentionedJid: ['201100000000@s.whatsapp.net'] } } }), user));
});

test('a reply to her own message is hers without a mention', () => {
    const hit = mentionFor(group({ extendedTextMessage: { text: 'وامبارح؟', contextInfo: {
        stanzaId: 'Q2', participant: '99887766@lid', quotedMessage: { conversation: 'النهارده 12 طلب' },
    } } }), user);
    assert.deepStrictEqual(hit, { quoted: { text: 'النهارده 12 طلب', from_me: true } });
});

test('a reply to her that mentions someone else is for him, not her', () => {
    assert.strictEqual(mentionFor(group({ extendedTextMessage: { text: '@5559', contextInfo: {
        mentionedJid: ['5559@lid'], stanzaId: 'Q3', participant: '99887766@lid', quotedMessage: { conversation: 'إجمالي الطلبات المتوقفة' },
    } } }), user), null);
});

test('other group talk, her own messages and private chats are not', () => {
    assert.strictEqual(mentionFor(group({ conversation: 'صباح الخير' }), user), null);
    assert.strictEqual(mentionFor(group({ extendedTextMessage: { text: '@123', contextInfo: { mentionedJid: ['123@lid'] } } }), user), null);
    assert.strictEqual(mentionFor(group({ extendedTextMessage: { text: '@x', contextInfo: { mentionedJid: ['99887766@lid'] } } }, { fromMe: true }), user), null);
    assert.strictEqual(mentionFor({ key: { remoteJid: '201000000000@s.whatsapp.net', id: 'A' }, message: { extendedTextMessage: { text: '@x', contextInfo: { mentionedJid: ['99887766@lid'] } } } }, user), null);
});

test('the sender phone comes from participantAlt, else the lid mapping', async () => {
    assert.strictEqual(await senderPhone(null, { key: { participant: '5551@lid', participantAlt: '201012345678:3@s.whatsapp.net' } }), '201012345678');
    const sock = { signalRepository: { lidMapping: { getPNForLID: async () => '201099999999@s.whatsapp.net' } } };
    assert.strictEqual(await senderPhone(sock, { key: { participant: '5551@lid' } }), '201099999999');
    assert.strictEqual(await senderPhone({}, { key: { participant: '5551@lid' } }), null);
});

test('a private lid is found among the members of her groups', async () => {
    let asked = 0;
    const stored = [];
    const sock = {
        groupFetchAllParticipating: async () => { asked++; return { g: { participants: [
            { id: '275732672598243@lid', phoneNumber: '201126655757@s.whatsapp.net' },
            { id: '201028887119@s.whatsapp.net', lid: '5551:3@lid' },
        ] } }; },
        signalRepository: { lidMapping: { storeLIDPNMappings: async (pairs) => { stored.push(...pairs); } } },
    };
    assert.strictEqual(await pnFromGroups(sock, 'b1', '275732672598243@lid'), '201126655757@s.whatsapp.net');
    assert.strictEqual(await pnFromGroups(sock, 'b1', '5551@lid'), '201028887119@s.whatsapp.net');
    assert.strictEqual(await pnFromGroups(sock, 'b1', '999@lid'), null);
    assert.strictEqual(asked, 1);
    assert.strictEqual(stored.length, 2);
});
