<?php

declare(strict_types=1);

namespace Modules\LibrarySystem\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\Student;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Modules\LibrarySystem\Http\Requests\Administrators\LibraryResearchPaperRequest;
use Modules\LibrarySystem\Models\ResearchPaper;
use Modules\LibrarySystem\Services\ResearchIntegrityService;
use Spatie\Tags\Tag;
use Symfony\Component\HttpFoundation\Response as HttpResponse;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

final class AdministratorLibraryResearchPaperController extends Controller
{
    public function __construct(
        private readonly ResearchIntegrityService $integrity,
    ) {}

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', ResearchPaper::class);

        $search = $request->input('search');
        $type = $request->input('type');
        $status = $request->input('status');
        $reviewStatus = $request->input('review_status');
        $visibility = $request->input('visibility');
        $perPage = $request->integer('per_page', 20);
        $perPage = in_array($perPage, [10, 20, 50, 100], true) ? $perPage : 20;

        $hasIntegrityTable = Schema::hasTable('library_research_integrity_reports');
        $relations = ['students', 'student', 'course'];
        if ($hasIntegrityTable) {
            $relations[] = 'latestIntegrityReport';
        }

        /** @var \Illuminate\Contracts\Pagination\LengthAwarePaginator $papers */
        $papers = ResearchPaper::query()
            ->with($relations)
            ->when(is_string($search) && mb_trim($search) !== '', function ($query) use ($search): void {
                $term = mb_trim($search);
                $query->where(function ($nested) use ($term): void {
                    $nested->whereLike('title', "%{$term}%")
                        ->orWhereLike('advisor_name', "%{$term}%")
                        ->orWhereLike('contributors', "%{$term}%")
                        ->orWhereHas('student', fn ($studentQuery) => $studentQuery
                            ->whereLike('first_name', "%{$term}%")
                            ->orWhereLike('last_name', "%{$term}%"))
                        ->orWhereHas('students', fn ($studentQuery) => $studentQuery
                            ->whereLike('first_name', "%{$term}%")
                            ->orWhereLike('last_name', "%{$term}%"))
                        ->orWhereHas('course', fn ($courseQuery) => $courseQuery
                            ->whereLike('code', "%{$term}%")
                            ->orWhereLike('title', "%{$term}%"));
                });
            })
            ->when(is_string($type) && $type !== '' && $type !== 'all', fn ($query) => $query->where('type', $type))
            ->when(is_string($status) && $status !== '' && $status !== 'all', fn ($query) => $query->where('status', $status))
            ->when(is_string($reviewStatus) && $reviewStatus !== '' && $reviewStatus !== 'all', fn ($query) => $query->where('review_status', $reviewStatus))
            ->when(is_string($visibility) && $visibility !== '' && $visibility !== 'all', function ($query) use ($visibility): void {
                $query->where('is_public', $visibility === 'public');
            })
            ->orderByDesc('publication_year')
            ->orderBy('title')
            ->orderBy('id')
            ->paginate($perPage)
            ->withQueryString()
            ->through(fn (ResearchPaper $paper): array => [
                'id' => $paper->id,
                'title' => $paper->title,
                'type' => $paper->type,
                'status' => $paper->status,
                'review_status' => $paper->review_status ?? 'approved',
                'review_notes' => $paper->review_notes,
                'publication_year' => $paper->publication_year,
                'advisor_name' => $paper->advisor_name,
                'contributors' => $paper->contributors,
                'keywords' => $paper->keywords,
                'is_public' => $paper->is_public,
                'students' => $this->resolveStudentNames($paper),
                'course' => $paper->course?->code,
                'cover_image_url' => $this->resolveCoverImageUrl($paper),
                'document_url' => $this->resolveDocumentUrl($paper),
                'integrity' => $hasIntegrityTable ? $this->integrity->summaryForList($paper->latestIntegrityReport) : null,
            ]);

