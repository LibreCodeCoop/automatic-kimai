<?php
declare(strict_types=1);

namespace App\Console\Commands;

use App\AutomaticKimai\ApprovedSessionPublisher;
use App\AutomaticKimai\KimaiClient;
use App\AutomaticKimai\LocalStore;
use Illuminate\Console\Command;
use Throwable;

/**
 * Approved-only publication. The scheduler must explicitly request posting;
 * legacy imports additionally require a verified writer handoff.
 */
final class AutomaticKimaiPublishApproved extends Command
{
    protected $signature='automatic-kimai:publish-approved
        {--post-approved : Explicitly publish frozen and approved records}
        {--reconcile-unknown : GET-only recovery of uncertain POST outcomes}';

    protected $description='Validate or publish explicitly approved work, never auto-infer human time';

    public function handle(LocalStore $store): int
    {
        if ($this->option('post-approved')&&$this->option('reconcile-unknown')) {
            $this->error('Choose only one operation');
            return self::FAILURE;
        }
        try {
            return $store->withPublicationLock(function () use ($store) {
                $profile=$store->profile();
                $creds=$store->credentials();
                if ($profile===null||empty($creds['KIMAI_BASE_URL'])||
                    empty($creds['KIMAI_API_TOKEN'])) {
                    throw new \RuntimeException('Kimai account is not configured');
                }
                $apply=(bool)$this->option('post-approved');
                if ($apply && (!$profile->allowsAutomaticPublication() ||
                    ($creds['KIMAI_AUTO_PREVIEW_OPT_IN']??'')!=='true')) {
                    throw new \RuntimeException('Scheduled publication is not opted in');
                }
                $api=new KimaiClient($creds['KIMAI_BASE_URL'],$creds['KIMAI_API_TOKEN']);
                $publisher=new ApprovedSessionPublisher($api,$profile,
                    $store->reviewQueueFile(),$store->ledgerFile(),$store);
                $result=$this->option('reconcile-unknown')?
                    $publisher->reconcileUnknown():$publisher->run($apply);
                $this->line(json_encode($result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
                $bad=array_filter($result['results']??[],static fn($row)=>
                    in_array(($row['status']??''),['blocked','unknown_no_retry',
                        'unresolved_no_retry','candidate_not_uncertain'],true));
                return $bad===[]?self::SUCCESS:self::FAILURE;
            });
        } catch (Throwable $e) {
            // Exceptions can embed provider paths, response bodies and secrets.
            $this->error('APPROVED_PUBLISHER_FAILED '.get_class($e));
            return self::FAILURE;
        }
    }
}
