@php
    /** @var \App\Support\Mail\MailContent $mail */
    $rtl = \App\Support\Mail\MailText::rtl();
    [$dir, $lang, $start, $end] = $rtl ? ['rtl', 'ar', 'right', 'left'] : ['ltr', 'en', 'left', 'right'];
    $font = "'Geist','Cairo',-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,'Helvetica Neue',Tahoma,Arial,sans-serif";
    $t = 'role="presentation" cellpadding="0" cellspacing="0" border="0"';
    $html = \App\Support\Mail\MailText::html(...);
    $tight = $rtl ? '0' : '-0.01em';
    $notes = ['info' => ['#EFEDFE', '#3B2BC4'], 'warn' => ['#FFF4DB', '#7A4F00'], 'bad' => ['#FDECEA', '#B42318'], 'ok' => ['#E6F4EC', '#146C3F']];
    $preview = collect($mail->blocks)->where('type', 'text')->skip($mail->greets ? 1 : 0)->first()['text'] ?? '';
@endphp
<!DOCTYPE html>
<html lang="{{ $lang }}" dir="{{ $dir }}" xmlns="http://www.w3.org/1999/xhtml" xmlns:o="urn:schemas-microsoft-com:office:office">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="x-apple-disable-message-reformatting">
<meta name="format-detection" content="telephone=no, date=no, address=no, email=no, url=no">
<meta name="color-scheme" content="light dark">
<meta name="supported-color-schemes" content="light dark">
<title>{{ $mail->title }}</title>
<!--[if mso]>
<xml><o:OfficeDocumentSettings><o:PixelsPerInch>96</o:PixelsPerInch></o:OfficeDocumentSettings></xml>
<style>body, table, td, p, a, h1, div, span { font-family: Tahoma, Arial, sans-serif !important; }</style>
<![endif]-->
{{-- three blocks: a client that refuses one rule (Gmail, attribute selectors) drops its whole block, not the phone layout --}}
<style>
:root { color-scheme: light dark; supported-color-schemes: light dark; }
@media (max-width: 600px) {
  .m-out { padding: 16px 12px 24px !important; }
  .m-card { padding: 24px 20px 26px !important; }
  .m-h1 { font-size: 21px !important; }
  .m-btn { width: 100% !important; }
  .m-foot { padding: 16px 8px 0 !important; }
}
</style>
<style>
@media (prefers-color-scheme: dark) {
  .d-page { background: #23222F !important; }
  .d-card { background: #181724 !important; border-color: #2B2A38 !important; }
  .d-text { color: #ECEAF4 !important; }
  .d-mute, .d-mute a { color: #A5A3B8 !important; }
  .d-line { border-color: #252432 !important; }
  .d-head { border-color: #2B2A38 !important; }
  .d-link { color: #A69BFF !important; }
  .d-btn { background: #5B48F5 !important; }
  .d-info { background: #2B2654 !important; color: #B9B0FF !important; }
  .d-warn { background: #382B0D !important; color: #F2C76E !important; }
  .d-bad { background: #401A17 !important; color: #FF9D93 !important; }
  .d-ok { background: #14301F !important; color: #74D99F !important; }
  .d-rest { background: #272635 !important; }
}
</style>
<style>
[data-ogsc] .d-text { color: #ECEAF4 !important; }
[data-ogsc] .d-mute, [data-ogsc] .d-mute a { color: #A5A3B8 !important; }
[data-ogsc] .d-link { color: #A69BFF !important; }
[data-ogsc] .d-info { color: #B9B0FF !important; }
[data-ogsc] .d-warn { color: #F2C76E !important; }
[data-ogsc] .d-bad { color: #FF9D93 !important; }
[data-ogsc] .d-ok { color: #74D99F !important; }
[data-ogsb] .d-page { background: #23222F !important; }
[data-ogsb] .d-card { background: #181724 !important; }
[data-ogsb] .d-info { background: #2B2654 !important; }
[data-ogsb] .d-warn { background: #382B0D !important; }
[data-ogsb] .d-bad { background: #401A17 !important; }
[data-ogsb] .d-ok { background: #14301F !important; }
</style>
</head>
<body class="d-page" dir="{{ $dir }}" style="margin:0;padding:0;background:#F3F4F6;-webkit-text-size-adjust:100%;-ms-text-size-adjust:100%">
<div aria-hidden="true" style="display:none;max-height:0;max-width:0;overflow:hidden;opacity:0;font-size:1px;line-height:1px;color:#F3F4F6;mso-hide:all">{{ \App\Support\Mail\MailText::text($preview) }}{!! str_repeat('&#8199;&#847; ', 40) !!}</div>
<table {!! $t !!} width="100%" dir="{{ $dir }}" class="d-page" bgcolor="#F3F4F6" style="width:100%;background:#F3F4F6"><tr><td align="center" class="m-out" style="padding:28px 20px 32px">
<!--[if mso]><table {!! $t !!} width="560" align="center"><tr><td><![endif]-->
<table {!! $t !!} width="100%" dir="{{ $dir }}" class="d-card" bgcolor="#FFFFFF" style="width:100%;max-width:560px;background:#FFFFFF;border:1px solid #E5E7EB;border-radius:8px;border-collapse:separate"><tr><td class="m-card d-text" align="{{ $start }}" style="padding:30px 36px 34px;text-align:{{ $start }};font-family:{!! $font !!};font-size:15px;line-height:1.6;color:#1F2328">
<table {!! $t !!} width="100%" dir="{{ $dir }}" style="width:100%;margin:0 0 24px"><tr>
<td width="34" style="width:34px;vertical-align:middle"><img src="{{ $message->embed(resource_path('mail/trik.png')) }}" width="26" height="26" alt="Trik" style="display:block;border:0;width:26px;height:26px"></td>
<td class="d-text" align="{{ $start }}" style="vertical-align:middle;text-align:{{ $start }};font-family:{!! $font !!};font-size:17px;font-weight:700;letter-spacing:-0.02em;color:#1F2328"><bdi dir="ltr">trik</bdi>@if ($mail->staff) <span style="background:#B42318;color:#FFFFFF;border-radius:4px;padding:2px 6px;font-size:11px;font-weight:600;letter-spacing:0;vertical-align:1px">Staff</span>@endif</td>
<td class="d-mute" align="{{ $end }}" style="vertical-align:middle;text-align:{{ $end }};font-family:{!! $font !!};font-size:13px;color:#5F6673"><bdi>{{ $mail->context }}</bdi></td>
</tr></table>
<h1 class="m-h1 d-text" style="margin:0 0 12px;font-family:{!! $font !!};font-size:23px;line-height:1.3;font-weight:700;letter-spacing:{{ $tight }};color:#1F2328;overflow-wrap:anywhere;word-break:break-word">{{ $html($mail->title) }}</h1>
@foreach ($mail->blocks as $b)
@switch ($b['type'])
@case ('text')
<p class="d-text" style="margin:0 0 14px;color:#1F2328;overflow-wrap:anywhere;word-break:break-word">{{ $html($b['text']) }}</p>
@break
@case ('fine')
<p class="d-mute" style="margin:18px 0 0;font-size:13px;color:#5F6673;overflow-wrap:anywhere;word-break:break-word">{{ $html($b['text']) }}</p>
@break
@case ('link')
<p class="d-mute" style="margin:18px 0 0;font-size:13px;color:#5F6673">{{ $html($b['text']) }}<br><a href="{{ $b['url'] }}" class="d-link" dir="ltr" style="color:#4F3BF0;word-break:break-all">{{ $b['url'] }}</a></p>
@break
@case ('rows')
<table {!! $t !!} width="100%" dir="{{ $dir }}" style="width:100%;margin:0 0 20px;border-collapse:collapse;font-size:14.5px">
@foreach ($b['rows'] as $row)
@if (isset($row['section']))
<tr><td colspan="2" class="d-mute d-head" align="{{ $start }}" style="padding:14px 0 4px;text-align:{{ $start }};font-family:{!! $font !!};font-size:12.5px;font-weight:600;color:#5F6673;border-bottom:1px solid #E5E7EB">{{ $html($row['section']) }}</td></tr>
@else
@php($line = $loop->last ? '' : 'border-bottom:1px solid #F0F1F3;')
<tr>
<td class="{{ ($row['total'] ?? false) ? 'd-text' : 'd-mute' }} d-line" align="{{ $start }}" valign="top" style="padding:9px 0;padding-{{ $end }}:16px;{{ $line }}text-align:{{ $start }};font-family:{!! $font !!};font-size:14.5px;{{ mb_strlen($row['label']) > 26 ? 'overflow-wrap:anywhere;word-break:break-word' : 'white-space:nowrap' }};{{ ($row['total'] ?? false) ? 'color:#1F2328;font-weight:600' : 'color:#5F6673;font-weight:400' }}">{{ $html($row['label']) }}</td>
<td class="d-text d-line" align="{{ $end }}" valign="top" style="padding:9px 0;{{ $line }}text-align:{{ $end }};font-family:{!! $font !!};font-size:14.5px;font-weight:600;color:#1F2328;overflow-wrap:anywhere;word-break:break-word">@isset ($row['was'])<span class="d-mute" style="color:#5F6673;font-weight:400">{{ $html($row['was']) }}</span> @endisset
@isset ($row['tone'])<span class="d-{{ $row['tone'] }}" style="background:{{ $notes[$row['tone']][0] }};color:{{ $notes[$row['tone']][1] }};border-radius:4px;padding:1px 6px;font-size:13px">{{ $html($row['value']) }}</span>@else{{ $html($row['value']) }}@endisset</td>
</tr>
@endif
@endforeach
</table>
@break
@case ('note')
<table {!! $t !!} width="100%" dir="{{ $dir }}" style="width:100%;margin:0 0 20px"><tr><td class="d-{{ $b['tone'] }}" align="{{ $start }}" bgcolor="{{ $notes[$b['tone']][0] }}" style="background:{{ $notes[$b['tone']][0] }};color:{{ $notes[$b['tone']][1] }};border-radius:6px;padding:10px 14px;text-align:{{ $start }};font-family:{!! $font !!};font-size:14px;line-height:1.6;overflow-wrap:anywhere;word-break:break-word">{{ $html($b['text']) }}</td></tr></table>
@break
@case ('meter')
@php($bar = $b['tone'] === 'bad' ? '#D92D20' : '#DC8A00')
<table {!! $t !!} width="100%" dir="{{ $dir }}" style="width:100%;margin:0 0 6px"><tr>
@if ($b['percent'] > 0)
<td width="{{ $b['percent'] }}%" bgcolor="{{ $bar }}" style="width:{{ $b['percent'] }}%;height:8px;background:{{ $bar }};border-radius:{{ $b['percent'] === 100 ? '4px' : ($rtl ? '0 4px 4px 0' : '4px 0 0 4px') }};font-size:0;line-height:0">&nbsp;</td>
@endif
@if ($b['percent'] < 100)
<td class="d-rest" bgcolor="#F0F1F3" style="height:8px;background:#F0F1F3;border-radius:{{ $b['percent'] === 0 ? '4px' : ($rtl ? '4px 0 0 4px' : '0 4px 4px 0') }};font-size:0;line-height:0">&nbsp;</td>
@endif
</tr></table>
<table {!! $t !!} width="100%" dir="{{ $dir }}" style="width:100%;margin:0 0 18px"><tr>
<td class="d-mute" align="{{ $start }}" style="text-align:{{ $start }};font-family:{!! $font !!};font-size:13px;color:#5F6673">{{ $html($b['start']) }}</td>
<td class="d-mute" align="{{ $end }}" style="text-align:{{ $end }};font-family:{!! $font !!};font-size:13px;color:#5F6673">{{ $html($b['end']) }}</td>
</tr></table>
@break
@case ('file')
<table {!! $t !!} width="100%" dir="{{ $dir }}" style="width:100%;margin:0 0 20px;border-collapse:separate"><tr><td class="d-head" style="border:1px solid #E5E7EB;border-radius:8px;padding:12px 14px">
<table {!! $t !!} width="100%" dir="{{ $dir }}" style="width:100%"><tr>
<td width="36" style="width:36px;vertical-align:middle"><img src="{{ $message->embed(resource_path('mail/file.png')) }}" width="24" height="24" alt="" style="display:block;border:0;width:24px;height:24px"></td>
<td align="{{ $start }}" style="vertical-align:middle;text-align:{{ $start }};font-family:{!! $font !!}"><div class="d-text" style="font-weight:600;font-size:14.5px;color:#1F2328;word-break:break-all">{{ $html($b['name']) }}</div><div class="d-mute" style="font-size:13px;color:#5F6673">{{ $html($b['detail']) }}</div></td>
</tr></table>
</td></tr></table>
@break
@case ('button')
<table {!! $t !!} dir="{{ $dir }}" class="m-btn" style="margin:6px 0 0"><tr><td class="d-btn" align="center" bgcolor="#4F3BF0" style="background:#4F3BF0;border-radius:8px;text-align:center;mso-padding-alt:12px 24px"><a href="{{ $b['url'] }}" style="display:block;padding:12px 24px;font-family:{!! $font !!};font-size:15px;line-height:1.6;font-weight:600;color:#FFFFFF;text-decoration:none">{{ $b['text'] }}</a></td></tr></table>
@break
@endswitch
@endforeach
</td></tr></table>
<table {!! $t !!} width="100%" dir="{{ $dir }}" style="width:100%;max-width:560px"><tr><td class="m-foot d-mute" align="{{ $start }}" style="padding:16px 36px 0;text-align:{{ $start }};font-family:{!! $font !!};font-size:12.5px;line-height:1.6;color:#5F6673;overflow-wrap:anywhere;word-break:break-word">
<p style="margin:0 0 6px">{{ $html($mail->why) }}</p>
<p style="margin:0">@foreach ($mail->links as $link)<a href="{{ $link['url'] }}" style="color:#5F6673;text-decoration:underline">{{ $link['text'] }}</a> · @endforeach{{ __('mail.address') }}</p>
</td></tr></table>
<!--[if mso]></td></tr></table><![endif]-->
</td></tr></table>
</body>
</html>
