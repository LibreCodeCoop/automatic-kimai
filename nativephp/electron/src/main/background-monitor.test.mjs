import test from 'node:test';
import assert from 'node:assert/strict';
import { EventEmitter } from 'node:events';
import { PassThrough } from 'node:stream';
import { BackgroundMonitor } from './background-monitor.mjs';

function fixture() {
    let clock = 0, external = false, ready = true, fail = false, hold = false;
    let activitywatch = 'connected';
    const calls = [], settings = new Map();
    const children = [];
    const monitor = new BackgroundMonitor({
        startCommand(action) {
            calls.push(action);
            const child = new EventEmitter();
            child.stdout = new PassThrough();
            child.stderr = new PassThrough();
            child.kill = () => { child.emit('close', 1); };
            children.push(child);
            if (!hold || action === 'status') queueMicrotask(() => {
                if (action === 'status') child.stdout.write(JSON.stringify({
                    configured: true, telegram: true, activitywatch: { state: activitywatch },
                }));
                child.emit('close', fail ? 1 : 0);
            });
            return child;
        },
        preferences: { get: (key, fallback) => settings.get(key) ?? fallback, set: (key, value) => settings.set(key, value) },
        externalScheduler: async () => external,
        onChange() {},
        now: () => clock,
        isReady: () => ready,
    });
    return { monitor, calls, settings, children, advance: minutes => { clock += minutes * 60_000; },
        external: value => { external = value; }, ready: value => { ready = value; },
        fail: value => { fail = value; }, hold: value => { hold = value; },
        aw: value => { activitywatch = value; } };
}

test('runs only after PHP is ready, at separate intervals, and never writes', async () => {
    const f = fixture();
    f.ready(false);
    await f.monitor.tick();
    assert.deepEqual(f.calls, []);
    f.ready(true);
    await f.monitor.tick();
    assert.deepEqual(f.calls, ['status', 'analyze', 'status', 'telegram']);
    f.calls.length = 0;
    f.advance(5);
    await f.monitor.tick();
    assert.deepEqual(f.calls, ['status', 'telegram']);
    f.calls.length = 0;
    f.advance(25);
    await f.monitor.tick();
    assert.deepEqual(f.calls, ['status', 'analyze', 'status', 'telegram']);
});

test('external timers suppress internal work and leave a truthful status', async () => {
    const f = fixture();
    f.external(true);
    await f.monitor.tick(true);
    assert.deepEqual(f.calls, ['status']);
    assert.match(f.monitor.label(), /serviços externos/);
});

test('does not analyze with incomplete ActivityWatch, still scans consented Telegram', async () => {
    const f = fixture();
    f.aw('incomplete');
    await f.monitor.tick();
    assert.deepEqual(f.calls, ['status', 'telegram']);
    assert.match(f.monitor.label(), /incompleto/);
});

test('pause is persisted, does not interrupt independent collector, and prevents periodic work', async () => {
    const f = fixture();
    f.monitor.setPaused(true);
    await f.monitor.tick(true);
    assert.deepEqual(f.calls, ['status']);
    assert.equal(f.settings.get('paused'), true);
    assert.match(f.monitor.label(), /pausado/);
});

test('busy cycles cannot overlap and quit cancels an owned subprocess', async () => {
    const f = fixture();
    f.hold(true);
    const running = f.monitor.tick();
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(f.monitor.action, 'analyze');
    assert.equal(await f.monitor.tick(true), false);
    f.monitor.stop();
    await running;
    assert.deepEqual(f.calls, ['status', 'analyze']);
    assert.equal(await f.monitor.tick(), false);
});

test('failed probes show an error and recover on the following tick', async () => {
    const f = fixture();
    f.fail(true);
    await f.monitor.tick();
    assert.match(f.monitor.label(), /Verificar/);
    f.fail(false);
    await f.monitor.tick();
    assert.equal(f.monitor.label(), 'Monitoramento ativo');
});
