<?php
declare(strict_types=1);

namespace Tests\Unit\AutomaticKimai;

use App\AutomaticKimai\ActivityWatchClient;
use App\AutomaticKimai\AiAssistantLogSource;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class AiAssistantLogSourceTest extends TestCase
{
    private const SECRET='confidential-customer-prompt';
    private string $dir;

    protected function setUp(): void
    {
        $this->dir=sys_get_temp_dir().'/kimai-ai-logs-'.bin2hex(random_bytes(6));
        mkdir($this->dir.'/claude',0700,true);
        mkdir($this->dir.'/gemini',0700,true);
    }

    protected function tearDown(): void
    {
        $it=new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->dir,\FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $file)$file->isDir()?rmdir($file->getPathname()):unlink($file->getPathname());
        rmdir($this->dir);
    }

    private function jsonl(string $path,array $rows): void
    {
        if (!is_dir(dirname($path)))mkdir(dirname($path),0700,true);
        file_put_contents($path,implode("\n",array_map(
            static fn($r)=>json_encode($r,JSON_THROW_ON_ERROR),$rows))."\n");
    }

    private function claude(string $type,string $time,array $extra=[]): array
    {
        return array_replace([
            'type'=>$type,'timestamp'=>$time,'sessionId'=>'s-1',
            'cwd'=>'/home/worker/projects/customer-x','userType'=>'external',
            'isSidechain'=>false,'entrypoint'=>'cli',
            'message'=>['role'=>$type,'content'=>self::SECRET],
        ],$extra);
    }

    private function source(): AiAssistantLogSource
    {
        return new AiAssistantLogSource($this->dir.'/claude',$this->dir.'/gemini');
    }

    private static function range(): array
    {
        return [new DateTimeImmutable('2026-12-16T00:00:00Z'),new DateTimeImmutable('2026-12-17T00:00:00Z')];
    }

    public function test_claude_code_keeps_only_human_prompt_times_and_agent_runs(): void
    {
        $toolResult=['role'=>'user','content'=>[['type'=>'tool_result','content'=>self::SECRET]]];
        $this->jsonl($this->dir.'/claude/-home-worker-projects-customer-x/s-1.jsonl',[
            ['type'=>'summary','summary'=>self::SECRET],
            $this->claude('user','2026-12-16T13:00:00.000Z',['turnOrigin'=>'human','entrypoint'=>'claude-desktop']),
            $this->claude('assistant','2026-12-16T13:01:00.000Z'),
            $this->claude('user','2026-12-16T13:02:00.000Z',['message'=>$toolResult]),
            $this->claude('assistant','2026-12-16T13:04:00.000Z'),
            // Messages from other sessions or notifications are not typed by the worker.
            $this->claude('user','2026-12-16T13:05:00.000Z',['turnOrigin'=>'peer']),
            $this->claude('assistant','2026-12-16T13:06:00.000Z',['isSidechain'=>true]),
            // A new burst after a long pause is a separate run.
            $this->claude('user','2026-12-16T15:00:00.000Z',['turnOrigin'=>'human']),
            $this->claude('assistant','2026-12-16T15:03:30.000Z'),
            // Outside the range.
            $this->claude('user','2026-12-17T09:00:00.000Z',['turnOrigin'=>'human']),
        ]);
        // Older Claude Code versions have no turnOrigin: rely on the entry point.
        $this->jsonl($this->dir.'/claude/-home-worker-projects-customer-x/s-2.jsonl',[
            $this->claude('user','2026-12-16T17:00:00Z',['sessionId'=>'s-2']),
            $this->claude('assistant','2026-12-16T17:02:00Z',['sessionId'=>'s-2']),
        ]);
        // Automated pipelines must not produce prompts or runs.
        $this->jsonl($this->dir.'/claude/-tmp-pipeline/s-3.jsonl',[
            $this->claude('user','2026-12-16T13:30:00Z',['sessionId'=>'s-3','entrypoint'=>'sdk-cli',
                'promptSource'=>'sdk','turnOrigin'=>'sdk']),
            $this->claude('assistant','2026-12-16T13:40:00Z',['sessionId'=>'s-3','entrypoint'=>'sdk-cli']),
        ]);
        $this->jsonl($this->dir.'/claude/-tmp-legacy-sdk/s-4.jsonl',[
            $this->claude('user','2026-12-16T13:30:00Z',['sessionId'=>'s-4','entrypoint'=>'sdk-ts']),
            $this->claude('assistant','2026-12-16T13:40:00Z',['sessionId'=>'s-4','entrypoint'=>'sdk-ts']),
        ]);
        [$since,$until]=self::range();
        $out=$this->source()->collect('claude_code',$since,$until);

        self::assertSame('ok',$out['status']);
        self::assertSame(2,$out['sessions_interactive']);
        self::assertSame(2,$out['sessions_automated']);
        self::assertSame(
            ['2026-12-16T13:00:00+00:00','2026-12-16T15:00:00+00:00','2026-12-16T17:00:00+00:00'],
            array_column($out['human_prompts'],'utc'));
        self::assertSame([
            ['2026-12-16T13:00:00+00:00','2026-12-16T13:05:00+00:00',300],
            ['2026-12-16T15:00:00+00:00','2026-12-16T15:03:30+00:00',210],
            ['2026-12-16T17:00:00+00:00','2026-12-16T17:02:00+00:00',120],
        ],array_map(static fn($r)=>[$r['start'],$r['end'],$r['execution_seconds']],$out['agent_runs']));
        foreach ($out['agent_runs'] as $run)self::assertFalse($run['counts_as_human_work']);
        self::assertFalse($out['human_duration_verified']);
        $json=json_encode($out,JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString(self::SECRET,$json);
        self::assertStringNotContainsString('customer-x',$json);
        self::assertStringNotContainsString('s-1',$json);
    }

    public function test_gemini_cli_reads_jsonl_and_legacy_sessions_without_content(): void
    {
        $this->jsonl($this->dir.'/gemini/project-a/chats/session-2026-12-16T10-00-abcd.jsonl',[
            ['sessionId'=>'g-1','projectHash'=>'hash-a','startTime'=>'2026-12-16T10:00:00Z',
                'lastUpdated'=>'2026-12-16T10:20:00Z','kind'=>'main'],
            ['id'=>'m1','timestamp'=>'2026-12-16T10:00:00Z','type'=>'user','content'=>self::SECRET],
            ['id'=>'m2','timestamp'=>'2026-12-16T10:01:00Z','type'=>'gemini','content'=>self::SECRET,
                'toolCalls'=>[['id'=>'t','name'=>'shell','args'=>['cmd'=>self::SECRET],
                    'status'=>'success','timestamp'=>'2026-12-16T10:03:00Z']]],
            ['id'=>'m2b','timestamp'=>'2026-12-16T10:04:00Z','type'=>'user','content'=>self::SECRET],
            ['id'=>'m2c','timestamp'=>'2026-12-16T10:05:00Z','type'=>'gemini','content'=>self::SECRET],
            ['id'=>'m3','timestamp'=>'2026-12-16T10:10:00Z','type'=>'user','content'=>self::SECRET],
            ['id'=>'m4','timestamp'=>'2026-12-16T10:30:00Z','type'=>'gemini','content'=>self::SECRET],
            // The user rewound to before m3: m3 and m4 were discarded.
            ['$rewindTo'=>'m3'],
            ['$set'=>['lastUpdated'=>'2026-12-16T10:31:00Z']],
        ]);
        mkdir($this->dir.'/gemini/project-b/chats',0700,true);
        file_put_contents($this->dir.'/gemini/project-b/chats/session-legacy.json',json_encode([
            'sessionId'=>'g-2','projectHash'=>'hash-b','startTime'=>'2026-12-16T18:00:00Z',
            'lastUpdated'=>'2026-12-16T18:02:00Z',
            'messages'=>[
                ['id'=>'a','timestamp'=>'2026-12-16T18:00:00Z','type'=>'user','content'=>self::SECRET],
                ['id'=>'b','timestamp'=>'2026-12-16T18:01:00Z','type'=>'gemini','content'=>self::SECRET],
                ['id'=>'c','timestamp'=>'2026-12-16T18:01:30Z','type'=>'user','content'=>self::SECRET],
                ['id'=>'d','timestamp'=>'2026-12-16T18:02:00Z','type'=>'gemini','content'=>self::SECRET],
            ],
        ],JSON_THROW_ON_ERROR));
        // A single-prompt session cannot be told apart from `gemini -p`.
        $this->jsonl($this->dir.'/gemini/project-c/chats/session-scripted.jsonl',[
            ['sessionId'=>'g-4','projectHash'=>'hash-c'],
            ['id'=>'s1','timestamp'=>'2026-12-16T14:00:00Z','type'=>'user','content'=>'x'],
            ['id'=>'s2','timestamp'=>'2026-12-16T14:05:00Z','type'=>'gemini','content'=>'x'],
        ]);
        // Subagent chats live under the parent session and are not collected.
        $this->jsonl($this->dir.'/gemini/project-a/chats/g-1/session-sub.jsonl',[
            ['sessionId'=>'g-3','projectHash'=>'hash-a','kind'=>'subagent'],
            ['id'=>'x','timestamp'=>'2026-12-16T12:00:00Z','type'=>'user','content'=>'x'],
        ]);
        [$since,$until]=self::range();
        $out=$this->source()->collect('gemini_cli',$since,$until);

        self::assertSame('ok',$out['status']);
        self::assertSame(2,$out['sessions_interactive']);
        self::assertSame(1,$out['sessions_automated']);
        self::assertSame(['2026-12-16T10:00:00+00:00','2026-12-16T10:04:00+00:00',
            '2026-12-16T18:00:00+00:00','2026-12-16T18:01:30+00:00'],
            array_column($out['human_prompts'],'utc'));
        self::assertSame([
            ['2026-12-16T10:00:00+00:00','2026-12-16T10:05:00+00:00'],
            ['2026-12-16T18:00:00+00:00','2026-12-16T18:02:00+00:00'],
        ],array_map(static fn($r)=>[$r['start'],$r['end']],$out['agent_runs']));
        self::assertTrue($out['complete']);
        $json=json_encode($out,JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString(self::SECRET,$json);
        self::assertStringNotContainsString('hash-a',$json);
    }

    public function test_missing_log_directory_is_reported_not_failed(): void
    {
        [$since,$until]=self::range();
        $out=(new AiAssistantLogSource($this->dir.'/none',$this->dir.'/none'))
            ->collect('gemini_cli',$since,$until);
        self::assertSame('not_found',$out['status']);
        self::assertSame([],$out['human_prompts']);
    }

    public function test_malformed_lines_are_ignored(): void
    {
        $path=$this->dir.'/claude/p/s.jsonl';
        mkdir(dirname($path),0700,true);
        file_put_contents($path,"not json\n".json_encode($this->claude('user','2026-12-16T13:00:00Z',
            ['turnOrigin'=>'human']))."\n{\"type\":\"user\",\"timestamp\":42}\n");
        [$since,$until]=self::range();
        $out=$this->source()->collect('claude_code',$since,$until);
        self::assertCount(1,$out['human_prompts']);
        self::assertSame([],$out['agent_runs']);
    }

    public function test_folders_with_glob_characters_are_read_literally(): void
    {
        $root=$this->dir.'/claude-[work]';
        $this->jsonl($root.'/projects/p/s.jsonl',[
            $this->claude('user','2026-12-16T13:00:00Z',['turnOrigin'=>'human']),
            $this->claude('assistant','2026-12-16T13:02:00Z'),
        ]);
        self::assertSame($root,AiAssistantLogSource::normalizeDirectory($root));
        [$since,$until]=self::range();
        $out=AiAssistantLogSource::fromSettings(['claude_code_dir'=>$root])
            ->collect('claude_code',$since,$until);
        self::assertCount(1,$out['human_prompts']);
    }

    public function test_windows_drive_paths_are_recognized_as_absolute(): void
    {
        foreach (['C:\\Users\\worker\\.claude','C:/Users/worker/.claude'] as $path) {
            try {
                AiAssistantLogSource::normalizeDirectory($path);
                self::fail('Missing folder accepted');
            } catch (\InvalidArgumentException $e) {
                self::assertSame('Pasta não encontrada',$e->getMessage(),$path);
            }
        }
        $this->expectExceptionMessage('Informe o caminho completo da pasta');
        AiAssistantLogSource::normalizeDirectory('Users\\worker');
    }

    public function test_unreadable_logs_make_the_collection_incomplete(): void
    {
        $this->jsonl($this->dir.'/claude/p/ok.jsonl',[
            $this->claude('user','2026-12-16T13:00:00Z',['turnOrigin'=>'human']),
        ]);
        $big=$this->dir.'/claude/p/big.jsonl';
        $handle=fopen($big,'wb');
        fwrite($handle,'{"type":"user","pad":"');
        $chunk=str_repeat('x',1024*1024);
        for ($i=0;$i<17;$i++)fwrite($handle,$chunk);
        fwrite($handle,"\"}\n");
        fclose($handle);
        [$since,$until]=self::range();
        $out=$this->source()->collect('claude_code',$since,$until);
        self::assertSame('ok',$out['status']);
        self::assertSame(1,$out['files_skipped']);
        self::assertFalse($out['complete']);
    }

    public function test_gemini_web_is_a_chat_category_without_path(): void
    {
        self::assertSame(['https://gemini.google.com','chat'],
            ActivityWatchClient::safeUrl('https://gemini.google.com/app/0123456789abcdef?hl=pt'));
    }
}
