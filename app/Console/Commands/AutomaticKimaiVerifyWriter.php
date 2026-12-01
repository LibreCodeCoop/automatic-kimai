<?php
declare(strict_types=1);

namespace App\Console\Commands;

use App\AutomaticKimai\KimaiClient;
use App\AutomaticKimai\LegacyCutoverAudit;
use App\AutomaticKimai\LocalStore;
use App\AutomaticKimai\PublicationGate;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

/**
 * Operator-only read-only preflight: the systemd installer must never
 * arm --apply merely because old units happen to be stopped at this instant.
 */
final class AutomaticKimaiVerifyWriter extends Command
{
    protected $signature='automatic-kimai:verify-writer
        {--legacy-cache= : Frozen, private original Python state directory}';

    protected $description='Check identity and explicit consent, plus history parity for legacy migrations';

    public function handle(LocalStore $store): int
    {
        try {
            $source=$this->option('legacy-cache');
            if ($source!==null && (!is_string($source)||!str_starts_with($source,'/'))) {
                throw new RuntimeException('Invalid frozen legacy-cache path');
            }
            $profile=$store->profile();
            if ($profile===null)throw new RuntimeException('PHP profile missing');
            $creds=$store->credentials();
            $api=new KimaiClient((string)($creds['KIMAI_BASE_URL']??''),
                (string)($creds['KIMAI_API_TOKEN']??''));
            $me=$api->me();
            if (!is_int($me['id']??null)||$me['id']<1||
                ($me['timezone']??null)!==$profile->get('timezone')) {
                throw new RuntimeException('Kimai identity or timezone mismatch');
            }
            PublicationGate::assertReady($store,$profile,$creds,$me['id']);
            $legacy=$source!==null||PublicationGate::requiresLegacyCutover($store);
            if ($legacy) {
                if ($source===null)throw new RuntimeException('A frozen legacy-cache path is required for migration');
                PublicationGate::assertLegacyCutoverReady($store,$profile,$me['id']);
                $handoff=$store->read('cutover.json');
                $strict=($handoff['snapshot_digest_format']??null)==='sqlite_files_v1';
                if ($strict && !hash_equals($handoff['history_snapshot_sha256'],
                    LegacyCutoverAudit::snapshotDigest($source))) {
                    throw new RuntimeException('Frozen legacy snapshot differs from verified handoff');
                }
                // Original operator-created handoffs predate full row parity
                // and have their existing compatibility checks; new handoffs
                // always verify the frozen snapshot fingerprint.
                $audit=(new LegacyCutoverAudit())->inspect($source,$store->root());
                if (($audit['state_parity_verified']??null)!==true ||
                    ($audit['blocker_counts']['legacy_unknown_outbox']??0)>0) {
                    throw new RuntimeException('History parity or remote outcome unresolved');
                }
            }
            $this->line(json_encode([
                'mode'=>'read_only','writer_preflight_verified'=>true,
                'identity_bound'=>true,'state_parity_verified'=>$legacy?true:null,
                'kimai_writes'=>0,
            ],JSON_THROW_ON_ERROR));
            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('WRITER_PREFLIGHT_BLOCKED '.get_class($e));
            return self::FAILURE;
        }
    }
}
