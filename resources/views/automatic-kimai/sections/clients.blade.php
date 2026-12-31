@if(!$profile)
<section><p>Conecte sua conta Kimai para escolher os projetos de cada cliente.</p></section>
@else
<section>
<h2>Projeto de cada cliente</h2>
<p class="muted">Quando uma janela de trabalho mostrar um destes nomes, sites ou repositórios, o período vai para o projeto indicado. O que não corresponder a nenhuma regra continua no projeto padrão.</p>
@forelse($profile->get('client_rules') as $rule)
<div class="source-option">
<div>
<strong>{{ ($rule['name']??'') ?: 'Projeto '.$rule['project_id'] }}</strong>
@if($rule['labels']??[])<p>Nomes: {{ implode(', ',$rule['labels']) }}</p>@endif
@if($rule['hosts']??[])<p>Sites: {{ implode(', ',$rule['hosts']) }}</p>@endif
@if($rule['repos']??[])<p>Repositórios: {{ implode(', ',$rule['repos']) }}</p>@endif
<form method="post" action="{{ route('kimai.clients.delete') }}" class="actions">@csrf
<input type="hidden" name="rule" value="{{ \App\Http\Controllers\ClientRuleController::digest($rule) }}">
<button type="submit" class="secondary">Remover regra</button>
</form>
</div>
</div>
@empty
<p>Nenhuma regra ainda. Tudo o que for reconhecido vai para o projeto padrão.</p>
@endforelse
</section>
<section>
<h2>Adicionar regra</h2>
<form method="post" action="{{ route('kimai.clients.save') }}" data-client-catalog>@csrf
<div class="setup-fields">
<div><label for="client-labels">Nomes do cliente ou do assunto</label><input id="client-labels" name="labels" value="{{ old('labels') }}" placeholder="Clínica Exemplo, Projeto Exemplo"></div>
<div><label for="client-hosts">Sites do cliente</label><input id="client-hosts" name="hosts" value="{{ old('hosts') }}" placeholder="cliente.exemplo.org"></div>
<div><label for="client-repos">Repositórios no GitHub</label><input id="client-repos" name="repos" value="{{ old('repos') }}" placeholder="dono/repositorio"></div>
</div>
<p class="muted">Preencha ao menos um campo e separe vários itens por vírgula. Prefira nomes que só apareçam no trabalho desse cliente.</p>
<p class="muted" data-status role="status">Carregando clientes do Kimai…</p>
<div class="grid">
<div><label for="client-customer">Cliente</label><select id="client-customer" name="customer_id" required></select></div>
<div><label for="client-project">Projeto</label><select id="client-project" name="project_id" required></select></div>
<div><label for="client-activity">Tipo de atividade</label><select id="client-activity" name="activity_id" required></select></div>
</div>
<button type="submit">Salvar regra</button>
</form>
</section>
<section>
<h2>Programas que contam como trabalho</h2>
<form method="post" action="{{ route('kimai.clients.programs') }}">@csrf
@foreach(['editor'=>['Editor de código','VS Code, VSCodium, JetBrains e semelhantes.'],'terminal'=>['Terminal','Terminator, Konsole, GNOME Terminal e semelhantes.']] as $kind=>[$name,$examples])
<div class="source-option">
<input type="checkbox" name="kind_{{ $kind }}" id="kind-{{ $kind }}" value="1" @checked(in_array($kind,$profile->get('work_app_kinds'),true))>
<div><label for="kind-{{ $kind }}">{{ $name }}</label><p>{{ $examples }} Conta como trabalho sempre que estiver em uso, inclusive em tarefas pessoais.</p></div>
</div>
@endforeach
<p class="muted">Aplicativos de IA no desktop são ativados em <a href="{{ route('kimai.home',['view'=>'sources']) }}">Fontes de dados</a> e só contam quando a janela mostra um nome cadastrado.</p>
<button type="submit">Salvar programas</button>
</form>
</section>
@endif
