<?php
declare(strict_types=1);

namespace App\AutomaticKimai;

use RuntimeException;

/** A process-wide OS lock per local profile and job, including external CLI runs. */
final class MonitoringJobLock
{
    public static function run(LocalStore $store,string $job,callable $work,int $waitMilliseconds=0): mixed
    {
        if (!in_array($job,['analysis','telegram','telegram-state'],true))throw new RuntimeException('Invalid monitoring job');
        $path=$store->root().'/monitor-'.$job.'.lock';
        if (is_link($path))throw new RuntimeException('Unsafe monitoring lock');
        $file=fopen($path,'c');
        if (!$file)throw new RuntimeException('Cannot open monitoring lock');
        chmod($path,0600);
        try {
            $deadline=hrtime(true)+$waitMilliseconds*1_000_000;
            while (!flock($file,LOCK_EX|LOCK_NB)) {
                if (hrtime(true)>=$deadline)throw new MonitoringJobBusy('Monitoring job already running');
                usleep(20_000);
            }
            return $work();
        } finally {
            flock($file,LOCK_UN);
            fclose($file);
        }
    }
}
