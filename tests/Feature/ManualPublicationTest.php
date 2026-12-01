<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\AutomaticKimai\LocalStore;
use App\AutomaticKimai\ActivityWatchClient;
use App\AutomaticKimai\KimaiClient;
use App\AutomaticKimai\PublicationGate;
use App\AutomaticKimai\SyncEngine;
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
        self::assertTrue(PublicationGate::hasNativeOrigin($this->store));
        $this->get('http://localhost/?view=manual')->assertOk()->assertDontSee('Verificação única de instalação antiga');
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

    public function test_pre_upgrade_shadow_requires_operator_verification_not_a_web_confirmation(): void
    {
        // Reproduce the previous desktop/shadow initializer: valid profile and
        // encrypted credentials, no cutover record and no imported history.
        $this->connect();
        unlink($this->store->root().'/installation-origin.json');
        $old=array_replace($this->store->credentials(),[
            'KIMAI_WRITE_ENABLED'=>'false','KIMAI_MANUAL_PREVIEW_ENABLED'=>'false',
        ]);
        file_put_contents($this->store->root().'/secrets.enc',
            Crypt::encryptString(json_encode($old,JSON_THROW_ON_ERROR)));
        $this->post('http://localhost/manual',$this->entry())->assertSessionHasErrors('manual');
        self::assertSame(0,$this->state()['post_count']);
        $this->connect(); // Re-saving an old profile is not a fresh installation.
        self::assertFalse(PublicationGate::hasNativeOrigin($this->store));
        $snapshot=\App\AutomaticKimai\SettingsSnapshot::fromStore($this->store,true);
        \App\AutomaticKimai\SettingsSnapshot::restore($this->store,$snapshot);
        self::assertFalse(PublicationGate::hasNativeOrigin($this->store));
        $this->get('http://localhost/?view=manual')->assertOk()
            ->assertSee('Verificação única de instalação antiga');
        $this->post('http://localhost/manual/confirm-native-installation',[
            'native_installation_confirmed'=>1,
        ])->assertNotFound();
        self::assertFalse(PublicationGate::hasNativeOrigin($this->store));
        self::assertSame(1,Artisan::call('automatic-kimai:complete-cutover',[
            '--native-upgrade'=>true,
        ]));
        self::assertFalse(PublicationGate::hasNativeOrigin($this->store));
        self::assertSame(0,Artisan::call('automatic-kimai:complete-cutover',[
            '--native-upgrade'=>true,'--verified-exclusive-writer'=>true,
        ]));
        self::assertTrue(PublicationGate::hasNativeOrigin($this->store));
        self::assertSame(0,$this->state()['post_count']);
        $this->post('http://localhost/manual',$this->entry())
            ->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('ok');
        self::assertSame(1,$this->state()['post_count']);
    }

    public function test_existing_enabled_flag_is_retired_before_settings_changes_and_publication(): void
    {
        $this->connect();
        $this->store->write('cutover.json',[
            'writer'=>'php','supervised_cutover_completed'=>true,
            'legacy_publisher_stopped'=>true,'history_caught_up'=>true,
            'verified_user_id'=>1,'profile_id'=>'test-worker',
            'history_snapshot_sha256'=>str_repeat('a',64),'verified_at_utc'=>gmdate('c'),
        ]);
        $path=$this->store->root().'/secrets.enc';
        file_put_contents($path,Crypt::encryptString(json_encode(array_replace(
            $this->store->credentials(),['KIMAI_WRITE_ENABLED'=>'true']
        ),JSON_THROW_ON_ERROR)));
        $this->store->saveCredentials(['GITHUB_TOKEN'=>'fixture-github-token']);
        $this->store->disconnectGitHub();
        $stored=json_decode(Crypt::decryptString((string)file_get_contents($path)),true,512,JSON_THROW_ON_ERROR);
        self::assertArrayNotHasKey('KIMAI_WRITE_ENABLED',$stored);
        self::assertFalse($this->store->legacyPublicationHeld());
        self::assertArrayNotHasKey('KIMAI_WRITE_ENABLED',$this->store->credentials());
        self::assertArrayNotHasKey('KIMAI_WRITE_ENABLED',
            \App\AutomaticKimai\SettingsSnapshot::fromStore($this->store,true)['credentials']);
        $this->connect(str_replace('127.0.0.1','localhost',$this->url));
        $stored=json_decode(Crypt::decryptString((string)file_get_contents($path)),true,512,JSON_THROW_ON_ERROR);
        self::assertArrayNotHasKey('KIMAI_WRITE_ENABLED',$stored);
        self::assertTrue($this->store->read('cutover.json')['supervised_cutover_completed']);
        self::assertNotNull($this->store->legacyHandoffGeneration());
    }

    public function test_completed_legacy_handoff_with_old_false_flag_remains_suspended(): void
    {
        $this->connect();
        $marker=$this->verifiedHandoff();
        $this->store->write('cutover.json',$marker);
        $path=$this->store->root().'/secrets.enc';
        $old=array_replace($this->store->credentials(),['KIMAI_WRITE_ENABLED'=>'false']);
        file_put_contents($path,Crypt::encryptString(json_encode($old,JSON_THROW_ON_ERROR)));
        self::assertTrue($this->store->legacyPublicationHeld());
        $this->get('http://localhost/?view=manual')->assertOk()->assertSee(PublicationGate::HELD_MESSAGE);
        $this->post('http://localhost/manual',$this->entry())->assertSessionHasErrors('manual');
        $this->store->saveCredentials(['GITHUB_TOKEN'=>'fixture-token']);
        $this->store->disconnectGitHub();
        $this->connect();
        $snapshot=\App\AutomaticKimai\SettingsSnapshot::fromStore($this->store,true);
        self::assertArrayNotHasKey('legacy_publication_hold',$snapshot['credentials']);
        self::assertArrayNotHasKey('KIMAI_WRITE_ENABLED',$snapshot['credentials']);
        \App\AutomaticKimai\SettingsSnapshot::restore($this->store,$snapshot);
        self::assertTrue($this->store->legacyPublicationHeld());
        self::assertSame($marker,$this->store->read('cutover.json'));
        $stored=json_decode(Crypt::decryptString((string)file_get_contents($path)),true,512,JSON_THROW_ON_ERROR);
        self::assertArrayNotHasKey('KIMAI_WRITE_ENABLED',$stored);
        self::assertTrue($stored['legacy_publication_hold']);
        self::assertSame(1,Artisan::call('automatic-kimai:complete-cutover',[
            '--native-upgrade'=>true,'--verified-exclusive-writer'=>true,'--resume-publication'=>true,
        ]));
        $this->post('http://localhost/manual',$this->entry())->assertSessionHasErrors('manual');
        self::assertSame(0,$this->state()['post_count']);
    }

    public function test_real_manual_publication_retires_old_true_flag_even_without_saving_settings(): void
    {
        $this->connect();
        $this->store->write('cutover.json',$this->verifiedHandoff());
        $path=$this->store->root().'/secrets.enc';
        file_put_contents($path,Crypt::encryptString(json_encode(array_replace(
            $this->store->credentials(),['KIMAI_WRITE_ENABLED'=>'true']
        ),JSON_THROW_ON_ERROR)));
        $this->post('http://localhost/manual',$this->entry())
            ->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('ok');
        $stored=json_decode(Crypt::decryptString((string)file_get_contents($path)),true,512,JSON_THROW_ON_ERROR);
        self::assertArrayNotHasKey('KIMAI_WRITE_ENABLED',$stored);
        self::assertFalse($this->store->legacyPublicationHeld());
        self::assertSame(1,$this->state()['post_count']);
    }

    public function test_automatic_cycle_aborts_if_setup_revokes_consent_before_write_lock(): void
    {
        $this->connect();
        $profile=new Profile(array_replace($this->store->profile()->toArray(),[
            'sync_mode'=>'preview_nonbillable','allow_auto_nonbillable_preview'=>true,
        ]));
        $this->store->saveProfile($profile);
        $this->store->saveCredentials(['KIMAI_AUTO_PREVIEW_OPT_IN'=>'true']);
        $attempts=0;$settingsChanged=false;
        $api=new KimaiClient($this->url,$this->token,
            function ($method,$path,$params,$payload) use (&$attempts,&$settingsChanged,$profile) {
                if ($method!=='GET') {
                    $attempts++;
                    throw new RuntimeException('Unexpected mutation');
                }
                if ($path==='/timesheets'&&!$settingsChanged) {
                    // Simulate a different request saving a complete setup
                    // while the automatic cycle is awaiting remote GET data.
                    $other=new LocalStore($this->store->root());
                    $other->withPublicationLock(function () use ($other,$profile) {
                        $other->saveCredentials(['KIMAI_AUTO_PREVIEW_OPT_IN'=>'false']);
                        $other->saveProfile(new Profile(array_replace($profile->toArray(),[
                            'sync_mode'=>'review_only','allow_auto_nonbillable_preview'=>false,
                        ])));
                    });
                    $settingsChanged=true;
                }
                return ['status'=>200,'body'=>match($path) {
                    '/users/me'=>['id'=>1,'timezone'=>'America/Sao_Paulo'],
                    '/customers'=>[['id'=>2,'name'=>'Fixture','visible'=>true]],
                    '/projects'=>[['id'=>41,'customer'=>2,'visible'=>true]],
                    '/activities'=>[['id'=>25,'project'=>41,'visible'=>true]],
                    '/timesheets'=>[],
                    default=>throw new RuntimeException('Unexpected GET'),
                }];
            });
        $watcher=new ActivityWatchClient('http://127.0.0.1:5600',static fn()=>[]);
        try {
            (new SyncEngine($this->store,$watcher,null,$api))->run(true);
            self::fail('Stale automatic consent accepted');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('configurações mudaram',$e->getMessage());
        }
        self::assertTrue($settingsChanged);
        self::assertSame(0,$attempts);
        self::assertFileDoesNotExist($this->store->ledgerFile());
        self::assertSame('false',$this->store->credentials()['KIMAI_AUTO_PREVIEW_OPT_IN']);
    }

    public function test_settings_mutations_cannot_interleave_with_publication(): void
    {
        $this->connect();
        $other=new LocalStore($this->store->root());
        $this->store->withPublicationLock(function () use ($other) {
            try {
                $other->saveCredentials(['KIMAI_AUTO_PREVIEW_OPT_IN'=>'true']);
                self::fail('Settings mutation bypassed publication lock');
            } catch (RuntimeException $e) {
                self::assertStringContainsString('reconciliation',$e->getMessage());
            }
            self::assertSame('false',$this->store->credentials()['KIMAI_AUTO_PREVIEW_OPT_IN']);
        });
        $other->saveCredentials(['KIMAI_AUTO_PREVIEW_OPT_IN'=>'true']);
        self::assertSame('true',$this->store->credentials()['KIMAI_AUTO_PREVIEW_OPT_IN']);
    }

    private function verifiedHandoff(): array
    {
        return [
            'writer'=>'php','supervised_cutover_completed'=>true,
            'legacy_publisher_stopped'=>true,'history_caught_up'=>true,
            'verified_user_id'=>1,'profile_id'=>'test-worker',
            'history_snapshot_sha256'=>str_repeat('a',64),'verified_at_utc'=>gmdate('c'),
        ];
    }

    public function test_failed_endpoint_save_keeps_existing_handoff_and_account_usable(): void
    {
        $this->connect();
        $marker=$this->verifiedHandoff();
        $this->store->write('cutover.json',$marker);
        $original=$this->store->credentials();
        $encrypter=Crypt::getFacadeRoot();
        // Fail while preparing the replacement of secrets.enc. The old
        // endpoint and completed handoff must both remain unchanged.
        Crypt::swap(new class($encrypter) {
            public function __construct(private object $delegate) {}
            public function decryptString($value): string {return $this->delegate->decryptString($value);}
            public function encryptString($value): never {throw new RuntimeException('Injected credential write failure');}
        });
        try {
            $this->store->saveCredentials([
                'KIMAI_BASE_URL'=>str_replace('127.0.0.1','localhost',$this->url),
            ]);
            self::fail('Credential write should fail');
        } catch (RuntimeException $e) {
            self::assertSame('Injected credential write failure',$e->getMessage());
        } finally {
            Crypt::swap($encrypter);
        }
        self::assertSame($original,$this->store->credentials());
        self::assertSame($marker,$this->store->read('cutover.json'));
        self::assertNull($this->store->legacyHandoffGeneration());
        $this->post('http://localhost/manual',$this->entry())
            ->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('ok');
        self::assertSame(1,$this->state()['post_count']);
    }

    public function test_successful_endpoint_changes_never_reuse_previous_handoff_even_if_changed_back(): void
    {
        $this->connect();
        $marker=$this->verifiedHandoff();
        $this->store->write('cutover.json',$marker);
        $this->connect(str_replace('127.0.0.1','localhost',$this->url));
        $first=$this->store->legacyHandoffGeneration();
        self::assertNotNull($first);
        self::assertSame($marker,$this->store->read('cutover.json'));
        $this->post('http://localhost/manual',$this->entry())->assertSessionHasErrors('manual');
        $this->connect($this->url);
        self::assertNotSame($first,$this->store->legacyHandoffGeneration());
        self::assertArrayNotHasKey('legacy_handoff_generation',$this->store->credentials());
        self::assertArrayNotHasKey('legacy_handoff_generation',
            \App\AutomaticKimai\SettingsSnapshot::fromStore($this->store,true)['credentials']);
        $this->post('http://localhost/manual',$this->entry())->assertSessionHasErrors('manual');
        self::assertSame(0,$this->state()['post_count']);
    }

    public function test_corrupt_ledger_displays_safe_diagnostic_and_blocks_manual_submission(): void
    {
        $this->connect();
        file_put_contents($this->store->ledgerFile(),'not a database');
        chmod($this->store->ledgerFile(),0600);
        $this->get('http://localhost/?view=manual')->assertOk()
            ->assertSee('Não foi possível verificar o estado da migração ou o histórico local')
            ->assertDontSee('Verificação única de instalação antiga')
            ->assertDontSee('SQLSTATE');
        $this->post('http://localhost/manual',$this->entry())->assertSessionHasErrors('manual');
        self::assertSame(0,$this->state()['post_count']);
    }

    public function test_pending_legacy_cutover_blocks_manual_publication(): void
    {
        $this->connect();
        \App\AutomaticKimai\PublicationGate::beginLegacyMigration($this->store);
        self::assertSame(1,Artisan::call('automatic-kimai:complete-cutover',[
            '--native-upgrade'=>true,'--verified-exclusive-writer'=>true,
        ]));
        $this->post('http://localhost/manual',$this->entry())->assertSessionHasErrors('manual');
        self::assertSame(0,$this->state()['post_count']);
    }

    public function test_operator_can_complete_real_legacy_handoff_after_import_and_recover_after_endpoint_change(): void
    {
        if (DIRECTORY_SEPARATOR!=='/')self::markTestSkipped('Legacy Python snapshot import uses POSIX paths');
        $this->connect();
        $source=$this->store->root().'/fixture%20legacy';
        mkdir($source,0700);
        mkdir($source.'/cooperator_agent_state',0700);
        try {
            $ledger=new \App\AutomaticKimai\Ledger($source.'/cooperator_agent_state/ledger.sqlite3',1,'test-worker');
            $ledger->close();
            $queue=new \App\AutomaticKimai\ReviewQueue($source.'/session_review_queue.sqlite3');
            $queue->close();
            $outboxFile=$source.'/kimai_publish_outbox.sqlite3';
            $db=new \PDO('sqlite:'.$outboxFile);
            chmod($outboxFile,0600);
            $db->exec('CREATE TABLE publications(
                idempotency_key TEXT PRIMARY KEY,approval_id TEXT UNIQUE,state TEXT,
                payload_json TEXT,remote_id INTEGER,reason_code TEXT,created_utc TEXT,updated_utc TEXT)');
            $payload=['begin'=>'2026-11-10T09:00:00-03:00','end'=>'2026-11-10T10:00:00-03:00',
                'project'=>41,'activity'=>25,'description'=>'fixture','billable'=>false];
            $db->prepare('INSERT INTO publications VALUES (?,?,?,?,?,?,?,?)')->execute([
                'fixture-key','fixture-approval','confirmed',json_encode($payload,JSON_THROW_ON_ERROR),
                777,null,gmdate('c'),gmdate('c'),
            ]);
            $db=null;
            $options=['--legacy-cache'=>$source,'--verified-exclusive-writer'=>true];
            self::assertSame(1,Artisan::call('automatic-kimai:complete-cutover',$options));
            self::assertSame(0,Artisan::call('automatic-kimai:import-legacy',[
                '--legacy-cache'=>$source,'--apply-import'=>true,
            ]));
            self::assertSame(1,Artisan::call('automatic-kimai:complete-cutover',[
                '--legacy-cache'=>$source,
            ]));
            // A row with the same identifiers and status but a different
            // payload must not pass the final (strict) parity audit.
            $db=new \PDO('sqlite:'.$outboxFile);
            $db->prepare('UPDATE publications SET payload_json=?')->execute(['{"description":"changed"}']);
            $db=null;
            self::assertSame(1,Artisan::call('automatic-kimai:complete-cutover',$options));
            self::assertFalse($this->store->read('cutover.json')['supervised_cutover_completed']);
            $db=new \PDO('sqlite:'.$outboxFile);
            $db->prepare('UPDATE publications SET payload_json=?')->execute([json_encode($payload,JSON_THROW_ON_ERROR)]);
            $db=null;
            // Same user/catalog on an empty or different Kimai is not enough.
            self::assertSame(1,Artisan::call('automatic-kimai:complete-cutover',$options));
            $state=$this->state();
            $remote=$payload+['id'=>777,'user'=>1,'exported'=>false,'duration'=>3600];
            $state['timesheets']=[array_replace($remote,['description'=>'unrelated'])];
            file_put_contents($this->stateFile,json_encode($state,JSON_THROW_ON_ERROR));
            self::assertSame(1,Artisan::call('automatic-kimai:complete-cutover',$options));
            $state['timesheets']=[array_replace($remote,['user'=>2])];
            file_put_contents($this->stateFile,json_encode($state,JSON_THROW_ON_ERROR));
            self::assertSame(1,Artisan::call('automatic-kimai:complete-cutover',$options));
            $state['timesheets']=[$remote];
            file_put_contents($this->stateFile,json_encode($state,JSON_THROW_ON_ERROR));

            // A snapshot older than the imported archive cannot authorize
            // completion, even if its own outbox has no unresolved rows.
            $target=new \PDO('sqlite:'.$this->store->ledgerFile());
            $target->prepare('INSERT INTO legacy_publications VALUES(?,?,?,?,?,?,?,?)')->execute([
                'newer-key','newer-approval','sending','{}',null,null,gmdate('c'),gmdate('c'),
            ]);
            self::assertSame(1,Artisan::call('automatic-kimai:complete-cutover',$options));
            $target->exec("DELETE FROM legacy_publications WHERE idempotency_key='newer-key'");
            $target=null;
            $target=new \PDO('sqlite:'.$this->store->reviewQueueFile());
            $target->prepare('INSERT INTO legacy_review_sessions VALUES(?,?,?,?,?,?,?,?,?,?,?,?)')->execute([
                'newer-review','2026-11-10','2026-11-10T09:00:00-03:00','2026-11-10T10:00:00-03:00',
                'draft','{}','fixture',null,null,null,gmdate('c'),gmdate('c'),
            ]);
            self::assertSame(1,Artisan::call('automatic-kimai:complete-cutover',$options));
            $target->exec("DELETE FROM legacy_review_sessions WHERE id='newer-review'");
            $target=null;

            // Audio liveness alone cannot replace the copied historical row.
            $audioFile=$source.'/telegram_audio_metadata.sqlite3';
            $audio=\App\AutomaticKimai\TelegramAudio::open($audioFile);
            $oldTime=new DateTimeImmutable('2026-11-10T15:00:00+00:00');
            $flags=['telegram_capture'=>false,'telegram_playback'=>false,'telegram_communication'=>false];
            \App\AutomaticKimai\TelegramAudio::record($audio,$flags,$oldTime);
            $audio=null;
            $native=\App\AutomaticKimai\TelegramAudio::open($this->store->root().'/telegram_audio_metadata.sqlite3');
            $now=new DateTimeImmutable('now',new DateTimeZone('UTC'));
            foreach ([30,15,0] as $seconds) {
                $at=$now->modify('-'.$seconds.' seconds');
                \App\AutomaticKimai\TelegramAudio::record($native,$flags,$at);
                \App\AutomaticKimai\AudioRuntime::record($this->store,$at);
            }
            $native=null;
            $audit=(new \App\AutomaticKimai\LegacyCutoverAudit())->inspect($source,$this->store->root(),1,'test-worker');
            self::assertTrue($audit['php_audio_runtime_recent']);
            self::assertSame(1,$audit['blocker_counts']['legacy_audio_metadata_differences']);
            self::assertSame(1,Artisan::call('automatic-kimai:complete-cutover',$options));
            self::assertSame(0,Artisan::call('automatic-kimai:import-legacy',[
                '--legacy-cache'=>$source,'--apply-import'=>true,
            ]));
            // The initial inspection succeeds, then the remote read
            // invalidates the heartbeat before the final authorization.
            $runtime=$this->store->root().'/telegram_audio_php_runtime.json';
            $healthyRuntime=file_get_contents($runtime);
            $markerBefore=$this->store->read('cutover.json');
            self::assertTrue(\App\AutomaticKimai\AudioRuntime::healthy($this->store->root()));
            $state=$this->state();
            $state['expire_audio_runtime_on_get']=true;
            file_put_contents($this->stateFile,json_encode($state,JSON_THROW_ON_ERROR));
            self::assertSame(1,Artisan::call('automatic-kimai:complete-cutover',$options));
            self::assertStringContainsString('CUTOVER_BLOCKED',Artisan::output());
            self::assertFalse(\App\AutomaticKimai\AudioRuntime::healthy($this->store->root()));
            self::assertSame($markerBefore,$this->store->read('cutover.json'));
            self::assertSame(0,$this->state()['post_count']);
            unset($state['expire_audio_runtime_on_get']);
            file_put_contents($this->stateFile,json_encode($state,JSON_THROW_ON_ERROR));
            file_put_contents($runtime,$healthyRuntime);
            // A suspended pre-upgrade handoff cannot be resumed just by
            // revalidating its history. The operator must explicitly resume.
            $this->store->write('cutover.json',$this->verifiedHandoff());
            $path=$this->store->root().'/secrets.enc';
            file_put_contents($path,Crypt::encryptString(json_encode(array_replace(
                $this->store->credentials(),['KIMAI_WRITE_ENABLED'=>'false']
            ),JSON_THROW_ON_ERROR)));
            self::assertTrue($this->store->legacyPublicationHeld());
            self::assertSame(1,Artisan::call('automatic-kimai:complete-cutover',$options));
            self::assertTrue($this->store->legacyPublicationHeld());
            // Fail the directory sync AFTER the encrypted hold is removed
            // but before the durable pending veto can be removed.
            $durability=new class extends \App\AutomaticKimai\PrivateStorageDurability {
                public bool $failed=false;
                public function directory(string $path): void
                {
                    $creds=json_decode(Crypt::decryptString((string)file_get_contents($path.'/secrets.enc')),true,512,JSON_THROW_ON_ERROR);
                    if (!$this->failed&&is_file($path.'/legacy-resume-pending.json')&&
                        !isset($creds['legacy_publication_hold'])) {
                        $this->failed=true;
                        throw new RuntimeException('Injected post-rename directory sync failure');
                    }
                    parent::directory($path);
                }
            };
            $this->app->instance(LocalStore::class,new LocalStore($this->store->root(),$durability));
            try {
                self::assertSame(1,Artisan::call('automatic-kimai:complete-cutover',$options+['--resume-publication'=>true]));
                self::assertTrue($durability->failed);
                self::assertStringContainsString('CUTOVER_BLOCKED',Artisan::output());
            } finally {
                $this->app->instance(LocalStore::class,$this->store);
            }
            $stored=json_decode(Crypt::decryptString((string)file_get_contents($path)),true,512,JSON_THROW_ON_ERROR);
            self::assertArrayNotHasKey('legacy_publication_hold',$stored);
            self::assertFileExists($this->store->root().'/legacy-resume-pending.json');
            self::assertTrue($this->store->legacyPublicationHeld());
            $this->post('http://localhost/manual',$this->entry())->assertSessionHasErrors('manual');
            self::assertSame(0,$this->state()['post_count']);
            self::assertSame(1,Artisan::call('automatic-kimai:complete-cutover',$options));
            // Retry must verify again even though the credential hold is gone.
            self::assertSame(0,Artisan::call('automatic-kimai:complete-cutover',$options+['--resume-publication'=>true]));
            self::assertFalse($this->store->legacyPublicationHeld());
            self::assertSame(PublicationGate::WRITER_FORMAT,$this->store->read('cutover.json')['writer']);
            self::assertFileDoesNotExist($this->store->root().'/legacy-resume-pending.json');
            self::assertNotNull($this->store->read('cutover.json')['audio_runtime_checked_at_utc']);
            // If even the final unlink's directory sync fails, the durable
            // credentials and marker are already valid. Do not say blocked.
            $durability=new class extends \App\AutomaticKimai\PrivateStorageDurability {
                public bool $seenPending=false;
                public bool $failed=false;
                public function directory(string $path): void
                {
                    if (is_file($path.'/legacy-resume-pending.json'))$this->seenPending=true;
                    elseif ($this->seenPending&&!$this->failed) {
                        $this->failed=true;
                        throw new RuntimeException('Injected final unlink sync failure');
                    }
                    parent::directory($path);
                }
            };
            $this->app->instance(LocalStore::class,new LocalStore($this->store->root(),$durability));
            try {
                self::assertSame(1,Artisan::call('automatic-kimai:complete-cutover',$options+['--resume-publication'=>true]));
                self::assertTrue($durability->failed);
                self::assertStringContainsString('CUTOVER_RESUME_INDETERMINATE',Artisan::output());
                self::assertStringNotContainsString('CUTOVER_BLOCKED',Artisan::output());
            } finally {
                $this->app->instance(LocalStore::class,$this->store);
            }
            PublicationGate::assertLegacyCutoverReady($this->store,$this->store->profile(),1);
            self::assertSame(0,Artisan::call('automatic-kimai:complete-cutover',$options+['--resume-publication'=>true]));

            $stored=json_decode(Crypt::decryptString((string)file_get_contents($path)),true,512,JSON_THROW_ON_ERROR);
            self::assertArrayNotHasKey('KIMAI_WRITE_ENABLED',$stored);
            self::assertArrayNotHasKey('legacy_publication_hold',$stored);
            self::assertSame(0,Artisan::call('automatic-kimai:complete-cutover',$options));
            PublicationGate::assertLegacyCutoverReady($this->store,$this->store->profile(),1);
            $this->connect(str_replace('127.0.0.1','localhost',$this->url));
            $this->post('http://localhost/manual',$this->entry())->assertSessionHasErrors('manual');
            self::assertSame(0,$this->state()['post_count']);
            self::assertSame(0,Artisan::call('automatic-kimai:complete-cutover',$options));
            self::assertSame($this->store->legacyHandoffGeneration(),
                $this->store->read('cutover.json')['connection_generation']);
            $this->post('http://localhost/manual',$this->entry())
                ->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('ok');
            self::assertSame(1,$this->state()['post_count']);
        } finally {
            foreach (glob($source.'/cooperator_agent_state/*')?:[] as $file)@unlink($file);
            @rmdir($source.'/cooperator_agent_state');
            foreach (glob($source.'/*')?:[] as $file)@unlink($file);
            @rmdir($source);
        }
    }

    public function test_scheduled_approved_publisher_requires_current_consent(): void
    {
        $this->connect();
        self::assertSame(1,Artisan::call('automatic-kimai:publish-approved',['--post-approved'=>true]));
        $this->store->saveProfile(new Profile(array_replace($this->store->profile()->toArray(),[
            'sync_mode'=>'preview_nonbillable','allow_auto_nonbillable_preview'=>true,
        ])));
        $this->store->saveCredentials(['KIMAI_AUTO_PREVIEW_OPT_IN'=>'true']);
        self::assertSame(0,Artisan::call('automatic-kimai:publish-approved',['--post-approved'=>true]));
        $this->connect();
        self::assertSame(1,Artisan::call('automatic-kimai:publish-approved',['--post-approved'=>true]));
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
        $generation=$this->store->legacyHandoffGeneration();
        $this->connect($this->url.'/');
        self::assertSame($generation,$this->store->legacyHandoffGeneration());
        PublicationGate::assertLegacyCutoverReady($this->store,$this->store->profile(),1);
        self::assertTrue($this->store->read('cutover.json')['supervised_cutover_completed']);
        $this->connect(str_replace('127.0.0.1','localhost',$this->url));
        self::assertTrue($this->store->read('cutover.json')['supervised_cutover_completed']);
        self::assertNotNull($this->store->legacyHandoffGeneration());
        $this->post('http://localhost/manual',$this->entry())->assertSessionHasErrors('manual');
        self::assertSame(0,$this->state()['post_count']);
    }

    public function test_native_authorization_cannot_follow_endpoint_or_token_changes(): void
    {
        $this->connect();
        $this->connect($this->url.'/');
        self::assertTrue(PublicationGate::hasNativeOrigin($this->store,1));
        // A new server with the same numeric user ID is not the same account.
        $this->connect(str_replace('127.0.0.1','localhost',$this->url));
        self::assertFalse(PublicationGate::hasNativeOrigin($this->store));
        $this->post('http://localhost/manual',$this->entry())->assertSessionHasErrors('manual');
        $this->connect();
        self::assertFalse(PublicationGate::hasNativeOrigin($this->store));
        self::assertSame(0,$this->state()['post_count']);
        self::assertSame(0,Artisan::call('automatic-kimai:complete-cutover',[
            '--native-upgrade'=>true,'--verified-exclusive-writer'=>true,
        ]));
        self::assertTrue(PublicationGate::hasNativeOrigin($this->store,1));

        // A portable credential-bearing restore does not know whether a new
        // token belongs to the same user. Even changing it back requires
        // fresh verification rather than reusing the earlier authorization.
        $snapshot=\App\AutomaticKimai\SettingsSnapshot::fromStore($this->store,true);
        $replacement=$snapshot;
        $replacement['credentials']['KIMAI_API_TOKEN']='different-fixture-token';
        \App\AutomaticKimai\SettingsSnapshot::restore($this->store,$replacement);
        self::assertFalse(PublicationGate::hasNativeOrigin($this->store));
        \App\AutomaticKimai\SettingsSnapshot::restore($this->store,$snapshot);
        self::assertFalse(PublicationGate::hasNativeOrigin($this->store));
        $this->post('http://localhost/manual',$this->entry())->assertSessionHasErrors('manual');
        self::assertSame(0,$this->state()['post_count']);
        self::assertSame(0,Artisan::call('automatic-kimai:complete-cutover',[
            '--native-upgrade'=>true,'--verified-exclusive-writer'=>true,
        ]));
        $this->post('http://localhost/manual',$this->entry())
            ->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('ok');
        self::assertSame(1,$this->state()['post_count']);
    }

    public function test_restoring_settings_on_new_device_does_not_authorize_publication(): void
    {
        $source=new LocalStore($this->store->root().'/backup-origin');
        try {
            $source->saveProfile(new Profile([
                'profile_id'=>'test-worker','timezone'=>'America/Sao_Paulo',
                'customer_id'=>2,'project_id'=>41,'activity_id'=>25,
            ]));
            $source->saveCredentials([
                'KIMAI_BASE_URL'=>$this->url,'KIMAI_API_TOKEN'=>$this->token,
                'KIMAI_AUTO_PREVIEW_OPT_IN'=>'true',
            ]);
            PublicationGate::confirmNativeOrigin($source,1,true);
            $source->write('cutover.json',$this->verifiedHandoff());
            $snapshot=\App\AutomaticKimai\SettingsSnapshot::fromStore($source,true);
            \App\AutomaticKimai\SettingsSnapshot::restore($this->store,$snapshot);
            self::assertFalse(PublicationGate::hasNativeOrigin($this->store));
            self::assertTrue(PublicationGate::needsNativeConfirmation($this->store));
            self::assertFileDoesNotExist($this->store->root().'/cutover.json');
            $this->post('http://localhost/manual',$this->entry())->assertSessionHasErrors('manual');
            // Saving the restored connection again is not fresh setup.
            $this->connect();
            self::assertFalse(PublicationGate::hasNativeOrigin($this->store));
            $this->post('http://localhost/manual',$this->entry())->assertSessionHasErrors('manual');
            self::assertSame(0,$this->state()['post_count']);
            // The same operator verification used for old native installs
            // authorizes a restored device after external exclusivity checks.
            self::assertSame(0,Artisan::call('automatic-kimai:complete-cutover',[
                '--native-upgrade'=>true,'--verified-exclusive-writer'=>true,
            ]));
            $this->post('http://localhost/manual',$this->entry())
                ->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('ok');
            self::assertSame(1,$this->state()['post_count']);
        } finally {
            foreach (glob($source->root().'/*')?:[] as $path)@unlink($path);
            @rmdir($source->root());
        }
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
        self::assertTrue($this->store->read('cutover.json')['supervised_cutover_completed']);
        self::assertNotNull($this->store->legacyHandoffGeneration());
        $this->post('http://localhost/manual',$this->entry())->assertSessionHasErrors('manual');
        self::assertSame(0,$this->state()['post_count']);
    }
}
