<?php
declare(strict_types=1);

namespace App\AutomaticKimai;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Throwable;

/**
 * Local, read-only metadata from AI coding assistants that keep session logs
 * on this computer: Claude Code (~/.claude/projects) and Gemini CLI
 * (~/.gemini/tmp/<project>/chats).
 *
 * Only timestamps survive collection. Prompts, answers, tool arguments,
 * file paths and project names are never copied: sessions and working
 * directories are reduced to short hashes.
 *
 * Two different signals are produced:
 * - human_prompts: instants at which the worker typed a prompt. Like a Talk
 *   message or a GitHub review, this is weak action context for review, not
 *   verified worked duration.
 * - agent_runs: periods in which the assistant was executing for an
 *   interactive session. Agent execution never counts as human work; it only
 *   blocks automatic publication of overlapping windows until a human
 *   attributes them. Fully automated sessions (SDK, pipelines, subagents)
 *   contribute neither prompts nor runs.
 */
final class AiAssistantLogSource
{
    public const TOOLS=['claude_code','gemini_cli'];
    /** Activity separated by more than this starts a new agent run. */
    private const RUN_GAP_SECONDS=300;
    private const MAX_FILES=20000;
    private const MAX_FILE_BYTES=256*1024*1024;
    private const MAX_LINE_BYTES=16*1024*1024;
    private const MAX_PROMPTS=5000;
    private const MAX_RUNS=5000;
    /** Claude Code entry points operated by a person at a terminal or app. */
    private const CLAUDE_INTERACTIVE_ENTRYPOINTS=[
        'cli','claude-vscode','claude-jetbrains','claude-desktop','claude-code-desktop',
    ];

    public function __construct(
        private readonly ?string $claudeRoot=null,
        private readonly ?string $geminiRoot=null,
    ) {}

    public static function defaultClaudeRoot(): ?string
    {
        $config=getenv('CLAUDE_CONFIG_DIR');
        if (is_string($config)&&$config!=='')return rtrim($config,'/\\').'/projects';
        $home=self::home();
        return $home===null?null:$home.'/.claude/projects';
    }

    public static function defaultGeminiRoot(): ?string
    {
        $home=getenv('GEMINI_CLI_HOME');
        if (!is_string($home)||$home==='')$home=self::home();
        return $home===null?null:rtrim($home,'/\\').'/.gemini/tmp';
    }

    /** Local-only settings file: folders differ between computers. */
    public const SETTINGS_FILE='ai_assistants.json';
    public const SETTINGS_KEYS=['claude_code'=>'claude_code_dir','gemini_cli'=>'gemini_cli_dir'];

    /** Honors a folder chosen on the settings screen, else each tool's default. */
    public static function fromSettings(array $settings): self
    {
        $roots=self::roots($settings);
        return new self($roots['claude_code']['logs'],$roots['gemini_cli']['logs']);
    }

    /**
     * The configuration folder of each tool (~/.claude, ~/.gemini) and the
     * log folder read inside it, as shown on the settings screen.
     */
    public static function roots(array $settings): array
    {
        $out=[];
        foreach (self::SETTINGS_KEYS as $tool=>$key) {
            $custom=is_string($settings[$key]??null)&&$settings[$key]!==''?$settings[$key]:null;
            if ($custom!==null) {
                $logs=$custom.($tool==='claude_code'?'/projects':'/tmp');
            } else {
                $logs=$tool==='claude_code'?self::defaultClaudeRoot():self::defaultGeminiRoot();
            }
            $out[$tool]=[
                'custom'=>$custom,'logs'=>$logs,
                'found'=>$logs!==null&&is_dir($logs)&&!is_link($logs)&&is_readable($logs),
            ];
        }
        return $out;
    }

