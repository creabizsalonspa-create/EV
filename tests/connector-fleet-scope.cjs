const assert = require('node:assert/strict');
const vm = require('node:vm');
const fs = require('node:fs');

class Element {
    constructor(tag) { this.tag = tag; this.children = []; this.dataset = {}; }
    get isConnected() { return this.tag === 'body' || !!this.parent?.isConnected; }
    get nextSibling() { return this.parent.children[this.parent.children.indexOf(this) + 1]; }
    append(...items) { for (const item of items) { this.children.push(item); item.parent = this; } }
    remove() { this.parent.children.splice(this.parent.children.indexOf(this), 1); this.parent = null; }
    replaceChildren(...items) { while (this.children.length) this.children[0].remove(); this.append(...items); }
    insertBefore(item, before) { this.children.splice(this.children.indexOf(before), 0, item); item.parent = this; }
    reportValidity() { return true; }
    find(key) { return this.name === key || this.textContent === key || this.tag === key ? this : this.children.map(c => c.find(key)).find(Boolean); }
}

require('node:test')('fleet edits retire stale reads and page controls', async () => {
    const window = { addEventListener() {} };
    const document = { body: new Element('body'), documentElement: {}, createElement: tag => new Element(tag), addEventListener() {} };
    const file = require.resolve('../services/business-api/public/connector-fleet.js');
    vm.runInNewContext(fs.readFileSync(file, 'utf8'), {
        window, document, URLSearchParams, AbortController, MutationObserver: class { observe() {} },
    });
    const viewer = { role: 'vendor' };
    window.calls = [];
    window.renderConnectorFleetAction(document.body, {
        actor: () => viewer,
        api: async (url, method, body, signal) => {
            window.calls.push(url);
            if (url.startsWith('charging-operations/connectors?')) {
                return {
                    scope: 'recorded_connector_fleet', evidence: 'SIMULATED_SOURCE',
                    physical_availability_verified: false, remote_control: false,
                    billing_authority: false, as_of: '2026-12-24T00:00:00Z',
                    connectors: { current_page: 1, last_page: 1, data: [{
                        mapping_id: 1, station_id: 7, station_name: 'Seven',
                        protocol: '1.6', inventory_eligible_at_read: true,
                        status_freshness: {
                            state: 'unknown', evidence: 'SIMULATED_SOURCE',
                            physical_availability_verified: false,
                        },
                    }] },
                };
            }
            if (url.includes('station_id=9')) {
                window.pendingPage = signal;
                return new Promise(resolve => { window.releasePage = resolve; });
            }
            if (url.includes('live-connectors')) {
                window.pending = signal;
                return new Promise(resolve => { window.release = resolve; });
            }
            return {
                scope: 'direct_charger_fleet', evidence: 'INVENTORY_ONLY',
                physical_availability_verified: false, remote_control_authorized: false,
                billing_authority: false, as_of: '2026-12-18T00:00:00Z',
                chargers: { current_page: url.includes('page=2') ? 2 : 1, last_page: 2, data: [{
                    company_id: 1, station_id: 7, charger_id: 3, protocol: '1.6',
                    station_name: 'Seven', asset_reference: 'A', state: 'not_inspected',
                    local_registration_state: 'registered',
                }] },
            };
        },
    });

    const find = key => document.body.find(key);
    const edit = id => { const field = find('fleet-station'); field.value = id; field.oninput(); };
    const read = async () => { find('Read direct charger inventory').onclick(); await new Promise(setImmediate); };
    edit('7');
    await read();
    const pending = find('Read registered sources for this page').onclick();
    edit('8');
    assert.equal(window.pending.aborted, true);
    window.release(null);
    await pending;
    assert.equal(find('article'), undefined);
    assert.equal(find('Next'), undefined);
    assert.equal(find('fleet-station').value, '8');
    edit('7');
    await read();
    assert.ok(find('article'));
    const registration = find('fleet-registration-state');
    registration.value = 'registered';
    registration.onchange();
    assert.equal(find('article'), undefined);
    assert.equal(window.calls.length, 3);
    assert.ok(find('Next'));
    find('Next').onclick();
    await new Promise(setImmediate);
    assert.equal(window.calls.at(-1), 'charging-operations/registered-chargers?page=2&station_id=7');
    assert.equal(find('fleet-registration-state').value, 'registered');
    await read();
    assert.match(window.calls.at(-1), /station_id=7&registration_state=registered/);

    edit('9');
    const station = find('fleet-station');
    await read();
    assert.ok(window.pendingPage);
    assert.equal(find('fleet-station'), station);
    assert.equal(find('Next'), undefined);
    edit('7');
    assert.equal(window.pendingPage.aborted, true);
    window.releasePage(null);
    await new Promise(setImmediate);
    assert.equal(find('article'), undefined);
    await read();
    assert.ok(find('article'));
    assert.equal(find('fleet-station'), station);

    const readSnapshot = async () => {
        find('form').onsubmit({ preventDefault() {} });
        await new Promise(setImmediate);
    };
    edit('8');
    await readSnapshot();
    assert.equal(find('article'), undefined);
    assert.ok(find('Connector snapshot unavailable. Refresh explicitly.'));
    edit('7');
    await readSnapshot();
    assert.ok(find('article'));
});
