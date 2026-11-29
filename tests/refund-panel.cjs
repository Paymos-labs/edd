const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

function panel(options = {}) {
    const nodes = [], requests = [], prefilters = [], ajaxCompletes = [];
    let reloads = 0;
    function node(html = '') {
        const el = { html, length: 1, value: '', disabled: /disabled/.test(html),
            text(value) { if (value === undefined) return this.value; this.value = value; return this; },
            appendTo() { return this; }, prop(key, value) { this[key] = value; return this; },
            on(event, callback) { this[event] = callback; return this; },
            ajaxComplete(callback) { ajaxCompletes.push(callback); return this; } };
        nodes.push(el); return el;
    }
    const document = {}, root = node();
    function $(value) { if (typeof value === 'function') { value(); return; } return value === '#paymos-edd-refunds' ? root : node(value === document ? '' : value); }
    $.ajaxPrefilter = (fn) => { prefilters.push(fn); };
    $.post = (url, data) => {
        const request = { data, done(fn) { this.resolve = fn; return this; }, fail(fn) { this.reject = fn; return this; } };
        requests.push(request); return request;
    };
    const state = { order_id: 42, security: 'nonce', tokens: { full: 'full_original_token', overpayment: 'over_original_token' },
        labels: { full: 'Full', overpayment: 'Overpayment', pending: 'Pending', unknown: 'Unknown', request_failed: 'Failed' } };
    const win = { paymosEddRefunds: state, location: { reload() { reloads++; } }, FormData, Response };
    if (options.fetch) { win.fetch = options.fetch; }
    vm.runInNewContext(fs.readFileSync(require('node:path').join(__dirname, '../assets/js/refunds.js'), 'utf8'), {
        jQuery: $, document, ajaxurl: '/ajax', URLSearchParams, FormData, Response, window: win
    });
    const buttons = nodes.filter(n => n.html.startsWith('<button'));
    const status = nodes.find(n => n.html.includes('role="status"'));
    const summary = (full, over) => ({ success: true, data: { can_refund_full: full, can_refund_overpayment: over, full_refund_amount: '100', overpayment_refund_amount: '20' } });
    requests.shift().resolve(summary(true, true));
    return { buttons, status, requests, summary, reloads: () => reloads, window: win, prefilters, ajaxCompletes };
}

for (const eligible of [true, false]) {
    const p = panel(); p.buttons[0].click();
    const submit = p.requests.shift();
    submit.reject({ responseJSON: { data: { message: 'Refund temporarily unavailable' } } });
    assert.equal(p.status.value, 'Refund temporarily unavailable');
    const recover = p.requests.shift();
    assert.equal(recover.data.mode, 'recover');
    assert.equal(recover.data.paymos_refund_token, submit.data.paymos_refund_token);
    recover.resolve({ success: true, data: { paymos_refund: null } });
    assert.equal(p.requests[0].data.mode, 'summary');
    p.requests.shift().resolve(p.summary(eligible, false));
    assert.equal(p.buttons[0].disabled, !eligible);
    assert.equal(p.buttons[1].disabled, true);
    assert.equal(p.status.value, 'Refund temporarily unavailable');
    if (eligible) { p.buttons[0].click(); assert.equal(p.requests.shift().data.paymos_refund_token, submit.data.paymos_refund_token); }
}
{
    const p = panel(); p.buttons[0].click(); p.requests.shift().reject({});
    assert.equal(p.status.value, 'Unknown');
    assert.equal(p.buttons[0].disabled, true);
    const recovery = p.requests.shift(); assert.equal(recovery.data.mode, 'recover');
    recovery.resolve({ success: true, data: { paymos_refund: { cash_state: 'pending' } } });
    assert.equal(p.reloads(), 1);
    assert.equal(p.requests.length, 0, 'Existing intent is restored before any fresh refund request.');
}

