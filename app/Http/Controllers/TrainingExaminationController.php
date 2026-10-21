<?php

namespace App\Http\Controllers;

use App\Facades\DivisionApi;
use App\Helpers\LogName;
use App\Helpers\TrainingStatus;
use App\Helpers\VatsimRating;
use App\Models\OneTimeLink;
use App\Models\Position;
use App\Models\Task;
use App\Models\Training;
use App\Models\TrainingExamination;
use App\Models\User;
use App\Notifications\MentorExaminationNotification;
use App\Notifications\TrainingExamNotification;
use App\Services\ActivityLogService;
use App\Services\DiscordNotifier;
use App\Services\DivisionApi\DivisionApiError;
use App\Tasks\Types\RatingUpgrade;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Controller for training examinations
 */
class TrainingExaminationController extends Controller
{
    /**
     * Show view to create an examination
     *
     * @return Factory|View
     *
     * @throws AuthorizationException
     */
    public function create(Request $request, Training $training)
    {
        $this->authorize('create', [TrainingExamination::class, $training]);
        if ($training->status !== TrainingStatus::AWAITING_EXAM) {
            return redirect(null, 400)->to($training->path())->withSuccess('Training examination cannot be created for a training not awaiting exam.');
        }

        // Get the last rating (e.g. "S2" or "S3")
        $lastRating = $training->ratings->last()->name;

        $ratingMap = [
            'S2' => 3,
            'S3' => 4,
            'C1' => 5,
        ];

        $ratingNumber = $ratingMap[$lastRating] ?? null;

        $positions = Position::where('rating', '=', $ratingNumber)->get();

        $examiners = $training->area->mentors->sortBy('name');
        $taskRecipients = collect(User::whereHas('roleAssignments', function ($q) {
            $q->whereIn('role', ['admin', 'moderator']);
        })->get());

        $taskPopularAssignees = TaskController::getPopularAssignees($training->area);

        $examFields = config('pdf')[$lastRating] ?? [];

        return view('training.exam.create', compact('training', 'positions', 'taskRecipients', 'taskPopularAssignees', 'examiners', 'examFields', 'lastRating'));
    }

