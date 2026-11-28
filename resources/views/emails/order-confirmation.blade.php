@extends('emails.layout')

@section('content')
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0">

        {{-- Banner --}}
        <tr>
            <td style="background-color:#111827; padding: 36px 40px;">
                <p style="margin:0 0 6px; font-size:13px; font-weight:600; letter-spacing:1px; text-transform:uppercase; color:#f59e0b;">Pedido confirmado</p>
                <h1 style="margin:0; font-size:26px; font-weight:800; color:#ffffff;">¡Has comprado en 3dlapiz!</h1>
            </td>
        </tr>

        <tr>
            <td class="px" style="padding: 32px 40px 8px; color:#374151; font-size:15px; line-height:24px;">
                <p style="margin:0 0 8px;">Hola{{ $customerName ? ' ' . $customerName : '' }}, ¡gracias por confiar en nosotros!</p>
                <p style="margin:0;">Hemos recibido tu pedido <strong>#{{ $order->order_number }}</strong> y ya estamos preparándolo con mucho cariño en el taller.</p>
            </td>
        </tr>

        {{-- Items --}}
        <tr>
            <td class="px" style="padding: 24px 40px 0;">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border:1px solid #f3f4f6; border-radius:12px; overflow:hidden;">
                    @foreach($order->items as $item)
                        <tr>
                            <td style="padding:14px 16px; border-bottom:1px solid #f3f4f6; color:#111827; font-size:14px;">
                                <strong style="font-weight:600;">{{ $item->product_name }}</strong><br>
                                @if($item->variantLabel())
                                    <span style="display:inline-block; margin:2px 0; padding:1px 8px; border-radius:9999px; font-size:12px; font-weight:600; {{ $item->variant === 'unpainted' ? 'background-color:#e5e7eb; color:#374151;' : 'background-color:#dcfce7; color:#15803d;' }}">{{ $item->variantLabel() }}</span><br>
                                @endif
                                <span style="color:#9ca3af; font-size:13px;">Cantidad: {{ $item->quantity }}</span>
                            </td>
                            <td align="right" style="padding:14px 16px; border-bottom:1px solid #f3f4f6; color:#111827; font-size:14px; font-weight:600; white-space:nowrap;">
                                {{ number_format($item->price * $item->quantity, 2, ',', '.') }} €
                            </td>
                        </tr>
                    @endforeach
                    <tr>
                        <td style="padding:16px; color:#111827; font-size:16px; font-weight:700;">Total</td>
                        <td align="right" style="padding:16px; color:#111827; font-size:16px; font-weight:800; white-space:nowrap;">
                            {{ number_format($order->total, 2, ',', '.') }} €
                        </td>
                    </tr>
                </table>
            </td>
        </tr>

        {{-- Shipping --}}
        @if(!empty($shipping))
            <tr>
                <td class="px" style="padding: 24px 40px 0;">
                    <p style="margin:0 0 8px; font-size:13px; font-weight:700; text-transform:uppercase; letter-spacing:0.5px; color:#9ca3af;">Dirección de envío</p>
                    <p style="margin:0; color:#374151; font-size:14px; line-height:22px;">
                        {{ $shipping['fullName'] ?? '' }}<br>
                        {{ $shipping['address'] ?? '' }}<br>
                        @if(!empty($shipping['address2']))
                            {{ $shipping['address2'] }}<br>
                        @endif
                        {{ $shipping['postalCode'] ?? '' }} {{ $shipping['city'] ?? '' }}{{ !empty($shipping['province']) ? ', ' . $shipping['province'] : '' }}{{ !empty($shipping['country_code']) ? ' (' . $shipping['country_code'] . ')' : '' }}
                    </p>
                </td>
            </tr>
        @endif

        {{-- CTA --}}
        <tr>
            <td class="px" align="center" style="padding: 28px 40px 8px;">
                <table role="presentation" cellpadding="0" cellspacing="0">
                    <tr>
                        <td align="center" style="border-radius:9999px; background-color:#f59e0b;">
                            <a href="{{ $orderUrl }}" target="_blank" style="display:inline-block; padding:14px 32px; font-size:15px; font-weight:700; color:#111827; text-decoration:none; border-radius:9999px;">Ver mi pedido</a>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>

        <tr>
            <td class="px" style="padding: 20px 40px 40px; color:#6b7280; font-size:13px; line-height:21px;">
                Te avisaremos por correo en cuanto tu pedido salga del taller con su número de seguimiento. ¡Gracias por apoyar el trabajo artesanal en 3D!
            </td>
        </tr>

    </table>
@endsection
