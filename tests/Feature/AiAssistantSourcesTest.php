<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\AutomaticKimai\AiAssistantLogSource;
use App\AutomaticKimai\HttpTransport;
use App\AutomaticKimai\LocalStore;
use App\AutomaticKimai\Profile;
use App\AutomaticKimai\SyncEngine;
use DateTimeImmutable;
use ReflectionMethod;
use Tests\TestCase;

final class AiAssistantSourcesTest extends TestCase
{
    private string $dir;
    private LocalStore $local;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir=sys_get_temp_dir().'/kimai-ai-sources-'.bin2hex(random_bytes(6));
        $this->local=new LocalStore($this->dir.'/state');
        $this->app->instance(LocalStore::class,$this->local);
        $session=$this->dir.'/claude/-home-worker-project';
        mkdir($session,0700,true);
        file_put_contents($session.'/s.jsonl',implode("\n",[
            json_encode(['type'=>'user','timestamp'=>'2026-11-14T13:00:00Z','sessionId'=>'s',
                'turnOrigin'=>'human','entrypoint'=>'cli','message'=>['content'=>'private']]),
            json_encode(['type'=>'assistant','timestamp'=>'2026-11-14T13:04:00Z','sessionId'=>'s',
                'entrypoint'=>'cli','message'=>['content'=>[['type'=>'text','text'=>'private']]]]),
        ])."\n");
        touch($session.'/s.jsonl',strtotime('2026-11-14T13:04:00Z'));
    }

    protected function tearDown(): void
    {
        $it=new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->dir,\FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $file)$file->isDir()?rmdir($file->getPathname()):unlink($file->getPathname());
        @rmdir($this->dir);
        parent::tearDown();
    }

    private function engine(): SyncEngine
    {
        $http=new HttpTransport(static fn()=>throw new \RuntimeException('Unexpected request'));
        return new SyncEngine($this->local,null,$http,null,
            new AiAssistantLogSource($this->dir.'/claude',$this->dir.'/gemini'));
    }

    private static function profile(): Profile
    {
        return new Profile(['profile_id'=>'worker','timezone'=>'America/Sao_Paulo',
            'customer_id'=>2,'project_id'=>41,'activity_id'=>25]);
    }

    public function test_local_assistant_logs_are_read_only_after_opt_in(): void
    {
        self::assertFalse($this->local->sources()['claude_code']);
        self::assertFalse($this->local->sources()['gemini_cli']);
        self::assertTrue($this->local->sources()['gemini_browser']);
        $external=new ReflectionMethod(SyncEngine::class,'external');
        $now=new DateTimeImmutable('2026-11-14T12:00:00-03:00');
        $statuses=$external->invoke($this->engine(),self::profile(),[],$now);
        self::assertArrayNotHasKey('claude_code',$statuses);
        self::assertSame([],$this->local->read('claude_code_context.json'));

        $this->local->setSources(['claude_code'=>true,'gemini_cli'=>true]);
        $statuses=$external->invoke($this->engine(),self::profile(),[],
            new DateTimeImmutable('2026-11-14T12:00:00-03:00'),null,
            new DateTimeImmutable('2026-11-14T00:00:00-03:00'));
        self::assertSame('ok',$statuses['claude_code']['status']);
        self::assertSame(1,$statuses['claude_code']['human_prompts']);
        self::assertSame(1,$statuses['claude_code']['agent_runs']);
        self::assertSame('not_found',$statuses['gemini_cli']['status']);
        $context=$this->local->read('claude_code_context.json');
        self::assertStringNotContainsString('private',json_encode($context));

        $anchors=new ReflectionMethod(SyncEngine::class,'actionAnchors');
        $actions=$anchors->invoke($this->engine(),self::profile(),$statuses);
        self::assertCount(1,$actions);
        self::assertSame('2026-11-14T10:00:00-03:00',$actions[0]->format('c'));
        self::assertSame([],$anchors->invoke($this->engine(),self::profile(),
            ['claude_code'=>['status'=>'unavailable']]),
            'An unavailable collection must not reuse a previous snapshot');
    }

    public function test_sources_page_offers_claude_and_gemini(): void
    {
        $response=$this->get('http://localhost/?view=sources')->assertOk();
        $response->assertSee('Claude Code');
        $response->assertSee('Gemini CLI');
        $response->assertSee('Gemini no navegador');
    }
}
