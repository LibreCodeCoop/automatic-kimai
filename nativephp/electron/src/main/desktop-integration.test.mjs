import test from 'node:test';
import assert from 'node:assert/strict';
import { mkdtempSync, mkdirSync, writeFileSync, readFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { hasExternalScheduler, findActivityWatch, installationCommand, loginSettings, desktopExec } from './desktop-integration.mjs';

test('does not invoke systemctl on Windows/macOS, and respects active or enabled Linux timers', async () => {
    const calls = [];
    const run = async (...args) => {
        calls.push(args);
        if (args[1].includes('is-active')) throw Object.assign(new Error(), { code: 3 });
    };
    assert.equal(await hasExternalScheduler('win32', run), false);
    assert.equal(await hasExternalScheduler('darwin', run), false);
    assert.equal(calls.length, 0);
    assert.equal(await hasExternalScheduler('linux', run), true);
    assert.equal(calls.length, 2);
    assert.ok(calls[0][1].includes('automatic-kimai-php-shadow.timer'));
    assert.equal(await hasExternalScheduler('linux', async () => { throw Object.assign(new Error(), { code: 4 }); }), false);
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