    /** Validates a folder typed by the worker; empty restores the default. */
    public static function normalizeDirectory(string $value): ?string
    {
        $value=trim($value);
        if ($value==='')return null;
        if (strlen($value)>1024||str_contains($value,"\0"))throw new InvalidArgumentException('Pasta inválida');
        if ($value==='~'||str_starts_with($value,'~/')||str_starts_with($value,'~\\')) {
            $home=self::home();
            if ($home===null)throw new InvalidArgumentException('Pasta pessoal desconhecida');
            $value=$home.substr($value,1);
        }
        // Windows paths may use either separator; compare in one form.
        $value=str_replace('\\','/',$value);
        $absolute=str_starts_with($value,'/')||preg_match('#^[A-Za-z]:/#',$value)===1;
        if (!$absolute)throw new InvalidArgumentException('Informe o caminho completo da pasta');
        $value=rtrim($value,'/');
        if ($value==='')$value='/';
        if (preg_match('#^[A-Za-z]:$#',$value)===1)$value.='/';
        if (!is_dir($value)||is_link($value))throw new InvalidArgumentException('Pasta não encontrada');
        return $value;
    }

    private static function home(): ?string
    {
        foreach (['HOME','USERPROFILE'] as $name) {
            $value=getenv($name);
            if (!is_string($value)||$value==='')$value=$_SERVER[$name]??null;
            if (is_string($value)&&$value!=='')return rtrim($value,'/\\');
        }
        // Desktop and development servers may start PHP with a reduced
        // environment; fall back to the account database / Windows profile.
        if (function_exists('posix_getpwuid')&&function_exists('posix_geteuid')) {
            $entry=posix_getpwuid(posix_geteuid());
            if (is_array($entry)&&is_string($entry['dir']??null)&&$entry['dir']!=='')return rtrim($entry['dir'],'/');
        }
        $drive=getenv('HOMEDRIVE');$path=getenv('HOMEPATH');
        if (is_string($drive)&&is_string($path)&&$drive!==''&&$path!=='')return rtrim($drive.$path,'/\\');
        return null;
    }

