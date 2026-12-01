<?php

namespace Tests\Feature;

use Tests\TestCase;

class AutomaticKimaiUiTest extends TestCase
{
    public function test_dashboard_opens_without_private_credentials(): void
    {
        $response=$this->get('http://localhost/');
        $response->assertOk();
        $response->assertSee('Automatic Kimai');
        $response->assertDontSee('sincronizador Python');
        $response->assertDontSee('sk-test-token');
    }

    public function test_navigation_uses_separate_screens_without_other_forms(): void
    {
        // Enable connectors only in an isolated test directory.
        $path=sys_get_temp_dir().'/kimai-ui-nav-'.bin2hex(random_bytes(6));
        $store=new \App\AutomaticKimai\LocalStore($path);
        $this->app->instance(\App\AutomaticKimai\LocalStore::class,$store);
        $store->setSources([
            'github'=>true,'nextcloud_calendar'=>true,'telegram_setup'=>true
        ]);
        $expectations=[
            'overview'=>['Resumo do trabalho','name="nextcloud_url"'],
            'review'=>['Observações acompanhadas automaticamente','name="label"'],
            'calendar'=>['Calendário semanal','name="telegram_labels"'],
            'manual'=>['Informar horas manualmente','name="kimai_url"'],
            'kimai'=>['Buscar meus projetos','id="tg-api-id"'],
            'sources'=>['Escolha quais dados serão usados','id="kimai-token"'],
            'integrations'=>['Contas habilitadas nas fontes de dados','name="github_token"'],
            'nextcloud'=>['Conectar pelo navegador','id="tg-api-id"'],
            'telegram'=>['Conectar pelo QR Code','id="kimai-token"'],
            'github'=>['Chave pessoal de acesso GitHub','id="tg-api-id"'],
        ];
        foreach ($expectations as $view=>[$visible,$absent]) {
            $response=$this->get('http://localhost/?view='.$view)->assertOk();
            $response->assertSee($visible)->assertDontSee($absent,false);
            $html=$response->getContent();
            self::assertSame(1,substr_count($html,'aria-current="page"'),$view);
        }
        // A previously published attendance bookmark redirects to the single manual form.
        $this->get('http://localhost/?view=attendance')
            ->assertRedirect(route('kimai.home',['view'=>'manual']));
        $manual=$this->get('http://localhost/?view=manual')->assertOk();
        $manual->assertSee('Informar pausa (opcional)')
            ->assertSee('name="pause_start"',false)
            ->assertSee('name="pause_end"',false)
            ->assertDontSee('Trabalho presencial');
        // Existing saved bookmarks remain functional.
        $this->get('http://localhost/?view=settings')->assertOk()->assertSee('Buscar meus projetos');
        $this->get('http://localhost/?view=about')->assertOk()
            ->assertSee('Resumo do trabalho')->assertDontSee('Migração e segurança');
        foreach (glob($path.'/*')?:[] as $file)if(is_file($file))@unlink($file);
        @rmdir($path);
    }

    public function test_dashboard_formats_status_and_timestamp_for_people(): void
    {
        $root=sys_get_temp_dir().'/kimai-ui-status-'.bin2hex(random_bytes(6));
        $store=new \App\AutomaticKimai\LocalStore($root);
        $this->app->instance(\App\AutomaticKimai\LocalStore::class,$store);
        try {
            $store->write('status.json',[
                'result'=>'success','at_local'=>'2026-11-15T00:08:45.324543-03:00',
            ]);
            $this->get('http://localhost/?view=overview')->assertOk()
                ->assertSee('Atualizado')
                ->assertSee('15/11/2026 às 00:08')
                ->assertDontSee('Atualizado@elseVerificar');
        } finally {
            foreach(glob($root.'/*')?:[] as $file)if(is_file($file))@unlink($file);
            @rmdir($root);
        }
    }

    public function test_unknown_page_falls_back_to_overview(): void
    {
        $this->get('http://localhost/?view=invalid')->assertOk()->assertSee('Resumo do trabalho');
    }

