<?php

use App\Providers\AppServiceProvider;
use App\Providers\TelescopeServiceProvider;
use OpenAI\Laravel\PulseServiceProvider as OpenAIPulseServiceProvider;

return [
    AppServiceProvider::class,
    TelescopeServiceProvider::class,
    // openai-php/laravel is not auto-discovered here, so its Pulse card is registered by hand.
    OpenAIPulseServiceProvider::class,
];