        $stats = [
            'total' => ResearchPaper::count(),
            'capstone' => ResearchPaper::query()->where('type', 'capstone')->count(),
            'thesis' => ResearchPaper::query()->where('type', 'thesis')->count(),
            'research' => ResearchPaper::query()->where('type', 'research')->count(),
            'public' => ResearchPaper::query()->where('is_public', true)->count(),
            'pending_review' => ResearchPaper::query()->where('review_status', 'pending_review')->count(),
        ];

        return Inertia::render('administrators/library/research-papers/index', [
            'user' => $this->getUserProps(),
            'papers' => $papers,
            'stats' => $stats,
            'filters' => [
                'search' => is_string($search) ? $search : null,
                'type' => is_string($type) ? $type : null,
                'status' => is_string($status) ? $status : null,
                'visibility' => is_string($visibility) ? $visibility : null,
            ],
            'options' => [
                'types' => [
                    ['value' => 'all', 'label' => 'All types'],
                    ['value' => 'capstone', 'label' => 'Capstone'],
                    ['value' => 'thesis', 'label' => 'Thesis'],
                    ['value' => 'research', 'label' => 'Research'],
                ],
                'statuses' => [
                    ['value' => 'all', 'label' => 'All statuses'],
                    ['value' => 'draft', 'label' => 'Draft'],
                    ['value' => 'submitted', 'label' => 'Submitted'],
                    ['value' => 'archived', 'label' => 'Archived'],
                ],
                'visibility' => [
                    ['value' => 'all', 'label' => 'All visibility'],
                    ['value' => 'public', 'label' => 'Public'],
                    ['value' => 'private', 'label' => 'Private'],
                ],
            ],
            'integrity_driver' => $this->integrity->driverInfo(),
            'flash' => session('flash'),
        ]);
    }

    public function searchStudents(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', ResearchPaper::class);

        $search = mb_trim((string) $request->query('search', ''));

        $options = Student::query()
            ->when($search !== '', function ($query) use ($search): void {
                $query->where(function ($nested) use ($search): void {
                    $nested->whereLike('first_name', "%{$search}%")
                        ->orWhereLike('last_name', "%{$search}%")
                        ->orWhereLike('student_id', "%{$search}%")
                        ->orWhereLike('lrn', "%{$search}%");
                });
            })
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->limit(25)
            ->get()
            ->map(fn (Student $student): array => [
                'value' => (string) $student->id,
                'label' => $student->full_name,
            ])
            ->values();

        return response()->json(['options' => $options]);
    }

    public function create(): Response
    {
        Gate::authorize('create', ResearchPaper::class);

        return Inertia::render('administrators/library/research-papers/edit', [
            'user' => $this->getUserProps(),
            'paper' => null,
            'integrity_report' => null,
            'integrity_driver' => $this->integrity->driverInfo(),
            'options' => $this->getResearchOptions(),
        ]);
    }

    public function store(LibraryResearchPaperRequest $request): RedirectResponse
    {
        Gate::authorize('create', ResearchPaper::class);

        $validated = $request->validated();
        $studentIds = $this->normalizeStudentIds($validated);
        $validated['student_id'] = $studentIds[0] ?? $validated['student_id'] ?? null;

        $coverImage = $request->file('cover_image_upload');
        if ($coverImage instanceof UploadedFile) {
            $validated['cover_image_path'] = $this->storeCoverImage($coverImage);
        }

        $document = $request->file('document_upload');
        if ($document instanceof UploadedFile) {
            $validated['document_path'] = $this->storeDocument($document);
        }

        unset($validated['student_ids'], $validated['cover_image_upload'], $validated['document_upload']);

        $paper = ResearchPaper::create($validated);
        if ($studentIds !== []) {
            $paper->students()->sync($studentIds);
        }

        $tags = $this->normalizeTags($request);
        if ($tags !== null) {
            $paper->syncTags($tags);
        }

        return redirect()
            ->route('administrators.library.research-papers.index')
            ->with('flash', [
                'type' => 'success',
                'message' => 'Research paper saved successfully.',
            ]);
    }

    public function edit(ResearchPaper $researchPaper): Response
    {
        Gate::authorize('update', $researchPaper);

        $hasIntegrityTable = Schema::hasTable('library_research_integrity_reports');
        if ($hasIntegrityTable) {
            $researchPaper->load('latestIntegrityReport');
        }

        return Inertia::render('administrators/library/research-papers/edit', [
            'user' => $this->getUserProps(),
            'paper' => [
                'id' => $researchPaper->id,
                'title' => $researchPaper->title,
                'type' => $researchPaper->type,
                'student_ids' => $this->resolveStudentIds($researchPaper),
                'course_id' => $researchPaper->course_id,
                'advisor_name' => $researchPaper->advisor_name,
                'contributors' => $researchPaper->contributors,
                'abstract' => $researchPaper->abstract,
                'keywords' => $researchPaper->keywords,
                'tags' => $researchPaper->tags->pluck('name')->all(),
                'publication_year' => $researchPaper->publication_year,
                'document_url' => $researchPaper->document_url,
                'document_download_url' => $this->resolveDocumentUrl($researchPaper),
                'status' => $researchPaper->status,
                'is_public' => $researchPaper->is_public,
                'notes' => $researchPaper->notes,
                'cover_image_url' => $this->resolveCoverImageUrl($researchPaper),
            ],
            'integrity_report' => $hasIntegrityTable ? $this->integrity->serializeReport($researchPaper->latestIntegrityReport) : null,
            'integrity_driver' => $this->integrity->driverInfo(),
            'options' => $this->getResearchOptions($researchPaper),
        ]);
    }

    public function update(LibraryResearchPaperRequest $request, ResearchPaper $researchPaper): RedirectResponse
    {
        Gate::authorize('update', $researchPaper);

        $validated = $request->validated();
        $studentIds = $this->normalizeStudentIds($validated);
        $validated['student_id'] = $studentIds[0] ?? $validated['student_id'] ?? null;

        $coverImage = $request->file('cover_image_upload');
        if ($coverImage instanceof UploadedFile) {
            $validated['cover_image_path'] = $this->storeCoverImage($coverImage, $researchPaper->cover_image_path);
        }

        $document = $request->file('document_upload');
        if ($document instanceof UploadedFile) {
            $validated['document_path'] = $this->storeDocument($document, $researchPaper->document_path);
        }

        unset($validated['student_ids'], $validated['cover_image_upload'], $validated['document_upload']);

        $researchPaper->update($validated);
        $researchPaper->students()->sync($studentIds);

        $tags = $this->normalizeTags($request);
        if ($tags !== null) {
            $researchPaper->syncTags($tags);
        }

        return redirect()
            ->route('administrators.library.research-papers.index')
            ->with('flash', [
                'type' => 'success',
                'message' => 'Research paper updated.',
            ]);
    }

    public function review(Request $request, ResearchPaper $researchPaper): JsonResponse|RedirectResponse
    {
        Gate::authorize('update', $researchPaper);

        $reviewer = $request->user();
        abort_unless($reviewer instanceof User, 401);

        $validated = $request->validate([
            'decision' => ['required', 'in:approve,request_revision,reject'],
            'review_notes' => ['nullable', 'string', 'max:1500'],
            'publish_publicly' => ['boolean'],
        ]);

        $decision = (string) $validated['decision'];
        $notes = isset($validated['review_notes']) && mb_trim((string) $validated['review_notes']) !== ''
            ? mb_trim((string) $validated['review_notes'])
            : null;

        if ($decision !== 'approve' && $notes === null) {
            $msg = 'Provide brief feedback notes when requesting revisions or rejecting a submission.';

            return $request->expectsJson() && ! $request->header('X-Inertia')
                ? response()->json(['message' => $msg], 422)
                : back()->with('flash', ['type' => 'error', 'message' => $msg]);
        }

        $nextReviewStatus = match ($decision) {
            'approve' => 'approved',
            'request_revision' => 'revision_requested',
            default => 'rejected',
        };

        $updatePayload = [
            'review_status' => $nextReviewStatus,
            'reviewed_by' => $reviewer->id,
            'reviewed_at' => now(),
            'review_notes' => $notes,
        ];

        if ($decision === 'approve') {
            $updatePayload['status'] = 'submitted';
            $updatePayload['is_public'] = $request->has('publish_publicly')
                ? $request->boolean('publish_publicly')
                : true;
        } else {
            $updatePayload['is_public'] = false;
        }

        $researchPaper->forceFill($updatePayload)->save();

        $message = match ($decision) {
            'approve' => 'Submission approved and published to the Research Repository.',
            'request_revision' => 'Revision requested. Feedback saved for the student.',
            default => 'Submission rejected.',
        };

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json([
                'message' => $message,
                'review_status' => $researchPaper->review_status,
                'is_public' => (bool) $researchPaper->is_public,
            ]);
        }

        return back()->with('flash', ['type' => 'success', 'message' => $message]);
    }

    public function destroy(ResearchPaper $researchPaper): RedirectResponse
    {
        Gate::authorize('delete', $researchPaper);

        $researchPaper->delete();

        return redirect()
            ->route('administrators.library.research-papers.index')
            ->with('flash', [
                'type' => 'success',
                'message' => 'Research paper deleted.',
            ]);
    }

    public function document(ResearchPaper $researchPaper): HttpResponse
    {
        Gate::authorize('view', $researchPaper);

        $path = $researchPaper->document_path;
        abort_unless(is_string($path) && $path !== '', 404);

        $privateDisk = $this->researchDocumentDisk();
        $diskName = match (true) {
            Storage::disk($privateDisk)->exists($path) => $privateDisk,
            Storage::disk('public')->exists($path) => 'public',
            default => null,
        };

        abort_if($diskName === null, 404);

        $filename = (Str::slug($researchPaper->title) ?: 'research-paper').'.pdf';
        $headers = [
            'Content-Type' => 'application/pdf',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag' => 'noindex, nofollow',
        ];

        $disk = Storage::disk($diskName);
        $fullPath = $disk->path($path);

        if (is_file($fullPath) && is_readable($fullPath)) {
            $response = response()->file($fullPath, $headers);
            $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_INLINE, $filename);

            return $response;
        }

        return $disk->response($path, $filename, $headers, ResponseHeaderBag::DISPOSITION_INLINE);
    }

    private function getResearchOptions(?ResearchPaper $paper = null): array
    {
        $students = Student::query()
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->limit(50)
            ->get();

        if ($paper instanceof ResearchPaper) {
            $paper->loadMissing(['students', 'student']);
            $attached = $paper->students;
            if ($attached->isEmpty() && $paper->student instanceof Student) {
                $attached = collect([$paper->student]);
            }

            foreach ($attached as $selectedStudent) {
                if (! $students->contains('id', $selectedStudent->id)) {
                    $students->prepend($selectedStudent);
                }
            }
        }

        return [
            'students' => $students
                ->map(fn (Student $student): array => [
                    'value' => (string) $student->id,
                    'label' => $student->full_name,
                ])
                ->values()
                ->all(),
            'courses' => Course::query()
                ->orderBy('code')
                ->get()
                ->map(fn (Course $course): array => [
                    'value' => $course->id,
                    'label' => $course->code.' - '.$course->title,
                ])
                ->values()
                ->all(),
            'types' => [
                ['value' => 'capstone', 'label' => 'Capstone'],
                ['value' => 'thesis', 'label' => 'Thesis'],
                ['value' => 'research', 'label' => 'Research'],
            ],
            'statuses' => [
                ['value' => 'draft', 'label' => 'Draft'],
                ['value' => 'submitted', 'label' => 'Submitted'],
                ['value' => 'archived', 'label' => 'Archived'],
            ],
            'tags' => Tag::all()->map(fn (Tag $tag): array => [
                'value' => $tag->name,
                'label' => $tag->name,
            ])->values()->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<int, int>
     */
    private function normalizeStudentIds(array $validated): array
    {
        $studentIds = Arr::wrap($validated['student_ids'] ?? []);

        if ($studentIds === [] && isset($validated['student_id'])) {
            $studentIds = Arr::wrap($validated['student_id']);
        }

        return collect($studentIds)
            ->filter(fn ($value): bool => $value !== null && $value !== '')
            ->map(fn ($value): int => (int) $value)
            ->values()
            ->all();
    }

    private function resolveStudentIds(ResearchPaper $paper): array
    {
        $studentIds = $paper->students
            ->pluck('id')
            ->map(fn ($id): string => (string) $id)
            ->values()
            ->all();

        if ($studentIds === [] && $paper->student_id) {
            return [(string) $paper->student_id];
        }

        return $studentIds;
    }

    private function resolveStudentNames(ResearchPaper $paper): array
    {
        $students = $paper->students
            ->pluck('full_name')
            ->filter()
            ->values()
            ->all();

        if ($students === [] && $paper->student) {
            return [$paper->student->full_name];
        }

        return $students;
    }

    private function normalizeTags(Request $request): ?array
    {
        if (! $request->has('tags')) {
            return null;
        }

        $tags = Arr::wrap($request->input('tags', []));

        return collect($tags)
            ->map(function ($tag): ?string {
                if (is_array($tag)) {
                    return $tag['value'] ?? $tag['label'] ?? null;
                }

                return is_string($tag) ? $tag : null;
            })
            ->filter(fn (?string $tag): bool => is_string($tag) && mb_trim($tag) !== '')
            ->map(fn (string $tag): string => mb_trim($tag))
            ->unique()
            ->values()
            ->all();
    }

    private function storeCoverImage(UploadedFile $file, ?string $currentPath = null): string
    {
        if ($currentPath) {
            Storage::disk('public')->delete($currentPath);
        }

        return $file->storePublicly('library/research/covers', 'public');
    }

    private function storeDocument(UploadedFile $file, ?string $currentPath = null): string
    {
        $disk = $this->researchDocumentDisk();

        if ($currentPath) {
            if (Storage::disk($disk)->exists($currentPath)) {
                Storage::disk($disk)->delete($currentPath);
            }
            if ($disk !== 'public' && Storage::disk('public')->exists($currentPath)) {
                Storage::disk('public')->delete($currentPath);
            }
        }

        return (string) $file->store('library/research/documents', [
            'disk' => $disk,
            'visibility' => 'private',
        ]);
    }

    private function researchDocumentDisk(): string
    {
        return (string) config('librarysystem.ebooks.disk', 'library');
    }

    private function resolveCoverImageUrl(ResearchPaper $paper): ?string
    {
        if (is_string($paper->cover_image_path) && $paper->cover_image_path !== '') {
            return Storage::disk('public')->url($paper->cover_image_path);
        }

        return null;
    }

    private function resolveDocumentUrl(ResearchPaper $paper): ?string
    {
        if (is_string($paper->document_path) && $paper->document_path !== '') {
            return route('administrators.library.research-papers.document', $paper);
        }

        if (is_string($paper->document_url) && $paper->document_url !== '') {
            return $paper->document_url;
        }

        return null;
    }

    private function getUserProps(): array
    {
        $user = request()->user();

        if (! $user) {
            return [];
        }

        return [
            'name' => $user->name,
            'email' => $user->email,
            'avatar' => $user->avatar_url ?? null,
            'role' => $user->role?->getLabel() ?? 'Administrator',
        ];
    }
}
