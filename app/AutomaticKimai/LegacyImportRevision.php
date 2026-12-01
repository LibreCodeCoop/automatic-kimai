<?php
declare(strict_types=1);

namespace App\AutomaticKimai;

use PDO;
use Pdo\Sqlite;
use RuntimeException;

/** A revision commits in the SAME SQLite transaction as imported history. */
final class LegacyImportRevision
{
    private const FILES=['ledger.sqlite3','review_queue.sqlite3','telegram_audio_metadata.sqlite3'];

    public static function advance(PDO $db,string $revision): void
    {
        $db->exec('CREATE TABLE IF NOT EXISTS legacy_import_revision (
            singleton INTEGER PRIMARY KEY CHECK(singleton=1), revision TEXT NOT NULL)');
        $db->prepare('INSERT OR REPLACE INTO legacy_import_revision VALUES(1,?)')->execute([$revision]);
    }

    public static function read(LocalStore $store): ?array
    {
        $revisions=[];
        foreach (self::FILES as $name) {
            $path=$store->root().'/'.$name;
            if (is_link($path))throw new RuntimeException('Unsafe migration database');
            if (!file_exists($path))continue;
            $db=new PDO('sqlite:'.$path,null,null,[
                PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
                Sqlite::ATTR_OPEN_FLAGS=>Sqlite::OPEN_READONLY,
                PDO::ATTR_TIMEOUT=>2,
            ]);
            if ($db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='legacy_import_revision'")->fetchColumn()===false)continue;
            $value=$db->query('SELECT revision FROM legacy_import_revision WHERE singleton=1')->fetchColumn();
            if (!is_string($value)||!preg_match('/^[a-f0-9]{32}$/D',$value)) {
                throw new RuntimeException('Invalid migration revision');
            }
            $revisions[$name]=$value;
        }
        return $revisions===[]?null:$revisions;
    }
}
