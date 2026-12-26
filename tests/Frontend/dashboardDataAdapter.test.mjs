import test from "node:test";
import assert from "node:assert/strict";
import {
    formatGranularityLabel,
    normalizePeriod,
} from "../../resources/js/Components/PulseOps/Dashboard/dataAdapter.js";

test("formatGranularityLabel formats hour and day cleanly without Dayly typo", () => {
    assert.equal(formatGranularityLabel("hour"), "Hourly");
    assert.equal(formatGranularityLabel("day"), "Daily");
    assert.equal(formatGranularityLabel("HOUR"), "Hourly");
    assert.equal(formatGranularityLabel("DAY"), "Daily");
    assert.equal(formatGranularityLabel("hourly"), "Hourly");
    assert.equal(formatGranularityLabel("daily"), "Daily");
    assert.equal(formatGranularityLabel(""), "");
    assert.equal(formatGranularityLabel(null), "");
    assert.equal(formatGranularityLabel(undefined), "");
});

test("normalizePeriod preserves backend granularity and UTC metadata across ranges", () => {
    const p24h = normalizePeriod({
        start: "2026-12-25T00:00:00Z",
        end: "2026-12-26T00:00:00Z",
        range: "24h",
        granularity: "hour",
        timezone: "UTC",
        current_bucket_is_partial: true,
    });
    assert.equal(p24h.granularity, "hour");
    assert.equal(formatGranularityLabel(p24h.granularity), "Hourly");
    assert.equal(p24h.timezone, "UTC");
    assert.equal(p24h.current_bucket_is_partial, true);

    const p7d = normalizePeriod({
        range: "7d",
        granularity: "day",
        timezone: "UTC",
    });
    assert.equal(p7d.granularity, "day");
    assert.equal(formatGranularityLabel(p7d.granularity), "Daily");
});
