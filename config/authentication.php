<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Authentication Method
    |--------------------------------------------------------------------------
    |
    | This option defines the default authentication method for the application.
    |
    | Supported methods:
    | - "authcentral": Uses AuthCentral service for authentication
    | - "regular": Uses standard Laravel username/password authentication
    |
    */

    'method' => env('AUTH_METHOD', 'regular'),

    /*
    |--------------------------------------------------------------------------
    | AuthCentral Configuration
    |--------------------------------------------------------------------------
    |
    | Configuration options specific to AuthCentral authentication.
    |
    */

    'authcentral' => [
        'login_url' => env('AUTHCENTRAL_LOGIN_URL', 'https://auth.example.edu/login'),
        'api_url' => env('AUTHCENTRAL_API_URL', 'https://auth.example.edu/api/v1/college/sso-identity'),
        // Stable institutional provider identifier; must not change when a hostname changes.
        'identity_namespace' => env('AUTHCENTRAL_IDENTITY_NAMESPACE'),
        // Institution-approved, one-to-one local ID:provider ID pairs. Empty by default.
        'legacy_staff_roster' => env('AUTHCENTRAL_LEGACY_STAFF_ROSTER', ''),
        // Keep general SSO disabled during the verified identity linking/review pilot.
        'sso_signin_enabled' => env('AUTHCENTRAL_SSO_SIGNIN_ENABLED', false),
        'identity_review_enabled' => env('AUTHCENTRAL_IDENTITY_REVIEW_ENABLED', false),
        'identity_link_pilot_user_id' => env('AUTHCENTRAL_IDENTITY_LINK_PILOT_USER_ID'),
        // Explicitly opt in to local credential recovery during the SSO pilot.
        'local_password_recovery_enabled' => env('AUTHCENTRAL_LOCAL_PASSWORD_RECOVERY_ENABLED', false),
        'local_password_recovery_roster' => env('AUTHCENTRAL_LOCAL_PASSWORD_RECOVERY_ROSTER', ''),
        'registry_enabled' => env('AUTHCENTRAL_REGISTRY_ENABLED', false),
        'registry_app_identifier' => env('AUTHCENTRAL_REGISTRY_APP_IDENTIFIER'),
        'credential_verify_url' => env('AUTHCENTRAL_CREDENTIAL_VERIFY_URL'),
        'service_key' => env('AUTHCENTRAL_SERVICE_KEY'),
        'ca_file' => env('AUTHCENTRAL_CA_FILE'),
        'signup_url' => env('AUTHCENTRAL_SIGNUP_URL', 'https://auth.example.edu/sign-up'),
        'student_registration_url' => env('AUTHCENTRAL_STUDENT_REGISTRATION_URL', 'https://auth.example.edu/student/register'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Password Synchronization Configuration
    |--------------------------------------------------------------------------
    |
    | Configuration for syncing passwords between AuthCentral and CIS.
    |
    */

    'password_sync' => [
        'enabled' => env('PASSWORD_SYNC_ENABLED', true),
        'api_key' => env('PASSWORD_SYNC_API_KEY'),
        'webhook_url' => env('PASSWORD_SYNC_WEBHOOK_URL', '/api/auth-sync/password'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Regular Authentication Configuration
    |--------------------------------------------------------------------------
    |
    | Configuration options for standard Laravel authentication.
    |
    */

    'regular' => [
        'default_role' => env('AUTH_REGULAR_DEFAULT_ROLE', 'Staff'),
        'allow_registration' => env('AUTH_ALLOW_REGISTRATION', false),
        'allow_staff_registration' => env('AUTH_ALLOW_STAFF_REGISTRATION', true),
        'allow_student_registration' => env('AUTH_ALLOW_STUDENT_REGISTRATION', true),
        'student_default_status' => env('AUTH_STUDENT_DEFAULT_STATUS', 'active'),
    ],

    /*
    |--------------------------------------------------------------------------
    | User Registration Configuration
    |--------------------------------------------------------------------------
    |
    | Settings that apply to user registration regardless of auth method.
    |
    */

    'registration' => [
        'redirect_after_staff_registration' => env('AUTH_STAFF_REGISTRATION_REDIRECT', '/dashboard'),
        'redirect_after_student_registration' => env('AUTH_STUDENT_REGISTRATION_REDIRECT', '/student-dashboard'),
        'require_email_verification' => env('AUTH_REQUIRE_EMAIL_VERIFICATION', false),
        'auto_login_after_registration' => env('AUTH_AUTO_LOGIN_AFTER_REGISTRATION', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Security Configuration
    |--------------------------------------------------------------------------
    |
    | Security-related settings for the authentication system.
    |
    */

    'security' => [
        'log_authentication_attempts' => env('AUTH_LOG_ATTEMPTS', true),
        'session_lifetime' => env('AUTH_SESSION_LIFETIME', 120),
        // Note: Removed password restrictions to enable flexible authentication
        // Users can now choose between SSO and direct email/password login
    ],

    /*
    |--------------------------------------------------------------------------
    | Authentication Method Constants
    |--------------------------------------------------------------------------
    |
    | These constants define the available authentication methods.
    |
    */

    'methods' => [
        'authcentral' => 'authcentral',
        'regular' => 'regular',
    ],

    /*
    |--------------------------------------------------------------------------
    | Role Mapping
    |--------------------------------------------------------------------------
    |
    | Maps authentication contexts to system roles.
    |
    */

    'roles' => [
        'staff_default' => env('AUTH_STAFF_DEFAULT_ROLE', 'Staff'),
        'student_default' => env('AUTH_STUDENT_DEFAULT_ROLE', 'Student'),
        'authcentral_fallback' => env('AUTH_AUTHCENTRAL_FALLBACK_ROLE', 'Staff'),
    ],

];
