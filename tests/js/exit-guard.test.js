// Run with: node --test tests/js/exit-guard.test.js
const test = require('node:test');
const assert = require('node:assert/strict');
const {createExitGuard} = require('../../assets/js/exit-guard.js');

// A browser history small enough to reason about: entries, a cursor, popstate.
function fakeHistory() {
    const h = {
        entries: [null], at: 0, onpop: null,
        get state() { return this.entries[this.at]; },
        replaceState(s) { this.entries[this.at] = s; },
        pushState(s) { this.entries.splice(++this.at, Infinity, s); },
        back() { if (this.at > 0) { this.at--; this.onpop(this.state); } },
    };
    return h;
}

function setup(opts = {}) {
    const history = fakeHistory();
    const log = {asked: 0, closed: 0};
    const guard = createExitGuard({
        history,
        isRoot: opts.isRoot ?? true,
        isActionRoom: opts.isActionRoom ?? false,
        isNativeApp: opts.isNativeApp ?? false,
        ask: () => log.asked++,
        dismiss: () => log.closed++,
        onStuck: () => {},
    });
    history.onpop = (s) => guard.popped(s);
    return {history, guard, log};
}

test('Back on the first page of the app asks instead of leaving', () => {
    const {history, guard, log} = setup();
    guard.gesture();
    history.back();
    assert.equal(log.asked, 1);
});

test('the Action Room asks even with pages behind it', () => {
    const {history, guard, log} = setup({isRoot: false, isActionRoom: true});
    guard.gesture();
    history.back();
    assert.equal(log.asked, 1);
});

test('an inner page goes back as usual', () => {
    const {history, guard} = setup({isRoot: false});
    guard.gesture();
    assert.equal(history.entries.length, 1);
});

test('the Android app handles Back itself, so the page adds nothing', () => {
    const {history, guard} = setup({isNativeApp: true});
    guard.gesture();
    assert.equal(history.entries.length, 1);
});

test('nothing is added before the first tap (Chrome would skip it)', () => {
    const {history} = setup();
    assert.equal(history.entries.length, 1);
});

test('many taps add one guard entry', () => {
    const {history, guard} = setup();
    guard.gesture();
    guard.gesture();
    assert.equal(history.entries.length, 2);
});

test('staying re-arms, so the next Back asks again', () => {
    const {history, guard, log} = setup();
    guard.gesture();
    history.back();
    guard.stay();
    history.back();
    assert.equal(log.asked, 2);
});

test('leaving goes one step further back and does not re-arm', () => {
    const {history, guard, log} = setup({isRoot: false, isActionRoom: true});
    history.entries = ['previous-page', null];
    history.at = 1;
    guard.gesture();
    history.back();
    guard.leave();
    guard.gesture();
    assert.equal(history.at, 0);
    assert.equal(log.asked, 1);
});

test('an in-page anchor is not mistaken for Back', () => {
    const {guard, log} = setup();
    guard.gesture();
    guard.popped(null);
    assert.equal(log.asked, 0);
});

test('a reload on the guard entry does not stack a second one', () => {
    const {history, guard, log} = setup({isRoot: false});
    history.entries = [{vopsExit: 'base'}, {vopsExit: 'guard'}];
    history.at = 1;
    guard.gesture();
    assert.equal(history.entries.length, 2);
    history.back();
    assert.equal(log.asked, 1);
});
