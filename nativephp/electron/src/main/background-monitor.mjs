// Device-local, read-only monitoring. No renderer can start arbitrary commands.
export class BackgroundMonitor {
    constructor({
        startCommand, externalScheduler, preferences, onChange, isReady = () => true,
        now = Date.now, statusTimeout = 20_000, jobTimeout = 180_000, killGrace = 3_000,
    }) {
        Object.assign(this, { startCommand, externalScheduler, preferences, onChange, isReady, now,
            statusTimeout, jobTimeout, killGrace });
        this.status = { activitywatch: { state: 'unknown' }, configured: false };
        this.last = { analyze: -Infinity, telegram: -Infinity };
        this.paused = preferences.get('paused', false) === true;
        this.externalJobs = { analyze: false, telegram: false };
        this.busy = false;
        this.stopped = false;
        this.children = new Map();
        this.problem = false;
    }
    get external() {
        // The local pause controls remain usable if at least one configured
        // job belongs to this desktop process.
        return this.externalJobs.analyze && (!this.status.telegram || this.externalJobs.telegram);
    }
    get canAnalyze() {
        return !this.externalJobs.analyze && this.status.configured &&
            this.status.activitywatch?.state === 'connected';
    }
    notify() {
        // Failure to repaint a tray must not break collection or cancellation.
        try { this.onChange(); } catch { /* UI may have been destroyed */ }
    }
    start() {
        if (this.timer || this.stopped) return;
        void this.tick();
        this.timer = setInterval(() => void this.tick(), 60_000);
        this.timer.unref?.();
    }
    stop() {
        this.stopped = true;
        clearInterval(this.timer);
        this.timer = null;
        // Real app exit may happen before a grace-period timer can run.
        for (const process of this.children.values()) process.cancel(true);
    }
    setPaused(paused) {
        this.paused = paused;
        this.preferences.set('paused', paused);
        if (paused) {
            for (const [action, process] of this.children) {
                if (action !== 'status') process.cancel();
            }
        }
        this.notify();
        if (!paused) {
            this.last.analyze = this.last.telegram = -Infinity;
            void this.tick();
        }
    }
    command(action) {
        // Don't rely on the child sending close: exit is enough to release
        // ownership, even when a descendant still has an output pipe open.
        if (this.children.has(action)) return Promise.reject(new Error('Previous job is still terminating'));
        return new Promise((resolve, reject) => {
            const child = this.startCommand(action);
            this.action = action;
            let output = '';
            let settled = false, exited = false, released = false;
            let timeout, escalation;
            const finish = (error, value) => {
                if (settled) return;
                settled = true;
                clearTimeout(timeout);
                if (error) reject(error);
                else resolve(value);
            };
            const release = () => {
                if (released) return;
                released = true;
                exited = true;
                clearTimeout(escalation);
                if (this.children.get(action)?.child === child) this.children.delete(action);
            };
            const signal = name => {
                if (!exited) {
                    try { child.kill(name); } catch { /* escalation still runs */ }
                }
            };
            const cancel = (immediate = false, message = 'Monitoring command cancelled') => {
                finish(new Error(message));
                if (exited) { release(); return; }
                if (immediate) {
                    clearTimeout(escalation);
                    signal('SIGKILL');
                } else if (!escalation) {
                    // Install escalation before signaling: test doubles and
                    // fast-exiting processes may emit exit synchronously.
                    escalation = setTimeout(() => signal('SIGKILL'), this.killGrace);
                    escalation.unref?.();
                    signal('SIGTERM');
                }
            };
            this.children.set(action, { child, cancel });
            timeout = setTimeout(() => cancel(false, 'Monitoring command timed out'),
                action === 'status' ? this.statusTimeout : this.jobTimeout);
            child.stdout?.on('data', chunk => {
                if (action !== 'status' || settled) return;
                output += chunk.toString();
                if (output.length > 64_000) cancel(false, 'Monitoring status too large');
            });
            child.stderr?.resume();
            child.once('error', () => {
                // A spawn failure has no PID. A failed signal on a live
                // process must not release its ownership prematurely.
                if (!child.pid) release();
                finish(new Error('Monitoring command failed'));
                if (!exited) cancel();
            });
            child.once('exit', () => {
                // Normal completion still waits for stdout to drain on close.
                // A cancelled child no longer needs output; exit releases it.
                if (settled) release();
                else exited = true;
            });
            child.once('close', code => {
                release();
                if (code !== 0) return finish(new Error('Monitoring command failed'));
                if (action !== 'status') return finish(null, null);
                try { finish(null, JSON.parse(output)); }
                catch { finish(new Error('Invalid monitoring status')); }
            });
            this.notify(); // action is already set, including "analyze".
        });
    }
    async refreshOwnership() {
        this.externalJobs = await this.externalScheduler();
    }
    async tick(force = false) {
        if (this.busy || this.stopped || !this.isReady()) return false;
        this.busy = true;
        this.problem = false;
        let success = true;
        try {
            await this.refreshOwnership();
            if (this.stopped) return false;
            this.status = await this.command('status');
            if (this.stopped || this.paused || !this.status.configured) return false;
            if (this.status.activitywatch?.state === 'connected' &&
                (force || this.now() - this.last.analyze >= 30 * 60_000)) {
                await this.refreshOwnership();
                if (!this.stopped && !this.paused && !this.externalJobs.analyze) {
                    try {
                        await this.command('analyze');
                        this.last.analyze = this.now();
                        if (!this.stopped) this.status = await this.command('status');
                    } catch {
                        success = false;
                        if (!this.paused && !this.stopped) this.problem = true;
                    }
                }
            }
            if (this.status.telegramRecovery === 'failed') success = false;
            if (!this.stopped && !this.paused && this.status.telegram &&
                this.status.telegramRecovery !== 'failed' &&
                this.now() - this.last.telegram >= 5 * 60_000) {
                await this.refreshOwnership();
                if (!this.stopped && !this.paused && !this.externalJobs.telegram) {
                    try {
                        await this.command('telegram');
                        this.last.telegram = this.now();
                    } catch {
                        success = false;
                        if (!this.paused && !this.stopped) this.problem = true;
                    }
                }
            }
            return success;
        } catch {
            if (!this.paused && !this.stopped) this.problem = true;
            return false;
        } finally {
            this.busy = false;
            if (!this.stopped) this.notify();
        }
    }
    label() {
        if (this.status.telegramRecovery === 'failed') return 'Telegram: falha na recuperação local';
        if (this.problem) return 'Verificar monitoramento';
        if (!this.status.configured) return 'Configure a conta Kimai';
        if (this.external) return 'Monitoramento gerenciado por serviços externos';
        if (this.paused) return 'Monitoramento local pausado';
        if (this.busy && this.action === 'analyze') return 'Analisando atividades…';
        if (this.busy && this.action === 'telegram') return 'Coletando Telegram…';
        if (this.status.activitywatch?.state !== 'connected') return 'ActivityWatch indisponível ou incompleto';
        if (this.status.analysisResult === 'failed_retry_next_cycle') return 'Verificar última análise';
        if (this.externalJobs.analyze) return 'Análise externa; Telegram gerenciado pelo desktop';
        if (this.status.telegram && this.externalJobs.telegram) return 'Monitoramento ativo; Telegram externo';
        return 'Monitoramento ativo';
    }
}
