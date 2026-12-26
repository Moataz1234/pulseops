import test from "node:test";
import assert from "node:assert/strict";
import {
    createRealtimeClient,
    isVerifiedUser,
} from "../../resources/js/lib/realtimeClient.js";

function createMockEchoFactory() {
    const instances = [];

    function createEcho(userId) {
        const connectionHandlers = new Map();
        const channels = new Map();
        const leftChannels = [];
        let disconnected = false;

        const instance = {
            userId,
            channels,
            leftChannels,
            get disconnected() {
                return disconnected;
            },
            connector: {
                pusher: {
                    connection: {
                        bind(event, cb) {
                            if (!connectionHandlers.has(event)) {
                                connectionHandlers.set(event, new Set());
                            }
                            connectionHandlers.get(event).add(cb);
                        },
                        emit(event, payload) {
                            connectionHandlers
                                .get(event)
                                ?.forEach((cb) => cb(payload));
                        },
                    },
                },
            },
            private(channelName) {
                const listeners = new Map();
                const subscribedHandlers = [];
                const errorHandlers = [];
                const stoppedEvents = [];

                const channel = {
                    name: channelName,
                    listeners,
                    stoppedEvents,
                    subscribed(cb) {
                        subscribedHandlers.push(cb);
                        return channel;
                    },
                    error(cb) {
                        errorHandlers.push(cb);
                        return channel;
                    },
                    listen(eventName, cb) {
                        listeners.set(eventName, cb);
                        return channel;
                    },
                    stopListening(eventName) {
                        stoppedEvents.push(eventName);
                        listeners.delete(eventName);
                        return channel;
                    },
                    emitSubscribed() {
                        subscribedHandlers.forEach((cb) => cb());
                    },
                    emitError() {
                        errorHandlers.forEach((cb) => cb());
                    },
                    emitEvent(eventName, payload) {
                        listeners.get(eventName)?.(payload);
                    },
                };

                channels.set(channelName, channel);
                return channel;
            },
            leave(channelName) {
                leftChannels.push(channelName);
                channels.delete(channelName);
            },
            disconnect() {
                disconnected = true;
            },
        };

        instances.push(instance);
        return instance;
    }

    return { createEcho, instances };
}

test("isVerifiedUser requires both user id and email_verified_at", () => {
    assert.equal(isVerifiedUser(null), false);
    assert.equal(isVerifiedUser({ id: 1, email_verified_at: null }), false);
    assert.equal(
        isVerifiedUser({ id: 1, email_verified_at: "2026-12-01T00:00:00Z" }),
        true
    );
});

test("unverified user gating prevents Echo connection and private subscriptions and reports disabled", () => {
    const { createEcho, instances } = createMockEchoFactory();
    const client = createRealtimeClient({ createEcho, isConfigured: () => true });

    const echo = client.ensureEcho(42, { verified: false });
    assert.equal(echo, null);
    assert.equal(instances.length, 0);
    assert.equal(client.getRealtimeStatus(), "disabled");

    const unsub = client.subscribePrivate(
        42,
        "user.42",
        ".user.updated",
        () => {},
        { verified: false }
    );
    assert.equal(instances.length, 0);
    assert.equal(client.getRealtimeStatus(), "disabled");
    unsub();
});

test("disconnects active Echo when verification is lost and resumes when verified again", () => {
    const { createEcho, instances } = createMockEchoFactory();
    const client = createRealtimeClient({ createEcho, isConfigured: () => true });

    const echo1 = client.ensureEcho(7, { verified: true });
    assert.equal(instances.length, 1);
    echo1.connector.pusher.connection.emit("state_change", {
        current: "connected",
    });
    assert.equal(client.getRealtimeStatus(), "connected");

    // Verification lost
    const result = client.ensureEcho(7, { verified: false });
    assert.equal(result, null);
    assert.equal(echo1.disconnected, true);
    assert.equal(client.getRealtimeStatus(), "disabled");

    // Verification restored
    const echo2 = client.ensureEcho(7, { verified: true });
    assert.equal(instances.length, 2);
    assert.notEqual(echo2, echo1);
    echo2.connector.pusher.connection.emit("state_change", {
        current: "connected",
    });
    assert.equal(client.getRealtimeStatus(), "connected");
});

