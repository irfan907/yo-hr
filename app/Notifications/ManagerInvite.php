<?php

namespace App\Notifications;

use App\Models\BusinessSetting;
use App\Models\User;
use App\Modules\Business\ManagerService;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class ManagerInvite extends Notification
{
    public function __construct(private string $inviteLink) {}

    /**
     * @return list<string>
     */
    public function via(): array
    {
        return ['mail'];
    }

    public function toMail(User $manager): MailMessage
    {
        $brandName = BusinessSetting::current()->brand_name;

        return (new MailMessage)
            ->subject("Manage {$brandName}")
            ->greeting("Hello {$manager->name}")
            ->line("{$brandName} has invited you to manage its rota and attendance. Choose a password to start.")
            ->action('Choose a password', $this->inviteLink)
            ->line('The invite works once and expires in '.ManagerService::INVITE_DAYS.' days.')
            ->salutation($brandName);
    }
}
