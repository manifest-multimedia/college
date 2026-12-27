<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Spatie\Permission\Models\Role;

class AuthenticationService
{
    /**
     * Get the current authentication method from configuration.
     */
    public function getAuthMethod(): string
    {
        return config('authentication.method', 'authcentral');
    }

    /**
     * Check if the current authentication method is AuthCentral.
     */
    public function isAuthCentral(): bool
    {
        return $this->getAuthMethod() === 'authcentral';
    }

    /**
     * Check if the current authentication method is regular.
     */
    public function isRegular(): bool
    {
        return $this->getAuthMethod() === 'regular';
    }

    /**
     * Get AuthCentral configuration.
     */
    public function getAuthCentralConfig(): array
    {
        return config('authentication.authcentral', []);
    }

    /**
     * Get regular authentication configuration.
     */
    public function getRegularConfig(): array
    {
        return config('authentication.regular', []);
    }

    /**
     * Get registration configuration.
     */
    public function getRegistrationConfig(): array
    {
        return config('authentication.registration', []);
    }

    /**
     * Get security configuration.
     */
    public function getSecurityConfig(): array
    {
        return config('authentication.security', []);
    }

    /**
     * Get role mapping configuration.
     */
    public function getRoleConfig(): array
    {
        return config('authentication.roles', []);
    }

    /**
     * Get password synchronization configuration.
     */
    public function getPasswordSyncConfig(): array
    {
        return config('authentication.password_sync', []);
    }

    /**
     * General SSO is explicitly enabled only after institutional acceptance.
     */
    public function ssoSignInEnabled(): bool
    {
        return $this->isAuthCentral() && config('authentication.authcentral.sso_signin_enabled') === true;
    }

    public function showLocalLogin(): bool
    {
        return ! $this->ssoSignInEnabled() || config('branding.theme_settings.show_regular_login', true);
    }

    /** Get the locally initiated AuthCentral sign-in URL. */
    public function getAuthCentralLoginUrl(): string
    {
        return route('authcentral.start');
    }

    public function getAuthCentralProviderUrl(string $state): string
    {
        $url = config('authentication.authcentral.login_url');
        $parts = is_string($url) ? parse_url($url) : false;
        if (! $parts || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new \DomainException('AuthCentral login is not configured securely.');
        }
        return $url.'?'.http_build_query(['redirect_url'=>route('auth.callback'), 'state'=>$state]);
    }

    /**
     * Get the AuthCentral API URL.
     */
    public function getAuthCentralApiUrl(): string
    {
        return $this->getAuthCentralConfig()['api_url'] ?? 'https://auth.pnmtc.edu.gh/api/v1/college/sso-identity';
    }

    /**
     * Get the signup URL based on authentication method.
     */
    public function getSignupUrl(): ?string
    {
        if ($this->isAuthCentral()) {
            return $this->getAuthCentralConfig()['signup_url'] ?? 'https://auth.pnmtc.edu.gh/sign-up';
        }

        if ($this->isRegular() && $this->getRegularConfig()['allow_registration']) {
            return route('staff.register');
        }

        return null;
    }

    /**
     * Get the staff signup URL.
     */
    public function getStaffSignupUrl(): ?string
    {
        if ($this->isAuthCentral()) {
            return $this->getAuthCentralConfig()['signup_url'] ?? 'https://auth.pnmtc.edu.gh/sign-up';
        }

        $regularConfig = $this->getRegularConfig();
        if ($this->isRegular() && ($regularConfig['allow_staff_registration'] ?? $regularConfig['allow_registration'] ?? false)) {
            return route('staff.register');
        }

        return null;
    }

    /**
     * Get the student signup URL.
     */
    public function getStudentSignupUrl(): ?string
    {
        if ($this->isAuthCentral()) {
            return $this->getAuthCentralConfig()['student_registration_url'] ?? 'https://auth.pnmtc.edu.gh/student/register';
        }

        // Check if student registration is allowed
        $regularConfig = $this->getRegularConfig();
        if ($regularConfig['allow_student_registration'] ?? true) {
            return route('students.register');
        }

        return null;
    }

    /**
     * Get the student registration URL.
     */
    public function getStudentRegistrationUrl(): ?string
    {
        if ($this->isAuthCentral()) {
            return $this->getAuthCentralConfig()['student_registration_url'] ?? 'https://auth.pnmtc.edu.gh/student/register';
        }

        // For regular auth, student registration is handled internally
        // This could be extended later if needed
        return null;
    }

    /**
     * Resolve a provider-authenticated identity; SSO is not account provisioning.
     * Remote role/password fields are deliberately ignored.
     */
    public function createOrUpdateAuthCentralUser(array $userData, array $roles = [], ?string $password = null): User
    {
        $identity = app(\App\Services\Authorization\AuthCentralIdentity::class);
        $id = $identity->identifier($userData['id'] ?? null);
        $email = $userData['email'] ?? null;
        if (! is_string($email) || ! filter_var($email, FILTER_VALIDATE_EMAIL) || ($userData['status'] ?? null) !== 'active') {
            throw new \DomainException('Invalid or inactive AuthCentral identity.');
        }

        $user = $identity->resolveVerified($id, $email);
        if (! $user) {
            $user = app(\App\Services\Authorization\AuthCentralStaffAccess::class)
                ->restore($userData, Auth::id());
        }
        if (! $user) {
            throw new \DomainException('AuthCentral identity requires institutional verification.');
        }

        return $user;
    }

