<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\AutomaticKimai\CanonicalJson;
use App\AutomaticKimai\DesktopApps;
use App\AutomaticKimai\KimaiClient;
use App\AutomaticKimai\LocalStore;
use App\AutomaticKimai\Profile;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/** What counts as work and which client's project receives it. */
final class ClientRuleController extends Controller
{
    public function __construct(private readonly LocalStore $store) {}

    private function requireLocal(Request $request): void
    {
        if (!in_array(strtolower($request->getHost()),['localhost','127.0.0.1','::1'],true)||
            !in_array($request->ip(),['127.0.0.1','::1'],true)) {
            abort(403,'Somente na interface local');
        }
    }

    /** @return list<string> */
    private static function list(?string $text,bool $lower): array
    {
        $values=[];
        foreach (explode(',',(string)$text) as $value) {
            $value=trim($value);
            if ($value!=='')$values[]=$lower?mb_strtolower($value):$value;
        }
        return array_values(array_unique($values));
    }

    private function change(callable $edit): void
    {
        $this->store->withPublicationLock(function () use ($edit) {
            $profile=$this->store->profile();
            if ($profile===null)throw new RuntimeException('Conecte sua conta Kimai primeiro.');
            $this->store->saveProfile(new Profile(array_replace(
                $profile->toArray(),$edit($profile))));
        });
    }

    public function save(Request $request): RedirectResponse
    {
        $this->requireLocal($request);
        $data=$request->validate([
            'labels'=>'nullable|string|max:1500','hosts'=>'nullable|string|max:2000',
            'repos'=>'nullable|string|max:3000',
            'customer_id'=>'required|integer|min:1','project_id'=>'required|integer|min:1',
            'activity_id'=>'required|integer|min:1',
        ]);
        $rule=[
            'labels'=>self::list($data['labels']??null,false),
            'hosts'=>self::list($data['hosts']??null,true),
            'repos'=>self::list($data['repos']??null,true),
            'customer_id'=>(int)$data['customer_id'],'project_id'=>(int)$data['project_id'],
            'activity_id'=>(int)$data['activity_id'],
        ];
        try {
            $creds=$this->store->credentials();
            $catalog=(new KimaiClient($creds['KIMAI_BASE_URL']??'',$creds['KIMAI_API_TOKEN']??''))->catalog();
            KimaiClient::assertTarget($catalog,$rule);
            $names=[];
            foreach (['customers'=>'customer_id','projects'=>'project_id'] as $list=>$key) {
                foreach ($catalog[$list] as $row)if ($row['id']===$rule[$key])$names[]=$row['name'];
            }
            $rule['name']=mb_substr(implode(' · ',array_filter($names)),0,200);
        } catch (Throwable) {
            return back()->withInput()->withErrors(['clients'=>
                'Não foi possível confirmar esse cliente, projeto e atividade no Kimai.']);
        }
        try {
            $this->change(static fn(Profile $p)=>['client_rules'=>[...$p->get('client_rules'),$rule]]);
        } catch (InvalidArgumentException) {
            return back()->withInput()->withErrors(['clients'=>
                'Revise os campos: nomes têm de 3 a 63 caracteres, sites são endereços como projetos.exemplo.org e repositórios são dono ou dono/repositório. Informe ao menos um deles.']);
        } catch (Throwable $e) {
            return back()->withInput()->withErrors(['clients'=>$e->getMessage()]);
        }
        return back()->with('ok','Regra salva. Ela vale a partir da próxima análise; lançamentos existentes não mudam.');
    }

    public function delete(Request $request): RedirectResponse
    {
        $this->requireLocal($request);
        $digest=(string)$request->input('rule','');
        try {
            $this->change(static function (Profile $p) use ($digest) {
                $kept=array_values(array_filter($p->get('client_rules'),
                    static fn($rule)=>!hash_equals(self::digest($rule),$digest)));
                if (count($kept)===count($p->get('client_rules')))throw new RuntimeException('Essa regra já não existe.');
                return ['client_rules'=>$kept];
            });
        } catch (Throwable $e) {
            return back()->withErrors(['clients'=>$e->getMessage()]);
        }
        return back()->with('ok','Regra removida. Lançamentos existentes não mudam.');
    }

    public function programs(Request $request): RedirectResponse
    {
        $this->requireLocal($request);
        try {
            $kinds=array_values(array_filter(DesktopApps::WORK_KINDS,
                static fn($kind)=>$request->boolean('kind_'.$kind)));
            $this->change(static fn()=>['work_app_kinds'=>$kinds]);
        } catch (Throwable $e) {
            return back()->withErrors(['clients'=>$e->getMessage()]);
        }
        return back()->with('ok','Programas de trabalho atualizados.');
    }

    public static function digest(array $rule): string
    {
        return CanonicalJson::digest($rule,false);
    }
}
