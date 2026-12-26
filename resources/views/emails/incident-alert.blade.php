<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>PulseOps Incident Alert</title>
</head>
<body style="font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; background-color: #f8fafc; color: #0f172a; margin: 0; padding: 24px;">
    <div style="max-width: 600px; margin: 0 auto; background-color: #ffffff; border: 1px solid #e2e8f0; border-radius: 12px; overflow: hidden;">
        <div style="background-color: #0f172a; color: #ffffff; padding: 20px 24px;">
            <strong style="font-size: 16px; letter-spacing: 0.02em;">PulseOps</strong>
            <span style="display: block; font-size: 12px; color: #94a3b8; margin-top: 4px;">Application Reliability Alert</span>
        </div>

        <div style="padding: 24px;">
            <p style="margin: 0 0 12px 0; font-size: 12px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.05em; color: {{ ($payload['severity'] ?? '') === 'critical' ? '#dc2626' : '#d97706' }};">
                {{ strtoupper((string) ($payload['severity'] ?? 'warning')) }} • {{ str_replace('_', ' ', (string) ($payload['event_type'] ?? 'incident_alert')) }}
            </p>

            <h1 style="margin: 0 0 16px 0; font-size: 20px; line-height: 1.3; color: #0f172a;">
                {{ $payload['incident_title'] ?? 'Incident Alert' }}
            </h1>

            <table style="width: 100%; border-collapse: collapse; margin-bottom: 20px; font-size: 14px;">
                <tr>
                    <td style="padding: 8px 0; color: #64748b; width: 140px;">Project</td>
                    <td style="padding: 8px 0; font-weight: 600; color: #0f172a;">{{ $payload['project_name'] ?? 'Unknown' }}</td>
                </tr>
                <tr>
                    <td style="padding: 8px 0; color: #64748b;">Incident Status</td>
                    <td style="padding: 8px 0; font-weight: 600; text-transform: capitalize; color: #0f172a;">{{ $payload['status'] ?? 'open' }}</td>
                </tr>
                <tr>
                    <td style="padding: 8px 0; color: #64748b;">Occurred At</td>
                    <td style="padding: 8px 0; font-family: monospace; font-size: 13px; color: #0f172a;">{{ $payload['occurred_at'] ?? '' }}</td>
                </tr>
            </table>

            <a href="{{ $incidentUrl }}" style="display: inline-block; background-color: #2563eb; color: #ffffff; text-decoration: none; font-size: 14px; font-weight: 600; padding: 10px 18px; border-radius: 8px;">
                View Incident Details
            </a>
        </div>

        <div style="background-color: #f8fafc; border-top: 1px solid #e2e8f0; padding: 14px 24px; font-size: 12px; color: #64748b;">
            Sent automatically by PulseOps Alerting Engine.
        </div>
    </div>
</body>
</html>
