<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\AutomaticKimai\ActivityWatchClient;
use App\AutomaticKimai\KimaiClient;
use App\AutomaticKimai\LocalStore;
use App\AutomaticKimai\Profile;
use App\AutomaticKimai\SettingsSnapshot;
use App\AutomaticKimai\SyncEngine;
use App\Http\Controllers\ClientRuleController;
use DateTimeImmutable;
use Tests\TestCase;

final class ClientRulesTest extends TestCase
{
    private const RULE=['labels'=>['Clinic'],'repos'=>['acme/clinic'],
        'customer_id'=>7,'project_id'=>70,'activity_id'=>3,'name'=>'Clinic Ltd · Support'];
    private string $dir;
    private LocalStore $store;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir=sys_get_temp_dir().'/kimai-clients-'.bin2hex(random_bytes(6));
        $this->store=new LocalStore($this->dir);
        $this->app->instance(LocalStore::class,$this->store);
        $this->store->saveProfile(self::profile());
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/*')?:[] as $file)if (is_file($file))@unlink($file);
        @rmdir($this->dir);
        parent::tearDown();
    }

    private static function profile(array $changes=[]): Profile
    {
        return new Profile(array_replace(['profile_id'=>'worker','timezone'=>'UTC',
            'customer_id'=>1,'project_id'=>2,'activity_id'=>3],$changes));
    }

    public function test_programs_and_rules_are_edited_locally(): void
    {
        $this->post('http://localhost/clients/programs',['kind_terminal'=>'1'])->assertSessionHas('ok');
        self::assertSame(['terminal'],$this->store->profile()->get('work_app_kinds'));

        $this->store->saveProfile(self::profile(['client_rules'=>[self::RULE]]));
        $this->get('http://localhost/?view=clients')->assertOk()
            ->assertSee('Clinic Ltd · Support')->assertSee('acme/clinic');
        $this->post('http://localhost/clients/delete',['rule'=>str_repeat('0',64)])->assertSessionHasErrors('clients');
        self::assertCount(1,$this->store->profile()->get('client_rules'));
        $this->post('http://localhost/clients/delete',['rule'=>ClientRuleController::digest(self::RULE)])
            ->assertSessionHas('ok');
        self::assertSame([],$this->store->profile()->get('client_rules'));
    }

    public function test_rule_is_not_saved_when_kimai_cannot_confirm_the_project(): void
    {
        $this->post('http://localhost/clients',['labels'=>'Clinic','customer_id'=>7,'project_id'=>70,'activity_id'=>3])
            ->assertSessionHasErrors('clients');
        self::assertSame([],$this->store->profile()->get('client_rules'));
    }

    public function test_unused_settings_do_not_change_existing_backups(): void
    {
        $plain=SettingsSnapshot::fromStore($this->store,false)['profile'];
        self::assertArrayNotHasKey('client_rules',$plain);
        self::assertArrayNotHasKey('work_app_kinds',$plain);
        $this->store->saveProfile(self::profile(['client_rules'=>[self::RULE]]));
        self::assertSame([self::RULE],SettingsSnapshot::validated(
            SettingsSnapshot::fromStore($this->store,false),false)['profile']['client_rules']);
    }

    public function test_cycle_plans_the_client_project_and_warns_about_what_is_left_out(): void
    {
        $this->store->saveProfile(self::profile(['client_rules'=>[self::RULE]]));
        $this->store->saveCredentials(['KIMAI_BASE_URL'=>'https://kimai.example.test','KIMAI_API_TOKEN'=>'token']);
        $row=static fn(string $at,int $seconds,array $data)=>
            ['timestamp'=>'2026-11-06T'.$at.':00+00:00','duration'=>$seconds,'data'=>$data];
        $watcher=new ActivityWatchClient('http://127.0.0.1:5600',static function ($route,$query=[]) use ($row) {
            if ($route==='/buckets/')return ['w'=>['type'=>'currentwindow'],'a'=>['type'=>'afkstatus'],'t'=>['type'=>'web.tab.current']];
            if (!str_starts_with($query['start'],'2026-11-06'))return [];
            return match($route) {
                '/buckets/w/events'=>[$row('09:00',7200,['app'=>'firefox','title'=>'x'])],
                '/buckets/a/events'=>[$row('09:00',7200,['status'=>'not-afk'])],
                '/buckets/t/events'=>[$row('09:00',7200,['url'=>'https://github.com/acme/clinic','title'=>'x'])],
            };
        });
        $kimai=new KimaiClient('https://kimai.example.test','token',static function ($method,$path) {
            self::assertSame('GET',$method);
            return ['status'=>200,'body'=>match($path) {
                '/users/me'=>['id'=>1,'timezone'=>'UTC'],
                '/customers'=>[['id'=>1],['id'=>7]],
                '/projects'=>[['id'=>2,'customer'=>1,'visible'=>true],['id'=>70,'customer'=>7,'visible'=>true]],
                '/activities'=>[['id'=>3,'project'=>null,'visible'=>true]],
                '/timesheets'=>[],
            }];
        });
        $status=(new SyncEngine($this->store,$watcher,null,$kimai))
            ->run(false,false,new DateTimeImmutable('2026-11-07T09:00:00+00:00'));
        self::assertSame(120,$status['unrecorded_work_minutes']);
        $day=array_column($this->store->report()['days'],null,'day')['2026-11-06'];
        self::assertSame(['post',70],[$day['sessions'][0]['action'],$day['sessions'][0]['target']['project_id']]);
        $this->get('http://localhost/?view=overview')->assertOk()
            ->assertSee('Há períodos fora do Kimai')->assertSee('Clinic Ltd · Support 2h00');
        // Refreshing only the computer data keeps the last analysis on screen.
        $this->store->write('status.json',['result'=>'capture_only']);
        $this->get('http://localhost/?view=overview')->assertSee('<div class="metrics">2h00</div>',false);
    }
}
