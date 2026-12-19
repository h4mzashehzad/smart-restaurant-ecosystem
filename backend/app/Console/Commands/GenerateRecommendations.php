<?php

namespace App\Console\Commands;

use App\Models\MenuItem;
use App\Models\User;
use App\Services\UserPreferenceService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Throwable;

class GenerateRecommendations extends Command
{
    protected $signature = 'ml:generate-recommendations {user_id? : Optional user ID to generate recommendations for}';

    protected $description = 'Rebuild order-history preferences and generate AI menu recommendations for users';

    public function handle(UserPreferenceService $preferences): int
    {
        $userId = $this->argument('user_id');

        if ($userId !== null && (! ctype_digit((string) $userId) || (int) $userId < 1)) {
            $this->error('The user ID must be a positive integer.');

            return self::FAILURE;
        }

        $users = User::query()->when($userId !== null, fn ($query) => $query->whereKey($userId));
        $userCount = $users->count();

        if ($userCount === 0) {
            $this->warn($userId !== null ? "User {$userId} was not found." : 'No users found.');

            return $userId !== null ? self::FAILURE : self::SUCCESS;
        }

        $mlServiceUrl = rtrim((string) config('services.ml.url'), '/').'/api/ml/recommendations/generate';
        $this->info("Starting recommendation generation for {$userCount} users...");
        $succeeded = 0;
        $failed = 0;

        foreach ($users->lazyById(100) as $user) {
            try {
                $preferences->rebuild($user);

                $response = Http::acceptJson()->connectTimeout(5)->timeout(60)->post($mlServiceUrl, [
                    'user_id' => $user->id,
                    'max_recommendations' => 10,
                ])->throw();

                $data = $response->json();
                $validated = Validator::make(is_array($data) ? $data : [], [
                    'success' => ['required', 'accepted'],
                    'recommendations' => ['present', 'array'],
                    'recommendations.*' => ['required', 'array'],
                    'recommendations.*.menu_item_id' => ['required', 'integer', 'distinct', Rule::exists(MenuItem::class, 'id')->where('is_available', true)],
                    'recommendations.*.score' => ['required', 'numeric', 'between:0,1'],
                    'recommendations.*.reason' => ['nullable', 'string', 'max:255'],
                ])->validate();

                $user->getConnection()->transaction(function () use ($user, $validated): void {
                    User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
                    $user->aiRecommendations()->whereNull('session_id')->delete();

                    foreach ($validated['recommendations'] as $recommendation) {
                        $user->aiRecommendations()->create([
                            'menu_item_id' => $recommendation['menu_item_id'],
                            'recommendation_score' => $recommendation['score'],
                            'recommendation_reason' => $recommendation['reason'] ?? '',
                        ]);
                    }
                });

                $succeeded++;
                $this->info('Generated '.count($validated['recommendations'])." recommendations for user {$user->id}.");
            } catch (Throwable $e) {
                $failed++;
                Log::error("Failed to generate recommendations for user {$user->id}: ".$e->getMessage());
                $this->error("Failed for user {$user->id}: ".$e->getMessage());
            }
        }

        $this->info("Recommendation generation completed: {$succeeded} succeeded, {$failed} failed.");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
