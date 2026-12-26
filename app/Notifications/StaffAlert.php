<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * A phone notification for one person. It opens a screen of the staff app: "home", "rota", "hours" or "requests".
 */
class StaffAlert extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> seconds to wait before trying again */
    public array $backoff = [10, 60];

    public function __construct(public string $title, public string $body, public string $screen)
    {
        // If the change is undone, nobody should hear about it.
        $this->afterCommit();
    }

    /**
     * @return list<class-string>
     */
    public function via(): array
    {
        return [PushChannel::class];
    }
}