    public function collect(string $tool,DateTimeImmutable $since,DateTimeImmutable $until): array
    {
        if (!in_array($tool,self::TOOLS,true))throw new InvalidArgumentException('Unknown AI assistant');
        if (TimeMath::ts($since)>=TimeMath::ts($until)) {
            throw new InvalidArgumentException('AI assistant range must increase');
        }
        $root=$tool==='claude_code'?($this->claudeRoot??self::defaultClaudeRoot()):
            ($this->geminiRoot??self::defaultGeminiRoot());
        $base=[
            'tool'=>$tool,'fetched_at'=>gmdate('c'),
            'since'=>TimeMath::iso($since->setTimezone(new DateTimeZone('UTC'))),
            'until'=>TimeMath::iso($until->setTimezone(new DateTimeZone('UTC'))),
            'human_prompts'=>[],'agent_runs'=>[],
            'sessions_interactive'=>0,'sessions_automated'=>0,
            'files_scanned'=>0,'files_skipped'=>0,'truncated'=>false,'complete'=>true,
            'human_duration_verified'=>false,
            'privacy'=>'Timestamps and hashes only; no prompts, answers, tool data, paths or project names',
        ];
        if ($root===null||!is_dir($root)||is_link($root)) {
            return array_replace($base,['status'=>'not_found']);
        }
        $files=$tool==='claude_code'?self::claudeFiles($root):self::geminiFiles($root);
        $floor=TimeMath::ts($since);
        $recent=[];
        foreach ($files as $file) {
            $mtime=@filemtime($file);
            // A log last written before the range cannot hold newer records.
            if ($mtime===false||$mtime<$floor)continue;
            $recent[]=[$file,$mtime];
        }
        usort($recent,static fn($a,$b)=>$b[1]<=>$a[1]);
        if (count($recent)>self::MAX_FILES) {
            $recent=array_slice($recent,0,self::MAX_FILES);
            $base['truncated']=true;
        }
        $sessions=[];
        foreach ($recent as [$file]) {
            try {
                $parsed=$tool==='claude_code'?self::parseClaude($file):self::parseGemini($file);
            } catch (Throwable) {
                $base['files_skipped']++;
                continue;
            }
            $base['files_scanned']++;
            if ($parsed===null)continue;
            $key=$parsed['session'];
            if (!isset($sessions[$key])) {
                $sessions[$key]=['project'=>$parsed['project'],'prompts'=>[],'activity'=>[],
                    'interactive'=>false];
            }
            $sessions[$key]['prompts']=array_merge($sessions[$key]['prompts'],$parsed['prompts']);
            $sessions[$key]['activity']=array_merge($sessions[$key]['activity'],$parsed['activity']);
            $sessions[$key]['interactive']=$sessions[$key]['interactive']||$parsed['interactive'];
        }
        $ceiling=TimeMath::ts($until);
        $prompts=[];$runs=[];
        foreach ($sessions as $session=>$data) {
            if (!$data['interactive']||$data['prompts']===[]) {
                $base['sessions_automated']++;
                continue;
            }
            $base['sessions_interactive']++;
            $sessionHash=substr(hash('sha256',$tool.'|'.$session),0,18);
            $promptTimes=array_values(array_unique($data['prompts']));
            sort($promptTimes);
            foreach ($promptTimes as $t) {
                if ($t<$floor||$t>=$ceiling)continue;
                $prompts[]=['utc'=>self::iso($t),'session_hash'=>$sessionHash,
                    'project_hash'=>$data['project']];
            }
            foreach (self::runs(array_merge($promptTimes,$data['activity'])) as [$a,$b]) {
                $a=max($a,$floor);$b=min($b,$ceiling);
                if ($a>=$b)continue;
                $runs[]=[
                    'run_id'=>substr(hash('sha256',$sessionHash.'|'.$a),0,24),
                    'source'=>$tool,'session_hash'=>$sessionHash,
                    'project_hash'=>$data['project'],
                    'start'=>self::iso($a),'end'=>self::iso($b),
                    'state'=>'completed','execution_seconds'=>(int)floor($b-$a),
                    'counts_as_human_work'=>false,'attribution'=>'agent_runtime_only',
                ];
            }
        }
        usort($prompts,static fn($x,$y)=>strcmp($x['utc'],$y['utc']));
        usort($runs,static fn($x,$y)=>strcmp($x['start'].$x['run_id'],$y['start'].$y['run_id']));
        if (count($prompts)>self::MAX_PROMPTS||count($runs)>self::MAX_RUNS)$base['truncated']=true;
        // Unreadable or oversized logs mean some activity was not observed.
        $base['complete']=!$base['truncated']&&$base['files_skipped']===0;
        $base['human_prompts']=array_slice($prompts,-self::MAX_PROMPTS);
        $base['agent_runs']=array_slice($runs,-self::MAX_RUNS);
        return array_replace($base,['status'=>'ok']);
    }

    /** Group activity instants into execution periods separated by idle gaps. */
    public static function runs(array $times): array
    {
        $times=array_values(array_unique($times));
        sort($times);
        $out=[];$start=null;$last=null;
        foreach ($times as $t) {
            if ($start!==null&&$t-$last>self::RUN_GAP_SECONDS) {
                if ($last>$start)$out[]=[$start,$last];
                $start=null;
            }
            $start??=$t;
            $last=$t;
        }
        if ($start!==null&&$last>$start)$out[]=[$start,$last];
        return $out;
    }

    /** Literal directory listing: a configured folder may contain glob characters. */
    private static function entries(string $dir): array
    {
        if (!is_dir($dir)||is_link($dir))return [];
        $names=@scandir($dir,SCANDIR_SORT_NONE);
        if ($names===false)return [];
        return array_values(array_filter($names,static fn($n)=>$n!=='.'&&$n!=='..'));
    }

