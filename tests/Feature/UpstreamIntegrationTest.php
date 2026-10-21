<?php

namespace Tests\Feature;

use anlutro\LaravelSettings\Facade as Setting;
use App\Helpers\TrainingStatus;
use App\Models\Area;
use App\Models\Feedback;
use App\Models\OneTimeLink;
use App\Models\Position;
use App\Models\Rating;
use App\Models\Training;
use App\Models\User;
use App\Notifications\FeedbackNotificationUser;
use App\Notifications\PositiveFeedbackNotification;
use App\Notifications\TrainingReportNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class UpstreamIntegrationTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function feedback_visibility_and_followup_survive_request_validation(): void
    {
        Notification::fake();
        Setting::set('feedbackEnabled', true);
        $controller = User::factory()->create();
        $submitter = User::factory()->create();

        $this->actingAs($submitter)->post(route('feedback.store'), [
            'controller' => $controller->id,
            'feedback' => 'Helpful controller',
            'visibilityToggle' => 'on',
            'emailToggle' => 'on',
        ])->assertRedirect(route('dashboard'));

        $this->assertDatabaseHas('feedback', [
            'submitter_user_id' => $submitter->id,
            'reference_user_id' => $controller->id,
            'visibility' => true,
            'followup' => true,
        ]);
        Notification::assertSentTo($controller, FeedbackNotificationUser::class);
    }

    #[Test]
    public function positive_replies_can_be_previewed_and_sent_only_once(): void
    {
        Notification::fake();
        Setting::set('feedbackEnabled', true);
        $admin = User::factory()->create();
        $admin->roleAssignments()->create(['role' => 'admin', 'area_id' => null]);
        $feedback = Feedback::factory()->create(['followup' => true]);

        $this->actingAs($admin)->get(route('reports.feedback'))
            ->assertOk()->assertSee('open-positive-feedback', false);
        $this->getJson(route('feedback.preview', $feedback))->assertOk()->assertJsonStructure(['html']);
        $this->post(route('feedback.reply'), ['feedback' => $feedback->id])->assertRedirect();
        $this->assertTrue($feedback->fresh()->reply_sent);
        $this->assertNotNull($feedback->fresh()->replied_at);
        $this->post(route('feedback.reply'), ['feedback' => $feedback->id])->assertSessionHasErrors();
        Notification::assertSentToTimes($feedback, PositiveFeedbackNotification::class, 1);
    }

    #[Test]
    public function feedback_reply_and_preview_respect_upstream_area_scope(): void
    {
        Notification::fake();
        Setting::set('feedbackEnabled', true);
        $area = Area::factory()->create();
        $moderator = User::factory()->create();
        $moderator->roleAssignments()->create(['role' => 'moderator', 'area_id' => $area->id]);
        $feedback = Feedback::factory()->create([
            'reference_position_id' => Position::factory()->create(['area_id' => Area::factory()->create()->id])->id,
        ]);

        $this->actingAs($moderator)->getJson(route('feedback.preview', $feedback))->assertForbidden();
        $this->post(route('feedback.reply'), ['feedback' => $feedback->id])->assertForbidden();
        Notification::assertNothingSent();
    }

    #[Test]
    public function one_time_link_creates_an_evaluation_not_a_legacy_report(): void
    {
        Notification::fake();
        $student = User::factory()->create(['setting_notify_newreport' => true]);
        $training = Training::factory()->create(['user_id' => $student->id, 'status' => TrainingStatus::ACTIVE_TRAINING]);
        $training->ratings()->attach(Rating::factory()->create(['name' => 'S2', 'vatsim_rating' => 3]));
        $buddy = User::factory()->create();
        $buddy->roleAssignments()->create(['role' => 'buddy', 'area_id' => $training->area_id]);
        OneTimeLink::create([
            'training_id' => $training->id,
            'training_object_type' => OneTimeLink::TRAINING_REPORT_TYPE,
            'key' => 'evaluation-once',
            'expires_at' => now()->addHour(),
        ]);

        $this->actingAs($buddy)->withSession(['onetimekey' => 'evaluation-once'])
            ->post(route('training.report.store', $training), [
                'report_date' => today()->format('d/m/Y'),
                'startTime' => '10:00',
                'endTime' => '11:00',
                'sessionPerformed' => 'Online',
                'complexity' => 'Medium',
                'workload' => 'Medium',
                'trafficLoad' => 10,
                'trainingPhase' => 'Initial',
                'finalReview' => 'Good session',
                'position' => 'TEST_TWR',
            ])->assertRedirect(route('user.reports', $buddy));

        $this->assertDatabaseHas('evaluations', ['training_id' => $training->id, 'examiner_id' => $buddy->id]);
        $this->assertDatabaseMissing('training_reports', ['training_id' => $training->id]);
        $this->assertDatabaseMissing('one_time_links', ['key' => 'evaluation-once']);
        Notification::assertSentToTimes($student, TrainingReportNotification::class, 1);
    }

    #[Test]
    public function s1_queue_calculation_waits_for_completed_pretraining(): void
    {
        $area = Area::factory()->create();
        $rating = Rating::factory()->create(['vatsim_rating' => 2]);
        $area->ratings()->attach($rating);
        foreach ([TrainingStatus::IN_QUEUE, TrainingStatus::PRE_TRAINING] as $status) {
            for ($i = 0; $i < 4; $i++) {
                $training = Training::factory()->create([
                    'user_id' => User::factory()->create()->id,
                    'area_id' => $area->id,
                    'status' => $status,
                    'pre_training_completed' => $status === TrainingStatus::PRE_TRAINING,
                    'created_at' => now()->subDays($status === TrainingStatus::IN_QUEUE ? 100 : 10),
                    'paused_at' => null,
                    'paused_length' => 0,
                ]);
                $training->ratings()->attach($rating);
            }
        }

        $this->artisan('update:queuecalculation')->assertExitCode(0);
        $pivot = $area->ratings()->find($rating->id)->pivot;
        $this->assertGreaterThan(0, $pivot->queue_length_low);
        $this->assertLessThan(30 * 86400, $pivot->queue_length_high);
    }
}
