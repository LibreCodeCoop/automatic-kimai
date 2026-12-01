import NativePHP from '#plugin';
import { app, BrowserWindow, shell, ipcMain, Tray, Menu, nativeImage, dialog, autoUpdater as nativeAutoUpdater } from 'electron';
import Store from 'electron-store';
import path from 'path';
import { execFileSync, spawnSync } from 'node:child_process';
import electronUpdater from 'electron-updater';
import { DesktopUpdateManager, UPDATE_CHANNEL, API_URL, RELEASES_URL, isLocalTopFrame } from './updates.mjs';
import { ReleaseAnnouncementTracker, FileReleaseAnnouncementStorage } from './release-announcements.mjs';
import { createSplash } from './splash.js';
import { BackgroundMonitor } from './background-monitor.mjs';
import { AW_DOWNLOAD, AW_AUTOSTART, findActivityWatch, launchActivityWatch, installActivityWatch,
    externalMonitoringJobs, loginSettings, isBackgroundLaunch, ExclusiveSetup, onMainWindowCreated } from './desktop-integration.mjs';
// Inherit User's PATH in Process & ChildProcess
import fixPath from 'fix-path';
fixPath();

// Acquire the lock before the PHP server starts, including on macOS.
const primaryInstance = app.requestSingleInstanceLock();
if (!primaryInstance) app.exit(0);

const buildPath = path.resolve(import.meta.dirname, import.meta.env.MAIN_VITE_NATIVEPHP_BUILD_PATH);
const defaultIcon = path.join(buildPath, 'icon.png');
const certificate = path.join(buildPath, 'cacert.pem');

const executable = process.platform === 'win32' ? 'php.exe' : 'php';
const phpBinary = path.join(buildPath, 'php', executable);
const appPath = path.join(buildPath, 'app');

/**
 * Electron windows have an isolated cookie jar. Open authorized HTTPS links
 * in the operating system browser so Nextcloud Login Flow v2 can use the
 * user's existing signed-in browser session, instead of Electron's session.
 */
function openInDefaultBrowser(rawUrl) {
    try {
        const url = new URL(rawUrl);
        if (url.protocol !== 'https:' || url.username || url.password) {
            return;
        }
        // Never print a Login Flow URL: its path contains a short-lived token.
        void shell.openExternal(url.toString()).catch(() => {});
    } catch (_error) {
        // Do not open arbitrary schemes or malformed destinations.
    }
}

function isAppNavigation(rawUrl) {
    try {
        const url = new URL(rawUrl);
        return url.protocol === 'http:' &&
            (url.hostname === '127.0.0.1' || url.hostname === 'localhost' || url.hostname === '[::1]');
    } catch (_error) {
        return false;
    }
}

// Updates are controlled by Electron's main process. The web page receives
// status only; it cannot choose a feed URL, execute an installer or pass a path.
async function latestStableRelease(url) {
    if (url !== API_URL) throw new Error('Invalid release API URL');
    const response = await fetch(url, {
        headers: {
            Accept: 'application/vnd.github+json',
            'User-Agent': 'Automatic-Kimai-Desktop',
        },
        signal: AbortSignal.timeout(12000),
    });
    if (!response.ok) throw new Error('Release API unavailable');
    return response.json();
}

// Query only the installed official version, never an arbitrary renderer URL.
async function installedReleaseNotes(version) {
    if (typeof version !== 'string' || !/^\d+\.\d+\.\d+$/.test(version)) {
        throw new Error('Invalid installed version');
    }
    const endpoint = API_URL.replace(/\/latest$/, '/tags/v' + version);
    const response = await fetch(endpoint, {
        headers: { Accept: 'application/vnd.github+json', 'User-Agent': 'Automatic-Kimai-Desktop' },
        signal: AbortSignal.timeout(12000),
    });
    if (!response.ok) throw new Error('Release notes unavailable');
    return response.json();
}

