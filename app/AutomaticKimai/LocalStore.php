<?php
declare(strict_types=1);

namespace App\AutomaticKimai;

use Illuminate\Support\Facades\Crypt;
use RuntimeException;

/**
 * User-local profile and encrypted credentials. Never store secrets in
 * repository files, page HTML, review logs or timesheet descriptions.
 */
final class LocalStore
{
    private const RESUME_PENDING='legacy-resume-pending.json';
    private string $root;
    private readonly PrivateStorageDurability $durability;

    public function __construct(?string $root=null,?PrivateStorageDurability $durability=null)
    {
        $this->durability=$durability??new PrivateStorageDurability();
        $this->root=rtrim($root??storage_path('app/private/automatic-kimai'),'/');
        $this->ensure($this->root);
    }

    public function root(): string {return $this->root;}

    private function ensure(string $dir): void
    {
        if (is_link($dir))throw new RuntimeException('Symlinked profile storage forbidden');
        if (!is_dir($dir) && !mkdir($dir,0700,true) && !is_dir($dir)) {
            throw new RuntimeException('Unable to initialize private profile storage');
        }
        if (DIRECTORY_SEPARATOR==='/' && (fileperms($dir)&0007)!==0)chmod($dir,0700);
    }

    private function path(string $name): string
    {
        if (!preg_match('/^[A-Za-z0-9_.-]{1,100}$/D',$name))throw new RuntimeException('Invalid local filename');
        $path=$this->root.'/'.$name;
        if (is_link($path))throw new RuntimeException('Refusing linked private file');
        return $path;
    }

    public function read(string $name,array $default=[]): array
    {
        $path=$this->path($name);
        if (!is_file($path))return $default;
        if (DIRECTORY_SEPARATOR==='/' && (fileperms($path)&0077)!==0) {
            throw new RuntimeException('Private file must be chmod 600');
        }
        $raw=file_get_contents($path);
        if ($raw===false)throw new RuntimeException('Unable to read private file');
        $value=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
        if (!is_array($value))throw new RuntimeException('Invalid private JSON');
        return $value;
    }

    private bool $telegramStateLocked=false;

    public function withTelegramStateLock(callable $work): mixed
    {
        if ($this->telegramStateLocked)return $work();
        return MonitoringJobLock::run($this,'telegram-state',function () use ($work) {
            $this->telegramStateLocked=true;
            try {return $work();}
            finally {$this->telegramStateLocked=false;}
        },2000);
    }

    public function telegramScope(string $name,array $data): array
    {
        if ($name==='sources.json') {
            return [
                'telegram'=>(bool)($data['telegram']??false),
                'telegram_setup'=>(bool)($data['telegram_setup']??$data['telegram']??false),
            ];
        }
        if ($name==='profile.json'&&$data!==[]) {
            $data=array_replace([
                'profile_id'=>'user','work_messenger_dialog_ids'=>[],
                'work_messenger_labels'=>[],'work_messenger_group_titles'=>[],
                'work_messenger_classification_labels'=>[],
            ],$data);
        }
        $keys=match($name) {
            'profile.json'=>['profile_id','work_messenger_dialog_ids',
                'work_messenger_labels','work_messenger_group_titles','work_messenger_classification_labels'],
            'telegram_selected_account.json'=>['account_id','selection_digest'],
        };
        $scope=[];
        foreach ($keys as $key)$scope[$key]=$data[$key]??null;
        return $scope;
    }

    public function write(string $name,array $data): void
    {
        if (in_array($name,['profile.json','sources.json','telegram_selected_account.json'],true)) {
            $this->withTelegramStateLock(function () use ($name,$data) {
                TelegramScanState::changeScope($this,$name,
                    $this->telegramScope($name,$this->read($name)),
                    $this->telegramScope($name,$data),
                    fn()=>$this->writeJson($name,$data));
            });
            return;
        }
        $this->writeJson($name,$data);
    }

    private function writeJson(string $name,array $data): void
    {
        $path=$this->path($name);
        $payload=json_encode($data,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT);
        $tmp=$path.'.'.bin2hex(random_bytes(6)).'.tmp';
        $file=fopen($tmp,'x');
        if (!$file)throw new RuntimeException('Unable to reserve private file');
        chmod($tmp,0600);
        try {
            try {
                if (fwrite($file,$payload)!==strlen($payload)||!fflush($file)) {
                    throw new RuntimeException('Unable to write complete JSON');
                }
            } finally {fclose($file);}
            if (!rename($tmp,$path))throw new RuntimeException('Unable to publish private JSON');
        } finally {
            // A failed/partial write must never replace the old snapshot.
            if (is_file($tmp))@unlink($tmp);
        }
        chmod($path,0600);
    }

