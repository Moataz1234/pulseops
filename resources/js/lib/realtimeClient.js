/**
 * Pure JavaScript realtime client manager (singleton-backed in realtime.js).
 * Framework- and DOM-independent so lifecycle, gating, and channel isolation
 * can be unit tested directly with Node's built-in test runner.
 */

export function isVerifiedUser(user) {
    return Boolean(user && user.id && user.email_verified_at);
}

export function createRealtimeClient({
    createEcho,
    isConfigured = () => true,
}) {
    let echoInstance = null;
    let activeUserId = null;
    let transportStatus = "disconnected"; // 'disabled' | 'disconnected' | 'connecting' | 'connected' | 'reconnecting'
    let gatedDisabled = false;
    let hasEverConnected = false;
    let wasInterrupted = false;

    const statusListeners = new Set();
    const reconnectListeners = new Set();

    /**
     * Map<string, { channel: object, echo: object, listeners: Map<string, Set<Function>>, subState: 'subscribing'|'subscribed'|'error' }>
     */
    const channelRegistry = new Map();

    function getRealtimeStatus() {
        if (!isConfigured() || gatedDisabled) {
            return "disabled";
        }

        if (transportStatus === "connected") {
            let hasAuthError = false;
            let hasPendingSub = false;

            for (const entry of channelRegistry.values()) {
                if (entry.subState === "error") {
                    hasAuthError = true;
                } else if (entry.subState === "subscribing") {
                    hasPendingSub = true;
                }
            }

            if (hasAuthError) return "auth_error";
            if (channelRegistry.size > 0 && hasPendingSub) return "connecting";
            return "connected";
        }

        return transportStatus;
    }

    function notifyStatusListeners() {
        const current = getRealtimeStatus();
        statusListeners.forEach((listener) => {
            try {
                listener(current);
            } catch {
                // Isolate listener errors
            }
        });
    }

    function notifyReconnect() {
        reconnectListeners.forEach((listener) => {
            try {
                listener();
            } catch {
                // Isolate listener errors
            }
        });
    }

    /**
     * Disconnect the shared Echo instance and clear all channel subscriptions.
     */
    function disconnectEcho({ disabled = false } = {}) {
        const previousEcho = echoInstance;
        const previousEntries = Array.from(channelRegistry.values());

        echoInstance = null;
        channelRegistry.clear();
        activeUserId = null;
        hasEverConnected = false;
        wasInterrupted = false;
        gatedDisabled = Boolean(disabled);
        transportStatus =
            !isConfigured() || gatedDisabled ? "disabled" : "disconnected";

        for (const entry of previousEntries) {
            entry.listeners.clear();
        }

        if (previousEcho) {
            // Do not call previousEcho.leave() immediately before disconnect():
            // pusher-js defers transport.send('pusher:unsubscribe') via setTimeout(..., 0),
            // which fires after socket.close() and emits "WebSocket is already in CLOSING or CLOSED state."
            // Closing the socket via disconnect() cleanly terminates all server-side subscriptions.
            try {
                previousEcho.disconnect();
            } catch {
                // Ignore disconnect errors
            }
        }

        notifyStatusListeners();
    }

    /**
     * Lazily initialize a single shared Echo connection for an authenticated,
     * email-verified user. Never opens a WebSocket connection for guests or
     * unverified users.
     */
    function ensureEcho(userId, options = {}) {
        const isVerified =
            typeof options === "boolean"
                ? options
                : Boolean(options?.verified);

        if (!userId) {
            disconnectEcho({ disabled: false });
            return null;
        }

        if (!isVerified) {
            disconnectEcho({ disabled: true });
            return null;
        }

        gatedDisabled = false;

        if (!isConfigured()) {
            transportStatus = "disabled";
            notifyStatusListeners();
            return null;
        }

        const normalizedUserId = String(userId);

        if (echoInstance && activeUserId !== normalizedUserId) {
            disconnectEcho({ disabled: false });
        }

        if (echoInstance) {
            return echoInstance;
        }

        activeUserId = normalizedUserId;
        hasEverConnected = false;
        wasInterrupted = false;
        transportStatus = "connecting";
        notifyStatusListeners();

        const instance = createEcho(normalizedUserId);
        echoInstance = instance;

        const pusherConnection = instance?.connector?.pusher?.connection;
        if (pusherConnection && typeof pusherConnection.bind === "function") {
            pusherConnection.bind("state_change", ({ current }) => {
                if (echoInstance !== instance) return;

                if (current === "connected") {
                    const shouldReconcile = hasEverConnected && wasInterrupted;
                    hasEverConnected = true;
                    wasInterrupted = false;
                    transportStatus = "connected";
                    notifyStatusListeners();

                    if (shouldReconcile) {
                        notifyReconnect();
                    }
                } else if (current === "connecting" || current === "initialized") {
                    transportStatus = hasEverConnected
                        ? "reconnecting"
                        : "connecting";
                    notifyStatusListeners();
                } else if (current === "unavailable" || current === "failed") {
                    wasInterrupted = true;
                    transportStatus = "reconnecting";
                    notifyStatusListeners();
                } else if (current === "disconnected") {
                    if (hasEverConnected) {
                        wasInterrupted = true;
                    }
                    transportStatus = "disconnected";
                    notifyStatusListeners();
                }
            });
        }

        return instance;
    }

    function subscribeConnectionStatus(listener) {
        statusListeners.add(listener);
        return () => {
            statusListeners.delete(listener);
        };
    }

    function subscribeReconnect(listener) {
        reconnectListeners.add(listener);
        return () => {
            reconnectListeners.delete(listener);
        };
    }

    /**
     * Subscribe to an event on a private channel with reference-counted cleanup,
     * verified-user gating, and exact entry identity checks.
     */
    function subscribePrivate(
        userId,
        channelName,
        eventName,
        callback,
        options = {}
    ) {
        const isVerified =
            typeof options === "boolean"
                ? options
                : Boolean(options?.verified);

        if (
            !userId ||
            !isVerified ||
            !channelName ||
            !eventName ||
            typeof callback !== "function"
        ) {
            return () => {};
        }

        const echo = ensureEcho(userId, { verified: true });
        if (!echo) {
            return () => {};
        }

        let entry = channelRegistry.get(channelName);
        if (!entry || entry.echo !== echo) {
            const channel = echo.private(channelName);
            entry = {
                channel,
                echo,
                listeners: new Map(),
                subState: "subscribing",
            };
            channelRegistry.set(channelName, entry);

            const markSubscribed = () => {
                if (
                    echoInstance !== echo ||
                    channelRegistry.get(channelName) !== entry
                ) {
                    return;
                }
                entry.subState = "subscribed";
                notifyStatusListeners();
            };

            const markError = () => {
                if (
                    echoInstance !== echo ||
                    channelRegistry.get(channelName) !== entry
                ) {
                    return;
                }
                entry.subState = "error";
                notifyStatusListeners();
            };

            if (typeof channel.subscribed === "function") {
                channel.subscribed(markSubscribed);
            } else if (typeof channel.subscription?.bind === "function") {
                channel.subscription.bind(
                    "pusher:subscription_succeeded",
                    markSubscribed
                );
            }

            if (typeof channel.error === "function") {
                channel.error(markError);
            } else if (typeof channel.subscription?.bind === "function") {
                channel.subscription.bind(
                    "pusher:subscription_error",
                    markError
                );
            }

            notifyStatusListeners();
        }

        const targetEntry = entry;
        let eventSet = targetEntry.listeners.get(eventName);
        if (!eventSet) {
            eventSet = new Set();
            targetEntry.listeners.set(eventName, eventSet);

            targetEntry.channel.listen(eventName, (payload) => {
                if (
                    echoInstance !== echo ||
                    channelRegistry.get(channelName) !== targetEntry
                ) {
                    return;
                }

                const listenersForEvent = targetEntry.listeners.get(eventName);
                if (!listenersForEvent) return;

                listenersForEvent.forEach((fn) => {
                    try {
                        fn(payload);
                    } catch {
                        // Isolate subscriber callback errors
                    }
                });
            });
        }

        eventSet.add(callback);

        let cleanedUp = false;

        return () => {
            if (cleanedUp) return;
            cleanedUp = true;

            const currentEntry = channelRegistry.get(channelName);
            if (currentEntry !== targetEntry) return;

            const currentSet = targetEntry.listeners.get(eventName);
            if (currentSet) {
                currentSet.delete(callback);
                if (currentSet.size === 0) {
                    targetEntry.listeners.delete(eventName);
                    try {
                        targetEntry.channel.stopListening(eventName);
                    } catch {
                        // Ignore stopListening errors
                    }
                }
            }

            if (targetEntry.listeners.size === 0) {
                channelRegistry.delete(channelName);
                if (echoInstance === echo && transportStatus !== "disconnected") {
                    try {
                        echo.leave(channelName);
                    } catch {
                        // Ignore leave errors
                    }
                }
                notifyStatusListeners();
            }
        };
    }

    return {
        ensureEcho,
        disconnectEcho,
        getRealtimeStatus,
        subscribeConnectionStatus,
        subscribeReconnect,
        subscribePrivate,
    };
}
