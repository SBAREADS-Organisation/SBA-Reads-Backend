<?php

namespace App\Http\Resources\Order;

use App\Http\Resources\Book\BookResource;
use Illuminate\Http\Resources\Json\JsonResource;

class OrderResource extends JsonResource
{
    public function toArray($request)
    {
        return [
            'id'               => $this->id,
            'order_number'     => $this->order_number,
            'tracking_number'  => $this->tracking_number,
            'status'           => $this->status,
            'total_amount'     => $this->total_amount,
            'currency'         => $this->currency,
            'delivery_type'    => $this->delivery_type ?? 'delivery',
            'delivery_address' => $this->deliveryAddress?->address,
            'delivery_state'   => $this->delivery_state,
            'delivery_country' => $this->delivery_country,
            'contact_name'     => $this->contact_name,
            'contact_phone'    => $this->contact_phone,
            'shipped_at'       => $this->shipped_at,
            'shipping_note'    => $this->shipping_note,
            'delivered_at'     => $this->delivered_at,
            'refunded_at'      => $this->refunded_at,
            'cancel_reason'    => $this->cancel_reason,
            'channel'          => $this->channel,
            'shipping_cost'    => $this->shipping_cost,
            // Paperbacks: courier and tracking link, a pre-order's print date, and the group it was ordered for.
            'courier'          => $this->print_meta['courier'] ?? null,
            'tracking_url'     => $this->print_meta['tracking_url'] ?? null,
            'ships_from'       => $this->ships_from?->toDateString(),
            'packed_at'        => $this->qc_passed_at,
            'organisation'     => $this->print_meta['organisation'] ?? null,
            'created_at'       => $this->created_at,
            'updated_at'       => $this->updated_at,
            'items'            => $this->items->map(function ($item) {
                return [
                    'id'          => $item->id,
                    'quantity'    => $item->quantity,
                    'unit_price'  => $item->unit_price,
                    'total_price' => $item->total_price,
                    'format'      => $item->format_name,
                    'discount'    => $item->discount_amount ?? 0,
                    'book'        => new BookResource($item->book),
                ];
            }),
        ];
    }
}
