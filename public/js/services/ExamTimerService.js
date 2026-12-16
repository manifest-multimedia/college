/**
 * ExamTimerService.js
 * Responsible for managing exam timer functionality including:
 * - Countdown display using Server-Synced ExamClock
 * - Server synchronization
 * - Extra time handling
 * - Auto-submission when time expires
 * 
 * REWRITTEN: May 2025 (ExamClock Architecture)
 */

class ExamTimerService {
    constructor(config) {
        // Core configuration
        this.examSessionId = config.examSessionId;
        this.timerElement = document.getElementById(config.timerElementId || 'exam-countdown-timer');

        // Time configuration
        this.serverTimeIso = config.serverTimeIso; // Current server time
        this.endTimeIso = config.endTimeIso;       // Exam strict end time

        // Features
        this.hasExtraTime = config.hasExtraTime || false;
        this.extraTimeMinutes = config.extraTimeMinutes || 0;
        this.preview = config.preview === true;
        this.autoSubmit = !this.preview && config.autoSubmit !== false;

        // Callbacks
        this.submitCallback = config.submitCallback || null;
        this.extraTimeCallback = config.extraTimeCallback || null;
        this.progressProvider = typeof config.progressProvider === 'function' ? config.progressProvider : null;
        this.legacyStatusEndpoint = '/api/exam-timer/status';

        // Settings
        this.syncInterval = config.syncInterval || 45000;
        this.pollJitter = config.pollJitter ?? 15000;
        this.expiryJitter = config.expiryJitter ?? 15000;
        this.requestTimeout = config.requestTimeout || 15000;
        this.retryBase = config.retryBase || 10000;
        this.retryCap = config.retryCap || 60000;
        this.debug = config.debug || false;
        this.debugElement = document.getElementById(config.debugElementId || 'timer-debug');

        // Initialize ExamClock
        if (typeof window.ExamClock === 'undefined') {
            console.error('ExamClock not found! Falling back to device time.');
            // Simple fallback mock
            this.clock = {
                now: () => new Date().getTime(),
                date: () => new Date(),
                sync: () => { }
            };
        } else {
            this.clock = new window.ExamClock(this.serverTimeIso);
        }

        // State
        this.timerInterval = null;
        this.syncIntervalId = null;
        this.syncPromise = null;
        this.syncController = null;
        this.failedSyncs = 0;
        this.expiryPending = false;
        this.isTimerRunning = false;
        this.hasSubmitted = false;
        this.timeLeft = 0;

        // Endpoints
        this.endpoints = {
            checkStatus: config.endpoints?.checkStatus || '/api/exam-timer/status',
            checkExtraTime: config.endpoints?.checkExtraTime || '/api/exam-timer/extra-time',
        };

        // Bind methods
        this.update = this.update.bind(this);
        this.sync = this.sync.bind(this);

        // Start
        this.init();
    }

    init() {
        if (!this.timerElement) {
            console.error('Timer element not found');
            return;
        }

        this.log('Initializing ExamTimerService', {
            serverTime: this.serverTimeIso,
            endTime: this.endTimeIso,
            hasExtraTime: this.hasExtraTime
        });

        // Start the loop
        this.start();

        // Start background sync
        this.startSync();
    }

    start() {
        if (this.isTimerRunning || this.hasSubmitted) return;

        // Update immediately
        this.isTimerRunning = true;
        this.expiryPending = false;
        this.update();

        // Run every second
        if (this.isTimerRunning) this.timerInterval = setInterval(this.update, 1000);
    }

    stop() {
        if (this.timerInterval) {
            clearInterval(this.timerInterval);
            this.timerInterval = null;
        }
        this.isTimerRunning = false;
        this.clearScheduledSync();
        this.syncController?.abort();
    }

    /**
     * Main update loop - Calculates remaining time using ExamClock
     */
    update() {
        const now = this.clock.now();
        const end = new Date(this.endTimeIso).getTime();

        // Calculate remaining milliseconds
        this.timeLeft = Math.max(0, end - now);

        // Update UI
        this.render(this.timeLeft);

        // Check expiration
        if (this.timeLeft <= 0 && !this.hasSubmitted) {
            this.handleExpiration();
        }
    }

