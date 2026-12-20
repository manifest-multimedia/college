<?php

namespace App\Services\Authorization;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class InstitutionalReconciliation
{
    private bool $providerFailed = false;

    public const ROLE_LABELS = [
        'assigned'=>'Roles assigned', 'recorded_revocation'=>'Recorded removal of roles — do not restore',
        'prior_history'=>'Prior access changes — review', 'multiple_students'=>'Conflicting student links',
        'inactive_student'=>'Inactive linked student', 'student_email_mismatch'=>'Student email mismatch or missing',
        'student_candidate'=>'Active student link — review entitlement', 'unlinked'=>'No verified student link — review',
    ];
    public const IDENTITY_LABELS = [
        'regular'=>'Regular authentication — not required', 'unbound'=>'Not bound',
        'issuer_mismatch'=>'Binding issuer mismatch', 'incomplete'=>'Incomplete binding',
        'bound_unchecked'=>'Bound — provider not checked', 'verified'=>'Bound, active, matching provider identity',
        'remote_missing'=>'Bound ID absent from provider', 'remote_inactive'=>'Provider identity inactive',
        'remote_mismatch'=>'Provider email differs', 'email_candidate'=>'Email candidate only — not verified',
        'candidate_already_bound'=>'Email candidate bound to another account',
        'ambiguous_candidate'=>'Multiple email candidates — review',
        'no_email_candidate'=>'No matching email returned — review',
        'provider_unavailable'=>'Provider unavailable or unconfigured — unknown',
    ];

    public function query(): Builder
    {
        return User::query()->select(['id','name','email','authcentral_user_id','authcentral_issuer'])
            ->with(['roles:id,name','permissions:id,name','linkedStudents:id,user_id,student_id,status,email']);
    }

    /** Explicit link, active status and a matching email corroborate entitlement, never prove it. */
    public function roleState(User $user, ?object $lastChange): string
    {
        if ($user->roles->isNotEmpty()) return 'assigned';
        if ($lastChange) {
            $before = json_decode($lastChange->before, true);
            $after = json_decode($lastChange->after, true);
            return !empty($before['roles']) && ($after['roles'] ?? null) === [] ? 'recorded_revocation' : 'prior_history';
        }
        if ($user->linkedStudents->count() > 1) return 'multiple_students';
        $student = $user->linkedStudents->first();
        if (!$student) return 'unlinked';
        if (!$student->isActive()) return 'inactive_student';
        if (!is_string($student->email) || !filter_var($student->email,FILTER_VALIDATE_EMAIL)
            || !app(AuthCentralIdentity::class)->emailMatches($user->email,$student->email)) return 'student_email_mismatch';
        return 'student_candidate';
    }

    /** @return Collection<int,array> */
    public function rows(Collection $users, bool $includeProvider = false): Collection
    {
        if ($users->isEmpty()) return collect();
        $ids = $users->pluck('id')->all();
        $latest = DB::table('authorization_change_logs')->whereIn('user_id',$ids)
            ->selectRaw('MAX(id) AS id')->groupBy('user_id');
        $changes = DB::table('authorization_change_logs')->whereIn('id',$latest)
            ->get(['user_id','before','after'])->keyBy('user_id');

        $regular = config('authentication.method') !== 'authcentral';
        $issuer = null;
        if (!$regular) {
            try { $issuer = app(AuthCentralIdentity::class)->issuer(); } catch (\DomainException) {}
        }
        $remoteById = collect();
        $remoteByEmail = collect();
        $boundElsewhere = collect();
        $providerAvailable = false;
        if (!$regular && $includeProvider && $issuer !== null && !$this->providerFailed) {
            try {
                // Select only the minimum identity fields; never retrieve credentials or roles.
                $remote = DB::connection('authcentral');
                $externalIds = $users->where('authcentral_issuer',$issuer)->pluck('authcentral_user_id')->filter()->unique()->values();
                $emails = $users->whereNull('authcentral_user_id')->pluck('email')->filter()->flatMap(fn ($email)=>[$email,strtolower(trim($email))])->unique()->values();
                $fields = ['id','email','status'];
                $remoteById = $externalIds->isEmpty() ? collect() : $remote->table('users')->whereIn('id',$externalIds)->get($fields)->keyBy('id');
                $matches = $emails->isEmpty() ? collect() : $remote->table('users')->whereIn('email',$emails)->get($fields);
                $remoteByEmail = $matches->groupBy(fn ($row)=>strtolower(trim($row->email)));
                $boundElsewhere = User::query()->whereIn('authcentral_user_id',$matches->pluck('id'))->pluck('id','authcentral_user_id');
                $providerAvailable = true;
            } catch (\Throwable) {
                // Failure is unknown, not evidence that the remote identity is missing.
                $this->providerFailed = true;
            }
        }
        return $users->map(function (User $user) use ($changes,$regular,$issuer,$includeProvider,$providerAvailable,$remoteById,$remoteByEmail,$boundElsewhere) {
            $identity = $this->identityState($user,$regular,$issuer,$includeProvider,$providerAvailable,$remoteById,$remoteByEmail,$boundElsewhere);
            return ['user'=>$user,'role_state'=>$this->roleState($user,$changes->get($user->id)),
                'identity_state'=>$identity,'roles'=>$user->roles->pluck('name')->all(),'direct_permissions'=>$user->permissions->count()];
        });
    }

