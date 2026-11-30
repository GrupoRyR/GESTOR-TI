{{--
    Shared frame of the app's HTML e-mails (the new-app e-mail now, the daily digest in T7c).

    Brand: Segurex. Colors and logo come from the brand tokens; the header look comes from the marca-ryr glass kit:
    the Segurex stand photo under the kit's veil, BAKED into one JPEG (public/images/brand/email-header-segurex.jpg,
    1200x240, shown at 600x120), because mail clients have no backdrop-filter and no CSS variables. The image is the
    cell's background with a solid #58595B fallback (Outlook for Windows ignores background images, and clients with
    images blocked show the fallback: both look like the old flat header).
    E-mail clients ignore external CSS and CSS variables, so every style is inline and the colors
    are the skill's tokens written out. The only <style> block holds the two media queries (dark
    mode and narrow screens) that cannot be inline. Fonts: the brand stack, nothing is loaded.
    Contrast (WCAG 2.1, measured; the skill's own table gives the same numbers):

    LIGHT (page #F5F4F3, card #FFFFFF)
      title    #2F3032 on #FFFFFF  13.21:1      text   #58595B on #FFFFFF  7.01:1
      muted    #6A6B6E on #FFFFFF   5.33:1      muted  #6A6B6E on #F5F4F3  4.85:1  (footer)
      header   #FFFFFF on #58595B   7.01:1      button #FFFFFF on #C6531C  4.51:1  (bold 16px)
      chip     #943E15 on #FCEDE4   6.21:1      link   #943E15 on #FFFFFF  7.10:1
      Not text: the 4px #F26522 stripe under the header (3.15:1 on white, decoration only), the
      progress bar and the #E3E0DD row lines (decoration; the value is always also written as text).
    DARK (page #141518, card #1C1D20), through prefers-color-scheme
      title    #EDEDEE on #1C1D20  14.41:1      text   #CACBCD on #1C1D20  10.38:1
      muted    #A8A9AA on #1C1D20   7.16:1      muted  #A8A9AA on #141518   7.76:1  (footer)
      header   #FFFFFF on #2B2C2F  13.96:1      button #FFFFFF on #C6531C   4.51:1  (same button)
      chip     #F26522 on #312420   4.74:1      link   #F26522 on #1C1D20   5.35:1

    The logo is white, so it only ever sits on the dark header: white on the #58595B fallback is 7.01:1, and on the
    baked photo + veil it is 6.25:1 against the lightest 0.5 % of pixels of the logo's zone (6.25 is the worst case;
    measured on the file with Python and Pillow, WCAG 2.1; a logotype only needs 3:1).

    Outlook for Windows (Word engine): ignores padding on <a>, margins on tables and border-radius, so padding sits on
    cells, spacing uses cell padding or spacer rows, and the button has a VML twin inside <!--[if mso]>.
    The alt text of the logo is styled (white, bold 20px) so it stays readable on the gray header when images are blocked.
    Rendering in real e-mail clients (Outlook, Gmail, Apple Mail) has not been verified; dark-mode overrides for Outlook apps
    (data-ogsc) and Gmail are not provided.

    Sections: title, preheader, content. Optional: reply-note, and footer, which replaces the «lista de notificaciones»
    line for e-mails whose readers come from somewhere else (the Gestión IA notices: roles and admins); @yield escapes
    the default text like {{ }}, so the new-app and digest e-mails render byte for byte as before.
--}}
<!DOCTYPE html>
<html lang="es" xmlns:v="urn:schemas-microsoft-com:vml" xmlns:o="urn:schemas-microsoft-com:office:office">
<head>
<meta charset="utf-8">
<!--[if mso]><xml><o:OfficeDocumentSettings><o:PixelsPerInch>96</o:PixelsPerInch></o:OfficeDocumentSettings></xml><![endif]-->
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="light dark">
<meta name="supported-color-schemes" content="light dark">
<title>@yield('title')</title>
<style>
@@media (max-width: 620px) {
    .em-wrap { width: 100% !important; max-width: 100% !important; }
    .em-pad { padding-left: 18px !important; padding-right: 18px !important; }
}
@@media (prefers-color-scheme: dark) {
    .em-page { background-color: #141518 !important; }
    .em-card { background-color: #1C1D20 !important; }
    .em-head { background-color: #2B2C2F !important; }
    .em-title { color: #EDEDEE !important; }
    .em-text { color: #CACBCD !important; }
    .em-muted { color: #A8A9AA !important; }
    .em-line { border-color: #3A3C40 !important; }
    .em-chip { background-color: #312420 !important; color: #F26522 !important; }
    .em-link { color: #F26522 !important; }
    .em-track { background-color: #3A3C40 !important; }
}
</style>
</head>
<body class="em-page" style="margin: 0; padding: 0; background-color: #F5F4F3;">
<div style="display: none; max-height: 0; overflow: hidden; mso-hide: all; font-size: 1px; line-height: 1px; opacity: 0;">@yield('preheader')</div>
<table role="presentation" class="em-page" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #F5F4F3;">
<tr>
<td align="center" style="padding: 24px 12px;">
    <table role="presentation" class="em-wrap" width="600" cellpadding="0" cellspacing="0" border="0" style="width: 600px; max-width: 600px;">
    <tr>
        <td class="em-head em-pad" background="{{ $headerUrl }}" bgcolor="#58595B" height="120" valign="middle" style="background-color: #58595B; background-image: url('{{ $headerUrl }}'); background-size: cover; background-position: center; height: 120px; padding: 0 28px; border-radius: 18px 18px 0 0; border-bottom: 4px solid #F26522; color: #FFFFFF;">
            <img src="{{ $logoUrl }}" alt="Segurex" width="220" height="35" style="display: block; border: 0; outline: none; width: 220px; height: 35px; color: #FFFFFF; font-family: Helvetica, Arial, sans-serif; font-size: 20px; font-weight: bold;">
        </td>
    </tr>
    <tr>
        <td class="em-card em-pad" bgcolor="#FFFFFF" style="background-color: #FFFFFF; padding: 28px; border-radius: 0 0 18px 18px; font-family: Helvetica, Arial, 'Helvetica Neue', sans-serif;">
            @yield('content')
        </td>
    </tr>
    <tr>
        <td class="em-pad" style="padding: 16px 28px 8px; font-family: Helvetica, Arial, 'Helvetica Neue', sans-serif; font-size: 12px; line-height: 18px;">
            <p class="em-muted" style="margin: 0; color: #6A6B6E;">@yield('footer', 'Recibes este correo porque estás en la lista de notificaciones de la app '.config('app.name').'.')</p>
            {{-- Optional line under the reason: only e-mails that set the "reply-note" section show it (the new-app e-mail, while replies are enabled). --}}
            @hasSection('reply-note')
            <p class="em-muted" style="margin: 6px 0 0; color: #6A6B6E;">@yield('reply-note')</p>
            @endif
        </td>
    </tr>
    </table>
</td>
</tr>
</table>
</body>
</html>
