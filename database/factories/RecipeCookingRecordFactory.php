<?php

namespace Database\Factories;

use App\Models\Recipe;
use App\Models\RecipeCookingRecord;
use App\Models\RecipeRevision;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<RecipeCookingRecord> */
class RecipeCookingRecordFactory extends Factory
{
    public function definition(): array
    {
        $user = User::factory();
        $recipe = Recipe::factory();
        $revision = RecipeRevision::factory();

        return [
            'user_id' => $user,
            'recipe_id' => fn (array $attributes): int => Recipe::findOrFail($attributes['recipe_id'] ?? $recipe->create()->id)->id,
            'recipe_revision_id' => fn (array $attributes): int => RecipeRevision::factory()->create(['recipe_id' => $attributes['recipe_id']])->id,
            'cooking_session_id' => null,
            'cooked_at' => $this->faker->dateTimeBetween('-30 days', 'now'),
            'personal_result_rating' => $this->faker->numberBetween(1, 5),
            'private_note' => $this->faker->optional()->sentence(),
            'servings_prepared' => $this->faker->optional()->randomFloat(2, 1, 10),
        ];
    }
}
