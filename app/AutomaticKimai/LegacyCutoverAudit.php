<?php
declare(strict_types=1);

namespace App\AutomaticKimai;

use PDO;
use RuntimeException;

/**
 * Read-only cross-runtime migration inventory. A successful inventory is
 * evidence of known local state, never authorization to cut over publishers.
 *
 * Only aggregated counts and machine-readable blocker codes leave this class.
 * Database identifiers, payloads and personal descriptions remain private.
 */
final class LegacyCutoverAudit
{
    /** @return array<string,mixed> */
    public function inspect(string $legacyCache,string $phpState,?int $userId=null,?string $profileId=null): array
    {
        $legacy=rtrim($legacyCache,'/');
        $target=rtrim($phpState,'/');
        if ($legacy===''||$target===''||$legacy[0]!=='/'||$target[0]!=='/'||
            is_link($legacy)||is_link($target)||
            !is_dir($legacy)||!is_dir($target)) {
            throw new RuntimeException('Audit requires real absolute private directories');
        }
        $sources=[
            'python_queue'=>$legacy.'/session_review_queue.sqlite3',
            'python_outbox'=>$legacy.'/kimai_publish_outbox.sqlite3',
            'python_ledger'=>$legacy.'/cooperator_agent_state/ledger.sqlite3',
            'php_queue'=>$target.'/review_queue.sqlite3',
            'php_ledger'=>$target.'/ledger.sqlite3',
        ];
        $db=[];
        foreach ($sources as $key=>$filename) {
            $db[$key]=$this->openPrivate($filename);
        }
        if ($userId!==null || $profileId!==null) {
            if ($userId===null||$userId<1||$profileId===null||$profileId==='') {
                throw new RuntimeException('Missing migration identity');
            }
            $expected=CanonicalJson::digest(['user'=>$userId,'profile'=>$profileId],false);
            foreach (['python_ledger','php_ledger'] as $ledger) {
                $identity=$db[$ledger]->query("SELECT value FROM context WHERE key='identity'")->fetchColumn();
                if (!is_string($identity)||!hash_equals($expected,$identity)) {
                    throw new RuntimeException('Migration ledger identity mismatch');
                }
            }
        }
        // The legacy audio observer writes timestamps/stream metadata, not
        // recordings. An audio history is a parity requirement if present.
        $audioFile=$legacy.'/telegram_audio_metadata.sqlite3';
        $audioSampleCount=0;$audioDifferences=0;
        if (is_file($audioFile)||is_link($audioFile)) {
            $audio=$this->openPrivate($audioFile);
            $columns=array_column($audio->query('PRAGMA table_info("samples")')->fetchAll(),'name');
            if ($columns===[])throw new RuntimeException('Legacy audio metadata schema unavailable');
            $audioSampleCount=(int)$audio->query('SELECT COUNT(*) FROM samples')->fetchColumn();
            if ($audioSampleCount>0) {
                $targetAudio=$target.'/telegram_audio_metadata.sqlite3';
                $audioDifferences=is_file($targetAudio)?
                    $this->differentRows($audio,'samples',$this->openPrivate($targetAudio),'samples',
                        ['timestamp_utc','telegram_capture','telegram_playback','telegram_communication','probe_ok']):
                    $audioSampleCount;
            }
            unset($audio);
        }
        $pQueue=$this->rows($db['python_queue'],'sessions',
            ['id','status','source_digest']);
        $newQueue=$this->rows($db['php_queue'],'sessions',
            ['id','status','source_digest']);
        $pOutbox=$this->rows($db['python_outbox'],'publications',
            ['idempotency_key','state']);
        $pIntents=$this->rows($db['python_ledger'],'intents',
            ['intent_id','state']);
        $newIntents=$this->rows($db['php_ledger'],'intents',
            ['intent_id','state']);
        $pSessions=$this->rows($db['python_ledger'],'sessions',
            ['session_id','remote_id']);
        $newSessions=$this->rows($db['php_ledger'],'sessions',
            ['session_id','remote_id']);
        $pDeclarations=$this->rows($db['python_ledger'],'human_declarations',
            ['session_id','payroll_approved']);
        $newDeclarations=$this->rows($db['php_ledger'],'human_declarations',
            ['session_id','payroll_approved']);
        $archiveQueue=$this->optionalRows($db['php_queue'],'legacy_review_sessions',
            ['id','status','source_digest']);
        $archiveOutbox=$this->optionalRows($db['php_ledger'],'legacy_publications',
            ['idempotency_key','state']);

        $missingQueue=$this->missing($pQueue,$newQueue,'id');
        $missingIntents=$this->missing($pIntents,$newIntents,'intent_id');
        $missingLedgerSessions=$this->missing($pSessions,$newSessions,'session_id');
        $missingDeclarations=$this->missing($pDeclarations,$newDeclarations,'session_id');
        $divergentQueue=$this->diverged($pQueue,$newQueue,'id','source_digest');
        $divergentRemote=$this->diverged($pSessions,$newSessions,'session_id','remote_id');
        $unresolvedOutbox=array_filter($pOutbox,static fn($row)=>
            !in_array($row['state'],[
                'confirmed','confirmed_amendment','confirmed_preview',
                'confirmed_rounded','superseded',
            ],true));
        $pendingQueue=array_filter($pQueue,static fn($row)=>
            in_array($row['status'],['approved','uncertain','sending'],true));
        $pendingIntents=array_filter($pIntents,static fn($row)=>
            !in_array($row['state'],[
                'confirmed','covered','superseded','cancelled','rejected',
            ],true));
        // Historical review proposals are preserved separately: today's PHP
        // algorithm may legitimately improve their evidence segmentation.
        $missingArchivedQueue=$this->missing($pQueue,$archiveQueue,'id');
        $differentArchiveDigest=$this->diverged($pQueue,$archiveQueue,'id','source_digest');
        $differentArchiveStatus=$this->diverged($pQueue,$archiveQueue,'id','status');
        $missingArchivedOutbox=$this->missing($pOutbox,$archiveOutbox,'idempotency_key');
        $differentArchiveOutbox=$this->diverged($pOutbox,$archiveOutbox,'idempotency_key','state');
        $missingProvenance=count($missingArchivedOutbox)>0||
            count($differentArchiveOutbox)>0;

        // Imported audio rows alone do not prove the replacement observer is
        // alive. Require recent, consecutive samples explicitly made by PHP.
        $audioRuntimeReady=$audioSampleCount===0 || AudioRuntime::healthy($target);
        $checks=[
            'queue_missing'=>count($missingQueue),
            'queue_evidence_changed'=>count($divergentQueue),
            'legacy_queue_archive_missing'=>count($missingArchivedQueue),
            'legacy_queue_archive_digest_changed'=>count($differentArchiveDigest),
            'legacy_queue_archive_status_changed'=>count($differentArchiveStatus),
            'legacy_publications_missing'=>count($missingArchivedOutbox),
            'legacy_publications_state_changed'=>count($differentArchiveOutbox),
            'ledger_intents_missing'=>count($missingIntents),
            'ledger_sessions_missing'=>count($missingLedgerSessions),
            'ledger_remote_id_differences'=>count($divergentRemote),
            'human_declarations_missing'=>count($missingDeclarations),
            'legacy_pending_queue'=>count($pendingQueue),
            'legacy_unresolved_intents'=>count($pendingIntents),
            'legacy_unknown_outbox'=>count($unresolvedOutbox),
            'outbox_not_yet_mapped'=>(int)$missingProvenance,
            'legacy_audio_metadata_needs_php_runtime'=>(int)!$audioRuntimeReady,
            'legacy_audio_metadata_differences'=>$audioDifferences,
            'legacy_publications_extra'=>count($this->missing($archiveOutbox,$pOutbox,'idempotency_key')),
            'legacy_review_archive_extra'=>count($this->missing($archiveQueue,$pQueue,'id')),
        ];
        // Active review differences do not block cutover when original
        // approvals and evidence are preserved in the immutable archive.
        $informational=['queue_missing'=>true,'queue_evidence_changed'=>true];
        if ($userId!==null) {
            // Completion requires exact source rows, not merely matching
            // IDs/counts. PHP may contain additional newer native records.
            $differences=0;
            foreach (LegacyHistoryImporter::LEDGER_TABLES as $table=>$columns) {
                $differences+=$this->differentRows($db['python_ledger'],$table,
                    $db['php_ledger'],$table,$columns);
            }
            $differences+=$this->differentRows($db['python_outbox'],'publications',
                $db['php_ledger'],'legacy_publications',LegacyHistoryImporter::PUBLICATION_COLUMNS);
            $differences+=$this->differentRows($db['python_queue'],'sessions',
                $db['php_queue'],'legacy_review_sessions',LegacyHistoryImporter::REVIEW_COLUMNS);
            $checks['legacy_history_row_differences']=$differences;
        }
        $blockers=array_keys(array_filter($checks,
            static fn($value,$name)=>$value>0&&!isset($informational[$name]),
            ARRAY_FILTER_USE_BOTH));
        return [
            'mode'=>'read_only',
            'writes_performed'=>0,
            'state_inventory_complete'=>true,
            'state_parity_verified'=>$blockers===[],
            'safe_to_disable_python_publisher'=>false,
            'additional_runtime_parity_required'=>true,
            'php_audio_runtime_recent'=>$audioRuntimeReady,
            'counts'=>[
                'python_queue'=>count($pQueue),
                'php_queue'=>count($newQueue),
                'archived_python_queue'=>count($archiveQueue),
                'python_outbox'=>count($pOutbox),
                'archived_python_outbox'=>count($archiveOutbox),
                'python_ledger_intents'=>count($pIntents),
                'php_ledger_intents'=>count($newIntents),
                'python_ledger_sessions'=>count($pSessions),
                'php_ledger_sessions'=>count($newSessions),
                'python_human_declarations'=>count($pDeclarations),
                'php_human_declarations'=>count($newDeclarations),
                'legacy_audio_metadata_samples'=>$audioSampleCount,
            ],
            'blocker_counts'=>$checks,
            'blocker_codes'=>$blockers,
        ];
    }

