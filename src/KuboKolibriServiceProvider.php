<?php

namespace KuboKolibri;

use Illuminate\Auth\Events\Logout;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use KuboKolibri\Client\KolibriClient;
use KuboKolibri\Console\BackfillCurriculumMapTitles;
use KuboKolibri\Console\CheckContentCommand;
use KuboKolibri\Console\CheckSessionCommand;
use KuboKolibri\Console\GenerateChannelCommand;
use KuboKolibri\Console\InstallCurriculumCommand;
use KuboKolibri\Console\ProvisionCommand;
use KuboKolibri\Console\ReconcileCommand;
use KuboKolibri\Console\RemoveCurriculumMapsByKeyword;
use KuboKolibri\Console\SyncProgressCommand;
use KuboKolibri\Services\ChannelGenerator;
use KuboKolibri\Services\ExerciseRunService;
use KuboKolibri\Services\KolibriProvisioner;
use KuboKolibri\Services\KolibriSessionBridge;
use KuboKolibri\Services\PerseusGenerator;
use KuboKolibri\Services\SkillGraph;

class KuboKolibriServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/Config/kubo-kolibri.php', 'kubo-kolibri');

        $this->app->singleton(KolibriClient::class, function ($app) {
            $config = $app['config']['kubo-kolibri'];
            return new KolibriClient(
                $config['kolibri_url'],
                $config['kolibri_username'],
                $config['kolibri_password'],
            );
        });

        $this->app->singleton(KolibriProvisioner::class, function ($app) {
            return new KolibriProvisioner(
                $app->make(KolibriClient::class),
                $app['config']['kubo-kolibri.learner_password_secret'],
            );
        });

        $this->app->singleton(KolibriSessionBridge::class, function ($app) {
            return new KolibriSessionBridge(
                $app->make(KolibriClient::class),
                $app->make(KolibriProvisioner::class),
            );
        });

        $this->app->singleton(ExerciseRunService::class, function ($app) {
            return new ExerciseRunService(
                $app->make(KolibriClient::class),
                $app->make(SkillGraph::class),
            );
        });

        $this->app->singleton(ChannelGenerator::class, function ($app) {
            return new ChannelGenerator(
                new PerseusGenerator(),
                $app['config']['kubo-kolibri.kolibri_content_path'],
            );
        });
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__ . '/../routes/web.php');
        $this->loadMigrationsFrom(__DIR__ . '/../database/migrations');
        $this->loadViewsFrom(__DIR__ . '/../resources/views', 'kubo-kolibri');

        // Signing out of KUBO also takes the Kolibri session off the computer, so
        // the next person to sign in does not continue as this pupil.
        Event::listen(Logout::class, function () {
            foreach (KolibriSessionBridge::COOKIES as $name) {
                Cookie::queue(Cookie::forget($name, KolibriSessionBridge::COOKIE_PATH));
            }
        });

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__ . '/Config/kubo-kolibri.php' => config_path('kubo-kolibri.php'),
            ], 'kubo-kolibri-config');

            $this->commands([
                SyncProgressCommand::class,
                GenerateChannelCommand::class,
                ReconcileCommand::class,
                ProvisionCommand::class,
                CheckContentCommand::class,
                CheckSessionCommand::class,
                InstallCurriculumCommand::class,
                BackfillCurriculumMapTitles::class,
                RemoveCurriculumMapsByKeyword::class,
            ]);
        }
    }
}
