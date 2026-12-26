/**
 * Pure JavaScript realtime reload scheduler and global form protection registry.
 * Designed to be framework-agnostic so it can be unit tested directly with Node.
 */

const protectedFormIds = new Set();
const formStateListeners = new Set();

export function registerProtectedForm(formId) {
    if (!formId) return () => {};
    protectedFormIds.add(formId);

    return () => {
        const had = protectedFormIds.delete(formId);
        if (had && protectedFormIds.size === 0) {
            formStateListeners.forEach((fn) => {
                try {
                    fn(false);
                } catch {
                    // Isolate listener errors
                }
            });
        }
    };
}

export function hasProtectedForms() {
    return protectedFormIds.size > 0;
}

export function subscribeFormProtection(listener) {
    formStateListeners.add(listener);
    return () => formStateListeners.delete(listener);
}

/**
 * Create a debounced, throttled, max-wait-capped, and coalesced reload scheduler.
 */
export function createRealtimeScheduler({
    onReload,
    isHidden = () =>
        typeof document !== "undefined" && document.visibilityState === "hidden",
    isPaused = () => false,
    debounceMs = 800,
    maxWaitMs = 4000,
    throttleMs = 0,
    now = () => Date.now(),
}) {
    let debounceTimer = null;
    let maxWaitTimer = null;
    let throttleTimer = null;
    let delayedTimer = null;
    let pending = false;
    let inFlight = false;
    let disposed = false;
    let lastReloadAt = 0;
    const coalescedKeys = new Set();

    const cancelDelayed = () => {
        if (delayedTimer) {
            clearTimeout(delayedTimer);
            delayedTimer = null;
        }
    };

    const clearTimers = () => {
        if (debounceTimer) {
            clearTimeout(debounceTimer);
            debounceTimer = null;
        }
        if (maxWaitTimer) {
            clearTimeout(maxWaitTimer);
            maxWaitTimer = null;
        }
        if (throttleTimer) {
            clearTimeout(throttleTimer);
            throttleTimer = null;
        }
        cancelDelayed();
    };

    const execute = () => {
        if (disposed || !pending) return;

        if (isHidden() || isPaused() || inFlight) {
            return;
        }

        if (throttleMs > 0 && lastReloadAt > 0) {
            const elapsed = now() - lastReloadAt;
            if (elapsed < throttleMs) {
                if (!throttleTimer) {
                    throttleTimer = setTimeout(() => {
                        throttleTimer = null;
                        if (pending && !disposed) {
                            execute();
                        }
                    }, throttleMs - elapsed);
                }
                return;
            }
        }

        const keys = Array.from(coalescedKeys);
        coalescedKeys.clear();
        pending = false;
        clearTimers();
        inFlight = true;
        lastReloadAt = now();

        const done = () => {
            inFlight = false;
            if (!disposed && pending && !isPaused() && !isHidden()) {
                schedule(Array.from(coalescedKeys), Math.min(debounceMs, 400));
            }
        };

        try {
            onReload(keys, done);
        } catch {
            done();
        }
    };

    const schedule = (onlyKeys = [], customDelay = null) => {
        if (disposed) return;

        if (Array.isArray(onlyKeys)) {
            onlyKeys.filter(Boolean).forEach((k) => coalescedKeys.add(k));
        }

        pending = true;

        if (isPaused() || isHidden()) {
            return;
        }

        const delay = customDelay !== null ? customDelay : debounceMs;

        if (debounceTimer) {
            clearTimeout(debounceTimer);
        }

        debounceTimer = setTimeout(() => {
            debounceTimer = null;
            execute();
        }, delay);

        if (maxWaitMs > 0 && !maxWaitTimer) {
            maxWaitTimer = setTimeout(() => {
                maxWaitTimer = null;
                if (pending && !disposed) {
                    execute();
                }
            }, maxWaitMs);
        }
    };

    const setInFlight = (value) => {
        inFlight = Boolean(value);
        if (!inFlight && !disposed && pending && !isPaused() && !isHidden()) {
            schedule([], Math.min(debounceMs, 250));
        }
    };

    const scheduleDelayed = (onlyKeys = [], delayMs = 0) => {
        if (disposed || delayedTimer) return false;

        const safeDelay = Math.max(0, Number(delayMs) || 0);
        const keysCopy = Array.isArray(onlyKeys) ? onlyKeys.filter(Boolean) : [];

        delayedTimer = setTimeout(() => {
            delayedTimer = null;
            if (disposed) return;

            keysCopy.forEach((k) => coalescedKeys.add(k));
            pending = true;

            if (isPaused() || isHidden() || inFlight) {
                return;
            }

            execute();
        }, safeDelay);

        return true;
    };

    const flushIfPending = () => {
        if (!disposed && pending && !isPaused() && !isHidden() && !inFlight) {
            schedule([], 200);
        }
    };

    const dispose = () => {
        disposed = true;
        pending = false;
        coalescedKeys.clear();
        clearTimers();
    };

    return {
        schedule,
        scheduleDelayed,
        cancelDelayed,
        flushIfPending,
        setInFlight,
        dispose,
        hasPending: () => pending,
        hasDelayed: () => Boolean(delayedTimer),
        isInFlight: () => inFlight,
    };
}