    /**
     * Render the timer UI
     */
    render(milliseconds) {
        if (!this.timerElement) return;

        if (milliseconds <= 0) {
            this.timerElement.innerHTML = `<span class="text-danger fw-bold">Time's up! ${this.hasSubmitted ? '' : 'Waiting for server confirmation…'}</span>`;
            return;
        }

        const hours = Math.floor(milliseconds / (1000 * 60 * 60));
        const minutes = Math.floor((milliseconds % (1000 * 60 * 60)) / (1000 * 60));
        const seconds = Math.floor((milliseconds % (1000 * 60)) / 1000);

        const formatted = `${hours.toString().padStart(2, '0')}:${minutes.toString().padStart(2, '0')}:${seconds.toString().padStart(2, '0')}`;

        // Warning classes
        if (milliseconds < 5 * 60 * 1000) { // < 5 mins
            this.timerElement.classList.add('timer-warning');
        } else {
            this.timerElement.classList.remove('timer-warning');
        }

        this.timerElement.innerHTML = `<span class="time-left font-monospace fs-4 badge bg-danger text-white p-2 px-3 rounded shadow-sm">${formatted}</span>`;

        // Update Exam Clock Display if element exists
        const clockElement = document.getElementById('exam-clock-display');
        if (clockElement) {
            const now = this.clock.date();
            clockElement.textContent = now.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' });
        }
    }

    /**
     * Handle time expiration
     */
    handleExpiration() {
        if (!this.isTimerRunning || this.hasSubmitted || this.expiryPending) return;
        if (this.preview) {
            // Preview sessions have no persisted server-side examination record.
            this.confirmExpiration();
            return;
        }
        this.expiryPending = true;
        window.dispatchEvent?.(new CustomEvent('exam-timer-awaiting-confirmation'));
        this.log('Timer expired locally. Waiting for authoritative server status.');
        // The existing in-flight request can confirm expiry. On failure, respect
        // its backoff instead of allowing every one-second tick to restart it.
        if (!this.syncPromise && (!this.failedSyncs || this.syncIntervalId === null)) {
            this.scheduleSync(this.failedSyncs ? this.retryDelay() : this.jitter(this.expiryJitter));
        }
    }

    confirmExpiration() {
        if (!this.isTimerRunning || this.hasSubmitted) return;
        this.hasSubmitted = true;
        this.timeLeft = 0;
        this.stop();
        this.render(0);
        this.log('Expiration confirmed by server.');
        if (this.autoSubmit && this.submitCallback) {
            this.showNotification('Time expired. Submitting exam...', 'warning');
            // The V2 submission workflow owns delivery/recovery of final answers.
            this.submitCallback();
        }
    }

    // Extra time may be granted between status confirmation and submission.
    // Only the server's explicit rejection may restart a confirmed timer.
    resumeAfterRejectedExpiration() {
        if (this.preview || !this.hasSubmitted) return;
        this.hasSubmitted = false;
        this.start();
        this.startSync();
    }

    jitter(maximum) {
        return Math.floor(Math.random() * Math.max(0, maximum));
    }

    retryDelay() {
        return Math.min(this.retryCap, this.retryBase * 2 ** Math.min(10, Math.max(0, this.failedSyncs - 1)))
            + this.jitter(this.pollJitter);
    }

    clearScheduledSync() {
        if (this.syncIntervalId !== null) clearTimeout(this.syncIntervalId);
        this.syncIntervalId = null;
    }

    scheduleSync(delay) {
        if (!this.isTimerRunning || this.hasSubmitted) return;
        this.clearScheduledSync();
        this.syncIntervalId = setTimeout(() => {
            this.syncIntervalId = null;
            this.sync();
        }, delay);
    }

    /**
     * Start background synchronization
     */
    startSync() {
        if (this.preview || this.syncIntervalId !== null || this.syncPromise) return;
        // The page already contains a server timestamp and an absolute deadline.
        // Stagger initial polls so a whole cohort does not hit PHP simultaneously.
        this.scheduleSync(this.jitter(this.pollJitter));
    }

