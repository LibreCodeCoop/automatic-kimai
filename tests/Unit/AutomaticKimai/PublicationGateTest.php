<?php
declare(strict_types=1);

namespace Tests\Unit\AutomaticKimai;

use App\AutomaticKimai\LocalStore;
use App\AutomaticKimai\Profile;
use App\AutomaticKimai\PublicationGate;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class PublicationGateTest extends TestCase
{
    private string $dir;
    private LocalStore $store;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir=sys_get_temp_dir().'/kimai-gate-'.bin2hex(random_bytes(7));
        mkdir($this->dir,0700);
        $this->store=new LocalStore($this->dir);
    }

    protected function tearDown(): void
    {
        foreach(glob($this->dir.'/*')?:[] as $path)@unlink($path);
        @rmdir($this->dir);
        parent::tearDown();
    }

    private function profile(bool $auto=true): Profile
    {
        return new Profile([
            'profile_id'=>'worker','timezone'=>'America/Sao_Paulo',
            'customer_id'=>2,'project_id'=>41,'activity_id'=>25,
            'sync_mode'=>$auto?'preview_nonbillable':'review_only',
            'allow_auto_nonbillable_preview'=>$auto,
        ]);
    }

    private function gate(): array
    {
        return [
            'writer'=>'php','supervised_cutover_completed'=>true,
            'legacy_publisher_stopped'=>true,'history_caught_up'=>true,
            'verified_user_id'=>1,'profile_id'=>'worker',
            'history_snapshot_sha256'=>str_repeat('a',64),
            'verified_at_utc'=>'2026-11-15T12:00:00+00:00',
        ];
    }

    public function test_fresh_profile_can_publish_confirmed_manual_hours_without_cutover(): void
    {
        PublicationGate::confirmNativeOrigin($this->store,1,true);
        PublicationGate::assertManualReady($this->store,$this->profile(false),1);
        self::assertFileDoesNotExist($this->store->root().'/cutover.json');
        self::assertFileDoesNotExist($this->store->ledgerFile());
    }

    public function test_fresh_profile_can_publish_automatically_only_with_explicit_consent(): void
    {
        PublicationGate::confirmNativeOrigin($this->store,1,true);
        PublicationGate::assertReady($this->store,$this->profile(),['KIMAI_AUTO_PREVIEW_OPT_IN'=>'true'],1);
        foreach ([
            [$this->profile(false),['KIMAI_AUTO_PREVIEW_OPT_IN'=>'true']],
            [$this->profile(),['KIMAI_AUTO_PREVIEW_OPT_IN'=>'false']],
            [$this->profile(),[]],
        ] as [$profile,$creds]) {
            try {
                PublicationGate::assertReady($this->store,$profile,$creds,1);
                self::fail('Missing opt-in accepted');
            } catch(RuntimeException $e) {
                self::assertSame('Automatic worklog publication is not opted in',$e->getMessage());
            }
        }
    }

    public function test_native_provenance_is_bound_to_verified_user(): void
    {
        PublicationGate::confirmNativeOrigin($this->store,1,true);
        self::assertTrue(PublicationGate::hasNativeOrigin($this->store,1));
        self::assertFalse(PublicationGate::hasNativeOrigin($this->store,2));
        $this->expectException(RuntimeException::class);
        PublicationGate::assertManualReady($this->store,$this->profile(false),2);
    }

    public function test_explicit_verified_handoff_allows_selected_worker_only(): void
    {
        $this->store->write('cutover.json',$this->gate());
        PublicationGate::assertReady($this->store,$this->profile(),['KIMAI_AUTO_PREVIEW_OPT_IN'=>'true'],1);
        PublicationGate::assertManualReady($this->store,$this->profile(false),1);
        self::assertTrue(PublicationGate::requiresLegacyCutover($this->store));
    }

    public function test_incomplete_handoff_or_wrong_identity_fails_closed(): void
    {
        $badStates=[
            ['legacy_publisher_stopped'=>false],
            ['history_caught_up'=>false],
            ['writer'=>'python'],
            ['verified_user_id'=>2],
            ['profile_id'=>'other'],
            ['history_snapshot_sha256'=>'not-sha256'],
        ];
        foreach($badStates as $mutation) {
            $this->store->write('cutover.json',array_replace($this->gate(),$mutation));
            try {
                PublicationGate::assertManualReady($this->store,$this->profile(false),1);
                self::fail('Unsafe handoff accepted');
            } catch(RuntimeException $e) {
                self::assertStringContainsString('migração',$e->getMessage());
            }
        }
    }

    public function test_explicit_legacy_import_stays_locked_until_verified(): void
    {
        PublicationGate::beginLegacyMigration($this->store);
        self::assertTrue(PublicationGate::requiresLegacyCutover($this->store));
        $this->expectException(RuntimeException::class);
        PublicationGate::assertManualReady($this->store,$this->profile(false),1);
    }

    public function test_older_import_without_cutover_file_stays_locked(): void
    {
        $ledger=new \App\AutomaticKimai\Ledger($this->store->ledgerFile(),1,'worker');
        $ledger->close();
        self::assertFalse(PublicationGate::requiresLegacyCutover($this->store));
        $db=new \PDO('sqlite:'.$this->store->ledgerFile());
        $db->exec('CREATE TABLE legacy_publications (id TEXT)');
        $db=null;
        self::assertTrue(PublicationGate::requiresLegacyCutover($this->store));
        self::assertFileDoesNotExist($this->store->root().'/cutover.json');
        $this->expectException(RuntimeException::class);
        PublicationGate::assertReady($this->store,$this->profile(),['KIMAI_AUTO_PREVIEW_OPT_IN'=>'true'],1);
    }

    public function test_unknown_existing_profile_needs_explicit_confirmation(): void
    {
        $this->store->saveProfile($this->profile(false));
        self::assertFalse($this->store->isFreshInstallation());
        self::assertTrue(PublicationGate::needsNativeConfirmation($this->store));
        $this->expectException(RuntimeException::class);
        PublicationGate::assertManualReady($this->store,$this->profile(false),1);
    }

    public function test_confirmed_native_origin_does_not_override_detected_legacy_history(): void
    {
        PublicationGate::confirmNativeOrigin($this->store,1);
        PublicationGate::assertManualReady($this->store,$this->profile(false),1);
        PublicationGate::beginLegacyMigration($this->store);
        self::assertFalse(PublicationGate::needsNativeConfirmation($this->store));
        $this->expectException(RuntimeException::class);
        PublicationGate::assertManualReady($this->store,$this->profile(false),1);
    }

    public function test_markerless_legacy_history_overrides_confirmed_native_provenance(): void
    {
        PublicationGate::confirmNativeOrigin($this->store,1);
        $ledger=new \App\AutomaticKimai\Ledger($this->store->ledgerFile(),1,'worker');
        $ledger->close();
        $db=new \PDO('sqlite:'.$this->store->ledgerFile());
        $db->exec('CREATE TABLE legacy_publications (id TEXT)');
        $db=null;
        self::assertTrue(PublicationGate::hasNativeOrigin($this->store));
        self::assertFileDoesNotExist($this->store->root().'/cutover.json');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('migração');
        PublicationGate::assertManualReady($this->store,$this->profile(false),1);
    }

    public function test_revisions_block_a_restored_marker_only_after_history_commit(): void
    {
        $ledger=new \App\AutomaticKimai\Ledger($this->store->ledgerFile(),1,'worker');
        $ledger->close();
        $db=new \PDO('sqlite:'.$this->store->ledgerFile());
        $marker=$this->gate();
        $this->store->write('cutover.json',$marker);
        $db->beginTransaction();
        \App\AutomaticKimai\LegacyImportRevision::advance($db,str_repeat('a',32));
        $db->rollBack();
        PublicationGate::assertManualReady($this->store,$this->profile(),1);
        // First DB commits and second does not: previous JSON survives
        // (or is restored after a crash) but its revision is no longer valid.
        $db->beginTransaction();
        \App\AutomaticKimai\LegacyImportRevision::advance($db,str_repeat('b',32));
        $db->commit();
        $this->store->write('cutover.json',$marker);
        self::assertSame(['ledger.sqlite3'=>str_repeat('b',32)],
            \App\AutomaticKimai\LegacyImportRevision::read($this->store));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('migração');
        PublicationGate::assertManualReady($this->store,$this->profile(),1);
    }

    public function test_operator_handoff_check_never_accepts_missing_cutover(): void
    {
        $this->expectException(RuntimeException::class);
        PublicationGate::assertLegacyCutoverReady($this->store,$this->profile(),1);
    }
}
