@if(session('email_status'))
    <div class="alert alert-success d-flex align-items-center mb-6" role="status"><i class="fas fa-check-circle me-3" aria-hidden="true"></i><div>{{ session('email_status') }}</div></div>
@endif
@if($errors->any())
    <div class="alert alert-danger mb-6" role="alert"><strong>Please check the following.</strong><ul class="mb-0 mt-2">@foreach($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul></div>
@endif
