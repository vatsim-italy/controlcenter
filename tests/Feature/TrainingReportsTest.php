<?php

namespace Tests\Feature;

use App\Helpers\TrainingStatus;
use App\Models\Area;
use App\Models\Rating;
use App\Models\Training;
use App\Models\TrainingExamination;
use App\Models\TrainingReport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\WithFaker;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class TrainingReportsTest extends TestCase
{
    use RefreshDatabase, WithFaker;

    /**
     * Create a training with a student.
     */
    private function makeTraining(): Training
    {
        return Training::factory()->create([
            'user_id' => User::factory()->create()->id,
        ]);
    }

    /**
     * Create a mentor with a role assignment in the training's area, attached to
     * the training by default.
     */
    private function makeMentor(Training $training, bool $attach = true): User
    {
        $mentor = User::factory()->create();
        $mentor->roleAssignments()->create(['role' => 'mentor', 'area_id' => $training->area->id]);

        if ($attach) {
            $training->mentors()->attach($mentor, ['expire_at' => now()->addYear()]);
        }

        return $mentor;
    }

    /**
     * Create a published training report (a session) for the training.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function makeReport(Training $training, array $attributes = []): TrainingReport
    {
        return TrainingReport::factory()->create(array_merge([
            'training_id' => $training->id,
            'draft' => false,
        ], $attributes));
    }

    #[Test]
    public function only_authorized_users_can_view_published_reports()
    {
        $training = $this->makeTraining();
        $mentor = $this->makeMentor($training);
        $report = $this->makeReport($training, ['written_by_id' => $mentor->id]);

        $buddy = User::factory()->create();
        $buddy->roleAssignments()->create(['role' => 'buddy', 'area_id' => $training->area->id]);

        $this->assertTrue($mentor->can('view', $report));
        $this->assertTrue($training->user->can('view', $report));
        $this->assertFalse(User::factory()->create()->can('view', $report));
        $this->assertFalse($buddy->can('view', $report));
    }

    #[Test]
    public function only_attached_mentors_can_view_draft_reports()
    {
        $training = $this->makeTraining();
        $attachedMentor = $this->makeMentor($training);
        $unattachedMentor = $this->makeMentor($training, attach: false);
        $report = $this->makeReport($training, ['draft' => true, 'written_by_id' => $attachedMentor->id]);

        $this->assertTrue($attachedMentor->can('view', $report));
        $this->assertFalse($training->user->can('view', $report));
        $this->assertFalse($unattachedMentor->can('view', $report));
    }

    #[Test]
    public function a_regular_user_cant_create_a_training_report()
    {
        $training = $this->makeTraining();
        $report = TrainingReport::factory()->make(['training_id' => $training->id]);

        $this->actingAs(User::factory()->create())
            ->post(route('training.report.store', ['training' => $training->id]), $report->getAttributes())
            ->assertStatus(403);

        $this->assertDatabaseMissing('training_reports', ['training_id' => $training->id]);
    }

    #[Test]
    public function published_at_is_set_for_published_reports_but_not_drafts()
    {
        $training = $this->makeTraining();

        $published = $this->makeReport($training, ['published_at' => null]);
        $draft = $this->makeReport($training, ['draft' => true, 'published_at' => null]);

        $this->assertNotNull($published->published_at);
        $this->assertNull($draft->published_at);
    }

    #[Test]
    public function activity_date_uses_published_at_when_present()
    {
        $training = $this->makeTraining();
        $report = $this->makeReport($training, [
            'created_at' => now()->subYear(),
            'published_at' => now()->subDay(),
        ]);

        $this->assertTrue($report->activity_date->equalTo($report->published_at));
    }

    #[Test]
    public function create_report_returns_error_for_queued_training(): void
    {
        $training = Training::factory()->create([
            'user_id' => User::factory()->create()->id,
            'status' => TrainingStatus::IN_QUEUE->value,
        ]);
        $mentor = $this->makeMentor($training);

        $this->actingAs($mentor)
            ->get(route('training.report.create', $training))
            ->assertSessionHasErrors();
    }

    #[Test]
    public function director_permissions_are_scoped_to_their_area()
    {
        $training = $this->makeTraining();
        $mentor = $this->makeMentor($training);
        $report = $this->makeReport($training, ['written_by_id' => $mentor->id]);

        $director = User::factory()->create();
        $director->roleAssignments()->create(['role' => 'director', 'area_id' => $training->area->id]);

        $this->assertTrue($director->can('view', $report));
        $this->assertTrue($director->can('update', $report));
        $this->assertTrue($director->can('delete', $report));
        $this->assertTrue($director->can('create', [TrainingReport::class, $training]));

        $otherDirector = User::factory()->create();
        $otherDirector->roleAssignments()->create(['role' => 'director', 'area_id' => Area::factory()->create()->id]);

        $this->assertFalse($otherDirector->can('update', $report));
    }

    #[Test]
    public function the_reports_archive_shows_which_training_each_report_and_exam_belongs_to()
    {
        $training = $this->makeTraining();
        $mentor = $this->makeMentor($training);
        $this->makeReport($training, ['written_by_id' => $mentor->id]);
        TrainingExamination::factory()->create([
            'training_id' => $training->id,
            'examiner_id' => $mentor->id,
            'result' => 'PASSED',
        ]);
        $training->ratings()->attach([
            Rating::factory()->create(['name' => 'Faketown TWR'])->id,
            Rating::factory()->create(['name' => 'Faketown APP'])->id,
        ]);

        $this->actingAs($mentor)
            ->get(route('user.reports', $mentor))
            ->assertOk()
            ->assertSee('Faketown TWR + Faketown APP')
            ->assertSee('<span class="badge bg-success">PASSED</span>', false)
            ->assertSee(route('training.show', $training->id), false);
    }
}
