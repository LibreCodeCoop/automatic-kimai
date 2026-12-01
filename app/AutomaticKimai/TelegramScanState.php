<?php
declare(strict_types=1);

namespace App\AutomaticKimai;

use DirectoryIterator;
use RuntimeException;

/** A derived cache. Ambiguous interrupted compatibility writes are recollected. */
final class TelegramScanState
{
    public const FILE='telegram_scan_state.json';
    private const TRANSITION='telegram_scope_transition.json';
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

    /** Under the state lock, journal the expected effective scope, not its
     * private contents. Recovery distinguishes a failed save from a committed
     * save. An intervening old-version change is treated conservatively. */
    public static function changeScope(LocalStore $store,string $name,array $before,
                                       array $after,callable $write): void
    {
        // Explicit opt-out supersedes a pending (even invalid) transition.
        // Save the disabled source before trying to retire derived metadata.
        if ($name==='sources.json'&&$before['telegram']&&!$after['telegram']) {
            // Do not replace an existing journal until opt-out is saved.
            // If cache retirement fails, disabled consent (or the existing
            // journal) still prevents reuse. Re-enabling retires the cache
            // through the ordinary scope-change path.
            $write();
            self::retire($store);
            $store->write(self::TRANSITION,[]);
            return;
        }
        self::recoverScope($store);
        if ($before===$after) {
            $write();
            return;
        }
        $store->write(self::TRANSITION,[
            'file'=>$name,'before'=>CanonicalJson::digest($before,false),
            'after'=>CanonicalJson::digest($after,false),'generation'=>bin2hex(random_bytes(16)),
        ]);
        $write(); // If this throws, recovery will inspect the unchanged file.
        self::recoverScope($store);
    }

    private static function recoverScope(LocalStore $store): void
    {
        $transition=$store->read(self::TRANSITION);
        if ($transition===[])return;
        $name=$transition['file']??null;
        $generation=$transition['generation']??null;
        if (!in_array($name,['profile.json','sources.json','telegram_selected_account.json'],true)||
            !is_string($generation)||!preg_match('/^[a-f0-9]{32}$/D',$generation)||
            !is_string($transition['before']??null)||!preg_match('/^[a-f0-9]{64}$/D',$transition['before'])||
            !is_string($transition['after']??null)||!preg_match('/^[a-f0-9]{64}$/D',$transition['after'])) {
            throw new RuntimeException('Invalid Telegram scope transition');
        }
        $actual=CanonicalJson::digest($store->telegramScope($name,$store->read($name)),false);
        if ($actual!==($transition['before']??null)) {
            // Scope changed: retire even a legacy-only cache. The transition
            // remains recoverable until the empty projection is complete.
            self::publish($store,self::emptyState(),$generation,true);
        }
        $store->write(self::TRANSITION,[]);
    }

    private static function scopeDigest(LocalStore $store): string
    {
        $scopes=[];
        foreach (['profile.json','sources.json','telegram_selected_account.json'] as $name) {
            $scopes[$name]=$store->telegramScope($name,$store->read($name));
        }
        return CanonicalJson::digest($scopes,false);
    }

    public static function generation(LocalStore $store): ?string
    {
        return $store->withTelegramStateLock(function () use ($store) {
            $generation=self::load($store)['generation']??null;
            if ($generation!==null&&(!is_string($generation)||!preg_match('/^[a-f0-9]{32}$/D',$generation))) {
                throw new RuntimeException('Invalid Telegram scan generation');
            }
            return $generation;
        });
    }

    private static function projection(array $snapshot,string $id): array
    {
        foreach ($snapshot as &$part)$part[self::LEGACY_MARKER]=$id;
        unset($part);
        return $snapshot;
    }

    /** Enumerate the literal locked root; glob metacharacters in a directory
     * name must not redirect deletion to an unrelated sibling. */
    private static function removeAbandonedTemps(LocalStore $store): void
    {
        $names=[self::FILE,self::TRANSITION,...array_values(self::LEGACY)];
        foreach (new DirectoryIterator($store->root()) as $entry) {
            if ($entry->isDot())continue;
            foreach ($names as $name) {
                if (!preg_match('/^'.preg_quote($name,'/').'\.[a-f0-9]{12}\.tmp$/D',$entry->getFilename()))continue;
                if (($entry->isFile()||$entry->isLink())&&!unlink($entry->getPathname())) {
                    throw new RuntimeException('Unable to remove abandoned Telegram snapshot');
                }
                break;
            }
        }
    }

    /** Only complete projections are eligible for replay-free reuse. */
    private static function publish(LocalStore $store,array $snapshot,string $generation,bool $clear=false): array
    {
        self::removeAbandonedTemps($store);
        $desired=$clear?$snapshot:self::projection($snapshot,bin2hex(random_bytes(16)));
        $state=$snapshot+[
            'generation'=>$generation,'scope_digest'=>self::scopeDigest($store),
            'legacy_digest'=>CanonicalJson::digest($desired,false),
            'projection_pending'=>true,'projection_clear'=>$clear,
        ];
        $store->write(self::FILE,$state);
        foreach (self::LEGACY as $key=>$name)$store->write($name,$desired[$key]);
        unset($state['projection_pending'],$state['projection_clear']);
        $store->write(self::FILE,$state);
        return $state;
    }

