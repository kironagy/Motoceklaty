// run with `node --test whatsapp-bot/test/auto-start.test.js` (no Baileys, no WhatsApp).
const { test } = require('node:test');
const assert = require('node:assert');
const { fetchUntilAnswered } = require('../auto-start');

const quiet = { log() {}, error() {} };

test('asks again after failures and returns the first answer', async () => {
    const answers = [null, null, { latest: '9', active: ['9', '8'] }];
    const waits = [];
    const result = await fetchUntilAnswered(async () => answers.shift(), { sleep: async ms => waits.push(ms), log: quiet });

    assert.deepEqual(result, { latest: '9', active: ['9', '8'] });
    assert.deepEqual(waits, [3000, 6000]);
});

test('an answer without bots is final', async () => {
    let calls = 0;
    const result = await fetchUntilAnswered(async () => { calls++; return { latest: null, active: [] }; },
        { sleep: async () => assert.fail('must not wait'), log: quiet });

    assert.equal(calls, 1);
    assert.deepEqual(result.active, []);
});

test('the wait never grows past the maximum', async () => {
    let left = 8;
    const waits = [];
    await fetchUntilAnswered(async () => (left-- > 0 ? null : { latest: null, active: [] }), { sleep: async ms => waits.push(ms), log: quiet });

    assert.equal(Math.max(...waits), 60000);
    assert.equal(waits.length, 8);
});
