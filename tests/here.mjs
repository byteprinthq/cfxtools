// node tests/here.mjs: the question behind the menu entry, run with the real query library.
import { readFileSync } from 'node:fs';
import { hereQuery } from '../src/here.ts';
import { chosen, kinds, otherNumber } from '../src/ids.ts';

// Without a window the library takes this for a server and never asks on an interval.
globalThis.window = globalThis;
const { QueryClient, QueryObserver } = await import('../../node_modules/@tanstack/query-core/build/modern/index.js');

let asked = 0;
let wrong = 0;
const is = (what, want, got) => {
    asked++;
    if (JSON.stringify(want) !== JSON.stringify(got)) {
        wrong++;
        console.log(`WRONG ${what}: wanted ${JSON.stringify(want)}, got ${JSON.stringify(got)}`);
    }
};
const sleep = (ms) => new Promise((done) => setTimeout(done, ms));

/** Watches the question for a while, as a mounted menu entry does: no new mount, no focus. */
async function watch(uuid, answers, ms) {
    const client = new QueryClient();
    let calls = 0;
    const observer = new QueryObserver(
        client,
        hereQuery(uuid, async () => {
            const next = answers[Math.min(calls++, answers.length - 1)];
            if (typeof next === 'number') throw Object.assign(new Error('no'), { response: { status: next } });
            return { fits: next };
        })
    );
    const stop = observer.subscribe(() => {});
    await sleep(ms);
    const data = observer.getCurrentResult().data;
    stop();
    client.clear();
    return { calls, fits: data?.fits };
}

const [failedOnce, refused, gone, plain, none] = await Promise.all([
    watch('a', [500, true], 7000),
    watch('b', [403], 7000),
    watch('c', [404], 7000),
    watch('d', [false], 7000),
    watch(undefined, [true], 500),
]);
is('a failed answer is asked again while the entry is there', { calls: 2, fits: true }, failedOnce);
is('"not yours" is an answer', { calls: 1, fits: false }, refused);
is('"not there" is an answer', { calls: 1, fits: false }, gone);
is('another game is asked once', { calls: 1, fits: false }, plain);
is('nothing to ask', { calls: 0, fits: false }, none);
// Only the kinds we offer can be chosen; a line of another kind that already exists is shown without naming it.
is('not offered', false, kinds.includes('discord'));
is('an old line is shown by its number', '123456', otherNumber('identifier.discord:123456'));
is('ours and groups are shown as they are', [null, null, null], [otherNumber('identifier.license:ab'), otherNumber('group.admin'), otherNumber('fivem:7')]);
is('choosing a player takes a kind we offer', ['fivem', '7'], chosen(['discord:1', 'fivem:7']));
is('the licence first', ['license', 'ab'], chosen(['fivem:7', 'license:ab']));
is('nothing to take', null, chosen(['discord:1']));
const shown = ['README.md', ...['en', 'ar', 'de', 'fr', 'es', 'ru', 'zh-Hans'].map((l) => `resources/lang/${l}/ui.php`)];
is('no page text and no README names it', [], shown.filter((f) => /discord/i.test(readFileSync(new URL(`../${f}`, import.meta.url), 'utf8'))));

console.log(`${asked} asked, ${wrong} wrong`);
process.exit(wrong ? 1 : 0);