    private static function retire(LocalStore $store): array
    {
        return self::publish($store,self::emptyState(),bin2hex(random_bytes(16)),true);
    }

    /** Adopt exactly what an older version committed. The new generation and
     * adopted data are one atomic file; no separate epoch write or replay. */
    private static function adopt(LocalStore $store,array $legacy): array
    {
        $clean=self::unmarked($legacy);
        if ($clean['history']===[]) {
            return self::retire($store);
        }
        // A legacy scan may itself have stopped between writes. Never mix
        // its new history with our marked, previous progress or cursor.
        if (!isset($legacy['history'][self::LEGACY_MARKER])) {
            foreach (['progress','cursor'] as $key) {
                if (isset($legacy[$key][self::LEGACY_MARKER]))$clean[$key]=[];
            }
        } elseif (count(array_unique(array_map(
            static fn($part)=>$part[self::LEGACY_MARKER]??'', $legacy)))!==1) {
            return self::retire($store);
        }
        $state=$clean+[
            'generation'=>bin2hex(random_bytes(16)),'scope_digest'=>self::scopeDigest($store),
            'legacy_digest'=>CanonicalJson::digest($legacy,false),
        ];
        $store->write(self::FILE,$state);
        return $state;
    }

    private static function load(LocalStore $store): array
    {
        self::recoverScope($store);
        self::removeAbandonedTemps($store);
        $state=$store->read(self::FILE);
        if (($state['projection_clear']??false)===true) {
            // Finishing an interrupted logout never requires reading old,
            // possibly malformed compatibility files.
            return self::retire($store);
        }
        if (!$store->sources()['telegram']) {
            try {$legacy=self::legacy($store);}
            catch (\Throwable) {return self::retire($store);}
            if ($state===[]&&$legacy===self::emptyState())return self::emptyState();
            if (array_intersect_key($state,self::LEGACY)===self::emptyState()&&
                $legacy===self::emptyState())return $state;
            return self::retire($store);
        }
        if ($state!==[]&&isset($state['scope_digest'])&&$state['scope_digest']!==self::scopeDigest($store)) {
            return self::retire($store);
        }
        try {$legacy=self::legacy($store);}
        catch (\Throwable $e) {
            if (isset($state['projection_pending'])||isset($state['projection_before']))return self::retire($store);
            throw $e;
        }
        if ($state===[]) {
            return $legacy===self::emptyState()?self::emptyState():self::adopt($store,$legacy);
        }
        foreach (self::LEGACY as $key=>$name) {
            if (!is_array($state[$key]??null))throw new RuntimeException('Invalid Telegram scan state');
        }
        $matches=($state['legacy_digest']??null)===CanonicalJson::digest($legacy,false);
        if (isset($state['projection_pending'])||isset($state['projection_before'])) {
            // Matching the *old* files is not proof of session continuity:
            // a downgraded client could have logged out and reconnected.
            // Only the already-complete new projection may be retained.
            if (!$matches)return self::retire($store);
            unset($state['projection_pending'],$state['projection_before'],$state['projection_clear']);
            $store->write(self::FILE,$state);
            return $state;
        }
        if ($matches)return $state;
        return self::adopt($store,$legacy);
    }

    public static function read(LocalStore $store): array
    {
        return $store->withTelegramStateLock(fn()=>array_intersect_key(self::load($store),self::LEGACY));
    }

    public static function commit(LocalStore $store,array $history,array $progress,array $cursor,
                                  ?callable $validate=null): void
    {
        $store->withTelegramStateLock(function () use ($store,$history,$progress,$cursor,$validate) {
            $state=self::load($store);
            if ($validate!==null)$validate();
            if (!$store->sources()['telegram'])throw new RuntimeException('Telegram collection is disabled');
            self::publish($store,compact('history','progress','cursor'),
                $state['generation']??bin2hex(random_bytes(16)));
        });
    }

    public static function clear(LocalStore $store,bool $disable=false): void
    {
        // Settings take the publication lock before the state lock when both
        // are needed. Never acquire a publication lock while holding this one.
        if ($disable&&$store->sources()['telegram'])$store->setSources(['telegram'=>false]);
        $store->withTelegramStateLock(function () use ($store,$disable) {
            if ($disable&&$store->sources()['telegram']) {
                throw new RuntimeException('Telegram was enabled during disconnect; retry logout');
            }
            // Explicit cache retirement supersedes any interrupted scope
            // transition. Do not require its successful replay before clearing.
            self::retire($store);
            $store->write(self::TRANSITION,[]);
        });
    }
}