    public function profile(): ?Profile
    {
        $raw=$this->read('profile.json');
        return $raw===[]?null:new Profile($raw);
    }

    /** Serialize settings changes with all Kimai publication and reconciliation. */
    private mixed $publicationLock=null;

    public function withPublicationLock(callable $operation): mixed
    {
        if (is_resource($this->publicationLock))return $operation();
        $path=$this->path('daily.lock');
        $lock=fopen($path,'c');
        if (!$lock)throw new RuntimeException('Cannot acquire private reconciliation lock');
        chmod($path,0600);
        if (!flock($lock,LOCK_EX|LOCK_NB)) {
            fclose($lock);
            throw new RuntimeException('Another reconciliation is running');
        }
        $this->publicationLock=$lock;
        try {return $operation();}
        finally {
            $this->publicationLock=null;
            flock($lock,LOCK_UN);
            fclose($lock);
        }
    }

    public function saveProfile(Profile $profile): void
    {
        $this->withPublicationLock(fn()=>$this->write('profile.json',$profile->toArray()));
    }

    /** Read device-local credentials, including private migration metadata. */
    private function storedCredentials(): array
    {
        $path=$this->path('secrets.enc');
        if (!is_file($path))return [];
        $encoded=file_get_contents($path);
        if ($encoded===false)throw new RuntimeException('Cannot read credentials');
        try {
            $data=json_decode(Crypt::decryptString($encoded),true,512,JSON_THROW_ON_ERROR);
        } catch (\Throwable) {throw new RuntimeException('Cannot decrypt local credentials with this app key');}
        if (!is_array($data))throw new RuntimeException('Invalid decrypted credentials');
        return $data;
    }

    public function credentials(): array
    {
        $data=$this->storedCredentials();
        // Private migration metadata is never a portable credential or setting.
        unset($data['KIMAI_WRITE_ENABLED'],$data['legacy_handoff_generation'],$data['legacy_publication_hold']);
        return $data;
    }

    /** An old false value is ambiguous only for an already-completed
     * legacy handoff. Preserve that hold rather than silently enabling it.
     * Fresh setup defaults must not create a new publication requirement. */
    public function legacyPublicationHeld(): bool
    {
        // A pending resume survives interruption between replacing the
        // credentials and durably completing the verified handoff.
        $pending=$this->root.'/'.self::RESUME_PENDING;
        return file_exists($pending)||is_link($pending)||
            $this->hasLegacyHold($this->storedCredentials());
    }

    private function hasLegacyHold(array $credentials): bool
    {
        if (($credentials['legacy_publication_hold']??false)===true)return true;
        if (($credentials['KIMAI_WRITE_ENABLED']??null)!=='false')return false;
        $marker=$this->read('cutover.json');
        return ($marker['writer']??null)==='php' &&
            ($marker['supervised_cutover_completed']??null)===true;
    }

    private function retireWriterFlag(array $credentials): array
    {
        if ($this->hasLegacyHold($credentials))$credentials['legacy_publication_hold']=true;
        unset($credentials['KIMAI_WRITE_ENABLED']);
        return $credentials;
    }

    /** Must precede any migration commit or real publication. Old versions
     * cannot authorize writes using these retired credentials. On POSIX,
     * flush the containing directory before any SQLite history commit. */
    public function retireLegacyWriterAuthorization(): void
    {
        $this->withPublicationLock(function () {
            $old=$this->storedCredentials();
            $next=$this->retireWriterFlag($old);
            if ($next!==$old)$this->replaceCredentials($next,true);
            elseif (DIRECTORY_SEPARATOR==='/'&&is_file($this->path('secrets.enc'))) {
                // Also cover an earlier rename whose directory sync failed.
                $this->syncCredentialDirectory();
            }
        });
    }

