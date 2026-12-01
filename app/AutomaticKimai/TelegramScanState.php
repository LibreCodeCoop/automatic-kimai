<?php
declare(strict_types=1);

namespace App\AutomaticKimai;

use RuntimeException;

/** History, derived read progress and cursor form one atomic local snapshot. */
final class TelegramScanState
{
    public const FILE='telegram_scan_state.json';
    private const LEGACY_MARKER='_automatic_kimai_combined';
    private const LEGACY=[
        'history'=>'telegram_scoped_history.json',
        'progress'=>'telegram_read_progress.json',
        'cursor'=>'telegram_scan_cursor.json',
    ];

    private static function legacy(LocalStore $store): array
    {
        $state=[];
        foreach (self::LEGACY as $key=>$name)$state[$key]=$store->read($name);
        return $state;
    }

    /** Legacy readers ignore this extra field; a rollback write removes it,
     * even when the new contents are otherwise identical (e.g. empty logout).
     * Do not mirror metadata on every commit: combined data stays atomic. */
    private static function markLegacy(LocalStore $store,array $legacy): array
    {
        foreach (self::LEGACY as $key=>$name) {
            if (!isset($legacy[$key][self::LEGACY_MARKER])) {
                $legacy[$key][self::LEGACY_MARKER]=bin2hex(random_bytes(16));
                $store->write($name,$legacy[$key]);
            }
        }
        return $legacy;
    }

    private static function unmarked(array $legacy): array
    {
        foreach ($legacy as &$part)unset($part[self::LEGACY_MARKER]);
        unset($part);
        return $legacy;
    }

    public static function generation(LocalStore $store): ?string
    {
        $generation=$store->read(self::FILE)['generation']??null;
        if ($generation!==null && (!is_string($generation)||!preg_match('/^[a-f0-9]{32}$/D',$generation))) {
            throw new RuntimeException('Invalid Telegram session generation');
        }
        return $generation;
    }

    public static function read(LocalStore $store): array
    {
        return MonitoringJobLock::run($store,'telegram-state',function () use ($store) {
            $state=$store->read(self::FILE);
            $legacy=self::legacy($store);
            if ($state===[])return self::unmarked($legacy);
            foreach (self::LEGACY as $key=>$name) {
                if (!is_array($state[$key]??null))throw new RuntimeException('Invalid Telegram scan state');
            }
            if (isset($state['legacy_digest']) &&
                $state['legacy_digest']!==CanonicalJson::digest($legacy,false)) {
                // An older version modified or cleared its files after a
                // rollback. Retire the stale combined copy immediately.
                $clean=self::unmarked($legacy);
                if ($clean['history']===[]||!$store->sources()['telegram']) {
                    $clean=['history'=>[],'progress'=>[],'cursor'=>[]];
                    foreach (self::LEGACY as $name)$store->write($name,[]);
                    $legacy=$clean;
                }
                $legacy=self::markLegacy($store,$legacy);
                $store->write(self::FILE,$clean+[
                    'generation'=>bin2hex(random_bytes(16)),
                    'legacy_digest'=>CanonicalJson::digest($legacy,false),
                ]);
                return $clean;
            }
            return array_intersect_key($state,self::LEGACY);
        },2000);
    }

    public static function commit(LocalStore $store,array $history,array $progress,array $cursor,
                                  ?callable $validate=null): void
    {
        MonitoringJobLock::run($store,'telegram-state',function () use ($store,$history,$progress,$cursor,$validate) {
            if ($validate!==null)$validate();
            $legacy=self::markLegacy($store,self::legacy($store));
            $store->write(self::FILE,compact('history','progress','cursor')+[
                'generation'=>self::generation($store),
                'legacy_digest'=>CanonicalJson::digest($legacy,false),
            ]);
        },2000);
    }

    public static function clear(LocalStore $store,bool $disable=false): void
    {
        MonitoringJobLock::run($store,'telegram-state',function () use ($store,$disable) {
            if ($disable)$store->setSources(['telegram'=>false]);
            $empty=['history'=>[],'progress'=>[],'cursor'=>[]];
            // Rotate before touching legacy files: an in-flight scan cannot
            // commit after logout/relogin even with identical labels.
            $generation=bin2hex(random_bytes(16));
            $store->write(self::FILE,$empty+[
                'generation'=>$generation,
                'legacy_digest'=>CanonicalJson::digest(self::legacy($store),false),
            ]);
            foreach (self::LEGACY as $name)$store->write($name,[]);
            $store->write(self::FILE,$empty+[
                'generation'=>$generation,
                'legacy_digest'=>CanonicalJson::digest($empty,false),
            ]);
        },2000);
    }
}
