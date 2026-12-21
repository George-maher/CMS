@component('mail::message')
Subject {{ $subjectText }}

Hello,

A new profile update or membership request has been submitted and is awaiting review by the General Secretary.

**Requester:** {{ $requesterName }}, email {{ $requesterEmail }}
**Church ID:** {{ $churchId }}

Please review the request in the admin dashboard:
{{ $dashboardUrl }}

Once reviewed, the request status will be updated and the requester notified.

Thank you for your service.

@endcomponent
