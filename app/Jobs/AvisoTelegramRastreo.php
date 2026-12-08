<?php

namespace App\Jobs;

use App\Support\TelegramCitas;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Http;

/**
 * Manda el aviso de un envío a los Telegram que lo siguen. Lleva la marca (no el token): el token se busca al enviar,
 * así no queda guardado en la cola.
 */
class AvisoTelegramRastreo implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    /** @param  list<array{chat: string, marca: ?int}>  $chats */
    public function __construct(public array $chats, public string $texto) {}

    public function handle(): void
    {
        foreach ($this->chats as $c) {
            $token = TelegramCitas::tokenDeMarca($c['marca']) ?: TelegramCitas::token();
            if (! $token) {
                return;
            }
            try {
                Http::timeout(8)->asForm()->post('https://api.telegram.org/bot'.$token.'/sendMessage',
                    ['chat_id' => $c['chat'], 'text' => mb_substr($this->texto, 0, 4000), 'disable_web_page_preview' => 'true']);
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }
}
