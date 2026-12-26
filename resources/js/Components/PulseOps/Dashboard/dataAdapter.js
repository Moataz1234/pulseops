/**
 * Normalization utilities aligned with the PHASE-6B DashboardAnalyticsService contract.
 * Preserves valid zero values, never converts null metrics into 0 or 100%,
 * and never duplicates backend metric calculations.
 */

export function normalizeProjects(projects) {
    if (!Array.isArray(projects)) return [];
    return projects.filter((p) => p && p.id !== undefined && p.id !== null);
}

export function normalizeFilters(filters) {
    const safe = filters && typeof filters === "object" ? filters : {};
    const rawProject = safe.project_id ?? "all";
    const projectId =
        rawProject === null || rawProject === undefined || rawProject === ""
            ? "all"
            : String(rawProject);

    const rawRange = String(safe.range ?? "24h").toLowerCase();
    const range = ["24h", "7d", "30d"].includes(rawRange) ? rawRange : "24h";

    return {
        project_id: projectId,
        range,
    };
}

export function normalizePeriod(period) {
    const safe = period && typeof period === "object" ? period : {};
    return {
        start: safe.start || null,
        end: safe.end || null,
        range: safe.range || null,
        granularity: safe.granularity || null,
        timezone: safe.timezone || "UTC",
        current_bucket_is_partial: Boolean(safe.current_bucket_is_partial),
    };
}

export function formatGranularityLabel(granularity) {
    if (!granularity) return "";
    const normalized = String(granularity).trim().toLowerCase();
    if (normalized === "hour" || normalized === "hourly") return "Hourly";
    if (normalized === "day" || normalized === "daily") return "Daily";
    return normalized.charAt(0).toUpperCase() + normalized.slice(1);
}

export function normalizeMetricDefinitions(defs) {
    const safe = defs && typeof defs === "object" ? defs : {};
    return {
        observed_success_rate:
            typeof safe.observed_success_rate === "string"
                ? safe.observed_success_rate
                : "Percentage of completed monitor checks returning HTTP 2xx-3xx in the selected period; not a guaranteed time-based SLA.",
        avg_response_time_ms:
            typeof safe.avg_response_time_ms === "string"
                ? safe.avg_response_time_ms
                : "Mean response time in milliseconds across successful monitor checks only (is_up = true).",
        mttr_seconds:
            typeof safe.mttr_seconds === "string"
                ? safe.mttr_seconds
                : "Mean Time to Resolve in seconds across individual resolution cycles closed in the selected period (with initial-to-final fallback when lifecycle timeline events are absent).",
        delivery_success_rate:
            typeof safe.delivery_success_rate === "string"
                ? safe.delivery_success_rate
                : "Percentage of finalized notification deliveries that succeeded: sent / (sent + terminal_failed). Excludes pending, retrying, and skipped deliveries.",
    };
}

export function toNullableNumber(value) {
    if (value === null || value === undefined || value === "") return null;
    const num = Number(value);
    return Number.isFinite(num) ? num : null;
}

export function normalizeCurrentState(currentState) {
    const safe = currentState && typeof currentState === "object" ? currentState : {};
    const projects = safe.projects && typeof safe.projects === "object" ? safe.projects : {};
    const errors = safe.errors && typeof safe.errors === "object" ? safe.errors : {};
    const monitors = safe.monitors && typeof safe.monitors === "object" ? safe.monitors : {};
    const incidents = safe.incidents && typeof safe.incidents === "object" ? safe.incidents : {};

    return {
        projects: {
            total: toNullableNumber(projects.total),
            healthy: toNullableNumber(projects.healthy),
            degraded: toNullableNumber(projects.degraded),
            critical: toNullableNumber(projects.critical),
            unknown: toNullableNumber(projects.unknown),
            with_active_incidents: toNullableNumber(projects.with_active_incidents),
        },
        errors: {
            unresolved_issues: toNullableNumber(errors.unresolved_issues),
        },
        monitors: {
            total: toNullableNumber(monitors.total),
            healthy: toNullableNumber(monitors.healthy),
            degraded: toNullableNumber(monitors.degraded),
            down: toNullableNumber(monitors.down),
            paused: toNullableNumber(monitors.paused),
            pending: toNullableNumber(monitors.pending),
        },
        incidents: {
            active: toNullableNumber(incidents.active),
            open: toNullableNumber(incidents.open),
            acknowledged: toNullableNumber(incidents.acknowledged),
            active_critical: toNullableNumber(incidents.active_critical),
            active_warning: toNullableNumber(incidents.active_warning),
        },
    };
}

export function normalizePeriodMetrics(periodMetrics) {
    const safe = periodMetrics && typeof periodMetrics === "object" ? periodMetrics : {};
    const errors = safe.errors && typeof safe.errors === "object" ? safe.errors : {};
    const uptime = safe.uptime && typeof safe.uptime === "object" ? safe.uptime : {};
    const incidents = safe.incidents && typeof safe.incidents === "object" ? safe.incidents : {};
    const notifications = safe.notifications && typeof safe.notifications === "object" ? safe.notifications : {};

    return {
        errors: {
            error_events_count: toNullableNumber(errors.error_events_count),
        },
        uptime: {
            total_checks: toNullableNumber(uptime.total_checks),
            successful_checks: toNullableNumber(uptime.successful_checks),
            observed_success_rate: toNullableNumber(uptime.observed_success_rate),
            avg_response_time_ms: toNullableNumber(uptime.avg_response_time_ms),
        },
        incidents: {
            opened: toNullableNumber(incidents.opened),
            resolved: toNullableNumber(incidents.resolved),
            mttr_seconds: toNullableNumber(incidents.mttr_seconds),
            mttr_cycle_count: toNullableNumber(incidents.mttr_cycle_count),
        },
        notifications: {
            total: toNullableNumber(notifications.total),
            sent: toNullableNumber(notifications.sent),
            pending_or_retrying: toNullableNumber(notifications.pending_or_retrying),
            terminal_failed: toNullableNumber(notifications.terminal_failed),
            skipped: toNullableNumber(notifications.skipped),
            delivery_success_rate: toNullableNumber(notifications.delivery_success_rate),
        },
    };
}

