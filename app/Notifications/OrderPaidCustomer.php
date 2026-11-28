<?php

namespace App\Notifications;

use App\Models\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class OrderPaidCustomer extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public Order $order) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $this->order->loadMissing('items');

        $orderUrl = rtrim(config('app.frontend_url'), '/') . '/orders/' . $this->order->id;

        return (new MailMessage)
            ->subject("Has comprado en 3dlapiz · Pedido #{$this->order->order_number}")
            ->view('emails.order-confirmation', [
                'order' => $this->order,
                'customerName' => $notifiable->first_name ?? null,
                'shipping' => $this->order->shipping_info ?? [],
                'orderUrl' => $orderUrl,
            ]);
    }
}
