<?php

declare(strict_types=1);

namespace Modules\LibrarySystem\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\Student;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Validator;
use Inertia\Inertia;
use Inertia\Response;
use Modules\LibrarySystem\Jobs\AnalyzeResearchPaperIntegrityJob;
use Modules\LibrarySystem\Models\ResearchPaper;
use Modules\LibrarySystem\Services\CitationFormatterService;
use Symfony\Component\HttpFoundation\Response as HttpResponse;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

final class LibraryResearchRepositoryController extends Controller
{
    public function __construct(
        private readonly CitationFormatterService $citations,
    ) {}

    public function index(Request $request): Response
    {
        $user = $request->user();
        $authenticatedUser = $user instanceof User ? $user : null;

        $search = mb_trim((string) $request->query('search', ''));
        $type = (string) $request->query('type', 'all');
        $year = $request->filled('year') ? $request->integer('year') : null;
        $courseId = $request->filled('course_id') ? $request->integer('course_id') : null;

        $papers = ResearchPaper::query()
            ->publishedForRepository()
            ->with(['students:id,first_name,last_name', 'student:id,first_name,last_name', 'course:id,code,title', 'tags'])
            ->when($search !== '', function ($query) use ($search): void {
                $query->where(function ($nested) use ($search): void {
                    $nested->whereLike('title', "%{$search}%")
                        ->orWhereLike('abstract', "%{$search}%")
                        ->orWhereLike('keywords', "%{$search}%")
                        ->orWhereLike('advisor_name', "%{$search}%")
                        ->orWhereLike('contributors', "%{$search}%")
                        ->orWhereHas('student', fn ($sq) => $sq->whereLike('first_name', "%{$search}%")->orWhereLike('last_name', "%{$search}%"))
                        ->orWhereHas('students', fn ($sq) => $sq->whereLike('first_name', "%{$search}%")->orWhereLike('last_name', "%{$search}%"));
                });
            })
            ->when(in_array($type, ['capstone', 'thesis', 'research'], true), fn ($q) => $q->where('type', $type))
            ->when($year !== null && $year >= 1900, fn ($q) => $q->where('publication_year', $year))
            ->when($courseId !== null && $courseId > 0, fn ($q) => $q->where('course_id', $courseId))
            ->orderByDesc('publication_year')
            ->orderByDesc('id')
            ->paginate(18)
            ->withQueryString()
            ->through(fn (ResearchPaper $paper): array => $this->summaryPayload($paper));

        $stats = [
            'total' => ResearchPaper::query()->publishedForRepository()->count(),
            'thesis' => ResearchPaper::query()->publishedForRepository()->where('type', 'thesis')->count(),
            'capstone' => ResearchPaper::query()->publishedForRepository()->where('type', 'capstone')->count(),
            'research' => ResearchPaper::query()->publishedForRepository()->where('type', 'research')->count(),
            'my_submissions' => $authenticatedUser instanceof User && Schema::hasColumn('library_research_papers', 'submitted_by_user_id')
                ? ResearchPaper::query()->where('submitted_by_user_id', $authenticatedUser->id)->count()
                : 0,
        ];

        $years = ResearchPaper::query()
            ->publishedForRepository()
            ->whereNotNull('publication_year')
            ->distinct()
            ->orderByDesc('publication_year')
            ->pluck('publication_year')
            ->values();

        $courses = Course::query()
            ->orderBy('code')
            ->get(['id', 'code', 'title'])
            ->map(fn (Course $course): array => [
                'id' => $course->id,
                'label' => $course->code.' — '.$course->title,
            ])
            ->values();

        return Inertia::render('library/research/index', [
            'papers' => $papers,
            'stats' => $stats,
            'filters' => [
                'search' => $search,
                'type' => $type,
                'year' => $year,
                'course_id' => $courseId,
            ],
            'options' => [
                'years' => $years,
                'courses' => $courses,
            ],
            'access' => $this->authUrls($authenticatedUser),
            'flash' => session('flash'),
        ]);
    }