    /** Called only after an explicit, verified operator handoff. */
    public function releaseLegacyPublicationHold(): void
    {
        $this->withPublicationLock(function () {
            $pending=$this->path(self::RESUME_PENDING);
            // Establish a durable veto before removing the credential hold.
            // A retry is safe even when the credentials were already replaced.
            $this->write(self::RESUME_PENDING,['pending'=>true]);
            $this->durability->file($pending);
            $this->durability->file($this->path('cutover.json'));
            $this->syncCredentialDirectory();
            $old=$this->storedCredentials();
            $next=$this->retireWriterFlag($old);
            unset($next['legacy_publication_hold']);
            if ($next!==$old)$this->replaceCredentials($next,true);
            else {
                $this->durability->file($this->path('secrets.enc'));
                $this->syncCredentialDirectory();
            }
            // Both authorization and credentials are durable now. All failures
            // before this unlink leave the pending veto active.
            if (!unlink($pending))throw new RuntimeException('Cannot finish legacy publication resume');
            try {
                $this->syncCredentialDirectory();
            } catch (\Throwable $e) {
                // The unlink is visible but might not survive power loss.
                // It is safe to retry; do not claim that publication is blocked.
                throw new LegacyResumeIndeterminate('Verified resume persisted; final unblock durability uncertain',0,$e);
            }
        });
    }

    /** Private connection epoch, never part of a portable settings snapshot. */
    public function legacyHandoffGeneration(): ?string
    {
        $value=$this->storedCredentials()['legacy_handoff_generation']??null;
        if ($value!==null && (!is_string($value)||!preg_match('/^[a-f0-9]{32}$/D',$value))) {
            throw new RuntimeException('Invalid connection generation');
        }
        return $value;
    }

    public function saveCredentials(array $new): void
    {
        $approved=[
            'KIMAI_BASE_URL','KIMAI_API_TOKEN','NEXTCLOUD_URL',
            'NEXTCLOUD_USERNAME','NEXTCLOUD_LOGIN_NAME','NEXTCLOUD_APP_PASSWORD',
            'GITHUB_TOKEN','TELEGRAM_API_ID','TELEGRAM_API_HASH',
            'TELEGRAM_SESSION','KIMAI_AUTO_PREVIEW_OPT_IN',
            'KIMAI_MANUAL_PREVIEW_ENABLED',
        ];
        if (array_diff(array_keys($new),$approved)!==[]) {
            throw new RuntimeException('Unknown secret or setting');
        }
        $this->withPublicationLock(fn()=>$this->mergeCredentials($new));
    }

    /** Check before saving the first explicit setup, under the same lock. */
    public function isFreshInstallation(): bool
    {
        return $this->withPublicationLock(function () {
            $creds=$this->credentials();
            return $this->profile()===null && empty($creds['KIMAI_BASE_URL']) &&
                empty($creds['KIMAI_API_TOKEN']) && !file_exists($this->ledgerFile()) &&
                !file_exists($this->reviewQueueFile()) && !PublicationGate::requiresLegacyCutover($this);
        });
    }

    /** Capture all inputs together; callers recheck them under the write lock. */
    public function publicationSettings(): array
    {
        return $this->withPublicationLock(fn()=>[
            'profile'=>$this->profile()?->toArray(),
            'credentials'=>$this->credentials(),
            'sources'=>$this->sources(),
            'handoff_generation'=>$this->legacyHandoffGeneration(),
            'legacy_publication_held'=>$this->legacyPublicationHeld(),
        ]);
    }

    public function assertPublicationSettings(array $expected): void
    {
        if ($this->publicationSettings()!==$expected) {
            throw new RuntimeException('As configurações mudaram durante a análise. Execute novamente.');
        }
    }

    private function mergeCredentials(array $new): void
    {
        $old=$this->storedCredentials();
        $merged=$this->retireWriterFlag($old);
        $previousEndpoint=$merged['KIMAI_BASE_URL']??null;
        $previousToken=$merged['KIMAI_API_TOKEN']??null;
        foreach ($new as $key=>$value) {
            if ($value===null || $value==='')continue;
            if (!is_scalar($value))throw new RuntimeException('Invalid credential');
            $merged[$key]=(string)$value;
        }
        // Bind authorization to the connection, not just the device.
        // Rotate the epoch atomically with changes to an existing endpoint
        // or token. Failed saves retain the previous authorization.
        $nextEndpoint=$merged['KIMAI_BASE_URL']??null;
        $nextToken=$merged['KIMAI_API_TOKEN']??null;
        if (($previousEndpoint!==null && $nextEndpoint!==null &&
            rtrim(trim((string)$previousEndpoint),'/')!==rtrim(trim($nextEndpoint),'/')) ||
            ($previousToken!==null && $previousToken!==$nextToken)) {
            $merged['legacy_handoff_generation']=bin2hex(random_bytes(16));
        }
        $this->replaceCredentials($merged,array_key_exists('KIMAI_WRITE_ENABLED',$old));
    }

