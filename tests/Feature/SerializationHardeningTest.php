<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Session\EncryptedStore;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ViewErrorBag;
use Tests\TestCase;

final class SerializationHardeningTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir=sys_get_temp_dir().'/automatic-kimai-serialization-'.bin2hex(random_bytes(12));
        File::makeDirectory($this->dir,0700);
        // The array drivers used by the suite keep live values in memory. The
        // file drivers really write and read them, as the desktop app does.
        config()->set('session.driver','file');
        config()->set('session.files',$this->dir);
        config()->set('session.encrypt',true);
        config()->set('cache.stores.file.path',$this->dir);
        config()->set('cache.stores.file.lock_path',$this->dir);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    public function test_messages_errors_and_old_input_survive_an_encrypted_json_session(): void
    {
        Route::middleware('web')->get('/serialization-probe',fn () => redirect('/')
            ->with('ok','Regra salva: ação concluída')
            ->withErrors(['clients'=>'Projeto inválido'])
            ->withInput(['name'=>'Clínica São José']));
        $this->get('/serialization-probe')->assertRedirect('/');

        $id=session()->getId();
        self::assertJson(decrypt(File::get($this->dir.'/'.$id)));
        $session=$this->reopen($id);

        self::assertInstanceOf(EncryptedStore::class,$session);
        self::assertSame('Regra salva: ação concluída',$session->get('ok'));
        self::assertInstanceOf(ViewErrorBag::class,$session->get('errors'));
        self::assertSame('Projeto inválido',$session->get('errors')->first('clients'));
        self::assertSame('Clínica São José',$session->getOldInput('name'));
    }

    public function test_session_from_a_previous_version_starts_over_without_error(): void
    {
        $id=str_repeat('a',40);
        config()->set('session.serialization','php');
        $old=$this->newStore($id);
        $old->put('ok','gravado pela versão anterior');
        $old->save();

        config()->set('session.serialization','json');
        $session=$this->reopen($id);

        self::assertNull($session->get('ok'));
        self::assertNotEmpty($session->token());
    }

    public function test_cache_keeps_plain_values_and_never_restores_objects(): void
    {
        $cache=Cache::store('file');
        $cache->put('plain',['attempts'=>3],60);
        $cache->put('object',new \ArrayObject(['a']),60);

        self::assertSame(['attempts'=>3],$cache->get('plain'));
        self::assertNotInstanceOf(\ArrayObject::class,$cache->get('object'));
    }

    private function reopen(string $id): Store
    {
        $session=$this->newStore($id);
        $session->start();
        return $session;
    }

    private function newStore(string $id): Store
    {
        $this->app['session']->forgetDrivers();
        $session=$this->app['session']->driver();
        $session->setId($id);
        return $session;
    }
}
