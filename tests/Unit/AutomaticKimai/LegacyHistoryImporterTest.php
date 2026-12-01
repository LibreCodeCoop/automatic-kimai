<?php
declare(strict_types=1);

namespace Tests\Unit\AutomaticKimai;

use App\AutomaticKimai\CanonicalJson;
use App\AutomaticKimai\LegacyHistoryImporter;
use App\AutomaticKimai\Ledger;
use App\AutomaticKimai\ReviewQueue;
use PDO;
use PHPUnit\Framework\TestCase;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Crypt;
use RuntimeException;

final class LegacyHistoryImporterTest extends TestCase
{
    private string $root;
    private string $legacy;
    private string $target;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root=sys_get_temp_dir().'/kimai-legacy-import-'.bin2hex(random_bytes(7));
        $this->legacy=$this->root.'/old';
        $this->target=$this->root.'/new';
        foreach ([$this->root,$this->legacy,$this->target,
                  $this->legacy.'/cooperator_agent_state'] as $dir)mkdir($dir,0700);
        $ledger=new Ledger($this->legacy.'/cooperator_agent_state/ledger.sqlite3',1,'worker');
        $ledger->close();
        $ledger=new Ledger($this->target.'/ledger.sqlite3',1,'worker');
        $ledger->close();
        $review=new ReviewQueue($this->legacy.'/session_review_queue.sqlite3');
        $review->close();
        $review=new ReviewQueue($this->target.'/review_queue.sqlite3');
        $review->close();
        $outbox=$this->open($this->legacy.'/kimai_publish_outbox.sqlite3');
        $outbox->exec('CREATE TABLE publications(
            idempotency_key TEXT PRIMARY KEY,approval_id TEXT UNIQUE,state TEXT,
            payload_json TEXT,remote_id INTEGER,reason_code TEXT,
            created_utc TEXT,updated_utc TEXT)');
    }

    private function open(string $file): PDO
    {
        if (!is_file($file))touch($file);
        chmod($file,0600);
        $db=new PDO('sqlite:'.$file,null,null,[
            PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
        ]);
        return $db;
    }

    private function fixture(): void
    {
        $db=$this->open($this->legacy.'/cooperator_agent_state/ledger.sqlite3');
        $db->exec("INSERT INTO sessions VALUES ('work-1',777,'{\"id\":777}','evidence', '2026-11-10T14:00:00Z')");
        $db->exec("INSERT INTO intents VALUES ('intent-1','work-1','post','confirmed',777,'{\"kimai\":{\"begin\":\"2026-11-10T09:00:00\"}}','2026-11-10T14:00:00Z')");
        $db->exec("INSERT INTO human_declarations VALUES ('work-1','2026-11-10T14:00:00Z',
            '2026-11-10T09:00:00-03:00','2026-11-10T10:00:00-03:00','Meeting',
            1,'worker_explicit_confirmation',0)");
        $queue=$this->open($this->legacy.'/session_review_queue.sqlite3');
        $queue->exec("INSERT INTO sessions VALUES (
            'aw-a','2026-11-10','2026-11-10T09:00:00-03:00',
            '2026-11-10T10:00:00-03:00','covered','{\"date\":\"2026-11-10\"}',
            'old-evidence',NULL,777,NULL,'2026-11-10T14:00:00Z','2026-11-10T14:00:00Z')");
        $outbox=$this->open($this->legacy.'/kimai_publish_outbox.sqlite3');
        $outbox->exec("INSERT INTO publications VALUES (
            'publish-1','approval-1','confirmed', '{\"description\":\"fixture\"}',
            777,NULL,'2026-11-10T14:00:00Z','2026-11-10T14:00:00Z')");
    }

    protected function tearDown(): void
    {
        $items=new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root,\FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $file) {
            if ($file->isDir()&&!$file->isLink())rmdir((string)$file);
            else unlink((string)$file);
        }
        rmdir($this->root);
        parent::tearDown();
    }

    public function test_import_preserves_active_php_review_without_touching_python_and_is_idempotent(): void
    {
        $this->fixture();
        $phpQueue=$this->open($this->target.'/review_queue.sqlite3');
        $phpQueue->exec("INSERT INTO sessions VALUES (
            'aw-a','2026-11-10','2026-11-10T09:05:00-03:00',
            '2026-11-10T10:05:00-03:00','draft','{\"date\":\"2026-11-10\"}',
            'new-evidence',NULL,NULL,NULL,'2026-11-10T15:00:00Z','2026-11-10T15:00:00Z')");
        unset($phpQueue);
        $files=[
            $this->legacy.'/cooperator_agent_state/ledger.sqlite3',
            $this->legacy.'/session_review_queue.sqlite3',
            $this->legacy.'/kimai_publish_outbox.sqlite3',
        ];
        $hashes=array_map('hash_file',array_fill(0,count($files),'sha256'),$files);
        $importer=new LegacyHistoryImporter();
        $first=$importer->import($this->legacy,$this->target,1,'worker');
        self::assertSame(['sessions'=>1,'intents'=>1,'human_declarations'=>1,
            'legacy_publications'=>1,'legacy_review_sessions'=>1],$first['newly_imported']);
        self::assertSame(0,$first['kimai_writes']);
        self::assertFalse($first['ready_for_cutover']);
        self::assertFalse($first['php_live_review_candidates_modified']);
        self::assertSame($hashes,array_map('hash_file',
            array_fill(0,count($files),'sha256'),$files));

        // A verified no-op import must preserve the entire handoff.
        $store=new \App\AutomaticKimai\LocalStore($this->target);
        $marker=[
            'writer'=>'php','supervised_cutover_completed'=>true,
            'legacy_publisher_stopped'=>true,'history_caught_up'=>true,
            'verified_user_id'=>1,'profile_id'=>'worker',
            'connection_generation'=>null,
            'history_snapshot_sha256'=>str_repeat('a',64),'verified_at_utc'=>gmdate('c'),
            'import_revisions'=>\App\AutomaticKimai\LegacyImportRevision::read($store),
        ];
        $store->write('cutover.json',$marker);
        $second=$importer->import($this->legacy,$this->target,1,'worker');
        self::assertSame(0,array_sum($second['newly_imported']));
        self::assertSame($marker,$store->read('cutover.json'));
        \App\AutomaticKimai\PublicationGate::assertLegacyCutoverReady($store,new \App\AutomaticKimai\Profile([
            'profile_id'=>'worker','timezone'=>'America/Sao_Paulo',
            'customer_id'=>2,'project_id'=>41,'activity_id'=>25,
        ]),1);
        $db=$this->open($this->target.'/ledger.sqlite3');
        self::assertSame(1,(int)$db->query('SELECT count(*) FROM sessions')->fetchColumn());
        self::assertSame(1,(int)$db->query('SELECT count(*) FROM intents')->fetchColumn());
        self::assertSame(1,(int)$db->query('SELECT count(*) FROM legacy_publications')->fetchColumn());
        $active=$this->open($this->target.'/review_queue.sqlite3');
        self::assertSame('new-evidence',$active->query(
            "SELECT source_digest FROM sessions WHERE id='aw-a'")->fetchColumn());
        self::assertSame('old-evidence',$active->query(
            "SELECT source_digest FROM legacy_review_sessions WHERE id='aw-a'")->fetchColumn());
    }


    public function test_incremental_catchup_preserves_prior_versions_and_verified_extension(): void
    {
        $this->fixture();
        $ledger=$this->open($this->legacy.'/cooperator_agent_state/ledger.sqlite3');
        $old=[
            'id'=>777,'user'=>1,'project'=>41,'activity'=>25,
            'begin'=>'2026-11-10T09:00:00-03:00',
            'end'=>'2026-11-10T10:00:00-03:00','duration'=>3600,
            'description'=>'Confirmed professional work','billable'=>true,'exported'=>false,
        ];
        $set=$ledger->prepare("UPDATE sessions SET remote_snapshot_json=? WHERE session_id='work-1'");
        $set->execute([json_encode($old,JSON_THROW_ON_ERROR)]);
        $importer=new LegacyHistoryImporter();
        $importer->import($this->legacy,$this->target,1,'worker');

        $store=new \App\AutomaticKimai\LocalStore($this->target);
        $store->write('cutover.json',['writer'=>'php','supervised_cutover_completed'=>true]);

        $next=$old;
        $next['end']='2026-11-10T10:05:00-03:00';
        $next['duration']=3900;
        $ledger->prepare("UPDATE sessions SET remote_snapshot_json=?,evidence_digest=?,updated_at=?
            WHERE session_id='work-1'")->execute([
            json_encode($next,JSON_THROW_ON_ERROR),'evidence-v2','2026-11-10T15:00:00Z',
        ]);
        $queue=$this->open($this->legacy.'/session_review_queue.sqlite3');
        $queue->exec("UPDATE sessions SET end='2026-11-10T10:05:00-03:00',
            proposed_json='{\"date\":\"2026-11-10\",\"work_seconds\":3900}',
            source_digest='new-evidence',updated_utc='2026-11-10T15:00:00Z'
            WHERE id='aw-a'");
        $validated=0;
        $verify=static function(int $remoteId,array $snapshot)use(&$validated):bool{
            $validated++;
            return $remoteId===777 && $snapshot['duration']===3900 &&
                $snapshot['billable']===true;
        };
        $out=$importer->import($this->legacy,$this->target,1,'worker',$verify);
        self::assertSame(1,$validated);
        self::assertFalse($store->read('cutover.json')['supervised_cutover_completed']);
        self::assertSame(['sessions'=>1,'legacy_review_sessions'=>1],$out['updated_history']);
        self::assertSame(0,array_sum($out['newly_imported']));
        $newLedger=$this->open($this->target.'/ledger.sqlite3');
        $newQueue=$this->open($this->target.'/review_queue.sqlite3');
        self::assertSame('evidence-v2',$newLedger->query(
            "SELECT evidence_digest FROM sessions WHERE session_id='work-1'")->fetchColumn());
        self::assertSame('new-evidence',$newQueue->query(
            "SELECT source_digest FROM legacy_review_sessions WHERE id='aw-a'")->fetchColumn());
        self::assertSame(1,(int)$newLedger->query(
            'SELECT COUNT(*) FROM legacy_session_versions')->fetchColumn());
        self::assertSame(1,(int)$newQueue->query(
            'SELECT COUNT(*) FROM legacy_review_versions')->fetchColumn());
        self::assertSame(0,array_sum($importer->import(
            $this->legacy,$this->target,1,'worker',$verify)['updated_history']));
    }

    public function test_changed_published_snapshot_is_rejected_without_verified_get(): void
    {
        $this->fixture();
        $ledger=$this->open($this->legacy.'/cooperator_agent_state/ledger.sqlite3');
        $base=[
            'id'=>777,'user'=>1,'project'=>41,'activity'=>25,
            'begin'=>'2026-11-10T09:00:00-03:00',
            'end'=>'2026-11-10T10:00:00-03:00','duration'=>3600,
            'description'=>'Confirmed professional work','billable'=>false,'exported'=>false,
        ];
        $ledger->prepare("UPDATE sessions SET remote_snapshot_json=? WHERE session_id='work-1'")
            ->execute([json_encode($base,JSON_THROW_ON_ERROR)]);
        $importer=new LegacyHistoryImporter();
        $importer->import($this->legacy,$this->target,1,'worker');
        $store=new \App\AutomaticKimai\LocalStore($this->target);
        $marker=['writer'=>'php','supervised_cutover_completed'=>true];
        $store->write('cutover.json',$marker);
        $base['end']='2026-11-10T10:05:00-03:00';
        $base['duration']=3900;
        $ledger->prepare("UPDATE sessions SET remote_snapshot_json=?,evidence_digest=?,updated_at=?
            WHERE session_id='work-1'")->execute([
            json_encode($base,JSON_THROW_ON_ERROR),'evidence-v2','2026-11-10T15:00:00Z',
        ]);
        try {
            $importer->import($this->legacy,$this->target,1,'worker',
                static fn(int $id,array $snap):bool=>false);
            self::fail('Unverified changes must not migrate');
        } catch (RuntimeException) {
            self::assertSame($marker,$store->read('cutover.json'));
            $target=$this->open($this->target.'/ledger.sqlite3');
            self::assertSame('evidence',$target->query(
                "SELECT evidence_digest FROM sessions WHERE session_id='work-1'")->fetchColumn());
        }
        $base['project']=999;
        $ledger->prepare("UPDATE sessions SET remote_snapshot_json=? WHERE session_id='work-1'")
            ->execute([json_encode($base,JSON_THROW_ON_ERROR)]);
        $this->expectException(RuntimeException::class);
        $importer->import($this->legacy,$this->target,1,'worker',
            static fn(int $id,array $snap):bool=>true);
    }

    public function test_conflicting_remote_mapping_is_rejected_without_new_state(): void
    {
        $this->fixture();
        $db=$this->open($this->target.'/ledger.sqlite3');
        $db->exec("INSERT INTO sessions VALUES (
            'another-session',777,'{\"id\":777}','different','2026-11-10T11:00:00Z')");
        $store=new \App\AutomaticKimai\LocalStore($this->target);
        $marker=['writer'=>'php','supervised_cutover_completed'=>true];
        $store->write('cutover.json',$marker);
        try {
            (new LegacyHistoryImporter())->import($this->legacy,$this->target,1,'worker');
            self::fail('Remote ID collision accepted');
        } catch (\PDOException) {
            self::assertSame($marker,$store->read('cutover.json'));
            self::assertSame(0,(int)$db->query('SELECT COUNT(*) FROM intents')->fetchColumn());
        }
    }

    public function test_rejected_first_import_does_not_leave_legacy_publication_veto(): void
    {
        $this->fixture();
        $store=new \App\AutomaticKimai\LocalStore($this->target);
        $profile=new \App\AutomaticKimai\Profile([
            'profile_id'=>'worker','timezone'=>'America/Sao_Paulo',
            'customer_id'=>2,'project_id'=>41,'activity_id'=>25,
        ]);
        \App\AutomaticKimai\PublicationGate::confirmNativeOrigin($store,1,true);
        // Conflict on the primary key during validation, after archive DDL
        // has been staged but before destination rows have been copied.
        $db=$this->open($this->target.'/ledger.sqlite3');
        $db->exec("INSERT INTO sessions VALUES (
            'work-1',778,'{\"id\":778}','different','2026-11-10T11:00:00Z')");
        try {
            (new LegacyHistoryImporter())->import($this->legacy,$this->target,1,'worker');
            self::fail('Conflicting history must not be imported');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('conflicts',$e->getMessage());
        }
        self::assertFalse($db->query("SELECT 1 FROM sqlite_master WHERE name='legacy_publications'")->fetchColumn());
        $queue=$this->open($this->target.'/review_queue.sqlite3');
        self::assertFalse($queue->query("SELECT 1 FROM sqlite_master WHERE name='legacy_review_sessions'")->fetchColumn());
        self::assertFalse(\App\AutomaticKimai\PublicationGate::requiresLegacyCutover($store));
        self::assertNull(\App\AutomaticKimai\LegacyImportRevision::read($store));
        \App\AutomaticKimai\PublicationGate::assertManualReady($store,$profile,1);
        self::assertFileDoesNotExist($store->root().'/cutover.json');
    }

    public function test_first_commit_failure_preserves_handoff_but_partial_commit_invalidates_it(): void
    {
        // Use a fixture-only cipher without bootstrapping Laravel or
        // loading an APP_KEY into the build-guard tests' process.
        $previous=Crypt::getFacadeRoot();
        Crypt::swap(new Encrypter(random_bytes(32),'AES-256-CBC'));
        try {
            $this->fixture();
            $importer=new LegacyHistoryImporter(1);
            $importer->import($this->legacy,$this->target,1,'worker');
            $store=new \App\AutomaticKimai\LocalStore($this->target);
            $revision=\App\AutomaticKimai\LegacyImportRevision::read($store);
            $marker=[
                'writer'=>'php','supervised_cutover_completed'=>true,
                'legacy_publisher_stopped'=>true,'history_caught_up'=>true,
                'verified_user_id'=>1,'profile_id'=>'worker',
                'history_snapshot_sha256'=>str_repeat('a',64),'verified_at_utc'=>gmdate('c'),
                'import_revisions'=>$revision,
            ];
            $store->write('cutover.json',$marker);
            $path=$store->root().'/secrets.enc';
            $oldCredentials=['KIMAI_WRITE_ENABLED'=>'true','KIMAI_BASE_URL'=>'https://fixture.example.org',
                'KIMAI_API_TOKEN'=>'fixture-token'];
            file_put_contents($path,Crypt::encryptString(json_encode($oldCredentials,JSON_THROW_ON_ERROR)));

            $profile=new \App\AutomaticKimai\Profile([
                'profile_id'=>'worker','timezone'=>'America/Sao_Paulo','customer_id'=>2,
                'project_id'=>41,'activity_id'=>25,
            ]);
            $source=$this->open($this->legacy.'/kimai_publish_outbox.sqlite3');
            $source->exec("INSERT INTO publications VALUES ('second','second-approval','confirmed','{}',778,NULL,'2026-11-10T14:00:00Z','2026-11-10T14:00:00Z')");
            $source=null;
            $sourceQueue=$this->open($this->legacy.'/session_review_queue.sqlite3');
            $sourceQueue->exec("INSERT INTO sessions VALUES (
                'second-review','2026-11-10','2026-11-10T10:00:00-03:00',
                '2026-11-10T11:00:00-03:00','covered','{}','second-evidence',
                NULL,778,NULL,'2026-11-10T14:00:00Z','2026-11-10T14:00:00Z')");
            $sourceQueue=null;
            // A rollback-journal reader allows the writer to stage changes but
            // prevents its COMMIT from obtaining an exclusive lock.
            $reader=$this->open($this->target.'/ledger.sqlite3');
            $reader->beginTransaction();
            $reader->query('SELECT COUNT(*) FROM legacy_publications')->fetchColumn();
            try {
                $importer->import($this->legacy,$this->target,1,'worker');
                self::fail('First commit should have failed');
            } catch (\PDOException $e) {
                self::assertStringContainsString('locked',$e->getMessage());
            } finally {
                $reader->rollBack();
                $reader=null;
            }
            self::assertSame($marker,$store->read('cutover.json'));
            self::assertSame($revision,\App\AutomaticKimai\LegacyImportRevision::read($store));
            $stored=json_decode(Crypt::decryptString((string)file_get_contents($path)),true,512,JSON_THROW_ON_ERROR);
            self::assertArrayNotHasKey('KIMAI_WRITE_ENABLED',$stored);
            self::assertFalse($store->legacyPublicationHeld());
            // Independently of the new revision gate, the old version's first
            // required condition is now false, even with the old marker intact.
            self::assertNotSame('true',$stored['KIMAI_WRITE_ENABLED']??null);

            \App\AutomaticKimai\PublicationGate::assertManualReady($store,$profile,1);

            // This time only the second database is blocked. The first commit
            // is durable even if the old JSON marker was never overwritten.
            // Repeat from the original credentials to exercise the second
            // failure independently, not just the already-retired first run.
            file_put_contents($path,Crypt::encryptString(json_encode($oldCredentials,JSON_THROW_ON_ERROR)));
            $reader=$this->open($this->target.'/review_queue.sqlite3');
            $reader->beginTransaction();
            $reader->query('SELECT COUNT(*) FROM legacy_review_sessions')->fetchColumn();
            try {
                $importer->import($this->legacy,$this->target,1,'worker');
                self::fail('Second commit should have failed');
            } catch (\PDOException $e) {
                self::assertStringContainsString('locked',$e->getMessage());
            } finally {
                $reader->rollBack();
                $reader=null;
            }
            self::assertSame($marker,$store->read('cutover.json'));
            $stored=json_decode(Crypt::decryptString((string)file_get_contents($path)),true,512,JSON_THROW_ON_ERROR);
            self::assertArrayNotHasKey('KIMAI_WRITE_ENABLED',$stored);
            self::assertSame('php',$store->read('cutover.json')['writer']);
            $after=\App\AutomaticKimai\LegacyImportRevision::read($store);
            self::assertNotSame($revision['ledger.sqlite3'],$after['ledger.sqlite3']);
            self::assertSame($revision['review_queue.sqlite3'],$after['review_queue.sqlite3']);
            try {
                \App\AutomaticKimai\PublicationGate::assertManualReady($store,$profile,1);
                self::fail('Partial import authorized a write');
            } catch (RuntimeException $e) {
                self::assertStringContainsString('migração',$e->getMessage());
            }
            $queue=$this->open($this->target.'/review_queue.sqlite3');
            $ledger=$this->open($this->target.'/ledger.sqlite3');
            self::assertSame(0,(int)$queue->query(
                "SELECT COUNT(*) FROM legacy_review_sessions WHERE id='second-review'")->fetchColumn());
            self::assertSame(1,(int)$ledger->query(
                "SELECT COUNT(*) FROM legacy_publications WHERE idempotency_key='second'")->fetchColumn());
            $queue=$ledger=null;
            $retry=$importer->import($this->legacy,$this->target,1,'worker');
            self::assertSame(0,$retry['newly_imported']['legacy_publications']);
            self::assertSame(1,$retry['newly_imported']['legacy_review_sessions']);
            $queue=$this->open($this->target.'/review_queue.sqlite3');
            $ledger=$this->open($this->target.'/ledger.sqlite3');
            self::assertSame(1,(int)$queue->query(
                "SELECT COUNT(*) FROM legacy_review_sessions WHERE id='second-review'")->fetchColumn());
            self::assertSame(1,(int)$ledger->query(
                "SELECT COUNT(*) FROM legacy_publications WHERE idempotency_key='second'")->fetchColumn());
            $queue=$ledger=null;
            $repeat=$importer->import($this->legacy,$this->target,1,'worker');
            self::assertSame(0,array_sum($repeat['newly_imported']));
        } finally {
            if ($previous!==null)Crypt::swap($previous);
            else Crypt::clearResolvedInstance('encrypter');
        }
    }

    public function test_wrong_worker_identity_is_rejected_before_import(): void
    {
        $this->fixture();
        $this->expectException(RuntimeException::class);
        (new LegacyHistoryImporter())->import($this->legacy,$this->target,2,'worker');
    }

    public function test_ambiguous_legacy_outcome_is_archived_but_never_approved(): void
    {
        $this->fixture();
        $db=$this->open($this->legacy.'/kimai_publish_outbox.sqlite3');
        $db->exec("UPDATE publications SET state='unknown' WHERE idempotency_key='publish-1'");
        $out=(new LegacyHistoryImporter())->import($this->legacy,$this->target,1,'worker');
        self::assertSame(1,$out['legacy_unknown_publications']);
        self::assertFalse($out['ready_for_cutover']);
        $new=$this->open($this->target.'/ledger.sqlite3');
        self::assertSame('unknown',$new->query(
            "SELECT state FROM legacy_publications WHERE idempotency_key='publish-1'")->fetchColumn());
    }
}
