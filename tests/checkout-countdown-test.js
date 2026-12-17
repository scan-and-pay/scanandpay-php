'use strict';

const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const path = require('node:path');
const vm = require('node:vm');

const start = Date.parse('2026-12-16T00:00:00Z');
const fallback = 'Waiting for payment...';

function renderHtml(status, expiresAt, theme = 'light', pollUrl = '/status', sessionId = 'session-test', successUrl = null) {
    const payload = {
        sessionId,
        amountCents: 1990,
        currency: 'AUD',
        qrUrl: 'data:image/png;base64,AA==',
        payUrl: 'https://pay.scanandpay.com.au/p/SP_SESS_abcdefghijklmnopqrstuvwxyz_',
        expiresAt,
    };
    if (status !== undefined) {
        payload.status = status;
    }
    return execFileSync('php', ['-r', String.raw`
        require 'vendor/autoload.php';
        $data = json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR);
        $successUrl = $argv[4] === '' ? null : $argv[4];
        echo scanandpay_checkout(ScanAndPay\PaymentSession::fromArray($data), $argv[2], $successUrl, $argv[3]);
    `, JSON.stringify(payload), pollUrl, theme, successUrl ?? ''], {
        cwd: path.resolve(__dirname, '..'),
        encoding: 'utf8',
    });
}

function makeElement(present) {
    if (!present) return null;
    const el = {
        isConnected: true,
        style: {},
        remove() {
            el.isConnected = false;
        },
    };
    return el;
}

function renderCountdown(expiresAt, theme = 'light', pollUrl = '/status', sessionId = 'session-test', pollResponse = { status: 'EXPIRED' }, initialStatus = 'WAITING', successUrl = null) {
    const html = renderHtml(initialStatus, expiresAt, theme, pollUrl, sessionId, successUrl);
    const waiting = { textContent: fallback, style: {}, dataset: { expiresAt }, isConnected: true };
    const htmlExpiry = html.match(/data-expires-at="([^"]*)"/)?.[1];
    waiting.dataset.expiresAt = htmlExpiry;
    let now = start;
    const timers = new Map();
    const timeouts = [];
    let nextId = 1;
    const status = { querySelector: () => waiting, innerHTML: '' };
    const qrCard = makeElement(html.includes('data-scanpay-qr-card'));
    const link = makeElement(html.includes('data-scanpay-link-pass'));
    const steps = makeElement(html.includes('data-scanpay-steps'));
    const container = {
        querySelector: (selector) => {
            if (selector === '[data-scanpay-qr-card]') return qrCard;
            if (selector === '[data-scanpay-link-pass]') return link;
            if (selector === '[data-scanpay-steps]') return steps;
            return null;
        },
        isConnected: true,
    };
    const events = {};
    const fetchedUrls = [];
    const windowLocation = { href: '' };
    const payload = typeof pollResponse === 'string' ? { status: pollResponse } : pollResponse;
    vm.runInNewContext(html.match(/<script>([\s\S]*?)<\/script>/)[1], {
        Date: { now: () => now, parse: Date.parse },
        URL,
        URLSearchParams,
        document: {
            baseURI: 'https://shop.example.com/checkout/',
            getElementById: (id) => id.startsWith('scanpay-container-') ? container : status,
            addEventListener() {},
            removeEventListener() {},
        },
        window: {
            location: windowLocation,
            addEventListener: (name, listener) => { events[name] = listener; },
            removeEventListener() {},
        },
        setInterval(callback, delay) {
            timers.set(nextId, { callback, delay });
            return nextId++;
        },
        clearInterval: (id) => timers.delete(id),
        setTimeout(callback, delay) {
            timeouts.push({ callback, delay });
            return timeouts.length;
        },
        fetch: async (url) => {
            fetchedUrls.push(String(url));
            return { json: async () => payload };
        },
    });
    return { html, waiting, status, qrCard, link, steps, timers, timeouts, events, fetchedUrls, windowLocation, setNow: (value) => { now = value; } };
}

