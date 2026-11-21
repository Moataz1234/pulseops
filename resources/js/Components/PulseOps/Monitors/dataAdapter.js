/**
 * Normalizes monitors list whether delivered as a plain array or a Laravel paginator.
 */
export function normalizeMonitors(monitors) {
    if (!monitors) return [];
    if (Array.isArray(monitors)) return monitors;
    if (monitors && Array.isArray(monitors.data)) return monitors.data;
    return [];
}

/**
 * Normalizes an individual check record to bridge potential contract differences
 * (e.g. backend delivering status vs is_up, string vs number status_code, etc.).
 */
export function normalizeCheck(check) {
    if (!check || typeof check !== "object") return null;

    let isUp = false;
    let statusLabel = "Unknown";
    let statusType = "down"; // 'up' | 'degraded' | 'down'

    if (typeof check.is_up === "boolean") {
        isUp = check.is_up;
        statusType = isUp ? "up" : "down";
        statusLabel = isUp ? "UP" : "DOWN";
    } else if (typeof check.status === "string") {
        const s = check.status.toLowerCase();
        if (s === "up" || s === "healthy" || s === "success") {
            isUp = true;
            statusType = "up";
            statusLabel = "UP";
        } else if (s === "degraded") {
            // Degraded is not automatically considered up
            isUp = false;
            statusType = "degraded";
            statusLabel = "DEGRADED";
        } else {
            isUp = false;
            statusType = "down";
            statusLabel = "DOWN";
        }
    } else if (check.status_code) {
        isUp = Number(check.status_code) >= 200 && Number(check.status_code) < 400;
        statusType = isUp ? "up" : "down";
        statusLabel = isUp ? "UP" : "DOWN";
    }

    return {
        id: check.id,
        isUp,
        statusType,
        statusLabel,
        statusCode: check.status_code !== null && check.status_code !== undefined ? Number(check.status_code) : null,
        responseTimeMs: check.response_time_ms !== null && check.response_time_ms !== undefined ? Number(check.response_time_ms) : null,
        errorMessage: check.error_message ? String(check.error_message) : null,
        checkedAt: check.checked_at || check.created_at || null,
    };
}

/**
 * Normalizes checks list whether delivered as a plain array or a Laravel paginator.
 */
export function normalizeChecks(checks) {
    if (!checks) return [];
    const list = Array.isArray(checks)
        ? checks
        : Array.isArray(checks.data)
        ? checks.data
        : [];

    return list.map(normalizeCheck).filter(Boolean);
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
        total: Number(data.total) || 0,
        from: Number(data.from) || 0,
        to: Number(data.to) || 0,
        links: Array.isArray(data.links) ? data.links : [],
        prevPageUrl: data.prev_page_url || null,
        nextPageUrl: data.next_page_url || null,
    };
}