    public function test_desktop_update_controls_are_hidden_from_regular_browsers(): void
    {
        $response=$this->get('http://localhost/')->assertOk();
        $response->assertSee('id="updates-trigger"', false)
            ->assertSee('id="updates-panel"', false)
            ->assertSee('id="updates-download"', false)
            ->assertSee('id="updates-restart"', false)
            ->assertSee('id="updates-manual"', false)
            ->assertSee('window.AutomaticKimaiUpdates', false);
        $html=$response->getContent();
        self::assertMatchesRegularExpression('/id="updates-trigger"[^>]*hidden/', $html);
        self::assertMatchesRegularExpression('/id="updates-panel"[^>]*hidden/', $html);
    }

    public function test_public_network_host_is_blocked(): void
    {
        $this->get('http://evil.example/')->assertForbidden();
    }

    public function test_sources_display_activitywatch_health_and_official_setup_links(): void
    {
        $this->get('http://localhost/?view=sources')->assertOk()
            ->assertSee('id="aw-health"',false)
            ->assertSee('Verificando os coletores')
            ->assertSee('https://activitywatch.net/downloads/',false)
            ->assertSee('activitywatch/status',false);
    }

    public function test_analysis_lock_serializes_desktop_and_external_cycles(): void
    {
        $store=$this->app->make(\App\AutomaticKimai\LocalStore::class);
        \App\AutomaticKimai\MonitoringJobLock::run($store,'analysis',function () use ($store) {
            $other=new \App\AutomaticKimai\LocalStore($store->root());
            try {
                (new \App\AutomaticKimai\SyncEngine($other))->run();
                self::fail('Concurrent analysis accepted');
            } catch (\RuntimeException $e) {
                self::assertStringContainsString('already running',$e->getMessage());
            }
        });
        // Independent jobs can proceed even if an analysis is running.
        \App\AutomaticKimai\MonitoringJobLock::run($store,'analysis',function () use ($store) {
            self::assertSame('ok',\App\AutomaticKimai\MonitoringJobLock::run(
                $store,'telegram',static fn()=>'ok'));
        });
    }

    public function test_background_monitor_does_not_run_without_configured_profile(): void
    {
        self::assertSame(0,\Illuminate\Support\Facades\Artisan::call(
            'automatic-kimai:desktop-monitor',['action'=>'analyze']));
        self::assertSame(0,\Illuminate\Support\Facades\Artisan::call(
            'automatic-kimai:desktop-monitor',['action'=>'telegram']));
        self::assertSame(1,\Illuminate\Support\Facades\Artisan::call(
            'automatic-kimai:desktop-monitor',['action'=>'invalid']));
    }

    public function test_desktop_status_exposes_failed_telegram_recovery_and_preflight_blocks_rollback(): void
    {
        $store=$this->app->make(\App\AutomaticKimai\LocalStore::class);
        $other=new \App\AutomaticKimai\LocalStore($store->root());
        // The separate store instance owns the state lock, so the monitor
        // cannot claim recovery succeeded, even with Telegram disabled.
        $other->withTelegramStateLock(function () {
            self::assertSame(0,\Illuminate\Support\Facades\Artisan::call(
                'automatic-kimai:desktop-monitor',['action'=>'status']));
            $status=json_decode(\Illuminate\Support\Facades\Artisan::output(),true,512,JSON_THROW_ON_ERROR);
            self::assertFalse($status['telegram']);
            self::assertSame('failed',$status['telegramRecovery']);
            self::assertSame(1,\Illuminate\Support\Facades\Artisan::call(
                'automatic-kimai:desktop-monitor',['action'=>'recover-telegram']));
            self::assertStringNotContainsString('TELEGRAM_RECOVERY_OK',\Illuminate\Support\Facades\Artisan::output());
        });
        self::assertSame(0,\Illuminate\Support\Facades\Artisan::call(
            'automatic-kimai:desktop-monitor',['action'=>'recover-telegram']));
        self::assertStringContainsString('TELEGRAM_RECOVERY_OK',\Illuminate\Support\Facades\Artisan::output());
        self::assertSame(0,\Illuminate\Support\Facades\Artisan::call(
            'automatic-kimai:desktop-monitor',['action'=>'status']));
        $status=json_decode(\Illuminate\Support\Facades\Artisan::output(),true,512,JSON_THROW_ON_ERROR);
        self::assertSame('ok',$status['telegramRecovery']);
    }

    public function test_automatic_publication_is_not_exposed_as_http_action(): void
    {
        $this->post('http://localhost/publish')->assertNotFound();
    }
}
