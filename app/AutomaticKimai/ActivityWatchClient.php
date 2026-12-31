<?php
declare(strict_types=1);

namespace App\AutomaticKimai;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;
use SplPriorityQueue;

/**
 * Reads local ActivityWatch; stores only sanitized context (never raw titles,
 * private URLs, message content, passwords or personal browser history).
 */
final class ActivityWatchClient
{
    private string $baseUrl;
    private $request;

    public function __construct(string $baseUrl='http://127.0.0.1:5600', ?callable $request=null)
    {
        $parts=parse_url(rtrim($baseUrl,'/'));
        if (!is_array($parts) || ($parts['scheme']??'')!=='http' ||
            !in_array($parts['host']??null,['127.0.0.1','localhost','::1'],true) ||
            isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) ||
            isset($parts['fragment']) || !in_array($parts['path']??'',['','/'],true)) {
            throw new InvalidArgumentException('ActivityWatch must use local HTTP');
        }
        $this->baseUrl=rtrim($baseUrl,'/').'/api/0';
        $this->request=$request;
    }

    private function get(string $resource,array $query=[],int $timeout=12): array
    {
        if (!str_starts_with($resource,'/buckets/') || str_contains($resource,'..')) {
            throw new InvalidArgumentException('Invalid ActivityWatch route');
        }
        if ($this->request!==null) {
            $response=($this->request)($resource,$query);
            if (!is_array($response)) throw new RuntimeException('ActivityWatch response malformed');
            return $response;
        }
        $url=$this->baseUrl.$resource.($query!==[]?'?'.http_build_query($query):'');
        $handle=curl_init($url);
        if ($handle===false) throw new RuntimeException('ActivityWatch unavailable');
        curl_setopt_array($handle,[
            CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>min(3,$timeout),
            CURLOPT_TIMEOUT=>$timeout,CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_MAXREDIRS=>0,CURLOPT_PROXY=>'',CURLOPT_PROTOCOLS=>CURLPROTO_HTTP,
        ]);
        $body=curl_exec($handle);
        $code=curl_getinfo($handle,CURLINFO_HTTP_CODE);
        curl_close($handle);
        if ($body===false || $code!==200 || strlen((string)$body)>20_000_000) {
            throw new RuntimeException('ActivityWatch unavailable or response invalid');
        }
        try {$out=json_decode($body,true,512,JSON_THROW_ON_ERROR);}
        catch (\Throwable) {throw new RuntimeException('ActivityWatch malformed JSON');}
        if (!is_array($out)) throw new RuntimeException('ActivityWatch invalid JSON shape');
        return $out;
    }

    public function buckets(): array
    {
        return $this->get('/buckets/');
    }

    /**
     * Check collector metadata only: no window titles, URLs or event payloads
     * are returned to the tray. A server alone is not evidence of collection.
     */
    public function health(?DateTimeImmutable $now=null,?LocalStore $store=null): array
    {
        $now=$now??new DateTimeImmutable('now',new DateTimeZone('UTC'));
        try {
            $buckets=$this->get('/buckets/',[],2);
        } catch (\Throwable) {
            return ['state'=>'unavailable','window'=>false,'afk'=>false];
        }
        $fresh=['window'=>false,'afk'=>false];
        try {$state=$store?->read('activitywatch_health_probe.json')??[];}
        catch (\Throwable) {$state=[];}
        $nextState=[];
        $candidates=['window'=>[],'afk'=>[]];
        foreach ($buckets as $name=>$bucket) {
            if (!is_array($bucket))continue;
            $key=match($bucket['type']??null) {
                'currentwindow'=>'window','afkstatus'=>'afk',default=>null,
            };
            if ($key===null||!preg_match('/^[A-Za-z0-9_.-]{1,150}$/D',(string)$name)||
                str_contains((string)$name,'..'))continue;
            $candidates[$key][]=(string)$name;
        }
        foreach ($candidates as $key=>$names) {
            if ($names===[])continue;
            sort($names,SORT_STRING);
            // Retain only a hash of the last successful bucket and a
            // rotating position. This also handles independent rotations
            // whose working window and AFK buckets have different offsets.
            $previous=is_array($state[$key]??null)?$state[$key]:[];
            $count=count($names);
            $offset=is_int($previous['next']??null)?
                max(0,$previous['next'])%$count:intdiv(max(0,$now->getTimestamp()),60)%$count;
            $rotated=array_merge(array_slice($names,$offset),array_slice($names,0,$offset));
            $preferred=[];
            foreach ($names as $name) {
                if (($previous['preferred']??null)===hash('sha256',$name))$preferred[]=$name;
            }
            $probe=array_slice(array_values(array_unique(array_merge($preferred,$rotated))),0,3);
            $nextState[$key]=['next'=>($offset+1)%$count,'preferred'=>null];
            foreach ($probe as $name) {
                if ($fresh[$key])break;
                // Some supported AW versions leave last_updated null even while
                // collecting. Read at most one recent event per eligible bucket.
                try {
                    $rows=$this->get('/buckets/'.rawurlencode((string)$name).'/events',[
                        'start'=>TimeMath::iso($now->modify('-10 minutes')),
                        'end'=>TimeMath::iso($now->modify('+1 minute')),'limit'=>1,
                    ],2);
                    foreach ($rows as $event) {
                        if (!is_array($event)||!is_string($event['timestamp']??null)||
                            !is_numeric($event['duration']??null))continue;
                        $age=$now->getTimestamp()-(new DateTimeImmutable($event['timestamp']))->getTimestamp();
                        $endAge=$age-(float)$event['duration'];
                        if ($age>=-60 && $endAge<=600 && (float)$event['duration']>=0) {
                            $fresh[$key]=true;
                            $nextState[$key]['preferred']=hash('sha256',$name);
                            break;
                        }
                    }
                } catch (\Throwable) {}
            }
        }
        if ($store!==null) {
            try {$store->write('activitywatch_health_probe.json',$nextState);}
            catch (\Throwable) {} // Health remains useful if local storage is unavailable.
        }
        return ['state'=>$fresh['window']&&$fresh['afk']?'connected':'incomplete',...$fresh];
    }

    public function events(string $bucket,DateTimeImmutable $start,DateTimeImmutable $end): array
    {
        if (!preg_match('/^[A-Za-z0-9_.-]{1,150}$/D',$bucket)) {
            throw new InvalidArgumentException('Unsafe bucket ID');
        }
        $raw=$this->get('/buckets/'.rawurlencode($bucket).'/events',[
            'start'=>TimeMath::iso($start),'end'=>TimeMath::iso($end),'limit'=>25000
        ]);
        if (!array_is_list($raw) || count($raw)>=25000) {
            throw new RuntimeException('ActivityWatch events malformed or truncated');
        }
        $output=[];
        foreach ($raw as $event) {
            if (!is_array($event)||!isset($event['timestamp'])||
                !is_numeric($event['duration']??null)||!is_array($event['data']??null)) continue;
            try {
                $a=TimeMath::parse((string)$event['timestamp']);
                $seconds=(float)$event['duration'];
                if ($seconds<=0 || $seconds>=7*86400) continue;
                $b=$a->modify('+'.(int)round($seconds*1_000_000).' microseconds');
                if (TimeMath::ts($a)<TimeMath::ts($start))$a=$start;
                if (TimeMath::ts($b)>TimeMath::ts($end))$b=$end;
                if (TimeMath::ts($a)<TimeMath::ts($b))$output[]=[$a,$b,$event['data']];
            } catch (\Throwable) {continue;}
        }
        usort($output,static fn($a,$b)=>TimeMath::ts($a[0])<=>TimeMath::ts($b[0]));
        return $output;
    }

    public static function safeUrl(mixed $input,array $domains=[]): array
    {
        $parts=is_string($input)?parse_url($input):false;
        if ($parts===false || !is_array($parts) ||
            ($parts['scheme']??null)!=='https' || empty($parts['host']) ||
            isset($parts['user']) || isset($parts['pass'])) return ['','other'];
        $host=strtolower((string)$parts['host']);
        if (in_array($host,['chatgpt.com','chat.openai.com'],true))return ['https://chatgpt.com','chat'];
        if (in_array($host,['claude.ai','www.claude.ai'],true))return ['https://claude.ai','chat'];
        if ($host==='gemini.google.com')return ['https://gemini.google.com','chat'];
        if (in_array($host,['slides.com','www.slides.com'],true))return ['https://slides.com','work_site'];
        if ($host==='github.com') {
            $segments=array_values(array_filter(explode('/',$parts['path']??''),'strlen'));
            if (count($segments)>=2 &&
                preg_match('/^[A-Za-z0-9_.-]{1,100}$/D',$segments[0]) &&
                preg_match('/^[A-Za-z0-9_.-]{1,100}$/D',$segments[1]) &&
                !in_array($segments[0],['.','..'],true) &&
                !in_array($segments[1],['.','..'],true)) {
                $path=$segments[0].'/'.$segments[1];
                if (count($segments)>=4 && in_array($segments[2],['pull','issues'],true) &&
                    ctype_digit((string)$segments[3])) {
                    $path.='/'.$segments[2].'/'.substr($segments[3],0,8);
                }
                return ['https://github.com/'.$path,'github'];
            }
        }
        // After GitHub, whose repository must survive an approved github.com.
        if (in_array($host,$domains,true))return ['https://'.$host,'work_site'];
        return ['','other'];
    }

    private static function bestAt(array &$state,float $moment): ?array
    {
        /** @var SplPriorityQueue $heap */
        $heap=$state['heap'];
        while ($state['index']<count($state['events']) &&
            TimeMath::ts($state['events'][$state['index']][0])<=$moment) {
            $index=$state['index'];
            $span=$state['events'][$index];
            $heap->insert($span,[TimeMath::ts($span[0]),$index]);
            $state['index']++;
        }
        while (!$heap->isEmpty()) {
            $entry=$heap->top();
            if (TimeMath::ts($entry[1])>$moment)return $entry;
            $heap->extract();
        }
        return null;
    }

    public function collect(DateTimeImmutable $start,DateTimeImmutable $end,array $domains=[],
                            ?Profile $profile=null,array $sources=[]): array
    {
        if (TimeMath::ts($start)>=TimeMath::ts($end)) {
            throw new InvalidArgumentException('ActivityWatch range must increase');
        }
        $topics=$profile?->workLabels()??[];
        $clientLabels=$profile===null?[]:ClientRules::values($profile->get('client_rules'),'labels');
        $workApps=$profile?->get('work_app_kinds')??[];
        $telegramTitles=$profile!==null&&($sources['telegram']??false)?
            WorkContextMatcher::telegramTitles($profile):[];
        $telegramScope=$telegramTitles!==[]?WorkContextMatcher::telegramScope($profile):null;
        $source=$this->buckets();
        $data=['window'=>[],'afk'=>[],'web'=>[]];$counts=[];$browser=false;
        foreach ($source as $name=>$metadata) {
            if (!is_array($metadata))continue;
            $kind=strtolower((string)($metadata['type']??''));
            if ($kind==='currentwindow')$key='window';
            elseif ($kind==='afkstatus')$key='afk';
            elseif (str_starts_with($kind,'web.tab.')) {$key='web';$browser=true;}
            else continue;
            $events=$this->events((string)$name,$start,$end);
            $data[$key]=array_merge($data[$key],$events);
            $counts[$name]=count($events);
        }
        if (!$data['window'] || !$data['afk']) throw new RuntimeException('AW window/AFK watcher unavailable');
        $times=[];
        foreach ($data as $list) {
            foreach ($list as [$a,$b]) {
                $times[(string)TimeMath::ts($a)]=$a;
                $times[(string)TimeMath::ts($b)]=$b;
            }
        }
        $times=array_values($times);
        usort($times,static fn($a,$b)=>TimeMath::ts($a)<=>TimeMath::ts($b));
        if (count($times)>100000) throw new RuntimeException('AW event boundary limit exceeded');
        $states=[];
        foreach ($data as $key=>$events) {
            usort($events,static fn($a,$b)=>TimeMath::ts($a[0])<=>TimeMath::ts($b[0]));
            $heap=new SplPriorityQueue();
            $heap->setExtractFlags(SplPriorityQueue::EXTR_DATA);
            $states[$key]=['events'=>$events,'index'=>0,'heap'=>$heap];
        }
        $out=[];
        for($i=1;$i<count($times);$i++) {
            $a=$times[$i-1];$b=$times[$i];
            if (TimeMath::seconds($a,$b)<1)continue;
            $mid=(TimeMath::ts($a)+TimeMath::ts($b))/2;
            $window=self::bestAt($states['window'],$mid);
            if ($window===null)continue;
            $afk=self::bestAt($states['afk'],$mid);
            $status=$afk[2]['status']??null;
            $known=in_array($status,['afk','not-afk'],true);
            $inactive=$status==='afk';
            $app=substr((string)($window[2]['app']??'unknown'),0,100);
            $isBrowser=false;
            foreach (['firefox','chrome','chromium','edge','brave','safari','vivaldi','zen'] as $browserName) {
                if (stripos($app,$browserName)!==false){$isBrowser=true;break;}
            }
            $web=$isBrowser?self::bestAt($states['web'],$mid):null;
            $private=$web!==null && !empty($web[2]['incognito']??$web[2]['private']??false);
            [$safe,$kind]=$web!==null?self::safeUrl($web[2]['url']??'',$domains):['','none'];
            if ($inactive||$private){$safe='';$kind='none';}
            $chat=null;$messenger=null;
            if ($kind==='chat'&&!$inactive&&$known) {
                $parts=parse_url((string)($web[2]['url']??''));
                $path=is_array($parts)?($parts['path']??''):'';
                $fingerprint=preg_match('#^/(?:c|chat|app)/([A-Za-z0-9-]{8,150})$#D',$path,$m) ?
                    substr(hash('sha256',$m[1]),0,20):null;
                $appContext=match(true) {
                    str_ends_with($safe,'chatgpt.com')=>'chatgpt',
                    str_ends_with($safe,'gemini.google.com')=>'gemini_browser',
                    default=>'claude_browser',
                };
                $enabled=$sources[$appContext==='chatgpt'?'chatgpt_browser':$appContext]??false;
                $chat=[
                    'app_context'=>$appContext,
                    'conversation_fingerprint'=>$fingerprint,
                    'topic_hints'=>$enabled?WorkContextMatcher::topics($web[2]['title']??null,$topics):[],
                    'contains_message_text'=>false
                ];
            }
            if (!$inactive&&$known&&!$private&&$telegramTitles!==[]) {
                $messenger=WorkContextMatcher::telegram($app,$window[2]['title']??null,$telegramTitles);
                if ($messenger!==null)$messenger['scope_digest']=$telegramScope;
            }
            $desktop=null;$clients=[];
            if (!$inactive&&$known&&!$private) {
                $appKind=DesktopApps::kind($app);
                $title=($isBrowser?$web[2]['title']??null:$window[2]['title']??null);
                if ($appKind==='ai_desktop'&&($sources['ai_desktop']??false)) {
                    $desktop=['app_context'=>$appKind,
                        'topic_hints'=>WorkContextMatcher::topics($title,$topics)];
                }
                // A client name is looked up only in contexts already
                // consulted as work; other titles are never inspected.
                if ($desktop!==null||in_array($appKind,$workApps,true)||
                    in_array($kind,['github','work_site','internal_domain'],true)) {
                    $clients=WorkContextMatcher::topics($title,$clientLabels);
                }
            }
            $event=[
                'start'=>TimeMath::iso($a),'end'=>TimeMath::iso($b),
                'app'=>$app,'url_kind'=>$kind,'url'=>$safe,'afk'=>$inactive,
                'idle_status_known'=>$known,'private'=>$private,
                'source'=>'activitywatch','chat_context'=>$chat,
                'messenger_hint'=>$messenger,'afk_reading_hint'=>null,'talk_context'=>null,
                'desktop_context'=>$desktop,'client_labels'=>$clients,
            ];
            $last=count($out)-1;
            $merge=$last>=0&&$out[$last]['end']===$event['start'];
            if ($merge) {
                foreach ($event as $key=>$value) {
                    if ($key==='start'||$key==='end')continue;
                    if ($out[$last][$key]!==$value){$merge=false;break;}
                }
            }
            if ($merge)$out[$last]['end']=$event['end'];
            else $out[]=$event;
        }
        $filtered=[];
        foreach ($out as $event) {
            $a=TimeMath::parse($event['start']);$b=TimeMath::parse($event['end']);
            $seconds=TimeMath::seconds($a,$b);
            // Match the original Python ActivityWatch collector: merge first,
            // then discard transient <5-second fragments that are not stable
            // evidence of an ongoing foreground activity.
            if ($seconds<5)continue;
            $event['observed_seconds']=$seconds;
            $event['source_id']=substr(hash('sha256',implode('|',[
                $event['start'],$event['end'],$event['app'],$event['url_kind'],
                $event['afk']?'True':'False',$event['private']?'True':'False',
            ])),0,20);
            $filtered[]=$event;
        }
        return [$filtered,[
            'buckets_seen'=>count($source),'active_buckets'=>$counts,
            'window_events'=>count($data['window']),'afk_events'=>count($data['afk']),
            'browser_events'=>count($data['web']),'sanitized_blocks'=>count($filtered),
            'browser_extension_detected'=>$browser,
        ]];
    }
}