    /** Fingerprint a frozen, owner-private snapshot, not a live SQLite WAL. */
    public static function snapshotDigest(string $legacyCache): string
    {
        $root=rtrim($legacyCache,'/');
        if ($root===''||!str_starts_with($root,'/')||!is_dir($root)||is_link($root)) {
            throw new RuntimeException('Frozen private snapshot required');
        }
        $names=['cooperator_agent_state/ledger.sqlite3','session_review_queue.sqlite3',
            'kimai_publish_outbox.sqlite3'];
        if (file_exists($root.'/telegram_audio_metadata.sqlite3')||is_link($root.'/telegram_audio_metadata.sqlite3')) {
            $names[]='telegram_audio_metadata.sqlite3';
        }
        $hashes=[];
        foreach ($names as $name) {
            $path=$root.'/'.$name;
            if (!is_file($path)||is_link($path)||is_link(dirname($path))||
                (DIRECTORY_SEPARATOR==='/'&&(fileperms($path)&0077)!==0)) {
                throw new RuntimeException('Invalid frozen snapshot file');
            }
            foreach (['-wal','-journal','-shm'] as $suffix) {
                if (file_exists($path.$suffix)||is_link($path.$suffix)) {
                    throw new RuntimeException('Snapshot must be checkpointed and offline');
                }
            }
            $hash=hash_file('sha256',$path);
            if ($hash===false)throw new RuntimeException('Unable to fingerprint snapshot');
            $hashes[$name]=$hash;
        }
        return CanonicalJson::digest($hashes,false);
    }

