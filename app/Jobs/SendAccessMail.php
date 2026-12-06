<?php

namespace App\Jobs;

use App\Mail\AccessMessage;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Throwable;

class SendAccessMail implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 30;

    public function __construct(public string $recipient, public string $title, public string $body) {}

    public function backoff(): array
    {
        return [10, 30, 60];
    }

    public function handle(): void
    {
        try {
            Mail::to($this->recipient)->send(new AccessMessage($this->title, $this->body));
        } catch (Throwable) {
            throw new RuntimeException('Access email delivery failed. Check mail service configuration.');
        }
    }
}
