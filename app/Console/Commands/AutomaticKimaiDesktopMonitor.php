<?php
declare(strict_types=1);

namespace App\Console\Commands;

use App\AutomaticKimai\ActivityWatchClient;
use App\AutomaticKimai\LocalStore;
use App\AutomaticKimai\SyncEngine;
use App\AutomaticKimai\TelegramScanState;
use Illuminate\Console\Command;
use Throwable;

/** A bounded, read-only desktop monitoring entry point. No publication here. */
final class AutomaticKimaiDesktopMonitor extends Command
{
    protected $signature='automatic-kimai:desktop-monitor {action : status, analyze or telegram}';
    protected $description='Inspect collectors or refresh consented desktop activity';

    public function handle(LocalStore $store): int
    {
        $action=$this->argument('action');
        try {
            $configured=$store->profile()!==null;
            if ($action==='status') {
                // Reconcile rollback-era metadata even when Telegram is
                // disabled, without letting an optional source break status.
                try {TelegramScanState::read($store);} catch (Throwable) {}
                $status=$store->status();
                $this->line(json_encode([
                    'configured'=>$configured,
                    'activitywatch'=>(new ActivityWatchClient())->health(store:$store),
                    'lastAnalysis'=>$status['last_successful_utc']??null,
                    'analysisResult'=>$status['result']??'never_ran',
                    'telegram'=>$store->sources()['telegram'],
                ],JSON_THROW_ON_ERROR));
                return self::SUCCESS;
            }
            if (!in_array($action,['analyze','telegram'],true))return self::FAILURE;
            if (!$configured)return self::SUCCESS;
            if ($action==='telegram') {
                return $store->sources()['telegram']
                    ? $this->call('automatic-kimai:telegram-scan') : self::SUCCESS;
            }
            // Never enable remote writes implicitly. Existing manual and
            // explicitly authorized CLI publication policies are unchanged.
            (new SyncEngine($store))->run(false);
            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('DESKTOP_MONITOR_FAILED '.$e::class);
            return self::FAILURE;
        }
    }
}
