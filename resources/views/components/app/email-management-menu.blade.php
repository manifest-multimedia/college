@php($emailEnabled = app(\App\Services\Email\EmailManagementSettings::class)->enabled())
@if(($emailEnabled && \Illuminate\Support\Facades\Gate::allows('manage-email-mailboxes')) || auth()->user()?->isSystemUser())
    @php($isEmailActive = request()->routeIs('email-management.*'))
    <div data-kt-menu-trigger="click" class="menu-item menu-accordion {{ $isEmailActive ? 'show' : '' }}">
        <span class="menu-link">
            <span class="menu-icon"><i class="ki-duotone ki-sms fs-2"><span class="path1"></span><span class="path2"></span></i></span>
            <span class="menu-title">Email Management</span><span class="menu-arrow"></span>
        </span>
        <div class="menu-sub menu-sub-accordion {{ $isEmailActive ? 'show' : '' }}">
            @if($emailEnabled)
                @can('manage-email-mailboxes')
                    <div class="menu-item"><a class="menu-link {{ request()->routeIs('email-management.index', 'email-management.create', 'email-management.edit') ? 'active' : '' }}" href="{{ route('email-management.index') }}"><span class="menu-bullet"><span class="bullet bullet-dot"></span></span><span class="menu-title">Mailboxes</span></a></div>
                @endcan
            @endif
            @if(auth()->user()?->isSystemUser())
                <div class="menu-item"><a class="menu-link {{ request()->routeIs('email-management.connection*') ? 'active' : '' }}" href="{{ route('email-management.connection') }}"><span class="menu-bullet"><span class="bullet bullet-dot"></span></span><span class="menu-title">Client Setup</span></a></div>
            @endif
        </div>
    </div>
@endif