const cases = [
    ['4:59', 299000, 'light', '4:59', '', '0.75', '700'],
    ['0:59 on light', 59000, 'light', '0:59', '#C62828', '1', '700'],
    ['0:59 on dark', 59000, 'dark', '0:59', '#ff4d4d', '1', '700'],
    ['past', -1000, 'light', null],
    ['missing', '', 'light', null],
    ['unreadable', 'junk', 'light', null],
    ['exact expiry', 0, 'light', null],
    ['59.4 seconds', 59400, 'light', '1:00', '#C62828', '1', '700'],
    ['60 seconds', 60000, 'light', '1:00', '#C62828', '1', '700'],
    ['five minutes', 300000, 'light', '5:00', '', '0.75', '700'],
];

async function checkTimerCleanup() {
    const expiry = new Date(start + 299000).toISOString();
    const { waiting, timers, events, setNow } = renderCountdown(expiry);
    const tick = () => [...timers.values()].find(({ delay }) => delay === 1000)?.callback();
    setNow(start + 240000);
    tick();
    assert.equal(waiting.textContent, 'Waiting for payment · Expires in 0:59');
    events.pagehide();
    assert.equal([...timers.values()].some(({ delay }) => delay === 1000), false);
    events.pageshow({ persisted: true });
    assert.equal([...timers.values()].some(({ delay }) => delay === 1000), true);
    await new Promise(setImmediate);
    assert.equal(timers.size, 0);

    const removed = renderCountdown(expiry);
    removed.waiting.isConnected = false;
    [...removed.timers.values()].find(({ delay }) => delay === 1000).callback();
    assert.equal([...removed.timers.values()].some(({ delay }) => delay === 1000), false);
}

async function checkPollUrl() {
    const expiry = new Date(start + 299000).toISOString();
    const cases = [
        ['/status', 'session-test', 'https://shop.example.com/status?sessionId=session-test'],
        ['/status', 'SP_SESS_a&b=1', 'https://shop.example.com/status?sessionId=SP_SESS_a%26b%3D1'],
        ['/index.php?route=status', 'session-test', 'https://shop.example.com/index.php?route=status&sessionId=session-test'],
        ['/index.php?route=status', 'SP_SESS_a&b=1', 'https://shop.example.com/index.php?route=status&sessionId=SP_SESS_a%26b%3D1'],
        ['status#result', 'session-test', 'https://shop.example.com/checkout/status?sessionId=session-test#result'],
        ['/status?sig=a%20b~%2f&&%73essionId=old&flag&sessionId=older&sig=c+d#result', 'session-test', 'https://shop.example.com/status?sig=a%20b~%2f&&%73essionId=session-test&flag&sig=c+d#result'],
        ["/status?sig='raw'&sessionId#result", 'session-test', "https://shop.example.com/status?sig='raw'&sessionId=session-test#result"],
    ];
    const signed = 'https://SHOP.example.com:443/status?%73essionId=session-%74est&sig=a%20b~%2f&&flag#result';
    const relative = '/status?sessionId=session-test&sig=a%20b~%2f#result';
    cases.push(
        [signed, 'session-test', signed],
        [signed.replace('&sig=', '&sessionId=older&sig='), 'session-test', signed],
        [relative, 'session-test', relative],
    );
    for (const [pollUrl, sessionId, expected] of cases) {
        const { timers, fetchedUrls } = renderCountdown(expiry, 'light', pollUrl, sessionId);
        await [...timers.values()].find(({ delay }) => delay === 3000).callback();
        assert.deepEqual(fetchedUrls, [expected]);
    }
}