    public function show(Request $request, ResearchPaper $researchPaper): Response
    {
        $user = $request->user();
        $authenticatedUser = $user instanceof User ? $user : null;

        abort_unless($this->canViewPaper($researchPaper, $authenticatedUser), 404);

        $hasIntegrityTable = Schema::hasTable('library_research_integrity_reports');
        $relations = ['students:id,first_name,last_name', 'student:id,first_name,last_name', 'course:id,code,title', 'tags'];
        if ($hasIntegrityTable) {
            $relations[] = 'latestIntegrityReport';
        }
        $researchPaper->load($relations);

        return Inertia::render('library/research/show', [
            'paper' => [
                ...$this->summaryPayload($researchPaper),
                'abstract' => $researchPaper->abstract,
                'keywords' => $researchPaper->keywords,
                'contributors' => $researchPaper->contributors,
                'tags' => $researchPaper->tags->pluck('name')->values()->all(),
                'review_status' => $researchPaper->review_status ?? 'approved',
                'review_notes' => $this->isOwnerOrLibrarian($researchPaper, $authenticatedUser) ? $researchPaper->review_notes : null,
                'has_document' => $this->hasAccessibleDocument($researchPaper),
                'document_view_url' => $this->hasAccessibleDocument($researchPaper)
                    ? ($researchPaper->document_path ? route('library.research.document', $researchPaper) : $researchPaper->document_url)
                    : null,
                'citations' => $this->citations->forResearchPaper($researchPaper),
                'related_literature' => $hasIntegrityTable ? ($researchPaper->latestIntegrityReport?->related_literature ?? []) : [],
            ],
            'access' => $this->authUrls($authenticatedUser),
        ]);
    }

    public function document(Request $request, ResearchPaper $researchPaper): HttpResponse
    {
        $user = $request->user();
        $authenticatedUser = $user instanceof User ? $user : null;

        abort_unless($this->canViewPaper($researchPaper, $authenticatedUser), 404);

        $path = $researchPaper->document_path;
        abort_unless(is_string($path) && $path !== '', 404);

        $privateDisk = (string) config('librarysystem.ebooks.disk', 'library');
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

    public function createSubmission(Request $request): Response
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $mySubmissions = ResearchPaper::query()
            ->with(['course:id,code,title'])
            ->where('submitted_by_user_id', $user->id)
            ->orderByDesc('updated_at')
            ->limit(20)
            ->get()
            ->map(fn (ResearchPaper $paper): array => [
                'id' => $paper->id,
                'title' => $paper->title,
                'type' => $paper->type,
                'publication_year' => $paper->publication_year,
                'course' => $paper->course?->code,
                'advisor_name' => $paper->advisor_name,
                'status' => $paper->status,
                'review_status' => $paper->review_status ?? 'pending_review',
                'review_notes' => $paper->review_notes,
                'is_public' => (bool) $paper->is_public,
                'submitted_at' => format_timestamp($paper->created_at),
                'reviewed_at' => format_timestamp($paper->reviewed_at),
                'has_document' => $this->hasAccessibleDocument($paper),
            ])
            ->values();

        $courses = Course::query()
            ->orderBy('code')
            ->get(['id', 'code', 'title'])
            ->map(fn (Course $course): array => [
                'id' => $course->id,
                'label' => $course->code.' — '.$course->title,
            ])
            ->values();

        return Inertia::render('library/research/submit', [
            'submissions' => $mySubmissions,
            'courses' => $courses,
            'flash' => session('flash'),
        ]);
    }

