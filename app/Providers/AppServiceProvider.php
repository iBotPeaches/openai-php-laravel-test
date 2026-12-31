<?php

namespace App\Providers;

use GuzzleHttp\Client as GuzzleClient;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use OpenAI;
use OpenAI\Client;
use OpenAI\Contracts\ClientContract;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(ClientContract::class, static function (Application $app): Client {
            return OpenAI::factory()
                ->withApiKey(config('openai.api_key'))
                ->withOrganization(config('openai.organization'))
                ->withHttpClient(new \Swis\Laravel\Bridge\PsrHttpClient\Client)
                // The bridge buffers whole responses, so streamed requests go through Guzzle directly.
                ->withStreamHandler(static fn (RequestInterface $request): ResponseInterface => (new GuzzleClient)->send($request, ['stream' => true]))
                // Laravel's dispatcher is not PSR-14, so the client gets its dispatch method as a callable.
                ->withEventDispatcher($app->make('events')->dispatch(...))
                ->make();
        });

        $this->app->alias(ClientContract::class, 'openai');
        $this->app->alias(ClientContract::class, Client::class);
    }

    public function boot(): void
    {
        //
    }
}
