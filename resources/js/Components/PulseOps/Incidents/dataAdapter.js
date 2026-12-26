/**
 * Normalizes incidents list whether delivered as a plain array or a Laravel LengthAwarePaginator.
 */
export function normalizeIncidents(incidents) {
    if (!incidents) return [];
    if (Array.isArray(incidents)) return incidents;
    if (incidents && Array.isArray(incidents.data)) return incidents.data;
    return [];
}

/**
 * Detects whether the backend returned a Laravel paginated response structure.
 */
export function isPaginated(data) {
    return Boolean(
        data &&
        typeof data === "object" &&
        !Array.isArray(data) &&
        "current_page" in data &&
        "data" in data
    );
}

/**
 * Extracts pagination metadata safely from a Laravel LengthAwarePaginator.
 */
export function getPaginationMetadata(data) {
    if (!isPaginated(data)) return null;

    return {
        currentPage: Number(data.current_page) || 1,
        lastPage: Number(data.last_page) || 1,
        perPage: Number(data.per_page) || 15,
        total: Number(data.total) || 0,
        from: Number(data.from) || 0,
        to: Number(data.to) || 0,
        links: Array.isArray(data.links) ? data.links : [],
        prevPageUrl: data.prev_page_url || null,
        nextPageUrl: data.next_page_url || null,
    };
}

/**
 * Normalizes project-wide summary counts with safe defaults.
 */
export function normalizeSummary(summary) {
    const safe = summary && typeof summary === "object" ? summary : {};
    return {
        open: Number(safe.open) || 0,
        acknowledged: Number(safe.acknowledged) || 0,
        resolved: Number(safe.resolved) || 0,
        active_critical: Number(safe.active_critical) || 0,
        active_warning: Number(safe.active_warning) || 0,
    };
}

/**
 * Normalizes server-side filter props with safe defaults.
 */
export function normalizeFilters(filters) {
    const safe = filters && typeof filters === "object" ? filters : {};
    return {
        search: typeof safe.search === "string" ? safe.search : "",
        status: typeof safe.status === "string" && safe.status ? safe.status : "all",
        severity: typeof safe.severity === "string" && safe.severity ? safe.severity : "all",
        source_type: typeof safe.source_type === "string" && safe.source_type ? safe.source_type : "all",
    };
}

/**
 * Normalizes action permission flags from backend.
 */
export function normalizeActions(actions) {
    const safe = actions && typeof actions === "object" ? actions : {};
    return {
        can_acknowledge: Boolean(safe.can_acknowledge),
        can_resolve: Boolean(safe.can_resolve),
        can_add_note: Boolean(safe.can_add_note),
    };
}

/**
 * Formats ISO date strings consistently across Incident views.
 */
export function formatTimestamp(value, options = {}) {
    if (!value) return "—";
    const date = new Date(value);
    if (Number.isNaN(date.getTime())) return "—";

    return date.toLocaleString("en-US", {
        year: "numeric",
        month: "short",
        day: "numeric",
        hour: "2-digit",
        minute: "2-digit",
        ...options,
    });
}

/**
 * Maps backend source_type values to human-readable labels.
 */
export function formatSourceType(sourceType) {
    switch (sourceType) {
        case "monitor":
            return "Uptime Monitor";
        case "error_issue":
            return "Error Issue";
        case "multiple":
            return "Multiple Sources";
        default:
            return "Unspecified";
    }
}