async function runAsyncChecks() {
    // EDD 3.7.3 window.fetch + FormData interception:
    // 1. Appends paymos_refund_token, reloads on paymos_refund, and synthesizes string data for EDD 3.7.3's n.innerHTML = d.data.
    {
        const seen = [];
        const p = panel({
            fetch(url, init) {
                seen.push({ url, init, token: init && init.body instanceof FormData ? init.body.get('paymos_refund_token') : null });
                return Promise.resolve(new Response(JSON.stringify({
                    success: false,
                    data: { message: 'Refund requested. Track progress here.', paymos_refund: { cash_state: 'created' } }
                }), { status: 200, headers: { 'Content-Type': 'application/json' } }));
            }
        });
        const fd = new FormData();
        fd.append('action', 'edd_process_refund_form');
        fd.append('order_id', '42');
        fd.append('data', 'edd_process_refund=nonce&refund_order_item[1][quantity]=1&refund_order_item[1][subtotal]=100');
        const response = await p.window.fetch('/ajax', { method: 'POST', body: fd });
        assert.equal(seen.length, 1);
        assert.equal(seen[0].token, 'full_original_token', 'EDD 3.7.3 FormData must receive paymos_refund_token.');
        assert.equal(p.reloads(), 1, 'Successful Paymos refund creation must reload the order screen.');
        assert.equal(p.status.value, 'Refund requested. Track progress here.');
        const body = await response.json();
        assert.deepEqual(body, { success: false, data: 'Refund requested. Track progress here.' },
            'EDD 3.7.3 must receive string d.data instead of an object that renders [object Object].');
    }

    // 2. Rejected native refund (HTTP 409, no paymos_refund): updates panel status, does NOT reload, synthesizes string d.data.
    {
        const p = panel({
            fetch() {
                return Promise.resolve(new Response(JSON.stringify({
                    success: false,
                    data: { message: 'Partial refunds are not supported.' }
                }), { status: 409, statusText: 'Conflict', headers: { 'Content-Type': 'application/json' } }));
            }
        });
        const fd = new FormData();
        fd.append('action', 'edd_process_refund_form');
        fd.append('order_id', '42');
        fd.append('paymos_refund_token', 'already_present_token');
        const response = await p.window.fetch('/ajax', { method: 'POST', body: fd });
        assert.equal(fd.get('paymos_refund_token'), 'already_present_token', 'Existing token must not be overwritten.');
        assert.equal(p.reloads(), 0, 'Refused refund must not reload the page.');
        assert.equal(p.status.value, 'Partial refunds are not supported.');
        assert.equal(response.status, 409);
        assert.deepEqual(await response.json(), { success: false, data: 'Partial refunds are not supported.' });
    }

    // 3. Unrelated fetch requests (other order_id, other action, non-FormData) pass through untouched.
    {
        const seen = [];
        const p = panel({
            fetch(url, init) {
                seen.push(init && init.body instanceof FormData ? init.body.get('paymos_refund_token') : 'raw');
                return Promise.resolve(new Response(JSON.stringify({ success: false, data: { message: 'Other' } }), { status: 200 }));
            }
        });
        const otherOrder = new FormData();
        otherOrder.append('action', 'edd_process_refund_form');
        otherOrder.append('order_id', '999');
        const resOtherOrder = await p.window.fetch('/ajax', { method: 'POST', body: otherOrder });
        assert.equal(seen[0], null);
        assert.deepEqual(await resOtherOrder.json(), { success: false, data: { message: 'Other' } });

        const otherAction = new FormData();
        otherAction.append('action', 'other_wp_action');
        otherAction.append('order_id', '42');
        await p.window.fetch('/ajax', { method: 'POST', body: otherAction });
        assert.equal(seen[1], null);

        await p.window.fetch('/ajax', { method: 'POST', body: 'plain=1' });
        assert.equal(seen[2], 'raw');
        assert.equal(p.reloads(), 0);
    }

    // 4. Non-JSON response on refund form does not crash fetch promise chain.
    {
        const p = panel({
            fetch() {
                return Promise.resolve(new Response('<html>500 Error</html>', { status: 500 }));
            }
        });
        const fd = new FormData();
        fd.append('action', 'edd_process_refund_form');
        fd.append('order_id', '42');
        const res = await p.window.fetch('/ajax', { method: 'POST', body: fd });
        assert.equal(res.status, 500);
        assert.equal(await res.text(), '<html>500 Error</html>');
        assert.equal(p.reloads(), 0);
    }

    // 5. EDD 3.3-3.6 jQuery.ajaxPrefilter + ajaxComplete compatibility preserved.
    {
        const p = panel();
        const opts = { data: 'action=edd_process_refund_form&order_id=42&data=foo' };
        p.prefilters[0](opts);
        const params = new URLSearchParams(opts.data);
        assert.equal(params.get('paymos_refund_token'), 'full_original_token');
        p.ajaxCompletes[0]({}, { responseJSON: { success: false, data: { paymos_refund: { cash_state: 'created' } } } });
        assert.equal(p.reloads(), 1);
    }

    // 6. connect.js rejects non-HTTPS verification_url before setting tab.location or link.href.
    for (const [label, badUrl, blockTab] of [
        ['javascript_tab', 'javascript:alert(1)', false],
        ['http_tab', 'http://app.paymos.io/connect/verify', false],
        ['javascript_manual', 'javascript:alert(1)', true],
        ['malformed_manual', 'not a url', true],
    ]) {
        let clickListener = null;
        const statusEl = { textContent: '', style: {}, children: [], appendChild(c) { this.children.push(c); } };
        const buttonEl = { disabled: false, closest(sel) { return sel === '#paymos-edd-connect-button' ? buttonEl : null; } };
        const tab = { closed: false, location: 'about:blank', closeCalled: false, close() { this.closeCalled = true; this.closed = true; } };
        const createdLinks = [];
        let pollScheduled = false;
        const win = {
            PaymosEddConnect: {
                ajaxUrl: '/ajax', nonce: 'n', startAction: 'start', pollAction: 'poll',
                labels: { approval_link: 'Open', blocked_tab: 'Blocked', code: 'Code:', failed: 'Failed', connected: 'OK', waiting: 'Wait', starting: 'Start' }
            },
            open() { return blockTab ? null : tab; },
            setTimeout() { pollScheduled = true; },
            location: { reload() {} }
        };
        const doc = {
            addEventListener(evt, fn) { if (evt === 'click') clickListener = fn; },
            getElementById(id) { return id === 'paymos-edd-connect-status' ? statusEl : (id === 'paymos-edd-connect-button' ? buttonEl : null); },
            createElement(tag) { const el = { tag, href: '' }; createdLinks.push(el); return el; },
            createTextNode(text) { return { text }; }
        };
        vm.runInNewContext(fs.readFileSync(require('node:path').join(__dirname, '../assets/js/connect.js'), 'utf8'), {
            window: win, document: doc, URL, URLSearchParams,
            fetch: () => Promise.resolve({ json: () => Promise.resolve({ success: true, data: { verification_url: badUrl, user_code: 'ABCD', interval: 5, flow_id: 'f1' } }) })
        });
        clickListener({ target: buttonEl, preventDefault() {} });
        await new Promise(resolve => setImmediate(resolve));
        await new Promise(resolve => setImmediate(resolve));
        assert.equal(tab.location, 'about:blank', label + ': non-HTTPS URL must never navigate tab.');
        assert.equal(createdLinks.length, 0, label + ': non-HTTPS URL must never create an anchor link.');
        assert.equal(pollScheduled, false, label + ': polling must not start on invalid approval URL.');
        assert.equal(statusEl.textContent, 'Failed', label + ': failure status must be shown.');
        if (!blockTab) { assert.equal(tab.closeCalled, true, label + ': blank tab must be closed.'); }
    }

    // 7. connect.js accepts HTTPS verification_url cleanly (both tab and manual-approval link).
    for (const blockTab of [false, true]) {
        let clickListener = null;
        const statusEl = { textContent: '', style: {}, children: [], appendChild(c) { this.children.push(c); } };
        const buttonEl = { disabled: false, closest(sel) { return sel === '#paymos-edd-connect-button' ? buttonEl : null; } };
        const tab = { closed: false, location: 'about:blank', close() { this.closed = true; } };
        const createdLinks = [];
        let pollScheduled = false;
        const win = {
            PaymosEddConnect: {
                ajaxUrl: '/ajax', nonce: 'n', startAction: 'start', pollAction: 'poll',
                labels: { approval_link: 'Open', blocked_tab: 'Blocked', code: 'Code:', failed: 'Failed', connected: 'OK', waiting: 'Wait', starting: 'Start' }
            },
            open() { return blockTab ? null : tab; },
            setTimeout() { pollScheduled = true; },
            location: { reload() {} }
        };
        const doc = {
            addEventListener(evt, fn) { if (evt === 'click') clickListener = fn; },
            getElementById(id) { return id === 'paymos-edd-connect-status' ? statusEl : (id === 'paymos-edd-connect-button' ? buttonEl : null); },
            createElement(tag) { const el = { tag, href: '' }; createdLinks.push(el); return el; },
            createTextNode(text) { return { text }; }
        };
        vm.runInNewContext(fs.readFileSync(require('node:path').join(__dirname, '../assets/js/connect.js'), 'utf8'), {
            window: win, document: doc, URL, URLSearchParams,
            fetch: () => Promise.resolve({ json: () => Promise.resolve({ success: true, data: { verification_url: 'https://app.paymos.io/connect/cms/verify?code=ABCD', user_code: 'ABCD', interval: 5, flow_id: 'f1' } }) })
        });
        clickListener({ target: buttonEl, preventDefault() {} });
        await new Promise(resolve => setImmediate(resolve));
        await new Promise(resolve => setImmediate(resolve));
        assert.equal(pollScheduled, true);
        if (!blockTab) {
            assert.equal(tab.location, 'https://app.paymos.io/connect/cms/verify?code=ABCD');
        } else {
            assert.equal(createdLinks.length, 1);
            assert.equal(createdLinks[0].href, 'https://app.paymos.io/connect/cms/verify?code=ABCD');
        }
    }

    console.log('PASS EDD refusal, eligibility refresh, stable token, unknown-intent recovery, EDD 3.7.3 fetch/FormData and connect.js HTTPS guard');
}

runAsyncChecks().catch(error => {
    console.error(error);
    process.exit(1);
});
