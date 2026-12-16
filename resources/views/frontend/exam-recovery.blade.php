<x-frontend.exams title="Examination response recovery">
    <main class="container py-5" style="max-width: 640px">
        <section class="card border-0 shadow-sm p-4 p-md-5">
            <h1 class="h3 heading-font mb-3">Examination response recovery</h1>
            <p class="text-muted">Your examination is closed. If this browser still contains examination answers, you can reconcile them with the server. This does not reopen the exam or automatically change your score.</p>
            <div id="recovery-status" class="alert alert-info" role="status">Checking for saved browser records…</div>
            <button id="recover-answers" type="button" class="btn btn-primary w-100 mb-2" disabled>Reconcile available answers</button>
            <a href="{{ route('take-exam') }}" class="btn btn-outline-secondary w-100">Return to Exam Login</a>
        </section>
    </main>
    <script>
        (function () {
            const key = 'exam_v2_responses_{{ $sessionId }}';
            const attempt = @js($attemptKey);
            const status = document.getElementById('recovery-status');
            const button = document.getElementById('recover-answers');
            let payload;
            function message(text, variant = 'info') {
                status.className = 'alert alert-' + variant;
                status.textContent = text;
            }
            try {
                const saved = JSON.parse(localStorage.getItem(key) || 'null');
                if (saved && (saved.attemptKey || 'original') === attempt && saved.responses) {
                    const snapshot = saved.finalRequest?.snapshot || {...saved.responses, ...saved.pendingSync};
                    if (Object.keys(snapshot).length) {
                        payload = {revision: @js($revision), automatic: true, snapshot, changes: {}};
                        message('Browser records are available. Send them to the server for reconciliation.');
                        button.disabled = false;
                    }
                }
                if (!payload) message('No recoverable records for this attempt were found in this browser. The server retains the answers it received. Contact your invigilator if you believe responses are missing.', 'warning');
            } catch (_) {
                message('Browser storage is unavailable. Contact your invigilator for assistance.', 'warning');
            }
            button.addEventListener('click', async () => {
                if (!payload || button.disabled) return;
                button.disabled = true;
                message('Reconciling browser records…');
                const controller = typeof AbortController === 'function' ? new AbortController() : null;
                const timeout = controller ? setTimeout(() => controller.abort(), 15000) : null;
                try {
                    const response = await fetch(@js(route('exam-sessions.submit', ['session' => $sessionId])), {
                        method: 'POST', credentials: 'same-origin', ...(controller ? {signal: controller.signal} : {}),
                        headers: {'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': @js(csrf_token())},
                        body: JSON.stringify(payload)
                    });
                    const receipt = await response.json();
                    if (response.ok && receipt.success && typeof receipt.reference === 'string') {
                        if (receipt.review_required) {
                            message('Response differences were recorded for administrator review. Receipt: ' + receipt.reference + '. Server-saved answers: ' + receipt.saved_count + '.', 'warning');
                        } else {
                            try { localStorage.removeItem(key); } catch (_) {}
                            message('The browser answers match the server receipt. Server-saved answers: ' + receipt.saved_count + '. Receipt: ' + receipt.reference + '.', 'success');
                        }
                        return;
                    }
                    if (receipt.recovery_recorded) {
                        message('Response evidence has been recorded for administrator review. The historical result has not been changed.', 'warning');
                        return;
                    }
                    throw new Error(receipt.message || 'Recovery was not confirmed. Contact your invigilator.');
                } catch (error) {
                    message(error.message || 'Could not reach the server. Keep this page open and try again.', 'warning');
                    setTimeout(() => {button.disabled = false;}, 5000 + Math.floor(Math.random()*5000));
                } finally {
                    if (timeout !== null) clearTimeout(timeout);
                }
            });
        })();
    </script>
</x-frontend.exams>