    private static function claudeFiles(string $root): array
    {
        // Top-level session logs only; subagent transcripts are automation.
        $files=[];
        foreach (self::entries($root) as $project) {
            $dir=$root.'/'.$project;
            if (is_link($dir)||!is_dir($dir))continue;
            foreach (self::entries($dir) as $name) {
                $file=$dir.'/'.$name;
                if (str_ends_with($name,'.jsonl')&&is_file($file)&&!is_link($file))$files[]=$file;
            }
        }
        return $files;
    }

    private static function geminiFiles(string $root): array
    {
        // Subagent chats are nested one level deeper and are not collected.
        $files=[];
        foreach (self::entries($root) as $project) {
            $dir=$root.'/'.$project.'/chats';
            if (is_link($root.'/'.$project)||is_link($dir)||!is_dir($dir))continue;
            foreach (self::entries($dir) as $name) {
                $file=$dir.'/'.$name;
                if (str_starts_with($name,'session-')&&
                    (str_ends_with($name,'.jsonl')||str_ends_with($name,'.json'))&&
                    is_file($file)&&!is_link($file))$files[]=$file;
            }
        }
        return $files;
    }

    /** @return iterable<array> decoded JSON objects, one per line */
    private static function lines(string $file): iterable
    {
        $size=filesize($file);
        if ($size===false||$size>self::MAX_FILE_BYTES)throw new \RuntimeException('Log too large');
        $handle=fopen($file,'rb');
        if ($handle===false)throw new \RuntimeException('Log unreadable');
        try {
            while (($line=fgets($handle,self::MAX_LINE_BYTES))!==false) {
                if (!str_ends_with($line,"\n")&&!feof($handle)) {
                    // An oversized record cannot be inspected: the file is
                    // reported as skipped so the collection is not complete.
                    throw new \RuntimeException('Log record too large');
                }
                $row=json_decode($line,true);
                if (is_array($row))yield $row;
            }
        } finally {
            fclose($handle);
        }
    }

    private static function instant(mixed $value): ?float
    {
        if (!is_string($value)||$value===''||strlen($value)>40)return null;
        try {
            return TimeMath::ts(TimeMath::parse($value));
        } catch (Throwable) {
            return null;
        }
    }

    private static function iso(float $ts): string
    {
        $utc=(new DateTimeImmutable('@'.sprintf('%.6F',$ts)))->setTimezone(new DateTimeZone('UTC'));
        return TimeMath::iso($utc);
    }

    private static function projectHash(mixed $directory): ?string
    {
        return is_string($directory)&&$directory!==''?
            substr(hash('sha256',rtrim(str_replace('\\','/',$directory),'/')),0,18):null;
    }

    /** True when a Claude Code user record is a prompt a person typed. */
    public static function claudeHumanPrompt(array $row): bool
    {
        if (($row['type']??null)!=='user'||($row['isSidechain']??false)===true||
            ($row['isMeta']??false)===true||($row['isCompactSummary']??false)===true) {
            return false;
        }
        $content=$row['message']['content']??null;
        if (is_array($content)) {
            foreach ($content as $part) {
                if (is_array($part)&&($part['type']??null)==='tool_result')return false;
            }
        } elseif (!is_string($content)) {
            return false;
        }
        // Newer versions say who started the turn; trust only "human".
        if (array_key_exists('turnOrigin',$row))return $row['turnOrigin']==='human';
        if (in_array($row['promptSource']??null,['sdk','system'],true))return false;
        $entry=$row['entrypoint']??'cli';
        return is_string($entry)&&in_array($entry,self::CLAUDE_INTERACTIVE_ENTRYPOINTS,true);
    }

