{{--
    The call-to-action button of the e-mails. Variables: $href (built by PHP from APP_URL), $label, optional $width (VML width in px).
    The padding is on the cell (Outlook for Windows ignores it on <a> and margins on tables); Outlook gets a VML button instead.
    White bold 16px on #C6531C is 4.51:1 (see emails/layout.blade.php).
--}}
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
<tr>
    <td style="padding: 24px 0 14px;">
<!--[if mso]>
<v:roundrect xmlns:v="urn:schemas-microsoft-com:vml" xmlns:w="urn:schemas-microsoft-com:office:word" href="{{ $href }}" style="height: 44px; width: {{ (int) ($width ?? 210) }}px; v-text-anchor: middle;" arcsize="14%" stroke="f" fillcolor="#C6531C">
<w:anchorlock/>
<center style="color: #FFFFFF; font-family: Helvetica, Arial, sans-serif; font-size: 16px; font-weight: bold;">{{ $label }}</center>
</v:roundrect>
<![endif]-->
<!--[if !mso]><!-->
        <table role="presentation" cellpadding="0" cellspacing="0" border="0">
        <tr>
            <td bgcolor="#C6531C" style="background-color: #C6531C; border-radius: 6px; padding: 12px 24px;">
                <a href="{{ $href }}" style="display: inline-block; font-family: Helvetica, Arial, 'Helvetica Neue', sans-serif; font-size: 16px; line-height: 20px; font-weight: bold; color: #FFFFFF; text-decoration: none;">{{ $label }}</a>
            </td>
        </tr>
        </table>
<!--<![endif]-->
    </td>
</tr>
</table>
