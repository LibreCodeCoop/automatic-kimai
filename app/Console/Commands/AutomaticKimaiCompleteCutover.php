<?php
declare(strict_types=1);

namespace App\Console\Commands;

use App\AutomaticKimai\AudioRuntime;
use App\AutomaticKimai\KimaiClient;
use App\AutomaticKimai\LegacyCutoverAudit;
use App\AutomaticKimai\LegacyImportRevision;
use App\AutomaticKimai\LegacyResumeIndeterminate;
use App\AutomaticKimai\LocalStore;
use App\AutomaticKimai\PublicationGate;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

/** One-time operator workflow, not a normal installation setting. */
final class AutomaticKimaiCompleteCutover extends Command
{
    protected $signature='automatic-kimai:complete-cutover
        {--native-upgrade : Verify an old native installation with no legacy history}
        {--legacy-cache= : Frozen final Python SQLite snapshot}
        {--verified-exclusive-writer : Operator independently verified that no legacy publisher can write}
        {--resume-publication : Explicitly resume a previously suspended legacy writer}';

    protected $description='Record an operator-verified native upgrade or reconciled legacy writer handoff';

    public function handle(LocalStore $store): int
    {
        try {
            $native=(bool)$this->option('native-upgrade');
            $source=$this->option('legacy-cache');
            if (!$this->option('verified-exclusive-writer') ||
                $native===($source!==null) ||
                ($source!==null && (!is_string($source)||$source===''))) {
                throw new RuntimeException('Choose exactly one mode and verify exclusive writer ownership first');
            }
            return $store->withPublicationLock(function () use ($store,$native,$source) {
                $profile=$store->profile();
                $creds=$store->credentials();
                if ($profile===null||empty($creds['KIMAI_BASE_URL'])||empty($creds['KIMAI_API_TOKEN'])) {
                    throw new RuntimeException('Kimai account missing');
                }
                $api=new KimaiClient($creds['KIMAI_BASE_URL'],$creds['KIMAI_API_TOKEN']);
                $me=$api->me();
                if (!is_int($me['id']??null)||$me['id']<1||($me['timezone']??null)!==$profile->get('timezone')) {
                    throw new RuntimeException('Kimai account or timezone mismatch');
                }
                $api->validateCatalog($profile);
                $held=$store->legacyPublicationHeld();
                if ($held && ($native||!$this->option('resume-publication'))) {
                    throw new RuntimeException('Previously suspended legacy publication requires explicit verified resumption');
                }
                if ($native) {
                    // Cannot override actual imported history, pending or
                    // completed migration records with a native declaration.
                    PublicationGate::confirmNativeOrigin($store,$me['id']);
                } else {
                    if (!PublicationGate::requiresLegacyCutover($store)) {
                        throw new RuntimeException('Import and reconcile legacy history first');
                    }
                    $digest=LegacyCutoverAudit::snapshotDigest($source);
                    $audit=(new LegacyCutoverAudit())->inspect($source,$store->root(),
                        $me['id'],$profile->get('profile_id'));
                    if (!$audit['state_parity_verified'] ||
                        !hash_equals($digest,LegacyCutoverAudit::snapshotDigest($source))) {
                        throw new RuntimeException('History parity or frozen snapshot verification failed');
                    }
                    (new LegacyCutoverAudit())->verifyPublishedRecords($source,$api,$me['id'],$profile->zone);
                    if (!hash_equals($digest,LegacyCutoverAudit::snapshotDigest($source))) {
                        throw new RuntimeException('Frozen snapshot changed during remote verification');
                    }
                    $store->retireLegacyWriterAuthorization();
                    $generation=$store->legacyHandoffGeneration();
                    $revisions=LegacyImportRevision::read($store);
                    $audioCheckedAt=null;
                    if ($audit['counts']['legacy_audio_metadata_samples']>0) {
                        $audioCheckedAt=new \DateTimeImmutable('now',new \DateTimeZone('UTC'));
                        if (!AudioRuntime::healthy($store->root(),$audioCheckedAt)) {
                            throw new RuntimeException('PHP audio runtime is not healthy at cutover');
                        }
                    }
                    $store->write('cutover.json',[
                        // Old releases deliberately cannot accept this format.
                        'writer'=>PublicationGate::WRITER_FORMAT,'supervised_cutover_completed'=>true,
                        'legacy_publisher_stopped'=>true,'history_caught_up'=>true,
                        'verified_user_id'=>$me['id'],'profile_id'=>$profile->get('profile_id'),
                        'history_snapshot_sha256'=>$digest,'snapshot_digest_format'=>'sqlite_files_v1',
                        'verified_at_utc'=>gmdate('c'),
                        'connection_generation'=>$generation,
                        'import_revisions'=>$revisions,
                        'audio_runtime_checked_at_utc'=>$audioCheckedAt?->format('c'),
                    ]);
                    if ($held||$this->option('resume-publication')) {
                        $store->releaseLegacyPublicationHold();
                    }
                }
                $this->line('CUTOVER_VERIFIED kimai_writes=0');
                return self::SUCCESS;
            });
        } catch (LegacyResumeIndeterminate) {
            $this->error('CUTOVER_RESUME_INDETERMINATE: repeat verified cutover with --resume-publication; do not assume publication is blocked');
            return self::FAILURE;
        } catch (Throwable $e) {
            // Do not disclose paths, account data or credentials.
            $this->error('CUTOVER_BLOCKED '.get_class($e));
            return self::FAILURE;
        }
    }
}
