import { useEffect, useRef, useId, useCallback } from "react";
import { router, usePage } from "@inertiajs/react";
import {
    subscribePrivate,
    subscribeReconnect,
    isVerifiedUser,
} from "@/lib/realtime";
import {
    createRealtimeScheduler,
    registerProtectedForm,
    hasProtectedForms,
    subscribeFormProtection,
} from "@/lib/realtimeScheduler";

/**
 * Registers an active/dirty form in the global protection registry so neither
 * page-level nor global (NotificationBell) realtime reloads interrupt user input.
 */
export function useFormProtection(isProtected) {
    const formId = useId();

    useEffect(() => {
        if (!isProtected) return undefined;
        return registerProtectedForm(formId);
    }, [isProtected, formId]);
}

/**
 * Coordinates debounced, coalesced, and form-safe partial Inertia reloads
 * in response to realtime invalidation signals.
 *
 * Subscriptions are strictly gated to authenticated, email-verified users.
 */
export function useRealtimeReload({
    userId,
    channel,
    event,
    only = [],
    enabled = true,
    shouldReload = null,
    debounceMs = 800,
    maxWaitMs = 4000,
    throttleMs = 0,
    pauseReload = false,
    reconcileOnReconnect = true,
    onReloadScheduled = null,
    onAfterReload = null,
}) {
    const authUser = usePage().props.auth?.user || null;
    const isVerified = isVerifiedUser(authUser);
    const effectiveEnabled = Boolean(enabled && isVerified);

    const onlyKey = Array.isArray(only) ? only.join(",") : "";
    const shouldReloadRef = useRef(shouldReload);
    const pauseReloadRef = useRef(pauseReload);
    const onReloadScheduledRef = useRef(onReloadScheduled);
    const onAfterReloadRef = useRef(onAfterReload);
    const schedulerRef = useRef(null);

    shouldReloadRef.current = shouldReload;
    pauseReloadRef.current = pauseReload;
    onReloadScheduledRef.current = onReloadScheduled;
    onAfterReloadRef.current = onAfterReload;

    useEffect(() => {
        if (!effectiveEnabled || !userId || !channel || !event || !onlyKey) {
            return undefined;
        }

        let disposed = false;
        const reloadProps = onlyKey.split(",").filter(Boolean);

        const scheduler = createRealtimeScheduler({
            debounceMs,
            maxWaitMs,
            throttleMs,
            isPaused: () => Boolean(pauseReloadRef.current || hasProtectedForms()),
            onReload: (keys, done) => {
                if (disposed) {
                    done();
                    return;
                }

                const targetKeys = keys.length > 0 ? keys : reloadProps;

                router.reload({
                    only: targetKeys,
                    preserveState: true,
                    preserveScroll: true,
                    onSuccess: (page) => {
                        if (!disposed) {
                            onAfterReloadRef.current?.(page, targetKeys);
                        }
                    },
                    onFinish: () => {
                        done();
                    },
                });
            },
        });

        schedulerRef.current = scheduler;

        const handleVisibilityChange = () => {
            if (document.visibilityState === "visible") {
                scheduler.flushIfPending();
            }
        };

        const removeStart = router.on("start", () => scheduler.setInFlight(true));
        const removeFinish = router.on("finish", () => scheduler.setInFlight(false));
        const unsubscribeForms = subscribeFormProtection(() => scheduler.flushIfPending());
        document.addEventListener("visibilitychange", handleVisibilityChange);

        const unsubscribeChannel = subscribePrivate(
            userId,
            channel,
            event,
            (payload) => {
                if (disposed) return;

                if (typeof shouldReloadRef.current === "function") {
                    if (!shouldReloadRef.current(payload)) {
                        return;
                    }
                }

                onReloadScheduledRef.current?.(payload);
                scheduler.schedule(reloadProps);
            },
            { verified: true }
        );

        const unsubscribeReconnect = reconcileOnReconnect
            ? subscribeReconnect(() => {
                  if (!disposed) {
                      scheduler.schedule(reloadProps, 300);
                  }
              })
            : () => {};

        return () => {
            disposed = true;
            scheduler.dispose();
            schedulerRef.current = null;
            unsubscribeChannel();
            unsubscribeReconnect();
            unsubscribeForms();
            document.removeEventListener("visibilitychange", handleVisibilityChange);
            if (typeof removeStart === "function") removeStart();
            if (typeof removeFinish === "function") removeFinish();
        };
    }, [effectiveEnabled, userId, channel, event, onlyKey, debounceMs, maxWaitMs, throttleMs, reconcileOnReconnect]);

    useEffect(() => {
        if (!pauseReload && effectiveEnabled) {
            schedulerRef.current?.flushIfPending();
        }
    }, [pauseReload, effectiveEnabled]);

    const scheduleFollowUp = useCallback((keys, delayMs) => {
        return schedulerRef.current?.scheduleDelayed(keys, delayMs) ?? false;
    }, []);

    const cancelFollowUp = useCallback(() => {
        schedulerRef.current?.cancelDelayed();
    }, []);

    return {
        scheduleFollowUp,
        cancelFollowUp,
    };
}
