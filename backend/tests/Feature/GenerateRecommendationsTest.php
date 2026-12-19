<?php

use App\Jobs\UpdateUserPreferences;
use App\Models\AiRecommendation;
use App\Models\Category;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\Restaurant;
use App\Models\User;
use App\Models\UserPreference;
use App\Services\UserPreferenceService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

function recommendationFixture(int $quantity = 3, string $status = 'completed'): array
{
    $user = User::factory()->create();
    $restaurant = Restaurant::create(['name' => 'Recommendation Cafe', 'slug' => 'rec-'.uniqid(), 'is_active' => true]);
    $category = Category::create(['restaurant_id' => $restaurant->id, 'name' => 'Mains', 'slug' => 'mains']);
    $item = MenuItem::create([
        'restaurant_id' => $restaurant->id, 'category_id' => $category->id,
        'name' => 'Vegetable Curry', 'slug' => 'vegetable-curry', 'base_price' => 500,
        'cuisine_type' => 'Pakistani', 'spice_level' => 'hot',
        'is_vegetarian' => true, 'is_vegan' => true, 'is_gluten_free' => true,
        'is_available' => true,
    ]);
    $order = Order::create([
        'restaurant_id' => $restaurant->id, 'user_id' => $user->id,
        'order_number' => 'REC-'.uniqid(), 'order_type' => 'takeaway',
        'subtotal' => 500 * $quantity, 'total_amount' => 500 * $quantity, 'status' => $status,
    ]);
    $order->items()->create([
        'menu_item_id' => $item->id, 'quantity' => $quantity,
        'unit_price' => 500, 'total_price' => 500 * $quantity,
    ]);

    return compact('user', 'restaurant', 'category', 'item', 'order');
}

function recommendationResponse(MenuItem $item): array
{
    return ['success' => true, 'recommendations' => [
        ['menu_item_id' => $item->id, 'score' => 0.95, 'reason' => 'Matches your cuisine preferences'],
    ]];
}

test('preferences use completed order quantities and database compatible feature names', function (): void {
    ['user' => $user, 'order' => $order, 'item' => $item] = recommendationFixture();
    $user->preferences()->create(['preference_type' => 'price_range', 'preference_value' => 'budget', 'weight' => 1]);

    foreach (['cancelled', 'pending', 'served'] as $status) {
        $ignored = $order->replicate();
        $ignored->order_number = 'IGN-'.uniqid();
        $ignored->status = $status;
        $ignored->save();
        $ignored->items()->create(['menu_item_id' => $item->id, 'quantity' => 20, 'unit_price' => 500, 'total_price' => 10000]);
    }

    app(UserPreferenceService::class)->rebuild($user);

    $this->assertDatabaseHas('user_preferences', ['user_id' => $user->id, 'preference_type' => 'cuisine', 'preference_value' => 'Pakistani', 'weight' => 3]);
    $this->assertDatabaseHas('user_preferences', ['user_id' => $user->id, 'preference_type' => 'spice_level', 'preference_value' => 'hot', 'weight' => 1.5]);
    foreach (['is_vegetarian', 'is_vegan', 'is_gluten_free'] as $diet) {
        $this->assertDatabaseHas('user_preferences', ['user_id' => $user->id, 'preference_type' => 'dietary', 'preference_value' => $diet, 'weight' => 1.5]);
    }
    expect($user->preferences()->count())->toBe(6);
});

test('rebuilding preferences and retrying the job do not double count history', function (): void {
    ['user' => $user, 'order' => $order] = recommendationFixture();
    $job = new UpdateUserPreferences($order);
    $job->handle(app(UserPreferenceService::class));
    $before = $user->preferences()->get(['preference_type', 'preference_value', 'weight'])->toArray();
    $job->handle(app(UserPreferenceService::class));

    expect($user->preferences()->get(['preference_type', 'preference_value', 'weight'])->toArray())->toBe($before);
});

test('large histories retain relative weights within the decimal column range', function (): void {
    ['user' => $user] = recommendationFixture(100);
    app(UserPreferenceService::class)->rebuild($user);

    expect((float) $user->preferences()->where('preference_type', 'cuisine')->value('weight'))->toBe(9.99)
        ->and((float) $user->preferences()->where('preference_type', 'spice_level')->value('weight'))->toBe(5.0);
});

test('completing an order queues a preference rebuild after commit exactly once', function (): void {
    Queue::fake();
    ['order' => $order] = recommendationFixture(status: 'pending');
    $order->update(['status' => 'preparing']);
    Queue::assertNotPushed(UpdateUserPreferences::class);
    $order->update(['status' => 'completed']);
    $order->update(['completed_at' => now()]);

    Queue::assertPushed(UpdateUserPreferences::class, fn ($job): bool => $job->afterCommit === true);
    Queue::assertPushed(UpdateUserPreferences::class, 1);
});

test('cancelling a formerly completed order removes its learned preferences', function (): void {
    Queue::fake();
    ['user' => $user, 'order' => $order] = recommendationFixture();
    app(UserPreferenceService::class)->rebuild($user);
    $order->update(['status' => 'cancelled']);
    Queue::assertPushed(UpdateUserPreferences::class);
    (new UpdateUserPreferences($order))->handle(app(UserPreferenceService::class));

    expect($user->preferences()->count())->toBe(0);
});

test('guest orders never create personal preferences or queue a rebuild', function (): void {
    Queue::fake();
    ['order' => $order] = recommendationFixture(status: 'pending');
    $order->update(['user_id' => null]);
    $order->update(['status' => 'completed']);
    (new UpdateUserPreferences($order))->handle(app(UserPreferenceService::class));

    Queue::assertNotPushed(UpdateUserPreferences::class);
    expect(UserPreference::query()->count())->toBe(0);
});

