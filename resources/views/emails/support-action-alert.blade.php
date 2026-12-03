{{-- Internal notice to RügerTek of a sensitive support action (App\Mail\SupportActionAlert): never a secret. --}}
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <title>{{ config('app.name') }}</title>
</head>
<body style="margin:0;padding:24px 16px;background:#f5f5f5;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;">
    <table width="560" cellpadding="0" cellspacing="0" align="center" style="background:#ffffff;border-radius:8px;">
        <tr>
            <td style="padding:24px 28px;font-size:14px;color:#333;line-height:1.6;">
                <p style="margin:0 0 12px 0;font-size:16px;color:#111;">
                    {{ app(\App\Services\SupportAccess\SupportSensitiveActions::class)->describe($entry) }}
                </p>
                <p style="margin:0;"><strong>{{ __('support.alert.site') }}:</strong> {{ config('app.name') }} ({{ config('app.url') }})</p>
                <p style="margin:0;"><strong>{{ __('support.alert.operator') }}:</strong> {{ $support->operator_name }} ({{ $support->operator_email }})</p>
                <p style="margin:0;"><strong>{{ __('support.alert.when') }}:</strong> {{ $at->format('d/m/Y H:i') }}</p>
                <p style="margin:0;"><strong>{{ __('support.alert.reason') }}:</strong> {{ $support->reason }}@if ($support->ticket) ({{ __('support.ticket_line', ['ticket' => $support->ticket]) }})@endif</p>
                <p style="margin:16px 0 0 0;font-size:12px;color:#6b7280;">{{ __('support.alert.footer') }}</p>
            </td>
        </tr>
    </table>
</body>
</html>