    private static function parseClaude(string $file): ?array
    {
        $session=null;$project=null;$prompts=[];$activity=[];
        foreach (self::lines($file) as $row) {
            if (!in_array($row['type']??null,['user','assistant'],true))continue;
            if (($row['isSidechain']??false)===true)continue;
            $t=self::instant($row['timestamp']??null);
            if ($t===null)continue;
            $entry=$row['entrypoint']??null;
            if (is_string($entry)&&!in_array($entry,self::CLAUDE_INTERACTIVE_ENTRYPOINTS,true)) {
                // SDK and third-party harness sessions are automation from the
                // first record: skip the rest of a potentially large log.
                return ['session'=>$row['sessionId']??basename($file,'.jsonl'),'project'=>null,
                    'prompts'=>[],'activity'=>[],'interactive'=>false];
            }
            if (is_string($row['sessionId']??null))$session??=$row['sessionId'];
            $project??=self::projectHash($row['cwd']??null);
            if (self::claudeHumanPrompt($row))$prompts[]=$t;
            else $activity[]=$t;
        }
        $session??=basename($file,'.jsonl');
        return ['session'=>$session,'project'=>$project,'prompts'=>$prompts,
            'activity'=>$activity,'interactive'=>$prompts!==[]];
    }

    private static function parseGemini(string $file): ?array
    {
        $session=null;$project=null;$kind='main';$messages=[];
        if (str_ends_with($file,'.json')) {
            // Legacy single-document format.
            $size=filesize($file);
            if ($size===false||$size>self::MAX_FILE_BYTES)throw new \RuntimeException('Log too large');
            $doc=json_decode((string)file_get_contents($file),true);
            if (!is_array($doc))return null;
            $session=$doc['sessionId']??null;$project=$doc['projectHash']??null;
            $kind=$doc['kind']??'main';
            foreach (is_array($doc['messages']??null)?$doc['messages']:[] as $message) {
                if (is_array($message)&&isset($message['id']))$messages[(string)$message['id']]=$message;
            }
        } else {
            foreach (self::lines($file) as $row) {
                if (isset($row['$rewindTo'])&&is_string($row['$rewindTo'])) {
                    // Rewound messages were discarded by the user.
                    $keep=[];
                    foreach ($messages as $id=>$message) {
                        if ($id===$row['$rewindTo'])break;
                        $keep[$id]=$message;
                    }
                    $messages=$keep;
                    continue;
                }
                if (isset($row['$set'])&&is_array($row['$set'])) {
                    $kind=$row['$set']['kind']??$kind;
                    foreach (is_array($row['$set']['messages']??null)?$row['$set']['messages']:[] as $m) {
                        if (is_array($m)&&isset($m['id']))$messages[(string)$m['id']]=$m;
                    }
                    continue;
                }
                if (isset($row['sessionId'])&&!isset($row['type'])) {
                    $session??=$row['sessionId'];$project??=$row['projectHash']??null;
                    $kind=$row['kind']??$kind;
                    continue;
                }
                if (isset($row['id'],$row['type'],$row['timestamp']))$messages[(string)$row['id']]=$row;
            }
        }
        if ($kind==='subagent')return null;
        $prompts=[];$activity=[];
        foreach ($messages as $message) {
            $t=self::instant($message['timestamp']??null);
            if ($t===null)continue;
            if (($message['type']??null)==='user') {
                $prompts[]=$t;
                continue;
            }
            if (($message['type']??null)!=='gemini')continue;
            $activity[]=$t;
            foreach (is_array($message['toolCalls']??null)?$message['toolCalls']:[] as $call) {
                $c=is_array($call)?self::instant($call['timestamp']??null):null;
                if ($c!==null)$activity[]=$c;
            }
        }
        $session=is_string($session)&&$session!==''?$session:basename($file);
        $project=is_string($project)&&$project!==''?substr(hash('sha256',$project),0,18):null;
        // Gemini CLI does not record whether a prompt was typed or scripted.
        // A scripted run (`gemini -p`, pipelines) is a single-prompt session,
        // so only a conversation with two or more prompts counts as
        // interactive. A one-prompt interactive session is also left out:
        // ambiguous evidence is never presented as the worker's action.
        return ['session'=>$session,'project'=>$project,'prompts'=>$prompts,
            'activity'=>$activity,'interactive'=>count(array_unique($prompts))>=2];
    }
}
