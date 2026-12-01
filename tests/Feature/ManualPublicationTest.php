<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\AutomaticKimai\LocalStore;
use App\AutomaticKimai\Profile;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use RuntimeException;
use Tests\TestCase;

/** Exercises the actual setup and manual HTTP routes with a disposable Kimai API. */
final class ManualPublicationTest extends TestCase
{
    private LocalStore $store;
    private string $stateFile;
    private string $token;
    private string $url;
    private mixed $server=null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->store=$this->app->make(LocalStore::class);
        $dir=$this->store->root();
        $this->stateFile=$dir.'/fake-remote.json';
        $this->token=bin2hex(random_bytes(20));
        file_put_contents($this->stateFile,json_encode([
            'timesheets'=>[],'next_id'=>100,'post_count'=>0,
        ],JSON_THROW_ON_ERROR));
        $socket=stream_socket_server('tcp://127.0.0.1:0',$errno,$err);
        if (!is_resource($socket))throw new RuntimeException('No loopback port available');
        $address=stream_socket_get_name($socket,false);
        fclose($socket);
        $this->url='http://'.$address;
        $environment=[
            'KIMAI_QA_STATE'=>$this->stateFile,'KIMAI_QA_TOKEN'=>$this->token,
            'PATH'=>getenv('PATH')?:'/usr/bin:/bin',
        ];
        // Windows may need these variables to initialize PHP and curl.
        foreach (['SystemRoot','TEMP','TMP'] as $name) {
            $value=getenv($name);
            if ($value!==false)$environment[$name]=$value;
        }
        $this->server=proc_open([PHP_BINARY,'-S',$address,
            dirname(__DIR__).'/Fixtures/kimai-http-router.php'],[
            0=>['pipe','r'],1=>['file',$dir.'/stdout.log','a'],
            2=>['file',$dir.'/stderr.log','a'],
        ],$pipes,null,$environment,['bypass_shell'=>true]);
        if (!is_resource($this->server))throw new RuntimeException('QA HTTP server failed to spawn');
        fclose($pipes[0]);
        for ($n=0;$n<30;$n++) {
            $conn=@stream_socket_client($address,$eno,$msg,0.15);
            if (is_resource($conn)) {
                fclose($conn);
                return;
            }
            usleep(70_000);
        }
        throw new RuntimeException('Disposable HTTP server did not bind');
    }

    protected function tearDown(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
        parent::tearDown();
    }

    private function connect(?string $url=null): void
    {
        $this->post('http://localhost/setup',[
            'profile_id'=>'test-worker','timezone'=>'America/Sao_Paulo',
            'kimai_url'=>$url??$this->url,'kimai_token'=>$this->token,
            'customer_id'=>2,'project_id'=>41,'activity_id'=>25,
        ])->assertRedirect()->assertSessionHasNoErrors();
    }

    private function entry(): array
    {
        return [
            'day'=>(new DateTimeImmutable('yesterday',new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d'),
            'start'=>'09:00','end'=>'10:00','task'=>'QA manual report','confirmed'=>1,
        ];
    }

    private function state(): array
    {
        return json_decode((string)file_get_contents($this->stateFile),true,512,JSON_THROW_ON_ERROR);
    }

    public function test_fresh_setup_can_submit_confirmed_hours_and_repeat_without_duplicate(): void
    {
        $this->connect();
        self::assertSame('false',$this->store->credentials()['KIMAI_AUTO_PREVIEW_OPT_IN']);
        self::assertFalse($this->store->profile()->allowsAutomaticPublication());
        self::assertFileDoesNotExist($this->store->root().'/cutover.json');
        $entry=$this->entry();
        $this->post('http://localhost/manual',array_replace($entry,['confirmed'=>0]))
            ->assertSessionHasErrors('confirmed');
        self::assertSame(0,$this->state()['post_count']);

        $this->post('http://localhost/manual',$entry)
            ->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('ok');
        $this->connect();
        $this->post('http://localhost/manual',$entry)
            ->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('ok');
        self::assertSame(1,$this->state()['post_count']);
        self::assertFalse($this->state()['timesheets'][0]['billable']);
    }

    public function test_old_false_writer_flag_is_ignored_and_removed_on_save(): void
    {
        $this->connect();
        $path=$this->store->root().'/secrets.enc';
        $old=array_replace($this->store->credentials(),['KIMAI_WRITE_ENABLED'=>'false']);
        file_put_contents($path,Crypt::encryptString(json_encode($old,JSON_THROW_ON_ERROR)));
        $this->post('http://localhost/manual',$this->entry())
            ->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('ok');
        self::assertSame(1,$this->state()['post_count']);
        $this->connect();
        $stored=json_decode(Crypt::decryptString((string)file_get_contents($path)),true,512,JSON_THROW_ON_ERROR);
        self::assertArrayNotHasKey('KIMAI_WRITE_ENABLED',$stored);
    }

    public function test_pending_legacy_cutover_blocks_manual_publication(): void
    {
        $this->connect();
        \App\AutomaticKimai\PublicationGate::beginLegacyMigration($this->store);
        $this->post('http://localhost/manual',$this->entry())->assertSessionHasErrors('manual');
        self::assertSame(0,$this->state()['post_count']);
    }

    public function test_fresh_writer_preflight_requires_automatic_consent_and_no_legacy_snapshot(): void
    {
        $this->connect();
        self::assertSame(1,Artisan::call('automatic-kimai:verify-writer'));
        $this->store->saveProfile(new Profile(array_replace($this->store->profile()->toArray(),[
            'sync_mode'=>'preview_nonbillable','allow_auto_nonbillable_preview'=>true,
        ])));
        $this->store->saveCredentials(['KIMAI_AUTO_PREVIEW_OPT_IN'=>'true']);
        self::assertSame(0,Artisan::call('automatic-kimai:verify-writer'));
        self::assertSame(1,Artisan::call('automatic-kimai:verify-writer',[
            '--legacy-cache'=>$this->store->root(),
        ]));
        self::assertSame(0,$this->state()['post_count']);
    }

    public function test_endpoint_change_through_setup_invalidates_legacy_handoff(): void
    {
        $this->connect();
        $this->store->write('cutover.json',[
            'writer'=>'php','supervised_cutover_completed'=>true,
            'legacy_publisher_stopped'=>true,'history_caught_up'=>true,
            'verified_user_id'=>1,'profile_id'=>'test-worker',
            'history_snapshot_sha256'=>str_repeat('a',64),'verified_at_utc'=>gmdate('c'),
        ]);
        $this->connect($this->url.'/');
        self::assertTrue($this->store->read('cutover.json')['supervised_cutover_completed']);
        $this->connect(str_replace('127.0.0.1','localhost',$this->url));
        self::assertFalse($this->store->read('cutover.json')['supervised_cutover_completed']);
        $this->post('http://localhost/manual',$this->entry())->assertSessionHasErrors('manual');
        self::assertSame(0,$this->state()['post_count']);
    }

    public function test_endpoint_change_through_snapshot_restore_invalidates_legacy_handoff(): void
    {
        $this->connect();
        $this->store->write('cutover.json',[
            'writer'=>'php','supervised_cutover_completed'=>true,
            'legacy_publisher_stopped'=>true,'history_caught_up'=>true,
            'verified_user_id'=>1,'profile_id'=>'test-worker',
            'history_snapshot_sha256'=>str_repeat('a',64),'verified_at_utc'=>gmdate('c'),
        ]);
        $snapshot=\App\AutomaticKimai\SettingsSnapshot::fromStore($this->store,true);
        $snapshot['credentials']['KIMAI_BASE_URL']=str_replace('127.0.0.1','localhost',$this->url);
        \App\AutomaticKimai\SettingsSnapshot::restore($this->store,$snapshot);
        self::assertFalse($this->store->read('cutover.json')['supervised_cutover_completed']);
        $this->post('http://localhost/manual',$this->entry())->assertSessionHasErrors('manual');
        self::assertSame(0,$this->state()['post_count']);
    }
}
