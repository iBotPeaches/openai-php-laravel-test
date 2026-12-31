<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use OpenAI\Laravel\Facades\OpenAI;

class ChatImageTest extends Command
{
    protected $signature = 'app:chat-image-test';

    protected $description = 'Test chat with image input.';

    public function handle(): int
    {
        $response = OpenAI::chat()->create([
            'model' => 'gpt-4o',
            'messages' => [
                [
                    'role' => 'system',
                    'content' => [
                        [
                            'type' => 'text',
                            'text' => 'You are a helpful assistant.',
                        ],
                    ],
                ],
                [
                    'role' => 'user',
                    'content' => [
                        [
                            'type' => 'text',
                            'text' => "What's in this image?",
                        ],
                        [
                            'type' => 'image_url',
                            'image_url' => [
                                'url' => 'https://api.nga.gov/iiif/a2e6da57-3cd1-4235-b20e-95dcaefed6c8/full/!800,800/0/default.jpg',
                            ],
                        ],
                    ],
                ],
            ],
            'max_tokens' => 2000,
            'temperature' => 0.5,
            'stream' => false,
        ]);

        dd($response);

        return self::SUCCESS;
    }
}