function macUpdaterTrusted() {
    if (process.platform !== 'darwin' || !app.isPackaged) return false;
    try {
        // An ad-hoc signature is insufficient: native macOS self-updating
        // requires a valid Developer ID signature and Gatekeeper approval.
        const bundle = path.resolve(app.getAppPath(), '../../..');
        execFileSync('/usr/bin/codesign', ['--verify', '--strict', '--deep', bundle], {
            stdio: 'ignore', timeout: 15000,
        });
        const signed = spawnSync('/usr/bin/codesign', ['--display', '--verbose=4', bundle], {
            encoding: 'utf8', timeout: 15000,
        });
        // codesign prints certificate details to stderr, not stdout.
        const details = (signed.stdout || '') + (signed.stderr || '');
        if (signed.status !== 0 ||
            !/Authority=Developer ID Application:/.test(details) ||
            !/TeamIdentifier=[A-Z0-9]+/.test(details)) return false;
        execFileSync('/usr/sbin/spctl', ['--assess', '--type', 'execute', bundle], {
            stdio: 'ignore', timeout: 15000,
        });
        return true;
    } catch {
        return false;
    }
}

let splashWindow;
let creatingSplash = false;
let updateTimer;
let tray;
let monitor;
let quitting = false;
let mainWindow;
let preferences;
let login;
const activityWatchSetup = new ExclusiveSetup();
let updateClosing = false;
let firstRunPrompt = false;
let closePrompt = false;

function showMainWindow(view) {
    const window = mainWindow;
    if (!window || window.isDestroyed()) return;
    NativePHP.setInitialWindowHidden(false);
    if (view) {
        const port = NativePHP.getAppPort();
        if (Number.isInteger(port) && port > 1023) {
            void window.loadURL('http://127.0.0.1:' + port + '/?view=' + view).catch(() => {});
        }
    }
    if (window.isMinimized()) window.restore();
    window.show();
    window.focus();
}

function stopBackground() {
    quitting = true;
    monitor?.stop();
    if (tray && !tray.isDestroyed()) tray.destroy();
    tray = null;
}

app.on('before-quit', stopBackground);
// Only allow updater-driven window closure when Electron actually begins
// the native install handoff. A failed install request must leave the tray
// and scheduler alive until the app really quits.
nativeAutoUpdater.on('before-quit-for-update', () => { updateClosing = true; });
app.on('second-instance', () => showMainWindow());
app.on('activate', () => showMainWindow());

function activityWatchPath() {
    return findActivityWatch(process.platform, process.env, app.getPath('home'));
}

async function prepareActivityWatch() {
    if (quitting) return;
    return activityWatchSetup.run(runPrepareActivityWatch, refreshTray);
}

async function runPrepareActivityWatch() {
    if (quitting) return;
    const existing = activityWatchPath();
    if (existing) {
        if (!await launchActivityWatch(existing, shell)) await shell.openExternal(AW_DOWNLOAD);
        return;
    }
    const confirmation = await dialog.showMessageBox({
        type: 'question', title: 'ActivityWatch',
        message: 'Instalar ActivityWatch?',
        detail: 'O ActivityWatch registra a janela ativa e a inatividade neste computador. Seus dados permanecem locais. No Windows e no macOS, tentaremos usar o gerenciador de pacotes disponível; nos demais casos, abriremos a página oficial. Você também pode escolher agora não.',
        buttons: ['Instalar', 'Página oficial', 'Agora não'], defaultId: 0, cancelId: 2,
    });
    if (confirmation.response === 2 || quitting) return;
    if (confirmation.response === 1) {
        await shell.openExternal(AW_DOWNLOAD);
        return;
    }
    try {
        const installed = await installActivityWatch();
        if (quitting) return;
        if (!installed) await shell.openExternal(AW_DOWNLOAD);
        else {
            const executable = activityWatchPath();
            if (!executable || !await launchActivityWatch(executable, shell)) {
                await dialog.showMessageBox({ type: 'info', message: 'Abra o ActivityWatch pelo menu do sistema.' });
            }
            await shell.openExternal(AW_AUTOSTART);
        }
    } catch {
        if (!quitting) {
            await dialog.showMessageBox({ type: 'warning', message: 'Não foi possível instalar pelo gerenciador de pacotes. Use a página oficial.' });
            await shell.openExternal(AW_DOWNLOAD);
        }
    }
}

