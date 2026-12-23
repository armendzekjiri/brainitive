// The service worker's page-load handling (public/sw.js), run with a fake worker scope:
//   node --test tests/js/service-worker.test.mjs
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import vm from 'node:vm';

const SOURCE = readFileSync(new URL('../../public/sw.js', import.meta.url), 'utf8');
const ORIGIN = 'https://app.example';

/** A worker whose network is `network(url, init)`; `shell` is what the offline cache holds for /offline. */
function worker(network, shell = null) {
    const listeners = {};
    const calls = [];
    const scope = {
        self: {
            addEventListener: (type, fn) => { listeners[type] = fn; },
            location: { origin: ORIGIN },
            skipWaiting() {},
            clients: { claim() {} },
        },
        caches: { match: async () => shell, keys: async () => [], delete: async () => true },
        fetch: async (input, init) => {
            const url = typeof input === 'string' ? input : input.url;
            calls.push({ url, credentials: init?.credentials ?? 'include' });
            return network(url, init);
        },
        Response, URL, Promise, console,
    };
    vm.runInNewContext(SOURCE, scope);

    /** Load a page; resolves to the worker's response, or null when it leaves the load to the browser. */
    const navigate = async (path) => {
        let answer = null;
        listeners.fetch({ request: { method: 'GET', mode: 'navigate', url: ORIGIN + path }, respondWith: (p) => { answer = p; } });
        return answer === null ? null : await answer;
    };

    return { navigate, calls };
}

const challenge = (scheme) => new Response('401', { status: 401, headers: { 'WWW-Authenticate': scheme } });

test('a page load that works is passed through', async () => {
    const { navigate } = worker(async () => new Response('page', { status: 200 }));
    assert.equal(await (await navigate('/login')).text(), 'page');
});

test('without network: the offline page, or the cached shell on a device with offline mode', async () => {
    const down = async () => { throw new TypeError('Failed to fetch'); };
    const plain = await worker(down).navigate('/my-work');
    assert.equal(plain.status, 503);
    assert.match(await plain.text(), /You're offline/);

    const shell = await worker(down, new Response('shell')).navigate('/my-work');
    assert.equal(await shell.text(), 'shell');
});

test('behind an HTTP login the worker steps aside instead of saying "offline"', async () => {
    // the worker's own request fails (the browser cannot ask for a login on its behalf); asked without
    // credentials, the server answers 401 and names the login
    const { navigate, calls } = worker(async (url, init) => {
        if (init?.credentials === 'omit') return challenge('Basic realm="Brainitive dev"');
        throw new TypeError('Failed to fetch');
    });
    const first = await navigate('/login');
    assert.equal(first.status, 200);
    assert.match(await first.text(), /http-equiv="refresh"/, 'the page is told to load again');
    assert.deepEqual(calls.map((c) => c.credentials), ['include', 'omit']);

    // that second load, and every later one, is the browser's own: it can show its login dialog
    assert.equal(await navigate('/login'), null);
    assert.equal(await navigate('/dashboard'), null);
    assert.equal(calls.length, 2);
});

test('a 401 that reaches the worker with an HTTP challenge is handed back to the browser too', async () => {
    const { navigate } = worker(async () => challenge('basic realm="x"'));
    assert.match(await (await navigate('/')).text(), /http-equiv="refresh"/);
    assert.equal(await navigate('/'), null);
});

test('the app\'s own 401 (a token challenge, or none) is an ordinary answer', async () => {
    for (const response of [challenge('Bearer'), new Response('no', { status: 401 })]) {
        const { navigate } = worker(async () => response);
        assert.equal((await navigate('/api/thing')).status, 401);
        assert.notEqual(await navigate('/login'), null, 'page loads stay with the worker');
    }
    // and a failed load whose second question gets such an answer is still "offline"
    const { navigate } = worker(async (url, init) => {
        if (init?.credentials === 'omit') return challenge('Bearer');
        throw new TypeError('Failed to fetch');
    });
    assert.equal((await navigate('/login')).status, 503);
});