test('the command backfills history before calling ML and only refreshes the requested user', function (): void {
    ['user' => $user, 'item' => $item] = recommendationFixture();
    $otherUser = User::factory()->create();
    config(['services.ml.url' => 'http://configured-ml:5005/']);
    Http::preventStrayRequests();
    Http::fake(['http://configured-ml:5005/api/ml/recommendations/generate' => function (Request $request) use ($user, $item) {
        expect($request['user_id'])->toBe($user->id)
            ->and($request['max_recommendations'])->toBe(10)
            ->and((float) $user->preferences()->where('preference_type', 'cuisine')->value('weight'))->toBe(3.0);

        return Http::response(recommendationResponse($item));
    }]);

    $this->artisan('ml:generate-recommendations', ['user_id' => $user->id])->assertSuccessful();
    $this->assertDatabaseHas('ai_recommendations', ['user_id' => $user->id, 'menu_item_id' => $item->id, 'recommendation_score' => 0.95]);
    expect($otherUser->aiRecommendations()->count())->toBe(0);
    Http::assertSentCount(1);
});

test('failed or invalid ML responses preserve existing recommendations and return failure', function (string $failure): void {
    ['user' => $user, 'item' => $item] = recommendationFixture();
    $existing = $user->aiRecommendations()->create(['menu_item_id' => $item->id, 'recommendation_score' => 0.7]);
    $data = recommendationResponse($item);
    $status = 200;
    switch ($failure) {
        case 'http':
            $status = 500;
            break;
        case 'unsuccessful':
            $data['success'] = false;
            break;
        case 'overflow':
            $data['recommendations'][0]['score'] = 99;
            break;
        case 'missing_item':
            $data['recommendations'][] = ['menu_item_id' => 999999, 'score' => 0.8];
            break;
        case 'duplicate':
            $data['recommendations'][] = $data['recommendations'][0];
            break;
        case 'unavailable':
            $item->update(['is_available' => false]);
            break;
        case 'missing_list':
            unset($data['recommendations']);
            break;
    }
    Http::fake(['*' => Http::response($data, $status)]);

    $this->artisan('ml:generate-recommendations', ['user_id' => $user->id])->assertFailed();

    expect($existing->fresh())->not->toBeNull()
        ->and((float) $existing->fresh()->recommendation_score)->toBe(0.7)
        ->and($user->aiRecommendations()->count())->toBe(1);
})->with(['http', 'unsuccessful', 'overflow', 'missing_item', 'duplicate', 'unavailable', 'missing_list']);

test('recommendation replacement rolls back if saving a new row fails', function (): void {
    ['user' => $user, 'item' => $item] = recommendationFixture();
    $existing = $user->aiRecommendations()->create(['menu_item_id' => $item->id, 'recommendation_score' => 0.7]);
    Http::fake(['*' => Http::response(recommendationResponse($item))]);
    AiRecommendation::creating(function (): void {
        throw new RuntimeException('Simulated write failure');
    });

    try {
        $this->artisan('ml:generate-recommendations', ['user_id' => $user->id])->assertFailed();
        expect($existing->fresh())->not->toBeNull();
    } finally {
        AiRecommendation::flushEventListeners();
    }
});

test('a failed user does not prevent subsequent users from being processed', function (): void {
    ['user' => $user, 'item' => $item] = recommendationFixture();
    $otherUser = User::factory()->create();
    Http::fake(fn (Request $request) => $request['user_id'] === $user->id
        ? Http::response(['error' => 'Service unavailable'], 503)
        : Http::response(recommendationResponse($item)));

    $this->artisan('ml:generate-recommendations')->expectsOutput('Recommendation generation completed: 1 succeeded, 1 failed.')->assertFailed();

    expect($otherUser->aiRecommendations()->count())->toBe(1);
});

test('a user with no history can receive popularity recommendations', function (): void {
    ['user' => $user, 'item' => $item] = recommendationFixture(status: 'pending');
    Http::fake(['*' => Http::response(recommendationResponse($item))]);

    $this->artisan('ml:generate-recommendations', ['user_id' => $user->id])->assertSuccessful();

    expect($user->preferences()->count())->toBe(0)
        ->and($user->aiRecommendations()->count())->toBe(1);
});

test('a valid empty result clears stale recommendations', function (): void {
    ['user' => $user, 'item' => $item] = recommendationFixture();
    $user->aiRecommendations()->create(['menu_item_id' => $item->id, 'recommendation_score' => 0.7]);
    Http::fake(['*' => Http::response(['success' => true, 'recommendations' => []])]);

    $this->artisan('ml:generate-recommendations', ['user_id' => $user->id])->assertSuccessful();
    expect($user->aiRecommendations()->count())->toBe(0);
});

test('invalid or missing user IDs fail without contacting ML', function (string $userId): void {
    Http::fake();
    $this->artisan('ml:generate-recommendations', ['user_id' => $userId])->assertFailed();
    Http::assertNothingSent();
})->with(['abc', '0', '999999']);

test('recommendations are scheduled daily without blocking other scheduled tasks', function (): void {
    $this->artisan('schedule:list')->assertSuccessful();
    $event = collect(app(Schedule::class)->events())->first(fn ($event): bool => str_contains($event->command ?? '', 'ml:generate-recommendations'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('30 2 * * *')
        ->and($event->timezone)->toBe('UTC')
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->runInBackground)->toBeTrue();
});