function maybeOfferActivityWatchSetup(aw, executable) {
    // Hold the same guard from the first prompt through installation.
    if (aw !== 'unavailable' || firstRunPrompt || activityWatchSetup.busy ||
        preferences.get('activityWatchSetupOffered', false)) return;
    firstRunPrompt = true;
    preferences.set('activityWatchSetupOffered', true);
    void activityWatchSetup.run(async () => {
        const { response } = await dialog.showMessageBox({
            type: 'info', title: 'Configurar ActivityWatch',
            message: executable ? 'O ActivityWatch está instalado, mas não está respondendo.' : 'O ActivityWatch não foi detectado.',
            detail: 'Ele é necessário para a análise de atividade e inatividade. Você pode configurar agora ou depois, pelo menu da bandeja ou pela página de fontes.',
            buttons: [executable ? 'Abrir ActivityWatch' : 'Configurar ActivityWatch', 'Agora não'],
            defaultId: 0, cancelId: 1,
        });
        if (response === 0 && !quitting) await runPrepareActivityWatch();
    }, refreshTray).catch(() => {});
}

function refreshTray() {
    if (quitting || !monitor) return;
    const status = monitor.status;
    const aw = status.activitywatch?.state;
    const path = aw !== 'connected' ? activityWatchPath() : null;
    if (!tray || tray.isDestroyed()) {
        maybeOfferActivityWatchSetup(aw, path);
        return;
    }
    const awLabel = aw === 'connected' ? 'ActivityWatch conectado' :
        aw === 'incomplete' ? 'ActivityWatch: coleta incompleta' :
        aw === 'unknown' ? 'Verificando ActivityWatch…' :
        path ? 'ActivityWatch instalado, sem conexão' : 'ActivityWatch não detectado';
    const date = status.lastAnalysis && new Date(status.lastAnalysis);
    const last = date && !Number.isNaN(date.getTime()) ?
        date.toLocaleString('pt-BR') : 'ainda não realizada';
    const label = monitor.label();
    const tone = status.telegramRecovery === 'failed' || monitor.problem ? 'warning' :
        monitor.paused ? 'paused' : monitor.external ? 'external' :
        label.startsWith('Monitoramento ativo') ? 'active' : 'warning';
    tray.setImage(statusIcon(tone));
    tray.setToolTip('Automatic Kimai — ' + label);
    let loginEnabled = false;
    try { loginEnabled = login.get(); } catch { /* unavailable in this environment */ }
    const actions = [
        { label, enabled: false },
        { label: awLabel, enabled: false },
        { label: 'Última análise: ' + last, enabled: false },
        { type: 'separator' },
        { label: 'Abrir Automatic Kimai', click: () => showMainWindow() },
        { label: 'Atualizar análise agora', enabled: !monitor.busy && !monitor.paused && monitor.canAnalyze, click: () => void monitor.tick(true) },
        { label: monitor.paused ? 'Retomar monitoramento' : 'Pausar monitoramento', enabled: !monitor.external,
            click: () => monitor.setPaused(!monitor.paused) },
        { label: 'Configurações', click: () => showMainWindow('sources') },
        { label: path ? 'Abrir ActivityWatch' : 'Instalar ActivityWatch', enabled: aw === 'unavailable' && !activityWatchSetup.busy,
            click: () => void prepareActivityWatch().catch(() => {}) },
        { label: 'Configurar início do ActivityWatch', click: () => void shell.openExternal(AW_AUTOSTART).catch(() => {}) },
        { type: 'separator' },
        { label: 'Iniciar Automatic Kimai com o sistema', type: 'checkbox',
            enabled: login.supported, checked: loginEnabled, click: item => {
                try { login.set(item.checked); }
                catch { void dialog.showMessageBox({ type: 'warning', message: 'Não foi possível configurar o início automático.' }); }
                refreshTray();
            } },
        { label: 'Encerrar Automatic Kimai', click: () => app.quit() },
    ];
    tray.setContextMenu(Menu.buildFromTemplate(actions));

    maybeOfferActivityWatchSetup(aw, path);
}

