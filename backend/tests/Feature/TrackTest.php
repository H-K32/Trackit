<?php

namespace Tests\Feature;

use App\Enums\TrackStatus;
use App\Models\Activity;
use App\Models\DailyLog;
use App\Models\Track;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TrackTest extends TestCase
{
    use RefreshDatabase;

    private function actingAsUser(?string $timezone = 'UTC'): array
    {
        $user  = User::factory()->create(['timezone' => $timezone]);
        $token = $user->createToken('api')->plainTextToken;

        return [$user, $token];
    }

    private function authHeader(string $token): array
    {
        return ['Authorization' => "Bearer $token"];
    }

    /**
     * Valid payload uses tomorrow (UTC) so it always passes the new start_date rule.
     */
    private function validPayload(array $overrides = []): array
    {
        return array_merge([
            'name'          => 'Learn Spanish',
            'description'   => 'Daily practice',
            'start_date'    => Carbon::tomorrow('UTC')->toDateString(),
            'duration_days' => 30,
        ], $overrides);
    }

    // ── unauthenticated ───────────────────────────────────────────────────────

    public function test_unauthenticated_requests_receive_401(): void
    {
        $this->getJson('/api/tracks')->assertStatus(401);
        $this->postJson('/api/tracks', [])->assertStatus(401);
        $this->getJson('/api/tracks/1')->assertStatus(401);
        $this->putJson('/api/tracks/1', [])->assertStatus(401);
        $this->deleteJson('/api/tracks/1')->assertStatus(401);
    }

    // ── store ─────────────────────────────────────────────────────────────────

    public function test_authenticated_user_can_create_a_track(): void
    {
        [$user, $token] = $this->actingAsUser();

        $response = $this->withHeaders($this->authHeader($token))
            ->postJson('/api/tracks', $this->validPayload());

        $response->assertStatus(201)
            ->assertJsonStructure(['id', 'user_id', 'name', 'start_date', 'end_date', 'duration_days', 'status'])
            ->assertJsonFragment(['name' => 'Learn Spanish', 'user_id' => $user->id]);

        $this->assertDatabaseHas('tracks', ['name' => 'Learn Spanish', 'user_id' => $user->id]);
    }

    public function test_store_assigns_track_to_authenticated_user_not_submitted_user_id(): void
    {
        [$user, $token] = $this->actingAsUser();
        $other = User::factory()->create();

        // CHANGED: was '2025-01-01' (past) — now uses tomorrow so the only
        // validation error is the prohibited user_id, not start_date.
        $this->withHeaders($this->authHeader($token))
            ->postJson('/api/tracks', $this->validPayload(['user_id' => $other->id]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['user_id']);
    }

    public function test_store_rejects_submitted_status(): void
    {
        [, $token] = $this->actingAsUser();

        // CHANGED: was '2025-01-01' (past) — now uses tomorrow so the only
        // validation error is the prohibited status, not start_date.
        $this->withHeaders($this->authHeader($token))
            ->postJson('/api/tracks', $this->validPayload(['status' => 'active']))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['status']);
    }

    public function test_validation_rejects_missing_required_fields(): void
    {
        [, $token] = $this->actingAsUser();

        $this->withHeaders($this->authHeader($token))
            ->postJson('/api/tracks', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['name', 'start_date', 'duration_days']);
    }

    public function test_validation_rejects_duration_days_less_than_one(): void
    {
        [, $token] = $this->actingAsUser();

        // CHANGED: was '2025-01-01' (past) — now uses tomorrow so the only
        // validation error is duration_days, not start_date.
        $this->withHeaders($this->authHeader($token))
            ->postJson('/api/tracks', $this->validPayload(['duration_days' => 0]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['duration_days']);
    }

    public function test_validation_rejects_invalid_date(): void
    {
        [, $token] = $this->actingAsUser();

        $this->withHeaders($this->authHeader($token))
            ->postJson('/api/tracks', $this->validPayload(['start_date' => 'not-a-date']))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['start_date']);
    }

    public function test_store_rejects_start_date_in_the_past(): void
    {
        [, $token] = $this->actingAsUser('UTC');

        $this->withHeaders($this->authHeader($token))
            ->postJson('/api/tracks', $this->validPayload([
                'start_date' => Carbon::yesterday('UTC')->toDateString(),
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['start_date']);
    }

    public function test_store_accepts_start_date_of_today_and_stays_upcoming_until_started(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 23, 12, 0, 0, 'UTC'));
        try {
            [$user, $token] = $this->actingAsUser('UTC');
            $today = Carbon::today('UTC')->toDateString();

            $res = $this->withHeaders($this->authHeader($token))
                ->postJson('/api/tracks', $this->validPayload([
                    'start_date'    => $today,
                    'duration_days' => 5,
                ]));

            $res->assertStatus(201)
                ->assertJsonFragment([
                    'start_date'     => $today,
                    'status'         => TrackStatus::Upcoming->value,
                    'awaiting_start' => true,
                ]);

            $trackId = $res->json('id');

            // Can add activities while awaiting start
            $actRes = $this->withHeaders($this->authHeader($token))
                ->postJson("/api/tracks/{$trackId}/activities", [
                    'name'          => 'Daily Walk',
                    'tracking_type' => 'checkbox',
                    'daily_target'  => 1,
                    'is_required'   => true,
                ])
                ->assertStatus(201);

            $activityId = $actRes->json('id');

            // Cannot log before hitting Start Track
            $this->withHeaders($this->authHeader($token))
                ->putJson("/api/tracks/{$trackId}/activities/{$activityId}/logs/{$today}", [
                    'is_completed' => true,
                ])
                ->assertStatus(422)
                ->assertJsonFragment(['code' => 'log_date_out_of_range']);

            // Hit Start Track -> becomes active immediately and allows logging today
            $this->withHeaders($this->authHeader($token))
                ->postJson("/api/tracks/{$trackId}/start")
                ->assertOk()
                ->assertJsonFragment([
                    'start_date'     => $today,
                    'status'         => TrackStatus::Active->value,
                    'awaiting_start' => false,
                ]);

            $this->withHeaders($this->authHeader($token))
                ->putJson("/api/tracks/{$trackId}/activities/{$activityId}/logs/{$today}", [
                    'is_completed' => true,
                ])
                ->assertStatus(201);

            // After start, adding activities is locked just like before
            $this->withHeaders($this->authHeader($token))
                ->postJson("/api/tracks/{$trackId}/activities", [
                    'name'          => 'Extra Activity',
                    'tracking_type' => 'checkbox',
                    'daily_target'  => 1,
                    'is_required'   => true,
                ])
                ->assertStatus(409)
                ->assertJsonFragment(['code' => 'activities_locked']);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_updating_upcoming_track_start_date_between_today_and_future_toggles_awaiting_start(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 23, 12, 0, 0, 'UTC'));
        try {
            [, $token] = $this->actingAsUser('UTC');
            $today     = Carbon::today('UTC')->toDateString();
            $tomorrow  = Carbon::tomorrow('UTC')->toDateString();

            $created = $this->withHeaders($this->authHeader($token))
                ->postJson('/api/tracks', $this->validPayload(['start_date' => $tomorrow]))
                ->assertStatus(201)
                ->assertJsonFragment(['awaiting_start' => false]);

            $trackId = $created->json('id');

            $this->withHeaders($this->authHeader($token))
                ->patchJson("/api/tracks/{$trackId}", ['start_date' => $today])
                ->assertOk()
                ->assertJsonFragment([
                    'status'         => TrackStatus::Upcoming->value,
                    'awaiting_start' => true,
                ]);

            $this->withHeaders($this->authHeader($token))
                ->patchJson("/api/tracks/{$trackId}", ['start_date' => $tomorrow])
                ->assertOk()
                ->assertJsonFragment([
                    'status'         => TrackStatus::Upcoming->value,
                    'awaiting_start' => false,
                ]);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_store_accepts_start_date_of_tomorrow(): void
    {
        [, $token] = $this->actingAsUser('UTC');

        $this->withHeaders($this->authHeader($token))
            ->postJson('/api/tracks', $this->validPayload([
                'start_date' => Carbon::tomorrow('UTC')->toDateString(),
            ]))
            ->assertStatus(201);
    }

    // ── index ─────────────────────────────────────────────────────────────────

    public function test_authenticated_user_can_list_only_their_own_tracks(): void
    {
        [$user, $token] = $this->actingAsUser();
        $other          = User::factory()->create();

        Track::factory()->count(2)->create(['user_id' => $user->id]);
        Track::factory()->count(3)->create(['user_id' => $other->id]);

        $response = $this->withHeaders($this->authHeader($token))
            ->getJson('/api/tracks');

        $response->assertOk()->assertJsonCount(2);
    }

    // ── show ──────────────────────────────────────────────────────────────────

    public function test_authenticated_user_can_view_their_own_track(): void
    {
        [$user, $token] = $this->actingAsUser();
        $track = Track::factory()->create(['user_id' => $user->id]);

        $this->withHeaders($this->authHeader($token))
            ->getJson("/api/tracks/{$track->id}")
            ->assertOk()
            ->assertJsonFragment(['id' => $track->id]);
    }

    public function test_user_cannot_view_another_users_track(): void
    {
        [, $token] = $this->actingAsUser();
        $other     = User::factory()->create();
        $track     = Track::factory()->create(['user_id' => $other->id]);

        $this->withHeaders($this->authHeader($token))
            ->getJson("/api/tracks/{$track->id}")
            ->assertStatus(403);
    }

    // ── update ────────────────────────────────────────────────────────────────

    public function test_authenticated_user_can_update_their_own_track(): void
    {
        [$user, $token] = $this->actingAsUser();
        $track = Track::factory()->upcoming()->create(['user_id' => $user->id]);

        $this->withHeaders($this->authHeader($token))
            ->putJson("/api/tracks/{$track->id}", ['name' => 'Updated Name'])
            ->assertOk()
            ->assertJsonFragment(['name' => 'Updated Name']);
    }

    public function test_user_cannot_update_another_users_track(): void
    {
        [, $token] = $this->actingAsUser();
        $other     = User::factory()->create();
        $track     = Track::factory()->create(['user_id' => $other->id]);

        $this->withHeaders($this->authHeader($token))
            ->putJson("/api/tracks/{$track->id}", ['name' => 'Hacked'])
            ->assertStatus(403);
    }

    public function test_update_rejects_submitted_status(): void
    {
        [$user, $token] = $this->actingAsUser();
        $track = Track::factory()->upcoming()->create(['user_id' => $user->id]);

        $this->withHeaders($this->authHeader($token))
            ->putJson("/api/tracks/{$track->id}", ['status' => 'expired'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['status']);
    }

    public function test_update_rejects_start_date_in_the_past(): void
    {
        [$user, $token] = $this->actingAsUser('UTC');
        $track = Track::factory()->upcoming()->create(['user_id' => $user->id]);

        // A past date that is definitely not the stored start_date.
        $this->withHeaders($this->authHeader($token))
            ->putJson("/api/tracks/{$track->id}", [
                'start_date' => Carbon::today('UTC')->subDays(10)->toDateString(),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['start_date']);
    }

    public function test_update_rejects_start_date_change_on_active_track(): void
    {
        [$user, $token] = $this->actingAsUser('UTC');
        $track = Track::factory()->active()->create(['user_id' => $user->id]);

        $this->withHeaders($this->authHeader($token))
            ->putJson("/api/tracks/{$track->id}", [
                'start_date' => Carbon::tomorrow('UTC')->toDateString(),
            ])
            ->assertStatus(409)
            ->assertJson(['code' => 'track_started']);
    }

    public function test_update_rejects_duration_change_on_active_track(): void
    {
        [$user, $token] = $this->actingAsUser('UTC');
        $track = Track::factory()->active()->create(['user_id' => $user->id]);

        $this->withHeaders($this->authHeader($token))
            ->putJson("/api/tracks/{$track->id}", ['duration_days' => 60])
            ->assertStatus(409)
            ->assertJson(['code' => 'track_started']);
    }

    public function test_update_rejects_start_date_change_on_expired_track(): void
    {
        [$user, $token] = $this->actingAsUser('UTC');
        $track = Track::factory()->expired()->create(['user_id' => $user->id]);

        $this->withHeaders($this->authHeader($token))
            ->putJson("/api/tracks/{$track->id}", [
                'start_date' => Carbon::tomorrow('UTC')->toDateString(),
            ])
            ->assertStatus(409)
            ->assertJson(['code' => 'track_started']);
    }

    public function test_update_allows_name_change_on_active_track(): void
    {
        [$user, $token] = $this->actingAsUser('UTC');
        $track = Track::factory()->active()->create(['user_id' => $user->id]);

        $this->withHeaders($this->authHeader($token))
            ->putJson("/api/tracks/{$track->id}", ['name' => 'New Name'])
            ->assertOk()
            ->assertJsonFragment(['name' => 'New Name']);
    }

    public function test_update_allows_name_change_on_expired_track(): void
    {
        [$user, $token] = $this->actingAsUser('UTC');
        $track = Track::factory()->expired()->create(['user_id' => $user->id]);

        $this->withHeaders($this->authHeader($token))
            ->putJson("/api/tracks/{$track->id}", ['name' => 'Renamed'])
            ->assertOk()
            ->assertJsonFragment(['name' => 'Renamed']);
    }

    public function test_full_put_with_unchanged_schedule_on_active_track_returns_200(): void
    {
        [$user, $token] = $this->actingAsUser('UTC');
        $track = Track::factory()->active()->create(['user_id' => $user->id]);

        // Send all fields including the stored start_date and duration_days unchanged.
        $this->withHeaders($this->authHeader($token))
            ->putJson("/api/tracks/{$track->id}", [
                'name'          => 'New Name',
                'description'   => 'Updated description',
                'start_date'    => $track->start_date->toDateString(),
                'duration_days' => $track->duration_days,
            ])
            ->assertOk()
            ->assertJsonFragment(['name' => 'New Name']);
    }

    public function test_full_put_with_unchanged_schedule_on_expired_track_returns_200(): void
    {
        [$user, $token] = $this->actingAsUser('UTC');
        $track = Track::factory()->expired()->create(['user_id' => $user->id]);

        $this->withHeaders($this->authHeader($token))
            ->putJson("/api/tracks/{$track->id}", [
                'name'          => 'New Name',
                'description'   => 'Updated description',
                'start_date'    => $track->start_date->toDateString(),
                'duration_days' => $track->duration_days,
            ])
            ->assertOk()
            ->assertJsonFragment(['name' => 'New Name']);
    }

    public function test_update_changed_start_date_on_upcoming_track_must_be_tomorrow_or_later(): void
    {
        [$user, $token] = $this->actingAsUser('UTC');
        // upcoming() starts +3 days; we send a different date that is in the past.
        $track = Track::factory()->upcoming()->create(['user_id' => $user->id]);

        $this->withHeaders($this->authHeader($token))
            ->putJson("/api/tracks/{$track->id}", [
                'start_date' => Carbon::today('UTC')->subDays(5)->toDateString(),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['start_date']);
    }

    // ── destroy ───────────────────────────────────────────────────────────────

    public function test_authenticated_user_can_delete_their_own_track(): void
    {
        [$user, $token] = $this->actingAsUser();
        $track = Track::factory()->create(['user_id' => $user->id]);

        $this->withHeaders($this->authHeader($token))
            ->deleteJson("/api/tracks/{$track->id}")
            ->assertStatus(204);

        $this->assertDatabaseMissing('tracks', ['id' => $track->id]);
    }

    public function test_user_cannot_delete_another_users_track(): void
    {
        [, $token] = $this->actingAsUser();
        $other     = User::factory()->create();
        $track     = Track::factory()->create(['user_id' => $other->id]);

        $this->withHeaders($this->authHeader($token))
            ->deleteJson("/api/tracks/{$track->id}")
            ->assertStatus(403);
    }

    // ── status calculation ────────────────────────────────────────────────────

    public function test_status_is_upcoming_when_start_date_is_in_the_future(): void
    {
        [$user, $token] = $this->actingAsUser('UTC');
        $track = Track::factory()->create([
            'user_id'       => $user->id,
            'start_date'    => Carbon::now('UTC')->addDays(5)->toDateString(),
            'duration_days' => 10,
        ]);

        $this->withHeaders($this->authHeader($token))
            ->getJson("/api/tracks/{$track->id}")
            ->assertOk()
            ->assertJsonFragment(['status' => TrackStatus::Upcoming->value]);
    }

    public function test_status_is_active_when_today_is_within_range(): void
    {
        [$user, $token] = $this->actingAsUser('UTC');
        $track = Track::factory()->create([
            'user_id'       => $user->id,
            'start_date'    => Carbon::now('UTC')->subDays(2)->toDateString(),
            'duration_days' => 10,
        ]);

        $this->withHeaders($this->authHeader($token))
            ->getJson("/api/tracks/{$track->id}")
            ->assertOk()
            ->assertJsonFragment(['status' => TrackStatus::Active->value]);
    }

    public function test_status_is_expired_when_end_date_has_passed(): void
    {
        [$user, $token] = $this->actingAsUser('UTC');
        $track = Track::factory()->create([
            'user_id'       => $user->id,
            'start_date'    => Carbon::now('UTC')->subDays(15)->toDateString(),
            'duration_days' => 10,
        ]);

        $this->withHeaders($this->authHeader($token))
            ->getJson("/api/tracks/{$track->id}")
            ->assertOk()
            ->assertJsonFragment(['status' => TrackStatus::Expired->value]);
    }

    public function test_status_activates_immediately_at_midnight_in_positive_offset_timezone(): void
    {
        // User is in UTC+3 (Africa/Addis_Ababa). At 00:05 local time on Nov 28,
        // it is still Nov 27 21:05 UTC, so the track must already be active.
        Carbon::setTestNow(Carbon::create(2026, 11, 27, 21, 5, 0, 'UTC'));
        try {
            [$user, $token] = $this->actingAsUser('Africa/Addis_Ababa');
            $track = Track::factory()->create([
                'user_id'       => $user->id,
                'start_date'    => '2026-11-28',
                'duration_days' => 7,
            ]);

            $this->withHeaders($this->authHeader($token))
                ->getJson("/api/tracks/{$track->id}")
                ->assertOk()
                ->assertJsonFragment(['status' => TrackStatus::Active->value]);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_status_stays_active_until_midnight_in_negative_offset_timezone(): void
    {
        // User is in UTC-5 (America/New_York). At Nov 28 23:55 local time,
        // it is Nov 29 04:55 UTC, so a 1-day track starting Nov 28 must still be active.
        Carbon::setTestNow(Carbon::create(2026, 11, 29, 4, 55, 0, 'UTC'));
        try {
            [$user, $token] = $this->actingAsUser('America/New_York');
            $track = Track::factory()->create([
                'user_id'       => $user->id,
                'start_date'    => '2026-11-28',
                'duration_days' => 1,
            ]);

            $this->withHeaders($this->authHeader($token))
                ->getJson("/api/tracks/{$track->id}")
                ->assertOk()
                ->assertJsonFragment(['status' => TrackStatus::Active->value]);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_end_date_is_calculated_correctly(): void
    {
        [$user, $token] = $this->actingAsUser();
        $track = Track::factory()->create([
            'user_id'       => $user->id,
            'start_date'    => '2025-01-01',
            'duration_days' => 30,
        ]);

        $this->withHeaders($this->authHeader($token))
            ->getJson("/api/tracks/{$track->id}")
            ->assertOk()
            ->assertJsonFragment(['end_date' => '2025-01-30']);
    }

    // ── include=progress ──────────────────────────────────────────────────────

    public function test_index_without_include_progress_omits_progress_key(): void
    {
        [$user, $token] = $this->actingAsUser('UTC');
        Track::factory()->count(2)->create(['user_id' => $user->id]);

        $response = $this->withHeaders($this->authHeader($token))
            ->getJson('/api/tracks')
            ->assertOk();

        $data = $response->json();
        $this->assertCount(2, $data);
        foreach ($data as $item) {
            $this->assertArrayNotHasKey('progress', $item);
        }
    }

    public function test_index_with_include_progress_contains_progress_object(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-06-15 12:00:00', 'UTC'));
        [$user, $token] = $this->actingAsUser('UTC');

        // 1. Active track with activity and daily log
        $activeTrack = Track::factory()->create([
            'user_id'       => $user->id,
            'start_date'    => '2026-06-10',
            'duration_days' => 10,
        ]);
        $activity = Activity::factory()->count_type()->create([
            'track_id'     => $activeTrack->id,
            'daily_target' => 5,
            'is_required'  => true,
        ]);
        DailyLog::factory()->create([
            'activity_id' => $activity->id,
            'log_date'    => '2026-06-15',
            'value'       => 5,
        ]);

        // 2. Upcoming track
        $upcomingTrack = Track::factory()->create([
            'user_id'       => $user->id,
            'start_date'    => '2026-06-20',
            'duration_days' => 7,
        ]);

        $response = $this->withHeaders($this->authHeader($token))
            ->getJson('/api/tracks?include=progress')
            ->assertOk();

        $tracks = collect($response->json())->keyBy('id');

        // Check active track progress
        $activeProgress = $tracks->get($activeTrack->id)['progress'];
        $this->assertNotNull($activeProgress);
        $this->assertArrayHasKey('overall_percentage', $activeProgress);
        $this->assertArrayHasKey('challenge_progress', $activeProgress);
        $this->assertArrayHasKey('completed_days', $activeProgress);
        $this->assertArrayHasKey('elapsed_days', $activeProgress);
        $this->assertArrayHasKey('total_days', $activeProgress);
        $this->assertArrayHasKey('days_remaining', $activeProgress);
        $this->assertArrayHasKey('today', $activeProgress);

        $this->assertSame(10, $activeProgress['total_days']);
        $this->assertSame(6, $activeProgress['elapsed_days']); // June 10 through June 15 = 6 days
        $this->assertSame(4, $activeProgress['days_remaining']);
        $this->assertNotNull($activeProgress['today']);
        $this->assertSame('2026-06-15', $activeProgress['today']['date']);
        $this->assertSame('completed', $activeProgress['today']['day_status']);
        $this->assertEquals(100.0, $activeProgress['today']['completion_percentage']);

        // Check upcoming track progress
        $upcomingProgress = $tracks->get($upcomingTrack->id)['progress'];
        $this->assertNotNull($upcomingProgress);
        $this->assertSame(0, $upcomingProgress['elapsed_days']);
        $this->assertSame(7, $upcomingProgress['total_days']);
        $this->assertSame(7, $upcomingProgress['days_remaining']);
        $this->assertSame(0, $upcomingProgress['completed_days']);
        $this->assertNull($upcomingProgress['today']);
    }

    public function test_index_include_progress_query_count_stays_small_and_grows_slightly_per_track(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-06-15 12:00:00', 'UTC'));

        // Case A: 1 track
        [$userA, $tokenA] = $this->actingAsUser('UTC');
        $t1 = Track::factory()->create(['user_id' => $userA->id, 'start_date' => '2026-06-10', 'duration_days' => 10]);
        $a1 = Activity::factory()->count_type()->create(['track_id' => $t1->id]);
        DailyLog::factory()->create(['activity_id' => $a1->id, 'log_date' => '2026-06-15', 'value' => 5]);

        // Warm up / auth
        $this->withHeaders($this->authHeader($tokenA))->getJson('/api/tracks?include=progress')->assertOk();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->withHeaders($this->authHeader($tokenA))->getJson('/api/tracks?include=progress')->assertOk();
        $count1 = count(DB::getQueryLog());
        DB::disableQueryLog();

        // Case B: 5 tracks
        [$userB, $tokenB] = $this->actingAsUser('UTC');
        for ($i = 0; $i < 5; $i++) {
            $t = Track::factory()->create(['user_id' => $userB->id, 'start_date' => '2026-06-10', 'duration_days' => 10]);
            $a = Activity::factory()->count_type()->create(['track_id' => $t->id]);
            DailyLog::factory()->create(['activity_id' => $a->id, 'log_date' => '2026-06-15', 'value' => 5]);
        }

        // Warm up / auth
        $this->withHeaders($this->authHeader($tokenB))->getJson('/api/tracks?include=progress')->assertOk();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->withHeaders($this->authHeader($tokenB))->getJson('/api/tracks?include=progress')->assertOk();
        $count5 = count(DB::getQueryLog());
        DB::disableQueryLog();

        // Both query counts should stay small (<= 5 queries)
        $this->assertLessThanOrEqual(5, $count1, "Query count for 1 track should be <= 5 (was {$count1})");
        $this->assertLessThanOrEqual(5, $count5, "Query count for 5 tracks should be <= 5 (was {$count5})");
        // And the growth per track should be at most 1 query per track (slope <= 1)
        $growthPerTrack = ($count5 - $count1) / 4;
        $this->assertLessThanOrEqual(1.0, $growthPerTrack, "Growth per track was {$growthPerTrack}, expected <= 1.0");
    }

    // ── start now ─────────────────────────────────────────────────────────────

    public function test_unauthenticated_cannot_start_track(): void
    {
        $this->postJson('/api/tracks/1/start')->assertStatus(401);
    }

    public function test_user_cannot_start_another_users_track(): void
    {
        [, $token] = $this->actingAsUser('UTC');
        $other     = User::factory()->create();
        $track     = Track::factory()->create([
            'user_id'    => $other->id,
            'start_date' => Carbon::tomorrow('UTC')->toDateString(),
        ]);

        $this->withHeaders($this->authHeader($token))
            ->postJson("/api/tracks/{$track->id}/start")
            ->assertStatus(403);
    }

    public function test_cannot_start_upcoming_track_with_no_activities(): void
    {
        [$user, $token] = $this->actingAsUser('UTC');
        $track = Track::factory()->create([
            'user_id'    => $user->id,
            'start_date' => Carbon::tomorrow('UTC')->toDateString(),
        ]);

        $this->withHeaders($this->authHeader($token))
            ->postJson("/api/tracks/{$track->id}/start")
            ->assertStatus(422)
            ->assertJsonFragment(['code' => 'no_activities']);
    }

    public function test_cannot_start_already_active_or_expired_track(): void
    {
        [$user, $token] = $this->actingAsUser('UTC');
        $active = Track::factory()->create([
            'user_id'       => $user->id,
            'start_date'    => Carbon::now('UTC')->toDateString(),
            'duration_days' => 5,
        ]);
        Activity::factory()->count_type()->create(['track_id' => $active->id]);

        $this->withHeaders($this->authHeader($token))
            ->postJson("/api/tracks/{$active->id}/start")
            ->assertStatus(409)
            ->assertJsonFragment(['code' => 'track_started']);
    }

    public function test_user_can_start_upcoming_track_today_and_locks_apply(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 23, 21, 5, 0, 'UTC'));
        try {
            // UTC+3 is already Dec 24 00:05
            [$user, $token] = $this->actingAsUser('Africa/Addis_Ababa');
            $track = Track::factory()->create([
                'user_id'       => $user->id,
                'start_date'    => '2026-12-25',
                'duration_days' => 5,
            ]);
            Activity::factory()->count_type()->create(['track_id' => $track->id]);

            $response = $this->withHeaders($this->authHeader($token))
                ->postJson("/api/tracks/{$track->id}/start");

            $response->assertOk()
                ->assertJsonFragment([
                    'start_date'    => '2026-12-24',
                    'end_date'      => '2026-12-28',
                    'duration_days' => 5,
                    'status'        => TrackStatus::Active->value,
                ]);

            // Now locked just like any active track
            $this->withHeaders($this->authHeader($token))
                ->postJson("/api/tracks/{$track->id}/activities", [
                    'name'          => 'Late Activity',
                    'tracking_type' => 'checkbox',
                    'daily_target'  => 1,
                    'is_required'   => true,
                ])
                ->assertStatus(409)
                ->assertJsonFragment(['code' => 'activities_locked']);

            $this->withHeaders($this->authHeader($token))
                ->patchJson("/api/tracks/{$track->id}", ['duration_days' => 10])
                ->assertStatus(409)
                ->assertJsonFragment(['code' => 'track_started']);
        } finally {
            Carbon::setTestNow();
        }
    }
}