    /**
     * Store the examination in the database
     *
     * @return JsonResponse|RedirectResponse
     *
     * @throws AuthorizationException
     */
    public function store(Request $request, Training $training)
    {
        $this->authorize('create', [TrainingExamination::class, $training]);
        $data = $this->validateRequest();
        $date = Carbon::createFromFormat('d/m/Y', $data['examination_date']);
        $position = Position::firstWhere('callsign', $data['position']);
        $pass = strtolower($data['result']) == 'passed' ? true : false;

        // Attempt Division API sync first if the training has VATSIM ratings and it's an S2+ examination
        if ($request->file('files') && $training->hasVatsimRatings() && $training->getHighestVatsimRating()->vatsim_rating->isGreaterThanOrEqual(VatsimRating::S2)) {
            foreach ($request->file('files') as $file) {
                $response = DivisionApi::uploadExamResults($training->user->id, Auth::id(), $pass, $position->callsign, $file->getRealPath());
                if ($response && $response->failed()) {
                    return redirect()->back()->withErrors('Please try uploading the examination again. Failed to upload exam results to the Division API: ' . DivisionApiError::detail($response));
                }
            }
        }

        // Save locally
        $examination = TrainingExamination::create([
            'position_id' => $position->id,
            'training_id' => $training->id,
            'examiner_id' => Auth::id(),
            'examination_date' => $date->format('Y-m-d'),
        ]);

        if (array_key_exists('result', $data)) {
            $examination->update(['result' => $data['result']]);
        }
        $attachmentId = TrainingObjectAttachmentController::saveAttachments($request, $examination);
        $attachmentUrl = (isset($attachmentId[0])) ? route('training.object.attachment.show', ['attachment' => $attachmentId[0]]) : null;

        // Notify the training user
        $training->user->notify(new TrainingExamNotification($training, $examination));

        // Notify mentors if there are any
        if ($training->mentors->count() >= 1) {
            $training->user->notify(new MentorExaminationNotification($training->mentors, $training->user, $examination, $attachmentUrl, 'View examination report'));
        }

        // Create the upgrade task for the staff
        if (isset($data['request_task_user_id'])) {

            $taskAsignee = User::find($data['request_task_user_id']);
            $taskRating = isset($data['subject_training_rating_id']) ? (int) $data['subject_training_rating_id'] : null;
            if ($taskAsignee->can('receive', Task::class)) {
                $task = Task::create([
                    'type' => RatingUpgrade::class,
                    'subject_user_id' => $training->user->id,
                    'subject_training_id' => $training->id,
                    'subject_training_rating_id' => $taskRating,
                    'assignee_user_id' => $taskAsignee->id,
                    'creator_user_id' => Auth::id(),
                    'created_at' => now(),
                ]);

                // Run the create method on the task type to trigger type specific actions on creation
                $task->type()->create($task);
            }

        }

        // Redirect based on if request was made by OTL or other means
        if (($key = session()->get('onetimekey')) != null) {
            // Remove the link
            OneTimeLink::where('key', $key)->delete();
            session()->pull('onetimekey');

            return redirect('dashboard')->withSuccess('Examination successfully added');
        }

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Examination successfully added',
                'id' => $examination->id,
            ]);
        }

        $trainee = $training->user->name;
        $examiner = auth()->user()->name ?? 'System';
        $resultToCaps = strtoupper($data['result']);

        DiscordNotifier::send(
            'Training Examination Recorded',
            "{$trainee} has {$resultToCaps} their training examination",
            $resultToCaps === 'PASSED' ? 'success' : 'danger',
            [
                'Training ID' => $training->id,
                'Trainee' => $trainee,
                'Examiner' => $examiner,
                'Position' => $position->callsign,
                'Result' => $resultToCaps,
                'Date' => $date->format('d/m/Y'),
            ]
        );

        return redirect(route('training.show', $training->id))->withSuccess('Examination successfully added');
    }

    /**
     * @return JsonResponse|RedirectResponse
     *
     * @throws AuthorizationException
     */
    public function update(Request $request, TrainingExamination $examination)
    {
        $this->authorize('update', $examination);

        $examination->update($this->validateRequest());

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Examination successfully updated']);
        }

        return redirect()->back()->withSuccess('Examination successfully updated');
    }

    /**
     * @return JsonResponse|RedirectResponse
     *
     * @throws AuthorizationException
     */
    public function destroy(Request $request, TrainingExamination $examination)
    {
        $this->authorize('delete', $examination);

        $examination->delete();
        DiscordNotifier::send(
            'Training Examination Deleted',
            "Examination #{$examination->id} was deleted",
            'danger',
            [
                'Training ID' => $examination->training->id,
                'Deleted by' => auth()->user()->name ?? 'System',
            ]
        );
        ActivityLogService::danger(LogName::Training, 'Deleted training examination ' . $examination->id . ' ― From Training ' . $examination->training->id);

        if ($request->wantsJson()) {
            return response()->json(['message' => 'Examination successfully deleted']);
        }

        return redirect()->back()->withSuccess('Examination successfully deleted');
    }

    private function validateRequest()
    {
        return request()->validate([
            'position' => 'required|exists:positions,callsign',
            'result' => ['required', Rule::in(['FAILED', 'PASSED', 'INCOMPLETE', 'POSTPONED'])],
            'examination_date' => 'sometimes|date_format:d/m/Y',
            'files.*' => 'sometimes|file|mimes:pdf|max:10240',
            'request_task_user_id' => 'nullable|exists:users,id',
            'subject_training_rating_id' => 'nullable|exists:ratings,id',
        ]);
    }
}
