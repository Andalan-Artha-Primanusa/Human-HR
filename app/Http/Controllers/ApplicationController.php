<?php

namespace App\Http\Controllers;

use App\Models\Job;
use App\Models\User;
use App\Models\Offer;
use App\Models\JobApplication;
use App\Models\McuTemplate;
use App\Models\ApplicationStage;
use App\Models\ApplicationFeedback;
use App\Models\PsychotestAttempt;
use App\Models\PsychotestTest;
use App\Models\CandidateProfile;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Carbon;
use App\Models\Poh;
use App\Models\Site;
use App\Services\MineproRfrService;
use App\Support\UploadPath;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Mail;
use App\Mail\OfferLetterMail;
use App\Mail\McuMail;
use App\Mail\MobilisasiMail;

class ApplicationController extends Controller
{
    /* ================================================================
     * STAGE DEFINITIONS
     * ================================================================ */

    protected array $STAGES = [
        'screening',
        'psychological_test',
        'hr_iv',
        'post_test',
        'user_iv',
        'offer',
        'mcu',
        'mobilisasi',
        'skill_test',
        'finish',
    ];

    protected array $ALIASES_IN = [
        'apply'              => 'screening',
        'applied'            => 'screening',
        'lamaran'            => 'screening',
        'pengajuan berkas'   => 'screening',
        'screening'          => 'screening',
        'screening_cv'       => 'screening',
        'screening-berkas'   => 'screening',
        'screening_berkas'   => 'screening',
        'seleksi_berkas'     => 'screening',
        'psychological_test' => 'psychological_test',
        'psychological-test' => 'psychological_test',
        'psychological test' => 'psychological_test',
        'psychotest'         => 'psychological_test',
        'psikotest'          => 'psychological_test',
        'hr_iv'              => 'hr_iv',
        'hriv'               => 'hr_iv',
        'hrinterview'        => 'hr_iv',
        'hr-interview'       => 'hr_iv',
        'post_test'          => 'post_test',
        'post-test'          => 'post_test',
        'post test'          => 'post_test',
        'user_iv'            => 'user_iv',
        'useriv'             => 'user_iv',
        'userinterview'      => 'user_iv',
        'user-interview'     => 'user_iv',
        'user_trainer_iv'    => 'user_iv',
        'user-trainer'       => 'user_iv',
        'usertrainerinterview' => 'user_iv',
        'trainer_iv'         => 'user_iv',
        'trainerinterview'   => 'user_iv',
        'trainer-interview'  => 'user_iv',
        'offering'           => 'offer',
        'offer'              => 'offer',
        'ol'                 => 'offer',
        'mcu'                => 'mcu',
        'medical_checkup'    => 'mcu',
        'medical check up'   => 'mcu',
        'mobilisasi'         => 'mobilisasi',
        'mobilization'       => 'mobilisasi',
        'mobilisasi_travel'  => 'mobilisasi',
        'mobilisasi travel'  => 'mobilisasi',
        'travel'             => 'mobilisasi',
        'skill_test'         => 'skill_test',
        'skill-test'         => 'skill_test',
        'skill test'         => 'skill_test',
        'ground_test'        => 'skill_test',
        'groundtest'         => 'skill_test',
        'ground-test'        => 'skill_test',
        'finish'             => 'finish',
        'final'              => 'finish',
        'diterima'           => 'finish',
        'hired'              => 'finish',
        'onsite'             => 'finish',
        'on_site'            => 'finish',
        'on-site'            => 'finish',
        'rejected'           => 'finish',
        'not_qualified'      => 'finish',
        'not-qualified'      => 'finish',
        'notqualified'       => 'finish',
        'tidak_lolos'        => 'finish',
    ];

    protected array $PRETTY = [
        'screening'       => 'Screening',
        'psychological_test' => 'Psychological Test',
        'hr_iv'           => 'HR Interview',
        'post_test'       => 'Post Test',
        'user_iv'         => 'User Interview',
        'offer'           => 'Offering Letter (OL)',
        'mcu'             => 'Medical Check Up',
        'mobilisasi'      => 'Mobilisasi (Travel)',
        'skill_test'      => 'Skill Test',
        'finish'          => 'Finish',
    ];

    /**
     * Stage-stage yang boleh dipindah SECARA BEBAS oleh admin/hr/superadmin
     * (yaitu semua stage setelah user_iv)
     */
    protected array $FREE_MOVE_STAGES = [
        'offer',
        'mcu',
        'mobilisasi',
        'skill_test',
        'finish',
    ];

    /** Roles yang boleh melakukan free move */
    protected array $FREE_MOVE_ROLES = ['admin', 'hr', 'superadmin', 'trainer', 'karyawan'];

    protected ?Offer $offerJustCreated = null;


    /* ================================================================
     * PUBLIC ENDPOINTS
     * ================================================================ */

    /** Pelamar: daftar lamaran saya */
    public function index(Request $request, MineproRfrService $mineproRfrService)
    {
        $this->authorize('viewAny', JobApplication::class);
        $apps = JobApplication::query()
            ->select(['id', 'job_id', 'user_id', 'poh_id', 'current_stage', 'overall_status', 'created_at'])
            ->with([
            'job:id,code,title,division,site_id',
            'job.site:id,code,name',
            'user.candidateProfile:id,user_id,nik',
            'poh:id,name',
            'interviews:id,application_id,title,mode,start_at,end_at',
            'offer:id,application_id,status',
        ])
            ->where('user_id', $request->user()->id)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(12);

        $mineproProgressByApplication = $mineproRfrService->progressForApplications($apps->getCollection());
        $apps->getCollection()->each(function (JobApplication $application) use ($mineproProgressByApplication) {
            $progress = $mineproProgressByApplication[$application->getKey()] ?? null;
            $application->setAttribute('minepro_progress', $progress);

            if (! empty($progress['current_stage'])) {
                $application->setAttribute('current_stage', $progress['current_stage']);
            }
        });

        $latestOpenJob = Job::query()
            ->where('status', 'open')
            ->latest('created_at')
            ->first(['id']);

        return view('applications.mine', compact('apps', 'latestOpenJob'));
    }

    /** Pelamar: klik Lamar selalu masuk wizard biodata untuk job baru. */
    public function store(Request $request, Job $job)
    {
        abort_if($job->status !== 'open', 403, 'Job is not open');

        $user = $request->user();

        /** @var CandidateProfile $profile */
        $profile = CandidateProfile::withCount(['trainings', 'employments', 'references'])
            ->firstOrCreate(
                ['user_id' => $user->id],
                ['full_name' => $user->name]
            );

        $already = JobApplication::where('job_id', $job->id)
            ->where('user_id', $user->id)
            ->first();

        if ($already) {
            $missingProfileFields = $profile->missingRequiredForApplication();
            if ($missingProfileFields !== []) {
                return redirect()
                    ->route('candidate.profiles.edit', ['job' => $job->id])
                    ->withErrors([
                        'profile_incomplete' => 'Data profil belum lengkap. Lengkapi semua field wajib sebelum melihat progres lamaran.',
                    ])
                    ->with('missing_profile_fields', $missingProfileFields)
                    ->with('info', 'Lengkapi data profil kamu dulu sebelum melihat progres lamaran.');
            }

            return redirect()
                ->route('applications.mine')
                ->with('info', 'Kamu sudah melamar untuk posisi ini.');
        }

        $missingProfileFields = $profile->missingRequiredForApplication();

        return redirect()
            ->route('candidate.profiles.edit', ['job' => $job->id])
            ->with('missing_profile_fields', $missingProfileFields)
            ->with('info', $missingProfileFields === []
                ? 'Periksa dan submit biodata kamu untuk melamar posisi ini.'
                : 'Lengkapi data profil kamu dulu sebelum melamar posisi ini.');
    }


    /** Pelamar/Admin: detail lamaran */
    public function show(JobApplication $application)
    {
        $this->authorize('view', $application);

        $application->load([
            'job:id,title,division,site_id',
            'job.site:id,code,name',
            'stages.actor:id,name',
            'stages.user:id,name',
            'feedbacks.user:id,name',
            'interviews',
            'offer',
        ]);

        return view('applications.show', compact('application'));
    }

