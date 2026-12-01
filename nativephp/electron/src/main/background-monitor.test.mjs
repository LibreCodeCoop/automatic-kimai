import test from 'node:test';
import assert from 'node:assert/strict';
import { EventEmitter } from 'node:events';
import { PassThrough } from 'node:stream';
import { BackgroundMonitor } from './background-monitor.mjs';

function fixture(options = {}) {
    let clock = 0, external = { analyze: false, telegram: false }, ready = true, fail = false, hold = false;
    let stubborn = false;
    const labels = [], signals = [];
    let activitywatch = 'connected', telegramRecovery = 'ok';
    const calls = [], settings = new Map();
    const children = [];
    const monitor = new BackgroundMonitor({
        startCommand(action) {
            calls.push(action);
            const child = new EventEmitter();
            child.stdout = new PassThrough();
            child.stderr = new PassThrough();
            child.kill = signal => {
                signals.push(signal);
                if (!stubborn) child.emit('close', 1);
                else if (signal === 'SIGKILL') child.emit('exit', null, signal);
            };
            children.push(child);
            if (!hold || action === 'status') queueMicrotask(() => {
                if (action === 'status') child.stdout.write(JSON.stringify({
                    configured: true, telegram: true, telegramRecovery, activitywatch: { state: activitywatch },
                }));
                child.emit('close', fail ? 1 : 0);
            });
            return child;
        },
        preferences: { get: (key, fallback) => settings.get(key) ?? fallback, set: (key, value) => settings.set(key, value) },
        externalScheduler: async () => typeof external === 'function' ? external() : external,
        onChange() { labels.push(monitor.label()); },
        now: () => clock,
        isReady: () => ready,
        ...options,
    });
    return { monitor, calls, settings, children, labels, signals, stubborn: value => { stubborn = value; }, advance: minutes => { clock += minutes * 60_000; },
        external: value => { external = value; }, ready: value => { ready = value; },
        fail: value => { fail = value; }, hold: value => { hold = value; },
        aw: value => { activitywatch = value; }, recovery: value => { telegramRecovery = value; } };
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
    f.external({ analyze: true, telegram: true });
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


test('an external analysis timer does not suppress local Telegram or vice versa', async () => {
    const f = fixture();
    f.external({ analyze: true, telegram: false });
    await f.monitor.tick(true);
    assert.deepEqual(f.calls, ['status', 'telegram']);
    assert.equal(f.monitor.external, false);
    assert.equal(f.monitor.canAnalyze, false);
    assert.match(f.monitor.label(), /Análise externa/);

    const other = fixture();
    other.external({ analyze: false, telegram: true });
    await other.monitor.tick(true);
    assert.deepEqual(other.calls, ['status', 'analyze', 'status']);
    assert.equal(other.monitor.canAnalyze, true);
    assert.match(other.monitor.label(), /Telegram externo/);
});

test('checks each job ownership again after status and analysis', async () => {
    const f = fixture();
    let queries = 0;
    f.external(() => ({ analyze: false, telegram: ++queries >= 3 }));
    await f.monitor.tick(true);
    assert.deepEqual(f.calls, ['status', 'analyze', 'status']);
    assert.equal(f.monitor.externalJobs.telegram, true);
});

test('notifies after assigning analysis-running action', async () => {
    const f = fixture();
    await f.monitor.tick();
    assert.ok(f.labels.includes('Analisando atividades…'));
    assert.ok(f.labels.includes('Coletando Telegram…'));
});

test('timeout clears busy, escalates ignored SIGTERM and recovers without close event', async () => {
    const f = fixture({ jobTimeout: 25, killGrace: 15 });
    f.hold(true);
    f.stubborn(true);
    await f.monitor.tick();
    assert.equal(f.monitor.busy, false);
    assert.equal(f.monitor.problem, true);
    assert.ok(f.signals.includes('SIGTERM'));
    // The independent Telegram job still gets a chance when analysis stalls.
    assert.ok(f.calls.includes('telegram'));
    await new Promise(resolve => setTimeout(resolve, 40));
    assert.ok(f.signals.includes('SIGKILL'));
    assert.equal(f.monitor.children.size, 0);
    f.hold(false);
    f.stubborn(false);
    f.calls.length = 0;
    await f.monitor.tick();
    assert.deepEqual(f.calls, ['status', 'analyze', 'status', 'telegram']);
    assert.equal(f.monitor.problem, false);
});

test('a still-terminating job cannot be relaunched but unrelated jobs continue', async () => {
    const f = fixture({ jobTimeout: 20, killGrace: 1000 });
    f.hold(true);
    f.stubborn(true);
    // Make Telegram external during first cycle; leave the analysis child
    // alive through its grace period.
    f.external({ analyze: false, telegram: true });
    await f.monitor.tick();
    assert.equal(f.monitor.busy, false);
    assert.equal(f.monitor.children.has('analyze'), true);
    f.hold(false);
    f.external({ analyze: false, telegram: false });
    f.calls.length = 0;
    await f.monitor.tick(true);
    assert.deepEqual(f.calls, ['status', 'telegram']);
    assert.equal(f.monitor.children.has('analyze'), true);
    f.monitor.stop();
    assert.equal(f.monitor.children.size, 0);
});

test('failed Telegram recovery is visible without preventing independent analysis', async () => {
    const f = fixture();
    f.recovery('failed');
    assert.equal(await f.monitor.tick(), false);
    assert.deepEqual(f.calls, ['status', 'analyze', 'status']);
    assert.equal(f.monitor.canAnalyze, true);
    assert.match(f.monitor.label(), /falha na recuperação/);
    f.monitor.setPaused(true);
    assert.match(f.monitor.label(), /falha na recuperação/);
    f.recovery('ok');
    f.monitor.setPaused(false);
    // Resuming starts its own asynchronous tick.
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(f.monitor.label(), 'Monitoramento ativo');
    assert.equal(f.calls.at(-1), 'telegram');
});