    /** Confirm published IDs belong to the configured account and match
     * the available historic record, not just the local archive.
     * Never issue mutations or expose payloads in audit output. */
    public function verifyPublishedRecords(string $source,KimaiClient $api,int $userId,\DateTimeZone $zone): void
    {
        $ledger=$this->openPrivate($source.'/cooperator_agent_state/ledger.sqlite3');
        $outbox=$this->openPrivate($source.'/kimai_publish_outbox.sqlite3');
        $queue=$this->openPrivate($source.'/session_review_queue.sqlite3');
        $remote=[];
        $fetch=static function (int $id) use ($api,$userId,&$remote): array {
            if (!isset($remote[$id])) {
                $row=Reconciler::snapshot($api->request('GET','/timesheets/'.$id)['data']);
                if ($row['id']!==$id||$row['user']!==$userId) {
                    throw new RuntimeException('Published remote record does not belong to this account');
                }
                $remote[$id]=$row;
            }
            return $remote[$id];
        };
        $verified=[];
        foreach ($this->rows($ledger,'sessions',['remote_id','remote_snapshot_json']) as $row) {
            $id=(int)$row['remote_id'];
            if ($id<1)throw new RuntimeException('Invalid historic publication ID');
            $expected=Reconciler::snapshot(json_decode($row['remote_snapshot_json'],true,512,JSON_THROW_ON_ERROR));
            if ($expected!==$fetch($id))throw new RuntimeException('Published remote snapshot differs');
            $verified[$id]=true;
        }
        foreach ([
            [$outbox,'publications',['remote_id','state','payload_json']],
            [$ledger,'intents',['remote_id','state','payload_json']],
            [$queue,'sessions',['remote_id','status','approval_json']],
        ] as [$db,$table,$columns]) {
            foreach ($this->rows($db,$table,$columns) as $row) {
                $state=$row[$columns[1]];
                $id=(int)($row['remote_id']??0);
                if (!in_array($state,['confirmed','confirmed_amendment','confirmed_preview','confirmed_rounded','reconciled'],true))continue;
                if ($id<1) {
                    if (str_starts_with($state,'confirmed')||$state==='reconciled')throw new RuntimeException('Missing published remote ID');
                    continue;
                }
                $actual=$fetch($id);
                if (isset($verified[$id]))continue;
                $payload=json_decode((string)($row[$columns[2]]??'null'),true,512,JSON_THROW_ON_ERROR);
                if (!is_array($payload))throw new RuntimeException('Remote publication provenance missing');
                $expected=$payload['kimai']??$payload['payload']??$payload;
                if (!is_array($expected))throw new RuntimeException('Invalid historic publication payload');
                // A numeric ID and owner alone can collide on another server.
                // Require a concrete historic interval, catalog and description.
                foreach (['begin','end','project','activity','description'] as $field) {
                    if (!array_key_exists($field,$expected))throw new RuntimeException('Incomplete historic remote provenance');
                    $value=$expected[$field];
                    if (in_array($field,['begin','end'],true)) {
                        if (!is_string($value)||$value==='')throw new RuntimeException('Invalid historic interval');
                        $value=(new \DateTimeImmutable($value,$zone))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:sP');
                    }
                    if ($value!==$actual[$field])throw new RuntimeException('Historic remote publication differs');
                }
                if (array_key_exists('billable',$expected)&&$expected['billable']!==$actual['billable']) {
                    throw new RuntimeException('Historic remote billing state differs');
                }
                $verified[$id]=true;
            }
        }
    }

