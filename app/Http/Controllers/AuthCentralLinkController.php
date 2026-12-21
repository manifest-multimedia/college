<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\AuthenticationService;
use App\Services\Authorization\AuthCentralIdentity;
use App\Services\Authorization\AuthCentralIdentityReview;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

final class AuthCentralLinkController extends Controller
{
    public function show(Request $request)
    {
        abort_unless(app(AuthCentralIdentityReview::class)->linkAllowed($request->user()), 403);
        return view('custom-auth.authcentral-link');
    }

    public function start(Request $request, AuthenticationService $auth, AuthCentralIdentity $identity)
    {
        $data = $request->validate(['password'=>['required','string','max:4096']]);
        $user = $request->user()->fresh();
        $request->session()->forget('authcentral_link_intent');
        try {
            $issuer = $identity->issuer();
            $review = app(AuthCentralIdentityReview::class);
            $selfLink = $review->selfLinkAllowed($user) && $this->eligible($user);
            if ((!$selfLink && !$review->eligible($user)) || ! Hash::check($data['password'], $user->password)) {
                throw new \DomainException('Account is not eligible for self-linking.');
            }
            $state = bin2hex(random_bytes(32));
            $url = $auth->getAuthCentralProviderUrl($state);
            $parts = parse_url($url);
            if (! $parts || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
                throw new \DomainException('Provider unavailable.');
            }
            $request->session()->put('authcentral_link_intent', [
                'user_id'=>$user->id, 'issuer'=>$issuer, 'expires'=>now()->addMinutes(5)->timestamp,
                'password_fingerprint'=>hash('sha256', $user->password),
                'mode'=>$selfLink?'self':'review', 'access_fingerprint'=>$review->fingerprint($user),
            ]);
            $request->session()->put('authcentral_sso_state', ['value'=>$state, 'expires'=>now()->addMinutes(5)->timestamp]);
            return redirect()->away($url)->withHeaders(['Cache-Control'=>'no-store, private','Referrer-Policy'=>'no-referrer']);
        } catch (\DomainException) {
            return back()->withErrors(['password'=>'Unable to verify this account for self-linking. Contact your institution’s IT team.']);
        }
    }

    /**
     * Student-only self-linking after the user explicitly confirmed their local
     * password and the provider independently authenticated the external account.
     * Staff, privileged, ambiguous and MFA-protected accounts require review.
     */
    public function finish(Request $request, array $remote): ?User
    {
        $intent = $request->session()->pull('authcentral_link_intent');
        $identity = app(AuthCentralIdentity::class);
        if (! is_array($intent) || ! $request->user() || $request->user()->id !== ($intent['user_id'] ?? null)
            || !app(AuthCentralIdentityReview::class)->linkAllowed($request->user())
            || ($intent['expires'] ?? 0) < now()->timestamp || ($intent['issuer'] ?? null) !== $identity->issuer()
            || ($remote['status'] ?? null) !== 'active' || empty($remote['email_verified_at'])
            || ! is_string($remote['email'] ?? null)) {
            throw new \DomainException('Linking intent or external account is invalid.');
        }

        $id = $identity->identifier($remote['id'] ?? null);
        if (($intent['mode'] ?? null) === 'review') {
            app(AuthCentralIdentityReview::class)->submit($request->user(),$remote,$intent['access_fingerprint']);
            return null;
        }

        return DB::transaction(function () use ($request, $intent, $remote, $id, $identity) {
            $user = User::query()->lockForUpdate()->findOrFail($request->user()->id);
            if (! app(AuthCentralIdentityReview::class)->selfLinkAllowed($user) || ! $this->eligible($user) || ! $identity->emailMatches($user->email, $remote['email'])
                || ! hash_equals($intent['password_fingerprint'], hash('sha256', $user->password))) {
                throw new \DomainException('Local account changed or identity verification failed.');
            }
            return $identity->bindVerified($user->id, $id, 'student-dual-proof', $user->id);
        });
    }

    private function eligible(User $user): bool
    {
        return $user->authcentral_user_id === null && $user->authcentral_issuer === null
            && ! $user->force_password_change && empty($user->two_factor_confirmed_at)
            && $user->getRoleNames()->all() === ['Student'] && $user->permissions()->doesntExist()
            && \App\Models\Student::where('user_id',$user->id)->where('status','active')->where('email',$user->email)->count() === 1
            && \App\Models\Student::where('user_id',$user->id)->count() === 1;
    }
}