    /** Admin: daftar semua aplikasi + filter */
    public function adminIndex(Request $request)
    {
        $this->authorize('viewAdmin', JobApplication::class);
        $filters = $request->validate([
            'q'     => ['nullable', 'string', 'max:120'],
            'stage' => ['nullable', 'string', 'max:50'],
            'site'  => ['nullable', 'string', 'max:50'],
            'job'   => ['nullable', 'uuid'],
            'poh'   => ['nullable', 'uuid', 'exists:pohs,id'],
            'job_status' => ['nullable', Rule::in(['open', 'not_open'])],
        ]);

        $q    = Str::limit(preg_replace('/[\x00-\x1F\x7F]/u', '', trim((string) ($filters['q'] ?? ''))) ?? '', 120, '');
        $like = $q !== '' ? '%' . addcslashes($q, '\\%_') . '%' : null;
        $stage = $this->normalizeStage($filters['stage'] ?? '');
        $site  = (string) ($filters['site'] ?? '');
        $jobId = (string) ($filters['job'] ?? '');
        $pohId = (string) ($filters['poh'] ?? '');
        $jobStatus = (string) ($filters['job_status'] ?? '');

        $sites = Site::query()
            ->orderBy('code')
            ->pluck('name', 'code');
        $pohs = Poh::query()
            ->orderBy('name')
            ->pluck('name', 'id');

        $jobCards = Job::query()
            ->select(['id', 'code', 'title', 'division', 'site_id', 'status', 'openings', 'created_at'])
            ->with(['site:id,code,name'])
            ->whereHas('applications', function ($q) use ($like, $stage, $site, $pohId) {
                $q->when($like !== null, function ($q) use ($like) {
                    $q->where(function ($w) use ($like) {
                        $w->whereHas('user', fn($u) => $u->where('name', 'like', $like)
                            ->orWhere('email', 'like', $like))
                          ->orWhereHas('job', fn($j) => $j->where('title', 'like', $like)
                              ->orWhere('code', 'like', $like)
                              ->orWhere('division', 'like', $like)
                              ->orWhereHas('site', fn($s) => $s->where('code', 'like', $like)));
                    });
                })
                ->when($stage, fn($q) => $q->where('current_stage', $stage))
                ->when($site, fn($q) => $q->whereHas('job.site', fn($s) => $s->where('code', $site)))
                ->when($pohId, fn($q) => $q->where('poh_id', $pohId));
            })
            ->withCount([
                'applications as applicants_count' => function ($q) use ($like, $stage, $site, $pohId) {
                    $q->when($like !== null, function ($q) use ($like) {
                        $q->where(function ($w) use ($like) {
                            $w->whereHas('user', fn($u) => $u->where('name', 'like', $like)
                                ->orWhere('email', 'like', $like))
                              ->orWhereHas('job', fn($j) => $j->where('title', 'like', $like)
                                  ->orWhere('code', 'like', $like)
                                  ->orWhere('division', 'like', $like)
                                  ->orWhereHas('site', fn($s) => $s->where('code', 'like', $like)));
                        });
                    })
                    ->when($stage, fn($q) => $q->where('current_stage', $stage))
                    ->when($site, fn($q) => $q->whereHas('job.site', fn($s) => $s->where('code', $site)))
                    ->when($pohId, fn($q) => $q->where('poh_id', $pohId));
                },
                'applications as active_count' => function ($q) use ($stage, $site, $pohId) {
                    $q->where('overall_status', 'active')
                        ->when($stage, fn ($q) => $q->where('current_stage', $stage))
                        ->when($site, fn ($q) => $q->whereHas('job.site', fn ($s) => $s->where('code', $site)))
                        ->when($pohId, fn($q) => $q->where('poh_id', $pohId));
                },
                'applications as hired_count' => function ($q) use ($stage, $site, $pohId) {
                    $q->where('overall_status', 'hired')
                        ->when($stage, fn ($q) => $q->where('current_stage', $stage))
                        ->when($site, fn ($q) => $q->whereHas('job.site', fn ($s) => $s->where('code', $site)))
                        ->when($pohId, fn($q) => $q->where('poh_id', $pohId));
                },
                'applications as rejected_count' => function ($q) use ($stage, $site, $pohId) {
                    $q->whereIn('overall_status', ['rejected', 'not_qualified'])
                        ->when($stage, fn ($q) => $q->where('current_stage', $stage))
                        ->when($site, fn($q) => $q->whereHas('job.site', fn($s) => $s->where('code', $site)))
                        ->when($pohId, fn($q) => $q->where('poh_id', $pohId));
                },
            ])
            ->when($site, fn($q) => $q->whereHas('site', fn($s) => $s->where('code', $site)))
            ->when($jobStatus === 'open', fn($q) => $q->where('status', 'open'))
            ->when($jobStatus === 'not_open', fn($q) => $q->where('status', '!=', 'open'))
            ->orderByDesc('applicants_count')
            ->orderByDesc('created_at')
            ->paginate(12, ['*'], 'jobs_page')
            ->withQueryString();

        $selectedJob = $jobId !== ''
            ? Job::query()->with('site:id,code,name')->find($jobId)
            : null;

        $apps = JobApplication::query()
            ->with([
                'job:id,code,title,division,site_id,employment_type',
                'job.site:id,code,name',
                'user:id,name,email',
                'user.candidateProfile:id,user_id,full_name,nik,email,phone,extras',
                'poh:id,name,code',
                'stages.actor:id,name',
                'stages.user:id,name',
            ])
            ->when($like !== null, function ($q) use ($like) {
                $q->where(function ($w) use ($like) {
                    $w->whereHas('user', fn($u) => $u->where('name', 'like', $like))
                      ->orWhereHas('job', fn($j) => $j->where('title', 'like', $like)
                          ->orWhere('division', 'like', $like)
                          ->orWhereHas('site', fn($s) => $s->where('code', 'like', $like)));
                });
            })
            ->when($stage, fn($q) => $q->where('current_stage', $stage))
            ->when($site,  fn($q) => $q->whereHas('job.site', fn($s) => $s->where('code', $site)))
            ->when($pohId, fn($q) => $q->where('poh_id', $pohId))
            ->when($jobStatus === 'open', fn($q) => $q->whereHas('job', fn($j) => $j->where('status', 'open')))
            ->when($jobStatus === 'not_open', fn($q) => $q->whereHas('job', fn($j) => $j->where('status', '!=', 'open')))
            ->when($jobId !== '', fn($q) => $q->where('job_id', $jobId))
            ->orderByRaw("CASE WHEN overall_status IN ('not_qualified', 'rejected') OR current_stage IN ('not_qualified', 'rejected') THEN 1 ELSE 0 END ASC")
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(15)
            ->withQueryString();

        return view('admin.applications.index', compact('apps', 'jobCards', 'selectedJob', 'sites', 'pohs'));
    }

