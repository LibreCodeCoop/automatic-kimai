@php
$aiTools=[
    'claude_code'=>[
        'name'=>'Claude Code',
        'surfaces'=>'terminal, extensões de IDE e app desktop',
        'default'=>'~/.claude (ou a variável CLAUDE_CONFIG_DIR)',
        'placeholder'=>'Ex.: /home/usuario/.claude',
    ],
    'gemini_cli'=>[
        'name'=>'Gemini CLI',
        'surfaces'=>'terminal',
        'default'=>'~/.gemini (ou a variável GEMINI_CLI_HOME)',
        'placeholder'=>'Ex.: /home/usuario/.gemini',
    ],
];
$aiStatusLabels=[
    'ok'=>'Leitura concluída','partial'=>'Leitura incompleta (arquivos ilegíveis ou limite atingido); publicações automáticas ficam em revisão',
    'not_found'=>'Pasta de registros não encontrada','unavailable'=>'Falha na leitura',
];
@endphp
<section>
<h2>Assistentes de IA neste computador</h2>
<p class="muted">O Automatic Kimai lê os registros de sessão que o Claude Code e o Gemini CLI já gravam neste computador. Somente horários são guardados: o momento de cada prompt digitado por você e os períodos em que o agente executou. Prompts, respostas, arquivos e nomes de projetos não são copiados.</p>
<div class="notice" role="note">
<strong>Como isso entra na conciliação.</strong> Um prompt digitado é indício de que você estava trabalhando naquele horário, como uma mensagem enviada. O tempo de execução do agente nunca conta como hora trabalhada; períodos que coincidem com ele ficam para a sua revisão. Sessões automatizadas (SDK, pipelines, subagentes) são ignoradas. No Gemini CLI, que não indica se o prompt foi digitado ou enviado por script, só contam conversas com dois ou mais prompts.
</div>
</section>
@foreach($aiTools as $key=>$tool)
@php
$root=$aiAssistants[$key]??['custom'=>null,'logs'=>null,'found'=>false];
$context=$aiAssistantContexts[$key]??[];
$lastStatus=$report['sources'][$key]??null;
@endphp
<section id="ai-{{ $key }}">
<h2>{{ $tool['name'] }}</h2>
<p class="muted">Sessões do {{ $tool['name'] }} no {{ $tool['surfaces'] }}.</p>
@if(!$sources[$key])
<div class="notice"><strong>Fonte desativada.</strong> Os registros do {{ $tool['name'] }} não são lidos. <a href="{{ route('kimai.home',['view'=>'sources']) }}">Ativar em Fontes de dados</a>.</div>
@endif
<dl class="ai-assistant-facts">
<dt>Pasta de registros</dt>
<dd><code>{{ $root['logs'] ?? 'pasta pessoal desconhecida' }}</code>
— {{ $root['found'] ? 'encontrada' : 'não encontrada' }}{{ $root['custom'] ? ' (pasta personalizada)' : ' (padrão)' }}</dd>
<dt>Última análise</dt>
<dd>
@if(is_array($lastStatus))
{{ $aiStatusLabels[$lastStatus['status']??''] ?? 'Sem leitura' }}:
{{ (int)($lastStatus['human_prompts']??0) }} prompt(s) digitado(s),
{{ (int)($lastStatus['agent_runs']??0) }} período(s) de execução do agente,
{{ (int)($lastStatus['sessions_automated']??0) }} sessão(ões) automatizada(s) ignorada(s).
@else
Ainda não incluído em uma análise.
@endif
@if(is_string($context['fetched_at']??null))
<br><small class="muted">Dados lidos em {{ \Illuminate\Support\Carbon::parse($context['fetched_at'])->setTimezone($profile?->get('timezone') ?? 'UTC')->format('d/m/Y H:i') }}.</small>
@endif
</dd>
</dl>
<form method="post" action="{{ route('kimai.ai-assistants.check') }}" class="actions">@csrf
<input type="hidden" name="tool" value="{{ $key }}">
<button type="submit" class="secondary">@include('automatic-kimai.components.icon',['name'=>'refresh-cw']) Verificar últimas 24 h</button>
</form>
<details class="settings-collapsible" @if($root['custom'] || !$root['found']) open @endif>
<summary>Usar outra pasta de configuração</summary>
<form method="post" action="{{ route('kimai.ai-assistants.folder') }}">@csrf
<input type="hidden" name="tool" value="{{ $key }}">
<label for="ai-folder-{{ $key }}">Pasta de configuração do {{ $tool['name'] }}</label>
<input id="ai-folder-{{ $key }}" type="text" name="folder" value="{{ $root['custom'] ?? '' }}" placeholder="{{ $tool['placeholder'] }}" autocomplete="off" spellcheck="false">
<p class="muted">Deixe em branco para usar o padrão: {{ $tool['default'] }}. A pasta vale só para este computador e não entra no backup sincronizado.</p>
<button type="submit">Salvar pasta</button>
</form>
</details>
</section>
@endforeach
