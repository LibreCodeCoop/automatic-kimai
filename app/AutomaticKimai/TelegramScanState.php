<?php
declare(strict_types=1);

namespace App\AutomaticKimai;

use RuntimeException;

/** History, derived read progress and cursor form one atomic local snapshot. */
final class TelegramScanState
{
    public const FILE='telegram_scan_state.json';

    public static function read(LocalStore $store): array
    {
        $state=$store->read(self::FILE);
        if ($state===[]) {
            // Read compatibility with installations that predate the combined
            // snapshot. Do not create a second, competing copy on every scan.
            return [
                'history'=>$store->read('telegram_scoped_history.json'),
                'progress'=>$store->read('telegram_read_progress.json'),
                'cursor'=>$store->read('telegram_scan_cursor.json'),
            ];
        }
        foreach (['history','progress','cursor'] as $key) {
            if (!is_array($state[$key]??null))throw new RuntimeException('Invalid Telegram scan state');
        }
        return $state;
    }

    public static function commit(LocalStore $store,array $history,array $progress,array $cursor,
                                  ?callable $validate=null): void
    {
        MonitoringJobLock::run($store,'telegram-state',function () use ($store,$history,$progress,$cursor,$validate) {
            if ($validate!==null)$validate();
            $store->write(self::FILE,compact('history','progress','cursor'));
        },2000);
    }

    public static function clear(LocalStore $store): void
    {
        MonitoringJobLock::run($store,'telegram-state',function () use ($store) {
            $store->write(self::FILE,['history'=>[],'progress'=>[],'cursor'=>[]]);
            // Clear old-format files too, so a later downgrade cannot revive
            // the previous account's Telegram metadata.
            foreach (['telegram_scoped_history.json','telegram_read_progress.json','telegram_scan_cursor.json'] as $name) {
                $store->write($name,[]);
            }
        },2000);
    }
}