    private function differentRows(PDO $source,string $sourceTable,PDO $target,string $targetTable,
                                   array $columns): int
    {
        $before=$this->rows($source,$sourceTable,$columns);
        $after=$this->optionalRows($target,$targetTable,$columns);
        $key=$columns[0];
        $indexed=[];
        foreach ($after as $row)$indexed[$row[$key]]=$row;
        $differences=0;
        foreach ($before as $row) {
            $candidate=$indexed[$row[$key]]??null;
            if ($candidate===null) {
                $differences++;
                continue;
            }
            foreach ($columns as $column) {
                if ($row[$column]!==$candidate[$column]) {
                    $differences++;
                    break;
                }
            }
        }
        return $differences;
    }

    private function openPrivate(string $filename): PDO
    {
        if (!is_file($filename)||is_link($filename)||is_link(dirname($filename))) {
            throw new RuntimeException('Migration database missing or symlinked');
        }
        if ((fileperms($filename)&0077)!==0) {
            throw new RuntimeException('Migration database must be owner-only');
        }
        $db=new PDO('sqlite:'.$filename,null,null,[
            \Pdo\Sqlite::ATTR_OPEN_FLAGS=>\Pdo\Sqlite::OPEN_READONLY,
            PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
            PDO::ATTR_TIMEOUT=>10,
        ]);
        $db->exec('PRAGMA query_only = ON');
        if ($db->query('PRAGMA quick_check')->fetchColumn()!=='ok') {
            throw new RuntimeException('Migration database failed SQLite integrity check');
        }
        return $db;
    }

    /** @return array<int,array<string,mixed>> */
    private function rows(PDO $db,string $table,array $columns): array
    {
        if (!preg_match('/^[a-z_]+$/D',$table))throw new RuntimeException('Invalid table');
        $available=$db->query('PRAGMA table_info("'.$table.'")')->fetchAll();
        $known=array_column($available,'name');
        if (array_diff($columns,$known)!==[]) {
            throw new RuntimeException('Migration database schema does not match');
        }
        foreach ($columns as $col) {
            if (!preg_match('/^[a-z_]+$/D',$col))throw new RuntimeException('Invalid column');
        }
        return $db->query('SELECT '.implode(',',$columns).' FROM "'.$table.'"')->fetchAll();
    }

    private function optionalRows(PDO $db,string $table,array $columns): array
    {
        $present=$db->query("SELECT name FROM sqlite_master WHERE type='table' AND name=".$db->quote($table))->fetchColumn();
        return $present===false?[]:$this->rows($db,$table,$columns);
    }

    private function missing(array $old,array $new,string $key): array
    {
        $seen=array_fill_keys(array_column($new,$key),true);
        return array_filter($old,static fn($row)=>!isset($seen[$row[$key]]));
    }

    private function diverged(array $old,array $new,string $key,string $column): array
    {
        $byKey=[];
        foreach ($new as $row)$byKey[$row[$key]]=$row[$column];
        return array_filter($old,static fn($row)=>
            array_key_exists($row[$key],$byKey) &&
            (string)$byKey[$row[$key]]!==(string)$row[$column]);
    }
}
