<!DOCTYPE html>
<html lang="es" xmlns="http://www.w3.org/1999/xhtml">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="color-scheme" content="light">
    <meta name="supported-color-schemes" content="light">
    <title>{{ config('app.name') }}</title>
    <style>
        body { margin: 0; padding: 0; width: 100% !important; background-color: #f4f4f7; }
        table { border-collapse: collapse; }
        img { border: 0; line-height: 100%; outline: none; text-decoration: none; -ms-interpolation-mode: bicubic; }
        a { color: #111827; }
        @media only screen and (max-width: 620px) {
            .container { width: 100% !important; }
            .px { padding-left: 24px !important; padding-right: 24px !important; }
        }
    </style>
</head>
<body style="margin:0; padding:0; background-color:#f4f4f7; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background-color:#f4f4f7;">
        <tr>
            <td align="center" style="padding: 32px 12px;">
                <table role="presentation" class="container" width="600" cellpadding="0" cellspacing="0" style="width:600px; max-width:600px;">

                    {{-- Header --}}
                    <tr>
                        <td align="center" style="padding: 8px 0 28px;">
                            <a href="{{ config('app.frontend_url') }}" style="text-decoration:none;">
                                <span style="font-size:26px; font-weight:800; letter-spacing:-0.5px; color:#111827;">3d<span style="color:#f59e0b;">lapiz</span></span>
                            </a>
                        </td>
                    </tr>

                    {{-- Card --}}
                    <tr>
                        <td style="background-color:#ffffff; border-radius:16px; box-shadow:0 1px 3px rgba(0,0,0,0.06); overflow:hidden;">
                            @yield('content')
                        </td>
                    </tr>

                    {{-- Footer --}}
                    <tr>
                        <td class="px" align="center" style="padding: 28px 32px; color:#9ca3af; font-size:12px; line-height:20px;">
                            <p style="margin:0 0 6px;">© {{ date('Y') }} {{ config('mail.from.name', '3dlapiz') }}. Todos los derechos reservados.</p>
                            <p style="margin:0;">Este es un correo automático, por favor no respondas a este mensaje.</p>
                        </td>
                    </tr>

                </table>
            </td>
        </tr>
    </table>
</body>
</html>
