<?php
declare(strict_types=1);

namespace Tests\Unit\AutomaticKimai;

use App\AutomaticKimai\ActivityWatchClient;
use App\AutomaticKimai\Profile;
use App\AutomaticKimai\ReviewCandidateBuilder;
use App\AutomaticKimai\Segmenter;
use App\AutomaticKimai\WorkContextMatcher;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class WorkContextMatcherTest extends TestCase
{
    private static function profile(array $changes=[]): Profile
    {
        return new Profile(array_replace([
            'profile_id'=>'worker-test','timezone'=>'UTC',
            'customer_id'=>1,'project_id'=>2,'activity_id'=>3,
            'work_domains'=>['work.example.net'],
            'work_topic_hints'=>['Project A','Deploy'],
            'work_messenger_dialog_ids'=>[-101,-102,-103],
            'work_messenger_group_titles'=>[
                '-101'=>'Team A Support','-102'=>'Team B','-103'=>'Team A Operations',
            ],
            'work_messenger_labels'=>['Team A','Team B'],
            'work_messenger_classification_labels'=>['Team A'],
        ],$changes));
    }

    public function test_topics_use_token_boundaries_and_never_return_raw_title(): void
    {
        self::assertSame(['Project A','Deploy'],WorkContextMatcher::topics('project a: DEPLOY; private detail',['Project A','Deploy']));
        self::assertSame([],WorkContextMatcher::topics('Project AB and redeployment',['Project A','Deploy']));
        self::assertSame([],WorkContextMatcher::topics(null,['Project A']));
        $event=['url_kind'=>'chat','idle_status_known'=>true,'chat_context'=>['topic_hints'=>['Project AB']]];
        self::assertSame('chat',Segmenter::classify($event,self::profile()));
    }

    public function test_only_exact_authorized_telegram_group_titles_match(): void
    {
        $titles=WorkContextMatcher::telegramTitles(self::profile());
        self::assertSame('Team A',WorkContextMatcher::telegram('org.telegram.desktop._abc',"\u{200e}\u{2068}Team A Support\u{2069} – (12)",$titles)['client_hint']);
        self::assertNull(WorkContextMatcher::telegram('Telegram','Team B',$titles));
        self::assertNull(WorkContextMatcher::telegram('Telegram','Team A Support Personal',$titles));
        self::assertNull(WorkContextMatcher::telegram('Firefox','Team A Support',$titles));
        self::assertNull(WorkContextMatcher::telegram('org.telegram.desktopfake','Team A Support',$titles));
        $ambiguous=self::profile(['work_messenger_group_titles'=>['-101'=>'Team A Support','-102'=>'Team A Support','-103'=>'Team A Operations']]);
        self::assertNull(WorkContextMatcher::telegram('Telegram','Team A Support',WorkContextMatcher::telegramTitles($ambiguous)));
    }

    private static function collect(array $sources,bool $private=false,bool $afk=false): array
    {
        $buckets=['window'=>['type'=>'currentwindow'],'afk'=>['type'=>'afkstatus'],'web'=>['type'=>'web.tab.current']];
        $row=static fn(string $stamp,int $duration,array $data)=>['timestamp'=>$stamp,'duration'=>$duration,'data'=>$data];
        $first='2026-11-06T09:00:00+00:00';$second='2026-11-06T09:15:00+00:00';
        $data=[
            'window'=>[$row($first,900,['app'=>'Firefox','title'=>'not saved']),
                $row($second,900,['app'=>'Telegram','title'=>"Team A Support – (12)"])],
            'afk'=>[$row($first,1800,['status'=>$afk?'afk':'not-afk'])],
            'web'=>[$row($first,900,['url'=>'https://chatgpt.com/c/abcdefgh123456?private=token',
                'title'=>'Project A - secret details','incognito'=>$private])],
        ];
        $client=new ActivityWatchClient('http://127.0.0.1:5600',static function($route)use($buckets,$data){
            if ($route==='/buckets/')return $buckets;
            foreach ($data as $key=>$value)if ($route==='/buckets/'.$key.'/events')return $value;
            return [];
        });
        return $client->collect(new DateTimeImmutable($first),new DateTimeImmutable('2026-11-06T09:30:00+00:00'),
            ['work.example.net'],self::profile(),$sources)[0];
    }

    public function test_collector_preserves_only_opted_in_context_labels(): void
    {
        $events=self::collect(['chatgpt_browser'=>true,'telegram'=>true]);
        self::assertCount(2,$events);
        self::assertSame(['Project A'],$events[0]['chat_context']['topic_hints']);
        self::assertSame('Team A',$events[1]['messenger_hint']['client_hint']);
        foreach ($events as $event)self::assertSame('work',Segmenter::classify($event,self::profile()));
        $json=json_encode($events);
        self::assertStringNotContainsString('secret details',$json);
        self::assertStringNotContainsString('Team A Support',$json);
        self::assertStringNotContainsString('abcdefgh123456',$json);
        $disabled=self::collect(['chatgpt_browser'=>false,'telegram'=>false]);
        self::assertSame([],$disabled[0]['chat_context']['topic_hints']);
        self::assertNull($disabled[1]['messenger_hint']);
        $revoked=WorkContextMatcher::currentEvidence($events,self::profile(),['chatgpt_browser'=>false,'telegram'=>false]);
        self::assertSame([],$revoked[0]['chat_context']['topic_hints']);
        self::assertNull($revoked[1]['messenger_hint']);
        $changed=self::profile(['work_messenger_group_titles'=>['-101'=>'Different','-102'=>'Team B','-103'=>'Team A Operations']]);
        $revoked=WorkContextMatcher::currentEvidence($events,$changed,['chatgpt_browser'=>true,'telegram'=>true]);
        self::assertNull($revoked[1]['messenger_hint']);
        $private=self::collect(['chatgpt_browser'=>true,'telegram'=>true],true);
        self::assertTrue($private[0]['private']);
        self::assertNull($private[0]['chat_context']);
        $afk=self::collect(['chatgpt_browser'=>true,'telegram'=>true],false,true);
        foreach ($afk as $event){
            self::assertNull($event['chat_context']);
            self::assertNull($event['messenger_hint']);
        }
    }

    public function test_review_and_preview_use_the_same_approved_domain(): void
    {
        $event=['start'=>'2026-11-06T09:00:00+00:00','end'=>'2026-11-06T09:30:00+00:00',
            'url_kind'=>'work_site','url'=>'https://work.example.net','idle_status_known'=>true];
        $now=new DateTimeImmutable('2026-11-06T10:00:00+00:00');
        $profile=self::profile();
        $windows=(new Segmenter())->segment('2026-11-06',[$event],[],$profile,$now);
        $review=(new ReviewCandidateBuilder())->build('2026-11-06',[$event],[],[],$profile,$now);
        self::assertCount(1,$windows);
        self::assertCount(1,$review);
        self::assertSame(1800,$windows[0]['work_seconds']);
        self::assertSame(1800,$review[0]['observed_seconds_by_class']['work_context_observed']);
        self::assertFalse($review[0]['eligible_for_publication']);
    }
}
