<?php

namespace App\Models;

use App\Enums\ApplicationStatus;
use App\Enums\City;
use App\Enums\HowHeard;
use App\Enums\TraineeStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Enums\YearOfStudy;
use App\Services\Matching\Recommendations;
use App\Services\Training\ApplicationService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

class Application extends Model
{
    use HasFactory;

    public const MIN_ADMISSION_GPA = 70;

    public const MIN_ADMISSION_ENGLISH_SCORE = 45;

    private const MATCHING_METADATA = [
        'academic_major', 'field_of_study', 'technical_skills', 'additional_info', 'university',
        'city', 'gpa', 'year_of_study', 'commitment',
    ];

    public const MATCHING_FIELDS = [
        'matching_revision', 'cv_vector_fingerprint', 'cv_hash', 'extraction_status', 'extraction_error', 'cv_structured_data',
        'cv_embeddings', 'embedding_model_version',
    ];

    public const MATCHING_EXCLUDED_STATUSES = [
        ApplicationStatus::REJECTED,
        ApplicationStatus::ACTIVE,
        ApplicationStatus::COMPLETED,
        ApplicationStatus::FIRED,
    ];

    protected $guarded=['id'];

    protected $hidden = [...self::MATCHING_FIELDS, 'applicant_identity_id', 'applicantIdentity', 'reassignment'];

    protected static function booted(): void
    {
        static::updating(function (Application $application) {
            if ($application->isDirty('cv')) {
                $application->forceFill([
                    'extraction_status' => 'pending', 'extraction_error' => null, 'cv_hash' => null,
                    'cv_structured_data' => null, 'cv_embeddings' => null, 'embedding_model_version' => null,
                    'cv_vector_fingerprint' => null,
                ]);
            }
            if (! $application->isDirty('matching_revision') && $application->isDirty([
                ...self::MATCHING_FIELDS, 'cv', 'status', 'training_program_id',
                ...self::MATCHING_METADATA,
            ])) {
                $application->matching_revision = (string) Str::uuid();
            }
        });

        static::updated(function (Application $application) {
            if ($application->wasChanged('cv') || ($application->extraction_status === 'pending'
                && $application->wasChanged(self::MATCHING_METADATA))) {
                ApplicationService::queueCv($application);
            } elseif ($application->wasChanged('matching_revision') && $application->extraction_status === 'completed') {
                Recommendations::queue($application->training_program_id, $application->id);
            }
        });

        static::creating(function (Application $application) {
            if (! $application->applicant_identity_id) {
                $application->applicant_identity_id = ApplicantIdentity::create(Arr::only($application->getAttributes(), ApplicantIdentity::PROFILE))->id;
            }
        });
    }

    public function applicantIdentity(): BelongsTo
    {
        return $this->belongsTo(ApplicantIdentity::class);
    }

    public function reassignment()
    {
        return $this->hasOne(ApplicationReassignment::class, 'target_application_id');
    }

    protected $casts=[
        'english_test_score' => 'decimal:2',
        'city'=>City::class,
        'year_of_study'=>YearOfStudy::class,
        'how_heard'=>HowHeard::class,
        'status'=>ApplicationStatus::class,
        'birth_date'=>'date',
        'cv_structured_data' => 'array',
        'cv_embeddings' => 'array',
    ];


    public function latestAssignment()
    {
        return $this->hasOne(ApplicationAssign::class)->latestOfMany();
    }

    public function latestInterview()
    {
        return $this->hasOne(Interview::class)->latestOfMany();
    }

    public function interviews()
    {
        return $this->hasMany(Interview::class);
    }

    public function trainee()
    {
        return $this->hasOne(Trainee::class);
    }

    public function Trainer()
    {
        return $this->belongsToMany(Trainer::class, 'application_assigns');
    }

    public function assigns()
    {
        return $this->hasMany(ApplicationAssign::class);
    }

    public function trainingProgram()
    {
        return $this->belongsTo(TrainingProgram::class);
    }

    public function applicationForm(): BelongsTo
    {
        return $this->belongsTo(ApplicationForm::class);
    }

    public function answers(): HasMany
    {
        return $this->hasMany(ApplicationAnswer::class);
    }

