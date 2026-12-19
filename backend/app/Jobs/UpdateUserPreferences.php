<?php

namespace App\Jobs;

use App\Models\Order;
use App\Services\UserPreferenceService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class UpdateUserPreferences implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(protected Order $order) {}

    /**
     * Execute the job.
     */
    public function handle(UserPreferenceService $preferences): void
    {
        $user = $this->order->user;

        if ($user) {
            $preferences->rebuild($user);
        }
    }
}