export function formatUtcTimestamp(value) {
    if (!value) return "—";
    const date = new Date(value);
    if (Number.isNaN(date.getTime())) return "—";

    return (
        date.toLocaleString("en-US", {
            timeZone: "UTC",
            year: "numeric",
            month: "short",
            day: "numeric",
            hour: "2-digit",
            minute: "2-digit",
            hour12: false,
        }) + " UTC"
    );
}

export function formatFullTimestamp(value) {
    if (!value) return "—";
    const date = new Date(value);
    if (Number.isNaN(date.getTime())) return "—";

    return date.toLocaleString("en-US", {
        year: "numeric",
        month: "short",
        day: "numeric",
        hour: "2-digit",
        minute: "2-digit",
    });
}

export function formatDuration(seconds) {
    const val = toNullableNumber(seconds);
    if (val === null) return "N/A";
    if (val < 60) return `${Math.round(val)}s`;
    if (val < 3600) {
        const mins = Math.floor(val / 60);
        const rem = Math.round(val % 60);
        return rem > 0 ? `${mins}m ${rem}s` : `${mins}m`;
    }
    const hours = Math.floor(val / 3600);
    const mins = Math.round((val % 3600) / 60);
    return mins > 0 ? `${hours}h ${mins}m` : `${hours}h`;
}

export function formatPercentage(value) {
    const val = toNullableNumber(value);
    if (val === null) return "N/A";
    return `${val.toFixed(val % 1 === 0 ? 0 : 1)}%`;
}

export function formatMilliseconds(value) {
    const val = toNullableNumber(value);
    if (val === null) return "N/A";
    return `${Math.round(val).toLocaleString()} ms`;
}

export function normalizeCharts(charts) {
    const safe = charts && typeof charts === "object" ? charts : {};

    const error_trend = Array.isArray(safe.error_trend)
        ? safe.error_trend.map((item) => ({
              bucket: item.bucket || "",
              label: item.label || "",
              count: toNullableNumber(item.count),
          }))
        : [];

    const uptime_trend = Array.isArray(safe.uptime_trend)
        ? safe.uptime_trend.map((item) => ({
              bucket: item.bucket || "",
              label: item.label || "",
              total_checks: toNullableNumber(item.total_checks) ?? 0,
              successful_checks: toNullableNumber(item.successful_checks) ?? 0,
              rate: toNullableNumber(item.success_rate),
          }))
        : [];

    const response_time_trend = Array.isArray(safe.response_time_trend)
        ? safe.response_time_trend.map((item) => ({
              bucket: item.bucket || "",
              label: item.label || "",
              avg_ms: toNullableNumber(item.avg_ms),
          }))
        : [];

    const incident_trend = Array.isArray(safe.incident_trend)
        ? safe.incident_trend.map((item) => ({
              bucket: item.bucket || "",
              label: item.label || "",
              opened: toNullableNumber(item.opened) ?? 0,
              resolved: toNullableNumber(item.resolved) ?? 0,
          }))
        : [];

    const rawBreakdown =
        safe.notification_breakdown && typeof safe.notification_breakdown === "object"
            ? safe.notification_breakdown
            : {};

    const byStatusObj =
        rawBreakdown.by_status && typeof rawBreakdown.by_status === "object"
            ? rawBreakdown.by_status
            : {};

    const by_status = [
        { status: "sent", count: toNullableNumber(byStatusObj.sent) ?? 0 },
        { status: "pending_or_retrying", count: toNullableNumber(byStatusObj.pending_or_retrying) ?? 0 },
        { status: "terminal_failed", count: toNullableNumber(byStatusObj.terminal_failed) ?? 0 },
        { status: "skipped", count: toNullableNumber(byStatusObj.skipped) ?? 0 },
    ].filter((item) => item.count > 0);

    const byChannelObj =
        rawBreakdown.by_channel && typeof rawBreakdown.by_channel === "object"
            ? rawBreakdown.by_channel
            : {};

    const by_channel = Object.entries(byChannelObj).map(([channel, stats]) => ({
        channel,
        total: toNullableNumber(stats?.total) ?? 0,
        sent: toNullableNumber(stats?.sent) ?? 0,
        failed: toNullableNumber(stats?.failed) ?? 0,
    }));

    return {
        error_trend,
        uptime_trend,
        response_time_trend,
        incident_trend,
        notification_breakdown: {
            by_status,
            by_channel,
        },
    };
}

export function normalizeProjectHealth(projectHealth) {
    if (!Array.isArray(projectHealth)) return [];
    return projectHealth
        .filter((item) => item && item.id !== undefined && item.id !== null)
        .map((item) => ({
            id: String(item.id),
            name: item.name ?? "Unnamed Project",
            slug: item.slug ?? "",
            status: String(item.health ?? "unknown").toLowerCase(),
            unresolved_issues: toNullableNumber(item.unresolved_issues_count),
            active_incidents: toNullableNumber(item.active_incidents_count),
            monitors_count: toNullableNumber(item.monitors_total),
            down_monitors_count: toNullableNumber(item.monitors_down),
            url: item.url || null,
        }));
}

export function normalizeRecentActivity(recentActivity) {
    if (!Array.isArray(recentActivity)) return [];
    return recentActivity.filter((item) => item && (item.id || item.occurred_at));
}
