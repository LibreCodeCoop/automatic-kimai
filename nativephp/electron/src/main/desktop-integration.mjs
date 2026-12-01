import { existsSync, mkdirSync, readFileSync, writeFileSync, unlinkSync } from 'node:fs';
import { join, dirname, delimiter, isAbsolute, win32 } from 'node:path';
import { execFile, spawn } from 'node:child_process';
import { promisify } from 'node:util';

const execute = promisify(execFile);
export const AW_DOWNLOAD = 'https://activitywatch.net/downloads/';
export const AW_AUTOSTART = 'https://docs.activitywatch.net/en/latest/getting-started.html#autostart';

// Only timers/services that actually own a given job suppress that job.
const externalUnits = {
    analyze: ['automatic-kimai-php-shadow', 'automatic-kimai-daily-agent'],
    telegram: ['automatic-kimai-php-telegram-scan', 'automatic-kimai-telegram-scan'],
};

export async function externalMonitoringJobs(platform = process.platform, run = execute) {
    const result = { analyze: false, telegram: false };
    if (platform !== 'linux') return result;
    await Promise.all(Object.entries(externalUnits).map(async ([job, units]) => {
        try {
            await run('systemctl', ['--user', 'is-active', '--quiet',
                ...units.flatMap(unit => [unit + '.timer', unit + '.service'])], { timeout: 2500 });
            result[job] = true;
        } catch (error) {
            // Missing systemd or inactive/not-found units: no active owner.
            // Unexpected failures conservatively yield only the affected job.
            if (!['ENOENT', 1, 3, 4].includes(error.code)) result[job] = true;
        }
    }));
    return result;
}

// Prevent the tray action and first-run flow from starting simultaneous setup.
export class ExclusiveSetup {
    busy = false;
    async run(operation, onChange = () => {}) {
        if (this.busy) return false;
        this.busy = true;
        try {
            onChange();
            await operation();
            return true;
        } finally {
            this.busy = false;
            onChange();
        }
    }
}

// NativePHP's main window has the explicit ID "main". BrowserWindow's
// generic creation event also fires for splash, print and auxiliary windows.
export function onMainWindowCreated(app, handler) {
    app.on('automatic-kimai:native-window-created', (id, window) => {
        if (id === 'main') handler(window);
    });
}

export function isBackgroundLaunch(app, platform = process.platform, argv = process.argv) {
    if (argv.includes('--background')) return true;
    if (platform !== 'darwin') return false;
    try { return app.getLoginItemSettings().wasOpenedAtLogin === true; }
    catch { return false; }
}

export function findActivityWatch(platform = process.platform, env = process.env, home = '', exists = existsSync) {
    const candidates = [];
    if (platform === 'win32') {
        for (const root of [env.LOCALAPPDATA && win32.join(env.LOCALAPPDATA, 'Programs'), env.ProgramFiles, env['ProgramFiles(x86)']]) {
            if (root) candidates.push(win32.join(root, 'ActivityWatch', 'aw-qt.exe'));
        }
    } else if (platform === 'darwin') {
        candidates.push('/Applications/ActivityWatch.app');
        if (home) candidates.push(join(home, 'Applications', 'ActivityWatch.app'));
    } else {
        candidates.push('/usr/bin/aw-qt', '/usr/local/bin/aw-qt');
        if (home) candidates.push(join(home, '.local', 'bin', 'aw-qt'));
        for (const directory of (env.PATH || '').split(delimiter)) {
            if (isAbsolute(directory)) candidates.push(join(directory, 'aw-qt'));
        }
    }
    return candidates.find(candidate => exists(candidate)) || null;
}

export function installationCommand(platform = process.platform, exists = existsSync) {
    if (platform === 'win32') {
        return ['winget.exe', ['install', '--exact', '--id', 'ActivityWatch.ActivityWatch', '--source', 'winget']];
    }
    if (platform === 'darwin') {
        const brew = ['/opt/homebrew/bin/brew', '/usr/local/bin/brew'].find(exists);
        if (brew) return [brew, ['install', '--cask', 'activitywatch']];
    }
    return null;
}

export async function installActivityWatch(platform = process.platform, run = execute) {
    const command = installationCommand(platform);
    if (!command) return false;
    await run(command[0], command[1], { timeout: 600_000, windowsHide: true });
    return true;
}

export async function launchActivityWatch(file, shell, platform = process.platform) {
    if (!file) return false;
    if (platform === 'darwin') return (await shell.openPath(file)) === '';
    return new Promise(resolve => {
        const child = spawn(file, [], { detached: true, stdio: 'ignore', windowsHide: true });
        child.once('error', () => resolve(false));
        child.once('spawn', () => { child.unref(); resolve(true); });
    });
}

// Electron's login API is Windows/macOS only. Linux uses a per-user XDG entry.
export function desktopExec(file) {
    if (!isAbsolute(file) || /[\r\n\0]/.test(file)) throw new Error('Invalid startup executable');
    // Desktop Entry Exec quoting and percent-field escaping (not shell syntax).
    const escaped = file.replace(/[%\\\x22\x60$]/g, char => char === '%' ? '%%' : '\\' + char);
    return '"' + escaped.replace(/\\/g, '\\\\') + '" --background';
}

export function loginSettings(app, platform = process.platform, env = process.env, executable = process.execPath) {
    if (!app.isPackaged) return { supported: false, get: () => false, set: () => {} };
    if (platform !== 'linux') {
        const options = platform === 'win32' ? { args: ['--background'] } : {};
        return {
            supported: true,
            get: () => app.getLoginItemSettings(options).openAtLogin,
            set: enabled => app.setLoginItemSettings({ openAtLogin: enabled, ...options }),
        };
    }
    const root = env.XDG_CONFIG_HOME && isAbsolute(env.XDG_CONFIG_HOME)
        ? env.XDG_CONFIG_HOME : join(app.getPath('home'), '.config');
    const entry = join(root, 'autostart', 'automatic-kimai.desktop');
    const file = env.APPIMAGE || executable;
    const marker = 'X-Automatic-Kimai-Managed=true';
    const managed = () => {
        try { return readFileSync(entry, 'utf8').split('\n').includes(marker); }
        catch { return false; }
    };
    return {
        supported: isAbsolute(file) && existsSync(file),
        get: () => managed(),
        set: enabled => {
            if (existsSync(entry) && !managed()) throw new Error('Existing autostart entry is not managed by Automatic Kimai');
            if (!enabled) {
                if (managed()) unlinkSync(entry);
                return;
            }
            mkdirSync(dirname(entry), { recursive: true, mode: 0o700 });
            writeFileSync(entry, '[Desktop Entry]\nType=Application\nName=Automatic Kimai\nExec=' + desktopExec(file) +
                '\n' + marker + '\n', { mode: 0o600 });
        },
    };
}
