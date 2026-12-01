// Device-local, read-only monitoring. No renderer can start arbitrary commands.
export class BackgroundMonitor {
    constructor({ startCommand, externalScheduler, preferences, onChange, isReady = () => true, now = Date.now }) {
        Object.assign(this, { startCommand, externalScheduler, preferences, onChange, isReady, now });
        this.status = { activitywatch: { state: 'unknown' }, configured: false };
        this.last = { analyze: -Infinity, telegram: -Infinity };
        this.paused = preferences.get('paused', false) === true;
        this.external = false;
        this.busy = false;
        this.stopped = false;
        this.child = null;
        this.problem = false;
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
        this.child?.kill();
    }
    setPaused(paused) {
        this.paused = paused;
        this.preferences.set('paused', paused);
        if (paused && this.action !== 'status') this.child?.kill();
        this.onChange();
        if (!paused) {
            this.last.analyze = this.last.telegram = -Infinity;
            void this.tick();
        }
    }
    command(action) {
        return new Promise((resolve, reject) => {
            const child = this.startCommand(action);
            this.child = child;
            this.action = action;
            let output = '';
            let settled = false;
            let timeout;
            const finish = (error, value) => {
                if (settled) return;
                settled = true;
                clearTimeout(timeout);
                if (this.child === child) this.child = null;
                if (error) reject(error);
                else resolve(value);
            };
            // Keep the process tracked until it exits, even after requesting termination.
            timeout = setTimeout(() => child.kill(), action === 'status' ? 20_000 : 180_000);
            child.stdout?.on('data', chunk => {
                if (action !== 'status') return;
                output += chunk.toString();
                if (output.length > 64_000) child.kill();
            });
            child.stderr?.resume();
            child.once('error', () => finish(new Error('Monitoring command failed')));
            child.once('close', code => {
                if (code !== 0) return finish(new Error('Monitoring command failed'));
                if (action !== 'status') return finish(null, null);
                try { finish(null, JSON.parse(output)); }
                catch { finish(new Error('Invalid monitoring status')); }
            });
        });
    }
    async tick(force = false) {
        if (this.busy || this.stopped || !this.isReady()) return false;
        this.busy = true;
        this.problem = false;
        try {
            this.external = await this.externalScheduler();
            if (this.stopped) return false;
            this.status = await this.command('status');
            if (this.stopped || this.external || this.paused || !this.status.configured) return false;
            if (this.status.activitywatch?.state === 'connected' &&
                (force || this.now() - this.last.analyze >= 30 * 60_000)) {
                this.last.analyze = this.now();
                this.onChange();
                await this.command('analyze');
                if (!this.stopped) this.status = await this.command('status');
            }
            if (!this.stopped && !this.paused && this.status.telegram &&
                this.now() - this.last.telegram >= 5 * 60_000) {
                this.last.telegram = this.now();
                await this.command('telegram');
            }
            this.problem = false;
            return true;
        } catch {
            if (!this.paused && !this.stopped) this.problem = true;
            return false;
        } finally {
            this.busy = false;
            if (!this.stopped) this.onChange();
        }
    }
    label() {
        if (this.external) return 'Monitoramento gerenciado por serviços externos';
        if (this.paused) return 'Monitoramento pausado';
        if (this.problem) return 'Verificar monitoramento';
        if (!this.status.configured) return 'Configure a conta Kimai';
        if (this.status.activitywatch?.state !== 'connected') return 'ActivityWatch indisponível ou incompleto';
        if (this.busy && this.action === 'analyze') return 'Analisando atividades…';
        if (this.status.analysisResult === 'failed_retry_next_cycle') return 'Verificar última análise';
        return 'Monitoramento ativo';
    }
}