    /** Kanban board */
    public function board(Request $request, MineproRfrService $mineproRfrService)
    {
        $this->authorize('viewAdmin', JobApplication::class);
        $user   = auth()->user();
        $stages = [];
        foreach ($this->STAGES as $s) {
            $stages[$s] = $this->PRETTY[$s] ?? ucfirst(str_replace('_', ' ', $s));
        }

        $query = JobApplication::with([
            'job:id,code,title,division,site_id',
            'job.site:id,code,name',
            'user:id,name,email,role',
            'user.candidateProfile:id,user_id,nik',
            'stages.actor:id,name',
            'stages.user:id,name',
            'feedbacks',
            'interviews',
            'offer',
        ]);

        if (!in_array($user->role, ['admin', 'hr', 'superadmin', 'trainer', 'karyawan'])) {
            $query->where('user_id', $user->id);
        }

        $apps = $query
            ->when($request->filled('job_id'), fn($q) => $q->where('job_id', $request->job_id))
            ->when($request->filled('q'), function ($q) use ($request) {
                $like = '%' . addcslashes(trim($request->q), '\\%_') . '%';
                return $q->where(function ($w) use ($like) {
                    $w->whereHas('user', fn($u) => $u->where('name', 'like', $like))
                      ->orWhereHas('job', fn($j) => $j->where('title', 'like', $like));
                });
            })
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        $mineproStartDate = $this->validDate(
            $request->query('minepro_start_date'),
            now()->startOfMonth()->format('Y-m-d')
        );
        $mineproEndDate = $this->validDate(
            $request->query('minepro_end_date'),
            now()->endOfMonth()->format('Y-m-d')
        );
        $mineproRows = $mineproRfrService->processList($mineproStartDate, $mineproEndDate);
        $mineproMeta = $mineproRfrService->lastProcessMeta();
        $mineproRowsCount = count($mineproRows);
        $mineproByCandidate = collect($mineproRows)
            ->groupBy(fn($row) => $this->mineproProcessKey($row['rfr_ref_id'] ?? '', $row['nik'] ?? ''));
        $onlyStages = collect(explode(',', (string) $request->query('only', '')))
            ->map(fn($s) => $this->normalizeStage($s))
            ->filter()
            ->values()
            ->all();

        foreach ($apps as $app) {
            $key = $this->mineproProcessKey($app->job?->code ?? '', $app->user?->candidateProfile?->nik ?? '');
            $processes = $mineproByCandidate->get($key, collect())->values();

            $app->setAttribute('minepro_processes', $processes->all());
        }

        $matchedApps = $apps->filter(fn($app) => count($app->minepro_processes ?? []) > 0);
        $mineproMatchedApplications = $matchedApps->count();
        $mineproCards = $matchedApps
            ->flatMap(function ($app) {
                return collect($app->minepro_processes ?? [])
                    ->filter(fn($process) => filled($process['stage'] ?? null))
                    ->map(function ($process) use ($app) {
                        $integrationStage = $this->normalizeStage($process['stage'] ?? null);
                        if (! $integrationStage) {
                            return null;
                        }

                        // Tetap gunakan data Minepro sebagai sumber proses. Namun,
                        // bila HR sudah memindahkan lamaran secara lokal ke User
                        // Interview, tampilkan kartu di kolom User Interview juga.
                        // Ini hanya mengatur pengelompokan tampilan Kanban dan tidak
                        // mengubah data atau proses integrasi Minepro.
                        $localStage = $this->normalizeStage($app->current_stage ?? null);
                        $stage = in_array($localStage, ['hr_iv', 'user_iv'], true)
                            ? $localStage
                            : $integrationStage;

                        $processApp = clone $app;
                        $processApp->setAttribute('minepro_current_process', $process);
                        $processApp->setAttribute('minepro_stage', $stage);
                        $processApp->setAttribute('minepro_integrated_stage', $integrationStage);

                        return $processApp;
                    })
                    ->filter();
            })
            ->values();
        $mineproMatchedProcessRows = $mineproCards->count();
        $mineproMatchedStageCounts = $mineproCards
            ->countBy('minepro_stage')
            ->all();

        // Sertakan lamaran yang berasal langsung dari Karir Andalan meskipun
        // belum memiliki pasangan proses di Minepro.
        $directKarirCards = $apps
            ->filter(fn($app) => ! collect($app->minepro_processes ?? [])
                ->contains(fn($process) => $this->normalizeStage($process['stage'] ?? null) !== null))
            ->map(function ($app) {
                $localStage = $this->normalizeStage($app->current_stage ?? null) ?: 'screening';
                $app->setAttribute('minepro_current_process', null);
                $app->setAttribute('minepro_stage', $localStage);
                $app->setAttribute('minepro_integrated_stage', null);
                $app->setAttribute('board_source', 'karir');
                return $app;
            })
            ->values();

        $mineproCards->each(fn($app) => $app->setAttribute('board_source', 'minepro'));
        $apps = $mineproCards->concat($directKarirCards)->values();
        $apps = $apps
            ->when($onlyStages !== [], fn($items) => $items->filter(fn($app) => in_array($app->minepro_stage, $onlyStages, true)))
            ->values();

        $grouped = collect($stages)->mapWithKeys(fn($label, $key) => [$key => collect()]);
        foreach ($apps as $a) {
            $key = $this->normalizeStage($a->minepro_stage) ?: 'screening';
            if (!array_key_exists($key, $stages)) $key = 'screening';
            $grouped[$key]->push($a);
        }

        $pohs = Poh::all(['id', 'name']);
        $sites = Site::all(['id', 'code', 'name']);
        $mcuTemplate = McuTemplate::where('is_active', true)->first() ?: McuTemplate::first();

        return view('admin.applications.board', compact('stages', 'grouped', 'pohs', 'sites', 'mcuTemplate', 'mineproStartDate', 'mineproEndDate', 'mineproRowsCount', 'mineproMatchedApplications', 'mineproMatchedProcessRows', 'mineproMatchedStageCounts', 'mineproMeta'));
    }

