/**
 * Normalizes paginated or array collections from Laravel Inertia responses.
 */
export function normalizeCollection(collection) {
    if (!collection) return [];
    if (Array.isArray(collection)) return collection;
    if (collection && Array.isArray(collection.data)) return collection.data;
    return [];
}

/**
 * Detects whether the backend returned a Laravel LengthAwarePaginator.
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
 * Resolves global unread notification count across both shared Inertia props
 * (notifications.unread_count) and Notifications/Index (top-level unread_count).
 */
export function resolveUnreadCount(props) {
    if (!props || typeof props !== "object") return 0;

    if (typeof props.notifications?.unread_count === "number") {
        return Math.max(0, props.notifications.unread_count);
    }

    if (typeof props.unread_count === "number") {
        return Math.max(0, props.unread_count);
    }

    return 0;
}

/**
 * Formats ISO timestamps consistently across Notification Center and Delivery History.
 */
export function formatTimestamp(value) {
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

/**
 * Maps delivery channel keys to human-readable labels.
 */
export function formatChannelLabel(channel) {
    switch (String(channel || "").toLowerCase()) {
        case "in_app":
            return "In-App";
        case "email":
            return "Email";
        case "webhook":
            return "Webhook";
        default:
            return channel ? String(channel) : "Unknown";
    }
}
