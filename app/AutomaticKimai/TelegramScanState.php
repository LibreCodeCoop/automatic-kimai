<?php
declare(strict_types=1);

namespace App\AutomaticKimai;

use RuntimeException;

/** One authoritative snapshot, with recoverable projections for older releases. */
final class TelegramScanState
{
    public const FILE='telegram_scan_state.json';
    private const GENERATION='telegram_scan_generation.json';
    private const LEGACY_MARKER='_automatic_kimai_combined';
    private const LEGACY=[
        'history'=>'telegram_scoped_history.json',
        'progress'=>'telegram_read_progress.json',
        'cursor'=>'telegram_scan_cursor.json',
    ];

    private static function emptyState(): array
    {
        return ['history'=>[],'progress'=>[],'cursor'=>[]];
    }

    private static function legacy(LocalStore $store): array
    {
        $state=[];
        foreach (self::LEGACY as $key=>$name)$state[$key]=$store->read($name);
        return $state;
    }

    private static function unmarked(array $legacy): array
    {
        foreach ($legacy as &$part)unset($part[self::LEGACY_MARKER]);
        unset($part);
        return $legacy;
    }

    public static function generation(LocalStore $store): ?string
    {
        $generation=$store->read(self::GENERATION)['generation']??
            $store->read(self::FILE)['generation']??null;
        if ($generation!==null && (!is_string($generation)||!preg_match('/^[a-f0-9]{32}$/D',$generation))) {
            throw new RuntimeException('Invalid Telegram session generation');
        }
        return $generation;
    }

    /** Called under the same state lock as scan validation and publication. */
    public static function invalidate(LocalStore $store): void
    {
        $store->write(self::GENERATION,['generation'=>bin2hex(random_bytes(16))]);
    }

    private static function hashes(array $parts): array
    {
        return array_map(static fn($part)=>CanonicalJson::digest($part,false),$parts);
    }

    private static function projection(array $snapshot,?string $id): array
    {
        if ($id!==null) {
            foreach ($snapshot as &$part)$part[self::LEGACY_MARKER]=$id;
            unset($part);
        }
        return $snapshot;
    }

    /** A killed worker can leave an unrenamed private file. No other current
     * writer can own these paths while this lock is held. Never sweep other
     * app state or arbitrary files from the private directory. */
    private static function removeAbandonedTemps(LocalStore $store): void
    {
        foreach ([self::FILE,self::GENERATION,...array_values(self::LEGACY)] as $name) {
            foreach (glob($store->root().'/'.$name.'.*.tmp')?:[] as $path) {
                if (!preg_match('/^'.preg_quote($name,'/').'\.[a-f0-9]{12}\.tmp$/D',basename($path)))continue;
                if ((is_file($path)||is_link($path))&&!unlink($path)) {
                    throw new RuntimeException('Unable to remove abandoned Telegram snapshot');
                }
            }
        }
    }

    /** Publish atomically first; the pending projection record makes
     * multi-file compatibility writes recoverable without duplicating the
     * authoritative data in a second journal. */
    private static function publish(LocalStore $store,array $snapshot,array $legacy,bool $clear=false): void
    {
        $id=$clear?null:bin2hex(random_bytes(16));
        $desired=self::projection($snapshot,$id);
        $state=$snapshot+[
            'generation'=>self::generation($store),
            'projection_id'=>$id,
            'legacy_digest'=>CanonicalJson::digest($desired,false),
            'projection_before'=>self::hashes($legacy),
            'projection_clear'=>$clear,
        ];
        $store->write(self::FILE,$state);
        self::finishProjection($store,$state,$desired);
    }

    private static function finishProjection(LocalStore $store,array $state,array $desired): void
    {
        foreach (self::LEGACY as $key=>$name)$store->write($name,$desired[$key]);
        unset($state['projection_before'],$state['projection_clear']);
        $store->write(self::FILE,$state);
    }

    public static function read(LocalStore $store): array
    {
        return $store->withTelegramStateLock(function () use ($store) {
            self::removeAbandonedTemps($store);
            $state=$store->read(self::FILE);
            // Complete an interrupted logout even when the legacy copy is
            // malformed. A tombstone must never be replaced by old metadata.
            if (($state['projection_clear']??false)===true) {
                self::finishProjection($store,$state,self::emptyState());
                return self::emptyState();
            }
            if ($state!==[] && (($state['generation']??null)!==self::generation($store) ||
                (!$store->sources()['telegram'] && array_intersect_key($state,self::LEGACY)!==self::emptyState()))) {
                self::publish($store,self::emptyState(),self::emptyState(),true);
                return self::emptyState();
            }
            $legacy=self::legacy($store);
            if ($state===[])return self::unmarked($legacy);
            foreach (self::LEGACY as $key=>$name) {
                if (!is_array($state[$key]??null))throw new RuntimeException('Invalid Telegram scan state');
            }
            $snapshot=array_intersect_key($state,self::LEGACY);
            if (isset($state['projection_before'])) {
                $desired=self::projection($snapshot,$state['projection_id']??null);
                $hashes=self::hashes($legacy);
                $expected=self::hashes($desired);
                $compatible=true;
                foreach ($hashes as $key=>$hash) {
                    if ($hash!==($state['projection_before'][$key]??null)&&$hash!==$expected[$key]) {
                        $compatible=false;break;
                    }
                }
                if ($compatible) {
                    self::finishProjection($store,$state,$desired);
                    return $snapshot;
                }
            } elseif (!isset($state['legacy_digest'])||
                $state['legacy_digest']===CanonicalJson::digest($legacy,false)) {
                // Upgrade old combined snapshots to live compatibility
                // projections once, without importing the stale old files.
                if (!array_key_exists('projection_id',$state))self::publish($store,$snapshot,$legacy);
                return $snapshot;
            }
            // A genuine write by a downgraded release replaces one or more
            // projections. Never resurrect the old combined copy.
            $clean=self::unmarked($legacy);
            // A legacy scan can itself be interrupted between the three
            // writes. Do not mix an updated history with old projections.
            if (isset($state['projection_id'])&&
                !isset($legacy['history'][self::LEGACY_MARKER])) {
                foreach (['progress','cursor'] as $key) {
                    if (isset($legacy[$key][self::LEGACY_MARKER]))$clean[$key]=[];
                }
            }
            $clear=$clean['history']===[]||!$store->sources()['telegram'];
            if ($clear)$clean=self::emptyState();
            self::invalidate($store);
            self::publish($store,$clean,$legacy,$clear);
            return $clean;
        });
    }

    public static function commit(LocalStore $store,array $history,array $progress,array $cursor,
                                  ?callable $validate=null): void
    {
        $store->withTelegramStateLock(function () use ($store,$history,$progress,$cursor,$validate) {
            if ($validate!==null)$validate();
            self::removeAbandonedTemps($store);
            self::publish($store,compact('history','progress','cursor'),self::legacy($store));
        });
    }

    public static function clear(LocalStore $store,bool $disable=false): void
    {
        // Settings take the publication lock before the state lock when both
        // are needed. Never acquire a publication lock while holding this one.
        if ($disable)$store->setSources(['telegram'=>false]);
        $store->withTelegramStateLock(function () use ($store) {
            self::invalidate($store);
            self::removeAbandonedTemps($store);
            self::publish($store,self::emptyState(),self::emptyState(),true);
        });
    }
}
