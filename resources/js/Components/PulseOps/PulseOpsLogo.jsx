export function PulseOpsMark({ className = "h-8 w-8", ...props }) {
    return (
        <svg
            viewBox="0 0 36 36"
            fill="none"
            xmlns="http://www.w3.org/2000/svg"
            aria-hidden="true"
            className={className}
            {...props}
        >
            <rect
                x="2"
                y="2"
                width="32"
                height="32"
                rx="8"
                className="fill-slate-900 stroke-blue-500 dark:fill-slate-950 dark:stroke-blue-500"
                strokeWidth="2"
            />
            <path
                d="M7.5 19.5H12.5L15.5 11.5L19.5 24.5L22.5 16.5H28.5"
                className="stroke-blue-400"
                strokeWidth="2.5"
                strokeLinecap="round"
                strokeLinejoin="round"
            />
            <circle cx="28.5" cy="16.5" r="2.25" className="fill-emerald-400" />
        </svg>
    );
}

export default function PulseOpsLogo({
    variant = "full",
    className = "",
    markClassName = "h-8 w-8",
    textClassName = "text-lg",
    ...props
}) {
    if (variant === "mark") {
        return <PulseOpsMark className={className || markClassName} {...props} />;
    }

    return (
        <span
            className={`inline-flex items-center gap-2.5 select-none ${className}`}
            {...props}
        >
            <PulseOpsMark className={markClassName} />
            <span
                className={`font-bold tracking-tight text-slate-900 dark:text-white ${textClassName}`}
            >
                Pulse
                <span className="text-blue-600 dark:text-blue-400">Ops</span>
            </span>
        </span>
    );
}
