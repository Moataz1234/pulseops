/**
 * Normalizes issues data whether delivered as a plain array or a Laravel LengthAwarePaginator.
 */
export function normalizeIssues(issues) {
    if (!issues) return [];
    if (Array.isArray(issues)) return issues;
    if (issues && Array.isArray(issues.data)) return issues.data;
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
        total: Number(data.total) || 0,
        from: Number(data.from) || 0,
        to: Number(data.to) || 0,
        links: Array.isArray(data.links) ? data.links : [],
        prevPageUrl: data.prev_page_url || null,
        nextPageUrl: data.next_page_url || null,
    };
}

/**
 * Normalizes error events list from either an array or paginated structure.
 */
export function normalizeEvents(events) {
    if (!events) return [];
    if (Array.isArray(events)) return events;
    if (events && Array.isArray(events.data)) return events.data;
    return [];
}
