import Echo from "laravel-echo";
import Pusher from "pusher-js";
import { createRealtimeClient, isVerifiedUser } from "./realtimeClient";

window.Pusher = Pusher;

function isRealtimeConfigured() {
    const key = import.meta.env.VITE_REVERB_APP_KEY;
    const host = import.meta.env.VITE_REVERB_HOST;

    return Boolean(
        typeof key === "string" &&
            key.trim() !== "" &&
            typeof host === "string" &&
            host.trim() !== ""
    );
}

function readXsrfToken() {
    if (typeof document === "undefined") return null;
    const match = document.cookie
        .split("; ")
        .find((row) => row.startsWith("XSRF-TOKEN="));
    if (!match) return null;
    try {
        return decodeURIComponent(match.split("=").slice(1).join("="));
    } catch {
        return null;
    }
}

function createBrowserEcho() {
    const scheme = import.meta.env.VITE_REVERB_SCHEME ?? "https";
    const port = Number(
        import.meta.env.VITE_REVERB_PORT ?? (scheme === "https" ? 443 : 80)
    );

    return new Echo({
        broadcaster: "reverb",
        key: import.meta.env.VITE_REVERB_APP_KEY,
        wsHost: import.meta.env.VITE_REVERB_HOST,
        wsPort: port,
        wssPort: port,
        forceTLS: scheme === "https",
        enabledTransports: ["ws", "wss"],
        authorizer: (channel) => ({
            authorize: (socketId, callback) => {
                if (!window.axios) {
                    callback(
                        new Error(
                            "Axios is not available for channel authorization."
                        ),
                        null
                    );
                    return;
                }

                const xsrfToken = readXsrfToken();
                const headers = xsrfToken
                    ? { "X-XSRF-TOKEN": xsrfToken }
                    : {};

                window.axios
                    .post(
                        "/broadcasting/auth",
                        {
                            socket_id: socketId,
                            channel_name: channel.name,
                        },
                        {
                            withCredentials: true,
                            headers,
                        }
                    )
                    .then((response) => {
                        callback(null, response.data);
                    })
                    .catch((error) => {
                        callback(error, null);
                    });
            },
        }),
    });
}

const realtimeClient = createRealtimeClient({
    createEcho: createBrowserEcho,
    isConfigured: isRealtimeConfigured,
});

export { isVerifiedUser };
export const ensureEcho = realtimeClient.ensureEcho;
export const disconnectEcho = realtimeClient.disconnectEcho;
export const getRealtimeStatus = realtimeClient.getRealtimeStatus;
export const subscribeConnectionStatus =
    realtimeClient.subscribeConnectionStatus;
export const subscribeReconnect = realtimeClient.subscribeReconnect;
export const subscribePrivate = realtimeClient.subscribePrivate;