    private function replaceCredentials(array $credentials,bool $durable=false): void
    {
        $path=$this->path('secrets.enc');
        $encrypted=Crypt::encryptString(json_encode($credentials,JSON_THROW_ON_ERROR));
        $tmp=$path.'.'.bin2hex(random_bytes(6)).'.tmp';
        $file=fopen($tmp,'x');
        if (!$file)throw new RuntimeException('Cannot create private credential file');
        chmod($tmp,0600);
        try {
            try {
                if (fwrite($file,$encrypted)!==strlen($encrypted)||!fflush($file)||!fsync($file)) {
                    throw new RuntimeException('Cannot write complete credentials');
                }
            } finally {fclose($file);}
            if (!rename($tmp,$path))throw new RuntimeException('Cannot update credentials');
            if ($durable&&DIRECTORY_SEPARATOR==='/')$this->syncCredentialDirectory();
        } finally {
            if (is_file($tmp))@unlink($tmp);
        }
    }

    private function syncCredentialDirectory(): void
    {
        $this->durability->directory($this->root);
    }

    /** Discard only the named secrets, using the same atomic encrypted store. */
    private function forgetCredentials(array $keys): void
    {
        $this->withPublicationLock(fn()=>$this->forgetStoredCredentials($keys));
    }

    private function forgetStoredCredentials(array $keys): void
    {
        $old=$this->storedCredentials();
        $credentials=$this->retireWriterFlag($old);
        foreach ($keys as $key)unset($credentials[$key]);
        $this->replaceCredentials($credentials,array_key_exists('KIMAI_WRITE_ENABLED',$old));
    }

    /** Local disconnect; remote GitHub token revocation is managed on GitHub. */
    public function disconnectGitHub(): void
    {
        $this->forgetCredentials(['GITHUB_TOKEN']);
    }

    /** Discard only this device's Nextcloud app password, preserving all other integrations. */
    public function disconnectNextcloud(): void
    {
        $this->forgetCredentials([
            'NEXTCLOUD_URL','NEXTCLOUD_USERNAME','NEXTCLOUD_LOGIN_NAME','NEXTCLOUD_APP_PASSWORD'
        ]);
        $this->write('nextcloud-login.json',[]);
        $this->write('settings-sync-state.json',['enabled'=>false,'state'=>'disabled']);
        $this->write('settings-sync-key.json',[]);
    }

    public function setSources(array $sources): void
    {
        $this->withPublicationLock(fn()=>$this->mergeSources($sources));
    }

    public function sources(): array
    {
        $saved=$this->read('sources.json');
        // Existing authenticated Telegram profiles remain discoverable after
        // the UI introduces its separate, non-collecting setup preference.
        return array_replace([
            'activitywatch'=>true,'github'=>false,'nextcloud_talk'=>false,
            'nextcloud_calendar'=>false,'nextcloud_activity'=>false,
            'nextcloud_mail'=>false,'telegram'=>false,
            'telegram_setup'=>(bool)($saved['telegram']??false),
            'chatgpt_browser'=>true,'claude_browser'=>true,'gemini_browser'=>true,
            // Local AI assistant logs are read only after an explicit opt-in.
            'claude_code'=>false,'gemini_cli'=>false,
            // Titles of AI desktop apps, matched only against approved names.
            'ai_desktop'=>false,
        ],$saved);
    }

    private function mergeSources(array $sources): void
    {
        $this->withTelegramStateLock(function () use ($sources) {
            $initial=$this->sources();
            if (array_diff(array_keys($sources),array_keys($initial))!==[])throw new RuntimeException('Unknown source');
            foreach ($sources as $enabled)if (!is_bool($enabled))throw new RuntimeException('Source opt-in must be boolean');
            $merged=array_replace($initial,$sources);
            if (!$merged['activitywatch'])throw new RuntimeException('ActivityWatch is required for automatic classification');
            // Hiding Telegram setup is also an explicit opt-out of collection.
            if (!$merged['telegram_setup'])$merged['telegram']=false;
            $this->write('sources.json',$merged);
        });
    }

    public function ledgerFile(): string {return $this->path('ledger.sqlite3');}
    public function reviewQueueFile(): string {return $this->path('review_queue.sqlite3');}
    public function status(): array {return $this->read('status.json',['result'=>'never_ran']);}
    public function report(): array {return $this->read('review.json',['days'=>[]]);}
}
