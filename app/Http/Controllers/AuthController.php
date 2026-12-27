<?php

namespace App\Http\Controllers;

use App\Services\AuthenticationService;
use App\Services\Authorization\LocalTwoFactorChallenge;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

class AuthController extends Controller
{
    protected AuthenticationService $authService;

    public function __construct(AuthenticationService $authService)
    {
        $this->authService = $authService;
    }

    public function start(Request $request)
    {
        if (! $this->authService->ssoSignInEnabled()) {
            return redirect()->route('login')->withErrors(['login'=>'AuthCentral sign-in is not enabled. Please use your College360 login.']);
        }

        try {
            app(\App\Services\Authorization\AuthCentralIdentity::class)->issuer();
            $state = bin2hex(random_bytes(32));
            $url = $this->authService->getAuthCentralProviderUrl($state);
            $request->session()->forget(['authcentral_link_intent', 'login.id', 'login.remember']);
            $request->session()->put('authcentral_sso_state', ['value'=>$state, 'expires'=>now()->addMinutes(10)->timestamp]);
            return redirect()->away($url)->withHeaders(['Cache-Control'=>'no-store, private','Referrer-Policy'=>'no-referrer']);
        } catch (\DomainException) {
            return redirect()->route('login')->withErrors(['login'=>'AuthCentral is not configured for this institution.']);
        }
    }

    public function handleCallback(Request $request, Client $client)
    {
        // Log AuthCentral callback attempt for monitoring
        Log::info('AuthCentral callback received', [
            'current_method' => $this->authService->getAuthMethod(),
            'ip' => $request->ip(),
        ]);

        // Consume the session-bound state even on failure. A callback without
        // a locally initiated sign-in must never authenticate an account.
        $expected = $request->session()->pull('authcentral_sso_state');
        $state = $request->input('state');
        if (! is_array($expected) || ! is_string($state) || ($expected['expires'] ?? 0) < now()->timestamp
            || ! hash_equals($expected['value'], $state)) {
            $request->session()->forget('authcentral_link_intent');
            return redirect()->route('login')->withErrors(['login'=>'Sign-in request expired or invalid. Start again.']);
        }

        // Linking is a separate, locally authenticated dual-proof flow.
        // Closing the sign-in gate also invalidates sign-in callbacks already in flight.
        if (! $this->authService->ssoSignInEnabled() && ! $request->session()->has('authcentral_link_intent')) {
            return redirect()->route('login')->withErrors(['login'=>'AuthCentral sign-in is not enabled. Please use your College360 login.']);
        }

        // Get the token from AuthCentral
        $token = $request->get('token');

        if (! is_string($token) || $token === '') {
            Log::error('AuthCentral callback received without token');

            return redirect()->route('login')
                ->withErrors(['login' => 'Authentication failed: No token received.']);
        }

        $url = $this->authService->getAuthCentralApiUrl();
        $parts = parse_url($url);
        if (! $parts || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment']) || ($parts['path'] ?? '') !== '/api/v1/college/sso-identity') {
            return redirect()->route('login')->withErrors(['login' => 'Authentication provider is not configured securely.']);
        }

        try {
            // Send the request to AuthCentral with the Bearer token
            $response = $client->request('GET', $url, [
                'connect_timeout' => 5,
                'timeout' => 10,
                'allow_redirects' => false,
                'verify' => config('authentication.authcentral.ca_file') ?: true,
                'headers' => [
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/json',
                    'Authorization' => 'Bearer '.$token,
                    'X-College-SSO-State'=>$state,
                ],
            ]);

            // Check if the response is successful and in JSON format
            if ($response->getStatusCode() === 200) {
                $responseData = json_decode($response->getBody(), true);

                // Log the complete response for debugging
                Log::info('AuthCentral identity response received');

                $userData = $responseData['response']['user'] ?? $responseData['user'] ?? $responseData;

                // Validate user data has required fields
                if (is_array($userData) && isset($userData['email'])) {
                    if ($request->session()->has('authcentral_link_intent')) {
                        $linked = app(AuthCentralLinkController::class)->finish($request, $userData);
                        return redirect()->route('dashboard')->with('success', $linked ? 'AuthCentral identity linked. Your access is unchanged.' : 'Identity proof recorded for independent System review. Your access is unchanged.');
                    }
                    $user = $this->authService->createOrUpdateAuthCentralUser($userData);
                    if (Auth::check() && Auth::id() !== $user->id) {
                        throw new \DomainException('Cannot switch an authenticated local session through SSO.');
                    }

                    app(\App\Services\Authorization\AuthCentralStaffAccess::class)->synchronize($user);

                    // A verified provider identity does not prove College-local MFA.
                    // Keep a guest session until Fortify completes the local challenge.
                    $challenge = app(LocalTwoFactorChallenge::class);
                    if (! Auth::check() && $challenge->required($user)) {
                        $request->session()->put('url.intended', route('dashboard'));
                        return $challenge->begin($request, $user);
                    }

                    // Authenticate user access
                    Auth::login($user);

                    Log::info('AuthCentral authentication successful', [
                        'user_id' => $user->id,
                        'email' => $user->email,
                        'ip' => $request->ip(),
                    ]);

                    // Redirect to the intended page or dashboard if no redirect URI is provided
                    $request->session()->regenerate();
                    $destination = $request->input('redirect_uri');
                    if (! is_string($destination) || ! preg_match('~^/(?![/\\\\])[^\\x00-\\x20\\x7f\\\\]*$~D', $destination)) {
                        $destination = route('dashboard');
                    }
                    return redirect($destination);
                } else {
                    Log::error('Required user fields missing in AuthCentral response');

                    return redirect()->route('login')->withErrors(['login' => 'Authentication failed: Missing required user information.']);
                }
            } else {
                return redirect()->route('login')->withErrors(['login' => 'Authentication server error.']);
            }
        } catch (\DomainException $e) {
            $request->session()->forget('authcentral_link_intent');
            Log::notice('AuthCentral sign-in rejected: identity binding or account state requires review.');
            return redirect()->route('login')->withErrors(['login' => 'We could not connect your AuthCentral account to College360. Staff should contact the institution’s IT team. Students with an existing College360 password may use it to sign in and link their account.']);
        } catch (GuzzleException $e) {
            $request->session()->forget('authcentral_link_intent');
            // Log failure with status code and error details
            Log::error('Failed to authenticate with AuthCentral:', [
                'status' => $e instanceof \GuzzleHttp\Exception\RequestException ? $e->getResponse()?->getStatusCode() : null,
                'exception' => get_class($e),
            ]);

            return redirect()->route('login')->withErrors(['login' => 'Authentication failed. Please try again.']);
        }
    }
}
