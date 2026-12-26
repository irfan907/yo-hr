<?php

namespace App\Notifications;

use App\Models\BusinessSetting;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * Laravel's reset email, linking to the staff page instead of the owner's.
 */
class StaffPasswordReset extends ResetPassword
{
    public function toMail($notifiable): MailMessage
    {
        return $this->buildMailMessage(route('staff-password.edit', ['token' => $this->token, 'email' => $notifiable->email]))
            ->salutation(BusinessSetting::current()->brand_name);
    }
}
