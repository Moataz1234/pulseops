import test from "node:test";
import assert from "node:assert/strict";
import {
    createRealtimeScheduler,
    registerProtectedForm,
    hasProtectedForms,
    subscribeFormProtection,
} from "../../resources/js/lib/realtimeScheduler.js";

test("coalesces multiple scheduled keys and debounces into one reload", async () => {
    const reloads = [];
    const scheduler = createRealtimeScheduler({
        debounceMs: 30,
        maxWaitMs: 120,
        onReload: (keys, done) => {
            reloads.push(keys);
            done();
        },
    });

    scheduler.schedule(["incidents"]);
    scheduler.schedule(["summary", "incidents"]);

    await new Promise((r) => setTimeout(r, 70));
    scheduler.dispose();

    assert.equal(reloads.length, 1);
    assert.deepEqual(reloads[0].sort(), ["incidents", "summary"]);
});

test("maxWaitMs forces reload even under continuous events", async () => {
    const reloads = [];
    const scheduler = createRealtimeScheduler({
        debounceMs: 60,
        maxWaitMs: 90,
        onReload: (keys, done) => {
            reloads.push(keys);
            done();
        },
    });

    scheduler.schedule(["issues"]);
    await new Promise((r) => setTimeout(r, 40));
    scheduler.schedule(["issues"]);
    await new Promise((r) => setTimeout(r, 40));
    scheduler.schedule(["issues"]);
    await new Promise((r) => setTimeout(r, 40));
    scheduler.dispose();

    assert.ok(
        reloads.length >= 1,
        "maxWaitMs should have triggered at least one reload"
    );
});

test("defers reload while hidden or paused and flushes when resumed", async () => {
    let hidden = true;
    let paused = true;
    const reloads = [];

    const scheduler = createRealtimeScheduler({
        debounceMs: 20,
        maxWaitMs: 50,
        isHidden: () => hidden,
        isPaused: () => paused,
        onReload: (keys, done) => {
            reloads.push(keys);
            done();
        },
    });

    scheduler.schedule(["deliveries"]);
    await new Promise((r) => setTimeout(r, 70));
    assert.equal(reloads.length, 0);
    assert.equal(scheduler.hasPending(), true);

    hidden = false;
    paused = false;
    scheduler.flushIfPending();
    await new Promise((r) => setTimeout(r, 260));
    scheduler.dispose();

    assert.equal(reloads.length, 1);
    assert.deepEqual(reloads[0], ["deliveries"]);
});

test("in-flight protection defers overlapping reloads until done()", async () => {
    let finishFirst = null;
    const reloads = [];

    const scheduler = createRealtimeScheduler({
        debounceMs: 20,
        maxWaitMs: 50,
        onReload: (keys, done) => {
            reloads.push(keys);
            if (reloads.length === 1) {
                finishFirst = done;
            } else {
                done();
            }
        },
    });

    scheduler.schedule(["monitors"]);
    await new Promise((r) => setTimeout(r, 40));
    assert.equal(reloads.length, 1);
    assert.equal(scheduler.isInFlight(), true);

    // Arrives while in flight
    scheduler.schedule(["checks"]);
    await new Promise((r) => setTimeout(r, 60));
    assert.equal(reloads.length, 1);

    finishFirst();
    await new Promise((r) => setTimeout(r, 60));
    scheduler.dispose();

    assert.equal(reloads.length, 2);
    assert.deepEqual(reloads[1], ["checks"]);
});

test("pending invalidations flush after external navigation finishes via setInFlight", async () => {
    const reloads = [];
    const scheduler = createRealtimeScheduler({
        debounceMs: 20,
        maxWaitMs: 80,
        onReload: (keys, done) => {
            reloads.push(keys);
            done();
        },
    });

    scheduler.setInFlight(true);
    scheduler.schedule(["current_state"]);
    await new Promise((r) => setTimeout(r, 50));
    assert.equal(reloads.length, 0);
    assert.equal(scheduler.hasPending(), true);

    scheduler.setInFlight(false);
    await new Promise((r) => setTimeout(r, 60));
    scheduler.dispose();

    assert.equal(reloads.length, 1);
    assert.deepEqual(reloads[0], ["current_state"]);
});

test("delayed reconciliation defers while navigation is in flight and flushes on finish", async () => {
    const reloads = [];
    const scheduler = createRealtimeScheduler({
        debounceMs: 20,
        maxWaitMs: 100,
        onReload: (keys, done) => {
            reloads.push(keys);
            done();
        },
    });

    // Bounded: second call while one is already scheduled is ignored
    assert.equal(scheduler.scheduleDelayed(["charts", "period"], 30), true);
    assert.equal(scheduler.scheduleDelayed(["charts"], 10), false);
    assert.equal(scheduler.hasDelayed(), true);

    // Active navigation starts before delayed timer fires
    scheduler.setInFlight(true);
    await new Promise((r) => setTimeout(r, 50));
    assert.equal(reloads.length, 0);
    assert.equal(scheduler.hasPending(), true);

    // Navigation finishes -> retained reconciliation flushes
    scheduler.setInFlight(false);
    await new Promise((r) => setTimeout(r, 60));
    scheduler.dispose();

    assert.equal(reloads.length, 1);
    assert.deepEqual(reloads[0].sort(), ["charts", "period"]);
});

