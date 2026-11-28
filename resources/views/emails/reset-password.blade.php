@extends('emails.layout')

@section('content')
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0">
        <tr>
            <td class="px" style="padding: 40px 40px 8px;">
                <h1 style="margin:0; font-size:22px; font-weight:700; color:#111827;">Recupera tu contraseña</h1>
            </td>
        </tr>
        <tr>
            <td class="px" style="padding: 12px 40px; color:#374151; font-size:15px; line-height:24px;">
                <p style="margin:0 0 16px;">Hola{{ $name ? ' ' . $name : '' }},</p>
                <p style="margin:0 0 16px;">Hemos recibido una solicitud para restablecer la contraseña de tu cuenta en <strong>3dlapiz</strong>. Pulsa el botón para crear una nueva contraseña:</p>
            </td>
        </tr>
        <tr>
            <td class="px" align="center" style="padding: 12px 40px 24px;">
                <table role="presentation" cellpadding="0" cellspacing="0">
                    <tr>
                        <td align="center" style="border-radius:9999px; background-color:#f59e0b;">
                            <a href="{{ $resetUrl }}" target="_blank" style="display:inline-block; padding:14px 32px; font-size:15px; font-weight:700; color:#111827; text-decoration:none; border-radius:9999px;">Restablecer contraseña</a>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
        <tr>
            <td class="px" style="padding: 4px 40px 8px; color:#6b7280; font-size:13px; line-height:22px;">
                <p style="margin:0 0 12px;">Por seguridad, este enlace caducará en <strong>{{ $expireMinutes }} minutos</strong> y solo puede usarse una vez.</p>
                <p style="margin:0 0 12px;">Si el botón no funciona, copia y pega esta dirección en tu navegador:</p>
                <p style="margin:0; word-break:break-all;"><a href="{{ $resetUrl }}" style="color:#b45309;">{{ $resetUrl }}</a></p>
            </td>
        </tr>
        <tr>
            <td class="px" style="padding: 20px 40px 40px;">
                <div style="border-top:1px solid #f3f4f6; padding-top:16px; color:#9ca3af; font-size:13px; line-height:21px;">
                    Si no has solicitado este cambio, ignora este correo: tu contraseña seguirá siendo la misma y tu cuenta permanece segura.
                </div>
            </td>
        </tr>
    </table>
@endsection