// Use the existing logo and paint only a small state indicator in its corner.
// NativeImage bitmaps are BGRA; no new image dependency or remote resource.
function statusIcon(tone) {
    const size = process.platform === 'win32' ? 24 : 22;
    const image = nativeImage.createFromPath(defaultIcon).resize({ width: size, height: size });
    if (image.isEmpty()) return image;
    const bitmap = image.toBitmap();
    const colors = {
        active: [60, 165, 40], warning: [0, 162, 255],
        paused: [145, 145, 145], external: [220, 130, 50],
    };
    for (let y = size - 9; y < size; y++) {
        for (let x = size - 9; x < size; x++) {
            const distance = (x - (size - 5)) ** 2 + (y - (size - 5)) ** 2;
            if (distance > 16) continue;
            const offset = (y * size + x) * 4;
            const rgb = distance > 10 ? [255, 255, 255] : colors[tone];
            bitmap[offset] = rgb[0]; bitmap[offset + 1] = rgb[1];
            bitmap[offset + 2] = rgb[2]; bitmap[offset + 3] = 255;
        }
    }
    return nativeImage.createFromBitmap(bitmap, { width: size, height: size });
}

function registerMonitoringControls() {
    const guarded = handler => event => {
        if (!isLocalTopFrame(event, NativePHP.getAppPort())) throw new Error('Monitoring request denied');
        return handler();
    };
    const status = () => ({
        label: monitor.label(), paused: monitor.paused, external: monitor.external,
        busy: monitor.busy, canAnalyze: monitor.canAnalyze,
    });
    ipcMain.handle('automatic-kimai:monitor-status', guarded(status));
    ipcMain.handle('automatic-kimai:monitor-pause', guarded(() => {
        if (!monitor.external) monitor.setPaused(true);
        return status();
    }));
    ipcMain.handle('automatic-kimai:monitor-resume', guarded(() => {
        if (!monitor.external) monitor.setPaused(false);
        return status();
    }));
    ipcMain.handle('automatic-kimai:monitor-refresh', guarded(() => {
        if (monitor.canAnalyze && !monitor.paused) void monitor.tick(true);
        return status();
    }));
    ipcMain.handle('automatic-kimai:monitor-quit', guarded(async () => {
        const result = await dialog.showMessageBox({
            type: 'question', message: 'Encerrar Automatic Kimai?',
            detail: 'O ActivityWatch e os serviços externos podem continuar em execução.',
            buttons: ['Encerrar', 'Cancelar'], defaultId: 1, cancelId: 1,
        });
        if (result.response === 0) app.quit();
    }));
}

function setupBackground() {
    preferences = new Store({ name: 'automatic-kimai-monitoring' });
    login = loginSettings(app);
    try {
        const image = statusIcon('warning');
        if (image.isEmpty()) throw new Error('Missing tray icon');
        tray = new Tray(image);
        tray.on('click', () => showMainWindow());
    } catch {
        // On unsupported desktops, do not hide the only accessible window.
        tray = null;
    }
    NativePHP.setInitialWindowHidden(Boolean(tray && isBackgroundLaunch(app)));
    monitor = new BackgroundMonitor({
        startCommand: action => NativePHP.startDesktopMonitoring(action),
        externalScheduler: () => externalMonitoringJobs(),
        preferences,
        isReady: () => Boolean(NativePHP.getAppPort()),
        onChange: refreshTray,
    });
    registerMonitoringControls();
    monitor.start();
    refreshTray();
}

