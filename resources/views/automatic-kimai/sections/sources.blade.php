@if($hiddenConnection)
<div class="notice" role="status">
<strong>{{ $hiddenConnection }} não está habilitado.</strong> Ative a fonte correspondente abaixo para que a configuração apareça no menu.
</div>
@endif
<section>
<h2>Escolha quais dados serão usados</h2>
<div id="desktop-monitoring" hidden>
<h3>Monitoramento em segundo plano</h3>
<p id="desktop-monitor-label" role="status" aria-live="polite"></p>
<div class="actions">
<button type="button" id="desktop-monitor-toggle">Pausar monitoramento</button>
<button type="button" id="desktop-monitor-refresh">Atualizar análise agora</button>
<button type="button" id="desktop-monitor-quit">Encerrar Automatic Kimai</button>
</div>
<p class="muted">O ActivityWatch e serviços externos podem continuar em execução.</p>
</div>
<p class="muted">Essas opções controlam a coleta e também quais conexões são exibidas no aplicativo. Uma fonte habilitada sem credenciais não coleta dados até ser autenticada.</p>
<form method="post" action="{{route('kimai.sources')}}">@csrf
<div class="source-category">
<h3>Atividade neste computador</h3>
<div class="source-option">
<input type="checkbox" checked disabled id="source-activitywatch" aria-describedby="aw-hint">
<div><label for="source-activitywatch">ActivityWatch</label><p id="aw-hint">Atividade e inatividade local — necessária para identificar períodos observados.</p>
<p id="aw-health" data-status-url="{{route('kimai.activitywatch-status')}}" role="status" aria-live="polite">Verificando os coletores…</p>
<p><a href="https://activitywatch.net/downloads/" target="_blank" rel="noopener noreferrer">Instalar ActivityWatch</a> · <a href="https://docs.activitywatch.net/en/latest/getting-started.html#autostart" target="_blank" rel="noopener noreferrer">Configurar início com o sistema</a></p></div>
</div>
<div class="source-option">
<input type="checkbox" name="source_chatgpt_browser" id="source-chatgpt_browser" value="1" @checked($sources['chatgpt_browser'])>
<div><label for="source-chatgpt_browser">ChatGPT no navegador</label><p>Categoria da aba aberta, sem coletar o conteúdo da conversa.</p></div>
</div>
<div class="source-option">
<input type="checkbox" name="source_claude_browser" id="source-claude_browser" value="1" @checked($sources['claude_browser'])>
<div><label for="source-claude_browser">Claude no navegador</label><p>Categoria da aba aberta, sem coletar o conteúdo da conversa.</p></div>
</div>
<div class="source-option">
<input type="checkbox" name="source_gemini_browser" id="source-gemini_browser" value="1" @checked($sources['gemini_browser'])>
<div><label for="source-gemini_browser">Gemini no navegador</label><p>Categoria da aba aberta, sem coletar o conteúdo da conversa.</p></div>
</div>
</div>
<div class="source-category">
<h3>Assistentes de IA neste computador</h3>
<div class="source-option">
<input type="checkbox" name="source_ai_desktop" id="source-ai_desktop" value="1" @checked($sources['ai_desktop'])>
<div><label for="source-ai_desktop">Aplicativos de IA no desktop</label><p>Claude e ChatGPT instalados no computador. O título da janela é comparado com os assuntos e clientes cadastrados; só o nome que coincidir é guardado, e só então o período conta como trabalho.</p></div>
</div>
<div class="source-option">
<input type="checkbox" name="source_claude_code" id="source-claude_code" value="1" @checked($sources['claude_code'])>
<div><label for="source-claude_code">Claude Code</label><p>Lê os registros locais de sessão do Claude Code (terminal, IDE e app desktop) e guarda apenas os horários dos prompts digitados e dos períodos em que o agente executou. Não copia prompts, respostas, arquivos ou nomes de projetos. Sessões automatizadas (SDK, pipelines, subagentes) são ignoradas.</p></div>
</div>
<div class="source-option">
<input type="checkbox" name="source_gemini_cli" id="source-gemini_cli" value="1" @checked($sources['gemini_cli'])>
<div><label for="source-gemini_cli">Gemini CLI</label><p>Lê os registros locais de sessão do Gemini CLI com as mesmas restrições: somente horários de prompts e de execução do agente. Conversas de um único prompt (como <code>gemini -p</code> em scripts) são ignoradas.</p></div>
</div>
<p class="muted">Execução de agente nunca conta como hora trabalhada; períodos sobrepostos ficam para revisão humana.</p>
@if($connectionVisibility['ai_assistants'])
<p class="source-connection">@include('automatic-kimai.components.icon',['name'=>'bot'])
<a href="{{route('kimai.home',['view'=>'ai_assistants'])}}">Ver pastas e última leitura dos assistentes</a></p>
@endif
</div>
<div class="source-category">
<h3>Nextcloud</h3>
<div class="source-option">
<input type="checkbox" name="source_nextcloud_calendar" id="source-nextcloud_calendar" value="1" @checked($sources['nextcloud_calendar'])>
<div><label for="source-nextcloud_calendar">Agenda</label><p>Horários previstos de compromissos. Não comprova presença.</p></div>
</div>
<div class="source-option">
<input type="checkbox" name="source_nextcloud_talk" id="source-nextcloud_talk" value="1" @checked($sources['nextcloud_talk'])>
<div><label for="source-nextcloud_talk">Talk</label><p>Metadados de ações próprias, sem conteúdo de mensagens.</p></div>
</div>
<div class="source-option">
<input type="checkbox" name="source_nextcloud_activity" id="source-nextcloud_activity" value="1" @checked($sources['nextcloud_activity'])>
<div><label for="source-nextcloud_activity">Activity</label><p>Atividades da própria conta Nextcloud; sem caminhos e nomes de arquivos.</p></div>
</div>
<div class="source-option">
<input type="checkbox" name="source_nextcloud_mail" id="source-nextcloud_mail" value="1" @checked($sources['nextcloud_mail'])>
<div><label for="source-nextcloud_mail">Mail</label><p>Horários de e-mails enviados no app Mail; sem persistir conteúdo ou destinatários.</p></div>
</div>
@if($connectionVisibility['nextcloud'])
<p class="source-connection">@include('automatic-kimai.components.icon',['name'=>'link-2'])
<a href="{{route('kimai.home',['view'=>'nextcloud'])}}">{{ !empty($creds['NEXTCLOUD_APP_PASSWORD']) ? 'Ver conexão Nextcloud' : 'Conectar Nextcloud' }}</a></p>
@endif
</div>
<div class="source-category">
<h3>Outros serviços</h3>
<div class="source-option">
<input type="checkbox" name="source_github" id="source-github" value="1" @checked($sources['github'])>
<div><label for="source-github">GitHub</label><p>Metadados de eventos e atividades técnicas.</p>
@if($connectionVisibility['github'])<p class="source-connection"><a href="{{route('kimai.home',['view'=>'github'])}}">{{ !empty($creds['GITHUB_TOKEN']) ? 'Ver conexão GitHub' : 'Configurar GitHub' }}</a></p>@endif</div>
</div>
<div class="source-option">
<input type="checkbox" name="source_telegram_setup" id="source-telegram_setup" value="1" @checked($sources['telegram_setup'])>
<div><label for="source-telegram_setup">Telegram</label><p>Exibe a conexão para autorizar somente conversas profissionais. A coleta só começa após autenticação QR/2FA e confirmação de ativação.</p>
@if($connectionVisibility['telegram'])<p class="source-connection"><a href="{{route('kimai.home',['view'=>'telegram'])}}">{{ $sources['telegram'] ? 'Ver Telegram conectado' : 'Configurar Telegram' }}</a></p>@endif</div>
</div>
</div>
<button type="submit">@include('automatic-kimai.components.icon',['name'=>'check']) Salvar fontes de dados</button>
</form>
<p class="muted">Desativar uma fonte interrompe sua leitura e oculta a conexão, mas não revoga automaticamente as credenciais já autorizadas no serviço externo.</p>
</section>

