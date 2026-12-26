import { PulseOpsMark } from '@/Components/PulseOps/PulseOpsLogo';

export default function ApplicationLogo({ className = 'h-9 w-9', ...props }) {
    return <PulseOpsMark className={className} {...props} />;
}