    /**
     * Sync with server to update ExamClock and check status
     */
    sync() {
        if (this.preview || !this.isTimerRunning || this.hasSubmitted) return Promise.resolve(null);
        if (this.syncPromise) return this.syncPromise;
        this.clearScheduledSync();
        this.syncPromise = this.fetchStatus().then(data => {
            if (!this.isTimerRunning) return null;
            this.failedSyncs = 0;
            this.expiryPending = false;
            // Only a successful, validated server response can confirm expiry.
            if (data.isActive === false) this.confirmExpiration();
            else {
                this.applyStatus(data);
                if (Date.parse(this.endTimeIso) > this.clock.now()) {
                    window.dispatchEvent?.(new CustomEvent('exam-timer-active'));
                }
            }
            return data;
        }).catch(() => {
            if (this.isTimerRunning) {
                this.failedSyncs++;
                this.log('Timer status unavailable; retry scheduled.', { failures: this.failedSyncs });
            }
            return null;
        }).finally(() => {
            this.syncPromise = null;
            if (!this.isTimerRunning || this.hasSubmitted) return;
            this.scheduleSync(this.failedSyncs ? this.retryDelay() : this.syncInterval + this.jitter(this.pollJitter));
        });
        return this.syncPromise;
    }

    async fetchStatus() {
        const controller = typeof AbortController === 'function' ? new AbortController() : null;
        this.syncController = controller;
        const timeout = controller ? setTimeout(() => controller.abort(), this.requestTimeout) : null;
        try {
            let progress = null;
            try { progress = this.progressProvider?.() || null; } catch (_) { /* advisory only */ }
            const options = {
                method: 'POST',
                ...(controller ? { signal: controller.signal } : {}),
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.getAttribute('content')
                },
                body: JSON.stringify({ exam_session_id: this.examSessionId, ...(progress ? { progress } : {}) })
            };
            let response = await fetch(this.endpoints.checkStatus, options);
            // If the optional web-session route is unavailable or the CSRF
            // session has expired, preserve legacy timer status for this page.
            if ([401, 403, 404, 419].includes(response.status) && this.endpoints.checkStatus !== this.legacyStatusEndpoint && this.progressProvider) {
                this.endpoints.checkStatus = this.legacyStatusEndpoint;
                this.progressProvider = null;
                response = await fetch(this.legacyStatusEndpoint, {...options, body: JSON.stringify({exam_session_id: this.examSessionId})});
            }

            if (!response.ok) throw new Error('Sync failed');

            const data = await response.json();
            if (typeof data?.isActive !== 'boolean' || !Number.isFinite(Date.parse(data.serverTimeIso))
                || !Number.isFinite(Date.parse(data.endTimeIso))) {
                throw new Error('Invalid timer status');
            }
            if (data.isActive === false && Date.parse(data.endTimeIso) > Date.parse(data.serverTimeIso)) {
                throw new Error('Inconsistent timer status');
            }
            return data;
        } finally {
            if (timeout !== null) clearTimeout(timeout);
            if (this.syncController === controller) this.syncController = null;
        }
    }

    applyStatus(data) {
            // 1. Update Clock Offset
            if (data.serverTimeIso) {
                this.clock.sync(data.serverTimeIso);
            }

            if (typeof data.hasExtraTime === 'boolean') {
                this.hasExtraTime = data.hasExtraTime;
            }
            if (typeof data.extraTimeMinutes === 'number') {
                this.extraTimeMinutes = data.extraTimeMinutes;
            }

            // 2. Update End Time (in case extra time was added)
            if (data.endTimeIso) {
                const oldEnd = new Date(this.endTimeIso).getTime();
                const newEnd = new Date(data.endTimeIso).getTime();

                if (newEnd !== oldEnd) {
                    this.endTimeIso = data.endTimeIso;
                    this.log('End time updated', { old: oldEnd, new: newEnd });

                    // Notify about extra time
                    if (newEnd > oldEnd) {
                        const addedMinutes = Math.round((newEnd - oldEnd) / 60000);
                        this.showNotification(`${addedMinutes} minutes of extra time added!`);

                        if (this.extraTimeCallback) {
                            this.extraTimeCallback({ ...data, extraMinutes: addedMinutes });
                        }
                    }
                }
            }

    }

    showNotification(message, type = 'info') {
        const div = document.createElement('div');
        div.className = `alert alert-${type} position-fixed top-0 start-50 translate-middle-x mt-3 shadow z-index-toast`;
        div.style.zIndex = '9999';
        div.innerHTML = `
            <i class="bi bi-info-circle me-2"></i> ${message}
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        `;
        document.body.appendChild(div);
        setTimeout(() => div.remove(), 5000);
    }

    log(msg, data) {
        if (this.debug) {
            console.log(`[ExamTimer] ${msg}`, data || '');
        }
    }
}

window.ExamTimerService = ExamTimerService;
