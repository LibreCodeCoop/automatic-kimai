<?php
declare(strict_types=1);

namespace App\AutomaticKimai;

use PDO;
use Pdo\Sqlite;
use RuntimeException;

/** Automatic consent is separate from the one-time legacy writer handoff. */
final class PublicationGate
{
    public static function assertReady(LocalStore $store,Profile $profile,
                                       array $credentials,int $userId): void
    {
        if (!$profile->allowsAutomaticPublication() ||
            ($credentials['KIMAI_AUTO_PREVIEW_OPT_IN']??'')!=='true') {
            throw new RuntimeException('Automatic worklog publication is not opted in');
        }
        self::assertManualReady($store,$profile,$userId);
    }

    /** Manual entries require human confirmation, not automatic consent. */
    public static function assertManualReady(LocalStore $store,Profile $profile,int $userId): void
    {
        if ($userId<1)throw new RuntimeException('Invalid Kimai identity');
        if (self::requiresLegacyCutover($store)) {
            self::assertLegacyCutoverReady($store,$profile,$userId);
        }
    }

    /** Fresh PHP profiles never need a fabricated Python migration record. */
    public static function requiresLegacyCutover(LocalStore $store): bool
    {
        $path=$store->root().'/cutover.json';
        if (file_exists($path)||is_link($path))return true;

        // Older imports can predate the explicit pending marker. Inspect only
        // the existing SQLite schema; do not create or mutate a ledger here.
        $ledger=$store->ledgerFile();
        if (!file_exists($ledger))return false;
        if (!is_file($ledger))throw new RuntimeException('Invalid ledger file');
        $db=new PDO('sqlite:'.$ledger,null,null,[
            PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
            Sqlite::ATTR_OPEN_FLAGS=>Sqlite::OPEN_READONLY,
            PDO::ATTR_TIMEOUT=>20,
        ]);
        return $db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='legacy_publications'")->fetchColumn()!==false;
    }

    /** Called only by explicit legacy import workflows, before modifying state. */
    public static function beginLegacyMigration(LocalStore $store): void
    {
        $path=$store->root().'/cutover.json';
        if (!file_exists($path)&&!is_link($path)) {
            $store->write('cutover.json',['writer'=>'python','supervised_cutover_completed'=>false]);
        }
    }

    /** Operator preflight must require a real, identity-bound handoff. */
    public static function assertLegacyCutoverReady(LocalStore $store,Profile $profile,int $userId): void
    {
        $state=$store->read('cutover.json');
        if (($state['writer']??null)!=='php' ||
            ($state['supervised_cutover_completed']??null)!==true ||
            ($state['legacy_publisher_stopped']??null)!==true ||
            ($state['history_caught_up']??null)!==true ||
            ($state['verified_user_id']??null)!==$userId ||
            ($state['profile_id']??null)!==$profile->get('profile_id') ||
            !is_string($state['history_snapshot_sha256']??null) ||
            !preg_match('/^[a-f0-9]{64}$/D',$state['history_snapshot_sha256']) ||
            !is_string($state['verified_at_utc']??null) ||
            strtotime($state['verified_at_utc'])===false) {
            throw new RuntimeException('A migração do publicador legado precisa ser concluída e reconciliada antes de registrar horas.');
        }
    }
}
