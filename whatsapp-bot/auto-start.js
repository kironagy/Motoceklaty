/*
 * Live 2026-12-30: after a server reboot the worker came up before DNS did. The one request for the
 * active bots failed, it was read as "no active bots", and every number stayed down until a manual
 * restart. A failed request is now asked again until Laravel answers; an answer with no bots is final.
 */
async function fetchUntilAnswered(fetchBots, { sleep, firstDelayMs = 3000, maxDelayMs = 60000, log = console } = {}) {
    for (let delay = firstDelayMs; ; delay = Math.min(delay * 2, maxDelayMs)) {
        const answer = await fetchBots();

        if (answer) return answer;

        log.error(`⚠️ Active bots unknown (Laravel unreachable) - asking again in ${Math.round(delay / 1000)}s`);
        await sleep(delay);
    }
}

module.exports = { fetchUntilAnswered };
