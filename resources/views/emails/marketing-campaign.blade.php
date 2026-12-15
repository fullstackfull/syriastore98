{{--
    `P05-09` — THE CAMPAIGN MESSAGE A SHOPPER RECEIVES.

    EVERY CHARACTER OF THE MERCHANT'S TEXT GOES THROUGH `e()` BEFORE `nl2br`, in that order. The
    reverse order is a stored-XSS sink: `nl2br` on raw input inserts real tags and then `e()` would
    escape its own breaks. Written as one expression so the order cannot be edited apart.

    THE UNSUBSCRIBE LINK IS NOT OPTIONAL MARKUP. A campaign whose recipient cannot leave is the
    thing the guide article calls the mistake that costs a shop the ability to reach anybody; when
    the sender could not build a token the block is absent rather than dead, and the sender records
    that case rather than sending silently -- see the sender's own note.
--}}
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $campaignSubject ?? '' }}</title>
</head>
<body style="margin:0;padding:0;background:#f6f7f9;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,'Helvetica Neue',Arial,sans-serif;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f6f7f9;padding:24px 12px;">
        <tr>
            <td align="center">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px;background:#ffffff;border-radius:12px;padding:28px;">
                    <tr>
                        <td style="font-size:14px;font-weight:600;color:#111827;padding-bottom:16px;">
                            {{ $storeName }}
                        </td>
                    </tr>
                    <tr>
                        <td style="font-size:15px;line-height:1.7;color:#111827;">
                            {!! nl2br(e($campaignBody)) !!}
                        </td>
                    </tr>
                    @if (! empty($unsubscribeUrl))
                        <tr>
                            <td style="padding-top:28px;border-top:1px solid #e5e7eb;font-size:12px;line-height:1.6;color:#6b7280;">
                                {{ __('You are receiving this because you agreed to hear about offers from :store.', ['store' => $storeName]) }}
                                <br>
                                <a href="{{ $unsubscribeUrl }}" style="color:#6b7280;text-decoration:underline;">{{ __('Stop marketing messages') }}</a>
                            </td>
                        </tr>
                    @endif
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
