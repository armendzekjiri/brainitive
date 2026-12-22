<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\GithubStars;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/** The "Enjoying Brainitive? Star us on GitHub" card: once, after a week of use, until closed. */
class StarPromptTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function shown(User $user): bool
    {
        $shown = null;
        $this->actingAs($user)->get(route('workspaces.index'))->assertOk()
            ->assertInertia(function (AssertableInertia $page) use (&$shown) {
                $shown = $page->toArray()['props']['starPrompt'];
            });

        return $shown;
    }

    public function test_a_new_account_is_not_asked_and_one_that_is_a_week_old_is(): void
    {
        $this->assertFalse($this->shown(User::factory()->create()));
        $this->assertFalse($this->shown(User::factory()->create(['created_at' => now()->subDays(GithubStars::PROMPT_AFTER_DAYS - 1)])));
        $this->assertTrue($this->shown(User::factory()->create(['created_at' => now()->subDays(GithubStars::PROMPT_AFTER_DAYS)])));
    }

    public function test_closing_it_hides_it_for_good_and_only_for_that_person(): void
    {
        $user = User::factory()->create(['created_at' => now()->subMonth()]);
        $other = User::factory()->create(['created_at' => now()->subMonth()]);

        $this->actingAs($user)->postJson(route('onboarding.star-prompt-dismissed'))->assertOk()->assertJson(['ok' => true]);

        $this->assertFalse($this->shown($user->fresh()));
        $this->assertTrue($this->shown($other));
        $this->assertTrue($user->fresh()->onboarding_state[GithubStars::PROMPT_DISMISSED_KEY]);
    }

    public function test_guests_cannot_dismiss_and_no_repository_means_no_card(): void
    {
        $this->postJson(route('onboarding.star-prompt-dismissed'))->assertUnauthorized();

        config(['services.github.repository' => '']);
        $this->assertFalse($this->shown(User::factory()->create(['created_at' => now()->subMonth()])));
    }
}
