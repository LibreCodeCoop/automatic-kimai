import test from 'node:test';
import assert from 'node:assert/strict';
import { mkdtempSync, mkdirSync, writeFileSync, readFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { EventEmitter } from 'node:events';
import { join } from 'node:path';
import { externalMonitoringJobs, findActivityWatch, installationCommand, loginSettings, desktopExec, isBackgroundLaunch, ExclusiveSetup, onMainWindowCreated } from './desktop-integration.mjs';

test('checks active external ownership separately and ignores audio/publisher-only timers', async () => {
    const calls = [];
    const run = async (...args) => {
        calls.push(args);
        if (!args[1].includes('automatic-kimai-php-shadow.timer')) throw Object.assign(new Error(), { code: 3 });
    };
    const none = { analyze: false, telegram: false };
    assert.deepEqual(await externalMonitoringJobs('win32', run), none);
    assert.deepEqual(await externalMonitoringJobs('darwin', run), none);
    assert.equal(calls.length, 0);
    assert.deepEqual(await externalMonitoringJobs('linux', run), { analyze: true, telegram: false });
    assert.equal(calls.length, 2);
    for (const [, args] of calls) {
        assert.ok(args.includes('is-active'));
        assert.ok(!args.includes('is-enabled'));
        assert.ok(!args.some(arg => /audio|approved-publisher/.test(arg)));
    }
    assert.deepEqual(await externalMonitoringJobs('linux', async () => { throw Object.assign(new Error(), { code: 4 }); }), none);
    assert.deepEqual(await externalMonitoringJobs('linux', async (_, args) => {
        if (!args.includes('automatic-kimai-php-telegram-scan.service')) throw Object.assign(new Error(), { code: 3 });
    }), { analyze: false, telegram: true });
});

test('finds known Windows installations and uses fixed package manager arguments', () => {
    const file = 'C:\\Users\\fixture\\AppData\\Local\\Programs\\ActivityWatch\\aw-qt.exe';
    assert.equal(findActivityWatch('win32', { LOCALAPPDATA: 'C:\\Users\\fixture\\AppData\\Local' }, '', p => p === file), file);
    assert.deepEqual(installationCommand('win32'), ['winget.exe', ['install', '--exact', '--id', 'ActivityWatch.ActivityWatch', '--source', 'winget']]);
    assert.deepEqual(installationCommand('darwin', p => p === '/opt/homebrew/bin/brew'), ['/opt/homebrew/bin/brew', ['install', '--cask', 'activitywatch']]);
    assert.equal(installationCommand('linux'), null);
});

test('Linux autostart uses persistent AppImage path and will not overwrite unrelated entries', () => {
    const root = mkdtempSync(join(tmpdir(), 'kimai-autostart-'));
    try {
        const appImage = join(root, 'Automatic Kimai.AppImage');
        writeFileSync(appImage, '');
        const app = { isPackaged: true, getPath: () => root };
        const login = loginSettings(app, 'linux', { XDG_CONFIG_HOME: root, APPIMAGE: appImage }, '/tmp/mount/app');
        const entry = join(root, 'autostart', 'automatic-kimai.desktop');
        assert.equal(login.get(), false);
        login.set(true);
        assert.equal(login.get(), true);
        assert.ok(readFileSync(entry, 'utf8').includes('Exec="' + appImage + '" --background'));
        login.set(false);
        assert.equal(login.get(), false);
        writeFileSync(entry, 'unrelated');
        assert.throws(() => login.set(true));
        assert.equal(readFileSync(entry, 'utf8'), 'unrelated');
        assert.throws(() => desktopExec('relative'));
        assert.throws(() => desktopExec('/tmp/foo\nbar'));
        assert.match(desktopExec('/tmp/100% app'), /100%% app/);
    } finally { rmSync(root, { recursive: true, force: true }); }
});

test('Windows/macOS delegate login items to Electron and do not persist developer executables', () => {
    let enabled = false;
    const app = { isPackaged: true, getLoginItemSettings: () => ({ openAtLogin: enabled }),
        setLoginItemSettings: value => { enabled = value.openAtLogin; assert.deepEqual(value.args, ['--background']); } };
    const login = loginSettings(app, 'win32');
    login.set(true);
    assert.equal(login.get(), true);
    assert.equal(loginSettings({ ...app, isPackaged: false }, 'win32').supported, false);
});


test('macOS login launches use wasOpenedAtLogin and do not pass Windows-only args', () => {
    let enabled = false;
    const app = {
        isPackaged: true,
        getLoginItemSettings: options => {
            assert.ok(!options?.args);
            return { openAtLogin: enabled, wasOpenedAtLogin: true };
        },
        setLoginItemSettings: options => {
            assert.ok(!options.args);
            enabled = options.openAtLogin;
        },
    };
    assert.equal(isBackgroundLaunch(app, 'darwin', []), true);
    assert.equal(isBackgroundLaunch(app, 'win32', []), false);
    assert.equal(isBackgroundLaunch(app, 'linux', ['--background']), true);
    assert.equal(isBackgroundLaunch({ getLoginItemSettings: () => { throw new Error(); } }, 'darwin', []), false);
    const login = loginSettings(app, 'darwin');
    login.set(true);
    assert.equal(login.get(), true);
});

test('one setup flow owns all dialogs and installation until it settles', async () => {
    const setup = new ExclusiveSetup();
    let finish, started = 0;
    const states = [];
    const first = setup.run(async () => {
        started++;
        await new Promise(resolve => { finish = resolve; });
    }, () => states.push(setup.busy));
    assert.equal(setup.busy, true);
    assert.equal(await setup.run(async () => { started++; }), false);
    assert.equal(started, 1);
    finish();
    assert.equal(await first, true);
    assert.deepEqual(states, [true, false]);
    await assert.rejects(setup.run(async () => { throw new Error('dialog failed'); }));
    assert.equal(setup.busy, false);
    assert.equal(await setup.run(async () => { started++; }), true);
    assert.equal(started, 2);
});

test('only the explicitly identified native main window receives tray close behavior', () => {
    const app = new EventEmitter();
    const bound = [];
    const main = { id: 'main' }, print = { id: 'print' }, aux = { id: 'aux' };
    onMainWindowCreated(app, window => bound.push(window));
    app.emit('browser-window-created', {}, print);
    app.emit('automatic-kimai:native-window-created', 'aux', aux);
    app.emit('automatic-kimai:native-window-created', 'main', main);
    app.emit('browser-window-created', {}, print);
    assert.deepEqual(bound, [main]);
});