    public function storeSubmission(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $validator = validator($request->all(), [
            'title' => ['required', 'string', 'min:5', 'max:255'],
            'type' => ['required', 'in:capstone,thesis,research'],
            'course_id' => ['nullable', 'integer', 'exists:courses,id'],
            'advisor_name' => ['required', 'string', 'max:255'],
            'contributors' => ['nullable', 'string', 'max:255'],
            'publication_year' => ['required', 'integer', 'min:1990', 'max:'.(now()->year + 1)],
            'abstract' => ['required', 'string', 'min:20'],
            'keywords' => ['nullable', 'string', 'max:500'],
            'document_upload' => ['required', 'file', 'extensions:pdf', 'mimes:pdf', 'mimetypes:application/pdf,application/x-pdf', 'max:51200'],
        ]);

        $validator->after(function (Validator $v) use ($request): void {
            $file = $request->file('document_upload');
            if ($file instanceof UploadedFile && $file->isValid()) {
                $signature = file_get_contents($file->getRealPath(), false, null, 0, 5);
                if ($signature !== '%PDF-') {
                    $v->errors()->add('document_upload', 'The uploaded file must be a valid PDF document.');
                }
            }
        });

        $validated = $validator->validate();

        $document = $request->file('document_upload');
        $disk = (string) config('librarysystem.ebooks.disk', 'library');
        $storedPath = (string) $document->store('library/research/documents', [
            'disk' => $disk,
            'visibility' => 'private',
        ]);

        $student = $this->resolveStudentForUser($user);

        $paper = ResearchPaper::query()->create([
            'school_id' => $user->school_id ?? $student?->school_id,
            'title' => mb_trim((string) $validated['title']),
            'type' => $validated['type'],
            'student_id' => $student?->id,
            'submitted_by_user_id' => $user->id,
            'course_id' => $validated['course_id'] ?? null,
            'advisor_name' => mb_trim((string) $validated['advisor_name']),
            'contributors' => isset($validated['contributors']) && mb_trim((string) $validated['contributors']) !== ''
                ? mb_trim((string) $validated['contributors'])
                : $user->name,
            'publication_year' => (int) $validated['publication_year'],
            'abstract' => mb_trim((string) $validated['abstract']),
            'keywords' => $validated['keywords'] ?? null,
            'document_path' => $storedPath,
            'status' => 'submitted',
            'review_status' => 'pending_review',
            'is_public' => false,
        ]);

        if ($student instanceof Student) {
            $paper->students()->syncWithoutDetaching([$student->id]);
        }

        if (config('librarysystem.research_integrity.auto_scan_on_submit', false) === true
            && Schema::hasTable('library_research_integrity_reports')) {
            AnalyzeResearchPaperIntegrityJob::dispatch($paper->id, $user->id);
        }

        return redirect()
            ->route('library.research.submit.create')
            ->with('flash', [
                'type' => 'success',
                'message' => 'Your research paper has been submitted for advisor and librarian review.',
            ]);
    }

    private function canViewPaper(ResearchPaper $paper, ?User $user): bool
    {
        if ($paper->isPublishedInRepository()) {
            return true;
        }

        return $this->isOwnerOrLibrarian($paper, $user);
    }

    private function isOwnerOrLibrarian(ResearchPaper $paper, ?User $user): bool
    {
        if (! $user instanceof User) {
            return false;
        }

        if ($paper->submitted_by_user_id !== null && (int) $paper->submitted_by_user_id === (int) $user->id) {
            return true;
        }

        return $user->can('view', $paper);
    }

    private function hasAccessibleDocument(ResearchPaper $paper): bool
    {
        return (is_string($paper->document_path) && $paper->document_path !== '')
            || (is_string($paper->document_url) && $paper->document_url !== '');
    }

    /**
     * @return array<string, mixed>
     */
    private function summaryPayload(ResearchPaper $paper): array
    {
        $authors = $paper->students
            ->pluck('full_name')
            ->filter()
            ->values()
            ->all();

        if ($authors === [] && $paper->student) {
            $authors = [$paper->student->full_name];
        }

        if ($authors === [] && filled($paper->contributors)) {
            $authors = array_values(array_filter(array_map('trim', explode(',', (string) $paper->contributors))));
        }

        return [
            'id' => $paper->id,
            'title' => $paper->title,
            'type' => $paper->type,
            'publication_year' => $paper->publication_year,
            'advisor_name' => $paper->advisor_name,
            'authors' => $authors,
            'course_code' => $paper->course?->code,
            'course_title' => $paper->course?->title,
            'abstract_excerpt' => Str::limit(strip_tags((string) $paper->abstract), 220),
            'cover_image_url' => is_string($paper->cover_image_path) && $paper->cover_image_path !== ''
                ? Storage::disk('public')->url($paper->cover_image_path)
                : null,
            'has_document' => $this->hasAccessibleDocument($paper),
        ];
    }

    private function resolveStudentForUser(User $user): ?Student
    {
        if (! class_exists(Student::class) || ! Schema::hasTable('students')) {
            return null;
        }

        if (Schema::hasColumn('students', 'user_id')) {
            $byUser = Student::query()->where('user_id', $user->id)->first();
            if ($byUser instanceof Student) {
                return $byUser;
            }
        }

        if (filled($user->email)) {
            return Student::query()->where('email', $user->email)->first();
        }

        return null;
    }

    /**
     * @return array{is_authenticated: bool, login_url: string, signup_url: string}
     */
    private function authUrls(?User $user): array
    {
        return [
            'is_authenticated' => $user instanceof User,
            'login_url' => Route::has('login') ? route('login') : '/login',
            'signup_url' => Route::has('signup') ? route('signup') : '/signup',
        ];
    }
}