test("reference-counted private subscriptions share channel and clean up accurately", () => {
    const { createEcho, instances } = createMockEchoFactory();
    const client = createRealtimeClient({ createEcho, isConfigured: () => true });

    const receivedA = [];
    const receivedB = [];

    const unsubA = client.subscribePrivate(
        10,
        "project.1",
        ".incidents.updated",
        (p) => receivedA.push(p),
        { verified: true }
    );
    const unsubB = client.subscribePrivate(
        10,
        "project.1",
        ".incidents.updated",
        (p) => receivedB.push(p),
        { verified: true }
    );

    assert.equal(instances.length, 1);
    const echo = instances[0];
    const ch = echo.channels.get("project.1");
    assert.ok(ch);

    echo.connector.pusher.connection.emit("state_change", {
        current: "connected",
    });
    assert.equal(client.getRealtimeStatus(), "connecting");

    ch.emitSubscribed();
    assert.equal(client.getRealtimeStatus(), "connected");

    ch.emitEvent(".incidents.updated", { incident_id: "inc-1" });
    assert.equal(receivedA.length, 1);
    assert.equal(receivedB.length, 1);

    // First unsubscribe keeps channel and event listener alive
    unsubA();
    assert.equal(ch.stoppedEvents.length, 0);
    assert.equal(echo.leftChannels.length, 0);

    ch.emitEvent(".incidents.updated", { incident_id: "inc-2" });
    assert.equal(receivedA.length, 1);
    assert.equal(receivedB.length, 2);

    // Second unsubscribe stops listening and leaves channel
    unsubB();
    assert.deepEqual(ch.stoppedEvents, [".incidents.updated"]);
    assert.deepEqual(echo.leftChannels, ["project.1"]);
});

test("obsolete channel and previous Echo callbacks cannot affect replacement entries", () => {
    const { createEcho, instances } = createMockEchoFactory();
    const client = createRealtimeClient({ createEcho, isConfigured: () => true });

    const receivedOld = [];
    const receivedNew = [];

    const unsubOld = client.subscribePrivate(
        1,
        "project.99",
        ".monitors.updated",
        (p) => receivedOld.push(p),
        { verified: true }
    );

    const echo1 = instances[0];
    const oldChannel = echo1.channels.get("project.99");

    // Disconnect and switch to a new Echo instance / replacement channel entry
    client.disconnectEcho();

    const unsubNew = client.subscribePrivate(
        2,
        "project.99",
        ".monitors.updated",
        (p) => receivedNew.push(p),
        { verified: true }
    );

    const echo2 = instances[1];
    const newChannel = echo2.channels.get("project.99");

    echo2.connector.pusher.connection.emit("state_change", {
        current: "connected",
    });
    newChannel.emitSubscribed();
    assert.equal(client.getRealtimeStatus(), "connected");

    // Obsolete Echo connection and channel callbacks fire late
    echo1.connector.pusher.connection.emit("state_change", {
        current: "failed",
    });
    oldChannel.emitError();
    oldChannel.emitEvent(".monitors.updated", { monitor_id: "stale" });

    // Stale cleanup call from old subscription must not tear down replacement entry
    unsubOld();

    assert.equal(client.getRealtimeStatus(), "connected");
    assert.equal(receivedOld.length, 0);
    assert.equal(receivedNew.length, 0);
    assert.equal(echo2.leftChannels.length, 0);

    // Replacement channel still works normally
    newChannel.emitEvent(".monitors.updated", { monitor_id: "fresh" });
    assert.equal(receivedNew.length, 1);
    assert.equal(receivedNew[0].monitor_id, "fresh");

    unsubNew();
    assert.deepEqual(echo2.leftChannels, ["project.99"]);
});

test("disconnectEcho avoids deferred leave calls before disconnect, is idempotent, and allows clean re-login", () => {
    const { createEcho, instances } = createMockEchoFactory();
    const client = createRealtimeClient({ createEcho, isConfigured: () => true });

    let disconnectCalls = 0;
    const wrappedFactory = (userId) => {
        const inst = createEcho(userId);
        const origDisconnect = inst.disconnect.bind(inst);
        inst.disconnect = () => {
            disconnectCalls++;
            origDisconnect();
        };
        return inst;
    };

    const wrappedClient = createRealtimeClient({
        createEcho: wrappedFactory,
        isConfigured: () => true,
    });

    const received = [];
    const unsub = wrappedClient.subscribePrivate(
        5,
        "user.5",
        ".user.updated",
        (p) => received.push(p),
        { verified: true }
    );

    const echo1 = instances[0];
    echo1.connector.pusher.connection.emit("state_change", {
        current: "connected",
    });
    echo1.channels.get("user.5").emitSubscribed();
    assert.equal(wrappedClient.getRealtimeStatus(), "connected");

    // Simulate logout disconnect
    wrappedClient.disconnectEcho();
    assert.equal(echo1.disconnected, true);
    assert.equal(disconnectCalls, 1);
    assert.deepEqual(echo1.leftChannels, []);
    assert.equal(wrappedClient.getRealtimeStatus(), "disconnected");

    // Repeated disconnect and stale component unmount cleanup are safe no-ops
    wrappedClient.disconnectEcho();
    unsub();
    assert.equal(disconnectCalls, 1);
    assert.deepEqual(echo1.leftChannels, []);

    // Late event on old channel does not reach unsubscribed listener
    echo1.channels.get("user.5")?.emitEvent(".user.updated", { scope: "notifications" });
    assert.equal(received.length, 0);

    // Re-login creates a clean fresh Echo instance
    const echo2 = wrappedClient.ensureEcho(5, { verified: true });
    assert.equal(instances.length, 2);
    assert.notEqual(echo2, echo1);
    echo2.connector.pusher.connection.emit("state_change", {
        current: "connected",
    });
    assert.equal(wrappedClient.getRealtimeStatus(), "connected");
});
