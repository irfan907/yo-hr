<?php

namespace App\Notifications;

use App\Models\Staff;
use App\Modules\Business\TestTools;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Sends to every phone the person is signed in on, through Expo's push service.
 */
class PushChannel
{
    private const URL = 'https://exp.host/--/api/v2/push/send';

    public function send(Staff $staff, StaffAlert $alert): void
    {
        if (TestTools::isEnabled()) {
            Log::info("Notification for {$staff->name}: {$alert->title}. {$alert->body}");
        }

        $pushTokens = $staff->tokens()->whereNotNull('push_token')->pluck('push_token');

        if ($pushTokens->isEmpty()) {
            return;
        }

        $results = Http::acceptJson()->timeout(10)->post(self::URL, $pushTokens->map(fn (string $pushToken) => [
            'to' => $pushToken,
            'title' => $alert->title,
            'body' => $alert->body,
            'sound' => 'default',
            'data' => ['screen' => $alert->screen],
        ])->all())->throw()->json('data', []);

        // The answers are in the same order. The app was removed from phones that are no longer registered.
        foreach ($pushTokens as $position => $pushToken) {
            if (data_get($results, "{$position}.details.error") === 'DeviceNotRegistered') {
                $staff->tokens()->where('push_token', $pushToken)->update(['push_token' => null]);
            }
        }
    }
}
