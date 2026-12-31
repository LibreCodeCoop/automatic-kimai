@php
$projectNames=['/'=>'sem cliente definido'];
foreach ($profile?->get('client_rules') ?? [] as $rule) {
    $projectNames[$rule['project_id'].'/'.$rule['activity_id']]=($rule['name']??'') ?: 'Projeto '.$rule['project_id'];
}
$duration=static fn(int $minutes)=>\App\AutomaticKimai\WeeklyCalendar::hours($minutes*60);
$withheld=[
    'session_still_running'=>'aguardando a sessão terminar',
    'insufficient_independent_desktop_evidence'=>'boa parte do período não foi reconhecida como trabalho, ou ele é longo demais',
    'more_than_one_client_in_session'=>'mais de um cliente no mesmo período',
    'client_project_unavailable'=>'o projeto do cliente não está disponível no Kimai',
    'existing_remote_timesheet_overlap'=>'coincide em parte com um lançamento existente',
    'agent_execution_overlap_needs_human_attribution'=>'coincide com execução de agente de IA',
    'agent_telemetry_incomplete'=>'a leitura dos assistentes de IA ficou incompleta',
];
$missingDays=array_values(array_filter($report['days']??[],static fn($day)=>
    ($day['unrecorded']['work_minutes']??0)>=15||($day['unrecorded']['unrecognized_minutes']??0)>=120));
@endphp
@if($missingDays)
<div class="notice" role="alert" id="unrecorded-notice">
<strong>Há períodos fora do Kimai.</strong>
<ul>
@foreach($missingDays as $day)
@php
$missing=$day['unrecorded'];
$reasons=[];
foreach ($day['sessions']??[] as $session) {
    if (!in_array($session['action']??'',['review','hold'],true))continue;
    $reasons[]=substr($session['begin'],11,5).'–'.substr($session['end'],11,5).': '.
        ($withheld[$session['reason']??'']??'precisa da sua revisão');
}
@endphp
<li><strong>{{ \Illuminate\Support\Carbon::parse($day['day'])->format('d/m') }}</strong>:
@if($missing['work_minutes']>0){{ $duration($missing['work_minutes']) }} de trabalho reconhecido sem lançamento
@if(count($missing['by_project'])>1 || isset($projectNames[($missing['by_project'][0]['project_id']??'').'/'.($missing['by_project'][0]['activity_id']??'')]))
({{ implode('; ',array_map(static fn($row)=>($projectNames[$row['project_id'].'/'.$row['activity_id']]??'projeto padrão').' '.$duration($row['minutes']),$missing['by_project'])) }})@endif{{ $missing['unrecognized_minutes']>0?';':'.' }}
@endif
@if($missing['unrecognized_minutes']>0){{ $duration($missing['unrecognized_minutes']) }} de atividade no computador que não foi reconhecida como trabalho.@endif
@if($reasons)<br><small>{{ implode('. ',$reasons) }}.</small>@endif
</li>
@endforeach
</ul>
<p>Lance o que faltar em <a href="{{ route('kimai.home',['view'=>'manual']) }}">Informar horas</a>. Se um trabalho não foi reconhecido, cadastre o nome e o projeto dele em <a href="{{ route('kimai.home',['view'=>'clients']) }}">Clientes e programas</a>.</p>
</div>
@endif
@if($report['unavailable_client_projects']??[])
<div class="notice" role="alert"><strong>Um projeto de cliente não está mais disponível no Kimai.</strong> As horas dele não serão lançadas até você <a href="{{ route('kimai.home',['view'=>'clients']) }}">ajustar a regra</a>.</div>
@endif