<script>
(() => {
    const native=window.AutomaticKimaiMonitoring;
    if (native) {
        const section=document.getElementById('desktop-monitoring');
        const status=document.getElementById('desktop-monitor-label');
        const toggle=document.getElementById('desktop-monitor-toggle');
        const refresh=document.getElementById('desktop-monitor-refresh');
        const quit=document.getElementById('desktop-monitor-quit');
        let paused=false;
        const update=value => {
            if (!value) return;
            section.hidden=false;
            paused=value.paused;
            status.textContent=value.label;
            toggle.textContent=paused?'Retomar monitoramento':'Pausar monitoramento';
            toggle.disabled=value.external;
            refresh.disabled=value.external||paused||value.busy||!value.canAnalyze;
        };
        const load=()=>native.status().then(update).catch(()=>{});
        toggle.addEventListener('click',()=> (paused?native.resume():native.pause()).then(update).catch(load));
        refresh.addEventListener('click',()=>native.refresh().then(update).catch(load));
        quit.addEventListener('click',()=>native.quit().catch(()=>{}));
        void load();
        const timer=setInterval(load,5000);
        window.addEventListener('pagehide',()=>clearInterval(timer),{once:true});
    }
    const label=document.getElementById('aw-health');
    if (!label) return;
    const messages={
        connected:'Conectado — janela e inatividade em coleta.',
        incomplete:'Servidor conectado, mas a coleta de janela ou inatividade está incompleta.',
        unavailable:'Não foi possível conectar. Instale ou abra o ActivityWatch.',
    };
    fetch(label.dataset.statusUrl, {cache:'no-store',signal:AbortSignal.timeout(15000)})
        .then(response => { if (!response.ok) throw new Error('Unavailable'); return response.json(); })
        .then(status => { label.textContent=messages[status.state] ?? messages.unavailable; })
        .catch(() => { label.textContent=messages.unavailable; });
})();
</script>
