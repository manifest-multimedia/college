<?php

namespace App\Services\Authorization;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class AuthCentralIdentityReview
{
    public function enabled(): bool
    {
        return config('authentication.method') === 'authcentral' && config('authentication.authcentral.identity_review_enabled') === true;
    }

    public function linkAllowed(User $user): bool
    {
        if (config('authentication.method') !== 'authcentral') return false;
        $pilot = config('authentication.authcentral.identity_link_pilot_user_id');
        if ($pilot !== null && $pilot !== '') {
            return preg_match('/^[1-9][0-9]*$/D',(string)$pilot) === 1
                && (string)$user->getKey() === (string)$pilot && $this->enabled();
        }

        // No implicit population-wide linking during a disabled-SSO pilot.
        return config('authentication.authcentral.sso_signin_enabled') === true;
    }

    public function selfLinkAllowed(User $user): bool
    {
        $pilot = config('authentication.authcentral.identity_link_pilot_user_id');
        return ($pilot === null || $pilot === '') && $this->linkAllowed($user);
    }

    public function eligible(User $user): bool
    {
        // An MFA-protected local account must not be moved to a new provider
        // until an MFA-aware proof flow has been accepted.
        return $this->enabled() && $this->linkAllowed($user) && $user->authcentral_user_id === null && $user->authcentral_issuer === null
            && ! $user->force_password_change && empty($user->two_factor_confirmed_at);
    }

    /** HMAC of current entitlement and credential state; never persist a password or hash. */
    public function fingerprint(User $user, bool $lock = false): string
    {
        $roles = $user->roles()->orderBy('roles.id');
        $direct = $user->permissions()->orderBy('permissions.id');
        $students = $user->linkedStudents()->orderBy('students.id');
        if ($lock) {
            $roles->lockForUpdate(); $direct->lockForUpdate(); $students->lockForUpdate();
        }
        $roleSet = $roles->get(['roles.id','roles.name','roles.guard_name'])->map(fn ($r)=>[$r->id,$r->name,$r->guard_name])->all();
        $directSet = $direct->get(['permissions.id','permissions.name','permissions.guard_name'])->map(fn ($p)=>[$p->id,$p->name,$p->guard_name])->all();
        $inherited = DB::table('role_has_permissions')->whereIn('role_id',array_column($roleSet,0))->orderBy('role_id')->orderBy('permission_id');
        if ($lock) $inherited->lockForUpdate();
        $studentSet = $students->get(['students.id','students.email','students.status'])->map(fn ($s)=>[$s->id,$s->email,$s->status])->all();
        return hash_hmac('sha256',json_encode([
            $user->id,$user->email,$user->authcentral_user_id,$user->authcentral_issuer,
            $user->password,(bool)$user->force_password_change,(bool)$user->two_factor_confirmed_at,
            $roleSet,$directSet,$inherited->get(['role_id','permission_id'])->all(),$studentSet,
        ],JSON_THROW_ON_ERROR),(string)config('app.key'));
    }

    /** Only call with a provider-authenticated identity from the state-bound callback. */
    public function submit(User $user, array $remote, string $expected): int
    {
        $identity = app(AuthCentralIdentity::class);
        $issuer = $identity->issuer();
        $externalId = $identity->identifier($remote['id'] ?? null);
        return DB::transaction(function () use ($user,$remote,$expected,$identity,$issuer,$externalId) {
            $local = User::query()->lockForUpdate()->findOrFail($user->id);
            if (!$this->eligible($local) || !hash_equals($expected,$this->fingerprint($local,true))
                || ($remote['status'] ?? null) !== 'active' || empty($remote['email_verified_at'])
                || !is_string($remote['email'] ?? null) || !$identity->emailMatches($local->email,$remote['email'])
                || User::query()->where('authcentral_user_id',$externalId)->exists()) {
                throw new \DomainException('Identity or local access changed; review request not created.');
            }
            // New proof supersedes an older pending request for this account.
            DB::table('authcentral_identity_reviews')->where('user_id',$local->id)->where('status','pending')->update([
                'status'=>'superseded','decided_at'=>now(),'updated_at'=>now(),
            ]);
            return DB::table('authcentral_identity_reviews')->insertGetId([
                'user_id'=>$local->id,'external_id'=>$externalId,'issuer'=>$issuer,'access_fingerprint'=>$expected,
                'status'=>'pending','expires_at'=>now()->addMinutes(30),'created_at'=>now(),'updated_at'=>now(),
            ]);
        },3);
    }

    public function decide(int $requestId, int $reviewerId, string $password, string $reason, bool $approve): void
    {
        if (!$this->enabled()) throw new HttpException(403,'Identity review decisions are disabled.');
        if (mb_strlen(trim($reason)) < 10 || mb_strlen($reason) > 1000) throw new HttpException(422,'A review justification is required.');
        DB::transaction(function () use ($requestId,$reviewerId,$password,$reason,$approve) {
            $preview = DB::table('authcentral_identity_reviews')->where('id',$requestId)->first();
            abort_unless($preview,404);
            abort_if((int)$preview->user_id === $reviewerId,403,'Independent System review is required.');
            // Lock accounts in deterministic order before locking the request.
            $accounts = User::query()->whereIn('id',[(int)$preview->user_id,$reviewerId])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $reviewer = $accounts->get($reviewerId);
            $target = $accounts->get($preview->user_id);
            abort_unless($reviewer && $reviewer->roles()->where('name','System')->where('guard_name','web')->lockForUpdate()->exists()
                && !$reviewer->force_password_change && Hash::check($password,$reviewer->password),403,'Reviewer verification failed.');
            $request = DB::table('authcentral_identity_reviews')->where('id',$requestId)->lockForUpdate()->first();
            abort_unless($request && $request->status === 'pending',409,'Request has already been decided.');
            if ($approve) {
                $identity = app(AuthCentralIdentity::class);
                abort_unless($target && $this->eligible($target) && now()->lt(\Illuminate\Support\Carbon::parse($request->expires_at))
                    && $request->issuer === $identity->issuer() && hash_equals($request->access_fingerprint,$this->fingerprint($target,true)),409,'Proof expired or the account changed. Request fresh verification.');
                abort_if(User::query()->where('authcentral_user_id',$request->external_id)->exists(),409,'External identity is already bound.');
                try {
                    // No role or credential fields are read, and no remote mutation is allowed.
                    $remote = DB::connection('authcentral')->table('users')->where('id',$request->external_id)->first(['id','email','status','email_verified_at']);
                } catch (\Throwable) {
                    throw new HttpException(503,'Provider cannot be checked; approval has not been applied.');
                }
                abort_unless($remote && $remote->status === 'active' && !empty($remote->email_verified_at)
                    && $identity->emailMatches($target->email,$remote->email),409,'Current provider identity no longer matches.');
                $identity->bindVerified($target->id,(int)$request->external_id,'dual-proof-system-review',$reviewerId);
            }
            DB::table('authcentral_identity_reviews')->where('id',$requestId)->update([
                'status'=>$approve?'approved':'rejected','reviewer_id'=>$reviewerId,'reason'=>trim($reason),
                'decided_at'=>now(),'updated_at'=>now(),
            ]);
        },3);
    }
}
