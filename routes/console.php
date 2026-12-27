<?php

use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

use function Laravel\Prompts\password;
use function Laravel\Prompts\text;

Schedule::command('reminders:send')->everyMinute()->withoutOverlapping(10);
Schedule::command('photos:delete-old')->dailyAt('03:00');
Schedule::command('backup:create')->dailyAt('03:30');

Artisan::command('owner:create', function () {
    if (User::query()->where('is_owner', true)->exists()) {
        $this->error('An owner login already exists.');

        return 1;
    }

    $owner = [
        'name' => text('Your name', required: true),
        'email' => Str::lower(text('Email address', required: true)),
        'password' => password('Password', required: true),
    ];

    $validator = Validator::make($owner, [
        'name' => ['required', 'string', 'max:255'],
        'email' => ['required', 'email', 'max:255', 'unique:users,email'],
        'password' => ['required', Password::default()],
    ]);

    if ($validator->fails()) {
        foreach ($validator->errors()->all() as $message) {
            $this->error($message);
        }

        return 1;
    }

    (new User)->forceFill([...$owner, 'is_owner' => true, 'joined_at' => now()])->save();

    $this->info('Owner login created. Sign in at '.route('login'));

    return 0;
})->purpose('Create the first owner login');