    private function validDate(mixed $date, string $fallback): string
    {
        return is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)
            ? $date
            : $fallback;
    }

    private function mineproProcessKey(string $rfrRefId, string $nik): string
    {
        return strtoupper(trim($rfrRefId)) . '|' . preg_replace('/\D+/', '', $nik);
    }

    /**
     * ================================================================
     * FEEDBACK STORE (AJAX)
     * Endpoint: POST /admin/applications/feedback
     * Dipakai oleh modal "Isi Feedback" di kanban
     * ================================================================
     */
    public function storeFeedback(Request $request)
    {
        $validated = $request->validate([
            'application_id' => ['required', 'uuid', 'exists:job_applications,id'],
            'stage_key'      => ['required', 'string'],
            'role'           => ['required', 'in:hr,karyawan,trainer,pelamar'],
            'feedback'       => ['required', 'string', 'max:2000'],
            'approve'        => ['required', 'in:yes,no'],
        ]);

        $application = JobApplication::findOrFail($validated['application_id']);
        $this->authorize('giveFeedback', $application);

        /** @var \App\Models\User $actor */
        $actor = auth()->user();

        // Validasi: hanya HR/admin/superadmin boleh simpan feedback HR
        if ($validated['role'] === 'hr' && !in_array($actor->role, ['admin', 'hr', 'superadmin', 'trainer', 'karyawan'])) {
            abort(403, 'Hanya HR, Admin, Superadmin, Trainer, atau Karyawan yang dapat mengisi feedback HR.');
        }

        $feedback = DB::transaction(function () use ($validated, $actor) {
            $fb = ApplicationFeedback::updateOrCreate(
                [
                    'application_id' => $validated['application_id'],
                    'stage_key'      => $validated['stage_key'],
                    'role'           => $validated['role'],
                    'user_id'        => $actor->id,
                ],
                [
                    'feedback'       => $validated['feedback'],
                    'approve'        => $validated['approve'],
                ]
            );

            // Mirror ke kolom langsung di job_applications untuk kompatibilitas backward
            /** @var JobApplication $app */
            $app = JobApplication::find($validated['application_id']);
            if ($app) {
                if ($validated['role'] === 'hr') {
                    $app->feedback_hr  = $validated['feedback'];
                    $app->approve_hr   = $validated['approve'];
                    $app->save();
                } elseif ($validated['role'] === 'pelamar') {
                    $app->feedback_employee  = $validated['feedback'];
                    $app->approve_employee   = $validated['approve'];
                    $app->save();
                } elseif ($validated['role'] === 'karyawan') {
                    $app->feedback_user  = $validated['feedback'];
                    $app->approve_user   = $validated['approve'];
                    $app->save();
                } elseif ($validated['role'] === 'trainer') {
                    $app->feedback_trainer  = $validated['feedback'];
                    $app->approve_trainer   = $validated['approve'];
                    $app->save();
                }
            }

            return $fb;
        });

        return response()->json([
            'ok'       => true,
            'feedback' => $feedback->only(['id', 'role', 'feedback', 'approve']),
        ]);
    }

    public function deleteFeedback(Request $request)
    {
        $validated = $request->validate([
            'application_id' => ['required', 'uuid', 'exists:job_applications,id'],
            'role'           => ['required', 'in:hr,karyawan,trainer,pelamar'],
        ]);

        $actor = auth()->user();
        if ($validated['role'] === 'hr' && !in_array($actor->role, ['admin', 'hr', 'superadmin', 'trainer', 'karyawan'])) {
            abort(403, 'Hanya HR, Admin, Superadmin, Trainer, atau Karyawan yang dapat menghapus feedback HR.');
        }

        DB::transaction(function () use ($validated) {
            ApplicationFeedback::where('application_id', $validated['application_id'])
                ->where('role', $validated['role'])
                ->delete();

            $app = JobApplication::find($validated['application_id']);
            if ($app) {
                if ($validated['role'] === 'hr') {
                    $app->feedback_hr  = null;
                    $app->approve_hr   = null;
                } elseif ($validated['role'] === 'pelamar') {
                    $app->feedback_employee  = null;
                    $app->approve_employee   = null;
                } elseif ($validated['role'] === 'karyawan') {
                    $app->feedback_user  = null;
                    $app->approve_user   = null;
                } elseif ($validated['role'] === 'trainer') {
                    $app->feedback_trainer  = null;
                    $app->approve_trainer   = null;
                }
                $app->save();
            }
        });

        return response()->json(['ok' => true]);
    }

    /**
     * ================================================================
     * MOVE STAGE via POST form (tombol/form)
     * ================================================================
     */
    public function moveStage(Request $request, JobApplication $application)
    {
        $this->authorize('update', $application);
        [$to, $status, $note, $score] = $this->validateMove($request, $application);
        $this->guardCompleteProfileBeforeStageMove($request, $application, $to);
        $attempt = $this->applyTransition($application, $to, $status, $note, $score);
        return $this->redirectAfterMove($request, $application, $to, $attempt);
    }

    /** Toggle candidate disposition from the applications list. */
    public function updateDisposition(Request $request, JobApplication $application)
    {
        $this->authorize('update', $application);
        $data = $request->validate(['action' => ['required', 'in:not_continued,continue,withdraw,unwithdraw']]);
        $action = $data['action'];
        $profile = $application->user?->candidateProfile;
        $extras = is_array($profile?->extras) ? $profile->extras : [];

        if ($action === 'not_continued') {
            $application->update(['current_stage' => 'not_qualified', 'overall_status' => 'not_qualified']);
            unset($extras['withdrawn'], $extras['withdrawn_at']);
            $extras['not_continued'] = true;
            $extras['not_continued_at'] = now()->toISOString();
        } elseif ($action === 'continue') {
            $application->update(['current_stage' => 'screening', 'overall_status' => 'active']);
            unset($extras['not_continued'], $extras['not_continued_at'], $extras['withdrawn'], $extras['withdrawn_at']);
        } elseif ($action === 'withdraw') {
            if ($application->overall_status === 'not_qualified') {
                $application->update(['current_stage' => 'screening', 'overall_status' => 'active']);
            }
            unset($extras['not_continued'], $extras['not_continued_at']);
            $extras['withdrawn'] = true;
            $extras['withdrawn_at'] = now()->toISOString();
        } else {
            unset($extras['withdrawn'], $extras['withdrawn_at']);
        }

        if ($profile) {
            $profile->forceFill(['extras' => $extras])->save();
        }

        return back()->with('success', match ($action) {
            'not_continued' => 'Kandidat ditandai sebagai Tidak Dilanjutkan.',
            'continue' => 'Kandidat dikembalikan menjadi Lanjutkan.',
            'withdraw' => 'Kandidat ditandai sebagai Withdraw.',
            default => 'Status Withdraw kandidat dibatalkan.',
        });
    }

    /** Permanently remove an application and its application-owned files. */
    public function destroy(Request $request, JobApplication $application)
    {
        $this->authorize('delete', $application);

        $paths = $application->attachments()->pluck('path')->filter()->all();
        $offer = $application->offer()->first();
        if ($offer?->signed_path) {
            $paths[] = $offer->signed_path;
        }

        $profile = $application->user?->candidateProfile;
        $isLastApplication = $profile
            && ! JobApplication::query()
                ->where('user_id', $application->user_id)
                ->where('id', '!=', $application->getKey())
                ->exists();
        if ($isLastApplication) {
            if ($profile->cv_path) {
                $paths[] = $profile->cv_path;
            }
            $paths = array_merge($paths, $profile->attachments()->pluck('path')->filter()->all());
        }

        DB::transaction(function () use ($application, $offer, $profile, $isLastApplication) {
            $application->attachments()->delete();
            $offer?->delete();
            $application->delete();
            if ($isLastApplication && $profile) {
                $profile->attachments()->delete();
                $profile->forceFill(['cv_path' => null])->save();
            }
        });

        foreach (array_unique($paths) as $path) {
            if (is_string($path) && $path !== '' && Storage::disk('public')->exists($path)) {
                Storage::disk('public')->delete($path);
            }
        }

        return back()->with('success', 'Lamaran dan file terkait berhasil dihapus.');
    }

    /** Permanently remove every application belonging to a job. */
    public function destroyForJob(Request $request, Job $job)
    {
        abort_unless($request->user()?->hasRole(['admin', 'hr', 'superadmin']), 403);

        $applications = JobApplication::query()
            ->where('job_id', $job->id)
            ->with(['attachments', 'offer'])
            ->get();
        $paths = [];

        DB::transaction(function () use ($applications, &$paths) {
            foreach ($applications as $application) {
                foreach ($application->attachments as $attachment) {
                    if ($attachment->path) $paths[] = $attachment->path;
                }
                if ($application->offer?->signed_path) $paths[] = $application->offer->signed_path;
                $application->attachments()->delete();
                $application->offer?->delete();
                $application->delete();
            }
        });

        foreach (array_unique($paths) as $path) {
            if (is_string($path) && $path !== '' && Storage::disk('public')->exists($path)) {
                Storage::disk('public')->delete($path);
            }
        }

        return back()->with('success', $applications->count() . ' lamaran dan file terkait berhasil dihapus.');
    }

    /**
     * ================================================================
     * MOVE STAGE via AJAX (Kanban drag & drop, free move dropdown)
     * Endpoint: POST /admin/applications/board/move?id={uuid}
     * ================================================================
     */
    public function moveStageAjax(Request $request)
    {
        $request->validate([
            'id' => ['required', 'uuid', 'exists:job_applications,id'],
        ]);

        /** @var JobApplication $application */
        $application = JobApplication::with(['job.manpowerRequirement'])->findOrFail($request->input('id'));

        $actor = auth()->user();

        // Cek apakah ini adalah FREE MOVE (setelah user_iv)
        $toRaw    = $request->input('to') ?? $request->input('to_stage');
        $toStage  = $this->normalizeStage($toRaw) ?: 'screening';
        $fromStage = $this->normalizeStage($request->input('from_stage')) ?: $application->current_stage;

        $isFreeMoveAllowed = $this->canFreeMoveFrom($fromStage, $actor->role ?? '');

        // Jika bukan free move, validasi normal
        if (!$isFreeMoveAllowed) {
            [$to, $status, $note, $score] = $this->validateMove($request, $application);
        } else {
            // Free move: validasi minimal
            $to     = $toStage;
            $status = $request->input('status', 'pending');
            $note   = $request->input('note');
            $score  = $request->input('score') ? (float) $request->input('score') : null;
        }

        $this->guardCompleteProfileBeforeStageMove($request, $application, $to);

        $attempt = $this->applyTransition($application, $to, $status, $note, $score);

        return response()->json([
            'ok'       => true,
            'moved_to' => $to,
            'id'       => $application->id,
            'attempt'  => $attempt?->id ?? null,
        ]);
    }


    /* ================================================================
     * HELPERS
     * ================================================================ */

    /**
     * Apakah perpindahan dari $fromStage termasuk "free move"
     * yang diperbolehkan untuk role tertentu?
     *
     * Free move aktif jika:
     * 1. User adalah admin/hr/superadmin
     * 2. Stage asal SUDAH MELEWATI user_iv (index > index user_iv)
     *    ATAU stage asal sendiri adalah user_iv
     */
    protected function canFreeMoveFrom(string $fromStage, string $role): bool
    {
        if (!in_array($role, $this->FREE_MOVE_ROLES)) {
            return false;
        }

        $trainerIdx = $this->stageIndex('user_iv');
        $fromIdx    = $this->stageIndex($fromStage);

        // Boleh free move jika dari user_iv ke atas
        return $fromIdx !== -1 && $fromIdx >= $trainerIdx;
    }

    protected function guardCompleteProfileBeforeStageMove(Request $request, JobApplication $application, string $to): void
    {
        $from = $this->normalizeStage($application->current_stage) ?: $application->current_stage;
        $to = $this->normalizeStage($to) ?: $to;

        if ($to === $from) {
            return;
        }

        $profile = $application->user?->candidateProfile()
            ->withCount(['trainings', 'employments', 'references'])
            ->first();

        $missing = $profile
            ? $profile->missingRequiredForApplication()
            : ['Profil kandidat'];

        if ($missing === []) {
            return;
        }

        $message = 'Profil kandidat belum lengkap. Kandidat wajib melengkapi data berikut sebelum lanjut stage: '
            . implode(', ', $missing);

        if ($request->expectsJson() || $request->ajax()) {
            abort(response()->json([
                'ok' => false,
                'message' => $message,
                'missing_profile_fields' => $missing,
            ], 422));
        }

        throw \Illuminate\Validation\ValidationException::withMessages([
            'profile_incomplete' => $message,
        ]);
    }

    protected function normalizeStage(?string $s): ?string
    {
        if (!$s) return null;
        $key = strtolower(trim($s));
        return $this->ALIASES_IN[$key] ?? (in_array($key, $this->STAGES, true) ? $key : null);
    }

    protected function stageIndex(string $s): int
    {
        $idx = array_search($s, $this->STAGES, true);
        return $idx === false ? -1 : $idx;
    }

    protected function isBackwardBeforeOffer(string $from, string $to): bool
    {
        $offerIdx = $this->stageIndex('offer');
        $fromIdx  = $this->stageIndex($from);
        $toIdx    = $this->stageIndex($to);
        if ($offerIdx < 0 || $fromIdx < 0 || $toIdx < 0) return false;
        return $toIdx < $offerIdx && $fromIdx >= $offerIdx;
    }

    protected function purgeOffer(JobApplication $application): void
    {
        $offer = $application->offer()->first();
        if (!$offer) return;
        $this->purgeOfferFiles($offer);
        $offer->delete();
    }

    protected function purgeOfferFiles(Offer $offer): void
    {
        $paths = [];
        if (!empty($offer->file_path)) $paths[] = $offer->file_path;
        $meta  = is_array($offer->meta ?? null) ? $offer->meta : [];
        if (!empty($meta['pdf_path'])) $paths[] = $meta['pdf_path'];
        foreach ($paths as $p) {
            if (Storage::disk('public')->exists($p)) {
                Storage::disk('public')->delete($p);
            }
        }
    }

    /**
     * Validasi input perpindahan stage.
     * Untuk FREE MOVE, validasi ini di-skip (lihat moveStageAjax).
     *
     * @return array{string,string,?string,?float}
     */
    protected function validateMove(Request $request, ?JobApplication $application = null): array
    {
        $allowedStages = array_unique(array_merge($this->STAGES, array_keys($this->ALIASES_IN), array_values($this->ALIASES_IN)));
        $allowedStatus = ['pending', 'passed', 'failed', 'no-show', 'reschedule'];

        $toRaw = $request->input('to') ?? $request->input('to_stage');

        $validated = $request->validate([
            'to'               => ['nullable', Rule::in($allowedStages)],
            'to_stage'         => ['nullable', Rule::in($allowedStages)],
            'status'           => ['nullable', Rule::in($allowedStatus)],
            'note'             => ['nullable', 'string'],
            'score'            => ['nullable', 'numeric'],
            'feedback_hr'      => ['nullable', 'string'],
            'approve_hr'       => ['nullable', 'in:yes,no'],
            'feedback_trainer' => ['nullable', 'string'],
            'approve_trainer'  => ['nullable', 'in:yes,no'],
            'feedback_user'    => ['nullable', 'string'],
            'approve_user'     => ['nullable', 'in:yes,no'],
        ]);

        $to     = $this->normalizeStage($toRaw) ?: 'screening';
        $status = $validated['status'] ?? 'pending';
        $note   = $validated['note']   ?? null;
        $score  = isset($validated['score']) ? (float) $validated['score'] : null;

        $fromStage = $this->normalizeStage($request->input('from_stage'))
               ?? $this->normalizeStage($request->input('from'))
               ?? $this->normalizeStage($application?->current_stage)
               ?? $application?->current_stage;

        // Wajib feedback HR saat pindah dari hr_iv
        if (
            $fromStage === 'hr_iv'
            && $to !== 'hr_iv'
            && in_array(auth()->user()?->role, ['admin', 'hr', 'superadmin', 'trainer', 'karyawan'])
        ) {
            $feedback = $validated['feedback_hr'] ?? $application->feedback_hr;
            $approve = $validated['approve_hr'] ?? $application->approve_hr;
            if (empty($feedback) || ($approve === null)) {
                abort(422, 'HR wajib mengisi feedback dan setuju/tidak setuju sebelum lanjut dari HR Interview.');
            }
        }

        // Wajib feedback trainer (jika role trainer)
        if (
            in_array($to, ['user_iv'], true)
            && auth()->user()?->role === 'trainer'
        ) {
            if (empty($validated['feedback_trainer']) || ($validated['approve_trainer'] ?? null) === null) {
                abort(422, 'Trainer wajib mengisi feedback dan setuju/tidak setuju sebelum lanjut.');
            }
        }

        // Wajib feedback karyawan (jika role karyawan, pindah dari post_test ke user_iv)
        if (
            $fromStage === 'post_test'
            && $to === 'user_iv'
            && auth()->user()?->role === 'karyawan'
        ) {
            if (empty($validated['feedback_user']) || ($validated['approve_user'] ?? null) === null) {
                abort(422, 'User wajib mengisi feedback dan setuju/tidak setuju sebelum lanjut.');
            }
        }

        return [$to, $status, $note, $score];
    }

    /**
     * Terapkan perpindahan stage (atomic transaction).
     * Return: PsychotestAttempt jika dibuat, selain itu null.
     */
    protected function applyTransition(
        JobApplication $application,
        string $to,
        string $status = 'pending',
        ?string $note = null,
        ?float $score = null
    ) {
        $attempt  = null;
        $userId   = Auth::id();
        $actorUser = Auth::user();
        $actor    = $actorUser?->name ?? 'System';

        DB::transaction(function () use ($application, $to, $status, $note, $score, &$attempt, $userId, $actor, $actorUser) {
            $from        = $this->normalizeStage($application->current_stage) ?: $application->current_stage;
            $prevOverall = $application->overall_status;

            // Jika mundur sebelum 'offer', hapus Offer + file
            if ($this->isBackwardBeforeOffer($from, $to)) {
                $this->purgeOffer($application);
                $this->offerJustCreated = null;
            }

            // Timeline entry
            ApplicationStage::create([
                'application_id' => $application->id,
                'stage_key'      => $to,
                'status'         => $status ?: 'pending',
                'score'          => $score,
                'payload'        => ['note' => $note],
                'acted_by'       => $userId,
                'user_id'        => $userId,
                'notes'          => $note,
            ]);

            // Simpan feedback HR jika dari hr_iv
            if (
                $from === 'hr_iv'
                && $to !== 'hr_iv'
                && in_array($actorUser?->role, ['admin', 'hr', 'superadmin'])
                && (request('feedback_hr') !== null || request('approve_hr') !== null)
            ) {
                $application->feedback_hr = request('feedback_hr');
                $application->approve_hr  = request('approve_hr');
                $application->save();

                ApplicationFeedback::firstOrCreate(
                    [
                        'application_id' => $application->id,
                        'stage_key'      => 'hr_iv',
                        'role'           => 'hr',
                        'user_id'        => $userId,
                    ],
                    [
                        'feedback' => request('feedback_hr'),
                        'approve'  => request('approve_hr'),
                    ]
                );
            }

            // Simpan feedback Pelamar (Employee)
            if (
                $actorUser?->role === 'pelamar'
                && (request('feedback_user') !== null || request('approve_user') !== null)
            ) {
                $application->feedback_employee = request('feedback_user');
                $application->approve_employee  = request('approve_user');
                $application->save();

                ApplicationFeedback::firstOrCreate(
                    [
                        'application_id' => $application->id,
                        'stage_key'      => $from,
                        'role'           => 'pelamar',
                        'user_id'        => $userId,
                    ],
                    [
                        'feedback' => request('feedback_user'),
                        'approve'  => request('approve_user'),
                    ]
                );
            }

            // Simpan feedback Karyawan (User)
            if (
                $actorUser?->role === 'karyawan'
                && (request('feedback_user') !== null || request('approve_user') !== null)
            ) {
                $application->feedback_user = request('feedback_user');
                $application->approve_user  = request('approve_user');
                $application->save();

                ApplicationFeedback::firstOrCreate(
                    [
                        'application_id' => $application->id,
                        'stage_key'      => $from,
                        'role'           => 'karyawan',
                        'user_id'        => $userId,
                    ],
                    [
                        'feedback' => request('feedback_user'),
                        'approve'  => request('approve_user'),
                    ]
                );
            }

            // Simpan feedback Trainer
            if (
                $actorUser?->role === 'trainer'
                && (request('feedback_trainer') !== null || request('approve_trainer') !== null)
            ) {
                $application->feedback_trainer = request('feedback_trainer');
                $application->approve_trainer  = request('approve_trainer');
                $application->save();

                ApplicationFeedback::firstOrCreate(
                    [
                        'application_id' => $application->id,
                        'stage_key'      => $from,
                        'role'           => 'trainer',
                        'user_id'        => $userId,
                    ],
                    [
                        'feedback' => request('feedback_trainer'),
                        'approve'  => request('approve_trainer'),
                    ]
                );
            }

            // Update stage
            $application->update(['current_stage' => $to]);

            // Buat/ambil Offer saat masuk ke Offering Letter atau Finish
            if (in_array($to, ['offer', 'finish'], true)) {
                $existing = $application->offer()->first();
                if (!$existing) {
                    $job   = $application->job()->with(['site:id,code'])->first();
                    $gross = (float) ($job->default_gross      ?? 0);
                    $allow = (float) ($job->default_allowance  ?? 0);

                    $existing = $application->offer()->create([
                        'status'        => 'draft',
                        'salary'        => ['gross' => $gross, 'allowance' => $allow],
                        'body_template' => null,
                        'meta'          => [
                            'job_title' => $job?->title,
                            'site_code' => $job?->site?->code,
                        ],
                    ]);
                    // Email dikirim secara manual melalui tombol di Kanban
                }
                $this->offerJustCreated = $existing;
            }

            // MCU Notifikasi
            // Email MCU dikirim secara manual melalui tombol di Kanban

            // Overall status & headcount
            if ($to === 'finish') {
                $job = $application->job()->with('manpowerRequirement', 'site:id,code', 'company:id,code')->first();
                if ($job && $job->manpowerRequirement) {
                    $job->manpowerRequirement->increment('filled_headcount');
                }
                // Close the job immediately once there is at least one hired candidate.
                $job?->update(['status' => 'closed']);
                $application->update(['overall_status' => 'hired']);

                // Auto-generate NIK
                $user = User::find($application->user_id);
                if ($user && empty($user->id_employe)) {
                    $nik   = $this->makeNik($job, 1);
                    $tries = 0;
                    while (User::where('id_employe', $nik)->exists() && $tries < 5) {
                        $nik = $this->makeNik($job, 1);
                        $tries++;
                    }
                    $user->forceFill(['id_employe' => $nik])->save();
                }
            } else {
                if ($application->overall_status !== 'active') {
                    $application->update(['overall_status' => 'active']);
                }
            }

            // Auto-buat attempt psychological test
            if ($to === 'psychological_test') {
                $test = PsychotestTest::where('is_active', true)->latest('updated_at')->first();
                if (!$test) {
                    $test = PsychotestTest::create([
                        'name'             => 'Tes Dasar (Auto)',
                        'duration_minutes' => 20,
                        'scoring'          => ['pass_ratio' => 0.6],
                        'is_active'        => true,
                    ]);
                }
                $attempt = PsychotestAttempt::where('application_id', $application->id)
                    ->where('test_id', $test->id)
                    ->first();
                if (!$attempt) {
                    $attempt = PsychotestAttempt::create([
                        'application_id' => $application->id,
                        'test_id'        => $test->id,
                        'user_id'        => $application->user_id,
                        'attempt_no'     => 1,
                        'status'         => 'pending',
                        'is_active'      => true,
                        'started_at'     => null,
                        'submitted_at'   => null,
                        'expires_at'     => now()->addDays(3),
                        'score'          => null,
                        'meta'           => ['note' => 'auto-created on psychological test stage move'],
                    ]);
                }
            }

            // Notifikasi ke pelamar
            $appReload  = $application->fresh(['job:id,title', 'user:id,name']);
            $jobTitle   = $appReload->job?->title ?? 'ΓÇö';
            $toPretty   = $this->PRETTY[$to]   ?? strtoupper($to);
            $fromPretty = $from ? ($this->PRETTY[$from] ?? strtoupper($from)) : null;

            $title = 'Perubahan Proses Lamaran';
            if ($appReload->overall_status === 'hired' && $prevOverall !== 'hired') {
                $body = "Selamat! Status lamaran kamu untuk posisi \"{$jobTitle}\" sudah masuk tahap Finish.";
            } else {
                $stagePart = $fromPretty ? "{$fromPretty} ΓåÆ {$toPretty}" : $toPretty;
                $body = "Tahap lamaran kamu untuk posisi \"{$jobTitle}\" diperbarui menjadi: {$stagePart}.";
            }

            DatabaseNotification::create([
                'id'             => (string) Str::uuid(),
                'type'           => 'app:application.stage_changed',
                'notifiable_type' => User::class,
                'notifiable_id'  => $appReload->user_id,
                'data'           => [
                    'title'            => $title,
                    'body'             => $body,
                    'job_title'        => $jobTitle,
                    'application_id'   => $appReload->id,
                    'job_id'           => $appReload->job_id,
                    'stage_from'       => $from,
                    'stage_to'         => $to,
                    'stage_from_label' => $fromPretty,
                    'stage_to_label'   => $toPretty,
                    'overall_status'   => $appReload->overall_status,
                    'status_label'     => strtoupper($appReload->overall_status ?? 'ACTIVE'),
                    'actor_id'         => $userId,
                    'actor_name'       => $actor,
                    'note'             => $note,
                    'score'            => $score,
                    'when_wib'         => Carbon::now('Asia/Jakarta')->format('d M Y, H:i') . ' WIB',
                    'url'              => route('applications.mine'),
                ],
                'read_at'    => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        return $attempt;
    }

    protected function redirectAfterMove(Request $request, JobApplication $application, string $to, $attempt = null)
    {
        if ($request->expectsJson()) {
            return response()->json(['ok' => true, 'moved_to' => $to, 'id' => $application->id]);
        }

        $isOwner = $request->user() && (string) $request->user()->id === (string) $application->user_id;
        $returnTo = (string) $request->input('return_to', '');
        $stayOnPage = $request->has('stay_on_page')
            ? $request->boolean('stay_on_page')
            : $returnTo !== '';
        // Form detail kandidat juga dapat meminta kembali ke daftar Applications.
        // Batasi tetap ke URL internal admin agar tidak menjadi open redirect.
        $adminPrefix = rtrim(url('/admin/'), '/') . '/';
        if ($stayOnPage && $returnTo !== '' && str_starts_with($returnTo, $adminPrefix)) {
            return redirect()->to($returnTo)->with('ok', 'Stage dipindah ke ' . strtoupper($this->PRETTY[$to] ?? $to) . '.');
        }

        switch ($to) {
            case 'psychological_test':
                if ($isOwner && $attempt) {
                    return redirect()->route('psychotest.show', $attempt)->with('ok', 'Silakan mulai Psychological Test.');
                }
                return redirect()->route('admin.psychotests.index', ['focus' => $application->id])->with('ok', 'Stage dipindah ke PSYCHOLOGICAL TEST.');

            case 'hr_iv':
            case 'post_test':
            case 'user_iv':
                if (auth()->user() && in_array(auth()->user()->role, ['karyawan', 'trainer'])) {
                    return redirect()->route('kanban.mine')->with('ok', 'Feedback berhasil, stage dipindah ke ' . strtoupper($this->PRETTY[$to] ?? $to) . '.');
                }
                return redirect()->route('admin.interviews.index', ['focus' => $application->id])->with('ok', 'Stage dipindah ke ' . strtoupper($this->PRETTY[$to] ?? $to) . '.');

            case 'offer': {
                $offer = $this->offerJustCreated ?: $application->offer()->first();
                if ($offer) {
                    return redirect()->route('admin.offers.pdf', $offer)->with('ok', 'Stage dipindah ke OL. Menampilkan Offering Letter.');
                }
                return redirect()->route('admin.offers.index', ['focus' => $application->id])->with('ok', 'Stage dipindah ke OL.');
            }

            case 'mcu':
            case 'mobilisasi':
            case 'skill_test':
                return redirect()->route('admin.applications.index', ['focus' => $application->id])->with('ok', 'Stage dipindah ke ' . strtoupper($this->PRETTY[$to] ?? $to) . '.');

            case 'finish': {
                $offer = $this->offerJustCreated ?: $application->offer()->first();
                if ($offer) {
                    return redirect()->route('admin.offers.pdf', $offer)->with('ok', 'Stage dipindah ke FINISH. Menampilkan Offering Letter.');
                }
                return redirect()->route('admin.applications.index', ['focus' => $application->id])->with('ok', 'Stage dipindah ke FINISH.');
            }

            default:
                return redirect()->back(303)->with('ok', 'Stage dipindah ke: ' . strtoupper($this->PRETTY[$to] ?? $to));
        }
    }


    /* ================================================================
     * NIK GENERATOR
     * ================================================================ */

    protected function makeNik(Job $job, int $algo = 1): string
    {
        $companyRaw = strtoupper(preg_replace('/[^A-Z0-9]/', '', (string) ($job->company?->code ?? '')) ?? '');
        $company3   = str_pad(substr($companyRaw, 0, 3), 3, 'X');

        $siteCodeRaw = strtoupper(preg_replace('/[^A-Z0-9]/', '', (string) ($job->site?->code ?? '')) ?? '');
        $siteMap     = ['HO' => '01', 'BGG' => '02', 'SBS' => '03', 'DBK' => '04', 'POS' => '05', 'IBP' => '06'];
        $site2       = preg_match('/^\d{2}$/', $siteCodeRaw) ? $siteCodeRaw : ($siteMap[$siteCodeRaw] ?? '00');

        $yy = now()->format('y');
        $mm = now()->format('m');

        $maxSeq = 0;
        User::query()
            ->select(['id', 'id_employe'])
            ->whereNotNull('id_employe')
            ->orderBy('id')
            ->chunkById(1000, function ($users) use (&$maxSeq, $yy) {
                foreach ($users as $user) {
                    $nik = $user->id_employe;
                    if (!is_string($nik)) continue;
                    if (preg_match('/^[A-Z0-9]{3}\d{2}(\d{2})\d{2}(\d{5})$/', $nik, $m) !== 1) continue;
                    if (($m[1] ?? '') !== $yy) continue;
                    $seq = (int) ($m[2] ?? 0);
                    if ($seq > $maxSeq) $maxSeq = $seq;
                }
            }, 'id');

        $nextSeq = str_pad((string) ($maxSeq + 1), 5, '0', STR_PAD_LEFT);
        return "{$company3}{$site2}{$yy}{$mm}{$nextSeq}";
    }

    /**
     * Send Offer Email with customizable body and salary.
     */
    public function sendOfferEmail(Request $request, JobApplication $application)
    {
        \Log::info("sendOfferEmail started for app: {$application->id}");
        $this->authorize('sendOffer', $application);

        try {
            $data = $request->validate([
                'gross' => 'required|numeric|min:0',
                'allowance' => 'required|numeric|min:0',
                'email_body' => 'required|string',
                'ol_file' => 'nullable|file|mimes:pdf|max:1024',
                'doc_no'          => 'nullable|string',
                'grade_level'     => 'nullable|string',
                'poh'             => 'nullable|string',
                'lokasi'          => 'nullable|string',
                'contract_status' => 'nullable|string',
                'join_date'       => 'nullable', 
                'working_hours'   => 'nullable|string',
                'working_schedule'=> 'nullable|string',
                'meals_allowance' => 'nullable|string',
                'overtime'        => 'nullable|string',
                'tax_borne_by'    => 'nullable|string',
                'deductions'      => 'nullable|string',
                'signer_name'     => 'nullable|string',
                'signer_title'    => 'nullable|string',
                'company'         => 'nullable|string',
                'footer_code'     => 'nullable|string',
                'footer_version'  => 'nullable|string',
                'footer_page_text'=> 'nullable|string',
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            \Log::error("Validation failed for sendOfferEmail: " . json_encode($e->errors()));
            throw $e;
        }

        \Log::info("Validation passed for app: {$application->id}");

        $offer = $application->offer()->first();
        $meta = $offer ? ($offer->meta ?? []) : [];
        $metaFields = [
            'doc_no', 'grade_level', 'poh', 'lokasi', 'contract_status', 
            'join_date', 'working_hours', 'working_schedule', 
            'meals_allowance', 'overtime', 'tax_borne_by', 'deductions',
            'signer_name', 'signer_title', 'company', 'footer_code', 'footer_version',
            'footer_page_text'
        ];
        foreach ($metaFields as $f) {
            if ($request->has($f)) {
                $meta[$f] = $data[$f];
            }
        }

        // Handle OL file upload
        $olFilePath = null;
        if ($request->hasFile('ol_file')) {
            $olFilePath = $request->file('ol_file')->store(UploadPath::forUser($request->user(), 'offers'), 'public');
        }

        if ($offer) {
            $updateData = [
                'salary' => ['gross' => (float)$data['gross'], 'allowance' => (float)$data['allowance']],
                'body_template' => $data['email_body'],
                'meta' => $meta,
                'status' => 'sent',
            ];
            if ($olFilePath) {
                $updateData['signed_path'] = $olFilePath;
            }
            $offer->update($updateData);
        } else {
            $createData = [
                'status' => 'sent',
                'salary' => ['gross' => (float)$data['gross'], 'allowance' => (float)$data['allowance']],
                'body_template' => $data['email_body'],
                'meta' => $meta,
            ];
            if ($olFilePath) {
                $createData['signed_path'] = $olFilePath;
            }
            $offer = $application->offer()->create($createData);
        }

        if ($application->user && $application->user->email) {
            \Log::info("Target email: " . $application->user->email);
            try {
                $mail = new OfferLetterMail($offer, $data['email_body']);
                Mail::to($application->user->email)->send($mail);
                \Log::info("Mail sent successfully for app: {$application->id}");

                // Tambahkan in-app notification
                \Illuminate\Notifications\DatabaseNotification::create([
                    'id'             => (string) \Illuminate\Support\Str::uuid(),
                    'type'           => 'app:application.offer_sent',
                    'notifiable_type' => \App\Models\User::class,
                    'notifiable_id'  => $application->user_id,
                    'data'           => [
                        'title'            => 'Offering Letter Diterima',
                        'body'             => 'Kamu menerima email Offering Letter (OL) untuk posisi "' . ($application->job->title ?? '-') . '". Silakan cek kotak masuk atau folder spam di email kamu.',
                        'job_title'        => $application->job->title ?? '-',
                        'application_id'   => $application->id,
                        'job_id'           => $application->job_id,
                        'url'              => route('applications.mine'),
                        'when_wib'         => \Carbon\Carbon::now('Asia/Jakarta')->format('d M Y, H:i') . ' WIB',
                    ],
                    'read_at'    => null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                // For API / AJAX clients return JSON instead of redirect
                if ($request->expectsJson() || str_contains($request->header('Accept', ''), 'application/json')) {
                    return response()->json([
                        'ok' => true,
                        'message' => 'Email Offer Letter berhasil dikirim beserta notifikasi.',
                        'offer' => [
                            'id' => $offer->id ?? null,
                            'status' => $offer->status ?? null,
                        ],
                    ], 200);
                }

                return back()->with('ok', 'Email Offer Letter berhasil dikirim beserta notifikasi.');
            } catch (\Exception $e) {
                \Log::error('Failed to send OfferLetterMail: ' . $e->getMessage());
                if ($request->expectsJson() || str_contains($request->header('Accept', ''), 'application/json')) {
                    return response()->json(['ok' => false, 'error' => 'Gagal mengirim email: ' . $e->getMessage()], 500);
                }
                return back()->with('error', 'Gagal mengirim email: ' . $e->getMessage());
            }
        }

        if ($request->expectsJson() || str_contains($request->header('Accept', ''), 'application/json')) {
            return response()->json(['ok' => false, 'error' => 'Kandidat tidak memiliki email valid.'], 422);
        }

        return back()->with('error', 'Kandidat tidak memiliki email valid.');
    }

    /**
     * Upload MCU Document & Send Email
     * Supports file upload (PDF/image) to be stored and sends MCU invitation email to candidate
     */
    public function sendMcuEmail(Request $request, JobApplication $application)
    {
        \Log::info("sendMcuEmail started for app: {$application->id}");
        $this->authorize('sendMcu', $application);

        try {
            $data = $request->validate([
                'mcu_file' => 'required|file|mimes:pdf,jpg,jpeg,png|max:1024',
                'email_body' => 'nullable|string',
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            \Log::error("Validation failed for sendMcuEmail: " . json_encode($e->errors()));
            return response()->json([
                'message' => 'Validasi gagal: ' . implode(', ', array_merge(...array_values($e->errors())))
            ], 422);
        }

        // Handle file upload
        if ($request->hasFile('mcu_file')) {
            $uploadedFilePath = $request->file('mcu_file')->store(UploadPath::forUser($request->user(), 'mcu'), 'public');
            
            // Build meta data from request
            $meta = [
                'mcu_file_path' => $uploadedFilePath,
                'uploaded_at' => now()->toDateTimeString(),
            ];
            
            // Optional: capture MCU details from form
            $metaFields = [
                'doc_no', 'company_name', 'city', 'project_name', 'clinic_name', 'clinic_city',
                'clinic_address', 'mcu_date', 'mcu_time', 'for_text', 'bu_name', 'matrix_owner',
                'package', 'notes', 'result_emails', 'signer_name', 'signer_title',
                'footer_company_name', 'footer_address', 'footer_email', 'footer_website'
            ];
            foreach ($metaFields as $f) {
                if ($request->has($f)) {
                    $meta[$f] = $request->input($f);
                }
            }
            
            // Update application with file path
            $application->update(['mcu_meta' => $meta]);
            
            \Log::info("MCU file uploaded successfully: {$uploadedFilePath}");
            
            // Send email if candidate has valid email
            if ($application->user && $application->user->email) {
                try {
                    $emailBody = $data['email_body'] ?? "Selamat! Anda telah lolos ke tahap Medical Check Up (MCU).\n\nTerlampir adalah Surat Undangan MCU resmi yang berisi detail jadwal, lokasi, dan instruksi persiapan yang wajib Anda patuhi.\n\nMohon hadir tepat waktu.";
                    $mail = new \App\Mail\McuMail($application, $emailBody, $uploadedFilePath);
                    \Illuminate\Support\Facades\Mail::to($application->user->email)->send($mail);
                    \Log::info("MCU email sent successfully to: {$application->user->email}");
                    
                    // Add in-app notification
                    \Illuminate\Notifications\DatabaseNotification::create([
                        'id'             => (string) \Illuminate\Support\Str::uuid(),
                        'type'           => 'app:application.mcu_invited',
                        'notifiable_type' => \App\Models\User::class,
                        'notifiable_id'  => $application->user_id,
                        'data'           => [
                            'title'            => 'Undangan MCU Diterima',
                            'body'             => 'Kamu menerima email Undangan Medical Check Up (MCU) untuk posisi "' . ($application->job->title ?? '-') . '". Silakan cek kotak masuk atau folder spam di email kamu.',
                            'job_title'        => $application->job->title ?? '-',
                            'application_id'   => $application->id,
                            'job_id'           => $application->job_id,
                            'url'              => route('applications.mine'),
                            'when_wib'         => \Carbon\Carbon::now('Asia/Jakarta')->format('d M Y, H:i') . ' WIB',
                        ],
                        'read_at'    => null,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                    
                    return response()->json([
                        'ok' => true,
                        'message' => 'Dokumen MCU berhasil diupload dan email undangan telah dikirim.'
                    ], 200);
                } catch (\Exception $e) {
                    \Log::error("Failed to send MCU email: " . $e->getMessage());
                    return response()->json([
                        'ok' => false,
                        'message' => 'File berhasil diupload tapi gagal mengirim email: ' . $e->getMessage()
                    ], 500);
                }
            }
            
            return response()->json([
                'ok' => false,
                'message' => 'File berhasil diupload tapi kandidat tidak memiliki email valid.'
            ], 422);
        }
        
        return response()->json([
            'message' => 'Gagal upload dokumen MCU.'
        ], 500);
    }

    public function updateMcuResult(Request $request, JobApplication $application)
    {
        $this->authorize('update', $application);
        $result = $request->input('result');
        
        $meta = $application->mcu_meta ?? [];
        $meta['result'] = $result;
        
        $application->update([
            'mcu_meta' => $meta,
            'mcu_result' => $result
        ]);

        return response()->json([
            'ok' => true,
            'message' => 'Hasil MCU berhasil diperbarui.'
        ]);
    }

    public function updateMobilisasi(Request $request, JobApplication $application)
    {
        $this->authorize('update', $application);
        $data = $request->validate([
            'ticket' => 'nullable|file|mimes:pdf,jpg,jpeg,png,doc,docx|max:1024',
            'notes' => 'nullable|string',
            'email_body' => 'nullable|string',
            'send_email' => 'nullable'
        ]);

        $meta = $application->mobilisasi_meta ?? [];
        
        if ($request->hasFile('ticket')) {
            $path = $request->file('ticket')->store(UploadPath::forUser($request->user(), 'mobilisasi'), 'public');
            $meta['ticket_path'] = $path;
            $meta['ticket_name'] = $request->file('ticket')->getClientOriginalName();
            $meta['uploaded_at'] = now()->toDateTimeString();
        }

        if (isset($data['notes'])) {
            $meta['notes'] = $data['notes'];
        }

        $application->update(['mobilisasi_meta' => $meta]);

        if ($request->has('send_email') && $application->user->email) {
            $body = $data['email_body'] ?: "Berikut adalah tiket/dokumen mobilisasi Anda.";
            try {
                Mail::to($application->user->email)->send(new MobilisasiMail(
                    $application, 
                    $body, 
                    $meta['ticket_path'] ?? null, 
                    $meta['ticket_name'] ?? null
                ));
                return back()->with('ok', 'Data mobilisasi diperbarui dan email terkirim.');
            } catch (\Exception $e) {
                return back()->with('ok', 'Data mobilisasi diperbarui, namun GAGAL kirim email: ' . $e->getMessage());
            }
        }

        return back()->with('ok', 'Data mobilisasi berhasil diperbarui.');
    }

    public function updateGroundTest(Request $request, JobApplication $application)
    {
        $this->authorize('update', $application);
        $data = $request->validate([
            'lap' => 'nullable|file|mimes:pdf,doc,docx,jpg,jpeg,png,xls,xlsx|max:1024',
            'result' => 'nullable|string|in:lolos,tidak_lolos',
            'notes' => 'nullable|string',
        ]);

        $meta = $application->ground_test_meta ?? [];

        if ($request->hasFile('lap')) {
            $path = $request->file('lap')->store(UploadPath::forUser($request->user(), 'ground-test'), 'public');
            $meta['lap_path'] = $path;
            $meta['lap_name'] = $request->file('lap')->getClientOriginalName();
            $meta['uploaded_at'] = now()->toDateTimeString();
        }

        if (isset($data['notes'])) {
            $meta['notes'] = $data['notes'];
        }

        $application->update([
            'ground_test_meta' => $meta,
            'ground_test_result' => $data['result'] ?: $application->ground_test_result,
        ]);

        return back()->with('ok', 'Data ground test berhasil diperbarui.');
    }

    public function showGroundTestLap(JobApplication $application)
    {
        $this->authorize('view', $application);

        $meta = $application->ground_test_meta ?? [];
        $path = $meta['lap_path'] ?? null;

        if (!$path) {
            \Log::warning("showGroundTestLap: lap_path tidak ditemukan di ground_test_meta. AppID: {$application->id}, Meta: " . json_encode($meta));
            abort(404, 'File LAP belum di-upload. Meta: ' . json_encode($meta));
        }

        if (!Storage::disk('public')->exists($path)) {
            \Log::warning("showGroundTestLap: file tidak ada di disk. AppID: {$application->id}, Path: {$path}");
            abort(404, 'File LAP tidak ditemukan di storage. Path: ' . $path);
        }

        $filename = $meta['lap_name'] ?? basename($path);
        $fullPath = Storage::disk('public')->path($path);

        return response()->file($fullPath, [
            'Content-Disposition' => 'inline; filename="' . $filename . '"',
        ]);
    }

    /**
     * Get application stages history with acted_by user info
     */
    public function stagesHistory(JobApplication $application)
    {
        $this->authorize('view', $application);

        $stages = ApplicationStage::where('application_id', $application->id)
            ->with('application')
            ->orderBy('created_at', 'desc')
            ->get()
            ->map(function ($stage) {
                $actedByUser = User::find($stage->acted_by);
                return [
                    'id' => $stage->id,
                    'stage_key' => $stage->stage_key,
                    'status' => $stage->status,
                    'score' => $stage->score,
                    'notes' => $stage->notes,
                    'acted_by' => $stage->acted_by,
                    'acted_by_name' => $actedByUser?->name ?? 'System',
                    'created_at' => $stage->created_at,
                ];
            })
            ->values();

        return response()->json(['stages' => $stages]);
    }

    /**
     * Reject offer with reason
     */
    public function rejectOffer(Request $request, JobApplication $application)
    {
        $this->authorize('rejectOffer', $application);

        $request->validate([
            'rejection_reason' => 'required|string|min:5|max:500',
        ]);

        $offer = $application->offer;
        if (!$offer) {
            return response()->json(['error' => 'Tidak ada Offering Letter untuk ditolak.'], 404);
        }

        if ($offer->status !== 'sent') {
            return response()->json(['error' => 'Hanya OL dengan status "sent" yang bisa ditolak.'], 422);
        }

        DB::transaction(function () use ($offer, $request, $application) {
            $offer->update([
                'status' => 'declined',
                'rejection_reason' => $request->input('rejection_reason'),
                'rejected_by' => Auth::id(),
                'rejected_at' => now(),
            ]);

            // Log stage change ke ApplicationStage
            ApplicationStage::create([
                'application_id' => $application->id,
                'stage_key' => 'finish',
                'status' => 'failed',
                'acted_by' => Auth::id(),
                'user_id' => Auth::id(),
                'notes' => 'OL ditolak: ' . $request->input('rejection_reason'),
            ]);

            $application->update([
                'current_stage' => 'finish',
                'overall_status' => 'rejected',
            ]);
        });

        if ($request->expectsJson()) {
            return response()->json(['ok' => true, 'message' => 'Offering Letter berhasil ditolak.']);
        }

        return back()->with('ok', 'Offering Letter berhasil ditolak.');
    }

    public function acceptOffer(Request $request, JobApplication $application)
    {
        $this->authorize('acceptOffer', $application);

        $offer = $application->offer;
        if (!$offer) {
            return redirect()->back()->with('warn', 'Tidak ada Offering Letter.');
        }

        if ($offer->status !== 'sent') {
            return redirect()->back()->with('warn', 'Hanya OL dengan status "sent" yang bisa diterima.');
        }

        DB::transaction(function () use ($offer, $application) {
            $offer->update([
                'status' => 'accepted',
            ]);

            $application->update([
                'current_stage' => 'finish',
                'overall_status' => 'hired',
            ]);

            ApplicationStage::create([
                'application_id' => $application->id,
                'stage_key' => 'finish',
                'status' => 'passed',
                'acted_by' => Auth::id(),
                'user_id' => Auth::id(),
                'notes' => 'OL diterima oleh kandidat',
            ]);
        });

        return redirect()->back()->with('success', 'Selamat! Anda telah menerima Offering Letter.');
    }
}
