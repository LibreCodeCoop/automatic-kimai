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

    public function test_settings_screen_shows_folders_and_saves_a_custom_folder(): void
    {
        $this->get('http://localhost/?view=ai_assistants')->assertOk()
            ->assertSee('Assistentes de IA não está habilitado.',false);
        $this->local->setSources(['claude_code'=>true]);
        $this->get('http://localhost/?view=integrations')->assertOk()
            ->assertSee('Claude Code e Gemini CLI neste computador');
        $page=$this->get('http://localhost/?view=ai_assistants')->assertOk();
        $page->assertSee('Assistentes de IA neste computador');
        $page->assertSee('Pasta de registros');
        $page->assertSee('Fonte desativada.');

        $config=$this->dir.'/claude-config';
        mkdir($config.'/projects',0700,true);
        $this->post('http://localhost/ai-assistants/folder',['tool'=>'claude_code','folder'=>$config])
            ->assertRedirect()->assertSessionHasNoErrors();
        self::assertSame(['claude_code_dir'=>$config],
            $this->local->read(AiAssistantLogSource::SETTINGS_FILE));
        $this->get('http://localhost/?view=ai_assistants')->assertOk()
            ->assertSee($config.'/projects')->assertSee('(pasta personalizada)');
        $roots=AiAssistantLogSource::roots($this->local->read(AiAssistantLogSource::SETTINGS_FILE));
        self::assertTrue($roots['claude_code']['found']);

        $this->post('http://localhost/ai-assistants/folder',['tool'=>'claude_code','folder'=>'relative/dir'])
            ->assertSessionHasErrors('ai_assistants');
        $this->post('http://localhost/ai-assistants/folder',['tool'=>'claude_code','folder'=>$this->dir.'/missing'])
            ->assertSessionHasErrors('ai_assistants');
        $this->post('http://localhost/ai-assistants/folder',['tool'=>'other','folder'=>''])->assertStatus(422);
        $this->post('http://localhost/ai-assistants/folder',['tool'=>'claude_code','folder'=>''])
            ->assertSessionHasNoErrors();
        self::assertSame([],$this->local->read(AiAssistantLogSource::SETTINGS_FILE));
    }

    public function test_check_reads_logs_and_reports_counts_only(): void
    {
        $config=$this->dir.'/claude-config';
        mkdir($config.'/projects/-p',0700,true);
        $now=time();
        file_put_contents($config.'/projects/-p/s.jsonl',implode("\n",[
            json_encode(['type'=>'user','timestamp'=>gmdate('Y-m-d\TH:i:s\Z',$now-600),'sessionId'=>'x',
                'turnOrigin'=>'human','message'=>['content'=>'segredo']]),
            json_encode(['type'=>'assistant','timestamp'=>gmdate('Y-m-d\TH:i:s\Z',$now-480),'sessionId'=>'x',
                'message'=>['content'=>'segredo']]),
        ])."\n");
        $this->local->write(AiAssistantLogSource::SETTINGS_FILE,['claude_code_dir'=>$config]);
        $response=$this->post('http://localhost/ai-assistants/check',['tool'=>'claude_code']);
        $response->assertSessionHas('ok');
        $message=session('ok');
        self::assertStringContainsString('1 prompt(s) digitado(s), 1 período(s) de execução',$message);
        self::assertStringNotContainsString('segredo',$message);
        // A configured folder without Gemini logs: never the developer's own.
        mkdir($this->dir.'/gemini-config',0700,true);
        $this->local->write(AiAssistantLogSource::SETTINGS_FILE,[
            'claude_code_dir'=>$config,'gemini_cli_dir'=>$this->dir.'/gemini-config',
        ]);
        $this->post('http://localhost/ai-assistants/check',['tool'=>'gemini_cli'])
            ->assertSessionHasErrors('ai_assistants');
    }

    public function test_partially_read_logs_are_reported_as_partial(): void
    {
        $big=$this->dir.'/claude/-home-worker-project/big.jsonl';
        file_put_contents($big,'{"type":"user","pad":"'.str_repeat('x',17*1024*1024)."\"}\n");
        touch($big,strtotime('2026-11-14T13:05:00Z'));
        $this->local->setSources(['claude_code'=>true]);
        $external=new ReflectionMethod(SyncEngine::class,'external');
        $statuses=$external->invoke($this->engine(),self::profile(),[],
            new DateTimeImmutable('2026-11-14T12:00:00-03:00'),null,
            new DateTimeImmutable('2026-11-14T00:00:00-03:00'));
        self::assertSame('partial',$statuses['claude_code']['status']);
        self::assertSame(1,$statuses['claude_code']['files_skipped']);
    }

    public function test_sources_page_offers_claude_and_gemini(): void
    {
        $response=$this->get('http://localhost/?view=sources')->assertOk();
        $response->assertSee('Claude Code');
        $response->assertSee('Gemini CLI');
        $response->assertSee('Gemini no navegador');
    }
}
