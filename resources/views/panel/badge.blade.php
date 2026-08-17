@php
    /**
     * Colour carries meaning here: green is settled money, red is money that
     * left or is contested, amber is anything still undecided.
     */
    $class = match ($value) {
        'succeeded', 'paid', 'processed', 'COMPLETED' => 'b-ok',
        'failed', 'canceled', 'disputed', 'chargeback_lost', 'lost' => 'b-bad',
        'unknown', 'processing', 'requires_action', 'pending', 'awaiting_payment',
        'needs_response', 'under_review', 'queued', 'received' => 'b-warn',
        'refunded', 'partially_refunded', 'duplicate', 'superseded' => 'b-info',
        default => 'b-mute',
    };
@endphp
<span class="badge {{ $class }}">{{ $value }}</span>
