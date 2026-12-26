<?php

namespace App\Notifications;

use App\Models\BusinessSetting;
use App\Models\Staff;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class StaffInvite extends Notification
{
    public function __construct(private string $inviteLink) {}

    /**
     * @return list<string>
     */
    public function via(): array
    {
        return ['mail'];
    }

    public function toMail(Staff $staff): MailMessage
    {
        $brandName = BusinessSetting::current()->brand_name;

        return (new MailMessage)
            ->subject("Join {$brandName} on the staff app")
            ->greeting("Hello {$staff->name}")
            ->line("{$brandName} has invited you to the staff app, where you can see your shifts and clock in.")
            ->action('Accept the invite', $this->inviteLink)
            ->line('The invite works once and expires in 7 days.')
            ->salutation($brandName);
    }
}
