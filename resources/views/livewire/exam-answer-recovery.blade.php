<div>
    <h2 class="mb-3">Answer Recovery</h2>
    <p class="text-muted">Unverified late answer evidence. Approve only after investigating the incident. Existing responses cannot be overwritten.</p>
    @if($sessionFilter !== '')
        <div class="d-flex align-items-center gap-3 mb-3"><span class="badge badge-light-primary">Session #{{ $sessionFilter }}</span><a href="{{ route('exams.answer-recovery') }}">Show all recovery requests</a></div>
    @endif
    @if(session('message')) <div class="alert alert-success">{{ session('message') }}</div> @endif
    <div class="table-responsive">
        <table class="table table-striped">
            <thead><tr><th>Examination</th><th>Student / registration number</th><th>Session</th><th>Received</th><th>Status</th><th></th></tr></thead>
            <tbody>
            @forelse($requests as $request)
                <tr><td>{{ $request->exam_title }}</td><td>{{ $students->get($request->student_id)?->full_name ?? ($students->get($request->student_id)?->first_name . " " . $students->get($request->student_id)?->last_name) }}<br><small>{{ $students->get($request->student_id)?->student_id ?? ("User #" . $request->student_id) }}</small></td><td>{{ $request->exam_session_id }}</td><td>{{ $request->received_at }}</td><td>{{ ucfirst($request->decision ?? 'pending') }}</td><td><button class="btn btn-sm btn-outline-primary" wire:click="review({{ $request->id }})">Review</button></td></tr>
            @empty
                <tr><td colspan="6">No recovery evidence recorded.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    {{ $requests->links() }}
    @if($evidence)
        <div class="card mt-4"><div class="card-body">
            <h3>Request #{{ $evidence->id }}</h3>
            <div class="table-responsive"><table class="table">
                <thead><tr><th>Approve</th><th>Question</th><th>Saved answers</th><th>Recovered answer</th></tr></thead>
                <tbody>
                @foreach($answers as $id => $option)
                    <tr><td><input type="checkbox" wire:model="selected" value="{{ $id }}" aria-label="Approve question {{ $id }}" @disabled($decision || $saved->has($id) || $option === null)></td>
                        <td>{{ strip_tags($questions->get($id)->question_text ?? 'Unavailable') }}</td>
                        <td>{{ $saved->get($id, collect())->map(fn($r) => strip_tags($options->get($r->selected_option ?? $r->option_id)->option_text ?? 'Unavailable saved option'))->implode('; ') ?: 'None' }}</td><td>{{ $option === null ? 'Browser reports answer cleared — investigation only' : strip_tags($options->get($option)->option_text ?? ('Option #' . $option)) }}</td></tr>
                @endforeach
                </tbody>
            </table></div>
            @if($decision)
                <p>Decision: {{ $decision->decision }} · Reviewer #{{ $decision->reviewer_id }} · {{ $decision->decided_at }}</p>
                <p>{{ $decision->reason }}</p>
                <p>Score: {{ $decision->previous_score }} → {{ $decision->new_score }}</p>
            @else
                <label for="recovery-reason" class="form-label">Investigation and decision reason</label>
                <textarea id="recovery-reason" wire:model="reason" class="form-control" rows="3"></textarea>
                @error('reason') <div class="text-danger">{{ $message }}</div> @enderror
                <div class="mt-3 d-flex gap-2">
                    <button class="btn btn-success" wire:click="decide(true)" wire:confirm="Approve selected answers and recalculate score?" wire:loading.attr="disabled">Approve selected</button>
                    <button class="btn btn-outline-danger" wire:click="decide(false)" wire:confirm="Reject this recovery request?" wire:loading.attr="disabled">Reject request</button>
                </div>
            @endif
        </div></div>
    @endif
</div>
