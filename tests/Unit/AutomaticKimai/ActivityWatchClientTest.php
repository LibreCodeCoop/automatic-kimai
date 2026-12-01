<?php
declare(strict_types=1);
namespace Tests\Unit\AutomaticKimai;

use App\AutomaticKimai\ActivityWatchClient;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ActivityWatchClientTest extends TestCase
{
    public function test_health_requires_recent_window_and_afk_events_even_without_last_updated(): void
    {
        $now=new DateTimeImmutable('2026-11-30T15:00:00+00:00');
        $recent=true;
        $client=new ActivityWatchClient('http://127.0.0.1:5600',
            static function($route,$query)use(&$recent) {
                if ($route==='/buckets/')return [
                    'window'=>['type'=>'currentwindow','last_updated'=>null],
                    'afk'=>['type'=>'afkstatus','last_updated'=>null],
                ];
                self::assertSame(1,$query['limit']);
                if ($route==='/buckets/window/events')return [
                    ['timestamp'=>'2026-11-30T14:59:55+00:00','duration'=>0,
                        'data'=>['title'=>'Private fixture title']],
                ];
                if ($recent)return [['timestamp'=>'2026-11-30T14:55:00+00:00','duration'=>120]];
                return [];
            });
        self::assertSame(['state'=>'connected','window'=>true,'afk'=>true],$client->health($now));
        $recent=false;
        self::assertSame(['state'=>'incomplete','window'=>true,'afk'=>false],$client->health($now));
    }

    public function test_health_reports_unavailable_without_exposing_transport_error(): void
    {
        $client=new ActivityWatchClient('http://127.0.0.1:5600',
            static fn()=>throw new \RuntimeException('Private transport error'));
        self::assertSame(['state'=>'unavailable','window'=>false,'afk'=>false],$client->health());
    }

    public function test_local_only_endpoints(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new ActivityWatchClient('https://example.com:5600');
    }

    public function test_private_urls_are_never_saved(): void
    {
        self::assertSame(['','other'],ActivityWatchClient::safeUrl('https://my-bank.example/balance'));
        self::assertSame(['https://chatgpt.com','chat'],
            ActivityWatchClient::safeUrl('https://chatgpt.com/c/123456789012?secret=123'));
        self::assertSame(['https://github.com/example-org/project/pull/123','github'],
            ActivityWatchClient::safeUrl('https://github.com/example-org/project/pull/123/files?token=secret'));
        self::assertSame(['','other'],
            ActivityWatchClient::safeUrl('https://sub.projects.example.net/path',['projects.example.net']));
    }

    public function test_browser_and_afk_intersections_are_sanitized(): void
    {
        $start=new DateTimeImmutable('2026-11-06T09:00:00-03:00');
        $end=new DateTimeImmutable('2026-11-06T09:30:00-03:00');
        $source=[
            'aw-watcher-window_host'=>['type'=>'currentwindow'],
            'aw-watcher-afk_host'=>['type'=>'afkstatus'],
            'aw-watcher-web-host'=>['type'=>'web.tab.current'],
        ];
        $raw=[
            'aw-watcher-window_host'=>[
                ['timestamp'=>'2026-11-06T09:00:00-03:00','duration'=>1800,
                 'data'=>['app'=>'Firefox','title'=>'Secret patient name']]],
            'aw-watcher-afk_host'=>[
                ['timestamp'=>'2026-11-06T09:00:00-03:00','duration'=>1800,
                 'data'=>['status'=>'not-afk']]],
            'aw-watcher-web-host'=>[
                ['timestamp'=>'2026-11-06T09:00:00-03:00','duration'=>1800,
                 'data'=>['url'=>'https://chatgpt.com/c/abcdefghijklmnop?token=super-secret']]],
        ];
        $client=new ActivityWatchClient('http://127.0.0.1:5600',
            static function($path,$params) use ($source,$raw) {
                if ($path==='/buckets/')return $source;
                foreach ($raw as $bucket=>$events) {
                    if ($path==='/buckets/'.$bucket.'/events')return $events;
                }
                return [];
            });
        [$events,$stats]=$client->collect($start,$end,[]);
        self::assertCount(1,$events);
        self::assertSame('chat',$events[0]['url_kind']);
        self::assertSame('https://chatgpt.com',$events[0]['url']);
        self::assertFalse($events[0]['chat_context']['contains_message_text']);
        self::assertArrayNotHasKey('title',$events[0]);
        self::assertStringNotContainsString('abcdefghijklmnop',json_encode($events));
        self::assertStringNotContainsString('patient',json_encode($events));
        self::assertSame(1,$stats['sanitized_blocks']);
    }

    public function test_short_noise_is_removed_after_coalescing_identical_intervals(): void
    {
        $buckets=['window'=>['type'=>'currentwindow'],'afk'=>['type'=>'afkstatus']];
        $window=[
            ['timestamp'=>'2026-11-14T10:00:00+00:00','duration'=>2,
                'data'=>['app'=>'Short A']],
            ['timestamp'=>'2026-11-14T10:00:02+00:00','duration'=>3,
                'data'=>['app'=>'Short B']],
            ['timestamp'=>'2026-11-14T10:00:05+00:00','duration'=>3,
                'data'=>['app'=>'Long C']],
            ['timestamp'=>'2026-11-14T10:00:08+00:00','duration'=>3,
                'data'=>['app'=>'Long C']],
        ];
        $client=new ActivityWatchClient('http://127.0.0.1:5600',
            static function($route)use($buckets,$window) {
                if ($route==='/buckets/')return $buckets;
                if ($route==='/buckets/window/events')return $window;
                if ($route==='/buckets/afk/events')return [[
                    'timestamp'=>'2026-11-14T10:00:00+00:00','duration'=>11,
                    'data'=>['status'=>'not-afk']
                ]];
                return [];
            });
        [$events,$stats]=$client->collect(
            new DateTimeImmutable('2026-11-14T10:00:00+00:00'),
            new DateTimeImmutable('2026-11-14T10:00:11+00:00')
        );
        // Matches Python aw_collector.extract_work_events(min_seconds=5):
        // merge matching adjacent observations, then discard <5s fragments.
        self::assertCount(1,$events);
        self::assertSame('Long C',$events[0]['app']);
        self::assertSame(6.0,$events[0]['observed_seconds']);
        self::assertSame(1,$stats['sanitized_blocks']);
    }

    public function test_afk_flags_prevent_work_classification(): void
    {
        $source=['aw-window'=>['type'=>'currentwindow'],'aw-afk'=>['type'=>'afkstatus']];
        $client=new ActivityWatchClient('http://localhost:5600',static function($route) use($source) {
            if ($route==='/buckets/')return $source;
            if ($route==='/buckets/aw-window/events')return [[
                'timestamp'=>'2026-11-06T09:00:00+00:00',
                'duration'=>900,'data'=>['app'=>'Firefox','title'=>'untrusted']
            ]];
            if ($route==='/buckets/aw-afk/events')return [[
                'timestamp'=>'2026-11-06T09:00:00+00:00',
                'duration'=>900,'data'=>['status'=>'afk']
            ]];
            return [];
        });
        [$rows]=$client->collect(new DateTimeImmutable('2026-11-06T09:00:00+00:00'),
            new DateTimeImmutable('2026-11-06T09:15:00+00:00'));
        self::assertTrue($rows[0]['afk']);
    }
}
