<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\AutomaticKimai\HttpTransport;
use App\AutomaticKimai\LocalStore;
use App\AutomaticKimai\Profile;
use App\AutomaticKimai\SyncEngine;
use DateTimeImmutable;
use ReflectionMethod;
use Tests\TestCase;

final class OptionalNextcloudSourcesTest extends TestCase
{
    private string $dir;
    private LocalStore $local;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir=sys_get_temp_dir().'/kimai-optional-nextcloud-'.bin2hex(random_bytes(6));
        $this->local=new LocalStore($this->dir);
        $this->app->instance(LocalStore::class,$this->local);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/*')?:[] as $file) {
            if (is_file($file))@unlink($file);
        }
        @rmdir($this->dir);
        parent::tearDown();
    }

    public function test_unconfigured_optional_sources_are_reported_without_network_or_cycle_failure(): void
    {
        $this->local->setSources([
            'nextcloud_calendar'=>true,
            'nextcloud_talk'=>true,
            'nextcloud_mail'=>true,
            'nextcloud_activity'=>true,
        ]);
        $this->local->write('nextcloud_talk_context.json',[
            'own_actions'=>[['utc'=>'2026-11-14T11:00:00Z']],
        ]);
        $this->local->write('nextcloud_activity_context.json',[
            'own_actions'=>[['utc'=>'2026-11-14T11:00:00Z']],
        ]);
        $this->local->write('nextcloud_mail_context.json',[
            'sent_actions'=>[['utc'=>'2026-11-14T12:00:00Z']],
        ]);
        $this->local->write('telegram_scoped_history.json',[
            'scoped_client_chats'=>[
                ['observations'=>[['timestamp_utc'=>'2026-11-14T10:00:00Z','outgoing'=>true]]],
            ],
        ]);
        $this->local->write('github_context.json',[
            'events'=>[['timestamp_utc'=>'2026-11-14T10:00:00Z','kind'=>'IssueCommentEvent']],
        ]);
        $requests=0;
        $http=new HttpTransport(static function()use(&$requests) {
            $requests++;
            throw new \RuntimeException('Unexpected request');
        });
        $engine=new SyncEngine($this->local,null,$http);
        $profile=new Profile([
            'profile_id'=>'worker',
            'timezone'=>'America/Sao_Paulo',
            'customer_id'=>2,'project_id'=>41,'activity_id'=>25,
        ]);
        $external=new ReflectionMethod(SyncEngine::class,'external');
        $sourceStatuses=$external->invoke($engine,$profile,[],
            new DateTimeImmutable('2026-11-14T12:00:00-03:00'));
        self::assertSame(
            ['status'=>'needs_connection','events'=>0],
            $sourceStatuses['nextcloud_calendar']
        );
        self::assertSame(
            ['status'=>'needs_connection','own_actions'=>0],
            $sourceStatuses['nextcloud_talk']
        );
        self::assertSame(
            ['status'=>'needs_connection','own_actions'=>0],
            $sourceStatuses['nextcloud_activity']
        );
        self::assertSame(
            ['status'=>'needs_connection','sent_actions'=>0],
            $sourceStatuses['nextcloud_mail']
        );
        self::assertSame(0,$requests);
        $anchors=new ReflectionMethod(SyncEngine::class,'actionAnchors');
        self::assertSame([], $anchors->invoke($engine,$profile,$sourceStatuses),
            'Disabled or unavailable provider metadata must not imply human activity');
        $response=$this->get('http://localhost/?view=overview')->assertOk();
        $response->assertSee('Nextcloud ainda não conectado.');
        $response->assertSee('conecte sua conta pelo navegador');
    }

    public function test_new_sources_collect_only_on_opt_in_and_are_never_used_from_stale_cache(): void
    {
        $this->local->saveCredentials([
            'NEXTCLOUD_URL'=>'https://cloud.example.org',
            'NEXTCLOUD_USERNAME'=>'worker',
            'NEXTCLOUD_LOGIN_NAME'=>'worker@example.org',
            'NEXTCLOUD_APP_PASSWORD'=>'test-only-secret',
        ]);
        $this->local->write('nextcloud_activity_context.json',[
            'own_actions'=>[['utc'=>'2026-11-14T11:00:00Z']],
        ]);
        $this->local->write('nextcloud_mail_context.json',[
            'sent_actions'=>[['utc'=>'2026-11-14T12:00:00Z']],
        ]);
        $requests=0;
        $http=new HttpTransport(static function($method,$url)use(&$requests) {
            $requests++;
            if (str_contains($url,'apps/activity'))return [
                'status'=>200,'body'=>json_encode([
                    'ocs'=>['meta'=>['statuscode'=>200],'data'=>[
                        ['activity_id'=>9,'datetime'=>gmdate(DATE_ATOM,1794654000),'user'=>'worker',
                            'app'=>'files','type'=>'file_changed','subject'=>'private'],
                    ]],
                ],JSON_THROW_ON_ERROR),
            ];
            if (str_contains($url,'/api/accounts'))return [
                'status'=>200,'body'=>json_encode([[
                    'sentMailboxId'=>5,'isDelegated'=>false,
                ]],JSON_THROW_ON_ERROR),
            ];
            if (str_contains($url,'mailboxId=5'))return [
                'status'=>200,'body'=>json_encode([[
                    'databaseId'=>8,'dateInt'=>1794654000,
                    'subject'=>'private subject','previewText'=>'private preview',
                ]],JSON_THROW_ON_ERROR),
            ];
            throw new \RuntimeException('Unexpected read');
        });
        $engine=new SyncEngine($this->local,null,$http);
        $profile=new Profile([
            'profile_id'=>'worker','timezone'=>'America/Sao_Paulo',
            'customer_id'=>2,'project_id'=>41,'activity_id'=>25,
        ]);
        $time=new DateTimeImmutable('2026-11-15T12:00:00Z');
        $external=new ReflectionMethod(SyncEngine::class,'external');
        $anchors=new ReflectionMethod(SyncEngine::class,'actionAnchors');
        $this->local->setSources(['nextcloud_activity'=>true,'nextcloud_mail'=>true]);
        $status=$external->invoke($engine,$profile,$this->local->credentials(),$time);
        self::assertSame('ok',$status['nextcloud_activity']['status']);
        self::assertSame('ok',$status['nextcloud_mail']['status']);
        self::assertSame(3,$requests);
        self::assertCount(2,$anchors->invoke($engine,$profile,$status));
        self::assertStringNotContainsString('private',
            json_encode($this->local->read('nextcloud_activity_context.json')));
        self::assertStringNotContainsString('private',
            json_encode($this->local->read('nextcloud_mail_context.json')));
        $this->local->setSources(['nextcloud_activity'=>false,'nextcloud_mail'=>false]);
        $requests=0;
        $disabled=$external->invoke($engine,$profile,$this->local->credentials(),$time);
        self::assertArrayNotHasKey('nextcloud_activity',$disabled);
        self::assertArrayNotHasKey('nextcloud_mail',$disabled);
        self::assertSame(0,$requests);
        self::assertSame([],$anchors->invoke($engine,$profile,$disabled));
    }

    private function seedTelegramContext(): array
    {
        $profile=new Profile([
            'profile_id'=>'worker','timezone'=>'America/Sao_Paulo',
            'customer_id'=>2,'project_id'=>41,'activity_id'=>25,
            'work_messenger_dialog_ids'=>[-100123],
            'work_messenger_group_titles'=>['-100123'=>'Authorized work group'],
        ]);
        $this->local->saveProfile($profile);
        $this->local->setSources(['telegram_setup'=>true,'telegram'=>true]);
        $at=new DateTimeImmutable('2026-11-15T13:00:00-03:00');
        $hash=\App\AutomaticKimai\CanonicalJson::digest([
            'profile'=>$profile->get('profile_id'),
            'ids'=>$profile->get('work_messenger_dialog_ids'),
        ],false);
        $this->local->write('telegram_selected_account.json',[
            'account_id'=>103456,
            'selection_digest'=>\App\AutomaticKimai\TelegramGroupSelection::accountSelectionDigest(
                103456,$profile),
        ]);
        $this->local->write('telegram_scan_cursor.json',[
            'selection_hash'=>$hash,'account_id'=>103456,
            'last_success_utc'=>$at->format('c'),
            'next_index'=>0,'selected_groups'=>1,
        ]);
        $this->local->write('telegram_scoped_history.json',[
            'no_message_bodies_stored'=>true,'matched_dialog_count'=>1,
            'incomplete_round'=>false,'scoped_client_chats'=>[[
                'dialog_id'=>-100123,
                'observations'=>[[
                    'timestamp_utc'=>'2026-11-15T15:55:00+00:00',
                    'outgoing'=>true,
                ]],
            ]],
        ]);
        return [$profile,$at];
    }

    public function test_telegram_network_is_decoupled_from_kimai_analysis_cycle(): void
    {
        [$profile,$at]=$this->seedTelegramContext();
        $requests=0;
        $http=new HttpTransport(static function()use(&$requests){
            $requests++;
            throw new \RuntimeException('No network calls are permitted');
        });
        $engine=new SyncEngine($this->local,null,$http);
        $external=new ReflectionMethod(SyncEngine::class,'external');
        $anchors=new ReflectionMethod(SyncEngine::class,'actionAnchors');
        $states=$external->invoke($engine,$profile,[],$at);
        self::assertSame(0,$requests);
        self::assertSame('ok',$states['telegram']['status']);
        self::assertCount(1,$anchors->invoke($engine,$profile,$states,null,$at));
        $stale=$external->invoke($engine,$profile,[],$at->modify('+3 hours'));
        self::assertSame('needs_collection',$stale['telegram']['status']);
        self::assertSame([],$anchors->invoke($engine,$profile,$stale));
        $different=new Profile(array_replace($profile->toArray(),[
            'work_messenger_dialog_ids'=>[-100456],
            'work_messenger_group_titles'=>['-100456'=>'Another group'],
        ]));
        $changed=$external->invoke($engine,$different,[],$at);
        self::assertSame('needs_collection',$changed['telegram']['status']);
        self::assertSame([],$anchors->invoke($engine,$different,$changed));
        // Neither check relies on a previously cleared cache.
        self::assertSame('ok',$external->invoke($engine,$profile,[],$at)['telegram']['status']);
        self::assertSame(0,$requests);
    }

    public function test_telegram_corrupt_history_is_rejected_with_a_fresh_cursor(): void
    {
        [$profile,$at]=$this->seedTelegramContext();
        $engine=new SyncEngine($this->local);
        $external=new ReflectionMethod(SyncEngine::class,'external');
        $anchors=new ReflectionMethod(SyncEngine::class,'actionAnchors');
        $states=$external->invoke($engine,$profile,[],$at);
        self::assertSame('ok',$states['telegram']['status']);
        self::assertCount(1,$anchors->invoke($engine,$profile,$states,null,$at));
        file_put_contents($this->local->root().'/telegram_scoped_history.json','{broken json');
        chmod($this->local->root().'/telegram_scoped_history.json',0600);
        $corrupt=$external->invoke($engine,$profile,[],$at);
        self::assertSame('needs_collection',$corrupt['telegram']['status']);
        self::assertSame([],$anchors->invoke($engine,$profile,$corrupt));
    }

    public function test_telegram_revocation_invalidates_prevalidated_context(): void
    {
        [$profile,$at]=$this->seedTelegramContext();
        $engine=new SyncEngine($this->local);
        $external=new ReflectionMethod(SyncEngine::class,'external');
        $anchors=new ReflectionMethod(SyncEngine::class,'actionAnchors');
        $states=$external->invoke($engine,$profile,[],$at);
        self::assertSame('ok',$states['telegram']['status']);
        self::assertCount(1,$anchors->invoke($engine,$profile,$states,null,$at));
        // A consent change after the initial status read must prevent use
        // of the previously validated history in the final local analysis.
        $this->local->setSources(['telegram'=>false]);
        self::assertSame([],$anchors->invoke($engine,$profile,$states,null,$at));
        $this->local->setSources(['telegram'=>true]);
        self::assertSame([],$anchors->invoke($engine,$profile,$states,null,$at));
    }

    public function test_disabled_telegram_state_lock_does_not_block_analysis(): void
    {
        $profile=new Profile([
            'profile_id'=>'worker','timezone'=>'America/Sao_Paulo',
            'customer_id'=>2,'project_id'=>41,'activity_id'=>25,
        ]);
        $this->local->saveProfile($profile);
        $this->local->setSources(['telegram'=>false]);
        $this->local->saveCredentials([
            'KIMAI_BASE_URL'=>'https://kimai.example.org','KIMAI_API_TOKEN'=>'fixture-token',
        ]);
        $watcher=new \App\AutomaticKimai\ActivityWatchClient('http://127.0.0.1:5600',static fn()=>[]);
        $api=new \App\AutomaticKimai\KimaiClient('https://kimai.example.org','fixture-token',
            static function ($method,$path) {
                self::assertSame('GET',$method);
                return ['status'=>200,'body'=>match($path) {
                    '/users/me'=>['id'=>1,'timezone'=>'America/Sao_Paulo'],
                    '/customers'=>[['id'=>2,'name'=>'Fixture','visible'=>true]],
                    '/projects'=>[['id'=>41,'customer'=>2,'visible'=>true]],
                    '/activities'=>[['id'=>25,'project'=>41,'visible'=>true]],
                    '/timesheets'=>[],
                    default=>throw new \RuntimeException('Unexpected GET'),
                }];
            });
        $other=new LocalStore($this->local->root());
        $other->withTelegramStateLock(function () use ($watcher,$api) {
            $engine=new SyncEngine($this->local,$watcher,null,$api);
            $status=$engine->run(false,false,new DateTimeImmutable('2026-11-15T13:00:00-03:00'));
            self::assertSame('success',$status['result']);
            self::assertFileExists($this->local->root().'/review.json');
            self::assertArrayNotHasKey('telegram',$this->local->report()['sources']);
        });
    }

    public function test_busy_telegram_does_not_erase_report_after_confirmed_kimai_write(): void
    {
        // The companion PR removes the old writer flag. This fixture works
        // both before and after that independently mergeable change.
        $nativeGate=method_exists($this->local,'isFreshInstallation');
        [$seed,$at]=$this->seedTelegramContext();
        $profile=new Profile(array_replace($seed->toArray(),[
            'sync_mode'=>'preview_nonbillable','allow_auto_nonbillable_preview'=>true,'lookback_days'=>1,
        ]));
        $this->local->saveProfile($profile);
        $credentials=[
            'KIMAI_BASE_URL'=>'https://kimai.example.org','KIMAI_API_TOKEN'=>'fixture-token',
            'KIMAI_AUTO_PREVIEW_OPT_IN'=>'true',
        ];
        if (!$nativeGate) {
            $credentials['KIMAI_WRITE_ENABLED']='true';
            $this->local->write('cutover.json',[
                'writer'=>'php','supervised_cutover_completed'=>true,
                'legacy_publisher_stopped'=>true,'history_caught_up'=>true,
                'verified_user_id'=>1,'profile_id'=>$profile->get('profile_id'),
                'history_snapshot_sha256'=>str_repeat('a',64),'verified_at_utc'=>gmdate('c'),
            ]);
        }
        $this->local->saveCredentials($credentials);
        if ($nativeGate)\App\AutomaticKimai\PublicationGate::confirmNativeOrigin($this->local,1,true);
        $day=$at->format('Y-m-d');
        $this->local->write('aw_sanitized_'.$day.'.json',[
            'local_date'=>$day,'events'=>[[
                'start'=>$day.'T09:00:00-03:00','end'=>$day.'T10:00:00-03:00',
                'url_kind'=>'github','afk'=>false,'idle_status_known'=>true,'private'=>false,
            ]],
        ]);
        $this->local->write('review.json',['days'=>[],'old_report'=>true]);
        $rows=[];$posts=0;$lock=null;
        $api=new \App\AutomaticKimai\KimaiClient('https://kimai.example.org','fixture-token',
            function ($method,$path,$params,$payload) use (&$rows,&$posts,&$lock) {
                if ($method==='POST'&&$path==='/timesheets') {
                    $posts++;
                    $rows[]=array_replace($payload,[
                        'id'=>555,'user'=>1,'begin'=>$payload['begin'].'-03:00',
                        'end'=>$payload['end'].'-03:00','duration'=>3600,
                        'billable'=>false,'exported'=>false,
                    ]);
                    // Telegram was available at the start of the cycle.
                    // Contend only after Kimai has accepted the write.
                    $lock=fopen($this->local->root().'/monitor-telegram-state.lock','c');
                    self::assertTrue(flock($lock,LOCK_EX|LOCK_NB));
                    return ['status'=>201,'body'=>['id'=>555]];
                }
                self::assertSame('GET',$method);
                return ['status'=>200,'body'=>match($path) {
                    '/users/me'=>['id'=>1,'timezone'=>'America/Sao_Paulo'],
                    '/customers'=>[['id'=>2,'name'=>'Fixture','visible'=>true]],
                    '/projects'=>[['id'=>41,'customer'=>2,'visible'=>true]],
                    '/activities'=>[['id'=>25,'project'=>41,'visible'=>true]],
                    '/timesheets'=>$rows,
                    default=>throw new \RuntimeException('Unexpected GET'),
                }];
            });
        $watcher=new \App\AutomaticKimai\ActivityWatchClient('http://127.0.0.1:5600',static fn()=>[]);
        try {
            $status=(new SyncEngine($this->local,$watcher,null,$api))->run(true,false,$at);
            self::assertSame(1,$posts);
            self::assertSame(1,$status['remote_writes']);
            self::assertSame('success',$status['result']);
            $report=$this->local->report();
            self::assertArrayNotHasKey('old_report',$report);
            self::assertSame('state_lock_busy',$report['sources']['telegram']['reason']);
            self::assertSame(0,$report['sources']['telegram']['matched_dialogs']);
            self::assertSame('reconciled',$report['days'][0]['sessions'][0]['result']['status']);
        } finally {
            if (is_resource($lock)) {flock($lock,LOCK_UN);fclose($lock);}
        }
    }

    public function test_unattended_cycle_does_not_publish_stale_telegram_context_after_revocation(): void
    {
        $profile=new Profile([
            'profile_id'=>'worker','timezone'=>'America/Sao_Paulo',
            'customer_id'=>2,'project_id'=>41,'activity_id'=>25,
            'work_messenger_dialog_ids'=>[-100123],
            'work_messenger_group_titles'=>['-100123'=>'Authorized work group'],
        ]);
        $this->local->saveProfile($profile);
        $this->local->setSources(['telegram_setup'=>true,'telegram'=>true]);
        $this->local->saveCredentials([
            'KIMAI_BASE_URL'=>'https://kimai.example.org','KIMAI_API_TOKEN'=>'fixture-token',
        ]);
        $at=new DateTimeImmutable('2026-11-15T13:00:00-03:00');
        $this->local->write('telegram_selected_account.json',[
            'account_id'=>103456,
            'selection_digest'=>\App\AutomaticKimai\TelegramGroupSelection::accountSelectionDigest(103456,$profile),
        ]);
        \App\AutomaticKimai\TelegramScanState::commit($this->local,[
            'no_message_bodies_stored'=>true,'matched_dialog_count'=>1,
            'scoped_client_chats'=>[[
                'dialog_id'=>-100123,
                'observations'=>[['timestamp_utc'=>'2026-11-15T15:55:00+00:00','outgoing'=>true]],
            ]],
        ],[],[
            'selection_hash'=>\App\AutomaticKimai\CanonicalJson::digest([
                'profile'=>'worker','ids'=>[-100123],
            ],false),
            'account_id'=>103456,'last_success_utc'=>$at->format('c'),
        ]);
        $watcher=new \App\AutomaticKimai\ActivityWatchClient('http://127.0.0.1:5600',static fn()=>[]);
        $revoked=false;$writes=0;
        $api=new \App\AutomaticKimai\KimaiClient('https://kimai.example.org','fixture-token',
            function ($method,$path,$params,$payload) use (&$revoked,&$writes) {
                if ($method!=='GET') {
                    $writes++;
                    throw new \RuntimeException('Unexpected remote write');
                }
                if ($path==='/timesheets'&&!$revoked) {
                    // At this point external() has already read the valid
                    // Telegram snapshot. A second request revokes consent.
                    (new LocalStore($this->local->root()))->setSources(['telegram'=>false]);
                    $revoked=true;
                }
                return ['status'=>200,'body'=>match($path) {
                    '/users/me'=>['id'=>1,'timezone'=>'America/Sao_Paulo'],
                    '/customers'=>[['id'=>2,'name'=>'Fixture','visible'=>true]],
                    '/projects'=>[['id'=>41,'customer'=>2,'visible'=>true]],
                    '/activities'=>[['id'=>25,'project'=>41,'visible'=>true]],
                    '/timesheets'=>[],
                    default=>throw new \RuntimeException('Unexpected GET'),
                }];
            });
        $engine=new SyncEngine($this->local,$watcher,null,$api);
        $status=(new ReflectionMethod(SyncEngine::class,'external'))->invoke($engine,$profile,[],$at);
        self::assertSame('ok',$status['telegram']['status']);
        try {
            $engine->run(false,false,$at);
            $report=$this->local->report();
            self::assertSame('disabled',$report['sources']['telegram']['status']);
            self::assertSame(0,$report['sources']['telegram']['matched_dialogs']);
        } catch (\RuntimeException $e) {
            // A combined installation may reject the entire cycle when its
            // publication settings change. It must not commit a stale report.
            self::assertStringContainsString('configurações mudaram',$e->getMessage());
            self::assertFileDoesNotExist($this->local->root().'/review.json');
        }
        self::assertTrue($revoked);
        self::assertSame(0,$writes);
        self::assertSame([], \App\AutomaticKimai\TelegramScanState::read($this->local)['history']);
    }

    public function test_source_selection_can_precede_nextcloud_login_without_creating_credentials(): void
    {
        $this->post('http://localhost/sources',['source_nextcloud_talk'=>'1'])
            ->assertRedirect();
        self::assertTrue($this->local->sources()['nextcloud_talk']);
        self::assertSame([], $this->local->credentials());
        $this->get('http://localhost/?view=nextcloud')->assertOk()
            ->assertSee('Conectar pelo navegador');
    }

}