    private function identityState(User $user, bool $regular, ?string $issuer, bool $check, bool $available, Collection $byId, Collection $byEmail, Collection $bound): string
    {
        if ($regular) return 'regular';
        if (($user->authcentral_user_id === null) !== ($user->authcentral_issuer === null)) return 'incomplete';
        if ($user->authcentral_user_id !== null && $issuer !== null && $user->authcentral_issuer !== $issuer) return 'issuer_mismatch';
        if ($issuer === null || ($check && !$available)) return 'provider_unavailable';
        if (!$check) return $user->authcentral_user_id === null ? 'unbound' : 'bound_unchecked';
        if ($user->authcentral_user_id !== null) {
            $remote = $byId->get($user->authcentral_user_id);
            if (!$remote) return 'remote_missing';
            if ($remote->status !== 'active') return 'remote_inactive';
            if (!app(AuthCentralIdentity::class)->emailMatches($user->email,$remote->email)) return 'remote_mismatch';
            return 'verified';
        }
        $matches = $byEmail->get(strtolower(trim($user->email)),collect());
        if ($matches->count() > 1) return 'ambiguous_candidate';
        if ($matches->isEmpty()) return 'no_email_candidate';
        if ($bound->has($matches->first()->id)) return 'candidate_already_bound';
        return 'email_candidate';
    }

    public function inventory(bool $includeProvider = false): array
    {
        $roles = array_fill_keys(array_keys(self::ROLE_LABELS),0);
        $identities = array_fill_keys(array_keys(self::IDENTITY_LABELS),0);
        $total = $direct = 0;
        $this->query()->orderBy('id')->chunkById(100,function ($users) use ($includeProvider,&$roles,&$identities,&$total,&$direct) {
            foreach ($this->rows($users,$includeProvider) as $row) {
                $roles[$row['role_state']]++;
                $identities[$row['identity_state']]++;
                $direct += $row['direct_permissions'] > 0 ? 1 : 0;
                $total++;
            }
        });
        return ['institution'=>config('app.name'),'auth_method'=>config('authentication.method'),
            'identity_namespace'=>config('authentication.authcentral.identity_namespace'),'generated_at'=>now()->toIso8601String(),
            'provider_check_requested'=>$includeProvider,'total_accounts'=>$total,'accounts_with_direct_permissions'=>$direct,
            'role_states'=>$roles,'identity_states'=>$identities,
            'review_requests'=>DB::table('authcentral_identity_reviews')->selectRaw("CASE WHEN status = 'pending' AND expires_at <= ? THEN 'expired' ELSE status END AS review_state, COUNT(*) AS total",[now()])->groupBy('review_state')->pluck('total','review_state')->all(),
            'notice'=>'Read-only point-in-time inventory (batched, not a transaction-wide snapshot); no authorization or identity changes. Email candidates are not verified.'];
    }
}
