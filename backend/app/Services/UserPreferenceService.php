<?php

namespace App\Services;

use App\Models\User;

class UserPreferenceService
{
    public function rebuild(User $user): void
    {
        $user->getConnection()->transaction(function () use ($user): void {
            $lockedUser = User::query()->whereKey($user->id)->lockForUpdate()->first();

            if (! $lockedUser) {
                return;
            }

            $weights = [];
            $orders = $lockedUser->orders()->where('status', 'completed')
                ->with('items.menuItem')->lazyById(100);

            foreach ($orders as $order) {
                foreach ($order->items as $item) {
                    $menuItem = $item->menuItem;

                    if (! $menuItem) {
                        continue;
                    }

                    $quantity = max(0, $item->quantity);
                    $this->addWeight($weights, 'cuisine', $menuItem->cuisine_type, $quantity);
                    $this->addWeight($weights, 'spice_level', $menuItem->spice_level, $quantity * 0.5);

                    foreach (['is_vegetarian', 'is_vegan', 'is_gluten_free'] as $diet) {
                        if ($menuItem->{$diet}) {
                            $this->addWeight($weights, 'dietary', $diet, $quantity * 0.5);
                        }
                    }
                }
            }

            $largestWeight = max([1, ...array_column($weights, 'weight')]);
            $scale = min(1, 9.99 / $largestWeight);

            $lockedUser->preferences()->whereIn('preference_type', ['cuisine', 'spice_level', 'dietary'])->delete();

            foreach ($weights as $preference) {
                $preference['weight'] = round($preference['weight'] * $scale, 2);
                $lockedUser->preferences()->create($preference);
            }
        });
    }

    /**
     * @param  array<string, array{preference_type: string, preference_value: string, weight: float}>  $weights
     */
    private function addWeight(array &$weights, string $type, ?string $value, float $weight): void
    {
        if ($value === null || $value === '' || $weight <= 0) {
            return;
        }

        $key = $type.':'.$value;
        $weights[$key] ??= ['preference_type' => $type, 'preference_value' => $value, 'weight' => 0.0];
        $weights[$key]['weight'] += $weight;
    }
}
