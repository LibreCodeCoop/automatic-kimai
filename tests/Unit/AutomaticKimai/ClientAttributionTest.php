<?php
declare(strict_types=1);

namespace Tests\Unit\AutomaticKimai;

use App\AutomaticKimai\ActivityWatchClient;
use App\AutomaticKimai\ClientRules;
use App\AutomaticKimai\Coverage;
use App\AutomaticKimai\DesktopApps;
use App\AutomaticKimai\KimaiClient;
use App\AutomaticKimai\Profile;
use App\AutomaticKimai\Reconciler;
use App\AutomaticKimai\Segmenter;
use App\AutomaticKimai\WorkContextMatcher;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ClientAttributionTest extends TestCase
{
    private const CLINIC=['labels'=>['Clinic'],'hosts'=>['clinic.example.org'],
        'repos'=>['acme/clinic'],'customer_id'=>7,'project_id'=>70,'activity_id'=>3];

    private static function profile(array $changes=[]): Profile
    {
        return new Profile(array_replace([
            'profile_id'=>'worker-test','timezone'=>'UTC',
            'customer_id'=>1,'project_id'=>2,'activity_id'=>3,
            'work_topic_hints'=>['Project A'],'work_app_kinds'=>['editor','terminal'],
            'client_rules'=>[self::CLINIC],
        ],$changes));
    }

    private static function event(string $from,string $to,array $extra=[]): array
    {
        return array_replace([
            'start'=>'2026-11-06T'.$from.':00+00:00','end'=>'2026-11-06T'.$to.':00+00:00',
            'app'=>'firefox','url_kind'=>'github','url'=>'https://github.com/acme/tools',
            'afk'=>false,'idle_status_known'=>true,'private'=>false,
        ],$extra);
    }

    private static function clinic(string $from,string $to): array
    {
        return self::event($from,$to,['url'=>'https://github.com/acme/clinic']);
    }

    private static function terminal(string $from,string $to): array
    {
        return self::event($from,$to,['app'=>'terminator','url_kind'=>'none','url'=>'']);
    }

    private static function segment(array $events,?Profile $profile=null,string $now='2026-11-06T23:00:00+00:00'): array
    {
        return (new Segmenter())->segment('2026-11-06',$events,[],
            $profile??self::profile(),new DateTimeImmutable($now));
    }

    private static function shape(array $windows): array
    {
        return array_map(static fn($w)=>[substr($w['start'],11,5),substr($w['end'],11,5),
            $w['target']['project_id']??null],$windows);
    }

    public static function apps(): array
    {
        return [
            ['terminator','terminal'],['org.kde.konsole','terminal'],['WindowsTerminal.exe','terminal'],
            ['VSCodium','editor'],['Code.exe','editor'],['jetbrains-phpstorm','editor'],
            ['com.anthropic.Claude','ai_desktop'],['claude-desktop','ai_desktop'],
            ['firefox',null],['org.telegram.desktop',null],['codium-games',null],[null,null],
        ];
    }

    #[DataProvider('apps')]
    public function test_only_known_programs_have_a_kind(?string $app,?string $kind): void
    {
        self::assertSame($kind,DesktopApps::kind($app));
    }

    public function test_editor_and_terminal_count_as_work_only_when_chosen(): void
    {
        $terminal=self::terminal('09:00','10:00');
        self::assertSame('work',Segmenter::classify($terminal,self::profile()));
        self::assertSame('other',Segmenter::classify($terminal,self::profile(['work_app_kinds'=>['editor']])));
        self::assertSame('afk',Segmenter::classify(['afk'=>true]+$terminal,self::profile()));
    }

    private static function collect(array $sources,string $title,bool $afk=false): array
    {
        $at='2026-11-06T09:00:00+00:00';
        $row=static fn(array $data)=>[['timestamp'=>$at,'duration'=>900,'data'=>$data]];
        $client=new ActivityWatchClient('http://127.0.0.1:5600',static fn($route)=>match($route) {
            '/buckets/'=>['w'=>['type'=>'currentwindow'],'a'=>['type'=>'afkstatus']],
            '/buckets/w/events'=>$row(['app'=>'com.anthropic.Claude','title'=>$title]),
            '/buckets/a/events'=>$row(['status'=>$afk?'afk':'not-afk']),
        });
        return $client->collect(new DateTimeImmutable($at),new DateTimeImmutable('2026-11-06T09:15:00+00:00'),
            [],self::profile(),$sources)[0];
    }

    public function test_ai_desktop_window_is_work_only_with_consent_and_an_approved_name(): void
    {
        $on=['ai_desktop'=>true];
        $events=self::collect($on,'Clinic - secret subject — Claude');
        self::assertSame(['Clinic'],$events[0]['client_labels']);
        self::assertStringNotContainsString('secret',json_encode($events));
        self::assertSame('work',Segmenter::classify($events[0],self::profile()));
        self::assertSame(0,ClientRules::match($events[0],self::profile()));
        // Revoked consent and removed names also apply to stored evidence.
        $revoked=WorkContextMatcher::currentEvidence($events,self::profile(),[]);
        self::assertSame('other',Segmenter::classify($revoked[0],self::profile()));
        self::assertSame('other',Segmenter::classify($events[0],self::profile(['client_rules'=>[]])));

        foreach ([[$on,'Holiday trip — Claude',false],[[],'Clinic — Claude',false],[$on,'Clinic — Claude',true]] as $case) {
            $event=self::collect(...$case)[0];
            self::assertNotSame('work',Segmenter::classify($event,self::profile()));
            self::assertSame([],$event['client_labels']);
        }
        self::assertSame(ClientRules::DEFAULT,ClientRules::match(
            self::collect($on,'Project A — Claude')[0],self::profile()));
    }

    public function test_client_is_found_by_name_repository_or_site(): void
    {
        $p=self::profile(['client_rules'=>[self::CLINIC,
            ['repos'=>['acme'],'labels'=>['Bakery'],'customer_id'=>8,'project_id'=>80,'activity_id'=>3]]]);
        self::assertSame(0,ClientRules::match(self::clinic('09:00','10:00'),$p));
        self::assertSame(1,ClientRules::match(self::event('09:00','10:00'),$p));
        self::assertSame(ClientRules::DEFAULT,ClientRules::match(
            self::event('09:00','10:00',['url'=>'https://github.com/other/clinic']),$p));
        $site=self::event('09:00','10:00',['url_kind'=>'work_site','url'=>'https://clinic.example.org']);
        self::assertSame('work',Segmenter::classify($site,$p));
        self::assertSame(0,ClientRules::match($site,$p));
        self::assertSame(ClientRules::AMBIGUOUS,ClientRules::match(
            self::event('09:00','10:00',['client_labels'=>['Clinic','Bakery']]),$p));
        self::assertNull(ClientRules::match(self::terminal('09:00','10:00'),$p));
    }

    public function test_rules_for_the_same_project_are_one_client(): void
    {
        $internal=['labels'=>['Tools'],'customer_id'=>1,'project_id'=>2,'activity_id'=>3];
        $p=self::profile(['client_rules'=>[self::CLINIC,array_replace(self::CLINIC,['labels'=>['Dentist'],'hosts'=>[],'repos'=>[]]),$internal]]);
        self::assertSame(0,ClientRules::match(self::event('09:00','10:00',['client_labels'=>['Dentist','Clinic']]),$p));
        self::assertSame(ClientRules::DEFAULT,ClientRules::match(self::event('09:00','10:00',['client_labels'=>['Tools']]),$p));
        self::assertNull(self::segment([self::event('09:00','10:00',['client_labels'=>['Tools']])],$p)[0]['target']);
    }

    public function test_session_is_cut_where_the_client_changes(): void
    {
        $windows=self::segment([
            self::event('09:00','10:00'),self::clinic('10:00','10:40'),
            self::terminal('10:40','11:10'),self::event('11:10','12:00'),
        ]);
        self::assertSame([['09:00','10:00',null],['10:00','11:10',70],['11:10','12:00',null]],self::shape($windows));
        self::assertCount(3,array_unique(array_column($windows,'id')));
        $payload=Reconciler::payload($windows[1],self::profile());
        self::assertSame([70,3,false],[$payload['project'],$payload['activity'],$payload['billable']]);
        self::assertSame(2,Reconciler::payload($windows[0],self::profile())['project']);
    }

    public function test_short_interruption_does_not_fragment_the_session(): void
    {
        $windows=self::segment([
            self::clinic('09:00','10:00'),self::event('10:00','10:05'),self::clinic('10:05','11:00'),
        ]);
        self::assertSame([['09:00','11:00',70]],self::shape($windows));
        self::assertGreaterThan(0.9,$windows[0]['client_share']);
    }

    public function test_context_of_several_clients_is_never_a_confident_destination(): void
    {
        $bakery=['labels'=>['Bakery'],'customer_id'=>8,'project_id'=>80,'activity_id'=>3];
        $p=self::profile(['client_rules'=>[self::CLINIC,$bakery]]);
        $windows=self::segment([self::event('09:00','10:00',['client_labels'=>['Clinic','Bakery']])],$p);
        self::assertSame(0,$windows[0]['client_share']<=>0.0);
        self::assertSame([],$windows[0]['topics']);
        // Neither can the description of one client name another.
        $windows=self::segment([
            self::event('09:00','10:00',['client_labels'=>['Clinic']]),
            self::event('10:00','10:05',['client_labels'=>['Bakery']]),
            self::event('10:05','11:00',['client_labels'=>['Clinic']]),
        ],$p);
        self::assertSame([['09:00','11:00',70]],self::shape($windows));
        self::assertSame(['Clinic'],$windows[0]['topics']);
    }

    public function test_every_registered_name_in_a_title_is_considered(): void
    {
        $names=['One','Two','Three','Four','Five','Six','Seven','Eight','Nine'];
        self::assertSame($names,WorkContextMatcher::topics(implode(' ',$names),$names));
    }

    public function test_site_rules_keep_repositories_and_normalized_sites(): void
    {
        $site=['hosts'=>['github.com','www.claude.ai'],'customer_id'=>8,'project_id'=>80,'activity_id'=>3];
        $p=self::profile(['client_rules'=>[self::CLINIC,$site]]);
        foreach (['https://github.com/acme/clinic'=>0,'https://github.com/other/thing'=>1,
            'https://github.com/settings'=>1,'https://www.claude.ai/new'=>1] as $url=>$rule) {
            [$safe,$kind]=ActivityWatchClient::safeUrl($url,$p->workDomains());
            self::assertSame($rule,ClientRules::match(self::event('09:00','10:00',['url'=>$safe,'url_kind'=>$kind]),$p),$url);
        }
    }

    public function test_constant_switching_is_reported_as_mixed(): void
    {
        $events=[];
        for ($m=0;$m<60;$m+=10) {
            $events[]=self::clinic(sprintf('09:%02d',$m),sprintf('09:%02d',$m+5));
            $events[]=self::event(sprintf('09:%02d',$m+5),$m===50?'10:00':sprintf('09:%02d',$m+10));
        }
        $windows=self::segment($events);
        self::assertCount(1,$windows);
        self::assertLessThan(0.6,$windows[0]['client_share']);
    }

    public function test_without_rules_windows_keep_their_identity_and_boundaries(): void
    {
        $plain=self::segment([self::event('09:00','10:00'),self::clinic('10:00','11:00')],
            self::profile(['client_rules'=>[]]));
        self::assertSame([['09:00','11:00',null]],self::shape($plain));
        self::assertSame(substr(hash('sha256','worker-test|2026-11-06|2026-11-06T09:00:00+00:00'),0,24),$plain[0]['id']);
    }

    public function test_running_session_waits_until_its_client_is_settled(): void
    {
        $p=self::profile(['allow_snapshots'=>true]);
        $events=[self::event('09:00','10:00'),self::clinic('10:00','10:40')];
        $running=self::segment($events,$p,'2026-11-06T10:55:00+00:00');
        $settled=self::segment($events,$p,'2026-11-06T11:01:00+00:00');
        self::assertCount(2,$running);self::assertCount(2,$settled);
        foreach ($running as $window) {
            self::assertTrue($window['ongoing']);
            self::assertSame('hold',(new Reconciler())->plan($window,$p,[],null,1)['action']);
        }
        foreach ($settled as $window) {
            self::assertSame('post',(new Reconciler())->plan($window,$p,[],null,1)['action']);
        }
    }

    public function test_unrecorded_time_is_reported_by_project(): void
    {
        $events=[self::event('09:00','10:00'),self::clinic('10:00','11:30'),
            self::event('13:00','15:00',['url_kind'=>'other','url'=>''])];
        $remote=[['id'=>1,'begin'=>'2026-11-06T09:00:00+00:00','end'=>'2026-11-06T10:30:00+00:00']];
        $missing=(new Coverage())->unrecorded('2026-11-06',$events,$remote,self::profile(),
            new DateTimeImmutable('2026-11-07T09:00:00+00:00'));
        self::assertSame(60,$missing['work_minutes']);
        self::assertSame(120,$missing['unrecognized_minutes']);
        self::assertSame([['customer_id'=>7,'project_id'=>70,'activity_id'=>3,'minutes'=>60]],$missing['by_project']);
        $unnamed=(new Coverage())->unrecorded('2026-11-06',[self::terminal('09:00','10:00')],[],self::profile(),
            new DateTimeImmutable('2026-11-07T09:00:00+00:00'));
        self::assertSame([null,60],[$unnamed['by_project'][0]['project_id'],$unnamed['by_project'][0]['minutes']]);
        $running=(new Coverage())->unrecorded('2026-11-06',$events,[],self::profile(),
            new DateTimeImmutable('2026-11-06T10:00:00+00:00'));
        self::assertSame(0,$running['work_minutes']);
    }

    public function test_archived_client_project_is_reported_without_stopping_the_default(): void
    {
        $api=new KimaiClient('https://kimai.example.test','token',static fn($method,$path)=>['status'=>200,'body'=>match($path) {
            '/customers'=>[['id'=>1],['id'=>7]],
            '/projects'=>[['id'=>2,'customer'=>1,'visible'=>true],['id'=>70,'customer'=>7,'visible'=>false]],
            '/activities'=>[['id'=>3,'project'=>null,'visible'=>true]],
        }]);
        self::assertSame(['70/3'],$api->validateCatalog(self::profile()));
    }

    public function test_invalid_rules_are_rejected(): void
    {
        foreach ([['labels'=>[]],['labels'=>['ab']],['hosts'=>['https://x.org']],['repos'=>['a/b/c']],
            ['project_id'=>0],['extra'=>1]] as $change) {
            $rule=array_replace(self::CLINIC,['hosts'=>[],'repos'=>[]],$change);
            try {
                self::profile(['client_rules'=>[$rule]]);
                self::fail('Accepted '.json_encode($change));
            } catch (InvalidArgumentException) {self::assertTrue(true);}
        }
    }
}
