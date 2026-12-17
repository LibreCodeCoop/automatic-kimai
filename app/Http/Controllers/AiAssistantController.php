<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\AutomaticKimai\AiAssistantLogSource;
use App\AutomaticKimai\LocalStore;
use DateTimeImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use InvalidArgumentException;
use Throwable;

/** Local settings screen for Claude Code and Gemini CLI log sources. */
final class AiAssistantController extends Controller
{
    private const NAMES=['claude_code'=>'Claude Code','gemini_cli'=>'Gemini CLI'];

    public function __construct(private readonly LocalStore $store) {}

    private function requireLocal(Request $request): void
    {
        if (!in_array(strtolower($request->getHost()),['localhost','127.0.0.1','::1'],true)||
            !in_array($request->ip(),['127.0.0.1','::1'],true)) {
            abort(403,'Somente na interface local');
        }
    }

    private function tool(Request $request): string
    {
        $tool=(string)$request->input('tool','');
        if (!array_key_exists($tool,self::NAMES))abort(422,'Assistente desconhecido');
        return $tool;
    }

    /** Saves (or clears) a custom configuration folder for one assistant. */
    public function folder(Request $request): RedirectResponse
    {
        $this->requireLocal($request);
        $tool=$this->tool($request);
        try {
            $folder=AiAssistantLogSource::normalizeDirectory((string)$request->input('folder',''));
            $settings=$this->store->read(AiAssistantLogSource::SETTINGS_FILE);
            $key=AiAssistantLogSource::SETTINGS_KEYS[$tool];
            if ($folder===null)unset($settings[$key]);
            else $settings[$key]=$folder;
            $this->store->write(AiAssistantLogSource::SETTINGS_FILE,$settings);
            return back()->with('ok',$folder===null?
                self::NAMES[$tool].': voltou a usar a pasta padrão.':
                self::NAMES[$tool].': pasta salva neste computador.');
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['ai_assistants'=>$e->getMessage()])->withInput();
        }
    }

    /** Reads the last 24 hours now and reports counts only. */
    public function check(Request $request): RedirectResponse
    {
        $this->requireLocal($request);
        $tool=$this->tool($request);
        try {
            $until=new DateTimeImmutable();
            $result=AiAssistantLogSource::fromSettings(
                $this->store->read(AiAssistantLogSource::SETTINGS_FILE))
                ->collect($tool,$until->modify('-24 hours'),$until);
            if ($result['status']==='not_found') {
                return back()->withErrors(['ai_assistants'=>
                    self::NAMES[$tool].': pasta de registros não encontrada neste computador.']);
            }
            $message=sprintf(
                '%s, últimas 24 h: %s%d prompt(s) digitado(s), %d período(s) de execução do agente, %d sessão(ões) interativa(s) e %d automatizada(s) ignorada(s).',
                self::NAMES[$tool],$result['truncated']?'pelo menos ':'',
                count($result['human_prompts']),count($result['agent_runs']),
                $result['sessions_interactive'],$result['sessions_automated']);
            if (!$result['complete']) {
                $message.=sprintf(' Leitura incompleta: %d arquivo(s) não puderam ser lidos%s; publicações automáticas ficam em revisão até uma leitura completa.',
                    $result['files_skipped'],$result['truncated']?' e o limite de registros foi atingido':'');
            }
            return back()->with('ok',$message);
        } catch (Throwable) {
            return back()->withErrors(['ai_assistants'=>
                self::NAMES[$tool].': não foi possível ler os registros locais.']);
        }
    }
}