test("delayed reconciliation defers while forms are protected and flushes when unprotected", async () => {
    const reloads = [];
    const scheduler = createRealtimeScheduler({
        debounceMs: 20,
        maxWaitMs: 100,
        isPaused: () => hasProtectedForms(),
        onReload: (keys, done) => {
            reloads.push(keys);
            done();
        },
    });

    const unregister = registerProtectedForm("modal-api-key");
    const unsubFormEvents = subscribeFormProtection(() =>
        scheduler.flushIfPending()
    );

    scheduler.scheduleDelayed(["current_state"], 25);
    await new Promise((r) => setTimeout(r, 50));
    assert.equal(reloads.length, 0);
    assert.equal(scheduler.hasPending(), true);

    unregister();
    await new Promise((r) => setTimeout(r, 260));
    unsubFormEvents();
    scheduler.dispose();

    assert.equal(reloads.length, 1);
    assert.deepEqual(reloads[0], ["current_state"]);
});

test("delayed reconciliation defers while tab is hidden and flushes when visible", async () => {
    let hidden = true;
    const reloads = [];
    const scheduler = createRealtimeScheduler({
        debounceMs: 20,
        maxWaitMs: 100,
        isHidden: () => hidden,
        onReload: (keys, done) => {
            reloads.push(keys);
            done();
        },
    });

    scheduler.scheduleDelayed(["period_metrics"], 25);
    await new Promise((r) => setTimeout(r, 50));
    assert.equal(reloads.length, 0);
    assert.equal(scheduler.hasPending(), true);

    hidden = false;
    scheduler.flushIfPending();
    await new Promise((r) => setTimeout(r, 260));
    scheduler.dispose();

    assert.equal(reloads.length, 1);
    assert.deepEqual(reloads[0], ["period_metrics"]);
});

test("throttle enforcement spaces reloads by throttleMs", async () => {
    let fakeNow = 1000;
    const reloads = [];
    const scheduler = createRealtimeScheduler({
        debounceMs: 15,
        maxWaitMs: 50,
        throttleMs: 90,
        now: () => fakeNow,
        onReload: (keys, done) => {
            reloads.push({ keys, at: fakeNow });
            done();
        },
    });

    scheduler.schedule(["charts"]);
    await new Promise((r) => setTimeout(r, 35));
    assert.equal(reloads.length, 1);

    // Advance only 30ms (< 90ms throttle window)
    fakeNow += 30;
    scheduler.schedule(["charts"]);
    await new Promise((r) => setTimeout(r, 35));
    assert.equal(reloads.length, 1);

    // Advance past throttle window and wait for throttle timer
    fakeNow += 70;
    await new Promise((r) => setTimeout(r, 90));
    scheduler.dispose();

    assert.equal(reloads.length, 2);
});

test("cancelDelayed and dispose prevent obsolete timers from firing", async () => {
    const reloads = [];
    const scheduler = createRealtimeScheduler({
        debounceMs: 20,
        maxWaitMs: 50,
        onReload: (keys, done) => {
            reloads.push(keys);
            done();
        },
    });

    scheduler.scheduleDelayed(["charts"], 30);
    assert.equal(scheduler.hasDelayed(), true);
    scheduler.cancelDelayed();
    assert.equal(scheduler.hasDelayed(), false);

    scheduler.schedule(["current_state"], 30);
    scheduler.dispose();

    await new Promise((r) => setTimeout(r, 70));
    assert.equal(reloads.length, 0);
});

test("global form protection registry cleans up and notifies only when last form unregisters", () => {
    const notifications = [];
    const unsub = subscribeFormProtection((val) => notifications.push(val));

    assert.equal(hasProtectedForms(), false);
    const unregisterA = registerProtectedForm("form-a");
    const unregisterB = registerProtectedForm("form-b");
    assert.equal(hasProtectedForms(), true);

    unregisterA();
    assert.equal(hasProtectedForms(), true);
    assert.equal(notifications.length, 0);

    // Idempotent duplicate cleanup does not trigger prematurely
    unregisterA();
    assert.equal(hasProtectedForms(), true);
    assert.equal(notifications.length, 0);

    unregisterB();
    assert.equal(hasProtectedForms(), false);
    assert.deepEqual(notifications, [false]);

    unsub();
});
