<?php
declare(strict_types=1);

namespace Tests\Unit\AutomaticKimai;

use App\AutomaticKimai\LocalStore;
use App\AutomaticKimai\Profile;
use App\AutomaticKimai\TelegramCollector;
use App\AutomaticKimai\TelegramScanState;
use App\AutomaticKimai\MonitoringJobLock;
use App\AutomaticKimai\TelegramGroupSelection;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class TelegramUnlimitedSelectionTest extends TestCase
{
    private string $dir;
    private LocalStore $store;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir=sys_get_temp_dir().'/kimai-tg-unlimited-'.bin2hex(random_bytes(8));
        mkdir($this->dir,0700);
        $this->store=new LocalStore($this->dir);
        $this->store->setSources(['telegram_setup'=>true,'telegram'=>true]);
        $ids=array_map(static fn(int $i)=>-1000000-$i,range(1,250));
        $titles=[];
        foreach ($ids as $id)$titles[(string)$id]='Equipe '.abs($id);
        $this->store->saveProfile(new Profile([
            'profile_id'=>'worker','timezone'=>'America/Sao_Paulo',
            'customer_id'=>2,'project_id'=>41,'activity_id'=>25,
            'work_messenger_dialog_ids'=>$ids,
            'work_messenger_labels'=>array_values($titles),
            'work_messenger_group_titles'=>$titles,
        ]));
        $this->store->write('telegram_selected_account.json',[
            'account_id'=>103456,
            'selection_digest'=>TelegramGroupSelection::accountSelectionDigest(
                103456,$this->store->profile()),
            'verified_at_utc'=>'2026-11-15T15:00:00+00:00',
        ]);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/*')?:[] as $file) {
            if (is_file($file))@unlink($file);
        }
        @rmdir($this->dir);
        parent::tearDown();
    }

    private function fake(): object
    {
        return new class {
            public array $queries=[];
            public int $failOn=0;
            public int $account=103456;
            public function selfId(): int {return $this->account;}
            public function dialogs(): array
            {
                throw new RuntimeException('Must not enumerate unrelated chats');
            }
            public function history(int $id,int $limit): array
            {
                if ($this->failOn!==0 && $this->failOn===$id) {
                    throw new RuntimeException('Fake network outage');
                }
                $this->queries[]=['id'=>$id,'limit'=>$limit];
                return [[
                    'id'=>123,'date'=>1794750000,'out'=>true,
                    'message'=>'Confidential business message never persisted',
                    'media'=>null,
                ]];
            }
            public function readHistory(): never
            {
                throw new RuntimeException('Read receipts are forbidden');
            }
        };
    }

    public function test_250_groups_are_scanned_in_bounded_rotating_batches_without_read_receipts(): void
    {
        $client=$this->fake();
        $now=new DateTimeImmutable('2026-11-15T16:00:00+00:00');
        $last=null;
        for ($cycle=0;$cycle<11;$cycle++) {
            $last=(new TelegramCollector($this->store))->scan($client,
                $now->modify('+'.$cycle.' minutes'));
            self::assertLessThanOrEqual(TelegramCollector::GROUPS_PER_CYCLE,
                $last['groups_scanned_in_cycle']);
            self::assertSame(250,$last['selected_groups']);
            self::assertFalse($last['read_receipts_sent']);
            self::assertSame(0,$last['remote_writes']);
        }
        self::assertCount(250,$client->queries);
        self::assertCount(250,array_unique(array_column($client->queries,'id')));
        foreach ($client->queries as $query)self::assertLessThanOrEqual(600,$query['limit']);
        self::assertSame(0,$last['remaining_in_round']);
        $snapshot=TelegramScanState::read($this->store)['history'];
        self::assertSame(250,$snapshot['matched_dialog_count']);
        self::assertCount(250,$snapshot['scoped_client_chats']);
        self::assertTrue($snapshot['no_message_bodies_stored']);
        self::assertFalse($snapshot['read_receipts_sent']);
        self::assertStringNotContainsString('Confidential business',
            json_encode($snapshot));
        self::assertSame(0,fileperms($this->dir.'/'.TelegramScanState::FILE)&0077);
    }

    public function test_network_failure_does_not_advance_scan_cursor_or_store_partial_snapshot(): void
    {
        $client=$this->fake();
        $now=new DateTimeImmutable('2026-11-15T16:00:00+00:00');
        (new TelegramCollector($this->store))->scan($client,$now);
        $cursor=TelegramScanState::read($this->store)['cursor'];
        $old=TelegramScanState::read($this->store)['history'];
        $client->failOn=-1000000-25;
        try {
            (new TelegramCollector($this->store))->scan($client,$now->modify('+1 minute'));
            self::fail('Network failure must stop this page');
        } catch (RuntimeException) {
            self::assertSame($cursor,TelegramScanState::read($this->store)['cursor']);
            self::assertSame($old,TelegramScanState::read($this->store)['history']);
        }
        $client->failOn=0;
        $result=(new TelegramCollector($this->store))->scan($client,$now->modify('+2 minutes'));
        self::assertSame(24,$result['groups_scanned_in_cycle']);
        self::assertCount(48,TelegramScanState::read($this->store)['history']['scoped_client_chats']);
    }

    public function test_revoking_consent_during_inflight_history_discards_batch(): void
    {
        $client=new class($this->store) {
            public function __construct(private LocalStore $store) {}
            public function selfId(): int {return 103456;}
            public function history(int $id,int $limit): array
            {
                $this->store->setSources(['telegram'=>false]);
                return [['id'=>123,'date'=>1794750000,'out'=>true,
                    'message'=>'Must never be stored after consent revocation']];
            }
            public function dialogs(): never
            {
                throw new RuntimeException('Unrelated dialogs forbidden');
            }
        };
        try {
            (new TelegramCollector($this->store))->scan($client,
                new DateTimeImmutable('2026-11-15T16:00:00+00:00'));
            self::fail('Consent revocation must abort data persistence');
        } catch (RuntimeException) {
            self::assertFalse($this->store->sources()['telegram']);
            self::assertSame([],TelegramScanState::read($this->store)['history']);
            self::assertSame([],TelegramScanState::read($this->store)['cursor']);
        }
    }

    public function test_another_telegram_account_cannot_inherit_the_selected_groups(): void
    {
        $client=$this->fake();
        $client->account=999888;
        try {
            (new TelegramCollector($this->store))->scan($client,
                new DateTimeImmutable('2026-11-15T16:00:00+00:00'));
            self::fail('A different account must not reuse selected peer IDs');
        } catch (RuntimeException) {
            self::assertSame([],$client->queries);
            self::assertSame([],TelegramScanState::read($this->store)['history']);
        }
    }

    public function test_external_and_desktop_scans_cannot_overlap_for_same_profile(): void
    {
        $client=$this->fake();
        MonitoringJobLock::run($this->store,'telegram',function () use ($client) {
            try {
                (new TelegramCollector(new LocalStore($this->dir)))->scan($client);
                self::fail('Concurrent collector started');
            } catch (RuntimeException $e) {
                self::assertStringContainsString('already running',$e->getMessage());
            }
            self::assertSame([],$client->queries);
            self::assertSame([],TelegramScanState::read($this->store)['history']);
        });
        (new TelegramCollector($this->store))->scan($client,new DateTimeImmutable('2026-11-15T16:00:00+00:00'));
        self::assertCount(24,$client->queries);
    }

    public function test_combined_state_is_one_commit_and_reads_old_format_on_upgrade(): void
    {
        $this->store->write('telegram_scoped_history.json',['old'=>'history']);
        $this->store->write('telegram_read_progress.json',['old'=>'progress']);
        $this->store->write('telegram_scan_cursor.json',['old'=>'cursor']);
        self::assertSame([
            'history'=>['old'=>'history'],'progress'=>['old'=>'progress'],'cursor'=>['old'=>'cursor'],
        ],TelegramScanState::read($this->store));
        $previous=TelegramScanState::read($this->store);
        // Simulate interruption before atomic rename: a partial temp file
        // never changes the last committed snapshot.
        $this->store->write(TelegramScanState::FILE.'.interrupted.tmp',['history'=>['new'=>1]]);
        self::assertSame($previous,TelegramScanState::read($this->store));
        TelegramScanState::commit($this->store,['new'=>'history'],['new'=>'progress'],['new'=>'cursor']);
        self::assertSame([
            'history'=>['new'=>'history'],'progress'=>['new'=>'progress'],'cursor'=>['new'=>'cursor'],
        ],TelegramScanState::read($this->store));
        TelegramScanState::clear($this->store);
        self::assertSame(['history'=>[],'progress'=>[],'cursor'=>[]],TelegramScanState::read($this->store));
        self::assertSame([],$this->store->read('telegram_scan_cursor.json'));
    }

    public function test_label_only_scan_cannot_commit_after_disconnect_and_reconnect_with_same_labels(): void
    {
        $profile=new Profile(array_replace($this->store->profile()->toArray(),[
            'work_messenger_dialog_ids'=>[],'work_messenger_group_titles'=>[],
            'work_messenger_labels'=>['Equipe'],
        ]));
        $this->store->saveProfile($profile);
        $client=new class($this->store,$profile) {
            public function __construct(private LocalStore $store,private Profile $profile) {}
            public function dialogs(): array {return [['id'=>-100123,'title'=>'Equipe','peer'=>-100123]];}
            public function history(int $peer,int $limit): array
            {
                (new \App\AutomaticKimai\TelegramWebLogin($this->store))->disconnect(new class {
                    public function logout(): void {}
                });
                // Re-enable the same labels on another session.
                $this->store->saveProfile($this->profile);
                $this->store->setSources(['telegram'=>true]);
                return [['id'=>123,'date'=>1794750000,'out'=>true]];
            }
        };
        try {
            (new TelegramCollector($this->store))->scan($client,new DateTimeImmutable('2026-11-15T16:00:00+00:00'));
            self::fail('Previous session committed metadata');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('selection changed',$e->getMessage());
            self::assertSame(['history'=>[],'progress'=>[],'cursor'=>[]],TelegramScanState::read($this->store));
            self::assertNotNull(TelegramScanState::generation($this->store));
        }
    }

    public function test_rollback_changes_and_disconnect_do_not_resurrect_combined_snapshot(): void
    {
        $this->store->write('telegram_scoped_history.json',['old'=>1]);
        $this->store->write('telegram_read_progress.json',['old'=>2]);
        $this->store->write('telegram_scan_cursor.json',['old'=>3]);
        TelegramScanState::commit($this->store,['combined'=>1],['combined'=>2],['combined'=>3]);
        // Older application writes its three independent legacy files.
        $this->store->write('telegram_scoped_history.json',['rollback'=>1]);
        $this->store->write('telegram_read_progress.json',['rollback'=>2]);
        $this->store->write('telegram_scan_cursor.json',['rollback'=>3]);
        self::assertSame([
            'history'=>['rollback'=>1],'progress'=>['rollback'=>2],'cursor'=>['rollback'=>3],
        ],TelegramScanState::read($this->store));
        TelegramScanState::commit($this->store,['latest'=>1],['latest'=>2],['latest'=>3]);
        $this->store->write('telegram_scoped_history.json',[]);
        $this->store->write('telegram_read_progress.json',[]);
        self::assertSame(['history'=>[],'progress'=>[],'cursor'=>[]],TelegramScanState::read($this->store));
    }

    public function test_rollback_disconnect_detected_even_when_old_history_was_empty(): void
    {
        TelegramScanState::commit($this->store,['private'=>'combined account'],[],[]);
        // The old application sees no usable history, but its logout still
        // replaces the marker-bearing legacy files with empty arrays.
        $this->store->setSources(['telegram'=>false]);
        foreach (['telegram_scoped_history.json','telegram_read_progress.json','telegram_scan_cursor.json'] as $file) {
            $this->store->write($file,[]);
        }
        self::assertSame(['history'=>[],'progress'=>[],'cursor'=>[]],TelegramScanState::read($this->store));
        self::assertStringNotContainsString('combined account',file_get_contents($this->dir.'/'.TelegramScanState::FILE));
    }

    public function test_opt_out_stops_all_collection_without_network_access(): void
    {
        $client=$this->fake();
        $this->store->setSources(['telegram'=>false]);
        $this->expectException(RuntimeException::class);
        (new TelegramCollector($this->store))->scan($client);
    }
}