    /**
     * Create or update user for regular authentication.
     */
    public function createRegularUser(array $userData, string $userType = 'staff'): User
    {
        $user = User::create([
            'name' => $userData['name'],
            'email' => $userData['email'],
            'password' => Hash::make($userData['password']),
        ]);

        // Assign role based on user type
        $roleConfig = $this->getRoleConfig();
        $role = $userType === 'student'
            ? ($roleConfig['student_default'] ?? 'Student')
            : ($roleConfig['staff_default'] ?? $this->getRegularConfig()['default_role'] ?? 'Staff');
        $this->syncUserRoles($user, [$role], 'regular');

        Log::info("Regular user created: {$user->email}", [
            'user_type' => $userType,
            'assigned_role' => $role,
            'user_id' => $user->id,
        ]);

        return $user;
    }

    /**
     * Create a staff user via regular authentication.
     */
    public function createStaffUser(array $userData): User
    {
        return $this->createRegularUser($userData, 'staff');
    }

    /**
     * Create a student user via regular authentication.
     */
    public function createStudentUser(array $userData): User
    {
        $user = $this->createRegularUser($userData, 'student');

        // Create corresponding student record
        $this->createStudentRecord($user, $userData);

        return $user;
    }

    /**
     * Create a student record linked to a user.
     */
    private function createStudentRecord(User $user, array $userData): ?\App\Models\Student
    {
        try {
            // Check if Student model exists
            if (! class_exists(\App\Models\Student::class)) {
                Log::warning("Student model not found, skipping student record creation for user: {$user->email}");

                return null;
            }

            // Parse the name into first and last name
            $nameParts = explode(' ', trim($userData['name']), 2);
            $firstName = $nameParts[0] ?? '';
            $lastName = $nameParts[1] ?? '';

            $regularConfig = $this->getRegularConfig();
            $student = \App\Models\Student::create([
                'user_id' => $user->id,
                'first_name' => $firstName,
                'last_name' => $lastName,
                'email' => $userData['email'],
                'status' => $regularConfig['student_default_status'] ?? 'active',
            ]);

            Log::info("Student record created for user: {$user->email}", [
                'student_id' => $student->id,
                'user_id' => $user->id,
            ]);

            return $student;
        } catch (\Exception $e) {
            Log::error("Failed to create student record for user: {$user->email}", [
                'error' => $e->getMessage(),
                'user_id' => $user->id,
            ]);

            return null;
        }
    }

    /**
     * Sync user roles based on authentication method.
     */
    public function syncUserRoles(User $user, array $roles, ?string $authMethod = null): void
    {
        // Provision only newly created accounts; never repair existing access on login.
        if (! $user->wasRecentlyCreated) {
            return;
        }
        \Illuminate\Support\Facades\DB::transaction(function () use ($user, $roles) {
            $locked = User::query()->lockForUpdate()->findOrFail($user->id);
            if ($locked->roles()->exists()) {
                return;
            }
            $valid = Role::where('guard_name', 'web')->whereIn('name', $roles)->get();
            if ($valid->count() !== count(array_unique($roles))) {
                throw new \DomainException('Configured provisioning role is unavailable.');
            }
            app(\App\Services\Authorization\UserAccess::class)->update($locked, $valid->modelKeys(), $locked->permissions()->pluck('permissions.id')->all(), null);
        });
        $user->unsetRelation('roles');
    }

    /**
     * Authenticate user using regular Laravel authentication.
     */
    public function attemptRegularLogin(array $credentials): bool
    {
        if (Auth::attemptWhen($credentials, fn (User $user) => ! app(\App\Services\Authorization\LocalTwoFactorChallenge::class)->required($user))) {
            $user = Auth::user();
            Log::info("Regular authentication successful: {$user->email}");

            return true;
        }

        Log::info('Regular authentication failed for email: '.($credentials['email'] ?? 'unknown'));

        return false;
    }

    /**
     * Get available authentication methods.
     */
    public function getAvailableMethods(): array
    {
        return config('authentication.methods', [
            'authcentral' => 'authcentral',
            'regular' => 'regular',
        ]);
    }

    /**
     * Validate authentication method.
     */
    public function isValidMethod(string $method): bool
    {
        return in_array($method, array_values($this->getAvailableMethods()));
    }

    /**
     * Sync password for AuthCentral user to enable local authentication.
     *
     * @param  string  $password  Plain text password
     */
    public function syncAuthCentralUserPassword(int $externalId, string $email, string $password): bool
    {
        return app(AuthCentralSyncBridgeService::class)->acceptCurrentRemotePassword($externalId, $email, $password);
    }

    /**
     * Check if a user likely came from AuthCentral (has random password pattern).
     */
    public function isLikelyAuthCentralUser(User $user): bool
    {
        // This is a heuristic - AuthCentral users typically have:
        // 1. Random password that user wouldn't know
        // 2. May lack certain profile fields set during regular registration

        // For now, we'll check if user has roles that suggest AuthCentral origin
        // This could be enhanced with additional metadata
        $authCentralRoles = $this->getRoleConfig()['authcentral_roles'] ?? ['Tutor', 'Super Admin', 'Admin'];

        return $user->hasAnyRole($authCentralRoles);
    }
}