    public function scopeVisibleToSupervisor(Builder $query, Trainer $trainer): Builder
    {
        return $query->whereRelation('latestAssignment', 'trainer_id', $trainer->id)
            ->whereHas('trainingProgram', fn (Builder $program) => $program->operational());
    }

    public function scopeAssignedTo(Builder $query, Trainer $trainer): Builder
    {
        return $query->where('applications.status', ApplicationStatus::ASSIGNED)
            ->whereRelation('latestAssignment', 'trainer_id', $trainer->id);
    }

    public function scopeWithStoredCv(Builder $query): Builder
    {
        return $query->whereNotNull('applications.cv')->where('applications.cv', '<>', '');
    }

    public function scopeEligibleForMatching(Builder $query): Builder
    {
        return $query->whereNotIn(
            'applications.status',
            array_map(static fn (ApplicationStatus $status): string => $status->value, self::MATCHING_EXCLUDED_STATUSES),
        );
    }

    public function isEligibleForMatching(): bool
    {
        return $this->status instanceof ApplicationStatus
            && ! in_array($this->status, self::MATCHING_EXCLUDED_STATUSES, true);
    }

    public function scopeNeedingTrainingCompletion(Builder $query): Builder
    {
        return $query->where('status', '!=', ApplicationStatus::FIRED)
            ->whereHas('trainee', fn (Builder $trainee) => $trainee
                ->where('status', '!=', TraineeStatus::FIRED)
                ->whereDoesntHave('fire')
                ->whereRelation('user', 'status', '!=', UserStatus::FIRED))
            ->where(fn (Builder $application) => $application
                ->where('status', '!=', ApplicationStatus::COMPLETED)
                ->orWhereRelation('trainee', 'status', '!=', TraineeStatus::COMPLETED)
                ->orWhereHas('trainee.user', fn (Builder $user) => $user
                    ->where('status', UserStatus::ACTIVE)
                    ->whereDoesntHave('roles', fn (Builder $role) => $role
                        ->whereIn('role', [UserRole::TRAINING_TEAM, UserRole::TRAINER]))));
    }

    public function scopeFilter($query,array $filters)
    {

        $query->when($filters['search'] ?? false ,function ($query) use ($filters){
            $search=$filters['search'];
            $query->where(function ($query) use ($search){
                foreach (['full_name', 'email','phone_number'] as $column) {
                    $query->orWhere($column, 'like', "%{$search}%");
                }

            });
        });

        $query->when($filters['status'] ?? false , function ($query) use ($filters){
            $query->where('status',$filters['status']);
        });
        $query->when($filters['city'] ?? false , function ($query) use ($filters){
            $query->where('city',$filters['city']);
        });
        $query->when($filters['gpa'] ?? false, function ($query) use ($filters) {
            $query->where('gpa', '>=', $filters['gpa']);
        });
        $query->when(isset($filters['gpa_min']) && $filters['gpa_min'] !== '', function ($query) use ($filters) {
            $query->where('gpa', '>=', $filters['gpa_min']);
        });
        $query->when(isset($filters['gpa_max']) && $filters['gpa_max'] !== '', function ($query) use ($filters) {
            $query->where('gpa', '<=', $filters['gpa_max']);
        });
        foreach ([
            'gpa_eligibility' => ['gpa', self::MIN_ADMISSION_GPA],
            'english_eligibility' => ['english_test_score', self::MIN_ADMISSION_ENGLISH_SCORE],
        ] as $filter => [$column, $minimum]) {
            match ($filters[$filter] ?? null) {
                'eligible' => $query->where($column, '>=', $minimum),
                'not_eligible' => $query->where($column, '<', $minimum),
                'pending' => $column === 'english_test_score' ? $query->whereNull($column) : null,
                default => null,
            };
        }
        $query->when($filters['field_of_study'] ?? false , function ($query) use ($filters){
            $query->where('field_of_study',$filters['field_of_study']);
        });
        $query->when($filters['year_of_study'] ?? false , function ($query) use ($filters){
            $query->where('year_of_study',$filters['year_of_study']);
        });
        $query->when($filters['submission_date'] ?? false , function ($query) use ($filters){
            $query->where('created_at',$filters['created_at']);
        });
        return $query;
    }
}
