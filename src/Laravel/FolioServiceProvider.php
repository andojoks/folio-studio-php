<?php

declare(strict_types=1);

namespace Folio\Laravel;

use Folio\Folio;
use Folio\Laravel\View\Components\Page as PageComponent;
use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Support\ServiceProvider;

class FolioServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../../config/folio.php', 'folio');
        $this->app->singleton(FolioFactory::class, fn ($app) => new FolioFactory($app['config']->get('folio', [])));
        $this->app->alias(FolioFactory::class, 'folio');
    }

    public function boot(): void
    {
        $this->publishes(
            [__DIR__ . '/../../config/folio.php' => $this->app->configPath('folio.php')],
            'folio-config'
        );

        // <x-folio-page size="A4" orientation="landscape">...</x-folio-page>
        $this->app['blade.compiler']->component(PageComponent::class, 'folio-page');

        // response()->folio($doc, 'invoice.pdf') / Response::folio($doc, 'invoice.pdf')
        $responses = $this->app[ResponseFactory::class];
        $responses->macro(
            'folio',
            static fn (Folio $doc, string $filename = 'document.pdf', array $o = []): mixed => $responses->make(
                $doc->toPDF($o),
                200,
                [
                    'Content-Type' => 'application/pdf',
                    'Content-Disposition' => 'attachment; filename="' . str_replace(['"', "\r", "\n"], '', $filename) . '"',
                ]
            )
        );

        // Folio::fromBlade('invoice.show', $data) / $factory->fromBlade(...)
        $this->app['view']; // fail fast when illuminate/view is missing
        Folio::setBladeRenderer(
            fn (string $view, array $data): string => $this->app['view']->make($view, $data)->render()
        );
    }
}