async function checkEndStates() {
    const expiry = new Date(start + 299000).toISOString();

    const waitingRun = renderCountdown(expiry, 'light', '/status', 'session-test', 'WAITING');
    assert.ok(waitingRun.qrCard && waitingRun.qrCard.isConnected, 'waiting page renders QR card');
    assert.ok(waitingRun.steps && waitingRun.steps.isConnected, 'waiting page renders steps');
    assert.ok(waitingRun.link && waitingRun.link.isConnected, 'waiting page renders Link Pass');
    await [...waitingRun.timers.values()].find(({ delay }) => delay === 3000).callback();
    assert.equal(waitingRun.qrCard.isConnected, true);
    assert.equal(waitingRun.steps.isConnected, true);
    assert.equal(waitingRun.link.isConnected, true);
    assert.equal(waitingRun.timers.size > 0, true);

    const endCases = [
        ['PAID', 'light', '<span style="font-weight: 700;"><span style="color: #1E8E5A;">✓</span> Payment Successful</span>', null],
        ['PAID', 'dark', '<span style="font-weight: 700;"><span style="color: #2bc48a;">✓</span> Payment Successful</span>', null],
        ['EXPIRED', 'light', '<span style="color: #C62828;">✕ Payment expired. Please try again.</span>', 'EXPIRED'],
        ['EXPIRED', 'dark', '<span style="color: #ff4d4d;">✕ Payment expired. Please try again.</span>', 'EXPIRED'],
        ['FAILED', 'light', '<span style="color: #C62828;">✕ Payment failed. Please try again.</span>', 'FAILED'],
        ['FAILED', 'dark', '<span style="color: #ff4d4d;">✕ Payment failed. Please try again.</span>', 'FAILED'],
    ];

    for (const [endStatus, theme, expectedHtml, forbiddenWord] of endCases) {
        const rendered = renderHtml(endStatus, expiry, theme, '/status', 'session-test', '/thanks');
        assert.equal(rendered.includes('<img'), false, `${endStatus}/${theme} initial render omits images`);
        assert.equal(rendered.includes('Scan → Passkey → Paid'), false, `${endStatus}/${theme} initial render omits steps`);
        assert.equal(rendered.includes('scanpay-link-pass'), false, `${endStatus}/${theme} initial render omits link`);
        assert.equal(rendered.includes(expectedHtml), true, `${endStatus}/${theme} initial render shows result`);
        if (endStatus === 'PAID') {
            assert.equal(rendered.includes('<script>'), true, `PAID/${theme} with successUrl keeps redirect script`);
            const intervals = [];
            const timeouts = [];
            const fetched = [];
            const winLocation = { href: '' };
            vm.runInNewContext(rendered.match(/<script>([\s\S]*?)<\/script>/)[1], {
                window: { location: winLocation },
                setInterval: (cb, delay) => { intervals.push({ cb, delay }); },
                setTimeout: (cb, delay) => { timeouts.push({ cb, delay }); },
                fetch: (url) => { fetched.push(url); },
            });
            assert.equal(intervals.length, 0, `PAID/${theme} does not start polling`);
            assert.equal(fetched.length, 0, `PAID/${theme} does not fetch`);
            assert.equal(timeouts.length, 1, `PAID/${theme} schedules redirect`);
            assert.equal(timeouts[0].delay, 1500, `PAID/${theme} redirects after 1.5s`);
            timeouts[0].cb();
            assert.equal(winLocation.href, '/thanks', `PAID/${theme} redirects to successUrl`);

            const renderedWithoutSuccess = renderHtml('PAID', expiry, theme, '/status', 'session-test', null);
            assert.equal(renderedWithoutSuccess.includes('<script>'), false, `PAID/${theme} without successUrl omits script`);
        } else {
            assert.equal(rendered.includes('<script>'), false, `${endStatus}/${theme} initial render omits script`);
        }
        if (forbiddenWord) {
            assert.equal(rendered.includes(forbiddenWord), false, `${endStatus}/${theme} initial render omits raw status`);
        }

        const polled = renderCountdown(expiry, theme, '/status', 'session-test', endStatus);
        assert.ok(polled.qrCard && polled.qrCard.isConnected, `${endStatus}/${theme} starts with QR card`);
        assert.ok(polled.steps && polled.steps.isConnected, `${endStatus}/${theme} starts with steps`);
        assert.ok(polled.link && polled.link.isConnected, `${endStatus}/${theme} starts with link`);
        await [...polled.timers.values()].find(({ delay }) => delay === 3000).callback();
        assert.equal(polled.qrCard.isConnected, false, `${endStatus}/${theme} removes QR card on poll`);
        assert.equal(polled.steps.isConnected, false, `${endStatus}/${theme} removes steps on poll`);
        assert.equal(polled.link.isConnected, false, `${endStatus}/${theme} removes link on poll`);
        assert.equal(polled.timers.size, 0, `${endStatus}/${theme} stops timers on poll`);
        assert.equal(polled.status.innerHTML, expectedHtml, `${endStatus}/${theme} sets exact result HTML`);
        const scriptSource = polled.html.match(/<script>([\s\S]*?)<\/script>/)?.[1] ?? '';
        assert.equal(scriptSource.includes('<span'), false, `${endStatus}/${theme} script holds no raw span`);
        if (forbiddenWord) {
            assert.equal(polled.status.innerHTML.includes(forbiddenWord), false, `${endStatus}/${theme} omits raw status on poll`);
        }
    }

    const unknownStatuses = [
        ['lowercase waiting', 'waiting'],
        ['PROCESSING', 'PROCESSING'],
        ['empty text', ''],
        ['number', 123],
        ['missing status', undefined],
    ];

    for (const [label, initialStatus] of unknownStatuses) {
        const run = renderCountdown(expiry, 'light', '/status', 'session-test', { status: 'WAITING' }, initialStatus);
        const markupWithoutScript = run.html.replace(/<script>[\s\S]*?<\/script>/g, '');
        assert.equal(markupWithoutScript.includes('Payment failed'), false, `${label} initial render does not say Payment failed`);
        assert.ok(run.qrCard && run.qrCard.isConnected, `${label} initial render keeps QR card`);
        assert.ok(run.steps && run.steps.isConnected, `${label} initial render keeps steps`);
        assert.ok(run.link && run.link.isConnected, `${label} initial render keeps Link Pass`);
        const pollTimer = [...run.timers.values()].find(({ delay }) => delay === 3000);
        assert.ok(pollTimer, `${label} initial render starts polling`);
        await pollTimer.callback();
        assert.equal(run.fetchedUrls.length, 1, `${label} initial render polls`);
    }

    const unknownPollPayloads = [
        ['lowercase waiting', { status: 'waiting' }],
        ['PROCESSING', { status: 'PROCESSING' }],
        ['empty text', { status: '' }],
        ['number', { status: 123 }],
        ['missing status', { status: undefined }],
        ['answer without status', { error: 'temporary' }],
    ];

    for (const [label, payload] of unknownPollPayloads) {
        const run = renderCountdown(expiry, 'light', '/status', 'session-test', payload);
        const pollTimer = [...run.timers.values()].find(({ delay }) => delay === 3000);
        await pollTimer.callback();
        assert.equal(run.status.innerHTML.includes('Payment failed'), false, `poll ${label} does not say Payment failed`);
        assert.equal(run.status.innerHTML, '', `poll ${label} leaves status row untouched`);
        assert.equal(run.qrCard.isConnected, true, `poll ${label} keeps QR card`);
        assert.equal(run.steps.isConnected, true, `poll ${label} keeps steps`);
        assert.equal(run.link.isConnected, true, `poll ${label} keeps Link Pass`);
        const nextPollTimer = [...run.timers.values()].find(({ delay }) => delay === 3000);
        assert.ok(nextPollTimer, `poll ${label} keeps polling timer`);
        await nextPollTimer.callback();
        assert.equal(run.fetchedUrls.length, 2, `poll ${label} runs next check`);
    }
}

async function run() {
    let failed = false;
    for (const [name, offset, theme, time, color, opacity, weight] of cases) {
        try {
            const expiry = typeof offset === 'number' ? new Date(start + offset).toISOString() : offset;
            const { waiting } = renderCountdown(expiry, theme);
            assert.equal(waiting.textContent, time ? `Waiting for payment · Expires in ${time}` : fallback);
            if (time) {
                assert.equal(waiting.style.color, color);
                assert.equal(waiting.style.opacity, opacity);
                assert.equal(waiting.style.fontWeight, weight);
            }
        } catch (error) {
            failed = true;
            console.error(`${name}: ${error.message}`);
        }
    }
    await checkTimerCleanup();
    await checkPollUrl();
    await checkEndStates();
    if (failed) process.exitCode = 1;
    else console.log('PASS: PHP checkout countdown and timer cleanup.');
}

run().catch((error) => {
    console.error(error);
    process.exitCode = 1;
});
