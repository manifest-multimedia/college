<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Jetstream\HasProfilePhoto;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    use HasApiTokens;

    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasFactory;

    use HasProfilePhoto;
    use HasRoles;
    use Notifiable;
    use TwoFactorAuthenticatable;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'email',
        'phone',
        'password',
        'role',
        'force_password_change',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'two_factor_recovery_codes',
        'two_factor_secret',
    ];

    /**
     * The accessors to append to the model's array form.
     *
     * @var array<int, string>
     */
    protected $appends = [
        'profile_photo_url',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'force_password_change' => 'boolean',
        ];
    }

    public function student()
    {
        return $this->hasOne(Student::class, 'email', 'email');
    }

    public function linkedStudents()
    {
        return $this->hasMany(Student::class, 'user_id');
    }

    public function examSessions()
    {
        return $this->hasMany(ExamSession::class, 'id');
    }

    /**
     * The departments that the user belongs to.
     */
    public function departments()
    {
        return $this->belongsToMany(Department::class)->withPivot('is_head')->withTimestamps();
    }

    /**
     * Check if user is head of any department.
     */
    public function departmentHeadOf()
    {
        return $this->belongsToMany(Department::class)
            ->withPivot('is_head')
            ->wherePivot('is_head', true);
    }

    /**
     * Check if user is head of a specific department.
     */
    public function isDepartmentHead(?Department $department = null)
    {
        if (is_null($department)) {
            return $this->departmentHeadOf()->exists();
        }

        return $this->departmentHeadOf()->where('departments.id', $department->id)->exists();
    }

    /**
     * The courses/subjects assigned to this lecturer.
     */
    public function assignedCourses()
    {
        return $this->belongsToMany(Subject::class, 'course_lecturer', 'user_id', 'subject_id')
            ->withTimestamps();
    }

    /**
     * Check if user is assigned to a specific course.
     */
    public function isAssignedToCourse($courseId): bool
    {
        return $this->assignedCourses()->where('subjects.id', $courseId)->exists();
    }

    /**
     * Check if this user was created via AuthCentral.
     * AuthCentral users have random passwords and typically a legacy 'role' field.
     */
    public function isAuthCentralUser(): bool
    {
        // AuthCentral users typically have a role field set and random passwords
        // This is a heuristic - you might want to add a more definitive field if needed
        return $this->authcentral_user_id !== null && $this->authcentral_issuer !== null;
    }

    /**
     * Check if this user was created via regular authentication.
     */
    public function isRegularUser(): bool
    {
        return ! $this->isAuthCentralUser();
    }

    /**
     * The System role is the institution's unrestricted staff role.
     *
     * Use this method instead of the legacy users.role column so access checks
     * consistently use the assigned Spatie role.
     */
    public function isSystemUser(): bool
    {
        return $this->hasRole('System');
    }

    /**
     * Scope a query to search users across name (order-independent), email, and phone.
     *
     * @param  \Illuminate\Database\Eloquent\Builder  $query
     * @param  string|null  $search
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeSearch($query, ?string $search)
    {
        $search = trim((string) $search);

        if ($search === '') {
            return $query;
        }

        $terms = array_filter(preg_split('/\s+/', $search));

        return $query->where(function ($q) use ($terms, $search) {
            $q->where('email', 'like', "%{$search}%")
                ->orWhere('phone', 'like', "%{$search}%");

            if (! empty($terms)) {
                $q->orWhere(function ($subQuery) use ($terms) {
                    foreach ($terms as $term) {
                        $subQuery->where('name', 'like', "%{$term}%");
                    }
                });
            }
        });
    }
}