app.whenReady().then(() => {
    try {
        creatingSplash = true;
        splashWindow = createSplash(appPath, import.meta.dirname);
    } catch (error) {
        console.error('Error creating splash screen:', error);
    } finally { creatingSplash = false; }

    // Updates are auxiliary: an unavailable GitHub feed must never prevent
    // NativePHP's local server, scheduler or data collection from starting.
    if (!primaryInstance) return;
    NativePHP.bootstrap(app, defaultIcon, phpBinary, certificate, appPath);
    try { setupBackground(); } catch { console.warn("Desktop monitoring is unavailable."); }
    try {
        const manager = new DesktopUpdateManager({
            app,
            updater: electronUpdater.autoUpdater,
            fetchRelease: latestStableRelease,
            fetchReleaseNotes: installedReleaseNotes,
            releaseAnnouncements: new ReleaseAnnouncementTracker({
                version: app.getVersion(),
                packaged: app.isPackaged,
                storage: new FileReleaseAnnouncementStorage(app.getPath('userData')),
            }),
            openExternal: () => shell.openExternal(RELEASES_URL),
            broadcast: status => {
                if (status.phase === 'error') updateClosing = false;
                for (const window of BrowserWindow.getAllWindows()) {
                    if (!window.isDestroyed()) window.webContents.send(UPDATE_CHANNEL, status);
                }
            },
            platform: process.platform,
            arch: process.arch,
            appPort: () => NativePHP.getAppPort(),
            canUseMacUpdates: macUpdaterTrusted(),
            appImage: Boolean(process.env.APPIMAGE),
        });
        manager.registerIpc(ipcMain);
        // Never download an update in the background; this only checks.
        if (app.isPackaged) {
            const initial = setTimeout(() => void manager.check(), 10000);
            initial.unref?.();
            updateTimer = setInterval(() => void manager.check(), 6 * 60 * 60 * 1000);
            updateTimer.unref?.();
            app.on('before-quit', () => clearInterval(updateTimer));
        }
    } catch {
        console.warn('Desktop updates are unavailable; the application will keep running.');
    }
});

onMainWindowCreated(app, window => {
    mainWindow = window;
    window.on('closed', () => {
        if (mainWindow === window) mainWindow = null;
    });
    window.on('close', event => {
        if (quitting || updateClosing || !tray || tray.isDestroyed()) return;
        event.preventDefault();
        if (!closePrompt && !preferences.get('closeExplained', false)) {
            closePrompt = true;
            const response = dialog.showMessageBoxSync(window, {
                type: 'info', title: 'Automatic Kimai',
                message: 'Continuar em segundo plano?',
                detail: 'A janela será ocultada. Para reabrir, use a bandeja ou o atalho do aplicativo. Para parar o monitoramento interno, escolha Encerrar. O ActivityWatch e serviços externos podem continuar em execução.',
                buttons: ['Continuar em segundo plano', 'Encerrar', 'Cancelar'], defaultId: 0, cancelId: 2,
            });
            if (response === 1) { app.quit(); return; }
            if (response !== 0) { closePrompt = false; return; }
            preferences.set('closeExplained', true);
        }
        window.hide();
    });
});

app.on('browser-window-created', (event, window) => {
    if (creatingSplash || window === splashWindow) return;
    if (window !== splashWindow) {
        window.webContents.setWindowOpenHandler(({ url }) => {
            openInDefaultBrowser(url);
            return { action: 'deny' };
        });
        window.webContents.on('will-navigate', (evt, url) => {
            if (isAppNavigation(url)) return;
            evt.preventDefault();
            openInDefaultBrowser(url);
        });
    }
    if (window !== splashWindow) {
        window.webContents.on('did-navigate', (evt, url) => {
            if (isAppNavigation(url)) {
                if (monitor?.status.activitywatch?.state === 'unknown') void monitor.tick();
                if (splashWindow) {
                    splashWindow.close();
                    splashWindow = null;
                }
            }
        });
    }
});
